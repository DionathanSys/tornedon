<?php

namespace App\Console\Commands;

use App\Models\AccountPayable;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\SefazDistributionDocument;
use App\Services\Fiscal\Sefaz\NfeXmlIdentity;
use App\Services\Fiscal\Sefaz\SefazDfeStorageService;
use Illuminate\Console\Command;

class DiagnoseSefazDistributionIdentityCommand extends Command
{
    protected $signature = 'sefaz:diagnose-identities {company : ID da empresa} {--json : Produz um objeto JSON por linha}';

    protected $description = 'Diagnostica identidades, XMLs e vínculos de DF-e em modo somente leitura';

    public function handle(SefazDfeStorageService $storage, NfeXmlIdentity $identity): int
    {
        Company::query()->findOrFail($this->argument('company'));
        $issues = 0;
        $total = 0;
        SefazDistributionDocument::query()->where('company_id', $this->argument('company'))->chunkById(100, function ($documents) use ($storage, $identity, &$issues, &$total): void {
            foreach ($documents as $document) {
                $total++;
                $errors = [];
                $keys = [];
                foreach (['summary_xml_path', 'full_xml_path'] as $field) {
                    if (! $document->$field) {
                        continue;
                    }
                    $xml = $storage->read($document->$field);
                    if ($xml === null) {
                        $errors[] = $field.': arquivo ausente';

                        continue;
                    }
                    try {
                        $parsed = $identity->parse($xml);
                        $keys[$field] = $parsed['key'];
                        if ($parsed['key'] !== $document->document_key) {
                            $errors[] = $field.': chave divergente';
                        }
                        if ($field === 'full_xml_path' && ! $document->full_xml_available) {
                            $errors[] = 'XML completo preservado com disponibilidade regredida';
                        }
                    } catch (\InvalidArgumentException $exception) {
                        $errors[] = $field.': '.$exception->getMessage();
                    }
                }
                if ($document->full_xml_available && ! $document->full_xml_path) {
                    $errors[] = 'XML completo marcado como disponível sem caminho';
                }
                if ($document->fiscal_document_id && ! FiscalDocument::query()->where('company_id', $document->company_id)->whereKey($document->fiscal_document_id)->where('document_key', $document->document_key)->exists()) {
                    $errors[] = 'Nota vinculada ausente, de outra empresa ou com chave divergente';
                }
                if ($document->account_payable_id) {
                    $payable = AccountPayable::query()->where('company_id', $document->company_id)->find($document->account_payable_id);
                    if (! $payable || (int) $payable->supplier_id !== (int) $document->partner_id) {
                        $errors[] = 'Conta vinculada ausente, de outra empresa ou fornecedor';
                    } elseif (preg_match('/^[0-9]{44}$/D', (string) $payable->document_number) === 1 && $payable->document_number !== $document->document_key) {
                        $errors[] = 'Conta vinculada com chave divergente';
                    }
                }
                if ($errors === []) {
                    continue;
                }
                $issues++;
                $fullKey = $keys['full_xml_path'] ?? null;
                $target = $fullKey ? SefazDistributionDocument::query()->where('company_id', $document->company_id)->where('document_key', $fullKey)->value('id') : null;
                $report = [
                    'id' => $document->id, 'company_id' => $document->company_id, 'stored_key' => $document->document_key,
                    'xml_keys' => $keys, 'canonical_candidate_id' => $target,
                    'fiscal_document_id' => $document->fiscal_document_id, 'account_payable_id' => $document->account_payable_id,
                    'issues' => $errors,
                    'recommendation' => $target && (int) $target !== $document->id ? 'Revisar consolidação preservando os dois históricos e vínculos' : 'Revisar identidade e estado a partir dos XMLs preservados',
                ];
                $this->line(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | ($this->option('json') ? 0 : JSON_PRETTY_PRINT)));
            }
        });
        $this->line(json_encode(['company_id' => (int) $this->argument('company'), 'total' => $total, 'inconsistent' => $issues, 'read_only' => true]));

        return $issues ? self::FAILURE : self::SUCCESS;
    }
}
