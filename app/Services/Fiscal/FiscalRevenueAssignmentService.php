<?php

namespace App\Services\Fiscal;

use App\Enum\Tax\FiscalActivity;
use App\Models\Company;
use App\Models\FiscalProfile;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use App\Services\Audit\AuditRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class FiscalRevenueAssignmentService
{
    public function __construct(private CompanyAuthorization $access, private AuditRecorder $audit) {}

    public function canManage(User $actor, Company $company): bool
    {
        return $actor->canAccessTenant($company) && (! $this->access->requiresRoleAuthorization($actor, $company)
            || $this->access->allows($actor, $company, 'settings.manage'));
    }

    public function saveDefaults(Company $company, User $actor, array $data): FiscalProfile
    {
        abort_unless($this->canManage($actor, $company), 403);

        return DB::transaction(function () use ($company, $actor, $data) {
            $profile = $company->fiscalProfile()->where('is_active', true)->lockForUpdate()->firstOrFail();
            $rules = [];
            foreach (FiscalActivity::cases() as $activity) {
                $rules[$activity->profileField()] = ['nullable', 'integer'];
            }
            $values = Validator::make($data, $rules)->validate();
            $before = $this->audit->snapshot($profile, array_keys($rules));
            $profile->fill($values);
            $profile->updated_by = $actor->id;
            $profile->save();
            $this->audit->recordModelEvent($profile, 'fiscal_revenue_defaults.updated', 'Enquadramentos padrões atualizados',
                $before, $this->audit->snapshot($profile, array_keys($rules)), $actor->id);

            return $profile;
        });
    }

    public function assignBulk(Company $company, User $actor, string $type, array $ids, ?int $categoryId): int
    {
        abort_unless($this->canManage($actor, $company), 403);
        abort_unless(in_array($type, ['product', 'service'], true), 422);
        $ids = array_unique($ids);

        return DB::transaction(function () use ($company, $actor, $type, $ids, $categoryId) {
            $model = $type === 'product' ? Product::class : Service::class;
            $records = $model::whereBelongsTo($company)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($records->count() !== count($ids)) {
                throw ValidationException::withMessages(['fiscal_revenue_category_id' => 'Um dos itens não está disponível nesta empresa.']);
            }
            if ($categoryId !== null) {
                app(FiscalRevenueCategoryResolver::class)->category($company->id, $categoryId, $type);
            }
            foreach ($records as $record) {
                Gate::forUser($actor)->authorize('update', $record);
                $record->update(['fiscal_revenue_category_id' => $categoryId, 'updated_by' => $actor->id]);
            }

            return $records->count();
        });
    }
}
