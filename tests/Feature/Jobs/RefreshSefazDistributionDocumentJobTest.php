<?php

namespace Tests\Feature\Jobs;

use App\Enum\SefazDistributionDocument\ImportStatus;
use App\Enum\SefazDistributionDocument\ManifestationStatus;
use App\Enum\SefazDistributionDocument\Status;
use App\Jobs\RefreshSefazDistributionDocumentJob;
use App\Models\Company;
use App\Models\SefazDistributionDocument;
use App\Models\User;
use App\Services\Fiscal\Sefaz\DTO\DfeDistributionDocument;
use App\Services\Fiscal\Sefaz\DTO\DfeDistributionResult;
use App\Services\Fiscal\Sefaz\SefazDfeDistributionService;
use App\Services\Fiscal\Sefaz\SefazDfeStorageService;
use App\Services\Fiscal\Sefaz\SefazDistributionDocumentService;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class RefreshSefazDistributionDocumentJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_promotes_document_to_full_xml_available(): void
    {
        Storage::fake('local');

        $company = $this->createCompany();
        $document = SefazDistributionDocument::query()->create([
            'company_id' => $company->id,
            'document_key' => '35260412345678000199550010000003211000000321',
            'nsu' => '000000000000050',
            'schema' => 'resNFe_v1.01.xsd',
            'document_type' => 'nfe',
            'status' => Status::MANIFESTED_WAITING_FULL_XML,
            'manifestation_status' => ManifestationStatus::ACCEPTED,
            'full_xml_available' => false,
            'summary_xml_path' => 'sefaz/distribution/company-'.$company->id.'/summary.xml',
            'last_seen_at' => now(),
        ]);

        app(SefazDistributionDocumentService::class)->persistFromDistribution($company, new DfeDistributionDocument(
            nsu: '000000000000050',
            schema: 'resNFe_v1.01.xsd',
            xml: '<resNFe xmlns="http://www.portalfiscal.inf.br/nfe"><chNFe>'.$document->document_key.'</chNFe><CNPJ>12345678000199</CNPJ><xNome>Fornecedor Teste</xNome></resNFe>',
            accessKey: $document->document_key,
        ), 'summary-response.xml');

        $service = Mockery::mock(SefazDfeDistributionService::class);
        $service->shouldReceive('distribute')
            ->once()
            ->withArgs(fn (Company $actualCompany, string $mode, string $value): bool => $actualCompany->is($company)
                && $mode === 'chave_acesso' && $value === $document->document_key)
            ->andReturn(new DfeDistributionResult(
                success: true,
                statusCode: '138',
                statusMessage: 'Documento localizado',
                ultNsu: '000000000000050',
                maxNsu: '000000000000050',
                rawXml: '<retDistDFeInt/>',
                documents: [
                    new DfeDistributionDocument(
                        nsu: '000000000000051',
                        schema: 'procNFe_v4.00.xsd',
                        xml: $this->fullXml(),
                        accessKey: '35260412345678000199550010000003211000000321',
                    ),
                ],
            ));

        $this->app->instance(SefazDfeDistributionService::class, $service);

        $job = new RefreshSefazDistributionDocumentJob($document->id, 1);
        $job->handle(
            app(SefazDfeDistributionService::class),
            app(SefazDistributionDocumentService::class),
            app(SefazDfeStorageService::class),
        );

        $document->refresh();

        $this->assertTrue($document->full_xml_available);
        $this->assertSame(Status::FULL_XML_AVAILABLE, $document->status);
        $this->assertSame(ImportStatus::READY_TO_IMPORT, $document->import_status);
        $this->assertNotNull($document->import_ready_at);
        $this->assertCount(1, $document->items_json ?? []);
        $this->assertNotNull($document->full_xml_path);
        $this->assertSame('000000000000051', $document->nsu);
        $this->assertDatabaseCount('sefaz_distribution_receipts', 2);
        $this->assertSame('138', data_get($document->distribution_payload, 'refresh.status_code'));
        Storage::disk('local')->assertExists($document->full_xml_path);
    }

    public function test_job_recovers_full_xml_when_the_stored_file_is_missing(): void
    {
        Storage::fake('local');

        $company = $this->createCompany();
        $document = SefazDistributionDocument::query()->create([
            'company_id' => $company->id,
            'document_key' => '35260412345678000199550010000003211000000321',
            'nsu' => '000000000000050',
            'schema' => 'procNFe_v4.00.xsd',
            'document_type' => 'nfe',
            'status' => Status::FULL_XML_AVAILABLE,
            'manifestation_status' => ManifestationStatus::ACCEPTED,
            'full_xml_available' => true,
            'full_xml_path' => 'sefaz/distribution/company-'.$company->id.'/missing.xml',
            'import_status' => ImportStatus::READY_TO_IMPORT,
            'last_seen_at' => now(),
        ]);

        $this->assertFalse(Storage::disk('local')->exists($document->full_xml_path));

        $service = Mockery::mock(SefazDfeDistributionService::class);
        $service->shouldReceive('distribute')
            ->once()
            ->withArgs(function (Company $actualCompany, string $mode, string $value) use ($company): bool {
                return $actualCompany->is($company)
                    && $mode === 'chave_acesso'
                    && $value === '35260412345678000199550010000003211000000321';
            })
            ->andReturn(new DfeDistributionResult(
                success: true,
                statusCode: '138',
                statusMessage: 'Documento localizado',
                ultNsu: '000000000000050',
                maxNsu: '000000000000050',
                rawXml: '<retDistDFeInt/>',
                documents: [
                    new DfeDistributionDocument(
                        nsu: '000000000000050',
                        schema: 'procNFe_v4.00.xsd',
                        xml: $this->fullXml(),
                        accessKey: '35260412345678000199550010000003211000000321',
                    ),
                ],
            ));

        $this->app->instance(SefazDfeDistributionService::class, $service);

        $job = new RefreshSefazDistributionDocumentJob($document->id, 1);
        $job->handle(
            app(SefazDfeDistributionService::class),
            app(SefazDistributionDocumentService::class),
            app(SefazDfeStorageService::class),
        );

        $document->refresh();

        $this->assertTrue($document->full_xml_available);
        $this->assertSame(Status::FULL_XML_AVAILABLE, $document->status);
        $this->assertNotSame('sefaz/distribution/company-'.$company->id.'/missing.xml', $document->full_xml_path);
        Storage::disk('local')->assertExists($document->full_xml_path);
    }

    public function test_it_records_an_empty_response_and_enqueues_the_next_attempt_despite_the_current_unique_lock(): void
    {
        Storage::fake('local');
        Queue::fake();
        Log::spy();
        $this->freezeTime();
        $document = $this->createWaitingDocument();
        $job = new RefreshSefazDistributionDocumentJob($document->id, 1);
        $lock = new UniqueLock(Cache::store());
        $this->assertTrue($lock->acquire($job));

        try {
            $service = Mockery::mock(SefazDfeDistributionService::class);
            $service->shouldReceive('distribute')->once()->andReturn(new DfeDistributionResult(
                success: true, statusCode: '137', statusMessage: 'Nenhum documento localizado',
                ultNsu: null, maxNsu: null, rawXml: '<retDistDFeInt><cStat>137</cStat></retDistDFeInt>',
            ));

            $job->handle($service, app(SefazDistributionDocumentService::class), app(SefazDfeStorageService::class));

            $document->refresh();
            $this->assertSame(ManifestationStatus::ACCEPTED, $document->manifestation_status);
            $this->assertSame(Status::MANIFESTED_WAITING_FULL_XML, $document->status);
            $this->assertSame('137', data_get($document->distribution_payload, 'refresh.status_code'));
            $this->assertSame('chave_acesso', data_get($document->distribution_payload, 'refresh.query_mode'));
            Storage::disk('local')->assertExists($document->raw_response_path);
            Queue::assertPushed(RefreshSefazDistributionDocumentJob::class, fn ($retry): bool => $retry->uniqueId() === (new RefreshSefazDistributionDocumentJob($document->id, 2))->uniqueId()
                && $retry->delay->equalTo(now()->addMinutes(5)));
            Log::shouldHaveReceived('info')->with('RefreshSefazDistributionDocumentJob: resposta da SEFAZ na busca do XML completo', Mockery::on(fn ($context): bool => $context['status_code'] === '137'))->once();
        } finally {
            $lock->release($job);
            $lock->release(new RefreshSefazDistributionDocumentJob($document->id, 2));
        }
    }

    public function test_it_preserves_a_sefaz_rejection_instead_of_silently_retrying(): void
    {
        Storage::fake('local');
        Queue::fake();
        $document = $this->createWaitingDocument();
        $service = Mockery::mock(SefazDfeDistributionService::class);
        $service->shouldReceive('distribute')->once()->andReturn(new DfeDistributionResult(
            success: false, statusCode: '656', statusMessage: 'Consumo indevido',
            ultNsu: null, maxNsu: null, rawXml: '<retDistDFeInt><cStat>656</cStat></retDistDFeInt>',
        ));

        (new RefreshSefazDistributionDocumentJob($document->id))->handle(
            $service, app(SefazDistributionDocumentService::class), app(SefazDfeStorageService::class),
        );

        $document->refresh();
        $this->assertSame(Status::ERROR, $document->status);
        $this->assertSame(ManifestationStatus::ACCEPTED, $document->manifestation_status);
        $this->assertStringContainsString('656 - Consumo indevido', $document->last_error_message);
        $this->assertSame('656', data_get($document->distribution_payload, 'refresh.status_code'));
        Storage::disk('local')->assertExists($document->raw_response_path);
        Queue::assertNothingPushed();
    }

    public function test_it_records_the_last_sefaz_response_when_automatic_attempts_are_exhausted(): void
    {
        Storage::fake('local');
        Queue::fake();
        $document = $this->createWaitingDocument();
        $service = Mockery::mock(SefazDfeDistributionService::class);
        $service->shouldReceive('distribute')->once()->andReturn(new DfeDistributionResult(
            success: true, statusCode: '137', statusMessage: 'Nenhum documento localizado',
            ultNsu: null, maxNsu: null, rawXml: '<retDistDFeInt/>',
        ));

        (new RefreshSefazDistributionDocumentJob($document->id, 6))->handle(
            $service, app(SefazDistributionDocumentService::class), app(SefazDfeStorageService::class),
        );

        $document->refresh();
        $this->assertSame(6, data_get($document->distribution_payload, 'refresh.attempt_number'));
        $this->assertSame('137', data_get($document->distribution_payload, 'refresh.status_code'));
        $this->assertStringContainsString('137 - Nenhum documento localizado', $document->last_error_message);
        Queue::assertNothingPushed();
    }

    public function test_it_does_not_persist_a_different_invoice_returned_by_the_key_query(): void
    {
        Storage::fake('local');
        Queue::fake();
        $document = $this->createWaitingDocument();
        $otherKey = '35260412345678000199550010000003221000000322';
        $service = Mockery::mock(SefazDfeDistributionService::class);
        $service->shouldReceive('distribute')->once()->andReturn(new DfeDistributionResult(
            success: true, statusCode: '138', statusMessage: 'Documento localizado',
            ultNsu: null, maxNsu: null, rawXml: '<retDistDFeInt/>',
            documents: [new DfeDistributionDocument(
                '000000000000051', 'procNFe_v4.00.xsd',
                str_replace($document->document_key, $otherKey, $this->fullXml()), $otherKey,
            )],
        ));

        (new RefreshSefazDistributionDocumentJob($document->id))->handle(
            $service, app(SefazDistributionDocumentService::class), app(SefazDfeStorageService::class),
        );

        $document->refresh();
        $this->assertFalse($document->full_xml_available);
        $this->assertStringContainsString('chave de acesso diferente', $document->last_error_message);
        $this->assertDatabaseCount('sefaz_distribution_documents', 1);
        $this->assertDatabaseCount('sefaz_distribution_receipts', 0);
        Queue::assertNothingPushed();
    }

    private function createWaitingDocument(): SefazDistributionDocument
    {
        return SefazDistributionDocument::query()->create([
            'company_id' => $this->createCompany()->id,
            'document_key' => '35260412345678000199550010000003211000000321',
            'nsu' => '000000000000050',
            'schema' => 'resNFe_v1.01.xsd',
            'document_type' => 'nfe',
            'status' => Status::MANIFESTED_WAITING_FULL_XML,
            'manifestation_status' => ManifestationStatus::ACCEPTED,
            'full_xml_available' => false,
            'last_seen_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    private function createCompany(): Company
    {
        $user = User::factory()->create();

        return Company::query()->create([
            'name' => 'Empresa Refresh '.Str::uuid(),
            'document_number' => '22345678000188',
            'address' => ['city' => 'Sao Paulo', 'state' => 'SP'],
            'email' => Str::uuid().'@example.com',
            'certificate' => 'certificados/teste.pfx',
            'is_active' => true,
            'created_by' => $user->id,
        ]);
    }

    private function fullXml(): string
    {
        return <<<'XML'
<procNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">
  <NFe>
    <infNFe Id="NFe35260412345678000199550010000003211000000321" versao="4.00">
      <ide>
        <serie>1</serie>
        <nNF>321</nNF>
        <dhEmi>2026-04-19T10:00:00-03:00</dhEmi>
      </ide>
      <emit>
        <CNPJ>12345678000199</CNPJ>
        <xNome>Fornecedor Teste</xNome>
      </emit>
      <dest>
        <CNPJ>22345678000188</CNPJ>
        <xNome>Empresa Destinataria</xNome>
      </dest>
      <det nItem="1">
        <prod>
          <cProd>P001</cProd>
          <xProd>Produto Teste</xProd>
          <NCM>84713012</NCM>
          <CFOP>1102</CFOP>
          <uCom>UN</uCom>
          <qCom>2.0000</qCom>
          <vUnCom>75.4950</vUnCom>
          <vProd>150.99</vProd>
        </prod>
      </det>
      <total>
        <ICMSTot>
          <vNF>150.99</vNF>
        </ICMSTot>
      </total>
    </infNFe>
  </NFe>
  <protNFe><infProt><chNFe>35260412345678000199550010000003211000000321</chNFe></infProt></protNFe>
</procNFe>
XML;
    }
}
