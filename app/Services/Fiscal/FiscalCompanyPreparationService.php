<?php

namespace App\Services\Fiscal;

use App\Enum\Tax\FiscalActivity;
use App\Enum\Tax\IbsCbsRegime;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRule;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Access\UserAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Inventory of existing configuration, never an emission approval or a data migration. */
final class FiscalCompanyPreparationService
{
    public function canInspect(Company $company, User $actor): bool
    {
        $actor = User::find($actor->id);
        $company = Company::find($company->id);

        return $actor && $company && $actor->isActive() && $company->is_active
            && app(UserAccessService::class)->allows($actor, $company, 'settings.manage');
    }

    public function inspect(Company $company, User $actor, string $date): array
    {
        abort_unless($this->canInspect($company, $actor), 403);
        $company = Company::findOrFail($company->id);
        Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2027-01-01']])->validate();
        $day = CarbonImmutable::parse($date);
        $profile = $company->fiscalProfile()->where('is_active', true)->first();
        $periods = FiscalRegimePeriod::whereBelongsTo($company)->where('valid_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $date))->get();
        $period = $periods->count() === 1 ? $periods->first() : null;
        $report = [
            'date' => $date,
            'profile' => $profile !== null,
            'regime' => $period?->ibs_cbs_regime->description(),
            'regime_valid' => $profile && $period && $period->fiscal_profile_id === $profile->id,
            'configuration_issues' => [],
            'defaults' => [],
            'catalogs' => [],
            'rules' => [],
        ];
        if (! $profile) {
            $report['configuration_issues'][] = 'Cadastre ou ative o Perfil Fiscal antes de definir os padrões.';
        }
        if (! $period) {
            $report['configuration_issues'][] = $periods->isEmpty()
                ? 'Informe uma vigência de regime IBS/CBS que cubra a data consultada. O regime atual não cria histórico automaticamente.'
                : 'Há vigências de regime sobrepostas. Corrija o histórico antes de calcular.';
        } elseif (! $profile || $period->fiscal_profile_id !== $profile->id) {
            $report['configuration_issues'][] = 'A vigência de regime não pertence ao Perfil Fiscal ativo. Revise o histórico.';
        }
        foreach (FiscalActivity::cases() as $activity) {
            $id = $profile?->{$activity->profileField()};
            $message = 'Não informado; itens desta atividade precisam de exceção explícita ou de um padrão.';
            if ($id) {
                try {
                    $category = app(FiscalRevenueCategoryResolver::class)->category($company->id, $id, $activity->itemType(), $activity);
                    $message = $category->code.' — '.$category->name;
                } catch (ValidationException $exception) {
                    $message = $exception->validator->errors()->first();
                }
            }
            $report['defaults'][] = ['activity' => $activity->label(), 'category' => $message];
        }

        foreach (['product', 'service'] as $type) {
            $report['catalogs'][$type] = $this->catalog($company, $day, $type);
        }
        foreach (['nfe', 'nfse'] as $type) {
            $report['rules'][$type] = FiscalRule::whereBelongsTo($company)->where('fiscal_profile_id', $profile?->id)
                ->where('document_type', $type)->where('is_active', true)->whereNotNull('ibs_cbs_source')
                ->when($period, fn ($query) => $query->where('tax_regime', $period->tax_regime->value))
                ->where(fn ($query) => $query->whereNull('valid_from')->orWhere('valid_from', '<=', $date))
                ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $date))->count();
        }

        return $report;
    }

    public function pendingIds(Company $company, User $actor, string $date, string $type): array
    {
        abort_unless($this->canInspect($company, $actor), 403);
        Validator::make(compact('date', 'type'), [
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2027-01-01'],
            'type' => ['required', 'in:product,service'],
        ])->validate();

        return $this->catalog($company, CarbonImmutable::parse($date), $type, true)['pending'];
    }

    private function catalog(Company $company, CarbonImmutable $day, string $type, bool $collectIds = false): array
    {
        $model = $type === 'product' ? Product::class : Service::class;
        $summary = ['total' => 0, 'resolved' => 0, 'profile' => 0, 'item' => 0, 'issues' => [], 'rate_reviews' => []];
        if ($collectIds) {
            $summary['pending'] = [];
        }
        $query = $model::whereBelongsTo($company)->where('is_active', true);
        if ($type === 'product') {
            $query->where('is_invoiceable', true);
        }
        $query->chunkById(500, function ($records) use ($company, $day, $type, &$summary) {
            $document = new FiscalDocument(['company_id' => $company->id, 'document_type' => $type === 'product' ? 'nfe' : 'nfse',
                'issued_at' => $day, 'service_provided_at' => $day]);
            $document->setRelation('company', $company);
            $items = $records->map(fn ($record) => new FiscalDocumentItem([$type.'_id' => $record->id]));
            $data = new FiscalResolutionData($document, $items);
            $rates = $data->rates->filter(fn ($rate) => $rate->valid_from->toDateString() <= $day->toDateString()
                && ($rate->valid_until === null || $rate->valid_until->toDateString() >= $day->toDateString()))
                ->groupBy('fiscal_revenue_category_id');
            foreach ($records as $record) {
                $summary['total']++;
                try {
                    $resolved = app(FiscalRevenueCategoryResolver::class)->resolve($company, $record, date: $day, data: $data);
                    $summary['resolved']++;
                    $summary[$resolved['source']]++;
                    $category = $resolved['category'];
                    $matches = $rates->get($category->id, collect());
                    $fields = $data->period?->ibs_cbs_regime === IbsCbsRegime::SIMPLES_DAS
                        ? ['ibs_rate', 'cbs_rate'] : ['ibs_state_rate', 'ibs_city_rate', 'cbs_rate'];
                    if ($matches->count() !== 1 || collect($fields)->contains(fn ($field) => $matches->first()?->{$field} === null)) {
                        // An exempt/no-calculation rule may legitimately need no percentage.
                        $summary['rate_reviews'][$category->id] = $category->code.' — '.$category->name;
                    }
                } catch (ValidationException $exception) {
                    if (isset($summary['pending'])) {
                        $summary['pending'][] = $record->getKey();
                    }
                    foreach ($exception->errors() as $messages) {
                        foreach ($messages as $message) {
                            $summary['issues'][$message] = ($summary['issues'][$message] ?? 0) + 1;
                        }
                    }
                }
            }
        });

        return $summary;
    }
}
