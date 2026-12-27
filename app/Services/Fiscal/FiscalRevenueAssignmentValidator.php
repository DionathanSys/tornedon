<?php

namespace App\Services\Fiscal;

use App\Enum\Tax\FiscalActivity;
use App\Models\FiscalProfile;
use App\Models\Product;
use App\Models\Service;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class FiscalRevenueAssignmentValidator
{
    public static function itemRules(bool $product): array
    {
        return [
            'fiscal_revenue_category_id' => ['nullable', 'integer'],
            'ibs_cbs_classification_code' => ['nullable', 'string', 'regex:/^[0-9]{6}$/D'],
            ...($product
                ? ['fiscal_activity' => ['nullable', Rule::in(array_keys(FiscalActivity::options('product')))]]
                : ['ibs_cbs_operation_code' => ['nullable', 'string', 'regex:/^[0-9]{6}$/D']]),
        ];
    }

    public function validateItem(Product|Service $item): void
    {
        $product = $item instanceof Product;
        Validator::make($item->getAttributes(), self::itemRules($product))->validate();
        $resolver = app(FiscalRevenueCategoryResolver::class);
        $activity = $resolver->activity($item);
        if ($item->fiscal_revenue_category_id !== null) {
            $resolver->category((int) $item->company_id, $item->fiscal_revenue_category_id, $product ? 'product' : 'service',
                ! $product || $item->fiscal_activity || $item->is_custom_manufacturing ? $activity : null);
        }
        $code = $item->ibs_cbs_classification_code;
        if ($code !== null && ! (app(IbsCbsCatalog::class)->entries()[$code][$product ? 'nfe' : 'nfse'] ?? false)) {
            throw ValidationException::withMessages(['ibs_cbs_classification_code' => 'Classificação inexistente ou incompatível com o documento do item.']);
        }
    }

    public function validateDefaults(FiscalProfile $profile): void
    {
        foreach (FiscalActivity::cases() as $activity) {
            $field = $activity->profileField();
            if (! $profile->isDirty($field) || $profile->$field === null) {
                continue;
            }
            try {
                app(FiscalRevenueCategoryResolver::class)->category((int) $profile->company_id, $profile->$field, $activity->itemType(), $activity);
            } catch (ValidationException) {
                throw ValidationException::withMessages([$field => 'Escolha um enquadramento ativo da mesma empresa para '.$activity->label().'.']);
            }
        }
    }
}
