<?php

namespace Tests\Feature\Filament\Bpo;

use App\Enum\FiscalDocument\NfeStatus;
use App\Enum\FiscalDocument\Status;
use App\Filament\Bpo\Resources\AccountPayableResource;
use App\Filament\Bpo\Resources\AccountReceivableResource;
use App\Filament\Bpo\Resources\BankStatementImports\LinesRelationManager;
use App\Filament\Bpo\Resources\BankStatementImports\Pages\ViewImport;
use App\Filament\Bpo\Resources\CashMovementResource;
use App\Filament\Bpo\Resources\CashMovements\Pages\CreateMovement;
use App\Filament\Bpo\Resources\CashMovements\Pages\EditMovement;
use App\Filament\Bpo\Resources\CashMovements\Pages\ListMovements;
use App\Filament\Bpo\Resources\CashMovements\Pages\ViewMovement;
use App\Filament\Bpo\Resources\IncomingFiscalDocumentResource;
use App\Filament\Clusters\Financial\Resources\CashMovements\Pages\ListCashMovements;
use App\Filament\Clusters\Financial\Resources\CashMovements\Support\MovementHistory;
use App\Filament\Clusters\Financial\Resources\CashMovements\Support\MovementHistoryExport;
use App\Filament\Operation\Resources\CashMovements\Pages\ViewCashMovement;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\CashMovement;
use App\Models\ChartAccount;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\FiscalDocument;
use App\Models\Partner;
use App\Models\User;
use App\Services\Access\CompanyTeamService;
use App\Services\Access\PermissionCatalog;
use App\Services\AccountPayable\AccountPayableService;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Financial\BankStatement\ReconcileBankStatementGroupService;
use App\Services\Financial\BankStatement\ResolveBankStatementLineService;
use App\Services\Financial\CashMovementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CashMovementsWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $user;

    private Company $company;

    private FinancialAccount $source;

    private FinancialAccount $destination;

    private FinancialCategory $category;

    private int $engagementId;

    private int $roleId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->user = User::factory()->create();
        $this->company = Company::factory()->create();
        $this->owner->companies()->attach($this->company, ['role' => 'owner', 'is_active' => true]);
        $teams = app(CompanyTeamService::class);
        $role = $teams->saveRole($this->owner, $this->company, ['name' => 'Tesouraria BPO', 'permissions' => PermissionCatalog::templates()['Financeiro'], 'panels' => ['bpo']]);
        $this->roleId = $role->id;
        $this->engagementId = $teams->authorizeBpo($this->owner, $this->company, $this->user, [$role->id], false, [])->id;
        $this->source = FinancialAccount::create(['company_id' => $this->company->id, 'name' => 'Banco principal', 'type' => 'bank', 'is_active' => true]);
        $this->destination = FinancialAccount::create(['company_id' => $this->company->id, 'name' => 'Conta reserva', 'type' => 'bank', 'is_active' => true]);
        $this->category = FinancialCategory::create(['company_id' => $this->company->id, 'name' => 'Transferências', 'is_active' => true, 'allow_cash_movement' => true]);
    }

    private function authenticate(): void
    {
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('bpo'));
        Filament::setTenant($this->company);
    }

    private function permissions(array $permissions): void
    {
        app(CompanyTeamService::class)->saveRole($this->owner, $this->company, ['name' => 'Tesouraria BPO', 'permissions' => $permissions, 'panels' => ['bpo']], $this->roleId);
    }

    private function transferData(array $changes = []): array
    {
        return ['source_financial_account_id' => $this->source->id, 'destination_financial_account_id' => $this->destination->id,
            'financial_category_id' => $this->category->id, 'transaction_date' => today()->toDateString(), 'amount' => '150,00', 'description' => 'Reserva de caixa', ...$changes];
    }

    private function transfer(): CashMovement
    {
        $service = app(CashMovementService::class);
        $record = $service->createTransfer(['company_id' => $this->company->id, ...$this->transferData(['amount' => 150])], $this->user->id);
        $this->assertNotNull($record, $service->getMessageUser());

        return $record;
    }

    private function manual(array $changes = []): CashMovement
    {
        return CashMovement::create(['company_id' => $this->company->id, 'financial_account_id' => $this->source->id, 'financial_category_id' => $this->category->id,
            'direction' => 'inflow', 'origin_type' => 'manual', 'transaction_date' => today()->toDateString(), 'amount' => 75, 'description' => 'Entrada avulsa', 'created_by' => $this->user->id, ...$changes]);
    }

    private function originatingMovement(bool $payable): array
    {
        $service = app($payable ? AccountPayableService::class : AccountReceivableService::class);
        $title = $service->create(['company_id' => $this->company->id, 'manual_counterparty_name' => 'Parceiro da origem',
            'description' => $payable ? 'Origem exclusiva a pagar' : 'Origem exclusiva a receber',
            'document_number' => $payable ? 'PAG-123' : 'REC-456',
            'due_date' => today()->toDateString(), 'due_amount' => 300, 'installment_count' => 1], $this->user->id);
        $this->assertNotNull($title, $service->getMessageUser());
        if (! $payable) {
            $this->category->update(['allow_receivable' => true]);
            $title->installments()->update(['financial_category_id' => $this->category->id]);
        }
        $payment = $service->registerInstallmentPayment($title->installments()->first(), 100, today()->toDateString(), ['financial_account_id' => $this->source->id, 'user_id' => $this->user->id]);
        $this->assertNotNull($payment, $service->getMessageUser());

        return [$title, $payment, CashMovement::where('origin_type', $payment::class)->where('origin_id', $payment->id)->sole()];
    }

    public function test_history_navigates_to_the_correct_title_even_when_payment_ids_collide(): void
    {
        [$payable, $payment, $outflow] = $this->originatingMovement(true);
        [$receivable, $receipt, $inflow] = $this->originatingMovement(false);
        $this->assertSame($payment->id, $receipt->id);
        $this->authenticate();

        foreach ([[$outflow, $payable, AccountPayableResource::class, 'Conta a pagar', 'REC-456'], [$inflow, $receivable, AccountReceivableResource::class, 'Conta a receber', 'PAG-123']] as [$movement, $title, $resource, $label, $otherNumber]) {
            $entries = collect(app(MovementHistory::class)->entries($movement));
            $origin = $entries->firstWhere('label', $label);
            $url = $resource::getUrl('view', ['record' => $title], panel: 'bpo', tenant: $this->company);
            $this->assertSame($url, $origin['url']);
            $this->assertSame(300.0, $origin['amount']);
            $this->assertStringContainsString($title->document_number, $origin['description']);
            Livewire::test(ViewMovement::class, ['record' => $movement->id])->assertOk()
                ->assertSee('Origem e histórico')->assertSee($title->document_number)->assertDontSee($otherNumber)->assertSee($url, false);
            $this->get($url)->assertOk();
            $page = Livewire::test(ListMovements::class)->mountAction(TestAction::make('details')->table($movement))
                ->assertActionMounted(TestAction::make('details')->table($movement));
            $html = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getComponents()[1]->toHtml();
            $this->assertStringContainsString('Origem e histórico', $html);
            $this->assertStringContainsString($title->document_number, $html);
            $this->assertStringContainsString($url, $html);
        }
    }

    public function test_reversal_history_follows_the_previous_movement_to_its_origin(): void
    {
        [$title, , $original] = $this->originatingMovement(true);
        $reversal = $this->manual(['direction' => 'inflow', 'origin_type' => null, 'reversal_of_id' => $original->id, 'description' => 'Estorno da baixa']);
        $this->authenticate();
        $entries = collect(app(MovementHistory::class)->entries($reversal));
        $this->assertSame(CashMovementResource::getUrl('view', ['record' => $original]), $entries->firstWhere('label', 'Movimento anterior')['url']);
        $this->assertSame(AccountPayableResource::getUrl('view', ['record' => $title]), $entries->firstWhere('label', 'Conta a pagar')['url']);
        Livewire::test(ViewMovement::class, ['record' => $reversal->id])->assertOk()->assertSee('Movimento anterior')->assertSee('PAG-123');
        $this->assertSame(CashMovementResource::getUrl('view', ['record' => $reversal]), collect(app(MovementHistory::class)->entries($original))->firstWhere('label', 'Estorno')['url']);
    }

    public function test_history_shows_registration_time_separately_from_the_financial_date_and_exports_both_formats(): void
    {
        [, $payment, $movement] = $this->originatingMovement(false);
        $payment->update(['created_at' => '2026-12-08 14:35:27', 'payment_date' => '2026-11-06']);
        $this->authenticate();

        $entries = collect(app(MovementHistory::class)->entries($movement->fresh()));
        $entry = $entries->firstWhere('label', 'Recebimento');
        $this->assertStringStartsWith('2026-11-06', $entry['date']);
        $this->assertStringContainsString('14:35:27', $entry['registered_at']);
        $this->assertSame($payment->id, $entry['record_id']);

        Livewire::test(ViewMovement::class, ['record' => $movement->id])->assertOk()
            ->assertSee('08/12/2026 14:35:27')->assertSee('06/11/2026')
            ->assertSee('Copiar JSON')->assertSee('Copiar Markdown');

        $export = app(MovementHistoryExport::class);
        $json = json_decode($export->content($movement, 'json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($movement->id, $json['movimento']['id']);
        $this->assertSame($payment->id, collect($json['registros_relacionados'])->firstWhere('label', 'Recebimento')['record_id']);
        $this->assertStringContainsString('14:35:27', $export->content($movement, 'md'));
        $this->assertStringContainsString('# Origem e histórico', $export->content($movement, 'md'));
    }

    public function test_export_respects_origin_permissions_and_rejects_foreign_tenants(): void
    {
        [, , $movement] = $this->originatingMovement(true);
        $this->permissions(['cash_movements.view' => 'company', 'financial_accounts.view' => 'company']);
        $this->authenticate();
        $content = app(MovementHistoryExport::class)->content($movement, 'json');
        $this->assertStringNotContainsString('PAG-123', $content);
        $this->assertSame([], json_decode($content, true)['eventos_auditoria']);

        Filament::setTenant(Company::factory()->create());
        $this->expectException(HttpException::class);
        app(MovementHistoryExport::class)->content($movement, 'json');
    }

    public function test_export_includes_timestamped_audit_events_when_permitted(): void
    {
        [, , $movement] = $this->originatingMovement(false);
        $this->authenticate();
        Gate::define('view_audit_logs', fn () => true);

        $data = app(MovementHistoryExport::class)->data($movement);

        $this->assertNotEmpty($data['eventos_auditoria']);
        $event = $data['eventos_auditoria'][0];
        $this->assertNotEmpty($event['ocorrido_em']);
        $this->assertNotEmpty($event['responsavel']);
        $this->assertArrayHasKey('alteracoes', $event);
    }

    public function test_history_does_not_disclose_origins_without_title_permission(): void
    {
        [, , $movement] = $this->originatingMovement(true);
        $this->permissions(['cash_movements.view' => 'company', 'financial_accounts.view' => 'company']);
        $this->authenticate();
        Livewire::test(ViewMovement::class, ['record' => $movement->id])->assertOk()
            ->assertSee('Registro indisponível ou sem permissão de acesso.')->assertDontSee('PAG-123');
    }

    public function test_history_handles_missing_and_cross_tenant_origins(): void
    {
        [, $payment, $movement] = $this->originatingMovement(true);
        $otherCompany = Company::factory()->create();
        DB::table($payment->getTable())->where('id', $payment->id)->update(['company_id' => $otherCompany->id]);
        $this->authenticate();
        Livewire::test(ViewMovement::class, ['record' => $movement->id])->assertOk()->assertDontSee('PAG-123')->assertSee('Registro indisponível');
        DB::table($payment->getTable())->where('id', $payment->id)->delete();
        Livewire::test(ViewMovement::class, ['record' => $movement->id])->assertOk()->assertSee('Registro indisponível');
        Filament::setTenant($otherCompany);
        $this->assertSame([], app(MovementHistory::class)->entries($movement));
    }

    public function test_transfer_history_links_to_the_other_movement(): void
    {
        $movement = $this->transfer();
        $other = $movement->transferCounterpart();
        $this->authenticate();
        $entry = collect(app(MovementHistory::class)->entries($movement))->firstWhere('label', 'Outra conta da transferência');
        $this->assertSame(CashMovementResource::getUrl('view', ['record' => $other]), $entry['url']);
        Livewire::test(ViewMovement::class, ['record' => $other->id])->assertOk()->assertSee('Outra conta da transferência');
    }

    public function test_history_uses_the_resources_of_the_current_panel(): void
    {
        [$title, , $movement] = $this->originatingMovement(true);
        $this->actingAs($this->owner);
        Filament::setTenant($this->company);
        foreach ([
            ['admin', \App\Filament\Clusters\Financial\Resources\AccountPayables\AccountPayableResource::class, \App\Filament\Clusters\Financial\Resources\CashMovements\Pages\ViewCashMovement::class],
            ['operation', \App\Filament\Operation\Resources\AccountPayables\AccountPayableResource::class, ViewCashMovement::class],
        ] as [$panel, $resource, $page]) {
            Filament::setCurrentPanel(Filament::getPanel($panel));
            $entry = collect(app(MovementHistory::class)->entries($movement))->firstWhere('label', 'Conta a pagar');
            $this->assertSame($resource::getUrl('view', ['record' => $title], panel: $panel, tenant: $this->company), $entry['url']);
            Livewire::test($page, ['record' => $movement->id])->assertOk()->assertSee('PAG-123');
        }
    }

    public function test_history_links_to_the_document_resource_with_the_correct_operation_type(): void
    {
        [$title, , $movement] = $this->originatingMovement(true);
        $partner = Partner::create(['name' => 'Fornecedor fiscal', 'document_type' => 'CNPJ', 'document_number' => '12345678000199']);
        $document = FiscalDocument::create(['company_id' => $this->company->id, 'customer_id' => $partner->id,
            'document_type' => 'nfe', 'operation_type' => '0', 'status' => Status::PENDING,
            'issued_at' => today(), 'movement_at' => today(), 'created_by' => $this->user->id,
            'nfe_status' => NfeStatus::PENDING]);
        $title->update(['fiscal_document_id' => $document->id]);
        $this->permissions([...PermissionCatalog::templates()['Financeiro'], 'fiscal_documents.view' => 'company', 'fiscal_documents.update' => 'company']);
        $this->authenticate();
        $entries = collect(app(MovementHistory::class)->entries($movement));
        $this->assertSame(IncomingFiscalDocumentResource::getUrl('edit', ['record' => $document]), $entries->firstWhere('label', 'Documento fiscal')['url']);
        Livewire::test(ViewMovement::class, ['record' => $movement->id])->assertOk()->assertSee('Documento fiscal');
    }

    public function test_manual_movement_saves_a_single_brazilian_date_and_displays_it_on_edit(): void
    {
        $this->authenticate();

        Livewire::test(CreateMovement::class)
            ->fillForm([
                'transaction_date' => '23/11/2026',
                'direction' => 'inflow',
                'financial_account_id' => $this->source->id,
                'financial_category_id' => $this->category->id,
                'amount' => '75,00',
                'description' => 'Entrada manual com data única',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $movement = CashMovement::where('description', 'Entrada manual com data única')->sole();
        $this->assertSame('2026-11-23', $movement->transaction_date->toDateString());

        Livewire::test(EditMovement::class, ['record' => $movement->getRouteKey()])
            ->assertFormSet(['transaction_date' => '23/11/2026']);
    }

    public function test_listing_exposes_admin_columns_filters_and_groups_inside_bpo(): void
    {
        $movement = $this->manual();
        $transfer = $this->transfer();
        $foreign = $this->manual(['company_id' => Company::factory()->create()->id]);
        $this->authenticate();
        $this->get(CashMovementResource::getUrl('index', panel: 'bpo', tenant: $this->company))->assertOk();
        Livewire::test(ListMovements::class)->assertCanSeeTableRecords([$movement, $transfer])->assertCanNotSeeTableRecords([$foreign])
            ->assertActionExists(TestAction::make('financial_history')->table($movement))
            ->assertTableColumnExists('created_by_name')->assertTableColumnExists('updated_by_name')
            ->assertTableColumnExists('origin_label')->assertTableColumnExists('tracking_label')->assertTableColumnExists('statement_lines_exists')
            ->filterTable('direction', 'inflow')->assertCanSeeTableRecords([$movement])->assertCanNotSeeTableRecords([$transfer])
            ->resetTableFilters()->searchTable('Transferências')->assertCanSeeTableRecords([$movement, $transfer]);
    }

    public function test_financial_statement_sorts_by_creation_date_after_audit_columns_are_configured(): void
    {
        $older = $this->manual(['transaction_date' => today(), 'created_at' => now()->subDays(2)]);
        $newer = $this->manual(['transaction_date' => today()->subDay(), 'created_at' => now()->subDay()]);
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        Livewire::test(ListCashMovements::class)
            ->assertTableColumnExists('created_at', fn ($column): bool => $column->isSortable())
            ->sortTable('created_at', 'asc')
            ->assertCanSeeTableRecords([$older, $newer], inOrder: true)
            ->sortTable('created_at', 'desc')
            ->assertCanSeeTableRecords([$newer, $older], inOrder: true);
    }

    public function test_both_panels_render_the_same_category_hierarchy_and_search_it_without_virtual_sql_columns(): void
    {
        $parent = FinancialCategory::create(['company_id' => $this->company->id, 'name' => 'Operacional', 'is_active' => true]);
        $this->category->update(['parent_id' => $parent->id]);
        $movement = $this->manual();
        $this->authenticate();
        Livewire::test(ListMovements::class)->assertSee('Operacional / Transferências')->searchTable('Transferências')->assertCanSeeTableRecords([$movement]);
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListCashMovements::class)->assertSee('Operacional / Transferências')->searchTable('Transferências')->assertCanSeeTableRecords([$movement]);
    }

    public function test_transfer_modal_creates_both_sides_and_keeps_the_tenant_server_owned(): void
    {
        $this->authenticate();
        Livewire::test(ListMovements::class)->callAction(TestAction::make('create_transfer'), data: $this->transferData(['company_id' => 999999]))->assertHasNoActionErrors();
        $movements = CashMovement::query()->get();
        $this->assertCount(2, $movements);
        $this->assertSame(0.0, (float) $movements->sum('signed_amount'));
        $this->assertSame([$this->company->id], $movements->pluck('company_id')->unique()->all());
    }

    public function test_transfer_modal_rejects_the_same_account_and_a_foreign_account(): void
    {
        $foreign = FinancialAccount::create(['company_id' => Company::factory()->create()->id, 'name' => 'Conta de outra empresa', 'type' => 'bank', 'is_active' => true]);
        $this->authenticate();
        Livewire::test(ListMovements::class)->callAction(TestAction::make('create_transfer'), data: $this->transferData(['destination_financial_account_id' => $this->source->id]))
            ->assertHasActionErrors(['destination_financial_account_id']);
        Livewire::test(ListMovements::class)->callAction(TestAction::make('create_transfer'), data: $this->transferData(['destination_financial_account_id' => $foreign->id]))
            ->assertHasActionErrors(['destination_financial_account_id']);
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_editing_from_the_inflow_updates_both_sides_and_reversal_preserves_the_history(): void
    {
        $outflow = $this->transfer();
        $inflow = $outflow->transferCounterpart();
        $this->authenticate();
        Livewire::test(ListMovements::class)->callAction(TestAction::make('edit_transfer')->table($inflow), data: $this->transferData(['amount' => '230,00', 'description' => 'Reserva revisada']))->assertHasNoActionErrors();
        $this->assertSame(230.0, (float) $outflow->fresh()->amount);
        $this->assertSame(230.0, (float) $inflow->fresh()->amount);
        Livewire::test(ListMovements::class)->callAction(TestAction::make('reverse_transfer')->table($outflow))->assertHasNoActionErrors();
        $this->assertDatabaseCount('cash_movements', 4);
        $this->assertNotNull($outflow->fresh()->reversed_at);
        $this->assertSame(0.0, (float) CashMovement::query()->get()->sum('signed_amount'));
        Livewire::test(ListMovements::class)->assertActionHidden(TestAction::make('edit_transfer')->table($outflow))
            ->assertActionHidden(TestAction::make('reverse_transfer')->table($inflow));
    }

    public function test_safe_delete_removes_an_unreconciled_manual_movement(): void
    {
        $movement = $this->manual();
        $this->authenticate();
        Livewire::test(ListMovements::class)->callAction(TestAction::make('delete_safely')->table($movement))->assertHasNoActionErrors();
        $this->assertDatabaseMissing('cash_movements', ['id' => $movement->id]);
    }

    private function bankLine(array $changes = []): BankStatementLine
    {
        $import = BankStatementImport::create(['company_id' => $this->company->id, 'financial_account_id' => $this->source->id, 'source' => 'ofx', 'file_name' => 'correcao.ofx', 'status' => 'completed', 'created_by' => $this->user->id]);

        return BankStatementLine::create(['company_id' => $this->company->id, 'bank_statement_import_id' => $import->id, 'financial_account_id' => $this->source->id,
            'transaction_date' => today(), 'amount' => 100, 'description' => 'Recebimento bancário', 'reconciliation_status' => 'pending',
            'external_id' => 'CORRECAO-'.$import->id, 'transaction_key' => 'CORRECAO-'.$import->id, 'metadata' => ['direction' => 'inflow'], ...$changes]);
    }

    public function test_statement_actions_link_an_existing_receipt_and_unlink_it_without_changing_the_payment(): void
    {
        [, $payment, $movement] = $this->originatingMovement(false);
        $line = $this->bankLine();
        $this->authenticate();
        Livewire::test(ListMovements::class)
            ->callAction(TestAction::make('open_reconciliation')->table($movement), data: ['line_id' => $line->id])
            ->assertHasNoActionErrors();
        $this->assertSame($movement->id, $line->fresh()->cash_movement_id);
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        Livewire::test(ListMovements::class)
            ->mountAction(TestAction::make('open_reconciliation')->table($movement))
            ->assertActionMounted(TestAction::make('open_reconciliation')->table($movement));
        Livewire::test(ListMovements::class)
            ->callAction(TestAction::make('reverse_movement_reconciliation')->table($movement), data: ['line_id' => $line->id, 'mode' => 'keep', 'reason' => 'Vínculo incorreto.'])
            ->assertHasNoActionErrors();
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
        $this->assertDatabaseHas('account_receivable_installment_payments', ['id' => $payment->id]);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_import_can_remove_the_created_receipt_in_one_action_without_posting_a_reversal(): void
    {
        [$title, , $old] = $this->originatingMovement(false);
        $this->assertTrue(app(CashMovementService::class)->deleteSafely($old, $this->user->id));
        $line = $this->bankLine();
        $this->authenticate();
        $service = app(ResolveBankStatementLineService::class);
        $this->assertNotNull($service->reconcileWithReceivableInstallment($line, $title->installments()->first()->id, [], $this->user->id), $service->getMessageUser());
        $line->refresh();
        Livewire::test(LinesRelationManager::class, [
            'ownerRecord' => $line->import, 'pageClass' => ViewImport::class,
        ])->mountAction(TestAction::make('reverse_statement_line_reconciliation')->table($line))
            ->assertActionDataSet(['mode' => 'delete_created'])
            ->fillForm(['reason' => 'Conta a receber selecionada incorretamente.'])
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
        $this->assertSame(300.0, $title->installments()->first()->balance_amount);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
    }

    public function test_reversal_action_uses_the_selected_date_and_delete_removes_the_complete_pair(): void
    {
        $movement = $this->manual(['transaction_date' => today()->subDays(30)]);
        $this->authenticate();
        Livewire::test(ListMovements::class)->callAction(TestAction::make('reverse_movement')->table($movement), data: [
            'date' => today()->subDays(5)->toDateString(), 'reason' => 'Devolução efetiva.',
        ])->assertHasNoActionErrors();
        $reversal = $movement->reversals()->sole();
        $this->assertSame(today()->subDays(5)->toDateString(), $reversal->transaction_date->toDateString());
        Livewire::test(ListMovements::class)->callAction(TestAction::make('delete_safely')->table($reversal))->assertHasNoActionErrors();
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_delete_modal_identifies_original_and_reversal_and_resolves_both_links_without_leaving_the_modal(): void
    {
        $original = $this->manual(['amount' => 350, 'description' => 'Recebimento venda de equipamentos', 'manual_counterparty_name' => 'Cliente da baixa incorreta', 'transaction_date' => '2026-11-06']);
        $cash = app(CashMovementService::class);
        $reversal = $cash->reverseMovement($original, '2026-12-08', 'Estorno anterior a corrigir.', $this->user->id);
        $this->assertNotNull($reversal, $cash->getMessageUser());
        $first = $this->bankLine(['cash_movement_id' => $original->id, 'amount' => 350, 'description' => 'PIX recebido do cliente', 'reconciliation_status' => 'reconciled']);
        $second = $this->bankLine(['cash_movement_id' => $reversal->id, 'amount' => 350, 'description' => 'Saída bancária vinculada ao estorno', 'reconciliation_status' => 'reconciled', 'metadata' => ['direction' => 'outflow']]);
        $this->authenticate();
        $page = Livewire::test(ListMovements::class)->mountAction(TestAction::make('delete_safely')->table($reversal));
        $action = $page->instance()->getMountedAction();
        $this->assertTrue($action->getModalSubmitAction()->isDisabled());
        $html = $action->getModalContent()->render();
        foreach (['Ação necessária', 'Movimento original #'.$original->id, 'Estorno #'.$reversal->id, $original->description, 'Cliente da baixa incorreta', 'Banco principal', $first->description, $second->description, 'correcao.ofx', 'Desfazer conciliações pendentes'] as $text) {
            $this->assertStringContainsString($text, $html);
        }

        $page->callAction(TestAction::make('unlink_deletion_reconciliations'), data: ['reason' => 'Desvincular o par incorreto antes da exclusão.'])->assertHasNoErrors();
        $this->assertSame('delete_safely', $page->instance()->getMountedAction()->getName());
        $this->assertSame('pending', $first->fresh()->reconciliation_status->value);
        $this->assertSame('pending', $second->fresh()->reconciliation_status->value);
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertFalse($page->instance()->getMountedAction()->getModalSubmitAction()->isDisabled());
        $this->assertStringContainsString('Sem conciliações pendentes', $page->instance()->getMountedAction()->getModalContent()->render());
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseCount('cash_movements', 0);
    }

    public function test_delete_modal_blocks_on_a_reversal_link_even_when_original_has_no_link(): void
    {
        $original = $this->manual();
        $reversal = app(CashMovementService::class)->reverseMovement($original, today()->toDateString(), 'Correção anterior.', $this->user->id);
        $line = $this->bankLine(['cash_movement_id' => $reversal->id, 'reconciliation_status' => 'reconciled']);
        $this->authenticate();
        $page = Livewire::test(ListMovements::class)->mountAction(TestAction::make('delete_safely')->table($original));
        $this->assertTrue($page->instance()->getMountedAction()->getModalSubmitAction()->isDisabled());
        $this->assertStringContainsString('Item bancário #'.$line->id, $page->instance()->getMountedAction()->getModalContent()->render());
        $this->assertDatabaseCount('cash_movements', 2);
    }

    public function test_resolving_deletion_prerequisites_preserves_the_receipt_until_the_final_confirmation(): void
    {
        [$title, $payment, $movement] = $this->originatingMovement(false);
        $this->bankLine(['cash_movement_id' => $movement->id, 'reconciliation_status' => 'reconciled']);
        $this->authenticate();
        $page = Livewire::test(ListMovements::class)->mountAction(TestAction::make('delete_safely')->table($movement));
        $page->callAction(TestAction::make('unlink_deletion_reconciliations'), data: ['reason' => 'Regularizar conciliação para excluir a baixa incorreta.'])->assertHasNoErrors();
        $this->assertDatabaseHas('account_receivable_installment_payments', ['id' => $payment->id]);
        $this->assertSame(200.0, $title->installments()->first()->balance_amount);
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseMissing('account_receivable_installment_payments', ['id' => $payment->id]);
        $this->assertSame(300.0, $title->installments()->first()->balance_amount);
    }

    public function test_delete_modal_explains_missing_bank_permission_and_hides_the_unlink_action(): void
    {
        $movement = $this->manual();
        $line = $this->bankLine(['cash_movement_id' => $movement->id, 'reconciliation_status' => 'reconciled']);
        $permissions = PermissionCatalog::templates()['Financeiro'];
        unset($permissions['bank_statements.reverse']);
        $this->permissions($permissions);
        $this->authenticate();
        $page = Livewire::test(ListMovements::class)->mountAction(TestAction::make('delete_safely')->table($movement))
            ->assertActionHidden(TestAction::make('unlink_deletion_reconciliations'));
        $this->assertTrue($page->instance()->getMountedAction()->getModalSubmitAction()->isDisabled());
        $this->assertStringContainsString('Seu usuário não tem permissão', $page->instance()->getMountedAction()->getModalContent()->render());
        $this->assertSame($movement->id, $line->fresh()->cash_movement_id);
    }

    public function test_delete_modal_unlinks_a_composed_group_and_preserves_the_other_movements_until_final_confirmation(): void
    {
        $movement = $this->manual();
        $other = $this->manual(['description' => 'Outro recebimento válido do grupo']);
        $line = $this->bankLine(['amount' => 150]);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $movement->id], ['id' => $other->id]], $this->user->id);
        $this->authenticate();
        $page = Livewire::test(ListMovements::class)->mountAction(TestAction::make('delete_safely')->table($movement));
        $html = $page->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('Conciliação composta', $html);
        $this->assertStringContainsString($other->description, $html);
        $page->callAction(TestAction::make('unlink_deletion_reconciliations'), data: ['reason' => 'Remover somente um movimento indevido após desfazer o grupo.'])->assertHasNoErrors();
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertDatabaseCount('bank_statement_allocations', 0);
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseMissing('cash_movements', ['id' => $movement->id]);
        $this->assertDatabaseHas('cash_movements', ['id' => $other->id]);
    }

    public function test_admin_can_resolve_a_reconciliation_needing_review_and_delete_from_the_same_modal(): void
    {
        $movement = $this->manual();
        $line = $this->bankLine(['cash_movement_id' => $movement->id, 'reconciliation_status' => 'needs_review', 'needs_review_at' => now(), 'review_reason' => 'Alteração do banco na reimportação.']);
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $page = Livewire::test(ListCashMovements::class)->mountAction(TestAction::make('delete_safely')->table($movement));
        $this->assertTrue($page->instance()->getMountedAction()->getModalSubmitAction()->isDisabled());
        $page->callAction(TestAction::make('unlink_deletion_reconciliations'), data: ['reason' => 'Desfazer vínculo após revisão bancária.'])->assertHasNoErrors();
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
        $this->assertNull($line->fresh()->needs_review_at);
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseMissing('cash_movements', ['id' => $movement->id]);
    }

    public function test_deletion_modal_does_not_disclose_bank_details_without_view_permission(): void
    {
        $movement = $this->manual();
        $this->bankLine(['cash_movement_id' => $movement->id, 'reconciliation_status' => 'reconciled', 'description' => 'Descrição bancária restrita']);
        $permissions = PermissionCatalog::templates()['Financeiro'];
        unset($permissions['bank_statements.view']);
        $this->permissions($permissions);
        $this->authenticate();
        $page = Livewire::test(ListMovements::class)->mountAction(TestAction::make('delete_safely')->table($movement))
            ->assertActionHidden(TestAction::make('unlink_deletion_reconciliations'));
        $action = $page->instance()->getMountedAction();
        $this->assertTrue($action->getModalSubmitAction()->isDisabled());
        $html = $action->getModalContent()->render();
        $this->assertStringContainsString('fora das suas permissões de consulta', $html);
        $this->assertStringNotContainsString('Descrição bancária restrita', $html);
        $this->assertStringNotContainsString('correcao.ofx', $html);
    }

    public function test_failed_unlink_in_deletion_modal_rolls_back_every_link_and_keeps_the_movements(): void
    {
        $original = $this->manual();
        $reversal = app(CashMovementService::class)->reverseMovement($original, today()->toDateString(), 'Correção antiga.', $this->user->id);
        $first = $this->bankLine(['cash_movement_id' => $original->id, 'reconciliation_status' => 'reconciled']);
        // Simulate a stale, inconsistent second link: the service must refuse it after processing the first.
        $second = $this->bankLine(['cash_movement_id' => $reversal->id, 'reconciliation_status' => 'pending']);
        $this->authenticate();
        $page = Livewire::test(ListMovements::class)->mountAction(TestAction::make('delete_safely')->table($original));
        $page->callAction(TestAction::make('unlink_deletion_reconciliations'), data: ['reason' => 'Testar desfazimento integral dos vínculos.'])->assertHasNoErrors();
        $this->assertSame('unlink_deletion_reconciliations', $page->instance()->getMountedAction()->getName());
        $this->assertSame('reconciled', $first->fresh()->reconciliation_status->value);
        $this->assertSame($original->id, $first->fresh()->cash_movement_id);
        $this->assertSame($reversal->id, $second->fresh()->cash_movement_id);
        $this->assertDatabaseCount('cash_movements', 2);
    }

    public function test_read_only_financial_access_does_not_allow_unlinking_or_reversing_and_foreign_lines_cannot_be_selected(): void
    {
        $movement = $this->manual();
        $line = $this->bankLine(['cash_movement_id' => $movement->id, 'reconciliation_status' => 'reconciled']);
        $this->permissions(['cash_movements.view' => 'company']);
        $this->authenticate();
        Livewire::test(ListMovements::class)
            ->assertActionHidden(TestAction::make('reverse_movement')->table($movement))
            ->assertActionHidden(TestAction::make('reverse_movement_reconciliation')->table($movement))
            ->assertActionHidden(TestAction::make('open_reconciliation')->table($movement));
        DB::table('bank_statement_lines')->where('id', $line->id)->update(['cash_movement_id' => null, 'reconciliation_status' => 'pending', 'company_id' => Company::factory()->create()->id]);
        $this->permissions(PermissionCatalog::templates()['Financeiro']);
        Livewire::test(ListMovements::class)->callAction(TestAction::make('open_reconciliation')->table($movement), data: ['line_id' => $line->id])
            ->assertHasActionErrors(['line_id']);
        $this->assertNull($line->fresh()->cash_movement_id);
    }

    public function test_opening_and_saving_the_edit_modal_without_changes_preserves_the_amount(): void
    {
        $record = $this->transfer();
        $this->authenticate();
        $page = Livewire::test(ListMovements::class)->mountAction(TestAction::make('edit_transfer')->table($record));
        $page->assertActionDataSet(['amount' => '150,00']);
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(150.0, (float) $record->fresh()->amount);
        $this->assertSame(150.0, (float) $record->transferCounterpart()->amount);
    }

    public function test_read_only_access_hides_mutations_and_revocation_blocks_mounted_pages(): void
    {
        $record = $this->transfer();
        $this->permissions(['cash_movements.view' => 'company', 'financial_accounts.view' => 'company', 'financial_categories.view' => 'company']);
        $this->authenticate();
        $page = Livewire::test(ListMovements::class)->assertActionHidden(TestAction::make('create_transfer'))
            ->assertActionHidden(TestAction::make('edit_transfer')->table($record))->assertActionHidden(TestAction::make('reverse_transfer')->table($record))
            ->assertActionHidden(TestAction::make('delete_safely')->table($record));
        app(CompanyTeamService::class)->endBpo($this->owner, $this->company, $this->engagementId);
        $page->call('$refresh')->assertForbidden();
    }

    public function test_reconciled_transfer_cannot_be_edited_but_can_be_reversed(): void
    {
        $transfer = $this->transfer();
        $import = BankStatementImport::create(['company_id' => $this->company->id, 'financial_account_id' => $this->source->id, 'source' => 'ofx', 'file_name' => 'test.ofx', 'status' => 'completed', 'created_by' => $this->user->id]);
        BankStatementLine::create(['company_id' => $this->company->id, 'bank_statement_import_id' => $import->id, 'financial_account_id' => $this->source->id, 'cash_movement_id' => $transfer->id,
            'transaction_date' => today(), 'amount' => 150, 'description' => 'Transferência conciliada', 'reconciliation_status' => 'reconciled', 'external_id' => 'TRANSFER-1', 'transaction_key' => 'TRANSFER-1']);
        $this->authenticate();
        Livewire::test(ListMovements::class)->assertActionHidden(TestAction::make('edit_transfer')->table($transfer->transferCounterpart()))
            ->assertActionVisible(TestAction::make('reverse_transfer')->table($transfer))
            ->filterTable('conciliado', true)->assertCanSeeTableRecords([$transfer])->assertCanNotSeeTableRecords([$transfer->transferCounterpart()]);
    }

    public function test_safe_delete_of_a_receipt_reopens_the_installment_and_requires_title_reversal_permission(): void
    {
        $service = app(AccountReceivableService::class);
        $title = $service->create(['company_id' => $this->company->id, 'manual_counterparty_name' => 'Cliente do recebimento', 'description' => 'Recebível da operação', 'due_date' => today()->toDateString(), 'due_amount' => 300, 'installment_count' => 1], $this->user->id);
        $category = FinancialCategory::create(['company_id' => $this->company->id, 'name' => 'Recebimentos', 'allow_receivable' => true, 'allow_cash_movement' => true, 'is_active' => true]);
        $title->installments()->first()->update(['financial_category_id' => $category->id]);
        $payment = $service->registerInstallmentPayment($title->installments()->first(), 100, today()->toDateString(), ['financial_account_id' => $this->source->id, 'user_id' => $this->user->id]);
        $this->assertNotNull($payment, $service->getMessageUser());
        $movement = CashMovement::where('origin_id', $payment->id)->where('origin_type', $payment::class)->sole();
        $this->authenticate();
        $permissions = PermissionCatalog::templates()['Financeiro'];
        unset($permissions['account_receivables.reverse']);
        $this->permissions($permissions);
        Livewire::test(ListMovements::class)->assertActionHidden(TestAction::make('delete_safely')->table($movement));
        $this->permissions(PermissionCatalog::templates()['Financeiro']);
        Livewire::test(ListMovements::class)->callAction(TestAction::make('delete_safely')->table($movement))->assertHasNoActionErrors();
        $this->assertDatabaseMissing('account_receivable_installment_payments', ['id' => $payment->id]);
        $this->assertDatabaseMissing('cash_movements', ['id' => $movement->id]);
        $this->assertSame(300.0, (float) $title->installments()->first()->balance_amount);
    }

    public function test_bulk_classification_updates_selected_records_and_transfer_edit_keeps_the_chart_account(): void
    {
        $chart = ChartAccount::create(['company_id' => $this->company->id, 'code' => '1', 'name' => 'Tesouraria', 'type' => 'other', 'nature' => 'debit', 'is_active' => true, 'is_postable' => true]);
        $movement = $this->manual();
        $unselected = $this->manual();
        $transfer = $this->transfer();
        $this->category->update(['chart_account_id' => $chart->id]);
        $this->authenticate();
        Livewire::test(ListMovements::class)->selectTableRecords([$movement->id])->callAction(TestAction::make('refresh_chart_account_from_category')->table()->bulk())->assertHasNoActionErrors();
        $this->assertSame($chart->id, $movement->fresh()->chart_account_id);
        $this->assertNull($unselected->fresh()->chart_account_id);
        Livewire::test(ListMovements::class)->callAction(TestAction::make('edit_transfer')->table($transfer), data: $this->transferData())->assertHasNoActionErrors();
        $this->assertSame($chart->id, $transfer->fresh()->chart_account_id);
        $this->assertSame($chart->id, $transfer->transferCounterpart()->chart_account_id);
        Livewire::test(ListMovements::class)->callAction(TestAction::make('reverse_transfer')->table($transfer))->assertHasNoActionErrors();
        $this->assertSame($chart->id, $transfer->reversals()->sole()->chart_account_id);
    }

    public function test_own_update_scope_requires_access_to_both_sides_of_the_transfer(): void
    {
        $transfer = $this->transfer();
        DB::table('cash_movements')->where('id', $transfer->transferCounterpart()->id)->update(['created_by' => $this->owner->id]);
        $permissions = PermissionCatalog::templates()['Financeiro'];
        $permissions['cash_movements.update'] = 'own';
        $permissions['cash_movements.reverse'] = 'own';
        $this->permissions($permissions);
        $this->authenticate();
        Livewire::test(ListMovements::class)->assertActionHidden(TestAction::make('edit_transfer')->table($transfer))
            ->assertActionHidden(TestAction::make('reverse_transfer')->table($transfer));
    }

    public function test_a_partially_visible_transfer_cannot_be_edited_or_deleted_as_a_standalone_movement(): void
    {
        $transfer = $this->transfer();
        $otherSide = $transfer->transferCounterpart();
        DB::table('cash_movements')->where('id', $otherSide->id)->update(['created_by' => $this->owner->id]);
        $permissions = PermissionCatalog::templates()['Financeiro'];
        $permissions['cash_movements.view'] = 'own';
        $this->permissions($permissions);
        $this->authenticate();
        Livewire::test(ListMovements::class)->assertCanSeeTableRecords([$transfer])->assertCanNotSeeTableRecords([$otherSide])
            ->assertActionHidden(TestAction::make('edit')->table($transfer))->assertActionHidden(TestAction::make('delete_safely')->table($transfer));
        $this->get(CashMovementResource::getUrl('edit', ['record' => $transfer], panel: 'bpo', tenant: $this->company))->assertForbidden();
    }

    public function test_listing_query_count_is_bounded_for_fifty_rows_including_transfers(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->transfer();
        }
        $this->authenticate();
        $page = Livewire::test(ListMovements::class);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $page->set('tableRecordsPerPage', 50)->assertCountTableRecords(50);
        $queries = DB::getQueryLog();
        DB::flushQueryLog();
        $page->set('tableRecordsPerPage', 15);
        $smallPageQueries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $counts = collect($queries)->countBy('query')->sortDesc()->take(5)->all();
        $this->assertLessThan(250, count($queries), json_encode(['queries' => count($queries), 'repeated' => $counts], JSON_PRETTY_PRINT));
        $this->assertLessThanOrEqual(20, count($queries) - $smallPageQueries, 'O custo das consultas não deve crescer por linha ou por ação.');
    }
}
