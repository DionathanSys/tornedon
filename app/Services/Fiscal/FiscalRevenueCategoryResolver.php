<?php

namespace App\Services\Fiscal;

use App\Enum\Tax\FiscalActivity;
use App\Models\Company;
use App\Models\FiscalDocumentItem;
use App\Models\FiscalRevenueCategory;
use App\Models\Product;
use App\Models\RequisitionItem;
use App\Models\Service;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;

final class FiscalRevenueCategoryResolver
{
    public function resolveFiscalItem(FiscalDocumentItem $item, ?FiscalResolutionData $data = null): array
    {
        $document = $item->fiscalDocument;
        $company = $document->company;
        $product = ! $document->isNfse();
        $record = $data ? ($product ? $data->products->get($item->product_id) : $data->services->get($item->service_id)) : ($product
            ? Product::whereBelongsTo($company)->find($item->product_id)
            : Service::whereBelongsTo($company)->find($item->service_id));
        if (! $record) {
            throw ValidationException::withMessages(['item' => 'Cadastro do item fiscal ausente ou de outra empresa.']);
        }
        $origin = null;
        if ($product && $item->requisition_item_id !== null) {
            $origin = $data ? $data->origins->get($item->requisition_item_id) : RequisitionItem::whereHas('requisition', fn ($query) => $query->where('company_id', $company->id))
                ->find($item->requisition_item_id);
            if (! $origin) {
                throw ValidationException::withMessages(['origin' => 'Item de requisição de origem indisponível para esta empresa.']);
            }
        }

        return $this->resolve($company, $record, $origin, $document->issued_at ?? today(), $data);
    }

    public function category(int $companyId, int $id, string $type, ?FiscalActivity $activity = null): FiscalRevenueCategory
    {
        $category = FiscalRevenueCategory::where('company_id', $companyId)->where('item_type', $type)
            ->where('is_active', true)->find($id);
        if (! $category || ($activity && $category->activity_scope !== null && $category->activity_scope !== $activity->value)) {
            throw ValidationException::withMessages(['fiscal_revenue_category_id' => 'Escolha um enquadramento ativo da mesma empresa, tipo e atividade fiscal.']);
        }

        return $category;
    }

    public function activity(Product|Service $item, ?RequisitionItem $origin = null): FiscalActivity
    {
        if ($item instanceof Service) {
            if ($origin) {
                throw ValidationException::withMessages(['origin' => 'Requisições de produtos não representam serviços.']);
            }

            return FiscalActivity::SERVICE;
        }
        $explicit = $item->fiscal_activity;
        $production = false;
        if ($origin) {
            $requisition = $origin->requisition;
            if ($origin->product_id !== $item->id || (int) $requisition?->company_id !== (int) $item->company_id) {
                throw ValidationException::withMessages(['origin' => 'O item de origem não pertence ao produto e à empresa.']);
            }
            $production = $requisition->production_order_id !== null;
            if ($production && ($requisition->relationLoaded('productionOrder')
                ? (int) $requisition->productionOrder?->company_id !== (int) $item->company_id
                : ! $requisition->productionOrder()->where('company_id', $item->company_id)->exists())) {
                throw ValidationException::withMessages(['origin' => 'Ordem de produção de origem inválida.']);
            }
        }
        if (($production || $item->is_custom_manufacturing) && $explicit === FiscalActivity::RESALE) {
            throw ValidationException::withMessages(['fiscal_activity' => 'Revenda conflita com a origem de produção/fabricação do produto.']);
        }

        // Apesar do nome interno, o cadastro legado apresenta o indicador como "Fabricação Própria".
        // Encomenda exige seleção explícita; nem uma OP nem esse indicador a comprovam sozinhos.
        return $explicit ?? (($item->is_custom_manufacturing || $production) ? FiscalActivity::MANUFACTURING : FiscalActivity::RESALE);
    }

    /** Não lê percentuais; esta etapa determina o cadastro que fornecerá os parâmetros. */
    public function resolve(Company $company, Product|Service $item, ?RequisitionItem $origin = null, ?DateTimeInterface $date = null, ?FiscalResolutionData $data = null): array
    {
        if ((int) $item->company_id !== $company->id) {
            throw ValidationException::withMessages(['item' => 'Item de outra empresa.']);
        }
        $activity = $this->activity($item, $origin);
        $specific = $item->fiscal_revenue_category_id;
        $id = $specific ?? ($data ? $data->profile?->{$activity->profileField()} : $company->fiscalProfile()->where('is_active', true)->value($activity->profileField()));
        if (! $id) {
            throw ValidationException::withMessages(['fiscal_revenue_category_id' => 'Configure o enquadramento de '.$activity->label().' no Perfil Fiscal ou no cadastro do item.']);
        }

        $classification = $item->ibs_cbs_classification_code;
        $entry = $classification !== null ? app(IbsCbsCatalog::class)->entries()[$classification] ?? null : null;
        $day = ($date ?? today())->format('Y-m-d');
        if ($classification !== null && (! $entry || ! $entry[$item instanceof Product ? 'nfe' : 'nfse'] || $day < $entry['from'] || $day > $entry['until'])) {
            throw ValidationException::withMessages(['ibs_cbs_classification_code' => 'A classificação específica do item não está disponível para o modelo e a data da operação.']);
        }

        $category = $data ? $data->categories->get($id) : $this->category($company->id, $id, $activity->itemType(), $activity);
        if (! $category || ! $category->is_active || $category->item_type !== $activity->itemType()
            || ($category->activity_scope !== null && $category->activity_scope !== $activity->value)) {
            throw ValidationException::withMessages(['fiscal_revenue_category_id' => 'Enquadramento incompatível com a atividade fiscal do item.']);
        }

        return [
            'category' => $category,
            'activity' => $activity,
            'source' => $specific ? 'item' : 'profile',
            'classification' => $item->ibs_cbs_classification_code,
            'cst' => $entry['cst'] ?? null,
            'operation_code' => $item instanceof Service ? $item->ibs_cbs_operation_code : null,
            'requisition_item_id' => $origin?->id,
        ];
    }
}
