<?php

namespace App\Services\Fiscal;

use App\Enum\Tax\IbsCbsRegime;
use App\Models\Company;
use App\Models\FiscalRegimePeriod;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use App\Services\Audit\AuditRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class FiscalRegimePeriodService
{
    public function __construct(private CompanyAuthorization $access, private AuditRecorder $audit) {}

    public function save(Company $company, User $actor, array $data, ?int $id = null): FiscalRegimePeriod
    {
        abort_unless($actor->canAccessTenant($company) && (! $this->access->requiresRoleAuthorization($actor, $company)
            || $this->access->allows($actor, $company, 'settings.manage')), 403);

        return DB::transaction(function () use ($company, $actor, $data, $id) {
            // Serializar também a inclusão do primeiro período, quando não há linhas para bloquear.
            $profile = $company->fiscalProfile()->where('is_active', true)->lockForUpdate()->firstOrFail();
            $periods = $profile->regimePeriods()->whereBelongsTo($company);
            $period = $id === null ? new FiscalRegimePeriod : (clone $periods)->lockForUpdate()->findOrFail($id);
            $regime = $period->tax_regime ?? $profile->tax_regime;
            $values = Validator::make($data, [
                'ibs_cbs_regime' => ['required', Rule::in(array_keys(IbsCbsRegime::optionsFor($regime)))],
                'valid_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:2027-01-01'],
                'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
                'notes' => ['nullable', 'string', 'max:1000', Rule::requiredIf(($data['ibs_cbs_regime'] ?? null) === IbsCbsRegime::IBS_REGULAR_CBS_DAS->value)],
            ], [
                'ibs_cbs_regime.in' => 'Forma de recolhimento incompatível com o regime tributário.',
                'notes.required' => 'Informe o fundamento do IBS regular com CBS no DAS.',
            ])->validate();

            $end = $values['valid_until'] ?? null;
            if ($periods->when($id !== null, fn ($query) => $query->whereKeyNot($id))
                ->when($end, fn ($query) => $query->where('valid_from', '<=', $end))
                ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $values['valid_from']))
                ->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['valid_from' => 'Já existe uma vigência nesse intervalo. Ajuste o término do período anterior.']);
            }

            $before = $period->exists ? $this->audit->snapshot($period) : null;
            $period->fill($values);
            $period->valid_until = $end;
            if ($period->exists && $period->rates()->whereBelongsTo($company)->lockForUpdate()->get()->contains(
                fn ($rate) => $period->isDirty('ibs_cbs_regime') || $rate->valid_from < $period->valid_from
                    || ($period->valid_until && (! $rate->valid_until || $rate->valid_until > $period->valid_until))
            )) {
                throw ValidationException::withMessages(['valid_from' => 'Existem alíquotas vinculadas. Preserve o regime e ajuste primeiro as datas das alíquotas.']);
            }
            if (! $period->exists) {
                $period->company()->associate($company);
                $period->fiscalProfile()->associate($profile);
                $period->tax_regime = $regime;
                $period->created_by = $actor->id;
            }
            $period->updated_by = $actor->id;
            $period->save();
            $this->audit->recordModelEvent($period, $before ? 'fiscal_regime_period.updated' : 'fiscal_regime_period.created',
                $before ? 'Vigência de IBS/CBS atualizada' : 'Vigência de IBS/CBS cadastrada',
                $before, $this->audit->snapshot($period), $actor->id);

            return $period;
        });
    }
}
