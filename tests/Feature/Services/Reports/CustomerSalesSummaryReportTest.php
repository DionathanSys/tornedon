<?php

namespace Tests\Feature\Services\Reports;

use App\Enum\Requisition\Status;
use App\Enum\ServiceOrder\State;
use App\Filament\Clusters\Sales\Resources\Requisitions\Pages\ListRequisitions;
use App\Filament\Clusters\Sales\Resources\ServiceOrders\Pages\ListServiceOrders;
use App\Models\CompanyRole;
use App\Models\CompanyRoleAssignment;
use App\Models\Partner;
use App\Models\Product;
use App\Models\Requisition;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Services\Reports\CustomerSalesSummaryReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CustomerSalesSummaryReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_consolidates_by_customer_without_double_counting_linked_requisitions(): void
    {
        $order = $this->order();
        $order->update(['travel_value' => 12.34]);
        DB::table('service_order_items')->insert([
            'service_order_id' => $order->id, 'service_id' => Service::factory()->create()->id,
            'quantity' => 2, 'unit_price' => 10000, 'discount_amount' => 1500,
        ]);
        $requisition = $this->requisition($order);
        DB::table('requisition_items')->insert([
            'requisition_id' => $requisition->id, 'product_id' => Product::factory()->create()->id,
            'unit_of_measure' => 'UN', 'quantity' => 3, 'unit_price' => 5000, 'discount_amount' => 1000,
        ]);
        ServiceOrder::factory()->create([
            'company_id' => $order->company_id, 'customer_id' => Partner::factory()->create(['name' => 'Outro cliente'])->id,
            'order_date' => '2026-01-31', 'travel_value' => 25,
        ]);

        $report = $this->build($order);
        $this->assertCount(2, $report['rows']);
        $row = collect($report['rows'])->firstWhere('customer_name', $order->customer->name);
        $this->assertSame(1, $row['orders_count']);
        $this->assertSame(19734, $row['orders_amount']);
        $this->assertSame(1, $row['requisitions_count']);
        $this->assertSame(14000, $row['requisitions_amount']);
        $this->assertSame(33734, $row['total_amount']);
        $this->assertEquals(36234, $report['totals']['total_amount']);
        $this->assertSame(2, $report['totals']['orders_count']);

        $pdf = Pdf::loadView('pdf.customer-sales-summary', compact('report'))->setPaper('a4', 'landscape')->output();
        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_it_filters_each_document_by_its_own_date_status_and_company(): void
    {
        $order = $this->order();
        $this->requisition($order, ['sale_date' => '2026-02-01']);
        $this->requisition($order, ['status' => Status::INVOICED]);
        $this->requisition($order, ['sale_date' => '2026-01-31', 'status' => Status::CLOSED]);
        foreach ([['order_date' => '2025-12-31'], ['order_date' => '2026-02-01'], ['status' => State::CANCELLED]] as $attributes) {
            ServiceOrder::factory()->create(array_merge([
                'company_id' => $order->company_id, 'customer_id' => $order->customer_id, 'order_date' => '2026-01-15',
            ], $attributes));
        }
        ServiceOrder::factory()->create(['order_date' => '2026-01-01']);

        $report = $this->build($order);
        $this->assertCount(1, $report['rows']);
        $this->assertSame(1, $report['totals']['orders_count']);
        $this->assertSame(1, $report['totals']['requisitions_count']);
        $invoiced = $this->build($order, ['statuses' => [State::INVOICED->value]]);
        $this->assertSame(0, $invoiced['totals']['orders_count']);
        $this->assertSame(1, $invoiced['totals']['requisitions_count']);
    }

    public function test_role_scopes_are_applied_and_export_permission_is_required_for_both_modules(): void
    {
        $order = $this->order();
        $user = $order->createdBy;
        $user->companies()->updateExistingPivot($order->company_id, ['access_mode' => 'roles']);
        $role = CompanyRole::query()->create([
            'company_id' => $order->company_id, 'name' => 'Exportador', 'is_active' => true, 'panels' => ['admin'],
            'permissions' => [
                'service_orders.view' => 'company', 'service_orders.export' => 'own',
                'requisitions.view' => 'own', 'requisitions.export' => 'company',
            ],
        ]);
        CompanyRoleAssignment::query()->create([
            'company_id' => $order->company_id, 'user_id' => $user->id,
            'company_role_id' => $role->id, 'is_active' => true, 'granted_by' => $user->id,
        ]);
        ServiceOrder::factory()->create(['company_id' => $order->company_id, 'order_date' => '2026-01-15']);
        $this->requisition($order);
        $this->requisition($order, ['created_by' => User::factory()->create()->id]);
        $report = $this->build($order);
        $this->assertSame(1, $report['totals']['orders_count']);
        $this->assertSame(1, $report['totals']['requisitions_count']);
        $role->update(['permissions' => ['service_orders.view' => 'company', 'service_orders.export' => 'company']]);
        $this->assertFalse(app(CustomerSalesSummaryReport::class)->canExport($user, $order->company));
        $this->expectException(HttpException::class);
        $this->build($order);
    }

    public function test_export_requires_active_company_membership(): void
    {
        $order = $this->order();
        $service = app(CustomerSalesSummaryReport::class);
        $this->assertFalse($service->canExport(User::factory()->create(), $order->company));
        $order->createdBy->companies()->updateExistingPivot($order->company_id, ['is_active' => false]);
        $this->assertFalse($service->canExport($order->createdBy, $order->company));
        $this->expectException(HttpException::class);
        $this->build($order);
    }

    #[DataProvider('invalidFilters')]
    public function test_it_rejects_invalid_filters(array $filters): void
    {
        $order = $this->order();
        $this->expectException(ValidationException::class);
        $this->build($order, $filters);
    }

    public static function invalidFilters(): array
    {
        return [
            [['date_range' => '31/02/2026 - 31/03/2026']],
            [['date_range' => '31/01/2026 - 01/01/2026']],
            [['date_range' => 'invalid']],
            [['statuses' => []]],
            [['statuses' => ['invalid']]],
        ];
    }

    #[DataProvider('pages')]
    public function test_action_downloads_pdf_and_notifies_when_no_records_match(string $page): void
    {
        $order = $this->order();
        $this->actingAs($order->createdBy);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($order->company);

        Livewire::test($page)
            ->callAction('exportCustomerSalesSummary', data: $this->filters())
            ->assertHasNoActionErrors()
            ->assertFileDownloaded();

        Livewire::test($page)
            ->callAction('exportCustomerSalesSummary', data: $this->filters(['statuses' => [State::CANCELLED->value]]))
            ->assertHasNoActionErrors()
            ->assertNoFileDownloaded()
            ->assertNotified('Nenhum registro encontrado para o período e os status selecionados.');
    }

    public static function pages(): array
    {
        return [[ListServiceOrders::class], [ListRequisitions::class]];
    }

    private function order(): ServiceOrder
    {
        $order = ServiceOrder::factory()->create(['order_date' => '2026-01-01']);
        $order->createdBy->companies()->attach($order->company, ['role' => 'admin', 'is_active' => true]);

        return $order;
    }

    private function requisition(ServiceOrder $order, array $attributes = []): Requisition
    {
        return Requisition::withoutEvents(fn () => Requisition::query()->create(array_merge([
            'number' => 'REQ-'.uniqid(), 'company_id' => $order->company_id, 'customer_id' => $order->customer_id,
            'service_order_id' => $order->id, 'sale_date' => '2026-01-01', 'status' => Status::OPEN,
            'created_by' => $order->created_by,
        ], $attributes)));
    }

    private function filters(array $overrides = []): array
    {
        return array_merge(['date_range' => '01/01/2026 - 31/01/2026', 'statuses' => [State::OPEN->value, State::CLOSED->value]], $overrides);
    }

    private function build(ServiceOrder $order, array $overrides = []): array
    {
        return app(CustomerSalesSummaryReport::class)->build($order->company, $order->createdBy, $this->filters($overrides));
    }
}
