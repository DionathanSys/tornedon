<?php

namespace Tests\Feature\Filament;

use App\Filament\Clusters\Sales\Resources\ServiceOrders\Pages\ListServiceOrders;
use App\Models\ServiceOrder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiceOrderPdfExportLimitTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('selectionSizes')]
    public function test_simple_pdf_export_enforces_the_25_record_limit(int $count, bool $allowed): void
    {
        $first = ServiceOrder::factory()->create();
        $user = $first->createdBy;
        $user->companies()->attach($first->company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($first->company);
        $orders = ServiceOrder::factory()->count($count - 1)->create([
            'company_id' => $first->company_id,
            'created_by' => $user->id,
            'customer_id' => $first->customer_id,
        ])->prepend($first);

        $page = Livewire::test(ListServiceOrders::class)
            ->set('activeTab', 'all')
            ->selectTableRecords($orders->modelKeys())
            ->callAction(TestAction::make('exportSelectedServiceOrdersPdf')->table()->bulk(), data: ['columns' => ['number']])
            ->assertHasNoActionErrors();

        if ($allowed) {
            $page->assertFileDownloaded();
        } else {
            $page->assertNoFileDownloaded()
                ->assertNotified('Selecione no máximo 25 registros para exportar em PDF.');
        }
    }

    public static function selectionSizes(): array
    {
        return [
            '25 registros permitidos' => [25, true],
            '26 registros bloqueados' => [26, false],
        ];
    }
}
