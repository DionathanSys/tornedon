<?php

namespace Tests\Feature\Filament;

use App\Enum\FiscalDocument\OperationType;
use App\Filament\Clusters\Financial\Resources\FiscalDocuments\FiscalDocumentResource as IncomingFiscalDocumentResource;
use App\Filament\Clusters\Financial\Resources\Invoices\InvoiceResource;
use App\Filament\Clusters\Sales\Resources\FiscalDocuments\FiscalDocumentResource as OutgoingFiscalDocumentResource;
use App\Filament\Clusters\Sales\Resources\ServiceOrders\ServiceOrderResource;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\ServiceOrder;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $otherCompany;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->company = Company::factory()->create();
        $this->otherCompany = Company::factory()->create();
        foreach ([$this->company, $this->otherCompany] as $company) {
            $this->user->companies()->attach($company, ['role' => 'owner', 'is_active' => true]);
        }

        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        Filament::bootCurrentPanel();
    }

    public function test_service_orders_are_searchable_by_number_only_in_current_company(): void
    {
        $order = ServiceOrder::factory()->create([
            'company_id' => $this->company->id,
            'created_by' => $this->user->id,
            'number' => 'OS-87421',
        ]);

        $this->assertSearchIsTenantScoped(ServiceOrderResource::class, $order, ['87421']);
    }

    public function test_invoices_are_searchable_by_number_only_in_current_company(): void
    {
        $invoice = Invoice::create([
            'company_id' => $this->company->id,
            'customer_id' => Partner::factory()->create()->id,
            'created_by' => $this->user->id,
            'invoice_number' => 'FAT-87421',
            'invoice_date' => today(),
            'status' => 'pending',
        ]);

        $this->assertSearchIsTenantScoped(InvoiceResource::class, $invoice, ['87421']);
    }

    public function test_fiscal_documents_are_searchable_by_number_or_key_only_in_current_company_and_operation(): void
    {
        foreach ([IncomingFiscalDocumentResource::class => OperationType::ENTRADA,
            OutgoingFiscalDocumentResource::class => OperationType::SAIDA] as $resource => $operation) {
            $document = FiscalDocument::create([
                'company_id' => $this->company->id,
                'customer_id' => Partner::factory()->create()->id,
                'created_by' => $this->user->id,
                'document_type' => 'nfe',
                'status' => 'pending',
                'operation_type' => $operation,
                'document_number' => '87421',
                'document_key' => str_repeat((string) $operation->value, 44),
                'issued_at' => today(),
                'movement_at' => today(),
            ]);

            $this->assertSearchIsTenantScoped($resource, $document, ['87421', $document->document_key]);
        }

        // Both operation types share the same number, but each resource must return its own note.
        foreach ([IncomingFiscalDocumentResource::class, OutgoingFiscalDocumentResource::class] as $resource) {
            $this->assertCount(1, $resource::getGlobalSearchResults('87421'));
        }
    }

    private function assertSearchIsTenantScoped(string $resource, Model $record, array $searches): void
    {
        $otherRecord = $record->replicate();
        $otherRecord->company_id = $this->otherCompany->id;
        $otherRecord->saveQuietly();

        $this->assertTrue($resource::canGloballySearch());

        foreach ([$this->company->id => $record, $this->otherCompany->id => $otherRecord] as $companyId => $expectedRecord) {
            Filament::setTenant($companyId === $this->company->id ? $this->company : $this->otherCompany);

            foreach ($searches as $search) {
                $results = $resource::getGlobalSearchResults($search);
                $this->assertCount(1, $results);
                $this->assertSame($resource::getGlobalSearchResultTitle($expectedRecord), $results->first()->title);
                $this->assertSame($resource::getUrl('edit', ['record' => $expectedRecord]), $results->first()->url);

                if ($expectedRecord instanceof FiscalDocument) {
                    $this->assertSame(['Chave de acesso' => $expectedRecord->document_key], $results->first()->details);
                }
            }

            $this->assertCount(0, $resource::getGlobalSearchResults('inexistente'));
        }

        Filament::setTenant($this->company);
    }
}
