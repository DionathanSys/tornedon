<?php

namespace Tests\Feature\Filament;

use App\Filament\Clusters\Financial\Resources\AccountPayableInstallments\AccountPayableInstallmentResource;
use App\Filament\Clusters\Financial\Resources\AccountPayableInstallments\Pages\ListAccountPayableInstallments;
use App\Filament\Clusters\Financial\Resources\AccountPayables\Pages\ListAccountPayables;
use App\Filament\Clusters\Financial\Resources\AccountReceivableInstallments\AccountReceivableInstallmentResource;
use App\Filament\Clusters\Financial\Resources\AccountReceivableInstallments\Pages\ListAccountReceivableInstallments;
use App\Filament\Clusters\Financial\Resources\AccountReceivables\Pages\ListAccountReceivables;
use App\Models\Company;
use App\Models\FinancialCategory;
use App\Models\User;
use App\Services\AccountPayable\AccountPayableService;
use App\Services\AccountReceivable\AccountReceivableService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FinancialInstallmentListingsTest extends TestCase
{
    use RefreshDatabase;

    public static function types(): array
    {
        return ['payable' => [true], 'receivable' => [false]];
    }

    #[DataProvider('types')]
    public function test_redirect_counts_filters_and_category_queries(bool $payable): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $company = Company::factory()->create();
        $user->companies()->attach($company, ['role' => 'owner', 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($company);

        $resource = $payable ? AccountPayableInstallmentResource::class : AccountReceivableInstallmentResource::class;
        Livewire::test($payable ? ListAccountPayables::class : ListAccountReceivables::class)
            ->assertRedirect($resource::getUrl('index'));

        $root = FinancialCategory::create(['company_id' => $company->id, 'name' => 'Raiz']);
        $parent = FinancialCategory::create(['company_id' => $company->id, 'parent_id' => $root->id, 'name' => 'Grupo']);
        $service = app($payable ? AccountPayableService::class : AccountReceivableService::class);
        $installments = collect();
        foreach (['overdue', 'today', 'future', 'settled', 'cancelled', 'ignored', 'parent_cancelled'] as $index => $state) {
            $title = $service->create([
                'company_id' => $company->id, 'manual_counterparty_name' => 'Parceiro '.$state,
                'description' => 'Descrição '.$state, 'due_date' => today()->toDateString(),
                'due_amount' => 100, 'installment_count' => 1,
            ], $user->id);
            $this->assertNotNull($title, $service->getMessage());
            $installment = $title->installments()->first();
            $category = FinancialCategory::create(['company_id' => $company->id, 'parent_id' => $parent->id, 'name' => 'Categoria '.$index]);
            $changes = ['financial_category_id' => $category->id, 'due_date' => match ($state) {
                'overdue' => today()->subDay(), 'future' => today()->addDay(), default => today(),
            }];
            if ($state === 'settled') {
                $changes[$payable ? 'paid_amount' : 'received_amount'] = 100;
                $changes['balance_amount'] = 0;
                $changes['status'] = $payable ? 'paid' : 'received';
            }
            if ($state === 'cancelled') {
                $changes['status'] = 'cancelled';
            }
            if ($state === 'ignored') {
                $changes['ignored_at'] = now();
            }
            DB::table($installment->getTable())->where('id', $installment->id)->update($changes);
            if ($state === 'parent_cancelled') {
                DB::table($title->getTable())->where('id', $title->id)->update(['status' => 'cancelled']);
            }
            $installments->push($installment);
        }

        // Records from another company must never enter the counters.
        $foreign = Company::factory()->create();
        $service->create(['company_id' => $foreign->id, 'manual_counterparty_name' => 'Outro',
            'due_date' => today()->toDateString(), 'due_amount' => 100, 'installment_count' => 1], $user->id);

        $page = Livewire::test($payable ? ListAccountPayableInstallments::class : ListAccountReceivableInstallments::class);
        $expected = ['pending' => 3, 'overdue' => 1, 'today' => 1, 'settled' => 1, 'cancelled' => 1, 'ignored' => 1, 'all' => 7];
        foreach ($expected as $tab => $count) {
            $page->set('activeTab', $tab)->assertCountTableRecords($count);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $tabs = $page->instance()->getTabs();
            foreach ($expected as $tab => $count) {
                $this->assertSame((string) $count, $tabs[$tab]->getBadge());
            }
            $countQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'all_count'));
            $this->assertCount(1, $countQueries, 'All seven badges must use one aggregate query.');
        } finally {
            DB::disableQueryLog();
        }

        $page->searchTable('Parceiro overdue')->assertCountTableRecords(1);
        $tabs = $page->instance()->getTabs();
        $this->assertSame('1', $tabs['all']->getBadge());
        $this->assertSame('1', $tabs['overdue']->getBadge());
        $this->assertSame('0', $tabs['today']->getBadge());
        $page->searchTable('')->filterTable('status', ['cancelled']);
        $tabs = $page->instance()->getTabs();
        $this->assertSame('1', $tabs['all']->getBadge());
        $this->assertSame('0', $tabs['pending']->getBadge());

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $records = $resource::getEloquentQuery()->get();
            $categoryQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'from "financial_categories"'));
            $this->assertCount(3, $categoryQueries); // One query per hierarchy level, regardless of rows.
            DB::flushQueryLog();
            foreach ($records as $record) {
                $this->assertStringStartsWith('Raiz / Grupo / Categoria ', $record->financialCategory->full_name);
            }
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertArrayNotHasKey('createdBy', $page->instance()->getFilteredTableQuery()->getEagerLoads());
        $this->assertArrayNotHasKey('updatedBy', $page->instance()->getFilteredTableQuery()->getEagerLoads());
        $page->instance()->getTable()->getColumn('created_by_name')->toggleable(false);
        $this->assertArrayHasKey('createdBy', $page->instance()->getFilteredTableQuery()->getEagerLoads());
        $this->assertArrayNotHasKey('updatedBy', $page->instance()->getFilteredTableQuery()->getEagerLoads());
    }
}
