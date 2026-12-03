<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\SefazDistributionDocument;
use App\Models\SefazDistributionNsu;
use App\Models\SefazDistributionReceipt;
use App\Services\Fiscal\Sefaz\NfeXmlIdentity;
use App\Services\Fiscal\Sefaz\SefazDfeStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillSefazNsuHistoryCommand extends Command
{
    protected $signature = 'sefaz:backfill-nsu-history {company : ID da empresa} {--apply : Grava apenas o histórico, sem alterar os DF-es}';

    protected $description = 'Reconstrói o histórico recuperável a partir dos XMLs preservados; simula por padrão';

    public function handle(SefazDfeStorageService $storage): int
    {
        $company = Company::query()->findOrFail($this->argument('company'));
        $count = 0;
        SefazDistributionDocument::query()->where('company_id', $company->id)->chunkById(100, function ($documents) use ($company, $storage, &$count): void {
            foreach ($documents as $document) {
                foreach (['summary_xml_path' => 'resNFe_legacy', 'full_xml_path' => 'procNFe_legacy'] as $field => $schema) {
                    $path = $document->$field;
                    $xml = $storage->read($path);
                    if (! $xml) {
                        continue;
                    }
                    // Do not assign the latest NSU to older files without evidence.
                    $nsu = preg_match('/^([0-9]{15})-/', basename($path), $matches) === 1 ? $matches[1] : null;
                    $key = null;
                    $error = null;
                    try {
                        $key = (new NfeXmlIdentity)->parse($xml)['key'];
                        if ($key !== $document->document_key) {
                            $error = 'Chave histórica divergente do DF-e; requer reconciliação.';
                        }
                    } catch (\InvalidArgumentException $exception) {
                        $error = $exception->getMessage();
                    }
                    $count++;
                    $this->line("DF-e #{$document->id}: ".($nsu ?? 'NSU não comprovado').' — '.($error ?? 'identidade validada'));
                    if (! $this->option('apply')) {
                        continue;
                    }
                    DB::transaction(function () use ($company, $document, $nsu, $schema, $path, $xml, $key, $error): void {
                        Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
                        $parent = $nsu ? SefazDistributionNsu::query()->firstOrCreate(['company_id' => $company->id, 'nsu' => $nsu]) : null;
                        $hash = hash('sha256', $xml);
                        if (SefazDistributionReceipt::query()->where('company_id', $company->id)->where('xml_hash', $hash)->where('nsu', $nsu)->exists()) {
                            return;
                        }
                        SefazDistributionReceipt::query()->firstOrCreate([
                            'company_id' => $company->id, 'fingerprint' => hash('sha256', ($nsu ?? '').'|'.$schema.'|'.$hash),
                        ], [
                            'sefaz_distribution_nsu_id' => $parent?->id, 'sefaz_distribution_document_id' => $document->id,
                            'nsu' => $nsu, 'schema' => $schema, 'document_key' => $key,
                            'xml_hash' => $hash, 'xml_path' => $path, 'raw_response_path' => $document->raw_response_path,
                            'status' => $error ? 'rejected' : 'processed', 'error' => $error,
                        ]);
                        if ($parent && ! $parent->sefaz_distribution_document_id) {
                            $parent->update(['sefaz_distribution_document_id' => $document->id, 'schema' => $schema, 'last_error' => $error]);
                        }
                    });
                }
            }
        });
        $this->info("XMLs recuperáveis: {$count}. ".($this->option('apply') ? 'Histórico registrado; DF-es preservados.' : 'Simulação sem alterações.'));

        return self::SUCCESS;
    }
}
