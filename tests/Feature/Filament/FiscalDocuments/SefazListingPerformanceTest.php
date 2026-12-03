<?php

namespace Tests\Feature\Filament\FiscalDocuments;

use App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\Actions\SefazListingAccess;
use App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\Pages\ListSefazDistributionDocuments;
use App\Filament\Clusters\Financial\Resources\SefazDistributionNsus\Pages\ListSefazDistributionNsus;
use App\Models\Company;
use App\Models\SefazDistributionDocument;
use App\Models\SefazDistributionNsu;
use App\Models\SefazDistributionReceipt;
use App\Models\User;
use App\Services\Access\CompanyTeamService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SefazListingPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private array $measurements = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['is_admin' => true, 'management_role' => 'super_admin']);
        $this->company = Company::factory()->create();
        $this->owner->companies()->attach($this->company, ['role' => 'owner', 'is_active' => true]);
        $this->actingAs($this->owner);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->company);
    }

    public static function actors(): array
    {
        return ['superadministrator' => [false], 'tenant role' => [true]];
    }

    #[DataProvider('actors')]
    public function test_query_counts_do_not_grow_with_rows_and_payloads_are_not_loaded(bool $managed): void
    {
        $first = $this->createRecord(1);
        $actor = $this->owner;
        if ($managed) {
            $teams = app(CompanyTeamService::class);
            $role = $teams->saveRole($this->owner, $this->company, ['name' => 'Fiscal NSUs', 'panels' => ['admin'], 'permissions' => [
                'sefaz_documents.view' => 'company', 'sefaz_documents.update' => 'company',
            ]]);
            $actor = User::factory()->create();
            $teams->assign($this->owner, $this->company, $actor, [$role->id]);
        }
        $this->actingAs($actor);
        $small = [];
        foreach ([ListSefazDistributionDocuments::class, ListSefazDistributionNsus::class] as $page) {
            $small[$page] = $this->measure($page, 1);
        }

        // Seed outside the measured rendering and without requiring operational create grants.
        $this->actingAs($this->owner);
        for ($i = 2; $i <= 20; $i++) {
            $this->createRecord($i);
        }
        $this->actingAs($actor);
        foreach ([ListSefazDistributionDocuments::class, ListSefazDistributionNsus::class] as $page) {
            $large = $this->measure($page, 20);
            $this->assertLessThanOrEqual($small[$page] + 2, $large, json_encode($this->measurements));
        }
        $this->assertSame(1, $first->receipts()->count());
        $totals = collect($this->measurements)->map(fn ($measurements) => array_map(fn ($measurement) => $measurement['total'], $measurements));
        fwrite(STDOUT, PHP_EOL.'SEFAZ listing queries ('.($managed ? 'role' : 'superadmin').'): '.$totals->toJson().PHP_EOL);
    }

    public function test_query_grants_are_reloaded_on_livewire_refresh_and_foreign_records_are_denied(): void
    {
        $record = $this->createRecord(1);
        $teams = app(CompanyTeamService::class);
        $data = ['name' => 'Operador NSUs', 'panels' => ['admin'], 'permissions' => [
            'sefaz_documents.view' => 'company', 'sefaz_documents.update' => 'company',
        ]];
        $role = $teams->saveRole($this->owner, $this->company, $data);
        $member = User::factory()->create();
        $teams->assign($this->owner, $this->company, $member, [$role->id]);
        $this->actingAs($member);
        $nsu = $record->nsus()->sole();
        $page = Livewire::test(ListSefazDistributionNsus::class)->assertTableActionVisible('queryXml', $nsu);
        $teams->saveRole($this->owner, $this->company, [...$data, 'permissions' => ['sefaz_documents.view' => 'company']], $role->id);
        $page->call('$refresh')->assertTableActionHidden('queryXml', $nsu);
        $this->assertFalse((new SefazListingAccess)->canQueryNsu(Company::factory()->create()->id));
    }

    public function test_edit_permission_is_reloaded_after_revocation_and_rejects_foreign_documents(): void
    {
        $record = $this->createRecord(1);
        $this->actingAs($this->owner);
        $page = Livewire::test(ListSefazDistributionDocuments::class)->assertTableActionVisible('editDetectedDocument', $record);
        $foreign = new SefazDistributionDocument(['company_id' => Company::factory()->create()->id]);
        $this->assertFalse((new SefazListingAccess)->canEdit($foreign));
        $this->owner->update(['is_admin' => false, 'management_role' => null]);
        $page->call('$refresh')->assertTableActionHidden('editDetectedDocument', $record);
    }

    public function test_polling_only_runs_when_the_visible_page_contains_pending_queries(): void
    {
        $this->createRecord(1);
        $this->actingAs($this->owner);
        $page = Livewire::test(ListSefazDistributionNsus::class);
        $this->assertNull($page->instance()->getTable()->getPollingInterval());
        SefazDistributionNsu::query()->update(['query_status' => 'queued']);
        $page->call('$refresh');
        $this->assertSame('15s', $page->instance()->getTable()->getPollingInterval());
    }

    private function measure(string $page, int $rows): int
    {
        $component = Livewire::test($page)->assertSuccessful();
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $component->set('tableRecordsPerPage', 25)->assertSuccessful();
            $records = $component->instance()->getTableRecords();
            $this->assertCount($rows, $records->items());
            foreach ($records as $record) {
                if ($record instanceof SefazDistributionNsu) {
                    $this->assertTrue($record->relationLoaded('document'));
                    $this->assertSame(1, $record->receipts_count);
                    $document = $record->document;
                    $this->assertFalse($record->relationLoaded('receipts'));
                    $this->assertArrayNotHasKey('raw_response_path', $record->getAttributes());
                } else {
                    $document = $record;
                }
                $this->assertArrayNotHasKey('items_json', $document->getAttributes());
                $this->assertArrayNotHasKey('distribution_payload', $document->getAttributes());
                $this->assertFalse($document->relationLoaded('company'));
            }
            $queries = collect(DB::getQueryLog())->pluck('query');
            $this->assertFalse($queries->contains(fn ($sql) => str_contains($sql, 'audit_entries')));
            $this->assertFalse($queries->contains(fn ($sql) => str_contains($sql, 'account_payable_installments')));
            $this->assertFalse($queries->contains(fn ($sql) => str_contains($sql, 'select * from "sefaz_distribution_receipts"')));
            $this->measurements[$page][$rows] = ['total' => $queries->count(), 'queries' => $queries->countBy()->sortDesc()->take(8)->all()];

            return $queries->count();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    private function createRecord(int $number): SefazDistributionDocument
    {
        $nsu = str_pad((string) $number, 15, '0', STR_PAD_LEFT);
        $record = SefazDistributionDocument::create([
            'company_id' => $this->company->id, 'document_key' => str_pad((string) $number, 44, '0', STR_PAD_LEFT),
            'document_number' => (string) $number, 'status' => 'detected_summary', 'manifestation_status' => 'pending',
            'import_status' => 'pending_xml', 'nsu' => $nsu, 'issued_at' => now(),
            'items_json' => [['description' => str_repeat('item', 1000)]], 'distribution_payload' => ['xml' => str_repeat('payload', 1000)],
        ]);
        $parent = SefazDistributionNsu::create(['company_id' => $this->company->id, 'nsu' => $nsu, 'sefaz_distribution_document_id' => $record->id]);
        SefazDistributionReceipt::create([
            'company_id' => $this->company->id, 'sefaz_distribution_nsu_id' => $parent->id, 'sefaz_distribution_document_id' => $record->id,
            'nsu' => $nsu, 'schema' => 'resNFe', 'xml_hash' => hash('sha256', $nsu), 'fingerprint' => hash('sha256', $nsu), 'xml_path' => 'not-loaded.xml', 'status' => 'processed',
        ]);

        return $record;
    }
}
