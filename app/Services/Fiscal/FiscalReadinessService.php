<?php

namespace App\Services\Fiscal;

use App\Models\User;
use App\Services\FiscalDocument\FiscalEmissionPreflightService;
use App\Services\Invoice\InvoiceServiceCompatibilityService;
use Illuminate\Validation\ValidationException;

/** Read-only diagnostics: the inspection preflight never prepares stock effects or numbering. */
final class FiscalReadinessService
{
    public function document(User $actor, int $companyId, int $documentId): array
    {
        $access = app(FiscalWorkspaceAccess::class);
        $document = $access->document($actor, $companyId, $documentId);
        $document->load('items');
        $reason = FiscalDraftRecalculationService::blockedReason($document);
        $report = ['document_id' => $document->id, 'model' => $document->isNfse() ? 'NFS-e' : 'NF-e',
            'title' => ($document->isNfse() ? 'NFS-e' : 'NF-e').' #'.($document->document_number ?? $document->id),
            'issued_at' => $document->issued_at?->toDateString(), 'provided_at' => $document->service_provided_at?->toDateString(),
            'competence_at' => $document->competence_at?->toDateString(), 'issues' => [], 'items' => [],
            'calculation' => 'not_evaluated', 'payload' => 'not_evaluated', 'homologation' => 'not_verified',
            'authorized' => (bool) ($document->authorized_at || $document->isNfeAuthorized() || $document->isNfseAuthorized()),
            'can_recalculate' => $reason === null && $access->allows($actor, $companyId, $document, 'fiscal_documents.update'),
            'recalculation_block' => $reason, 'comparison' => data_get($document->logs, 'rtc_nfse_comparison')];
        $key = $document->isNfse() ? 'rtc_nfse' : 'rtc';
        foreach ($document->items as $item) {
            $report['items'][$item->item_number] = ['item_number' => $item->item_number, 'item_id' => $item->id,
                'description' => $item->description, 'requisition_item_id' => $item->requisition_item_id,
                'stored_memory' => data_get($item->fiscal_snapshot, 'metadata.'.$key), 'proposed_memory' => null,
                'stored_tax_data' => $item->tax_data, 'snapshot' => $item->fiscal_snapshot ?? [],
                'stored_iss' => ['rate' => $item->iss_rate, 'amount' => $item->iss_amount, 'withheld' => $item->iss_withheld],
                'memory_state' => 'missing'];
        }
        if ($reason !== null) {
            $report['calculation'] = collect($report['items'])->contains(fn ($item) => is_array($item['stored_memory'])) ? 'stored_only' : 'not_recorded';
            foreach ($report['items'] as &$row) {
                $row['memory_state'] = is_array($row['stored_memory']) ? 'historical' : 'missing';
            }
            unset($row);
            $report['issues'][] = $this->issue('lifecycle', 'document', $reason);

            return $report;
        }
        try {
            $plan = app(FiscalDraftCalculation::class)->calculate($document);
            foreach ($plan['errors'] as $field => $messages) {
                foreach ($messages as $message) {
                    $report['issues'][] = $this->issue('calculation', $field, $message);
                }
            }
            $report['calculation'] = $plan['errors'] === [] ? 'available' : 'blocked';
            $contracts = true;
            foreach ($plan['decisions'] as $number => $decision) {
                $memory = $decision->metadata[$key];
                $report['items'][$number]['proposed_memory'] = $memory;
                $old = $report['items'][$number]['stored_memory'];
                $report['items'][$number]['memory_state'] = $old === null ? 'missing'
                    : (FiscalDraftCalculation::canonical($old) === FiscalDraftCalculation::canonical($memory) ? 'current' : 'stale');
                try {
                    if ($document->isNfse()) {
                        app(NfseRtcTaxAdapter::class)->group($memory);
                    } else {
                        app(NfeRtcTaxAdapter::class)->taxData($memory);
                    }
                } catch (ValidationException $exception) {
                    $contracts = false;
                    foreach ($exception->validator->errors()->all() as $message) {
                        $report['issues'][] = $this->issue('payload', 'items.'.$number.'.contract', 'Item '.$number.': '.$message);
                    }
                }
            }
            if ($report['calculation'] === 'available') {
                try {
                    $inspection = app(FiscalEmissionPreflightService::class);
                    if ($inspection->validateForInspection($document) === null) {
                        throw ValidationException::withMessages($inspection->getErrors() ?: ['document' => $inspection->getMessage()]);
                    }
                    $report['payload'] = $contracts ? 'available' : 'blocked';
                } catch (ValidationException $exception) {
                    $report['payload'] = 'blocked';
                    foreach ($exception->errors() as $field => $messages) {
                        foreach ($messages as $message) {
                            $report['issues'][] = $this->issue('coherence', $field, $message);
                        }
                    }
                }
            } else {
                $report['payload'] = 'blocked';
            }
        } catch (\Throwable $exception) {
            $report['calculation'] = 'blocked';
            $report['payload'] = 'blocked';
            $report['issues'][] = $this->issue('engine', 'configuration', 'Não foi possível consultar a estrutura fiscal. Verifique cadastros/migrations e tente novamente.');
            report($exception);
        }
        $report['issues'] = collect($report['issues'])->unique(fn ($issue) => $issue['layer'].'|'.$issue['field'].'|'.$issue['message'])->values()->all();

        return $report;
    }

    public function invoice(User $actor, int $companyId, int $invoiceId): array
    {
        $access = app(FiscalWorkspaceAccess::class);
        $invoice = $access->invoice($actor, $companyId, $invoiceId);
        $result = ['invoice_id' => $invoice->id, 'title' => 'Fatura #'.$invoice->invoice_number,
            'service_compatibility' => 'not_evaluated', 'issues' => [], 'documents' => [], 'homologation' => 'not_verified'];
        try {
            $compatibility = app(InvoiceServiceCompatibilityService::class)->ensureCompatible($invoice);
            $result['service_compatibility'] = $compatibility === [] ? 'no_services' : 'compatible';
        } catch (ValidationException $exception) {
            $result['service_compatibility'] = 'blocked';
            foreach ($exception->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $result['issues'][] = $this->issue('compatibility', $field, $message);
                }
            }
        }
        foreach ($invoice->fiscalDocuments()->where('company_id', $companyId)->get() as $document) {
            if ($access->allows($actor, $companyId, $document, 'fiscal_documents.view')) {
                $result['documents'][] = ['id' => $document->id, 'model' => $document->isNfse() ? 'NFS-e' : 'NF-e',
                    'number' => $document->document_number ?? $document->id, 'authorized' => (bool) $document->authorized_at];
            }
        }

        return $result;
    }

    private function issue(string $layer, string $field, string $message): array
    {
        $text = mb_strtolower($field.' '.$message);
        $target = match (true) {
            str_contains($text, 'schema'), str_contains($text, 'contrato'), str_contains($text, 'mapeamento') => 'Provedor / leiaute: não preencher campos ausentes com zero',
            str_contains($text, 'pagamento') => 'Nota fiscal → formas de pagamento',
            str_contains($text, 'customer'), str_contains($text, 'tomador'), str_contains($text, 'destinatário'), str_contains($text, 'endereço') => 'Cliente/tomador → cadastro e endereço da empresa',
            str_contains($text, 'regime'), str_contains($text, 'vigência'), str_contains($text, 'perfil') => 'Configurações → Perfil Fiscal e vigências',
            str_contains($text, 'enquadramento'), str_contains($text, 'category'), str_contains($text, 'rate'), str_contains($text, 'alíquota') => 'Enquadramento / percentuais vigentes e exceção no cadastro',
            str_contains($text, 'os '), str_contains($text, 'services.'), str_contains($text, 'prestação'), str_contains($text, 'competência') => 'OS / serviço de origem: corrigir datas e parâmetros ou separar faturas',
            str_contains($text, 'regra'), str_contains($text, 'cfop'), str_contains($text, 'classifica') => 'Configurações → regras fiscais e classificação do cadastro',
            default => 'Nota / memória fiscal: revisar os dados antes de recalcular',
        };

        return ['layer' => $layer, 'field' => $field, 'message' => $message, 'target' => $target];
    }
}
