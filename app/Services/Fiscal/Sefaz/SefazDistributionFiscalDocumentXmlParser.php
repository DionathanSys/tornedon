<?php

namespace App\Services\Fiscal\Sefaz;

use App\Enum\FiscalDocument\BuyerPresenceIndicator;
use App\Enum\FiscalDocument\FreightModality;
use App\Enum\FiscalDocument\IssuePurpose;
use App\Enum\FiscalDocument\OperationNature;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Carbon;

class SefazDistributionFiscalDocumentXmlParser
{
    /**
     * @return array{
     *     header: array<string, mixed>,
     *     issuer: array<string, mixed>,
     *     recipient: array<string, mixed>,
     *     totals: array<string, mixed>,
     *     transport: array<string, mixed>,
     *     payment: array<string, mixed>,
     *     billing: array<string, mixed>,
     *     additional_info: array<string, mixed>,
     *     protocol: array<string, mixed>,
     *     items: array<int, array<string, mixed>>
     * }
     */
    public function parse(string $xml): array
    {
        $identity = (new NfeXmlIdentity)->parse($xml);
        if (! $identity['full']) {
            throw new \RuntimeException('O XML informado não contém a estrutura infNFe esperada.');
        }
        $xpath = $identity['xpath'];
        $infNFe = $identity['context'];

        $ide = $this->firstElement($xpath, './nfe:ide', $infNFe);
        $emit = $this->firstElement($xpath, './nfe:emit', $infNFe);
        $dest = $this->firstElement($xpath, './nfe:dest', $infNFe);
        $total = $this->firstElement($xpath, './nfe:total', $infNFe);
        $transp = $this->firstElement($xpath, './nfe:transp', $infNFe);
        $pag = $this->firstElement($xpath, './nfe:pag', $infNFe);
        $cobr = $this->firstElement($xpath, './nfe:cobr', $infNFe);
        $infAdic = $this->firstElement($xpath, './nfe:infAdic', $infNFe);
        $protNFe = $this->firstElement($xpath, '/nfe:'.$identity['root'].'/nfe:protNFe');

        return [
            'header' => [
                'document_key' => $identity['key'],
                'document_number' => $this->firstText($xpath, './nfe:nNF', $ide),
                'document_series' => $this->firstText($xpath, './nfe:serie', $ide),
                'issued_at' => $this->normalizeDateTime(
                    $this->firstText($xpath, './nfe:dhEmi', $ide)
                        ?? $this->firstText($xpath, './nfe:dEmi', $ide),
                ),
                'movement_at' => $this->normalizeDateTime(
                    $this->firstText($xpath, './nfe:dhSaiEnt', $ide)
                        ?? $this->firstText($xpath, './nfe:dSaiEnt', $ide)
                        ?? $this->firstText($xpath, './nfe:dhEmi', $ide)
                        ?? $this->firstText($xpath, './nfe:dEmi', $ide),
                ),
                'raw_operation_nature' => $this->firstText($xpath, './nfe:natOp', $ide),
                'operation_nature' => $this->normalizeOperationNature($this->firstText($xpath, './nfe:natOp', $ide)),
                'issue_purpose' => $this->normalizeIssuePurpose($this->firstText($xpath, './nfe:finNFe', $ide)),
                'buyer_presence_indicator' => $this->normalizeBuyerPresence($this->firstText($xpath, './nfe:indPres', $ide)),
                'is_final_consumer' => $this->normalizeBooleanFlag($this->firstText($xpath, './nfe:indFinal', $ide), default: false),
            ],
            'issuer' => [
                'document' => $this->normalizeDocument(
                    $this->firstText($xpath, './nfe:CNPJ', $emit)
                        ?? $this->firstText($xpath, './nfe:CPF', $emit),
                ),
                'name' => $this->firstText($xpath, './nfe:xNome', $emit),
                'state_tax_id' => $this->firstText($xpath, './nfe:IE', $emit),
                'payload' => $emit instanceof DOMElement ? $this->elementToArray($emit) : [],
            ],
            'recipient' => [
                'document' => $this->normalizeDocument(
                    $this->firstText($xpath, './nfe:CNPJ', $dest)
                        ?? $this->firstText($xpath, './nfe:CPF', $dest),
                ),
                'name' => $this->firstText($xpath, './nfe:xNome', $dest),
                'payload' => $dest instanceof DOMElement ? $this->elementToArray($dest) : [],
            ],
            'totals' => $total instanceof DOMElement ? $this->elementToArray($total) : [],
            'transport' => [
                'modalidade_frete' => $this->normalizeFreightModality($this->firstText($xpath, './nfe:modFrete', $transp)),
                'payload' => $transp instanceof DOMElement ? $this->elementToArray($transp) : [],
            ],
            'payment' => $pag instanceof DOMElement ? $this->elementToArray($pag) : [],
            'billing' => $cobr instanceof DOMElement ? $this->elementToArray($cobr) : [],
            'additional_info' => [
                'tax_observations' => $this->firstText($xpath, './nfe:infAdFisco', $infAdic),
                'taxpayer_observations' => $this->firstText($xpath, './nfe:infCpl', $infAdic),
                'payload' => $infAdic instanceof DOMElement ? $this->elementToArray($infAdic) : [],
            ],
            'protocol' => $protNFe instanceof DOMElement ? $this->elementToArray($protNFe) : [],
            'items' => $this->parseItems($xpath, $infNFe),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseItems(DOMXPath $xpath, DOMElement $infNFe): array
    {
        $items = [];

        /** @var DOMElement $det */
        foreach ($xpath->query('./nfe:det', $infNFe) as $det) {
            $product = $this->firstElement($xpath, './nfe:prod', $det);
            $taxes = $this->firstElement($xpath, './nfe:imposto', $det);
            $additionalInfo = $this->firstText($xpath, './nfe:infAdProd', $det);

            if (! $product instanceof DOMElement) {
                continue;
            }

            $items[] = [
                'line' => $det->getAttribute('nItem') !== '' ? (int) $det->getAttribute('nItem') : null,
                'product_code' => $this->firstText($xpath, './nfe:cProd', $product),
                'barcode' => $this->firstText($xpath, './nfe:cEAN', $product),
                'description' => $this->firstText($xpath, './nfe:xProd', $product),
                'ncm_code' => $this->firstText($xpath, './nfe:NCM', $product),
                'cest_code' => $this->firstText($xpath, './nfe:CEST', $product),
                'cfop_code' => $this->firstText($xpath, './nfe:CFOP', $product),
                'product_origin' => $this->firstText($xpath, './nfe:orig', $taxes),
                'quantity' => $this->normalizeDecimal($this->firstText($xpath, './nfe:qCom', $product), 4),
                'unit_of_measure' => $this->firstText($xpath, './nfe:uCom', $product),
                'taxable_unit' => $this->firstText($xpath, './nfe:uTrib', $product),
                'taxable_quantity' => $this->normalizeDecimal($this->firstText($xpath, './nfe:qTrib', $product), 4),
                'taxable_unit_price' => $this->normalizeDecimal($this->firstText($xpath, './nfe:vUnTrib', $product)),
                'unit_price' => $this->normalizeDecimal($this->firstText($xpath, './nfe:vUnCom', $product)),
                'total_price' => $this->normalizeDecimal($this->firstText($xpath, './nfe:vProd', $product)),
                'discount_amount' => $this->normalizeDecimal($this->firstText($xpath, './nfe:vDesc', $product)),
                'freight_amount' => $this->normalizeDecimal($this->firstText($xpath, './nfe:vFrete', $product)),
                'insurance_amount' => $this->normalizeDecimal($this->firstText($xpath, './nfe:vSeg', $product)),
                'other_expenses_amount' => $this->normalizeDecimal($this->firstText($xpath, './nfe:vOutro', $product)),
                'additional_information' => $additionalInfo,
                'tax_data' => $taxes instanceof DOMElement ? $this->elementToArray($taxes) : [],
                'product_payload' => $this->elementToArray($product),
                'det_payload' => $this->elementToArray($det),
            ];
        }

        return $items;
    }

    private function firstText(DOMXPath $xpath, string $expression, ?DOMElement $context = null): ?string
    {
        if ($context === null && str_starts_with($expression, './')) {
            return null;
        }
        $node = $xpath->query($expression, $context)->item(0);
        $value = trim((string) $node?->textContent);

        return $value !== '' ? $value : null;
    }

    private function firstElement(DOMXPath $xpath, string $expression, ?DOMElement $context = null): ?DOMElement
    {
        $node = $xpath->query($expression, $context)->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    /**
     * @return array<string, mixed>|list<mixed>|string|null
     */
    private function elementToArray(DOMElement $element): array|string|null
    {
        $children = [];

        foreach ($element->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $value = $this->elementToArray($child);

            if (array_key_exists($child->localName, $children)) {
                if (! is_array($children[$child->localName]) || ! array_is_list($children[$child->localName])) {
                    $children[$child->localName] = [$children[$child->localName]];
                }

                $children[$child->localName][] = $value;

                continue;
            }

            $children[$child->localName] = $value;
        }

        if ($children === []) {
            $text = trim($element->textContent);

            return $text !== '' ? $text : null;
        }

        return $children;
    }

    private function normalizeDocument(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return in_array(strlen($digits), [11, 14], true) ? $digits : null;
    }

    private function normalizeOperationNature(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        foreach (OperationNature::cases() as $case) {
            if (mb_strtoupper($case->value) === mb_strtoupper(trim($value))) {
                return $case->value;
            }
        }

        return null;
    }

    private function normalizeIssuePurpose(?string $value): string
    {
        return match ((string) $value) {
            IssuePurpose::COMPLEMENTAR->value => IssuePurpose::COMPLEMENTAR->value,
            IssuePurpose::AJUSTE->value => IssuePurpose::AJUSTE->value,
            IssuePurpose::DEVOLUCAO->value => IssuePurpose::DEVOLUCAO->value,
            default => IssuePurpose::NORMAL->value,
        };
    }

    private function normalizeBuyerPresence(?string $value): string
    {
        foreach (BuyerPresenceIndicator::cases() as $case) {
            if ($case->value === (string) $value) {
                return $case->value;
            }
        }

        return BuyerPresenceIndicator::NAO_SE_APLICA->value;
    }

    private function normalizeFreightModality(?string $value): string
    {
        foreach (FreightModality::cases() as $case) {
            if ($case->value === (string) $value) {
                return $case->value;
            }
        }

        return FreightModality::SEM_FRETE->value;
    }

    private function normalizeBooleanFlag(?string $value, bool $default = false): bool
    {
        return match ((string) $value) {
            '1' => true,
            '0' => false,
            default => $default,
        };
    }

    private function normalizeDateTime(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeDecimal(?string $value, int $scale = 2): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return number_format((float) str_replace(',', '.', $value), $scale, '.', '');
    }
}
