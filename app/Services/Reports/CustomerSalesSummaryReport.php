<?php

namespace App\Services\Reports;

use App\Enum\Requisition\Status;
use App\Enum\ServiceOrder\State;
use App\Models\Company;
use App\Models\Requisition;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CustomerSalesSummaryReport
{
    public function canExport(?User $user, ?Company $company): bool
    {
        $access = app(CompanyAuthorization::class);
        if (! $user || ! $company || ! $user->isActive() || ! $company->is_active || ! $access->membership($user, $company)) {
            return false;
        }

        if (! $access->isManaged($user, $company)) {
            return true;
        }

        foreach (['service_orders.view', 'service_orders.export', 'requisitions.view', 'requisitions.export'] as $permission) {
            if (! $access->allows($user, $company, $permission)) {
                return false;
            }
        }

        return true;
    }

    public function build(Company $company, User $user, array $data): array
    {
        abort_unless($this->canExport($user, $company), 403);

        $parts = is_string($data['date_range'] ?? null) ? explode(' - ', $data['date_range']) : [];
        $validated = Validator::make([
            'date_range' => $data['date_range'] ?? null,
            'start' => count($parts) === 2 ? $parts[0] : null,
            'end' => count($parts) === 2 ? $parts[1] : null,
            'statuses' => $data['statuses'] ?? null,
        ], [
            'date_range' => ['required', 'string'],
            'start' => ['required', 'date_format:d/m/Y'],
            'end' => ['required', 'date_format:d/m/Y', 'after_or_equal:start'],
            'statuses' => ['required', 'array', 'min:1'],
            'statuses.*' => ['required', Rule::in(array_keys(State::toSelectArray()))],
        ], [], ['start' => 'início do período', 'end' => 'fim do período', 'statuses' => 'status'])->validate();

        $start = Carbon::createFromFormat('!d/m/Y', $validated['start'])->toDateString();
        $end = Carbon::createFromFormat('!d/m/Y', $validated['end'])->toDateString();
        $states = array_map(fn (string $value) => State::from($value), $validated['statuses']);
        $requisitionStatuses = array_map(fn (State $state) => constant(Status::class.'::'.$state->name)->value, $states);
        $access = app(CompanyAuthorization::class);
        $rows = [];

        foreach ([
            ['model' => ServiceOrder::class, 'module' => 'service_orders', 'date' => 'order_date', 'statuses' => $validated['statuses'], 'prefix' => 'orders'],
            ['model' => Requisition::class, 'module' => 'requisitions', 'date' => 'sale_date', 'statuses' => $requisitionStatuses, 'prefix' => 'requisitions'],
        ] as $definition) {
            $query = $definition['model']::query()
                ->where('company_id', $company->id)
                ->whereDate($definition['date'], '>=', $start)
                ->whereDate($definition['date'], '<=', $end)
                ->whereIn('status', $definition['statuses'])
                ->with('customer:id,name,document_number')
                ->withSum('items as report_items_total', 'total_amount');

            if ($access->isManaged($user, $company)) {
                foreach (['view', 'export'] as $action) {
                    $access->scopeQuery($query, $user, $company, $definition['module'].'.'.$action);
                }
            }

            foreach ($query->lazyById(500) as $record) {
                $key = $record->customer_id ?? 'unknown';
                $rows[$key] ??= [
                    'customer_name' => $record->customer?->name ?? 'Cliente não informado',
                    'customer_document' => $record->customer?->document_number ?? '',
                    'orders_count' => 0,
                    'orders_amount' => 0,
                    'requisitions_count' => 0,
                    'requisitions_amount' => 0,
                    'total_amount' => 0,
                ];
                // Item totals are stored in cents. Do not include linked requisitions in the order amount.
                $amount = (int) $record->report_items_total;
                if ($record instanceof ServiceOrder) {
                    $amount += (int) round((float) $record->travel_value * 100);
                }
                $rows[$key][$definition['prefix'].'_count']++;
                $rows[$key][$definition['prefix'].'_amount'] += $amount;
                $rows[$key]['total_amount'] += $amount;
            }
        }

        $rows = collect($rows)->sortBy('customer_name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $totals = [];
        foreach (['orders_count', 'orders_amount', 'requisitions_count', 'requisitions_amount', 'total_amount'] as $column) {
            $totals[$column] = $rows->sum($column);
        }

        return [
            'companyName' => $company->name,
            'period' => $data['date_range'],
            'statuses' => implode(', ', array_map(fn (State $state) => $state->description(), $states)),
            'generatedAt' => now()->format('d/m/Y H:i'),
            'generatedBy' => $user->name,
            'rows' => $rows->all(),
            'totals' => $totals,
        ];
    }
}
