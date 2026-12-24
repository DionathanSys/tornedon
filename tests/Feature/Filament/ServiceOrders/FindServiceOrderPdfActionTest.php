<?php

namespace Tests\Feature\Filament\ServiceOrders;

use App\Enum\Equipment\Type;
use App\Filament\Clusters\Sales\Resources\ServiceOrders\Pages\ListServiceOrders;
use App\Filament\Mobile\Resources\MobileServiceOrders\Pages\ListMobileServiceOrders;
use App\Filament\Operation\Pages\ServiceOrders\ServiceOrderQueue;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Services\ServiceOrder\ServiceOrderService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FindServiceOrderPdfActionTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('panels')]
    public function test_lookup_updates_while_typing_and_downloads_the_matching_order(string $panel, string $page): void
    {
        [$company, $user] = $this->preparePanel($panel);
        $order = ServiceOrder::factory()->create(['company_id' => $company->id, 'number' => '00123', 'created_by' => $user->id]);
        $equipment = Equipment::query()->create(['company_id' => $company->id, 'owner_id' => $order->customer_id, 'name' => 'Compressor de teste', 'type' => Type::OTHER, 'serial_number' => 'SER-123', 'created_by' => $user->id]);
        $order->update(['equipment_id' => $equipment->id]);

        $this->mock(ServiceOrderService::class)->shouldReceive('pdf')->once()
            ->withArgs(fn (ServiceOrder $found, int $userId, bool $photos): bool => $found->is($order) && $userId === $user->id && ! $photos)
            ->andReturn(base64_encode('%PDF-1.4 test'));

        Livewire::test($page)
            ->assertActionExists('findServiceOrderPdf')
            ->mountAction('findServiceOrderPdf')
            ->set('mountedActions.0.data.number', '123')
            ->assertMountedActionModalSee('Ordem de serviço encontrada.')
            ->assertMountedActionModalSee($order->customer->name)
            ->assertMountedActionModalSee('Compressor de teste')
            ->assertMountedActionModalSee('SER-123')
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertFileDownloaded('ordem-servico-00123.pdf');
    }

    #[DataProvider('panels')]
    public function test_lookup_does_not_expose_other_tenants_and_clears_previous_result(string $panel, string $page): void
    {
        [$company, $user] = $this->preparePanel($panel);
        $local = ServiceOrder::factory()->create(['company_id' => $company->id, 'number' => 'LOCAL', 'created_by' => $user->id]);
        $foreign = ServiceOrder::factory()->create(['number' => 'FOREIGN']);
        $this->mock(ServiceOrderService::class)->shouldNotReceive('pdf');

        Livewire::test($page)
            ->mountAction('findServiceOrderPdf')
            ->set('mountedActions.0.data.number', 'LOCAL')
            ->assertMountedActionModalSee($local->customer->name)
            ->set('mountedActions.0.data.number', 'FOREIGN')
            ->assertMountedActionModalSee('Ordem de serviço não encontrada.')
            ->assertMountedActionModalDontSee($local->customer->name)
            ->assertMountedActionModalDontSee($foreign->customer->name)
            ->callMountedAction()
            ->assertHasActionErrors(['number']);
    }

    #[DataProvider('panels')]
    public function test_download_button_tracks_the_lookup_result(string $panel, string $page): void
    {
        [$company, $user] = $this->preparePanel($panel);
        ServiceOrder::factory()->create(['company_id' => $company->id, 'number' => '00123', 'created_by' => $user->id]);

        $component = Livewire::test($page)->mountAction('findServiceOrderPdf');
        $this->assertTrue($component->instance()->getMountedAction()->getModalSubmitAction()->isDisabled());

        $component->set('mountedActions.0.data.number', '123');
        $this->assertFalse($component->instance()->getMountedAction()->getModalSubmitAction()->isDisabled());

        $component->set('mountedActions.0.data.number', 'INEXISTENTE');
        $this->assertTrue($component->instance()->getMountedAction()->getModalSubmitAction()->isDisabled());

        $component->set('mountedActions.0.data.number', '00123');
        $this->assertFalse($component->instance()->getMountedAction()->getModalSubmitAction()->isDisabled());

        $component->set('mountedActions.0.data.number', '');
        $this->assertTrue($component->instance()->getMountedAction()->getModalSubmitAction()->isDisabled());
    }

    private function preparePanel(string $panel): array
    {
        /** @var User $user */
        $user = User::factory()->create();
        $company = Company::factory()->create(['created_by' => $user->id]);
        $user->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel($panel);
        Filament::setTenant($company);

        return [$company, $user];
    }

    public static function panels(): array
    {
        return [
            'admin' => ['admin', ListServiceOrders::class],
            'mobile' => ['mobile', ListMobileServiceOrders::class],
            'operation' => ['operation', ServiceOrderQueue::class],
        ];
    }
}
