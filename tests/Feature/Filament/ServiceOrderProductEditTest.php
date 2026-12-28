<?php

namespace Tests\Feature\Filament;

use App\Enum\Requisition\Status;
use App\Filament\Clusters\Sales\Resources\ServiceOrders\Pages\EditServiceOrder;
use App\Filament\Clusters\Sales\Resources\ServiceOrders\RelationManagers\ProductsRelationManager;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Requisition;
use App\Models\ServiceOrder;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ServiceOrderProductEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_edit_loads_selected_product_without_resetting_item_values(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $company = Company::factory()->create(['created_by' => $user->id]);
        $user->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($company);

        $order = ServiceOrder::factory()->create(['company_id' => $company->id, 'created_by' => $user->id]);
        $product = Product::factory()->create([
            'company_id' => $company->id,
            'created_by' => $user->id,
            'product_code' => 'OS-EDIT-001',
            'name' => 'Produto da ordem de serviço',
            'sale_price_value' => 99,
            'is_invoiceable' => true,
        ]);
        $stock = ProductStock::create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'quantity_total' => 100,
            'quantity_reserved' => 0,
            'created_by' => $user->id,
        ]);
        $requisition = Requisition::create([
            'number' => 'REQ-EDIT-001',
            'company_id' => $company->id,
            'customer_id' => $order->customer_id,
            'service_order_id' => $order->id,
            'sale_date' => today(),
            'status' => Status::OPEN,
            'created_by' => $user->id,
        ]);
        $item = $requisition->items()->create([
            'product_id' => $product->id,
            'unit_of_measure' => 'UN',
            'quantity' => 3,
            'unit_price' => 50,
            'discount_percentage' => 10,
            'discount_amount' => 15,
            'observations' => 'Manter dados existentes',
            'created_by' => $user->id,
        ]);

        Livewire::test(ProductsRelationManager::class, [
            'ownerRecord' => $order,
            'pageClass' => EditServiceOrder::class,
        ])
            ->mountTableAction('edit-product', $item)
            ->assertTableActionDataSet([
                'product_id' => $product->id,
                'product_stock_id' => $stock->id,
                'product_stock_lookup_id' => $stock->id,
                'product_stock_lookup_modal' => $stock->id,
                'product_code_lookup' => $product->product_code,
                'product_name_lookup' => '[OS-EDIT-001] Produto da ordem de serviço | Disp.: 100,000 UN',
                'description' => $product->name,
                'unit_of_measure' => 'UN',
                'quantity' => 3,
                'unit_price' => '50,00',
                'discount_percentage' => '10,00',
                'discount_amount' => '15,00',
                'observations' => 'Manter dados existentes',
            ]);
    }
}
