<?php

namespace App\Services\ServiceOrder;

use App\Enum\Partner\Type;
use App\Models\Partner;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ChangeServiceOrderCustomerService
{
    public function customersForCompany(int $companyId): Builder
    {
        return Partner::query()->whereHas('companies', fn (Builder $query): Builder => $query
            ->where('company_id', $companyId)
            ->where('company_partner.is_active', true)
            ->whereJsonContains('company_partner.type', Type::CUSTOMER->value));
    }

    public function customerRules(int $companyId): array
    {
        return [
            'required',
            'integer',
            function (string $attribute, mixed $value, Closure $fail) use ($companyId): void {
                if (! $this->customersForCompany($companyId)->whereKey($value)->exists()) {
                    $fail('Selecione um cliente vinculado à empresa atual.');
                }
            },
        ];
    }

    public function change(ServiceOrder $order, int $customerId, User $actor): ServiceOrder
    {
        abort_unless($actor->isActive() && $actor->isSuperAdmin() && $actor->canAccessTenant($order->company), 403);

        return DB::transaction(function () use ($order, $customerId, $actor): ServiceOrder {
            $locked = ServiceOrder::query()
                ->where('company_id', $order->company_id)
                ->lockForUpdate()
                ->findOrFail($order->id);

            Validator::make(['customer_id' => $customerId], [
                'customer_id' => $this->customerRules($locked->company_id),
            ])->validate();

            $audit = app(AuditRecorder::class);
            $before = $audit->snapshot($locked);

            $locked->update([
                'customer_id' => $customerId,
                'equipment_id' => null,
                'entry_mileage' => null,
                'updated_by' => $actor->id,
            ]);

            $audit->recordModelEvent(
                $locked,
                'service_order.customer_changed',
                "Cliente da ordem de serviço #{$locked->number} alterado",
                $before,
                $audit->snapshot($locked),
                $actor->id,
            );

            return $locked;
        });
    }
}
