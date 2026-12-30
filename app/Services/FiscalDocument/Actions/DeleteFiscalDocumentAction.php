<?php

namespace App\Services\FiscalDocument\Actions;

use App\Models\FiscalDocument;
use App\Models\SefazDistributionDocument;
use App\Services\Audit\AuditRecorder;
use App\Services\Fiscal\Sefaz\SefazDistributionDocumentService;
use App\Traits\HandlesActionResponse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeleteFiscalDocumentAction
{
    use HandlesActionResponse;

    public function __construct(
        private FiscalDocument $fiscalDocument,
    ) {}

    public function execute(): bool
    {
        try {
            Log::debug('Iniciando exclusão de documento fiscal', [
                'metodo' => __METHOD__.'@'.__LINE__,
                'fiscal_document_id' => $this->fiscalDocument->id,
            ]);

            if (! $this->validateCanDelete()) {
                return false;
            }

            return DB::transaction(function (): bool {
                // Lock the DF-e before deleting, in the same order used by the import flow.
                $documents = SefazDistributionDocument::query()
                    ->where('company_id', $this->fiscalDocument->company_id)
                    ->where('fiscal_document_id', $this->fiscalDocument->id)
                    ->lockForUpdate()
                    ->get();

                $audit = app(AuditRecorder::class);
                $before = $audit->snapshot($this->fiscalDocument);
                $result = $this->fiscalDocument->delete();

                if (! $result) {
                    throw new \RuntimeException('A exclusão do documento fiscal não foi concluída.');
                }

                foreach ($documents as $document) {
                    app(SefazDistributionDocumentService::class)->revertImport(
                        $document,
                        $this->fiscalDocument->id,
                        Auth::id(),
                    );
                }

                $audit->recordModelEvent(
                    $this->fiscalDocument,
                    'fiscal_document.deleted',
                    'Documento fiscal excluído',
                    $before,
                    null,
                );

                Log::info('Documento fiscal excluído com sucesso', [
                    'metodo' => __METHOD__.'@'.__LINE__,
                    'fiscal_document_id' => $this->fiscalDocument->id,
                ]);

                $this->setSuccess();

                return $result;
            });
        } catch (QueryException $e) {
            $this->setError('Erro ao excluir documento fiscal. Ele pode estar vinculado a outros registros.');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $this->getMessage(),
                'error_code' => $this->getErrorCode(),
                'fiscal_document_id' => $this->fiscalDocument->id,
                'error_message' => $e->getMessage(),
            ]);

            return false;
        } catch (\Exception $e) {
            $this->setError('Erro inesperado ao excluir documento fiscal');

            Log::error($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $this->getMessage(),
                'error_code' => $this->getErrorCode(),
                'fiscal_document_id' => $this->fiscalDocument->id,
                'error_message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return false;
        }
    }

    private function validateCanDelete(): bool
    {
        if ($this->fiscalDocument->confirmed) {
            $this->setError('Não é possível excluir um documento fiscal confirmado');

            Log::warning($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $this->getMessage(),
                'error_code' => $this->getErrorCode(),
                'fiscal_document_id' => $this->fiscalDocument->id,
            ]);

            return false;
        }

        if ($this->fiscalDocument->isNfse()) {
            if ($this->fiscalDocument->isNfseSent()) {
                $this->setError('Não é possível excluir uma NFS-e que já teve comunicação com a prefeitura/API fiscal.');

                Log::warning($this->getMessage(), [
                    'metodo' => __METHOD__.'@'.__LINE__,
                    'message' => $this->getMessage(),
                    'error_code' => $this->getErrorCode(),
                    'fiscal_document_id' => $this->fiscalDocument->id,
                ]);

                return false;
            }
        } else {
            if ($this->fiscalDocument->isNfeSent()) {
                $this->setError('Não é possível excluir uma NF-e que já teve comunicação com a SEFAZ/API fiscal.');

                Log::warning($this->getMessage(), [
                    'metodo' => __METHOD__.'@'.__LINE__,
                    'message' => $this->getMessage(),
                    'error_code' => $this->getErrorCode(),
                    'fiscal_document_id' => $this->fiscalDocument->id,
                ]);

                return false;
            }
        }

        if ($this->fiscalDocument->accountPayables()->exists()) {
            $this->setError('Não é possível excluir documento fiscal que possui contas a pagar vinculadas');

            Log::warning($this->getMessage(), [
                'metodo' => __METHOD__.'@'.__LINE__,
                'message' => $this->getMessage(),
                'error_code' => $this->getErrorCode(),
                'fiscal_document_id' => $this->fiscalDocument->id,
            ]);

            return false;
        }

        return true;
    }
}
