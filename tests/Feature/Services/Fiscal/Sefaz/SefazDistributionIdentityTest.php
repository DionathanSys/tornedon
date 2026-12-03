<?php

namespace Tests\Feature\Services\Fiscal\Sefaz;

use App\Enum\SefazDistributionDocument\ImportStatus;
use App\Enum\SefazDistributionDocument\ManifestationStatus;
use App\Enum\SefazDistributionDocument\Status;
use App\Models\Company;
use App\Services\Fiscal\Sefaz\DTO\DfeDistributionDocument;
use App\Services\Fiscal\Sefaz\NfeXmlIdentity;
use App\Services\Fiscal\Sefaz\SefazDfeDistributionService;
use App\Services\Fiscal\Sefaz\SefazDistributionDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SefazDistributionIdentityTest extends TestCase
{
    use RefreshDatabase;

    public const KEY = '42261229689354000177550040000025781099742102';

    public const REFERENCE = '42261129689354000177550010000275231197247644';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public static function orders(): array
    {
        return ['summary only' => [['summary']], 'full only' => [['full']], 'summary then full' => [['summary', 'full']], 'full then summary' => [['full', 'summary']]];
    }

    #[DataProvider('orders')]
    public function test_document_identity_history_and_state_are_independent_of_order(array $order): void
    {
        $company = Company::factory()->create(['document_number' => '22345678000188']);
        $service = app(SefazDistributionDocumentService::class);
        $id = null;
        foreach ($order as $kind) {
            $record = $service->persistFromDistribution($company, $this->document($kind), 'batch.xml');
            $this->assertNotNull($record);
            $id ??= $record->id;
            $this->assertSame($id, $record->id);
        }
        $record->refresh();
        $hasFull = in_array('full', $order, true);
        $this->assertDatabaseCount('sefaz_distribution_documents', 1);
        $this->assertDatabaseCount('sefaz_distribution_receipts', count($order));
        $this->assertDatabaseCount('sefaz_distribution_nsus', count($order));
        $this->assertSame(self::KEY, $record->document_key);
        $this->assertSame($hasFull, $record->full_xml_available);
        $this->assertSame($hasFull ? ImportStatus::READY_TO_IMPORT : ImportStatus::PENDING_XML, $record->import_status);
        $this->assertSame('2578', $record->document_number);
        $this->assertSame('4', $record->document_series);
        $this->assertSame('490.00', $record->total_amount);
        $this->assertSame(ManifestationStatus::PENDING, $record->manifestation_status);
    }

    public function test_soap_parser_never_uses_references_even_with_multiple_referenced_invoices(): void
    {
        $xml = self::fullXml();
        $zip = base64_encode(gzencode($xml));
        $response = '<retDistDFeInt xmlns="http://www.portalfiscal.inf.br/nfe"><cStat>138</cStat><loteDistDFeInt><docZip NSU="102" schema="procNFe_v4.00.xsd">'.$zip.'</docZip></loteDistDFeInt></retDistDFeInt>';
        $result = app(SefazDfeDistributionService::class)->parseSoapResponse($response);
        $this->assertSame(self::KEY, $result->documents[0]->accessKey);
        $company = Company::factory()->create(['document_number' => '22345678000188']);
        $record = app(SefazDistributionDocumentService::class)->persistFromDistribution($company, $result->documents[0], 'batch.xml');
        $this->assertSame(self::KEY, $record->document_key);
        $this->assertDatabaseMissing('sefaz_distribution_documents', ['document_key' => self::REFERENCE]);
        $this->assertSame(self::KEY, (new NfeXmlIdentity)->parse(str_replace('<NFref><refNFe>'.self::KEY.'</refNFe></NFref>', '', $xml))['key']);
    }

    public function test_same_nsu_is_idempotent_and_different_nsus_keep_history_and_manual_information(): void
    {
        $company = Company::factory()->create(['document_number' => '22345678000188']);
        $service = app(SefazDistributionDocumentService::class);
        $record = $service->persistFromDistribution($company, $this->document('full'), 'batch.xml');
        $record->update(['manifestation_status' => ManifestationStatus::ACCEPTED, 'distribution_payload' => ['manifestation' => ['protocol' => 'saved']], 'items_json' => [['line' => 1, 'product_code' => 'P1', 'product_id' => 99, 'product_unit' => 'CX']], 'imported_at' => now(), 'status' => Status::IMPORTED, 'import_status' => ImportStatus::IMPORTED]);
        $auditCount = $record->auditEntries()->count();
        $again = $service->persistFromDistribution($company, $this->document('full'), 'another-batch.xml');
        $this->assertSame($record->id, $again->id);
        $this->assertSame($auditCount, $record->auditEntries()->count());
        $service->persistFromDistribution($company, $this->document('full', '103'), 'batch.xml');
        $service->persistFromDistribution($company, $this->document('summary'), 'batch.xml');
        $record->refresh();
        $this->assertSame(Status::IMPORTED, $record->status);
        $this->assertSame(ImportStatus::IMPORTED, $record->import_status);
        $this->assertTrue($record->full_xml_available);
        $this->assertSame(99, $record->items_json[0]['product_id']);
        $this->assertSame('saved', $record->distribution_payload['manifestation']['protocol']);
        $this->assertDatabaseCount('sefaz_distribution_receipts', 3);
        $this->assertSame('000000000000103', $record->nsu);
    }

    public function test_protocol_divergence_and_conflicting_nsu_are_preserved_without_overwriting_document(): void
    {
        $company = Company::factory()->create(['document_number' => '22345678000188']);
        $service = app(SefazDistributionDocumentService::class);
        $bad = str_replace('<chNFe>'.self::KEY.'</chNFe>', '<chNFe>'.self::REFERENCE.'</chNFe>', self::fullXml());
        $this->assertNull($service->persistFromDistribution($company, new DfeDistributionDocument('102', 'procNFe', $bad, self::KEY), 'batch.xml'));
        $this->assertDatabaseCount('sefaz_distribution_documents', 0);
        $this->assertDatabaseHas('sefaz_distribution_receipts', ['nsu' => '000000000000102', 'status' => 'rejected']);
        $record = $service->persistFromDistribution($company, $this->document('full', '103'), 'batch.xml');
        $this->assertNull($service->persistFromDistribution($company, new DfeDistributionDocument('103', 'procNFe', str_replace('490.00', '999.00', self::fullXml())), 'batch.xml'));
        $this->assertSame('490.00', $record->fresh()->total_amount);
        $this->assertDatabaseCount('sefaz_distribution_receipts', 3);
    }

    public function test_tenants_have_independent_nsu_and_document_identity_and_wrong_recipient_is_rejected(): void
    {
        $a = Company::factory()->create(['document_number' => '22345678000188']);
        $b = Company::factory()->create(['document_number' => '33345678000188']);
        $service = app(SefazDistributionDocumentService::class);
        $first = $service->persistFromDistribution($a, $this->document('summary'), 'batch.xml');
        $second = $service->persistFromDistribution($b, $this->document('summary'), 'batch.xml');
        $this->assertNotSame($first->id, $second->id);
        $this->assertNull($service->persistFromDistribution($b, $this->document('full'), 'batch.xml'));
        $this->assertSame(1, $first->receipts()->count());
        $this->assertSame(1, $second->receipts()->count());
        $this->assertDatabaseCount('sefaz_distribution_nsus', 3);
    }

    public function test_namespaces_are_respected_and_prefix_does_not_change_identity(): void
    {
        $xml = '<f:resNFe xmlns:f="http://www.portalfiscal.inf.br/nfe"><f:chNFe>'.self::KEY.'</f:chNFe></f:resNFe>';
        $this->assertSame(self::KEY, (new NfeXmlIdentity)->parse($xml)['key']);
        $this->expectException(\InvalidArgumentException::class);
        (new NfeXmlIdentity)->parse(str_replace(NfeXmlIdentity::NAMESPACE, 'urn:foreign', $xml));
    }

    public function test_late_job_failures_use_current_state_and_do_not_regress_a_completed_document(): void
    {
        $company = Company::factory()->create(['document_number' => '22345678000188']);
        $service = app(SefazDistributionDocumentService::class);
        $stale = $service->persistFromDistribution($company, $this->document('summary'), 'batch.xml');
        $current = $service->persistFromDistribution($company, $this->document('full'), 'batch.xml');
        $current->update(['imported_at' => now(), 'status' => Status::IMPORTED, 'import_status' => ImportStatus::IMPORTED, 'manifestation_status' => ManifestationStatus::ACCEPTED]);
        $service->markRefreshFailure($stale, 'Erro tardio');
        $service->markImportFailure($stale, 'Erro tardio');
        $service->markManifestationFailure($stale, 'Erro tardio');
        $service->prepareManualManifestationRetry($stale);
        $service->markManifestationResult($stale, ['event_status_code' => '999']);
        $current->refresh();
        $this->assertSame(Status::IMPORTED, $current->status);
        $this->assertSame(ImportStatus::IMPORTED, $current->import_status);
        $this->assertSame(ManifestationStatus::ACCEPTED, $current->manifestation_status);
    }

    public function test_repeated_summary_preserves_existing_manifestation_and_ignored_state(): void
    {
        $company = Company::factory()->create(['document_number' => '22345678000188']);
        $service = app(SefazDistributionDocumentService::class);
        $record = $service->persistFromDistribution($company, $this->document('summary'), 'batch.xml');
        $record->update(['status' => Status::ERROR, 'manifestation_status' => ManifestationStatus::REJECTED, 'import_status' => ImportStatus::IGNORED, 'ignore_reason' => 'Conferido manualmente']);
        $service->persistFromDistribution($company, $this->document('summary', '101'), 'batch.xml');
        $record->refresh();
        $this->assertSame(ManifestationStatus::REJECTED, $record->manifestation_status);
        $this->assertSame(ImportStatus::IGNORED, $record->import_status);
        $this->assertSame('Conferido manualmente', $record->ignore_reason);
    }

    private function document(string $kind, ?string $nsu = null): DfeDistributionDocument
    {
        return new DfeDistributionDocument($nsu ?? ($kind === 'summary' ? '100' : '102'), $kind === 'summary' ? 'resNFe_v1.01.xsd' : 'procNFe_v4.00.xsd', $kind === 'summary' ? self::summaryXml() : self::fullXml(), self::REFERENCE);
    }

    public static function summaryXml(): string
    {
        return '<resNFe xmlns="http://www.portalfiscal.inf.br/nfe"><chNFe>'.self::KEY.'</chNFe><CNPJ>29689354000177</CNPJ><xNome>Fornecedor</xNome><dhEmi>2026-12-01T10:00:00-03:00</dhEmi><vNF>490.00</vNF></resNFe>';
    }

    public static function fullXml(): string
    {
        return '<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe"><NFe><infNFe Id="NFe'.self::KEY.'"><ide><nNF>2578</nNF><serie>4</serie><NFref><refNFe>'.self::REFERENCE.'</refNFe></NFref><NFref><refNFe>'.self::KEY.'</refNFe></NFref></ide><emit><CNPJ>29689354000177</CNPJ><xNome>Fornecedor</xNome></emit><dest><CNPJ>22345678000188</CNPJ></dest><det nItem="1"><prod><cProd>P1</cProd><xProd>Produto</xProd><qCom>1</qCom><vUnCom>490.00</vUnCom></prod></det><total><ICMSTot><vNF>490.00</vNF></ICMSTot></total></infNFe></NFe><protNFe><infProt><chNFe>'.self::KEY.'</chNFe></infProt></protNFe></nfeProc>';
    }
}
