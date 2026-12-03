<?php

namespace Tests\Feature\Services\Fiscal\Sefaz;

use App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\Pages\ViewSefazDistributionDocument;
use App\Filament\Clusters\Financial\Resources\SefazDistributionNsus\Pages\ListSefazDistributionNsus;
use App\Jobs\QuerySefazNsuJob;
use App\Models\Company;
use App\Models\SefazDistributionDocument;
use App\Models\SefazDistributionNsu;
use App\Models\User;
use App\Services\Fiscal\Sefaz\DTO\DfeDistributionDocument;
use App\Services\Fiscal\Sefaz\DTO\DfeDistributionResult;
use App\Services\Fiscal\Sefaz\EditSefazDistributionDocumentService;
use App\Services\Fiscal\Sefaz\SefazDfeDistributionService;
use App\Services\Fiscal\Sefaz\SefazDfeStorageService;
use App\Services\Fiscal\Sefaz\SefazDistributionDocumentService;
use App\Services\Fiscal\Sefaz\SefazNsuQueryService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SefazNsuManagementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        $this->company = Company::factory()->create(['document_number' => '22345678000188']);
        $this->user = User::factory()->create(['is_admin' => true, 'management_role' => 'super_admin']);
        $this->user->companies()->attach($this->company, ['role' => 'owner', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
    }

    public function test_specific_nsu_request_normalizes_deduplicates_and_queues_without_changing_cursor(): void
    {
        Livewire::test(ListSefazDistributionNsus::class)
            ->callAction('queryNsu', data: ['nsu' => '102'])
            ->assertHasNoActionErrors();
        $nsu = SefazDistributionNsu::query()->sole();
        $this->assertSame('000000000000102', $nsu->nsu);
        $this->assertSame('queued', $nsu->query_status);
        app(SefazNsuQueryService::class)->request($this->company, '000000000000102', $this->user);
        Queue::assertPushed(QuerySefazNsuJob::class, 1);
        $this->assertDatabaseMissing('company_preferences', ['key' => 'sefaz.distribuicao_dfe.ultimo_nsu']);
    }

    public function test_query_job_persists_the_requested_xml_and_links_nsu_to_detected_document(): void
    {
        $nsu = app(SefazNsuQueryService::class)->request($this->company, '102', $this->user);
        $distribution = $this->mock(SefazDfeDistributionService::class);
        $distribution->shouldReceive('distribute')->once()->withArgs(fn ($company, $mode, $value) => $company->is($this->company) && $mode === 'numero_nsu' && $value === '000000000000102')
            ->andReturn(new DfeDistributionResult(true, '138', 'Documentos localizados', '102', '102', '<retDistDFeInt/>', [new DfeDistributionDocument('102', 'procNFe_v4.00.xsd', SefazDistributionIdentityTest::fullXml())]));
        (new QuerySefazNsuJob($nsu->id))->handle($distribution, app(SefazDistributionDocumentService::class), app(SefazDfeStorageService::class));
        $nsu->refresh();
        $this->assertSame('completed', $nsu->query_status);
        $this->assertSame(SefazDistributionIdentityTest::KEY, $nsu->document->document_key);
        $this->assertSame(1, $nsu->receipts()->count());
        Livewire::test(ListSefazDistributionNsus::class)->assertCanSeeTableRecords([$nsu])
            ->mountAction(TestAction::make('receipts')->table($nsu))->assertActionMounted(TestAction::make('receipts')->table($nsu));
        $this->assertStringContainsString('Processado', view('filament.sefaz.nsu-receipts', ['receipts' => $nsu->receipts()->get()])->render());
    }

    public function test_query_job_records_not_found_and_sefaz_rejection(): void
    {
        $nsu = app(SefazNsuQueryService::class)->request($this->company, '102', $this->user);
        $distribution = $this->mock(SefazDfeDistributionService::class);
        $distribution->shouldReceive('distribute')->once()->andReturn(new DfeDistributionResult(true, '137', 'Nenhum documento', '102', '102', '<retDistDFeInt/>', []));
        (new QuerySefazNsuJob($nsu->id))->handle($distribution, app(SefazDistributionDocumentService::class), app(SefazDfeStorageService::class));
        $this->assertSame('not_found', $nsu->fresh()->query_status);
        $distribution->shouldReceive('distribute')->once()->andReturn(new DfeDistributionResult(false, '656', 'Consumo indevido', null, null, '<retDistDFeInt/>', []));
        (new QuerySefazNsuJob($nsu->id))->handle($distribution, app(SefazDistributionDocumentService::class), app(SefazDfeStorageService::class));
        $this->assertSame('failed', $nsu->fresh()->query_status);
        $this->assertStringContainsString('656', $nsu->fresh()->last_error);
    }

    public function test_nsu_listing_is_scoped_and_another_company_cannot_be_queried(): void
    {
        $other = Company::factory()->create();
        $foreign = SefazDistributionNsu::create(['company_id' => $other->id, 'nsu' => '000000000000101']);
        Livewire::test(ListSefazDistributionNsus::class)->assertCanNotSeeTableRecords([$foreign]);
        $this->expectException(HttpException::class);
        app(SefazNsuQueryService::class)->request($other, '102', $this->user);
    }

    public function test_superadmin_edit_is_audited_and_preserves_links_and_manifestation(): void
    {
        $record = $this->document();
        Livewire::test(ViewSefazDistributionDocument::class, ['record' => $record->id])
            ->callAction('editDetectedDocument', data: ['document_key' => $record->document_key, 'issuer_name' => 'Fornecedor revisado', 'document_number' => '2578', 'document_series' => '4', 'total_amount' => '490.00', 'reason' => 'Correção administrativa conferida'])
            ->assertHasNoActionErrors();
        $this->assertSame('Fornecedor revisado', $record->fresh()->issuer_name);
        $this->assertDatabaseHas('audit_entries', ['auditable_id' => $record->id, 'event' => 'sefaz_distribution.manually_edited', 'actor_user_id' => $this->user->id]);
        $this->assertSame('pending', $record->fresh()->manifestation_status->value);
    }

    public function test_non_superadmin_cannot_edit_even_by_direct_service_call(): void
    {
        $record = $this->document();
        $this->user->update(['is_admin' => false, 'management_role' => null]);
        Livewire::test(ViewSefazDistributionDocument::class, ['record' => $record->id])->assertActionHidden('editDetectedDocument');
        $this->expectException(HttpException::class);
        app(EditSefazDistributionDocumentService::class)->update($record, ['document_key' => $record->document_key, 'reason' => 'Tentativa sem permissão'], $this->user->fresh());
    }

    public function test_superadmin_cannot_change_key_to_reference_or_cross_tenant(): void
    {
        $record = $this->document();
        $this->expectException(ValidationException::class);
        app(EditSefazDistributionDocumentService::class)->update($record, ['document_key' => SefazDistributionIdentityTest::REFERENCE, 'reason' => 'Tentativa de chave incompatível'], $this->user);
    }

    public function test_a_superadmin_without_membership_cannot_edit_another_company_document(): void
    {
        $record = $this->document();
        $outsider = User::factory()->create(['is_admin' => true, 'management_role' => 'super_admin']);
        $this->expectException(HttpException::class);
        app(EditSefazDistributionDocumentService::class)->update($record, ['document_key' => $record->document_key, 'reason' => 'Tentativa de acesso a outra empresa'], $outsider);
    }

    public function test_diagnosis_and_backfill_default_to_read_only_and_backfill_is_repeatable(): void
    {
        $record = $this->document();
        $record->update(['document_key' => SefazDistributionIdentityTest::REFERENCE]);
        $before = $record->fresh()->getRawOriginal();
        $this->artisan('sefaz:diagnose-identities', ['company' => $this->company->id, '--json' => true])->assertExitCode(1);
        $this->artisan('sefaz:backfill-nsu-history', ['company' => $this->company->id])->assertSuccessful();
        $this->assertSame($before, $record->fresh()->getRawOriginal());
        $this->artisan('sefaz:backfill-nsu-history', ['company' => $this->company->id, '--apply' => true])->assertSuccessful();
        $this->artisan('sefaz:backfill-nsu-history', ['company' => $this->company->id, '--apply' => true])->assertSuccessful();
        $this->assertSame($before, $record->fresh()->getRawOriginal());
        $this->assertDatabaseCount('sefaz_distribution_receipts', 1);
    }

    private function document(): SefazDistributionDocument
    {
        return app(SefazDistributionDocumentService::class)->persistFromDistribution($this->company, new DfeDistributionDocument('102', 'procNFe_v4.00.xsd', SefazDistributionIdentityTest::fullXml()), 'batch.xml');
    }
}
