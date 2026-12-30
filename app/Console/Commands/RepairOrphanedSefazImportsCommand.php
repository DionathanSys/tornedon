<?php

namespace App\Console\Commands;

use App\Enum\SefazDistributionDocument\ImportStatus;
use App\Models\FiscalDocument;
use App\Models\SefazDistributionDocument;
use App\Services\Audit\AuditRecorder;
use App\Services\Fiscal\Sefaz\SefazDistributionDocumentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RepairOrphanedSefazImportsCommand extends Command
{
    protected $signature = 'sefaz:repair-orphaned-imports
        {--dry-run : Apenas diagnosticar, sem alterar registros}
        {--company= : Restringir à empresa informada}
        {--document= : Restringir ao ID do DF-e informado}';

    protected $description = 'Recupera vínculos ou libera importações de DF-es cuja nota foi excluída';

    public function handle(SefazDistributionDocumentService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $count = 0;
        SefazDistributionDocument::query()
            ->where('import_status', ImportStatus::IMPORTED)
            ->whereNull('fiscal_document_id')
            ->when($this->option('company'), fn ($query, $id) => $query->where('company_id', $id))
            ->when($this->option('document'), fn ($query, $id) => $query->whereKey($id))
            ->eachById(function (SefazDistributionDocument $document) use ($service, $dryRun, &$count): void {
                DB::transaction(function () use ($document, $service, $dryRun, &$count): void {
                    $locked = SefazDistributionDocument::query()
                        ->where('company_id', $document->company_id)
                        ->whereKey($document->id)->lockForUpdate()->firstOrFail();

                    if ($locked->fiscal_document_id !== null || $locked->import_status !== ImportStatus::IMPORTED) {
                        return;
                    }

                    if (blank($locked->document_key)) {
                        $this->warn("DF-e #{$locked->id}: sem chave; necessária análise manual.");

                        return;
                    }

                    $matches = FiscalDocument::query()
                        ->where('company_id', $locked->company_id)
                        ->where('document_key', $locked->document_key)
                        ->lockForUpdate()->limit(2)->get();

                    if ($matches->count() > 1) {
                        $this->warn("DF-e #{$locked->id}: mais de uma nota encontrada; necessária análise manual.");

                        return;
                    }

                    $existing = $matches->first();
                    $this->line("DF-e #{$locked->id} (empresa #{$locked->company_id}): ".($existing
                        ? "recuperar vínculo com nota #{$existing->id}"
                        : 'reverter importação; nota não encontrada'));

                    if (! $dryRun) {
                        if ($existing) {
                            // Preserve the original import attribution when repairing the link.
                            $audit = app(AuditRecorder::class);
                            $before = $audit->snapshot($locked);
                            $locked->forceFill(['fiscal_document_id' => $existing->id])->save();
                            $audit->recordModelEvent(
                                $locked,
                                'sefaz_distribution.import_link_repaired',
                                'Vínculo do DF-e com a nota de entrada recuperado',
                                $before,
                                $audit->snapshot($locked),
                                metadata: ['fiscal_document_id' => $existing->id],
                            );
                        } else {
                            $service->revertImport($locked);
                        }
                    }
                    $count++;
                });
            });

        $this->info(($dryRun ? 'Diagnóstico' : 'Reparo')." concluído: {$count} documento(s).");

        return self::SUCCESS;
    }
}
