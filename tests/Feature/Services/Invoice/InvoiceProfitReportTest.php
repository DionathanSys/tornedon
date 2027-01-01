<?php

namespace Tests\Feature\Services\Invoice;

use App\Enum\Invoice\Status;
use App\Enum\Requisition\Status as RequisitionStatus;
use App\Enum\ServiceOrder\State;
use App\Filament\Clusters\Financial\Resources\Invoices\Pages\EditInvoice;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderItem;
use App\Models\User;
use App\Services\Invoice\InvoiceCompositionService;
use App\Services\Invoice\InvoiceDiscountService;
use App\Services\Invoice\InvoiceProfitReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceProfitReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_deducts_item_costs_discounts_and_separate_taxes_without_writes(): void
    {
        [$invoice, , $item] = $this->draft();
        $productItem = $invoice->requisitions()->firstOrFail()->items()->firstOrFail();
        app(InvoiceDiscountService::class)->apply($invoice, 90, ['service_order:'.$item->id => 100, 'requisition:'.$productItem->id => 0], null, $invoice->created_by);
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $report = app(InvoiceProfitReportService::class)->build($invoice->fresh(), 10, 5);

        $this->assertSame(20000, $report['products']['revenue']);
        $this->assertSame(8000, $report['products']['cost']);
        $this->assertSame(2000, $report['products']['tax']);
        $this->assertSame(10000, $report['products']['profit']);
        $this->assertSame(86000, $report['services']['revenue']);
        $this->assertSame(30000, $report['services']['cost']);
        $this->assertSame(4300, $report['services']['tax']);
        $this->assertSame(51700, $report['services']['profit']);
        $this->assertSame(61700, $report['totals']['profit']);
        $this->assertSame(0, $report['totals']['missing_cost']);
        $this->assertSame((int) round($invoice->fresh()->total_amount * 100), $report['totals']['revenue']);
        $this->assertSame([], $writes);
        $this->assertSame(0, app(InvoiceProfitReportService::class)->build($invoice->fresh())['totals']['tax']);
        $this->assertStringStartsWith('%PDF', Pdf::loadView('pdf.invoice-profit-report', compact('report'))->setPaper('a4', 'landscape')->output());
    }

    public function test_confirmed_report_uses_frozen_items_and_costs_even_after_source_changes(): void
    {
        [$invoice, $order, $item] = $this->draft();
        $confirmation = app(InvoiceCompositionService::class)->capture($invoice, $invoice->created_by);
        $invoice->update(['status' => Status::CONFIRMED]);
        $this->assertSame(30000, collect($confirmation->sources)->firstWhere('source_type', 'service_order')->snapshot['items'][0]['unit_cost']);
        $invoice->update(['status' => Status::CANCELLED]);
        $order->update(['invoice_id' => null, 'status' => State::CLOSED]);
        $item->update(['unit_price' => 2000, 'unit_cost' => 900]);

        $report = app(InvoiceProfitReportService::class)->build($invoice->fresh(), 10, 5);
        $this->assertSame(95000, $report['services']['revenue']);
        $this->assertSame(30000, $report['services']['cost']);
    }

    public function test_old_confirmations_use_original_item_costs_and_flag_unavailable_costs(): void
    {
        [$invoice] = $this->draft();
        $confirmation = app(InvoiceCompositionService::class)->capture($invoice, $invoice->created_by);
        foreach ($confirmation->sources as $source) {
            $snapshot = $source->snapshot;
            foreach ($snapshot['items'] as &$item) {
                unset($item['unit_cost']);
            }
            unset($item);
            DB::table('invoice_sources')->where('id', $source->id)->update(['snapshot' => json_encode($snapshot)]);
        }
        $invoice->update(['status' => Status::CONFIRMED]);
        $report = app(InvoiceProfitReportService::class)->build($invoice->fresh(), 10, 5);
        $this->assertSame(38000, $report['totals']['cost']);
    }

    public function test_rates_outside_allowed_range_are_rejected(): void
    {
        [$invoice] = $this->draft();
        $this->expectException(ValidationException::class);
        app(InvoiceProfitReportService::class)->build($invoice, -1, 101);
    }

    public function test_missing_cost_and_tax_rounding_are_visible_without_using_current_catalog_cost(): void
    {
        [$invoice, , $item] = $this->draft();
        $item->update(['unit_price' => 0.11, 'discount_amount' => 0, 'unit_cost' => null]);
        $report = app(InvoiceProfitReportService::class)->build($invoice, 0, 5);
        $row = collect($report['rows'])->firstWhere('description', $item->service->name);
        $this->assertSame(11, $row['revenue']);
        $this->assertSame(1, $row['tax']);
        $this->assertSame(10, $row['profit']);
        $this->assertFalse($row['missing_cost']);
        $this->assertSame(0, $report['services']['missing_cost']);
        $this->assertStringNotContainsString('O lucro pode estar superestimado', view('filament.financial.invoice-profit-report', compact('report'))->render());
        $this->assertStringNotContainsString('Não informado*', view('pdf.partials.invoice-profit-report', compact('report'))->render());

        $invoice->requisitions()->firstOrFail()->items()->firstOrFail()->update(['unit_cost' => 0]);
        $report = app(InvoiceProfitReportService::class)->build($invoice->fresh(), 0, 5);
        $this->assertSame(1, $report['products']['missing_cost']);
        $this->assertSame(0, $report['services']['missing_cost']);
        $this->assertStringContainsString('O lucro pode estar superestimado', view('filament.financial.invoice-profit-report', compact('report'))->render());
    }

    public function test_sources_from_another_company_are_excluded(): void
    {
        [$invoice] = $this->draft();
        $foreignOrder = ServiceOrder::factory()->create(['travel_value' => 999]);
        // Simulate an inconsistent legacy link, bypassing the model's own tenant guard.
        DB::table('service_orders')->where('id', $foreignOrder->id)->update(['invoice_id' => $invoice->id]);
        $this->assertNotSame($invoice->company_id, $foreignOrder->company_id);
        $report = app(InvoiceProfitReportService::class)->build($invoice, 0, 0);
        $this->assertSame(115000, $report['totals']['revenue']);
        $this->assertCount(3, $report['rows']);
    }

    public function test_modal_previews_downloads_and_resets_rates_when_reopened(): void
    {
        [$invoice] = $this->draft();
        $user = User::findOrFail($invoice->created_by);
        $user->companies()->syncWithoutDetaching([$invoice->company_id => ['role' => 'owner', 'is_active' => true]]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($invoice->company);

        Livewire::test(EditInvoice::class, ['record' => (string) $invoice->id])
            ->mountAction('invoiceProfitReport')
            ->assertMountedActionModalSee('Resumo do resultado')
            ->setActionData(['product_rate' => 10, 'service_rate' => 5])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertFileDownloaded('lucro-fatura-'.$invoice->id.'.pdf')
            ->mountAction('invoiceProfitReport')
            ->assertActionDataSet(['product_rate' => 0, 'service_rate' => 0]);
    }

    private function draft(): array
    {
        $order = ServiceOrder::factory()->create(['status' => State::CLOSED, 'travel_value' => 50]);
        $invoice = Invoice::create(['company_id' => $order->company_id, 'customer_id' => $order->customer_id, 'invoice_number' => 'PROFIT-1', 'invoice_date' => today(), 'status' => Status::PENDING, 'created_by' => $order->created_by]);
        User::findOrFail($invoice->created_by)->companies()->syncWithoutDetaching([$invoice->company_id => ['role' => 'owner', 'is_active' => true]]);
        $order->update(['invoice_id' => $invoice->id, 'status' => State::INVOICED]);
        $service = Service::factory()->create(['company_id' => $invoice->company_id]);
        $item = ServiceOrderItem::create(['service_order_id' => $order->id, 'service_id' => $service->id, 'quantity' => 1, 'unit_price' => 1000, 'unit_cost' => 300, 'discount_amount' => 100, 'created_by' => $invoice->created_by]);
        $requisition = Requisition::create(['company_id' => $invoice->company_id, 'customer_id' => $invoice->customer_id, 'number' => 'REQ-PROFIT', 'sale_date' => today(), 'status' => RequisitionStatus::INVOICED, 'invoice_id' => $invoice->id, 'created_by' => $invoice->created_by]);
        $product = Product::factory()->create(['company_id' => $invoice->company_id]);
        RequisitionItem::create(['requisition_id' => $requisition->id, 'product_id' => $product->id, 'unit_of_measure' => $product->unit->value, 'quantity' => 2, 'unit_price' => 100, 'unit_cost' => 40, 'created_by' => $invoice->created_by]);

        return [$invoice, $order, $item];
    }
}
