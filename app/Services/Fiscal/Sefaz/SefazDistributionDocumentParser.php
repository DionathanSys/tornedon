<?php

namespace App\Services\Fiscal\Sefaz;

use App\Services\Fiscal\Sefaz\DTO\DfeDistributionDocument;
use DOMElement;
use DOMXPath;

class SefazDistributionDocumentParser
{
    /**
     * @return array{
     *     is_full_xml:bool,
     *     is_summary_xml:bool,
     *     document_key:?string,
     *     issuer_document:?string,
     *     recipient_document:?string,
     *     issuer_name:?string,
     *     document_number:?string,
     *     document_series:?string,
     *     issued_at:?string,
     *     total_amount:?string,
     *     items:?array<int,array<string,mixed>>,
     *     payload:array<string,mixed>
     * }
     */
    public function parse(DfeDistributionDocument $document): array
    {
        try {
            $identity = (new NfeXmlIdentity)->parse($document->xml);
        } catch (\InvalidArgumentException $exception) {
            return [
                'is_full_xml' => false,
                'is_summary_xml' => false,
                'document_key' => null,
                'issuer_document' => null,
                'recipient_document' => null,
                'issuer_name' => null,
                'document_number' => null,
                'document_series' => null,
                'issued_at' => null,
                'total_amount' => null,
                'items' => null,
                'payload' => [
                    'schema' => $document->schema,
                    'parse_error' => 'invalid_xml',
                    'message' => $exception->getMessage(),
                ],
            ];
        }

        $xpath = $identity['xpath'];
        $root = $identity['context'];
        $rootName = $identity['root'];
        $isFullXml = $identity['full'];
        $isSummaryXml = $rootName === 'resNFe';

        $issuerDocument = $this->firstText($xpath, './nfe:emit/nfe:CNPJ', $root)
            ?? $this->firstText($xpath, './nfe:emit/nfe:CPF', $root);

        if ($issuerDocument === null && $isSummaryXml) {
            $issuerDocument = $this->firstText($xpath, './nfe:CNPJ', $root);
        }

        $recipientDocument = $this->firstText($xpath, './nfe:dest/nfe:CNPJ', $root)
            ?? $this->firstText($xpath, './nfe:dest/nfe:CPF', $root);

        $issuedAt = $this->firstText($xpath, $isFullXml ? './nfe:ide/nfe:dhEmi' : './nfe:dhEmi', $root)
            ?? $this->firstText($xpath, './nfe:ide/nfe:dEmi', $root);

        $documentKey = $identity['key'];

        $payload = [
            'schema' => $document->schema,
            'root' => $rootName,
            'tp_nf' => $this->firstText($xpath, './nfe:ide/nfe:tpNF', $root),
            'situacao' => $this->firstText($xpath, './nfe:cSitNFe', $root),
            'protocolo' => $isFullXml ? $this->firstText($xpath, "/nfe:{$rootName}/nfe:protNFe/nfe:infProt/nfe:nProt") : null,
            'received_at' => $isFullXml ? $this->firstText($xpath, "/nfe:{$rootName}/nfe:protNFe/nfe:infProt/nfe:dhRecbto") : null,
        ];

        return [
            'is_full_xml' => $isFullXml,
            'is_summary_xml' => $isSummaryXml,
            'document_key' => $documentKey,
            'issuer_document' => $this->normalizeDocument($issuerDocument),
            'recipient_document' => $this->normalizeDocument($recipientDocument),
            'issuer_name' => $this->firstText($xpath, './nfe:emit/nfe:xNome', $root)
                ?? ($isSummaryXml ? $this->firstText($xpath, './nfe:xNome', $root) : null),
            'document_number' => $this->firstText($xpath, './nfe:ide/nfe:nNF', $root) ?? (ltrim(substr($documentKey, 25, 9), '0') ?: '0'),
            'document_series' => $this->firstText($xpath, './nfe:ide/nfe:serie', $root) ?? (ltrim(substr($documentKey, 22, 3), '0') ?: '0'),
            'issued_at' => $issuedAt,
            'total_amount' => $this->normalizeDecimal($this->firstText($xpath, $isFullXml ? './nfe:total/nfe:ICMSTot/nfe:vNF' : './nfe:vNF', $root)),
            'items' => $isFullXml ? $this->parseItems($xpath, $root) : null,
            'payload' => $payload,
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function parseItems(DOMXPath $xpath, DOMElement $context): array
    {
        $items = [];

        /** @var DOMElement $det */
        foreach ($xpath->query('./nfe:det', $context) as $det) {
            $product = $this->firstElement($xpath, './nfe:prod', $det);
            if (! $product instanceof DOMElement) {
                continue;
            }

            $items[] = [
                'line' => $det->getAttribute('nItem') !== '' ? (int) $det->getAttribute('nItem') : null,
                'product_code' => $this->firstText($xpath, './nfe:cProd', $product),
                'ean' => $this->firstText($xpath, './nfe:cEAN', $product),
                'description' => $this->firstText($xpath, './nfe:xProd', $product),
                'ncm' => $this->firstText($xpath, './nfe:NCM', $product),
                'cest' => $this->firstText($xpath, './nfe:CEST', $product),
                'cfop' => $this->firstText($xpath, './nfe:CFOP', $product),
                'unit' => $this->firstText($xpath, './nfe:uCom', $product),
                'quantity' => $this->normalizeDecimal($this->firstText($xpath, './nfe:qCom', $product)),
                'unit_value' => $this->normalizeDecimal($this->firstText($xpath, './nfe:vUnCom', $product)),
                'total_value' => $this->normalizeDecimal($this->firstText($xpath, './nfe:vProd', $product)),
            ];
        }

        return $items;
    }

    private function firstText(DOMXPath $xpath, string $expression, ?DOMElement $context = null): ?string
    {
        $node = $xpath->query($expression, $context)->item(0);
        $value = trim((string) $node?->textContent);

        return $value !== '' ? $value : null;
    }

    private function firstElement(DOMXPath $xpath, string $expression, ?DOMElement $context = null): ?DOMElement
    {
        $node = $xpath->query($expression, $context)->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private function normalizeDocument(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return in_array(strlen($digits), [11, 14], true) ? $digits : null;
    }

    private function normalizeDecimal(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return number_format((float) str_replace(',', '.', $value), 2, '.', '');
    }
}
