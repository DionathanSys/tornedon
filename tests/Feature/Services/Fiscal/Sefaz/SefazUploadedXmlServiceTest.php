<?php

namespace Tests\Feature\Services\Fiscal\Sefaz;

use App\Enum\SefazDistributionDocument\ImportStatus;
use App\Enum\SefazDistributionDocument\ManifestationStatus;
use App\Enum\SefazDistributionDocument\Status;
use App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\Pages\ListSefazDistributionDocuments;
use App\Models\Company;
use App\Models\User;
use App\Services\Fiscal\Sefaz\SefazUploadedXmlService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SefazUploadedXmlServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_registers_uploaded_full_xml_as_distribution_document(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $company = Company::query()->create([
            'name' => 'Empresa Upload '.Str::uuid(),
            'document_number' => '22345678000188',
            'address' => ['city' => 'Sao Paulo', 'state' => 'SP'],
            'email' => Str::uuid().'@example.com',
            'certificate' => 'certificados/teste.pfx',
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        $record = app(SefazUploadedXmlService::class)->register(
            $company,
            $this->fullXml(),
            '42260445790457000185557000000000201122876237.xml',
        );

        $this->assertTrue($record->full_xml_available);
        $this->assertSame(Status::FULL_XML_AVAILABLE, $record->status);
        $this->assertSame(ImportStatus::READY_TO_IMPORT, $record->import_status);
        $this->assertSame(ManifestationStatus::PENDING, $record->manifestation_status);
        $this->assertSame('procNFe_v4.00.xsd', $record->schema);
        $this->assertNotNull($record->full_xml_path);
        Storage::disk('local')->assertExists($record->full_xml_path);
    }

    public function test_it_ignores_uploaded_xml_issued_by_the_company(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $company = Company::query()->create([
            'name' => 'Empresa Upload Propria '.Str::uuid(),
            'document_number' => '22345678000188',
            'address' => ['city' => 'Sao Paulo', 'state' => 'SP'],
            'email' => Str::uuid().'@example.com',
            'certificate' => 'certificados/teste.pfx',
            'is_active' => true,
            'created_by' => $user->id,
        ]);

        try {
            app(SefazUploadedXmlService::class)->register(
                $company,
                $this->ownIssuedXml(),
                'own-issued.xml',
            );

            $this->fail('O XML emitido pela própria empresa deveria ser ignorado.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('O XML foi emitido pela própria empresa ativa. A inbox de DF-e aceita apenas documentos recebidos de fornecedores.', $exception->getMessage());
        }

        $this->assertDatabaseCount('sefaz_distribution_documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[DataProvider('rejectedXmlProvider')]
    public function test_it_explains_rejected_uploads_without_persisting_them(string $scenario, string $message): void
    {
        Storage::fake('local');

        $company = Company::factory()->create(['document_number' => '22345678000188']);
        $xml = match ($scenario) {
            'empty' => ' ',
            'malformed' => '<NFe>',
            'unsupported' => '<evento/>',
            'missing_key' => str_replace('Id="NFe42260445790457000185557000000000201122876237"', '', $this->fullXml()),
            'other_recipient' => str_replace('<CNPJ>22345678000188</CNPJ>', '<CNPJ>33345678000188</CNPJ>', $this->fullXml()),
            'missing_recipient' => str_replace('<CNPJ>22345678000188</CNPJ>', '', $this->fullXml()),
            'invalid_company' => $this->fullXml(),
        };

        if ($scenario === 'invalid_company') {
            $company->document_number = '';
        }

        try {
            app(SefazUploadedXmlService::class)->register($company, $xml, 'upload.xml');
            $this->fail('O XML deveria ter sido recusado.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }

        $this->assertDatabaseCount('sefaz_distribution_documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function rejectedXmlProvider(): array
    {
        return [
            ['empty', 'O arquivo XML enviado está vazio.'],
            ['malformed', 'O arquivo enviado não contém um XML válido.'],
            ['unsupported', 'O arquivo enviado não é um XML de NF-e ou resumo de NF-e compatível com a inbox de DF-e.'],
            ['missing_key', 'Id da infNFe inválido.'],
            ['other_recipient', 'O CNPJ do destinatário do XML não corresponde ao CNPJ da empresa ativa. Selecione a empresa destinatária para enviar este XML.'],
            ['missing_recipient', 'O CNPJ do destinatário do XML não corresponde ao CNPJ da empresa ativa. Selecione a empresa destinatária para enviar este XML.'],
            ['invalid_company', 'A empresa ativa não possui um CNPJ válido cadastrado.'],
        ];
    }

    public function test_upload_for_another_company_shows_a_friendly_notification(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $company = Company::factory()->create(['document_number' => '33345678000188']);
        $user->companies()->attach($company, ['role' => 'owner', 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($company);

        Livewire::test(ListSefazDistributionDocuments::class)
            ->callAction('uploadXml', data: [
                'xml_file' => [UploadedFile::fake()->createWithContent('nota.xml', $this->fullXml())],
            ])
            ->assertHasNoActionErrors()
            ->assertActionNotMounted('uploadXml')
            ->assertNotified(Notification::make()
                ->title('Upload de XMLs concluído')
                ->body("XMLs registrados: 0. Arquivos não registrados: 1.\nnota.xml: O CNPJ do destinatário do XML não corresponde ao CNPJ da empresa ativa. Selecione a empresa destinatária para enviar este XML.")
                ->danger()
                ->persistent());

        $this->assertDatabaseCount('sefaz_distribution_documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('sefaz/distribution/uploads'));
    }

    #[DataProvider('uploadBatchProvider')]
    public function test_it_uploads_multiple_xmls_and_continues_after_a_rejection(bool $includeInvalid): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $company = Company::factory()->create(['document_number' => '22345678000188']);
        $user->companies()->attach($company, ['role' => 'owner', 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($company);

        $files = [];
        if ($includeInvalid) {
            $files[] = UploadedFile::fake()->createWithContent('invalido.xml', '<evento/>');
        }
        $files[] = UploadedFile::fake()->createWithContent('nota-20.xml', $this->fullXml());
        $files[] = UploadedFile::fake()->createWithContent('nota-21.xml', str_replace(
            ['42260445790457000185557000000000201122876237', '<nNF>20</nNF>'],
            ['42260445790457000185557000000000211122876237', '<nNF>21</nNF>'],
            $this->fullXml(),
        ));

        $notification = Notification::make()->title('Upload de XMLs concluído');
        if ($includeInvalid) {
            $notification
                ->body("XMLs registrados: 2. Arquivos não registrados: 1.\ninvalido.xml: O arquivo enviado não é um XML de NF-e ou resumo de NF-e compatível com a inbox de DF-e.")
                ->warning()
                ->persistent();
        } else {
            $notification->body('XMLs registrados: 2. Arquivos não registrados: 0.')->success();
        }

        Livewire::test(ListSefazDistributionDocuments::class)
            ->callAction('uploadXml', data: ['xml_file' => $files])
            ->assertHasNoActionErrors()
            ->assertActionNotMounted('uploadXml')
            ->assertNotified($notification);

        $this->assertDatabaseCount('sefaz_distribution_documents', 2);
        $this->assertDatabaseHas('sefaz_distribution_documents', ['company_id' => $company->id, 'document_number' => '20']);
        $this->assertDatabaseHas('sefaz_distribution_documents', ['company_id' => $company->id, 'document_number' => '21']);
        $this->assertSame([], Storage::disk('local')->allFiles('sefaz/distribution/uploads'));
    }

    public static function uploadBatchProvider(): array
    {
        return [
            'valid batch' => [false],
            'partially rejected batch' => [true],
        ];
    }

    private function fullXml(): string
    {
        return <<<'XML'
<procNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">
  <NFe>
    <infNFe Id="NFe42260445790457000185557000000000201122876237" versao="4.00">
      <ide>
        <serie>0</serie>
        <nNF>20</nNF>
        <dhEmi>2026-04-23T10:00:00-03:00</dhEmi>
      </ide>
      <emit>
        <CNPJ>12345678000199</CNPJ>
        <xNome>Fornecedor XML</xNome>
      </emit>
      <dest>
        <CNPJ>22345678000188</CNPJ>
        <xNome>Empresa Destinataria</xNome>
      </dest>
      <det nItem="1">
        <prod>
          <cProd>ITEM-01</cProd>
          <xProd>Produto XML</xProd>
          <NCM>84713012</NCM>
          <CFOP>1102</CFOP>
          <uCom>UN</uCom>
          <qCom>1.0000</qCom>
          <vUnCom>100.00</vUnCom>
          <vProd>100.00</vProd>
        </prod>
      </det>
      <total>
        <ICMSTot>
          <vNF>100.00</vNF>
        </ICMSTot>
      </total>
    </infNFe>
  </NFe>
  <protNFe><infProt><chNFe>42260445790457000185557000000000201122876237</chNFe></infProt></protNFe>
</procNFe>
XML;
    }

    private function ownIssuedXml(): string
    {
        return <<<'XML'
<procNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">
  <NFe>
    <infNFe Id="NFe35260412345678000199550010000003211000000321" versao="4.00">
      <emit><CNPJ>22345678000188</CNPJ><xNome>Minha Empresa</xNome></emit>
      <dest><CNPJ>12345678000199</CNPJ><xNome>Outro Destinatario</xNome></dest>
    </infNFe>
  </NFe>
  <protNFe><infProt><chNFe>35260412345678000199550010000003211000000321</chNFe></infProt></protNFe>
</procNFe>
XML;
    }
}
