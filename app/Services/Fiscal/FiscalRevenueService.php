<?php

namespace App\Services\Fiscal;

use App\Enum\Tax\FiscalActivity;
use App\Enum\Tax\IbsCbsRegime;
use App\Models\Company;
use App\Models\FiscalEffectiveRate;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRevenueCategory;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use App\Services\Audit\AuditRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class FiscalRevenueService
{
    public function __construct(private CompanyAuthorization $access, private AuditRecorder $audit) {}

    private function authorize(Company $company, User $actor): void
    {
        abort_unless($actor->canAccessTenant($company) && (! $this->access->requiresRoleAuthorization($actor, $company)
            || $this->access->allows($actor, $company, 'settings.manage')), 403);
    }

    public function saveCategory(Company $company, User $actor, array $data, ?int $id = null): FiscalRevenueCategory
    {
        $this->authorize($company, $actor);

        return DB::transaction(function () use ($company, $actor, $data, $id) {
            $category = $id === null ? new FiscalRevenueCategory : FiscalRevenueCategory::whereBelongsTo($company)->lockForUpdate()->findOrFail($id);
            $values = Validator::make($data, [
                'code' => ['required', 'string', 'max:30', Rule::unique('fiscal_revenue_categories')->where('company_id', $company->id)->ignore($category)],
                'name' => ['required', 'string', 'max:120'],
                'item_type' => ['required', 'in:product,service'],
                'activity_type' => ['required', 'string', 'max:60'],
                'activity_scope' => ['nullable', Rule::in(array_keys(FiscalActivity::options($data['item_type'] ?? '')))],
                'simples_annex' => ['nullable', 'in:I,II,III,IV,V'],
                'simples_activity_code' => ['nullable', 'prohibited_unless:item_type,service', 'regex:/^[0-9]{1,4}$/'],
                'description' => ['nullable', 'string', 'max:1000'],
                'is_active' => ['required', 'boolean'],
            ])->validate();
            $before = $category->exists ? $this->audit->snapshot($category) : null;
            if ($values['item_type'] === 'product') {
                $values['simples_activity_code'] = null;
            }
            $category->company()->associate($company);
            $category->fill($values);
            if ($category->exists && $category->isDirty(['item_type', 'simples_annex', 'simples_activity_code', 'activity_type', 'activity_scope']) && $this->isCategoryUsed($category)) {
                throw ValidationException::withMessages(['activity_type' => 'Há alíquotas vinculadas. Crie outro enquadramento para alterar a classificação.']);
            }
            $category->save();
            $this->audit->recordModelEvent($category, $before ? 'fiscal_revenue_category.updated' : 'fiscal_revenue_category.created',
                'Cadastro de enquadramento tributário', $before, $this->audit->snapshot($category), $actor->id);

            return $category;
        });
    }

    private function isCategoryUsed(FiscalRevenueCategory $category): bool
    {
        if ($category->rates()->exists()) {
            return true;
        }
        foreach (['products', 'services'] as $table) {
            if (DB::table($table)->where('fiscal_revenue_category_id', $category->id)->exists()) {
                return true;
            }
        }

        return DB::table('fiscal_profiles')->where(function ($query) use ($category) {
            foreach (FiscalActivity::cases() as $activity) {
                $query->orWhere($activity->profileField(), $category->id);
            }
        })->exists();
    }

    public function saveRate(Company $company, User $actor, int $categoryId, array $data, ?int $id = null): FiscalEffectiveRate
    {
        $this->authorize($company, $actor);

        return DB::transaction(function () use ($company, $actor, $categoryId, $data, $id) {
            $dates = Validator::make($data, [
                'fiscal_regime_period_id' => ['required', 'integer'],
                'valid_from' => ['required', 'date_format:Y-m-d'],
                'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
                'reference_period' => ['nullable', 'date_format:Y-m'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ])->validate();
            $period = FiscalRegimePeriod::whereBelongsTo($company)->lockForUpdate()->findOrFail($dates['fiscal_regime_period_id']);
            $category = FiscalRevenueCategory::whereBelongsTo($company)->lockForUpdate()->findOrFail($categoryId);
            $rates = $category->rates()->whereBelongsTo($company);
            $rate = $id === null ? new FiscalEffectiveRate : (clone $rates)->whereBelongsTo($period, 'period')->lockForUpdate()->findOrFail($id);
            if (! $category->is_active && ! $rate->exists) {
                throw ValidationException::withMessages(['valid_from' => 'Reative o enquadramento para cadastrar novas alíquotas.']);
            }
            $end = $dates['valid_until'] ?? null;
            if ($dates['valid_from'] < $period->valid_from->toDateString() || ($period->valid_until && (! $end || $end > $period->valid_until->toDateString()))) {
                throw ValidationException::withMessages(['valid_from' => 'O intervalo inteiro deve estar dentro da vigência do regime selecionado.']);
            }
            if ($rates->when($id, fn ($query) => $query->whereKeyNot($id))
                ->when($end, fn ($query) => $query->where('valid_from', '<=', $end))
                ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $dates['valid_from']))
                ->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['valid_from' => 'Já há alíquotas desse enquadramento no intervalo. Confira o fim da vigência anterior.']);
            }

            $totalIbs = $period->ibs_cbs_regime === IbsCbsRegime::SIMPLES_DAS;
            $rules = [];
            foreach (FiscalEffectiveRate::PERCENTAGES as $key => $label) {
                $requirement = match ($key) {
                    'ibs_rate' => $totalIbs ? 'required' : 'prohibited',
                    'ibs_state_rate', 'ibs_city_rate' => $totalIbs ? 'prohibited' : 'required',
                    'cbs_rate' => 'required',
                    'iss_rate' => $category->item_type === 'service' ? 'nullable' : 'prohibited',
                    'icms_rate' => $category->item_type === 'product' ? 'nullable' : 'prohibited',
                };
                $value = $data[$key] ?? null;
                $data[$key] = is_string($value) && filled($value) ? str_replace(',', '.', trim($value)) : (blank($value) ? null : $value);
                $rules[$key] = [$requirement, 'nullable', 'numeric', 'between:0,100', 'decimal:0,4'];
            }
            $percentages = Validator::make($data, $rules, [], FiscalEffectiveRate::PERCENTAGES)->validate();
            $before = $rate->exists ? $this->audit->snapshot($rate) : null;
            unset($dates['fiscal_regime_period_id']);
            $rate->fill($dates + $percentages);
            $rate->valid_until = $end;
            $rate->company()->associate($company);
            $rate->category()->associate($category);
            $rate->period()->associate($period);
            $rate->created_by ??= $actor->id;
            $rate->updated_by = $actor->id;
            $rate->save();
            $this->audit->recordModelEvent($rate, $before ? 'fiscal_effective_rate.updated' : 'fiscal_effective_rate.created',
                'Parâmetros de alíquotas efetivas', $before, $this->audit->snapshot($rate), $actor->id);

            return $rate;
        });
    }
}
