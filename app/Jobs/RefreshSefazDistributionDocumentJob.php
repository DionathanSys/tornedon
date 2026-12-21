<?php

namespace App\Jobs;

use App\Models\SefazDistributionDocument;
use App\Services\Fiscal\Sefaz\SefazDfeDistributionService;
use App\Services\Fiscal\Sefaz\SefazDfeStorageService;
use App\Services\Fiscal\Sefaz\SefazDistributionDocumentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class RefreshSefazDistributionDocumentJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const MAX_ATTEMPTS = 6;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(
        private readonly int $distributionDocumentId,
        private readonly int $attemptNumber = 1,
    ) {}

    public function uniqueId(): string
    {
        // A retry is dispatched while the current attempt still holds its unique lock.
        return 'sefaz-dfe-refresh-'.$this->distributionDocumentId.'-attempt-'.$this->attemptNumber;
    }

    public function handle(
        SefazDfeDistributionService $distributionService,
        SefazDistributionDocumentService $documentService,
        SefazDfeStorageService $storageService,
    ): void {
        $document = SefazDistributionDocument::query()->with('company')->find($this->distributionDocumentId);
        $hasStoredFullXml = $document?->full_xml_available
            && $storageService->absolutePath($document->full_xml_path) !== null;

        if (! $document || ! $document->company || $hasStoredFullXml) {
            return;
        }

        try {
            // The summary NSU identifies the summary, not the full XML generated after manifestation.
            $result = $distributionService->distribute($document->company, 'chave_acesso', $document->document_key);
            $rawResponsePath = $storageService->storeRawResponse($document->company, $result->rawXml);
            $documentService->recordRefreshResponse($document, $result, $rawResponsePath, $this->attemptNumber);

            Log::info('RefreshSefazDistributionDocumentJob: resposta da SEFAZ na busca do XML completo', [
                'distribution_document_id' => $document->id,
                'company_id' => $document->company_id,
                'document_key' => $document->document_key,
                'query_mode' => 'chave_acesso',
                'status_code' => $result->statusCode,
                'status_message' => $result->statusMessage,
                'documents' => array_map(fn ($item) => $item->toSummary(), $result->documents),
                'attempt_number' => $this->attemptNumber,
                'raw_response_path' => $rawResponsePath,
            ]);

            if (! $result->success) {
                throw new RuntimeException('A SEFAZ rejeitou a busca do XML completo: '.$result->statusCode.' - '.$result->statusMessage);
            }

            $foundFullXml = false;

            foreach ($result->documents as $distributedDocument) {
                if ($distributedDocument->accessKey !== $document->document_key) {
                    throw new RuntimeException('A SEFAZ retornou uma chave de acesso diferente da solicitada na busca do XML completo.');
                }

                $persisted = $documentService->persistFromDistribution($document->company, $distributedDocument, $rawResponsePath);

                if ($persisted?->id === $document->id && $persisted->full_xml_available
                    && $storageService->absolutePath($persisted->full_xml_path) !== null) {
                    $foundFullXml = true;
                    break;
                }
            }

            if ($foundFullXml) {
                Log::info('RefreshSefazDistributionDocumentJob: XML completo obtido', [
                    'distribution_document_id' => $document->id,
                    'company_id' => $document->company_id,
                    'attempt_number' => $this->attemptNumber,
                ]);

                return;
            }

            if ($this->attemptNumber < self::MAX_ATTEMPTS) {
                dispatch(new self($this->distributionDocumentId, $this->attemptNumber + 1))
                    ->delay(now()->addMinutes(min(30, $this->attemptNumber * 5)));

                return;
            }

            $documentService->markRefreshFailure(
                $document,
                'O XML completo ainda não foi disponibilizado pela SEFAZ após as tentativas automáticas. Último retorno: '.$result->statusCode.' - '.$result->statusMessage,
            );
        } catch (\Throwable $exception) {
            $documentService->markRefreshFailure($document, $exception->getMessage());

            Log::error('RefreshSefazDistributionDocumentJob: falha ao buscar XML completo', [
                'distribution_document_id' => $document->id,
                'company_id' => $document->company_id,
                'document_key' => $document->document_key,
                'nsu' => $document->nsu,
                'attempt_number' => $this->attemptNumber,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
