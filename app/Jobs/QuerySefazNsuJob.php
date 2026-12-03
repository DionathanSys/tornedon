<?php

namespace App\Jobs;

use App\Models\SefazDistributionNsu;
use App\Services\Fiscal\Sefaz\SefazDfeDistributionService;
use App\Services\Fiscal\Sefaz\SefazDfeStorageService;
use App\Services\Fiscal\Sefaz\SefazDistributionDocumentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class QuerySefazNsuJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $nsuId) {}

    public function uniqueId(): string
    {
        return 'sefaz-nsu-query-'.$this->nsuId;
    }

    public function handle(SefazDfeDistributionService $distribution, SefazDistributionDocumentService $documents, SefazDfeStorageService $storage): void
    {
        $record = SefazDistributionNsu::query()->with('company')->findOrFail($this->nsuId);
        $record->update(['query_status' => 'running']);
        try {
            $result = $distribution->distribute($record->company, 'numero_nsu', $record->nsu);
            $path = $storage->storeRawResponse($record->company, $result->rawXml);
            $record->update(['raw_response_path' => $path]);
            if (! $result->success) {
                throw new \RuntimeException($result->statusCode.' - '.$result->statusMessage);
            }
            $found = false;
            foreach ($result->documents as $document) {
                if (str_pad($document->nsu, 15, '0', STR_PAD_LEFT) !== $record->nsu) {
                    throw new \RuntimeException('A resposta contém um NSU diferente do solicitado.');
                }
                $found = true;
                $documents->persistFromDistribution($record->company, $document, $path);
            }
            $record->refresh();
            $record->update(['query_status' => ! $found ? 'not_found' : ($record->last_error ? 'rejected' : 'completed'), 'queried_at' => now()]);
        } catch (\Throwable $exception) {
            $record->update(['query_status' => 'failed', 'last_error' => $exception->getMessage(), 'queried_at' => now()]);
            report($exception);
        }
    }
}
