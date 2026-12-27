<?php

namespace App\Services\Fiscal\Actions;

use App\Domain\DTO\Fiscal\FiscalContextDTO;
use App\Domain\DTO\Fiscal\FiscalDecisionDTO;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Services\Fiscal\FiscalDecisionService;
use App\Services\Fiscal\FiscalResolutionData;
use App\Traits\HandlesActionResponse;
use Illuminate\Validation\ValidationException;

class ResolveFiscalContextAction
{
    use HandlesActionResponse;

    public function __construct(
        private readonly FiscalDecisionService $decisionService,
    ) {}

    /**
     * Resolve a decisão fiscal para cada item de um documento fiscal.
     *
     * @return array<int, FiscalDecisionDTO> Indexado por item_number
     */
    public function execute(FiscalDocument $document, array $items): array
    {
        $this->resetResponse();
        try {
            if ($document->exists && $document->issued_at?->toDateString() >= '2027-01-01') {
                $document->refresh();
            }
            if ($document->authorized_at || $document->confirmed || $document->canceled) {
                throw ValidationException::withMessages(['document' => 'Documento fiscal finalizado não pode ser recalculado.']);
            }
            $document->loadMissing(['company', 'customer.address']);

            $rtc = $document->issued_at?->toDateString() >= '2027-01-01';
            if ($rtc && $document->isNfse()) {
                throw ValidationException::withMessages(['rtc' => 'Cálculo RTC da NFS-e pendente de contrato de regras de serviço, bases e deslocamento. Não utilizar o serviço representativo para inferir os parâmetros das OS.']);
            }
            $models = collect($items)->map(fn ($item) => $item instanceof FiscalDocumentItem ? $item : $this->toFiscalDocumentItem($item));
            if ($rtc && $document->exists) {
                $models = $document->items()->with(['originItems.fiscalDocument', 'originItems.destinationLinks.returnDocument'])->orderBy('item_number')->get();
            }
            if ($models->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Informe os itens fiscais antes de determinar os tributos.']);
            }
            $data = $rtc ? new FiscalResolutionData($document, $models) : null;

            $decisions = [];

            foreach ($models as $fiscalItem) {
                $fiscalItem->setRelation('fiscalDocument', $document);
                if ($rtc) {
                    $decision = $this->decisionService->resolveRtcItem($fiscalItem, $data);
                } elseif ($document->isNfse()) {
                    $context = FiscalContextDTO::fromNfseItem($document, $fiscalItem);
                    $decision = $this->decisionService->resolveNfse($context);
                } else {
                    $context = FiscalContextDTO::fromFiscalDocumentItem($document, $fiscalItem);
                    $decision = $this->decisionService->resolve($context);
                }

                $itemNumber = $fiscalItem->item_number ?? count($decisions) + 1;
                $decisions[$itemNumber] = $decision;
            }

            $this->setSuccess();

            return $decisions;
        } catch (\Exception $e) {
            $this->setError('Erro ao resolver contexto fiscal: '.$e->getMessage(), $e instanceof ValidationException ? $e->errors() : []);

            return [];
        }
    }

    /**
     * Converte um array de dados de item em FiscalDocumentItem para montagem do contexto.
     */
    private function toFiscalDocumentItem(array $data): FiscalDocumentItem
    {
        $item = new FiscalDocumentItem;
        $item->forceFill($data);

        return $item;
    }
}
