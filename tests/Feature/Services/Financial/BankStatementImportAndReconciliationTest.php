<?php

namespace Tests\Feature\Services\Financial;

use App\Enum\AccountPayable\Status as AccountPayableStatus;
use App\Enum\AccountReceivable\Status as AccountReceivableStatus;
use App\Enum\Financial\CashMovementDirection;
use App\Enum\Financial\FinancialAccountType;
use App\Enum\Invoice\Status as InvoiceStatus;
use App\Enum\Payment\Method as PaymentMethod;
use App\Filament\Clusters\Financial\Resources\BankStatementImports\Pages\ListBankStatementImports;
use App\Filament\Clusters\Financial\Resources\BankStatementImports\Pages\ViewBankStatementImport;
use App\Filament\Clusters\Financial\Resources\BankStatementImports\RelationManagers\LinesRelationManager;
use App\Filament\Clusters\Financial\Resources\BankStatementLines\Pages\ListBankStatementLines;
use App\Forms\Components\BankReconciliationWorkbench;
use App\Models\AccountPayable;
use App\Models\AccountPayableInstallment;
use App\Models\AccountPayableInstallmentPayment;
use App\Models\AccountReceivable;
use App\Models\AccountReceivableInstallment;
use App\Models\AccountReceivableInstallmentPayment;
use App\Models\AuditEntry;
use App\Models\BankReconciliationDecision;
use App\Models\BankReconciliationEvaluation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\FinancialAccount;
use App\Models\FinancialCategory;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\User;
use App\Services\AccountReceivable\AccountReceivableService;
use App\Services\Company\CompanyOperationalResetService;
use App\Services\Financial\BankStatement\BankReconciliationQualityReport;
use App\Services\Financial\BankStatement\BankReconciliationQualityService;
use App\Services\Financial\BankStatement\BankStatementCandidateEligibilityService;
use App\Services\Financial\BankStatement\BankStatementMatchScorer;
use App\Services\Financial\BankStatement\BankStatementMovementEligibilityService;
use App\Services\Financial\BankStatement\GetBankReconciliationSuggestions;
use App\Services\Financial\BankStatement\ImportBankStatementService;
use App\Services\Financial\BankStatement\ReconcileBankStatementGroupService;
use App\Services\Financial\BankStatement\ResolveBankStatementLineService;
use App\Services\Financial\BankStatement\SearchBankReconciliationCandidates;
use App\Services\Financial\BankStatement\SuggestBankReconciliationCompositions;
use App\Services\Financial\BankStatement\SuggestBankStatementMatchesService;
use App\Services\Financial\CashMovementService;
use App\Services\Invoice\InvoiceFinancialLinkService;
use App\Services\Invoice\InvoiceReceiptReversalService;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BankStatementImportAndReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    private FinancialAccount $financialAccount;

    private FinancialCategory $cashCategory;

    private FinancialCategory $payableCategory;

    private FinancialCategory $receivableCategory;

    private Partner $supplier;

    private Partner $customer;

    private ImportBankStatementService $importService;

    private ResolveBankStatementLineService $resolveService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->importService = app(ImportBankStatementService::class);
        $this->resolveService = app(ResolveBankStatementLineService::class);
        $this->user = User::factory()->create();

        $this->company = Company::create([
            'name' => 'Empresa Extrato',
            'document_number' => '12345678000111',
            'address' => ['city' => 'Sao Paulo', 'state' => 'SP'],
            'created_by' => $this->user->id,
        ]);

        $this->financialAccount = FinancialAccount::create([
            'company_id' => $this->company->id,
            'name' => 'Conta Corrente',
            'type' => FinancialAccountType::BANK->value,
            'opening_balance' => 1000,
            'is_active' => true,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $cashParent = FinancialCategory::create([
            'company_id' => $this->company->id,
            'name' => 'Operacional',
            'allow_cash_movement' => false,
            'is_active' => true,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $this->cashCategory = FinancialCategory::create([
            'company_id' => $this->company->id,
            'parent_id' => $cashParent->id,
            'name' => 'Diversos',
            'allow_cash_movement' => true,
            'is_active' => true,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $payableParent = FinancialCategory::create([
            'company_id' => $this->company->id,
            'name' => 'Despesas',
            'allow_payable' => false,
            'allow_cash_movement' => false,
            'is_active' => true,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $this->payableCategory = FinancialCategory::create([
            'company_id' => $this->company->id,
            'parent_id' => $payableParent->id,
            'name' => 'Fornecedores',
            'allow_payable' => true,
            'allow_cash_movement' => true,
            'is_active' => true,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $receivableParent = FinancialCategory::create([
            'company_id' => $this->company->id,
            'name' => 'Receitas',
            'allow_receivable' => false,
            'allow_cash_movement' => false,
            'is_active' => true,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $this->receivableCategory = FinancialCategory::create([
            'company_id' => $this->company->id,
            'parent_id' => $receivableParent->id,
            'name' => 'Clientes',
            'allow_receivable' => true,
            'allow_cash_movement' => true,
            'is_active' => true,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $this->supplier = Partner::create([
            'name' => 'Fornecedor OFX',
            'document_type' => 'CNPJ',
            'document_number' => '12345678000122',
            'created_by' => $this->user->id,
        ]);

        $this->customer = Partner::create([
            'name' => 'Cliente OFX',
            'document_type' => 'CPF',
            'document_number' => '12345678910',
            'created_by' => $this->user->id,
        ]);
    }

    public function test_imports_bradesco_ofx_generates_suggestions_and_synchronizes_an_existing_import(): void
    {
        $movement = CashMovement::create([
            'company_id' => $this->company->id,
            'financial_account_id' => $this->financialAccount->id,
            'financial_category_id' => $this->cashCategory->id,
            'direction' => CashMovementDirection::OUTFLOW->value,
            'transaction_date' => '2026-04-10',
            'amount' => 150,
            'description' => 'Pagamento fornecedor teste',
            'origin_type' => 'manual',
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $ofx = $this->buildOfx('237', [
            [
                'type' => 'DEBIT',
                'date' => '20260410',
                'amount' => '-150.00',
                'fitid' => 'A1',
                'memo' => 'Pagamento fornecedor teste',
            ],
            [
                'type' => 'CREDIT',
                'date' => '20260411',
                'amount' => '75.00',
                'fitid' => 'A2',
                'memo' => 'Recebimento avulso',
            ],
        ]);

        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $ofx."\n",
            'extrato-bradesco.ofx',
            $this->user->id,
        );

        $this->assertNotNull($import, $this->importService->getMessageUser());
        $this->assertSame('Bradesco', data_get($import->metadata, 'institution_name'));
        $this->assertDatabaseCount('bank_statement_imports', 1);
        $this->assertDatabaseCount('bank_statement_lines', 2);
        $this->assertDatabaseHas('audit_entries', [
            'company_id' => $this->company->id,
            'auditable_type' => BankStatementImport::class,
            'auditable_id' => $import->id,
            'actor_user_id' => $this->user->id,
            'event' => 'bank_statement_import.imported',
            'action' => 'imported',
        ]);

        $firstLine = BankStatementLine::query()->where('external_id', 'A1')->first();
        $this->assertNotNull($firstLine);
        $this->assertSame('outflow', data_get($firstLine->metadata, 'direction'));
        $this->assertSame('cash_movement', data_get($firstLine->metadata, 'suggestions.0.origin_type'));
        $this->assertSame($movement->id, data_get($firstLine->metadata, 'suggestions.0.origin_id'));
        $initialLineIds = $import->lines->pluck('id')->sort()->values()->all();

        $replacement = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $ofx,
            'extrato-bradesco-reprocessado.ofx',
            $this->user->id,
        );

        $this->assertNotNull($replacement, $this->importService->getMessageUser());
        $this->assertSame($import->id, $replacement->id);
        $this->assertDatabaseCount('bank_statement_imports', 1);
        $this->assertDatabaseCount('bank_statement_lines', 2);
        $this->assertSame('extrato-bradesco-reprocessado.ofx', $replacement->file_name);
        $this->assertDatabaseCount('bank_statement_import_runs', 2);
        $this->assertSame(2, $replacement->runs()->latest('id')->first()?->summary['preserved']);
        $this->assertSame($initialLineIds, $replacement->lines->pluck('id')->sort()->values()->all());

        $this->assertNull($this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $ofx."\n",
            'extrato-bradesco-duplicado.ofx',
            $this->user->id,
        ));
        $this->assertTrue($this->importService->hasError());
        $this->assertDatabaseCount('bank_statement_import_runs', 2);
    }

    #[DataProvider('overlappingStatementIdentities')]
    public function test_overlapping_periods_preserve_reconciled_lines_and_only_create_new_transactions(bool $withFitid): void
    {
        $transactions = [];
        foreach ([75, 90] as $index => $amount) {
            $transactions[] = [
                'type' => 'CREDIT', 'date' => '20261204', 'amount' => (string) $amount,
                'fitid' => $withFitid ? 'OVERLAP-'.$index : '', 'memo' => 'Recebimento '.$index,
            ];
        }
        $original = str_replace(
            ['20260401000000', '20260430000000'],
            ['20261201000000', '20261204120000'],
            $this->buildOfx('237', $transactions),
        );
        $import = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $original, 'parcial.ofx', $this->user->id);
        $this->assertNotNull($import, $this->importService->getMessageUser());
        $links = [];
        foreach ($import->lines as $line) {
            $movement = $this->createCashMovement(CashMovementDirection::INFLOW, (float) $line->amount, [
                'transaction_date' => '2026-12-04', 'description' => $line->description,
            ]);
            $this->assertNotNull($this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id));
            $links[$line->id] = $movement->id;
        }

        $transactions[] = ['type' => 'CREDIT', 'date' => '20261204', 'amount' => '110', 'fitid' => 'AFTERNOON', 'memo' => 'Recebimento da tarde'];
        $complete = str_replace(
            ['20260401000000', '20260430000000'],
            ['20261204000000', '20261204235959'],
            $this->buildOfx('237', $transactions),
        );
        $second = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $complete, 'dia-completo.ofx', $this->user->id);
        $this->assertNotNull($second, $this->importService->getMessageUser());
        $this->assertNotSame($import->id, $second->id);
        $this->assertDatabaseCount('bank_statement_lines', 3);
        $this->assertDatabaseCount('cash_movements', 2);
        foreach ($links as $lineId => $movementId) {
            $line = BankStatementLine::findOrFail($lineId);
            $this->assertSame('reconciled', $line->reconciliation_status->value);
            $this->assertSame($movementId, $line->cash_movement_id);
            $this->assertSame($import->id, $line->bank_statement_import_id);
        }
        $this->assertSame(1, BankStatementLine::where('reconciliation_status', 'pending')->count());
        $run = $second->runs()->sole();
        $this->assertSame(2, $run->summary['preserved']);
        $this->assertSame(1, $run->summary['created']);
        $this->assertSame(0, $run->summary['missing_from_file']);
        $this->assertCount(3, $run->lines);
        $this->assertCount(2, $import->runs()->sole()->lines);

        // Another financial account must have its own transactions even with identical FITIDs.
        $otherAccount = FinancialAccount::create([
            'company_id' => $this->company->id, 'name' => 'Outra conta',
            'type' => FinancialAccountType::BANK->value, 'opening_balance' => 0, 'is_active' => true,
            'created_by' => $this->user->id, 'updated_by' => $this->user->id,
        ]);
        $otherImport = $this->importService->importFromString($this->company->id, $otherAccount->id, $complete, 'outra-conta.ofx', $this->user->id);
        $this->assertNotNull($otherImport, $this->importService->getMessageUser());
        $this->assertCount(3, $otherImport->lines);
        $this->assertDatabaseCount('bank_statement_lines', 6);

        $changed = str_replace('<TRNAMT>75', '<TRNAMT>76', $complete);
        if ($withFitid) {
            $updated = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $changed, 'corrigido.ofx', $this->user->id);
            $this->assertNotNull($updated, $this->importService->getMessageUser());
            $line = BankStatementLine::findOrFail(array_key_first($links));
            $this->assertSame('needs_review', $line->reconciliation_status->value);
            $this->assertSame($links[$line->id], $line->cash_movement_id);
            $this->assertDatabaseCount('bank_statement_lines', 6);
        }
    }

    public static function overlappingStatementIdentities(): array
    {
        return ['FITID' => [true], 'fallback' => [false]];
    }

    public function test_imports_asaas_ofx_with_pix_receipts_and_fees(): void
    {
        $ofx = <<<'OFX'
OFXHEADER:100
DATA:OFXSGML
VERSION:102
SECURITY:NONE
ENCODING:USASCII
CHARSET:NONE
COMPRESSION:NONE
OLDFILEUID:NONE
NEWFILEUID:NONE
<OFX>
  <SIGNONMSGSRSV1>
    <SONRS>
      <STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY></STATUS>
      <DTSERVER>20261203</DTSERVER>
      <LANGUAGE>POR</LANGUAGE>
      <FI>
        <ORG>ASAAS Gestao Financeira Instituicao de Pagamento S.A.</ORG>
        <FID>461</FID>
      </FI>
    </SONRS>
  </SIGNONMSGSRSV1>
  <BANKMSGSRSV1>
    <STMTTRNRS>
      <TRNUID>1</TRNUID>
      <STATUS><CODE>0</CODE><SEVERITY>INFO</SEVERITY></STATUS>
      <STMTRS>
        <CURDEF>BRL</CURDEF>
        <BANKACCTFROM>
          <BANKID>461</BANKID>
          <ACCTID>12345678</ACCTID>
          <ACCTTYPE>CHECKING</ACCTTYPE>
        </BANKACCTFROM>
        <BANKTRANLIST>
          <DTSTART>20261201</DTSTART>
          <DTEND>20261203</DTEND>
          <STMTTRN>
            <TRNTYPE>XFER</TRNTYPE>
            <DTPOSTED>20261201</DTPOSTED>
            <TRNAMT>-3.00</TRNAMT>
            <FITID>1001</FITID>
            <MEMO>Transacao via Pix com chave para FORNECEDOR TESTE</MEMO>
          </STMTTRN>
          <STMTTRN>
            <TRNTYPE>CREDIT</TRNTYPE>
            <DTPOSTED>20261201</DTPOSTED>
            <TRNAMT>1470.00</TRNAMT>
            <FITID>1002</FITID>
            <CHECKNUM>900001</CHECKNUM>
            <MEMO>Cobranca recebida - fatura nr. 900001 CLIENTE TESTE</MEMO>
          </STMTTRN>
          <STMTTRN>
            <TRNTYPE>FEE</TRNTYPE>
            <DTPOSTED>20261201</DTPOSTED>
            <TRNAMT>-1.99</TRNAMT>
            <FITID>1003</FITID>
            <CHECKNUM>900001</CHECKNUM>
            <MEMO>Taxa de boleto - fatura nr. 900001 CLIENTE TESTE</MEMO>
          </STMTTRN>
        </BANKTRANLIST>
        <LEDGERBAL>
          <BALAMT>13899.64</BALAMT>
          <DTASOF>20261203</DTASOF>
        </LEDGERBAL>
      </STMTRS>
    </STMTTRNRS>
  </BANKMSGSRSV1>
</OFX>
OFX;

        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $ofx,
            'extrato-asaas.ofx',
            $this->user->id,
        );

        $this->assertNotNull($import, $this->importService->getMessageUser());
        $this->assertSame('Asaas', data_get($import->metadata, 'institution_name'));
        $this->assertSame('461', data_get($import->metadata, 'bank_id'));
        $this->assertNull(data_get($import->metadata, 'branch_id'));
        $this->assertSame('12345678', data_get($import->metadata, 'account_id'));
        $this->assertSame('2026-12-01', data_get($import->metadata, 'statement_start'));
        $this->assertSame('2026-12-03', data_get($import->metadata, 'statement_end'));
        $this->assertEquals(13899.64, data_get($import->metadata, 'ledger_balance'));
        $this->assertCount(3, $import->lines);

        $lines = $import->lines->keyBy('external_id');
        foreach ([
            '1001' => [3.00, 'outflow', 'XFER', null],
            '1002' => [1470.00, 'inflow', 'CREDIT', '900001'],
            '1003' => [1.99, 'outflow', 'FEE', '900001'],
        ] as $externalId => [$amount, $direction, $type, $document]) {
            $line = $lines->get($externalId);
            $this->assertNotNull($line);
            $this->assertEquals($amount, $line->amount);
            $this->assertSame($direction, data_get($line->metadata, 'direction'));
            $this->assertSame($type, data_get($line->metadata, 'raw.trntype'));
            $this->assertSame($document, $line->document_number);
            $this->assertSame('2026-12-01', $line->transaction_date->toDateString());
            $this->assertSame(data_get($line->metadata, 'raw.memo'), $line->description);
            $this->assertSame($this->company->id, $line->company_id);
            $this->assertSame($this->financialAccount->id, $line->financial_account_id);
        }
    }

    public function test_imports_banco_inter_ofx(): void
    {
        $ofx = <<<'OFX'
OFXHEADER:100
DATA:OFXSGML
VERSION:102
SECURITY:NONE
ENCODING:USASCII
CHARSET:1252
COMPRESSION:NONE
OLDFILEUID:NONE
NEWFILEUID:NONE

<OFX>
<SIGNONMSGSRSV1>
<SONRS>
<FI>
<ORG>Banco Intermedium S/A</ORG>
<FID>077</FID>
</FI>
</SONRS>
</SIGNONMSGSRSV1>
<BANKMSGSRSV1>
<STMTTRNRS>
<STMTRS>
<CURDEF>BRL</CURDEF>
<BANKACCTFROM>
<BANKID>077</BANKID>
<BRANCHID>0001-9</BRANCHID>
<ACCTID>31957099</ACCTID>
<ACCTTYPE>CHECKING</ACCTTYPE>
</BANKACCTFROM>
<BANKTRANLIST>
<DTSTART>20260630</DTSTART>
<DTEND>20260730</DTEND>
<STMTTRN>
<TRNTYPE>PAYMENT</TRNTYPE>
<DTPOSTED>20260727</DTPOSTED>
<TRNAMT>-60.00</TRNAMT>
<FITID>202607270771</FITID>
<CHECKNUM>077</CHECKNUM>
<REFNUM>077</REFNUM>
<MEMO>Pix enviado: "Cp :00000000-Carlos Giovani Deitos"</MEMO>
<NAME>Carlos Giovani Deitos</NAME>
</STMTTRN>
<STMTTRN>
<TRNTYPE>CREDIT</TRNTYPE>
<DTPOSTED>20260722</DTPOSTED>
<TRNAMT>24.00</TRNAMT>
<FITID>202607220772</FITID>
<CHECKNUM>077</CHECKNUM>
<REFNUM>077</REFNUM>
<MEMO>Pix recebido: "00019 58037349 ROBSON VAZ"</MEMO>
<NAME>Robson Luiz De Ramos Vaz</NAME>
</STMTTRN>
</BANKTRANLIST>
</STMTRS>
</STMTTRNRS>
</BANKMSGSRSV1>
</OFX>
OFX;

        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $ofx."\n",
            'extrato-inter.ofx',
            $this->user->id,
        );

        $this->assertNotNull($import, $this->importService->getMessageUser());
        $this->assertSame('Banco Inter', data_get($import->metadata, 'institution_name'));
        $this->assertSame('077', data_get($import->metadata, 'bank_id'));
        $this->assertSame(2, $import->lines->count());
        $this->assertTrue($import->lines->contains(
            fn (BankStatementLine $line): bool => data_get($line->metadata, 'direction') === 'outflow'
        ));
    }

    public function test_reimport_preserves_a_reconciled_line_when_the_bank_transaction_is_unchanged(): void
    {
        $movement = CashMovement::create([
            'company_id' => $this->company->id,
            'financial_account_id' => $this->financialAccount->id,
            'financial_category_id' => $this->cashCategory->id,
            'direction' => CashMovementDirection::INFLOW->value,
            'transaction_date' => '2026-04-11',
            'amount' => 75,
            'description' => 'Recebimento avulso',
            'origin_type' => 'manual',
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);
        $ofx = $this->buildOfx('237', [[
            'type' => 'CREDIT',
            'date' => '20260411',
            'amount' => '75.00',
            'fitid' => 'RECONCILED-1',
            'memo' => 'Recebimento avulso',
        ]]);
        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $ofx."\n",
            'extrato-original.ofx',
            $this->user->id,
        );
        $line = $import?->lines()->sole();

        $this->assertNotNull($line);
        $this->assertNotNull($this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id));

        $reimport = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $ofx,
            'extrato-reimportado.ofx',
            $this->user->id,
        );
        $preservedLine = BankStatementLine::query()->findOrFail($line->id);

        $this->assertNotNull($reimport, $this->importService->getMessageUser());
        $this->assertSame('reconciled', $preservedLine->reconciliation_status->value);
        $this->assertSame($movement->id, $preservedLine->cash_movement_id);
        $this->assertSame(1, $reimport->lines()->count());
        $this->assertSame(1, $reimport->runs()->latest('id')->first()?->summary['preserved']);
    }

    public function test_reimport_marks_a_changed_reconciled_line_for_review_without_removing_its_link(): void
    {
        $movement = CashMovement::create([
            'company_id' => $this->company->id,
            'financial_account_id' => $this->financialAccount->id,
            'financial_category_id' => $this->cashCategory->id,
            'direction' => CashMovementDirection::INFLOW->value,
            'transaction_date' => '2026-04-11',
            'amount' => 75,
            'description' => 'Recebimento avulso',
            'origin_type' => 'manual',
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);
        $originalOfx = $this->buildOfx('237', [[
            'type' => 'CREDIT',
            'date' => '20260411',
            'amount' => '75.00',
            'fitid' => 'DIVERGENT-1',
            'memo' => 'Recebimento avulso',
        ]]);
        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $originalOfx,
            'extrato-original.ofx',
            $this->user->id,
        );
        $line = $import?->lines()->sole();

        $this->assertNotNull($line);
        $this->assertNotNull($this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id));

        $changedOfx = $this->buildOfx('237', [[
            'type' => 'CREDIT',
            'date' => '20260411',
            'amount' => '80.00',
            'fitid' => 'DIVERGENT-1',
            'memo' => 'Recebimento avulso corrigido',
        ]]);
        $reimport = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $changedOfx,
            'extrato-corrigido.ofx',
            $this->user->id,
        );
        $reviewLine = BankStatementLine::query()->findOrFail($line->id);

        $this->assertNotNull($reimport, $this->importService->getMessageUser());
        $this->assertSame('needs_review', $reviewLine->reconciliation_status->value);
        $this->assertSame($movement->id, $reviewLine->cash_movement_id);
        $this->assertSame(80.0, (float) $reviewLine->amount);
        $this->assertNotNull($reviewLine->needs_review_at);
        $this->assertSame('Dados bancários divergentes na reimportação.', $reviewLine->review_reason);
        $this->assertSame(1, $reimport->runs()->latest('id')->first()?->summary['needs_review']);
    }

    public function test_reimport_keeps_a_missing_reconciled_line_unchanged_when_the_file_may_be_partial(): void
    {
        $movement = CashMovement::create([
            'company_id' => $this->company->id,
            'financial_account_id' => $this->financialAccount->id,
            'financial_category_id' => $this->cashCategory->id,
            'direction' => CashMovementDirection::INFLOW->value,
            'transaction_date' => '2026-04-11',
            'amount' => 75,
            'description' => 'Recebimento avulso',
            'origin_type' => 'manual',
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);
        $originalOfx = $this->buildOfx('237', [
            [
                'type' => 'CREDIT',
                'date' => '20260411',
                'amount' => '75.00',
                'fitid' => 'MISSING-1',
                'memo' => 'Recebimento avulso',
            ],
            [
                'type' => 'DEBIT',
                'date' => '20260412',
                'amount' => '-20.00',
                'fitid' => 'MISSING-2',
                'memo' => 'Despesa mantida',
            ],
        ]);
        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $originalOfx,
            'extrato-original.ofx',
            $this->user->id,
        );
        $line = $import?->lines()->where('external_id', 'MISSING-1')->sole();

        $this->assertNotNull($line);
        $this->assertNotNull($this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id));

        $reimport = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $this->buildOfx('237', [[
                'type' => 'DEBIT',
                'date' => '20260412',
                'amount' => '-20.00',
                'fitid' => 'MISSING-2',
                'memo' => 'Despesa mantida',
            ]]),
            'extrato-parcial.ofx',
            $this->user->id,
        );
        $preservedLine = BankStatementLine::query()->findOrFail($line->id);

        $this->assertNotNull($reimport, $this->importService->getMessageUser());
        $this->assertSame('reconciled', $preservedLine->reconciliation_status->value);
        $this->assertSame($movement->id, $preservedLine->cash_movement_id);
        $this->assertNull($preservedLine->review_reason);
        $this->assertSame(2, $reimport->lines()->count());
        $this->assertSame(1, $reimport->runs()->latest('id')->first()?->summary['missing_from_file']);
    }

    public function test_imports_windows_1252_ofx_with_accented_metadata(): void
    {
        $ofx = mb_convert_encoding($this->buildOfx('748', [[
            'type' => 'DEBIT',
            'date' => '20260412',
            'amount' => '-35.50',
            'fitid' => 'SICREDI-1',
            'memo' => 'Débito manutenção cartão',
        ]]), 'Windows-1252', 'UTF-8');

        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $ofx,
            'extrato-sicredi-1252.ofx',
            $this->user->id,
        );

        $this->assertNotNull($import, $this->importService->getMessageUser());
        $this->assertSame('Sicredi', data_get($import->metadata, 'institution_name'));
        $this->assertSame('Débito manutenção cartão', $import->lines->first()->description);
        $this->assertSame('Débito manutenção cartão', data_get($import->lines->first()->metadata, 'description'));
        $this->assertSame('Débito manutenção cartão', data_get($import->lines->first()->metadata, 'raw.memo'));
    }

    public function test_reconciles_line_with_existing_cash_movement(): void
    {
        $movement = CashMovement::create([
            'company_id' => $this->company->id,
            'financial_account_id' => $this->financialAccount->id,
            'financial_category_id' => $this->cashCategory->id,
            'direction' => CashMovementDirection::INFLOW->value,
            'transaction_date' => '2026-04-11',
            'amount' => 80,
            'description' => 'Recebimento eventual',
            'origin_type' => 'manual',
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
        ]);

        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $this->buildOfx('756', [[
                'type' => 'CREDIT',
                'date' => '20260411',
                'amount' => '80.00',
                'fitid' => 'B1',
                'memo' => 'Recebimento eventual',
            ]]),
            'extrato-sicoob.ofx',
            $this->user->id,
        );

        $line = $import?->lines->first();
        $this->assertNotNull($line);

        $resolved = $this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id);

        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());
        $this->assertSame('reconciled', $resolved->reconciliation_status->value);
        $this->assertSame($movement->id, $resolved->cash_movement_id);
        $this->assertSame('cash_movement', data_get($resolved->metadata, 'decision.type'));
        $this->assertDatabaseHas('audit_entries', [
            'company_id' => $this->company->id,
            'auditable_type' => BankStatementImport::class,
            'auditable_id' => $import->id,
            'event' => 'bank_statement_import.movement_reconciled',
            'action' => 'movement_reconciled',
        ]);
    }

    public function test_it_rejects_incompatible_and_reversed_movements(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'ELIGIBILITY-1');
        $outflow = $this->createCashMovement(CashMovementDirection::OUTFLOW, 100);
        $reversedInflow = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['reversed_at' => now()]);

        $this->assertNull($this->resolveService->reconcileWithCashMovement($line, $outflow->id, $this->user->id));
        $this->assertArrayHasKey('cash_movement_id', $this->resolveService->getErrors());
        $this->assertNull($this->resolveService->reconcileWithCashMovement($line, $reversedInflow->id, $this->user->id));
        $this->assertArrayHasKey('cash_movement_id', $this->resolveService->getErrors());
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
    }

    public function test_it_requires_a_reason_to_reconcile_outside_the_configured_margin(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'EXCEPTION-1');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 99);

        $this->assertNull($this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id));
        $this->assertArrayHasKey('exception_reason', $this->resolveService->getErrors());

        $resolved = $this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id, [
            'exception_reason' => 'Tarifa bancária descontada no crédito.',
        ]);

        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());
        $this->assertNotEmpty(data_get($resolved->metadata, 'decision.eligibility_exceptions'));
    }

    public function test_only_one_statement_line_can_claim_the_same_cash_movement(): void
    {
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $this->buildOfx('237', [
                ['type' => 'CREDIT', 'date' => '20260411', 'amount' => '100.00', 'fitid' => 'MOVEMENT-CLAIM-1', 'memo' => 'Primeiro crédito'],
                ['type' => 'CREDIT', 'date' => '20260411', 'amount' => '100.00', 'fitid' => 'MOVEMENT-CLAIM-2', 'memo' => 'Segundo crédito'],
            ]),
            'extrato-disputa-movimento.ofx',
            $this->user->id,
        );
        $lines = $import?->lines()->orderBy('id')->get();
        $firstLine = $lines?->first();
        $secondLine = $lines?->last();

        $this->assertNotNull($firstLine);
        $this->assertNotNull($secondLine);
        $this->assertNotNull($this->resolveService->reconcileWithCashMovement($firstLine, $movement->id, $this->user->id));
        $this->assertNull($this->resolveService->reconcileWithCashMovement($secondLine, $movement->id, $this->user->id));
        $this->assertArrayHasKey('cash_movement_id', $this->resolveService->getErrors());
        $this->assertSame('pending', $secondLine->fresh()->reconciliation_status->value);
    }

    public function test_it_reopens_a_existing_movement_reconciliation_as_pending(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'REVERSE-EXISTING');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $this->assertNotNull($this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id));

        $reversed = $this->resolveService->reverseReconciliation($line, $this->user->id, 'Vínculo selecionado incorretamente.');

        $this->assertNotNull($reversed, $this->resolveService->getMessageUser());
        $this->assertSame('pending', $reversed->reconciliation_status->value);
        $this->assertNull($reversed->cash_movement_id);
        $this->assertDatabaseHas('cash_movements', ['id' => $movement->id]);
    }

    public function test_it_audits_a_failed_reconciliation_reversal(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'REVERSE-FAILED');

        $reversed = $this->resolveService->reverseReconciliation(
            $line,
            $this->user->id,
            'Tentativa de desfazimento para validar o erro.',
        );

        $this->assertNull($reversed);
        $this->assertStringContainsString(
            'Somente linhas conciliadas podem ter a conciliação desfeita.',
            $this->resolveService->getMessageUser(),
        );
        $this->assertDatabaseHas('audit_entries', [
            'company_id' => $this->company->id,
            'auditable_type' => BankStatementImport::class,
            'auditable_id' => $line->bank_statement_import_id,
            'event' => 'bank_statement_import.reconciliation_reversal_failed',
            'action' => 'reconciliation_reversal_failed',
        ]);
        $this->assertSame(
            'pending',
            $line->fresh()->reconciliation_status->value,
        );
    }

    public function test_it_explains_when_a_receivable_payment_from_reconciliation_is_missing(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'REVERSE-MISSING-PAYMENT');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100, [
            'origin_type' => AccountReceivableInstallmentPayment::class,
            'origin_id' => 233,
        ]);
        $line->update([
            'cash_movement_id' => $movement->id,
            'reconciliation_status' => 'reconciled',
            'reconciled_at' => now(),
            'metadata' => array_merge($line->metadata ?? [], [
                'decision' => [
                    'type' => 'account_receivable_installment',
                    'payment_id' => 233,
                ],
            ]),
        ]);

        $reversed = $this->resolveService->reverseReconciliation(
            $line,
            $this->user->id,
            'Baixa ausente para validar o diagnóstico.',
        );

        $this->assertNull($reversed);
        $this->assertStringContainsString(
            'Recebimento da conta a receber não encontrado (ID 233).',
            $this->resolveService->getMessageUser(),
        );
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
        $this->assertDatabaseHas('cash_movements', ['id' => $movement->id]);
    }

    public function test_it_resolves_a_review_by_reopening_a_line_without_financial_effect(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'REVIEW-REOPEN');
        $line->update([
            'reconciliation_status' => 'needs_review',
            'needs_review_at' => now(),
            'review_reason' => 'Dados bancários divergentes.',
        ]);

        $resolved = $this->resolveService->resolveReview($line, $this->user->id, 'reopen', 'Divergência confirmada sem efeito financeiro.');

        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());
        $this->assertSame('pending', $resolved->reconciliation_status->value);
        $this->assertNull($resolved->review_reason);
    }

    public function test_it_resolves_a_review_by_keeping_the_existing_financial_effect(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'REVIEW-KEEP');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $this->assertNotNull($this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id));
        $line->fresh()->update([
            'reconciliation_status' => 'needs_review',
            'needs_review_at' => now(),
            'review_reason' => 'Arquivo reimportado com descrição distinta.',
        ]);

        $resolved = $this->resolveService->resolveReview($line, $this->user->id, 'keep', 'Movimento e valor conferidos no banco.');

        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());
        $this->assertSame('reconciled', $resolved->reconciliation_status->value);
        $this->assertSame($movement->id, $resolved->cash_movement_id);
    }

    public function test_an_ignored_line_must_be_reopened_before_receiving_a_new_resolution(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'REOPEN-1');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);

        $this->assertNotNull($this->resolveService->ignore($line, $this->user->id, 'Lançamento em análise.'));
        $this->assertNull($this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id));
        $this->assertNull($this->resolveService->reopenIgnored($line, $this->user->id, ''));
        $this->assertNotNull($this->resolveService->reopenIgnored($line, $this->user->id, 'Análise concluída.'));

        $resolved = $this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id);

        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());
        $this->assertSame('reconciled', $resolved->reconciliation_status->value);
        $this->assertDatabaseHas('audit_entries', [
            'event' => 'bank_statement_import.line_reopened',
            'auditable_id' => $line->bank_statement_import_id,
        ]);
    }

    public function test_reconciles_outflow_with_payable_installment_and_creates_payment(): void
    {
        $payable = AccountPayable::create([
            'supplier_id' => $this->supplier->id,
            'company_id' => $this->company->id,
            'fiscal_document_id' => null,
            'sequence_number' => '01',
            'status' => AccountPayableStatus::PENDING->value,
            'due_date' => '2026-04-10',
            'paid_date' => null,
            'due_amount' => 110,
            'paid_amount' => 0,
            'paid' => false,
            'payment_method' => PaymentMethod::PIX->value,
            'description' => 'Compra de insumos',
        ]);

        $installment = AccountPayableInstallment::create([
            'account_payable_id' => $payable->id,
            'company_id' => $this->company->id,
            'sequence_number' => '01',
            'status' => AccountPayableStatus::PENDING->value,
            'due_date' => '2026-04-10',
            'original_amount' => 100,
            'interest_amount' => 0,
            'fine_amount' => 0,
            'discount_amount' => 0,
            'due_amount' => 100,
            'paid_amount' => 0,
            'balance_amount' => 100,
            'financial_category_id' => $this->payableCategory->id,
            'notes' => 'Fornecedor OFX',
        ]);

        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $this->buildOfx('748', [[
                'type' => 'DEBIT',
                'date' => '20260410',
                'amount' => '-110.00',
                'fitid' => 'C1',
                'memo' => 'Fornecedor OFX compra de insumos',
            ]]),
            'extrato-sicredi.ofx',
            $this->user->id,
        );

        $line = $import?->lines->first();
        $resolved = $this->resolveService->reconcileWithPayableInstallment($line, $installment->id, [
            'payment_date' => '2026-04-10',
            'interest_amount' => 10,
            'fine_amount' => 0,
            'discount_amount' => 0,
        ], $this->user->id);

        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());
        $this->assertSame('reconciled', $resolved->reconciliation_status->value);
        $this->assertSame(0.0, $installment->fresh()->balance_amount);
        $this->assertDatabaseHas('account_payable_installment_payments', [
            'account_payable_installment_id' => $installment->id,
            'financial_account_id' => $this->financialAccount->id,
        ]);
        $this->assertDatabaseHas('cash_movements', [
            'id' => $resolved->cash_movement_id,
            'financial_account_id' => $this->financialAccount->id,
        ]);
        $this->assertSame('account_payable_installment', data_get($resolved->metadata, 'decision.type'));
        $this->assertDatabaseHas('audit_entries', [
            'company_id' => $this->company->id,
            'auditable_type' => AccountPayable::class,
            'auditable_id' => $payable->id,
            'event' => 'account_payable.payment_registered',
            'action' => 'payment_registered',
        ]);
    }

    public function test_reconciles_inflow_with_receivable_installment_and_creates_receipt(): void
    {
        $invoice = Invoice::create([
            'customer_id' => $this->customer->id,
            'company_id' => $this->company->id,
            'invoice_number' => '123456',
            'invoice_date' => '2026-04-08',
            'status' => InvoiceStatus::CONFIRMED->value,
            'pending' => false,
            'confirmed' => true,
            'created_by' => $this->user->id,
        ]);

        $receivable = AccountReceivable::create([
            'customer_id' => $this->customer->id,
            'company_id' => $this->company->id,
            'invoice_id' => $invoice->id,
            'status' => AccountReceivableStatus::PENDING->value,
            'due_date' => '2026-04-12',
            'paid_date' => null,
            'due_amount' => 95,
            'paid_amount' => 0,
            'paid' => false,
            'payment_method' => PaymentMethod::PIX->value,
            'description' => 'Servico tecnico',
        ]);

        $installment = AccountReceivableInstallment::create([
            'account_receivable_id' => $receivable->id,
            'company_id' => $this->company->id,
            'sequence_number' => '01',
            'status' => AccountReceivableStatus::PENDING->value,
            'due_date' => '2026-04-12',
            'original_amount' => 100,
            'interest_amount' => 0,
            'fine_amount' => 0,
            'discount_amount' => 0,
            'due_amount' => 100,
            'received_amount' => 0,
            'balance_amount' => 100,
            'financial_category_id' => $this->receivableCategory->id,
            'notes' => 'Cliente OFX',
        ]);

        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $this->buildOfx('237', [[
                'type' => 'CREDIT',
                'date' => '20260412',
                'amount' => '95.00',
                'fitid' => 'D1',
                'memo' => 'Cliente OFX servico tecnico',
            ]]),
            'extrato-recebimento.ofx',
            $this->user->id,
        );

        $line = $import?->lines->first();
        $resolved = $this->resolveService->reconcileWithReceivableInstallment($line, $installment->id, [
            'payment_date' => '2026-04-12',
            'discount_amount' => 5,
        ], $this->user->id);

        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());
        $this->assertSame('reconciled', $resolved->reconciliation_status->value);
        $this->assertSame(0.0, $installment->fresh()->balance_amount);
        $this->assertDatabaseHas('account_receivable_installment_payments', [
            'account_receivable_installment_id' => $installment->id,
            'financial_account_id' => $this->financialAccount->id,
        ]);
        $this->assertDatabaseHas('cash_movements', [
            'id' => $resolved->cash_movement_id,
            'financial_account_id' => $this->financialAccount->id,
        ]);
        $this->assertSame('account_receivable_installment', data_get($resolved->metadata, 'decision.type'));
        $this->assertDatabaseHas('audit_entries', [
            'company_id' => $this->company->id,
            'auditable_type' => AccountReceivable::class,
            'auditable_id' => $receivable->id,
            'event' => 'account_receivable.payment_registered',
            'action' => 'payment_registered',
        ]);
    }

    public function test_creates_manual_movement_when_no_candidate_is_selected(): void
    {
        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $this->buildOfx('237', [[
                'type' => 'DEBIT',
                'date' => '20260415',
                'amount' => '-42.50',
                'fitid' => 'E1',
                'memo' => 'Despesa avulsa sem candidato',
            ]]),
            'extrato-manual.ofx',
            $this->user->id,
        );

        $line = $import?->lines->first();
        $resolved = $this->resolveService->createManualMovement($line, [
            'financial_category_id' => $this->cashCategory->id,
            'transaction_date' => '2026-04-15',
            'description' => 'Despesa avulsa conciliada manualmente',
            'counterparty_partner_id' => $this->supplier->id,
        ], $this->user->id);

        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());
        $this->assertSame('reconciled', $resolved->reconciliation_status->value);
        $movement = CashMovement::query()->find($resolved->cash_movement_id);
        $this->assertNotNull($movement);
        $this->assertSame('Despesa avulsa conciliada manualmente', $movement->description);
        $this->assertSame(42.5, (float) $movement->amount);
        $this->assertSame($this->supplier->id, $movement->counterparty_partner_id);
        $this->assertSame('manual', data_get($resolved->metadata, 'decision.type'));
        $this->assertDatabaseHas('audit_entries', [
            'company_id' => $this->company->id,
            'auditable_type' => BankStatementImport::class,
            'auditable_id' => $import->id,
            'event' => 'bank_statement_import.manual_movement_created',
            'action' => 'manual_movement_created',
        ]);
        $this->assertGreaterThanOrEqual(
            1,
            AuditEntry::query()
                ->where('auditable_type', CashMovement::class)
                ->where('auditable_id', $movement->id)
                ->where('event', 'cash_movement.created')
                ->count()
        );
    }

    public function test_it_removes_a_manual_movement_when_reversing_its_reconciliation(): void
    {
        $line = $this->importLine('DEBIT', '-42.50', 'REVERSE-MANUAL');
        $resolved = $this->resolveService->createManualMovement($line, [
            'financial_category_id' => $this->cashCategory->id,
            'transaction_date' => '2026-04-11',
            'description' => 'Movimento manual a desfazer',
        ], $this->user->id);
        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());

        $reversed = $this->resolveService->reverseReconciliation($resolved, $this->user->id, 'Lançamento manual indevido.');

        $this->assertNotNull($reversed, $this->resolveService->getMessageUser());
        $this->assertSame('pending', $reversed->reconciliation_status->value);
        $this->assertNull($reversed->cash_movement_id);
        $this->assertDatabaseMissing('cash_movements', ['id' => $resolved->cash_movement_id]);
    }

    public function test_it_reverses_a_payable_reconciliation_and_restores_the_installment_balance(): void
    {
        $installment = $this->createPayableInstallmentForRollback();
        $line = $this->importLine('DEBIT', '-100.00', 'REVERSE-PAYABLE');
        $resolved = $this->resolveService->reconcileWithPayableInstallment($line, $installment->id, [
            'payment_date' => '2026-04-11',
        ], $this->user->id);
        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());

        $reversed = $this->resolveService->reverseReconciliation($resolved, $this->user->id, 'Pagamento conciliado indevidamente.');

        $this->assertNotNull($reversed, $this->resolveService->getMessageUser());
        $this->assertSame('pending', $reversed->reconciliation_status->value);
        $this->assertNull($reversed->cash_movement_id);
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
        $this->assertDatabaseMissing('account_payable_installment_payments', [
            'account_payable_installment_id' => $installment->id,
        ]);
    }

    public function test_it_reverses_a_receivable_reconciliation_and_restores_the_installment_balance(): void
    {
        $installment = $this->createReceivableInstallmentForRollback();
        $line = $this->importLine('CREDIT', '100.00', 'REVERSE-RECEIVABLE');
        $resolved = $this->resolveService->reconcileWithReceivableInstallment($line, $installment->id, [
            'payment_date' => '2026-04-11',
        ], $this->user->id);
        $this->assertNotNull($resolved, $this->resolveService->getMessageUser());

        $reversed = $this->resolveService->reverseReconciliation($resolved, $this->user->id, 'Recebimento conciliado indevidamente.');

        $this->assertNotNull($reversed, $this->resolveService->getMessageUser());
        $this->assertSame('pending', $reversed->reconciliation_status->value);
        $this->assertNull($reversed->cash_movement_id);
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
        $this->assertDatabaseMissing('account_receivable_installment_payments', [
            'account_receivable_installment_id' => $installment->id,
        ]);
    }

    public function test_it_rolls_back_a_payable_payment_when_the_statement_link_is_rejected(): void
    {
        $installment = $this->createPayableInstallmentForRollback();
        $line = $this->importLine('DEBIT', '-100.00', 'PAYABLE-ROLLBACK');

        $resolved = $this->resolveService->reconcileWithPayableInstallment($line, $installment->id, [
            'payment_date' => '2026-05-11',
        ], $this->user->id);

        $this->assertNull($resolved);
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
        $this->assertDatabaseMissing('account_payable_installment_payments', [
            'account_payable_installment_id' => $installment->id,
        ]);
        $this->assertDatabaseMissing('cash_movements', [
            'origin_type' => AccountPayableInstallmentPayment::class,
        ]);
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
    }

    public function test_it_rolls_back_a_receivable_payment_when_the_statement_link_is_rejected(): void
    {
        $installment = $this->createReceivableInstallmentForRollback();
        $line = $this->importLine('CREDIT', '100.00', 'RECEIVABLE-ROLLBACK');

        $resolved = $this->resolveService->reconcileWithReceivableInstallment($line, $installment->id, [
            'payment_date' => '2026-05-11',
        ], $this->user->id);

        $this->assertNull($resolved);
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
        $this->assertDatabaseMissing('account_receivable_installment_payments', [
            'account_receivable_installment_id' => $installment->id,
        ]);
        $this->assertDatabaseMissing('cash_movements', [
            'origin_type' => AccountReceivableInstallmentPayment::class,
        ]);
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
    }

    public function test_it_rolls_back_a_manual_movement_when_the_statement_link_is_rejected(): void
    {
        $line = $this->importLine('DEBIT', '-42.50', 'MANUAL-ROLLBACK');

        $resolved = $this->resolveService->createManualMovement($line, [
            'financial_category_id' => $this->cashCategory->id,
            'transaction_date' => '2026-05-11',
            'description' => 'Movimento que deve ser desfeito',
        ], $this->user->id);

        $this->assertNull($resolved);
        $this->assertDatabaseMissing('cash_movements', [
            'description' => 'Movimento que deve ser desfeito',
        ]);
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
    }

    private function createPayableInstallmentForRollback(): AccountPayableInstallment
    {
        $payable = AccountPayable::create([
            'supplier_id' => $this->supplier->id,
            'company_id' => $this->company->id,
            'sequence_number' => 'rollback-payable',
            'status' => AccountPayableStatus::PENDING->value,
            'due_date' => '2026-04-10',
            'due_amount' => 100,
            'paid_amount' => 0,
            'paid' => false,
            'payment_method' => PaymentMethod::PIX->value,
            'description' => 'Pagamento sujeito a rollback',
        ]);

        return AccountPayableInstallment::create([
            'account_payable_id' => $payable->id,
            'company_id' => $this->company->id,
            'sequence_number' => '01',
            'status' => AccountPayableStatus::PENDING->value,
            'due_date' => '2026-04-10',
            'original_amount' => 100,
            'due_amount' => 100,
            'paid_amount' => 0,
            'balance_amount' => 100,
            'financial_category_id' => $this->payableCategory->id,
        ]);
    }

    public static function reconciliationTypes(): array
    {
        return ['receber' => ['receivable', 'CREDIT', '100.00'], 'pagar' => ['payable', 'DEBIT', '-100.00']];
    }

    public function test_workbench_category_options_are_scoped_to_company_and_transaction_type(): void
    {
        $this->actingAs($this->user);
        Filament::setTenant($this->company);
        $foreign = $this->receivableCategory->replicate();
        $foreign->company_id = Company::factory()->create()->id;
        $foreign->parent_id = null;
        $foreign->save();
        $inactive = $this->receivableCategory->replicate();
        $inactive->is_active = false;
        $inactive->save();

        $options = BankReconciliationWorkbench::make('selection')->getCategoryOptions();

        $this->assertSame([$this->receivableCategory->id], array_keys($options['receivable']));
        $this->assertSame([$this->payableCategory->id], array_keys($options['payable']));
    }

    public function test_import_lines_load_linked_movements_in_batches_when_opening_and_closing_a_modal(): void
    {
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->user->companyAccesses()->create([
            'company_id' => $this->company->id, 'permissions' => ['cash_movements.access'],
            'panels' => ['admin' => true], 'navigation' => [],
        ]);
        $line = $this->importLine('CREDIT', '100.00', 'modal-query-budget');
        $lines = collect([$line]);
        for ($i = 0; $i < 7; $i++) {
            $lines->push($this->duplicatePendingLine($line, 100));
        }
        foreach ($lines as $index => $statementLine) {
            $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
            if ($index % 2 === 0) {
                app(ReconcileBankStatementGroupService::class)->reconcile(
                    $this->company->id, [$statementLine->id], 'cash_movement', [['id' => $movement->id]], $this->user->id,
                );
            } else {
                $this->resolveService->reconcileWithCashMovement($statementLine, $movement->id, $this->user->id);
            }
        }

        $component = Livewire::test(LinesRelationManager::class, [
            'ownerRecord' => $line->import, 'pageClass' => ViewBankStatementImport::class,
        ])->assertCanSeeTableRecords($lines);

        DB::enableQueryLog();
        try {
            foreach (['open', 'close'] as $step) {
                DB::flushQueryLog();
                if ($step === 'open') {
                    $component->mountTableAction('view_statement_line', $line);
                } else {
                    $component->unmountTableAction();
                }
                $relationshipQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with($query['query'], 'select')
                    && ! str_contains($query['query'], ' as net_amount')
                    && (str_contains($query['query'], 'from "cash_movements"')
                        || str_contains($query['query'], 'from "bank_reconciliation_groups"')));
                // Two queries for the mounted record plus three for the entire table.
                $this->assertLessThanOrEqual(5, $relationshipQueries->count(), $relationshipQueries->pluck('query')->implode("\n"));
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_workbench_loads_retained_expense_partners_only_when_requested_and_scopes_them_to_the_tenant(): void
    {
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->user->companyAccesses()->create([
            'company_id' => $this->company->id, 'permissions' => ['cash_movements.access'],
            'panels' => ['admin' => true], 'navigation' => [],
        ]);
        $this->supplier->companies()->attach($this->company, ['type' => 'supplier', 'is_active' => true]);
        $this->customer->companies()->attach($this->company, ['type' => 'customer', 'is_active' => false]);
        $line = $this->importLine('CREDIT', '100.00', 'lazy-retained-options');
        $component = Livewire::test(LinesRelationManager::class, [
            'ownerRecord' => $line->import, 'pageClass' => ViewBankStatementImport::class,
        ])->mountTableAction('reconcile_multiple', $line);
        view()->share('errors', new ViewErrorBag);
        $html = $component->instance()->getSchemaComponent('mountedActionSchema0.selection')->toHtml();
        $this->assertStringNotContainsString($this->supplier->name, $html);
        $this->assertStringNotContainsString('globalThis.bankReconciliationWorkbench', $html);
        $options = $component->instance()->callSchemaComponentMethod('mountedActionSchema0.selection', 'getRetainedExpenseOptions', []);
        $this->assertSame([$this->supplier->id => $this->supplier->name], $options['partners']);
        $this->assertArrayHasKey($this->payableCategory->id, $options['categories']);

        Filament::setTenant(Company::factory()->create());
        $this->assertSame([], BankReconciliationWorkbench::make('selection')->getRetainedExpenseOptions()['partners']);
    }

    #[DataProvider('reconciliationTypes')]
    public function test_group_classifies_missing_category_before_registering_payment(string $type, string $bankType, string $amount): void
    {
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $category = $type === 'receivable' ? $this->receivableCategory : $this->payableCategory;
        $installment->update(['financial_category_id' => null, 'chart_account_id' => null]);
        $line = $this->importLine($bankType, $amount, 'missing-category');
        $records = app(SearchBankReconciliationCandidates::class)->search($this->company->id, collect([$line]), $type);
        $this->assertTrue(collect($records['records'])->firstWhere('id', $installment->id)['needs_category']);

        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], $type, [
            ['id' => $installment->id, 'amount' => 100, 'financial_category_id' => (string) $category->id],
        ], $this->user->id);

        $this->assertSame($category->id, $installment->fresh()->financial_category_id);
        $this->assertSame($category->id, $line->fresh()->cashMovements->sole()->financial_category_id);
        $this->assertEquals(0, $installment->fresh()->balance_amount);
    }

    #[DataProvider('reconciliationTypes')]
    public function test_group_rejects_missing_foreign_inactive_and_wrong_type_categories_atomically(string $type, string $bankType, string $amount): void
    {
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $category = $type === 'receivable' ? $this->receivableCategory : $this->payableCategory;
        $wrongType = $type === 'receivable' ? $this->payableCategory : $this->receivableCategory;
        $foreign = $category->replicate();
        $foreign->company_id = Company::factory()->create()->id;
        $foreign->parent_id = null;
        $foreign->save();
        $inactive = $category->replicate();
        $inactive->is_active = false;
        $inactive->save();
        $installment->update(['financial_category_id' => null, 'chart_account_id' => null]);
        $line = $this->importLine($bankType, $amount, 'invalid-category');

        foreach ([null, $foreign->id, $inactive->id, $wrongType->id, 999999] as $categoryId) {
            try {
                app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], $type, [
                    ['id' => $installment->id, 'amount' => 100, 'financial_category_id' => $categoryId],
                ], $this->user->id);
                $this->fail('A categoria inválida deveria impedir a conciliação.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('financial_category_id', $e->errors());
            }
            $this->assertNull($installment->fresh()->financial_category_id);
            $this->assertEquals(100, $installment->fresh()->balance_amount);
            $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
            $this->assertDatabaseCount('cash_movements', 0);
            $this->assertDatabaseCount('bank_reconciliation_groups', 0);
        }
    }

    #[DataProvider('reconciliationTypes')]
    public function test_group_distributes_one_bank_line_between_partial_installments_and_reverses_atomically(string $type, string $bankType, string $amount): void
    {
        $first = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $second = $first->replicate();
        $second->sequence_number = '02';
        $second->save();
        $line = $this->importLine($bankType, $amount, 'group-partial');
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], $type, [
            ['id' => $first->id, 'amount' => 60], ['id' => $second->id, 'amount' => 40],
        ], $this->user->id);

        $this->assertEquals(40, $first->fresh()->balance_amount);
        $this->assertEquals(60, $second->fresh()->balance_amount);
        $this->assertCount(2, $line->fresh()->cashMovements);
        $this->assertSame(10000, (int) $line->cashMovements()->sum('bank_statement_allocations.amount'));
        $this->assertSame(2, CashMovement::query()->reconciled()->count());
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Distribuição incorreta'));
        $this->assertEquals(100, $first->fresh()->balance_amount);
        $this->assertEquals(100, $second->fresh()->balance_amount);
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
        $this->assertDatabaseCount('bank_statement_allocations', 0);
    }

    #[DataProvider('reconciliationTypes')]
    public function test_group_settles_one_installment_using_bank_dates_of_two_lines(string $type, string $bankType, string $amount): void
    {
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $line = $this->importLine($bankType, $type === 'receivable' ? '40.00' : '-40.00', 'group-split');
        $other = $this->duplicatePendingLine($line, 60);
        $other->update(['transaction_date' => '2026-04-12']);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id, $other->id], $type, [['id' => $installment->id, 'amount' => 100]], $this->user->id);
        $this->assertEquals(0, $installment->fresh()->balance_amount);
        $this->assertEquals(40, $line->fresh()->cashMovements->sole()->amount);
        $this->assertEquals(60, $other->fresh()->cashMovements->sole()->amount);
        $this->assertSame('2026-04-11', $line->cashMovements->sole()->transaction_date->toDateString());
        $this->assertSame('2026-04-12', $other->cashMovements->sole()->transaction_date->toDateString());
        $this->assertNotNull($this->resolveService->reverseReconciliation($other->fresh(), $this->user->id, 'Desfazer o grupo'));
        $this->assertEquals(100, $installment->fresh()->balance_amount);
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
        $this->assertSame('pending', $other->fresh()->reconciliation_status->value);
    }

    #[DataProvider('reconciliationTypes')]
    public function test_group_links_existing_movements_in_both_directions_without_changing_cash(string $type, string $bankType, string $amount): void
    {
        $line = $this->importLine($bankType, $amount, 'group-existing');
        $direction = $line->direction();
        $first = $this->createCashMovement($direction, 40);
        $second = $this->createCashMovement($direction, 60);
        $service = app(ReconcileBankStatementGroupService::class);
        $service->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $first->id], ['id' => $second->id]], $this->user->id);
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertTrue($first->hasStatementLinks());
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Desvincular'));
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertFalse($first->fresh()->hasStatementLinks());

        $other = $this->duplicatePendingLine($line->fresh(), 60);
        $line->update(['amount' => 40]);
        $whole = $this->createCashMovement($direction, 100);
        $service->reconcile($this->company->id, [$line->id, $other->id], 'cash_movement', [['id' => $whole->id]], $this->user->id);
        $this->assertSame(4000, (int) $line->fresh()->cashMovements->sole()->pivot->amount);
        $this->assertSame(6000, (int) $other->fresh()->cashMovements->sole()->pivot->amount);
        $this->assertNull($this->resolveService->reconcileWithCashMovement($this->duplicatePendingLine($line->fresh(), 100), $whole->id));
    }

    public function test_group_rejects_invalid_compositions_without_financial_effects(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'group-invalid');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $wrongDirection = $this->createCashMovement(CashMovementDirection::OUTFLOW, 100);
        $otherAccount = $this->financialAccount->replicate();
        $otherAccount->name = 'Outra conta';
        $otherAccount->save();
        $wrongAccount = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['financial_account_id' => $otherAccount->id]);
        $foreign = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['company_id' => Company::factory()->create()->id]);
        $reversed = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['reversed_at' => now()]);
        $low = $this->createCashMovement(CashMovementDirection::INFLOW, 99.99);
        $installment = $this->createReceivableInstallmentForRollback();
        $cases = [
            ['cash_movement', [['id' => $movement->id], ['id' => $movement->id]]],
            ['cash_movement', [['id' => $wrongDirection->id]]],
            ['cash_movement', [['id' => $wrongAccount->id]]],
            ['cash_movement', [['id' => $foreign->id]]],
            ['cash_movement', [['id' => $reversed->id]]],
            ['cash_movement', [['id' => $low->id]]],
            ['receivable', [['id' => $installment->id, 'amount' => 101]]],
            ['receivable', [['id' => $installment->id, 'amount' => -100]]],
        ];
        foreach ($cases as [$type, $items]) {
            try {
                app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], $type, $items, $this->user->id);
                $this->fail('Composição inválida aceita.');
            } catch (ValidationException) {
                $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
                $this->assertEquals(100, $installment->fresh()->balance_amount);
                $this->assertDatabaseCount('bank_reconciliation_groups', 0);
                $this->assertDatabaseCount('bank_statement_allocations', 0);
            }
        }
    }

    public function test_group_rolls_back_all_payments_when_a_later_installment_cannot_be_paid(): void
    {
        $first = $this->createPayableInstallmentForRollback();
        $second = $first->replicate();
        $second->sequence_number = '02';
        $second->status = AccountPayableStatus::CANCELLED;
        $second->save();
        $line = $this->importLine('DEBIT', '-100.00', 'group-rollback');
        try {
            app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'payable', [
                ['id' => $first->id, 'amount' => 50], ['id' => $second->id, 'amount' => 50],
            ], $this->user->id);
            $this->fail('Expected failed payment.');
        } catch (ValidationException) {
            $this->assertEquals(100, $first->fresh()->balance_amount);
            $this->assertDatabaseCount('account_payable_installment_payments', 0);
            $this->assertDatabaseCount('cash_movements', 0);
            $this->assertDatabaseCount('bank_statement_allocations', 0);
            $this->assertDatabaseCount('bank_reconciliation_groups', 0);
        }
    }

    private function duplicatePendingLine(BankStatementLine $line, float $amount): BankStatementLine
    {
        $other = $line->replicate();
        $other->fill(['amount' => $amount, 'cash_movement_id' => null, 'bank_reconciliation_group_id' => null, 'reconciliation_status' => 'pending', 'reconciled_at' => null, 'external_id' => (string) Str::uuid(), 'transaction_key' => (string) Str::uuid()]);
        $other->save();

        return $other;
    }

    public function test_multiple_reconciliation_actions_work_on_the_list_and_import_lines(): void
    {
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->user->companyAccesses()->create([
            'company_id' => $this->company->id, 'permissions' => ['cash_movements.access'],
            'panels' => ['admin' => true], 'navigation' => [],
        ]);
        $line = $this->importLine('CREDIT', '40.00', 'group-ui');
        $other = $this->duplicatePendingLine($line, 60);
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $workbench = Livewire::test(ListBankStatementLines::class)
            ->assertTableActionDoesNotExist('reconcile_movement')
            ->assertTableActionDoesNotExist('reconcile_payable_installment')
            ->assertTableActionDoesNotExist('reconcile_receivable_installment')
            ->mountTableBulkAction('reconcile_multiple', [$line, $other]);
        view()->share('errors', new ViewErrorBag);
        $modalHtml = $workbench->instance()->getSchemaComponent('mountedActionSchema0.selection')->toHtml();
        $this->assertStringContainsString('Já lançado no sistema', $modalHtml);
        $this->assertStringContainsString('Confirmar conciliação', $modalHtml);
        $results = $workbench->instance()->callSchemaComponentMethod('mountedActionSchema0.selection', 'searchRecords', ['type' => 'cash_movement']);
        $this->assertSame([$movement->id], array_column($results['records'], 'id'));
        $workbench->setTableBulkActionData([
            'selection' => ['type' => 'cash_movement', 'items' => [['id' => $movement->id, 'amount' => 100]]],
        ])->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
        $this->assertSame('reconciled', $other->fresh()->reconciliation_status->value);
        $this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Testar ação individual');
        $line->update(['amount' => 100]);
        Livewire::test(LinesRelationManager::class, [
            'ownerRecord' => $line->import,
            'pageClass' => ViewBankStatementImport::class,
        ])->assertTableActionDoesNotExist('reconcile_movement')
            ->assertTableActionDoesNotExist('reconcile_payable_installment')
            ->assertTableActionDoesNotExist('reconcile_receivable_installment')
            ->callTableAction('reconcile_multiple', $line, [
                'selection' => ['type' => 'cash_movement', 'items' => [['id' => $movement->id, 'amount' => 100]]],
            ])->assertHasNoTableActionErrors();
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
    }

    public function test_group_survives_reimport_and_can_be_reversed_after_bank_changes(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'group-reimport');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $movement->id]], $this->user->id);
        $groupId = $line->fresh()->bank_reconciliation_group_id;
        $this->importService->importFromString($this->company->id, $this->financialAccount->id, $this->buildOfx('237', [
            ['type' => 'CREDIT', 'date' => '20260411', 'amount' => '110.00', 'fitid' => 'group-reimport', 'memo' => 'Valor atualizado'],
        ]), 'updated.ofx', $this->user->id);
        $this->assertSame('needs_review', $line->fresh()->reconciliation_status->value);
        $this->assertSame($groupId, $line->fresh()->bank_reconciliation_group_id);
        $this->assertCount(1, $line->fresh()->cashMovements);
        $this->assertNull($this->resolveService->resolveReview($line->fresh(), $this->user->id, 'reopen', 'Reabrir sem desfazer'));
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Banco corrigiu valor'));
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseCount('bank_statement_allocations', 0);
    }

    #[DataProvider('reconciliationTypes')]
    public function test_workbench_searches_installments_by_party_description_id_and_brazilian_amount(string $type, string $bankType, string $amount): void
    {
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $line = $this->importLine($bankType, $amount, 'workbench-search');
        $search = app(SearchBankReconciliationCandidates::class);
        foreach ([$type === 'receivable' ? 'Cliente OFX' : 'Fornecedor OFX', 'sujeito a rollback', '#'.$installment->id, 'R$ 100,00'] as $term) {
            $results = $search->search($this->company->id, collect([$line]), $type, $term);
            $this->assertSame([$installment->id], array_column($results['records'], 'id'), $term);
            $this->assertTrue($results['records'][0]['exact_match']);
        }
        $installment->update(['status' => 'cancelled']);
        $this->assertSame([], $search->search($this->company->id, collect([$line]), $type)['records']);
    }

    public function test_workbench_search_is_tenant_scoped_ranked_paginated_and_excludes_linked_movements(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'workbench-movements');
        $exact = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['counterparty_partner_id' => $this->customer->id]);
        $closest = $this->createCashMovement(CashMovementDirection::INFLOW, 99.99, ['transaction_date' => '2026-01-01']);
        $foreign = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['company_id' => Company::factory()->create()->id]);
        $opposite = $this->createCashMovement(CashMovementDirection::OUTFLOW, 100);
        $reversed = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['reversed_at' => now()]);
        for ($i = 0; $i < 20; $i++) {
            $this->createCashMovement(CashMovementDirection::INFLOW, 1);
        }
        $service = app(SearchBankReconciliationCandidates::class);
        $first = $service->search($this->company->id, collect([$line]), 'cash_movement');
        $this->assertCount(20, $first['records']);
        $this->assertTrue($first['has_more']);
        $this->assertSame($exact->id, $first['records'][0]['id']);
        $this->assertSame($closest->id, $first['records'][1]['id']);
        $this->assertTrue($first['records'][1]['date_exception']);
        foreach ([$foreign, $opposite, $reversed] as $excluded) {
            $this->assertNotContains($excluded->id, array_column($first['records'], 'id'));
        }
        $second = $service->search($this->company->id, collect([$line]), 'cash_movement', page: 2);
        $this->assertCount(2, $second['records']);
        $this->assertFalse($second['has_more']);
        $party = $service->search($this->company->id, collect([$line]), 'cash_movement', 'Cliente OFX');
        $this->assertSame([$exact->id], array_column($party['records'], 'id'));
        $this->resolveService->reconcileWithCashMovement($line, $exact->id, $this->user->id);
        $this->assertSame([], $service->search($this->company->id, collect([$line]), 'cash_movement', 'Cliente OFX')['records']);

        $this->expectException(ValidationException::class);
        $service->search($foreign->company_id, collect([$line]), 'cash_movement');
    }

    public function test_group_reversal_failure_restores_all_links_and_financial_effects(): void
    {
        $installment = $this->createPayableInstallmentForRollback();
        $line = $this->importLine('DEBIT', '-40.00', 'group-reversal-failure');
        $other = $this->duplicatePendingLine($line, 60);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id, $other->id], 'payable', [['id' => $installment->id, 'amount' => 100]], $this->user->id);
        // Reversal removes the latest payment first. Fail only after that could be undone.
        DB::table('account_payable_installment_payments')->where('id', $line->cashMovements->sole()->origin_id)->delete();
        $this->assertNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Falha no segundo item'));
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
        $this->assertSame('reconciled', $other->fresh()->reconciliation_status->value);
        $this->assertEquals(0, $installment->fresh()->balance_amount);
        $this->assertDatabaseCount('bank_statement_allocations', 2);
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertDatabaseCount('account_payable_installment_payments', 1);
    }

    public function test_group_rejects_foreign_mixed_and_already_resolved_bank_lines(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'group-line-validation');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 200);
        $other = $this->duplicatePendingLine($line, 100);
        $cases = [
            ['company_id' => Company::factory()->create()->id],
            ['metadata' => ['direction' => 'outflow']],
            ['reconciliation_status' => 'ignored'],
        ];
        foreach ($cases as $attributes) {
            $other->update(['company_id' => $line->company_id, 'metadata' => $line->metadata, 'reconciliation_status' => 'pending', ...$attributes]);
            try {
                app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id, $other->id], 'cash_movement', [['id' => $movement->id]], $this->user->id);
                $this->fail('Expected incompatible bank lines.');
            } catch (ValidationException) {
                $this->assertFalse($movement->hasStatementLinks());
                $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
                $this->assertDatabaseCount('bank_reconciliation_groups', 0);
            }
        }
    }

    public function test_group_checks_date_exception_and_is_included_in_operational_reset(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'group-date');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['transaction_date' => '2026-03-01']);
        $service = app(ReconcileBankStatementGroupService::class);
        try {
            $service->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $movement->id]], $this->user->id);
            $this->fail('Expected date exception justification.');
        } catch (ValidationException) {
            $this->assertFalse($movement->hasStatementLinks());
        }
        $service->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $movement->id]], $this->user->id, 'Data de lançamento ajustada pelo banco');
        $plan = app(CompanyOperationalResetService::class)->plan($this->company->id);
        $this->assertSame([], $plan['blockers']);
        $this->assertContains($line->fresh()->bank_reconciliation_group_id, $plan['delete']['bank_reconciliation_groups']);
        $this->assertCount(1, $plan['delete']['bank_statement_allocations']);
        $this->assertLessThan(array_search('bank_statement_lines', $plan['order']), array_search('bank_statement_allocations', $plan['order']));
    }

    #[DataProvider('reconciliationTypes')]
    public function test_group_settles_multiple_installments_with_individual_charges_discounts_and_notes(string $type, string $bankType): void
    {
        $first = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $second = $first->replicate();
        $second->sequence_number = '02';
        $second->save();
        $line = $this->importLine($bankType, $type === 'receivable' ? '202.00' : '-202.00', 'group-charges');
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], $type, [
            ['id' => $first->id, 'amount' => 112, 'interest_amount' => 10, 'fine_amount' => 5, 'discount_amount' => 3, 'notes' => 'Ajuste da primeira parcela'],
            ['id' => $second->id, 'amount' => 90, 'discount_amount' => 10],
        ], $this->user->id);

        $this->assertEquals(0, $first->fresh()->balance_amount);
        $this->assertEquals(0, $second->fresh()->balance_amount);
        $payment = $first->payments()->sole();
        $this->assertEquals(112, $payment->amount);
        $this->assertEquals(10, $payment->interest_amount);
        $this->assertEquals(5, $payment->fine_amount);
        $this->assertEquals(3, $payment->discount_amount);
        $this->assertSame('Ajuste da primeira parcela', $payment->notes);
        $this->assertEquals(10, $second->payments()->sole()->discount_amount);
        $this->assertEquals(20200, $line->cashMovements()->sum('bank_statement_allocations.amount'));
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Reverter ajustes'));
        $this->assertEquals(100, $first->fresh()->balance_amount);
        $this->assertEquals(100, $second->fresh()->balance_amount);
        $this->assertEquals(0, $first->fresh()->interest_amount);
        $this->assertEquals(0, $first->fresh()->fine_amount);
        $this->assertEquals(0, $first->fresh()->discount_amount);
        $this->assertDatabaseCount('bank_statement_allocations', 0);
    }

    #[DataProvider('reconciliationTypes')]
    public function test_group_applies_charges_once_across_bank_lines_and_reverses_payments_in_dependency_order(string $type, string $bankType): void
    {
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $line = $this->importLine($bankType, $type === 'receivable' ? '150.00' : '-150.00', 'group-charges-split');
        $other = $this->duplicatePendingLine($line, 150.02);
        $other->update(['transaction_date' => '2026-04-12']);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id, $other->id], $type, [
            ['id' => $installment->id, 'amount' => 300.02, 'interest_amount' => 200, 'fine_amount' => 0.03, 'discount_amount' => 0.01],
        ], $this->user->id);

        $payments = $installment->payments()->orderBy('id')->get();
        $this->assertCount(2, $payments);
        $this->assertEquals(200, $payments[0]->interest_amount);
        $this->assertEquals(0.03, $payments[0]->fine_amount);
        $this->assertEquals(0.01, $payments[0]->discount_amount);
        $this->assertEquals(0, $payments[1]->interest_amount);
        $this->assertEquals(0, $payments[1]->fine_amount);
        $this->assertEquals(0, $payments[1]->discount_amount);
        $this->assertSame('2026-04-11', $payments[0]->payment_date->toDateString());
        $this->assertSame('2026-04-12', $payments[1]->payment_date->toDateString());
        $this->assertEquals(0, $installment->fresh()->balance_amount);
        $this->assertNotNull($this->resolveService->reverseReconciliation($other->fresh(), $this->user->id, 'Desfazer baixas com encargos'));
        $this->assertEquals(100, $installment->fresh()->balance_amount);
        $this->assertSame(0, $installment->payments()->count());
        $this->assertDatabaseCount('cash_movements', 0);
    }

    #[DataProvider('reconciliationTypes')]
    public function test_group_partial_payment_preserves_adjusted_balance(string $type, string $bankType): void
    {
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $line = $this->importLine($bankType, $type === 'receivable' ? '60.00' : '-60.00', 'group-charges-partial');
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], $type, [
            ['id' => $installment->id, 'amount' => 60, 'interest_amount' => 20, 'fine_amount' => 5, 'discount_amount' => 10],
        ], $this->user->id);
        $this->assertEquals(115, $installment->fresh()->due_amount);
        $this->assertEquals(55, $installment->fresh()->balance_amount);
        $this->assertEquals(60, $line->fresh()->cashMovements->sole()->amount);
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Reabrir parcial'));
        $this->assertEquals(100, $installment->fresh()->balance_amount);
    }

    public function test_group_rejects_invalid_charges_without_changing_balances(): void
    {
        $installment = $this->createPayableInstallmentForRollback();
        $line = $this->importLine('DEBIT', '-100.00', 'group-invalid-charges');
        foreach ([
            ['interest_amount' => -1], ['fine_amount' => -0.001], ['discount_amount' => -1],
            ['interest_amount' => 'inválido'], ['fine_amount' => null], ['discount_amount' => 1],
            ['discount_amount' => 101],
        ] as $charges) {
            try {
                app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'payable', [
                    ['id' => $installment->id, 'amount' => 100, ...$charges],
                ], $this->user->id);
                $this->fail('Invalid charges were accepted.');
            } catch (ValidationException) {
                $this->assertEquals(100, $installment->fresh()->balance_amount);
                $this->assertDatabaseCount('account_payable_installment_payments', 0);
                $this->assertDatabaseCount('bank_reconciliation_groups', 0);
            }
        }
    }

    private function createReceivableInstallmentForRollback(): AccountReceivableInstallment
    {
        $invoice = Invoice::create([
            'customer_id' => $this->customer->id,
            'company_id' => $this->company->id,
            'invoice_number' => 'rollback-receivable',
            'invoice_date' => '2026-04-10',
            'status' => InvoiceStatus::CONFIRMED->value,
            'pending' => false,
            'confirmed' => true,
            'created_by' => $this->user->id,
        ]);
        $receivable = AccountReceivable::create([
            'customer_id' => $this->customer->id,
            'company_id' => $this->company->id,
            'invoice_id' => $invoice->id,
            'status' => AccountReceivableStatus::PENDING->value,
            'due_date' => '2026-04-10',
            'due_amount' => 100,
            'paid_amount' => 0,
            'paid' => false,
            'payment_method' => PaymentMethod::PIX->value,
            'description' => 'Recebimento sujeito a rollback',
        ]);

        return AccountReceivableInstallment::create([
            'account_receivable_id' => $receivable->id,
            'company_id' => $this->company->id,
            'sequence_number' => '01',
            'status' => AccountReceivableStatus::PENDING->value,
            'due_date' => '2026-04-10',
            'original_amount' => 100,
            'due_amount' => 100,
            'received_amount' => 0,
            'balance_amount' => 100,
            'financial_category_id' => $this->receivableCategory->id,
        ]);
    }

    public static function suggestionDateDistances(): array
    {
        return [
            'mesmo dia' => [0, 55, 75],
            'um dia antes' => [-1, 47, 67],
            'um dia depois' => [1, 47, 67],
            'vinte dias antes' => [-20, 41, 55],
            'vinte dias depois' => [20, 41, 55],
        ];
    }

    #[DataProvider('suggestionDateDistances')]
    public function test_suggestions_score_absolute_date_distances_and_award_the_same_day_bonus(int $days, int $installmentScore, int $movementScore): void
    {
        $this->financialAccount->update(['reconciliation_date_tolerance_days' => 30]);
        $service = app(SuggestBankStatementMatchesService::class);

        foreach (self::reconciliationTypes() as [$type, $bankType, $amount]) {
            $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
            $line = $this->importLine($bankType, $amount, 'suggestion-dates-'.$type);
            $line->update(['description' => 'ABC']);
            $date = $line->transaction_date->copy()->addDays($days)->toDateString();
            $installment->update(['due_date' => $date]);
            $movement = $this->createCashMovement($line->direction(), 100, ['description' => 'XYZ', 'transaction_date' => $date]);
            $suggestions = collect($service->suggestForLine($line));

            $this->assertTrue($service->isSuccess(), $service->getMessageUser());
            $this->assertSame($installmentScore, $suggestions->firstWhere('origin_type', 'account_'.$type.'_installment')['score']);
            $this->assertSame($movementScore, $suggestions->firstWhere('origin_type', 'cash_movement')['score']);
            $this->assertSame($movement->id, $suggestions->firstWhere('origin_type', 'cash_movement')['origin_id']);
            $this->assertStringContainsString('diferenca de '.abs($days).' dia(s)', $suggestions->firstWhere('origin_type', 'cash_movement')['reason']);
        }
    }

    #[DataProvider('reconciliationTypes')]
    public function test_suggestions_rank_installments_beyond_the_first_thirty_and_across_query_batches(string $type, string $bankType, string $amount): void
    {
        $first = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $first->update(['original_amount' => 104.99, 'due_amount' => 104.99, 'balance_amount' => 104.99]);
        for ($i = 1; $i < 205; $i++) {
            $copy = $first->replicate();
            $copy->sequence_number = (string) ($i + 1);
            $copy->save();
        }
        for ($i = 0; $i < 6; $i++) {
            $near = $first->replicate();
            $near->fill(['sequence_number' => (string) (206 + $i), 'original_amount' => 100.5, 'due_amount' => 100.5, 'balance_amount' => 100.5]);
            $near->save();
        }
        $target = $first->replicate();
        $target->fill(['sequence_number' => '212', 'original_amount' => 100, 'due_amount' => 100, 'balance_amount' => 100]);
        $target->save();
        $line = $this->importLine($bankType, $amount, 'suggestion-batches');

        $this->assertCount(5, $line->suggestions());
        $this->assertSame($target->id, $line->suggestions()[0]['origin_id']);
        $this->assertGreaterThan($line->suggestions()[1]['score'], $line->suggestions()[0]['score']);
        $this->assertSame('ready', $line->suggestionsStatus());
    }

    #[DataProvider('reconciliationTypes')]
    public function test_suggestions_and_manual_search_share_installment_eligibility(string $type, string $bankType, string $amount): void
    {
        $eligible = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $foreignCompany = Company::factory()->create();
        foreach ([
            ['ignored_at' => now()],
            ['status' => 'cancelled'],
            ['balance_amount' => 0],
            ['status' => $type === 'receivable' ? 'received' : 'paid'],
            ['company_id' => $foreignCompany->id],
        ] as $attributes) {
            $copy = $eligible->replicate();
            $copy->save();
            // Include inconsistent legacy balances/statuses to verify eligibility, not model recalculation.
            if (array_key_exists('balance_amount', $attributes)) {
                $attributes['balance_amount'] *= 100;
            }
            DB::table($copy->getTable())->where('id', $copy->id)->update($attributes);
        }
        $parentRelation = $type === 'receivable' ? 'accountReceivable' : 'accountPayable';
        $parentKey = $type === 'receivable' ? 'account_receivable_id' : 'account_payable_id';
        foreach ([['status' => 'cancelled'], ['company_id' => $foreignCompany->id]] as $attributes) {
            $parent = $eligible->{$parentRelation}->replicate();
            $parent->save();
            DB::table($parent->getTable())->where('id', $parent->id)->update($attributes);
            $copy = $eligible->replicate();
            $copy->{$parentKey} = $parent->id;
            $copy->save();
        }
        $line = $this->importLine($bankType, $amount, 'suggestion-eligibility');
        $records = app(SearchBankReconciliationCandidates::class)->search($this->company->id, collect([$line]), $type)['records'];

        $this->assertSame([$eligible->id], array_column($line->suggestions(), 'origin_id'));
        $this->assertSame([$eligible->id], array_column($records, 'id'));
    }

    #[DataProvider('reconciliationTypes')]
    public function test_reconciliation_revalidates_ignored_installments_before_creating_payments(string $type, string $bankType, string $amount): void
    {
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $line = $this->importLine($bankType, $amount, 'suggestion-revalidate');
        $this->assertNotEmpty($line->suggestions());
        DB::table($installment->getTable())->where('id', $installment->id)->update(['ignored_at' => now()]);
        $resolved = $type === 'receivable'
            ? $this->resolveService->reconcileWithReceivableInstallment($line, $installment->id)
            : $this->resolveService->reconcileWithPayableInstallment($line, $installment->id);

        $this->assertNull($resolved);
        $this->assertTrue($this->resolveService->hasError());
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);

        try {
            app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], $type, [['id' => $installment->id, 'amount' => 100]], $this->user->id);
            $this->fail('An ignored installment must not be settled by a group.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('cash_movements', 0);
            $this->assertDatabaseCount('bank_reconciliation_groups', 0);
            $this->assertEquals(100, $installment->fresh()->balance_amount);
        }
    }

    public function test_suggestions_exclude_movements_already_linked_to_the_current_line_or_a_group(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'suggestion-linked');
        $legacy = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $grouped = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $eligible = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $line->update(['cash_movement_id' => $legacy->id]);
        $groupLine = $this->duplicatePendingLine($line, 100);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$groupLine->id], 'cash_movement', [['id' => $grouped->id]], $this->user->id);

        $suggestions = app(SuggestBankStatementMatchesService::class)->suggestForLine($line->fresh());
        $records = app(SearchBankReconciliationCandidates::class)->search($this->company->id, collect([$line->fresh()]), 'cash_movement')['records'];

        $this->assertSame([$eligible->id], array_column($suggestions, 'origin_id'));
        $this->assertSame([$eligible->id], array_column($records, 'id'));
    }

    public function test_date_exceptions_are_required_for_movements_before_and_after_the_bank_date(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'suggestion-date-exceptions');
        foreach ([-10, 10] as $days) {
            $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100, [
                'transaction_date' => $line->transaction_date->copy()->addDays($days)->toDateString(),
            ]);
            $this->assertNull($this->resolveService->reconcileWithCashMovement($line, $movement->id));
            $this->assertArrayHasKey('exception_reason', $this->resolveService->getErrors());
        }
    }

    public function test_suggestion_states_distinguish_empty_stale_legacy_and_refreshed_results(): void
    {
        config(['bank_reconciliation.suggestions_ttl_minutes' => 60]);
        $line = $this->importLine('CREDIT', '100.00', 'suggestion-states');
        $this->assertSame('empty', $line->suggestionsStatus());
        $this->assertSame([], $line->suggestions());
        $metadata = $line->metadata;
        $line->metadata = array_diff_key($metadata, ['suggestions_version' => true]);
        $this->assertSame('stale', $line->suggestionsStatus());
        $line->metadata = array_merge($metadata, ['suggested_at' => 'not-a-date']);
        $this->assertSame('stale', $line->suggestionsStatus());
        $line->metadata = $metadata;

        $this->travel(60)->minutes();
        $this->assertSame('stale', $line->suggestionsStatus());
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $suggestions = $this->resolveService->refreshSuggestions($line);
        $this->assertTrue($this->resolveService->isSuccess());
        $this->assertSame($movement->id, $suggestions[0]['origin_id']);
        $this->assertSame('ready', $line->fresh()->suggestionsStatus());
    }

    public function test_refresh_suggestions_reports_failure_preserves_previous_results_and_recovers(): void
    {
        Log::spy();
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $line = $this->importLine('CREDIT', '100.00', 'suggestion-failure');
        $metadata = $line->metadata;
        $this->mock(BankStatementMovementEligibilityService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('queryForLine')->once()->andThrow(new \RuntimeException('Internal database detail'));
        });

        $this->assertSame([], $this->resolveService->refreshSuggestions($line));
        $this->assertTrue($this->resolveService->hasError());
        $this->assertStringNotContainsString('Internal database detail', $this->resolveService->getMessageUser());
        $line->refresh();
        $this->assertSame('error', $line->suggestionsStatus());
        $this->assertSame($metadata['suggestions'], $line->suggestions());
        $this->assertSame($metadata['suggested_at'], $line->metadata['suggested_at']);
        $this->assertSame($this->resolveService->getErrorCode(), $line->metadata['suggestions_error_code']);
        Log::shouldHaveReceived('error')->once();

        $this->app->forgetInstance(BankStatementMovementEligibilityService::class);
        $this->assertSame($movement->id, $this->resolveService->refreshSuggestions($line)[0]['origin_id']);
        $this->assertTrue($this->resolveService->isSuccess());
        $this->assertSame('ready', $line->fresh()->suggestionsStatus());
        $this->assertNull($line->fresh()->metadata['suggestions_error_code']);
    }

    public function test_import_records_suggestion_failure_instead_of_an_empty_successful_search(): void
    {
        Log::spy();
        $this->mock(BankStatementMovementEligibilityService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('queryForLine')->once()->andThrow(new \RuntimeException('Search unavailable'));
        });
        $line = $this->importLine('CREDIT', '100.00', 'suggestion-import-failure');

        $this->assertSame('error', $line->suggestionsStatus());
        $this->assertSame([], $line->suggestions());
        $this->assertNotEmpty($line->metadata['suggestions_error_code']);
        $this->assertArrayNotHasKey('suggested_at', $line->metadata);
        $this->assertSame('pending', $line->reconciliation_status->value);
        $this->assertTrue($this->importService->isSuccess());
        Log::shouldHaveReceived('error')->once();
    }

    public static function suggestionExceptionCases(): array
    {
        return ['within tolerance' => [100.0, false], 'outside tolerance' => [105.0, true]];
    }

    #[DataProvider('suggestionExceptionCases')]
    public function test_use_suggestion_action_reconciles_and_only_requires_a_reason_for_exceptions(float $amount, bool $requiresReason): void
    {
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->user->companyAccesses()->create([
            'company_id' => $this->company->id, 'permissions' => ['cash_movements.access'],
            'panels' => ['admin' => true], 'navigation' => [],
        ]);
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, $amount);
        $line = $this->importLine('CREDIT', '100.00', 'use-suggestion-action');
        $this->assertSame($movement->id, $line->suggestions()[0]['origin_id']);

        $component = Livewire::test(LinesRelationManager::class, [
            'ownerRecord' => $line->import,
            'pageClass' => ViewBankStatementImport::class,
        ])->mountTableAction('use_single_suggestion', $line);

        if ($requiresReason) {
            $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
            $component->callMountedTableAction()
                ->assertHasTableActionErrors(['exception_reason' => 'required']);
            $this->assertNull($line->fresh()->cash_movement_id);
            $component->setTableActionData(['exception_reason' => 'Tarifa bancária descontada no crédito.'])
                ->callMountedTableAction();
        }

        $component->assertHasNoTableActionErrors()
            ->assertNotified(Notification::make()->title('Linha do extrato conciliada com sucesso.')->success());
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
        $this->assertSame($movement->id, $line->fresh()->cash_movement_id);
    }

    public function test_refresh_suggestions_action_displays_failures_and_empty_results_without_false_success(): void
    {
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->user->companyAccesses()->create([
            'company_id' => $this->company->id, 'permissions' => ['cash_movements.access'],
            'panels' => ['admin' => true], 'navigation' => [],
        ]);
        $line = $this->importLine('CREDIT', '100.00', 'suggestion-action');
        $this->mock(BankStatementMovementEligibilityService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('queryForLine')->once()->andThrow(new \RuntimeException('Search unavailable'));
        });

        Livewire::test(LinesRelationManager::class, [
            'ownerRecord' => $line->import,
            'pageClass' => ViewBankStatementImport::class,
        ])->callTableAction('refresh_suggestions', $line)
            ->assertNotified(Notification::make()->title('Erro ao gerar sugestões de conciliação.')
                ->body('Não foi possível atualizar as sugestões. Tente novamente.')->danger());
        $this->assertSame('error', $line->fresh()->suggestionsStatus());

        $this->app->forgetInstance(BankStatementMovementEligibilityService::class);
        Livewire::test(LinesRelationManager::class, [
            'ownerRecord' => $line->import,
            'pageClass' => ViewBankStatementImport::class,
        ])->callTableAction('refresh_suggestions', $line)
            ->assertNotified(Notification::make()->title('Nenhuma correspondência encontrada para esta linha.')->success())
            ->assertTableActionHidden('use_single_suggestion', $line->fresh());
        $this->assertSame('empty', $line->fresh()->suggestionsStatus());
    }

    #[DataProvider('reconciliationTypes')]
    public function test_workbench_recommendations_discover_new_movements_and_installments_with_current_explanations(string $type, string $bankType, string $amount): void
    {
        $line = $this->importLine($bankType, $amount, 'recommendations-discovery');
        $this->assertSame('empty', $line->suggestionsStatus());
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $party = $type === 'receivable' ? $this->customer : $this->supplier;
        $movement = $this->createCashMovement($line->direction(), 100, ['counterparty_partner_id' => $party->id]);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));
        $records = collect($response['records'])->keyBy('type');

        $this->assertSame(0, $response['failed_lines']);
        $this->assertCount(2, $records);
        $this->assertSame($movement->id, $records['cash_movement']['id']);
        $this->assertSame($installment->id, $records[$type]['id']);
        foreach ($records as $record) {
            $this->assertSame(10000, $record['amount_cents']);
            $this->assertTrue($record['exact_match']);
            $this->assertSame($party->name, $record['party']);
            $this->assertSame([$line->id], $record['statement_line_ids']);
            $this->assertStringContainsString('Mesmo valor', $record['reason']);
            $this->assertStringContainsString('Identificação: '.$party->name, $record['reason']);
        }
        $this->assertStringContainsString('na mesma data', $records['cash_movement']['reason']);
        $this->assertStringContainsString('1 dia(s) antes', $records[$type]['reason']);
        $this->assertSame('ready', $line->fresh()->suggestionsStatus());

        $movement->update(['reversed_at' => now()]);
        DB::table($installment->getTable())->where('id', $installment->id)->update(['ignored_at' => now()]);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));
        $this->assertSame([], $response['records']);
        $this->assertSame('empty', $line->fresh()->suggestionsStatus());
    }

    public function test_workbench_recommendations_refresh_expired_results_and_use_live_bank_line_data(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'recommendations-expired');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 200);
        DB::table('bank_statement_lines')->where('id', $line->id)->update(['amount' => 20000]);
        $this->travel(25)->hours();
        $this->assertSame('stale', $line->suggestionsStatus());

        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));

        $this->assertSame($movement->id, $response['records'][0]['id']);
        $this->assertSame(20000, $response['records'][0]['amount_cents']);
        $this->assertTrue($response['records'][0]['exact_match']);
        $this->assertSame('ready', $line->fresh()->suggestionsStatus());
    }

    public function test_bulk_recommendations_deduplicate_targets_and_compare_values_to_the_selection_total(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'recommendations-bulk');
        $other = $this->duplicatePendingLine($line, 100);
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);

        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line, $other]));

        $this->assertCount(1, $response['records']);
        $this->assertSame($movement->id, $response['records'][0]['id']);
        $this->assertSame([$line->id, $other->id], $response['records'][0]['statement_line_ids']);
        $this->assertFalse($response['records'][0]['exact_match']);
        $this->assertSame(0, $response['failed_lines']);
    }

    public function test_recommendations_reject_foreign_mixed_and_no_longer_pending_selections(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'recommendations-invalid');
        $foreignCompany = Company::factory()->create();
        $service = app(GetBankReconciliationSuggestions::class);
        $other = $this->duplicatePendingLine($line, 100);
        foreach ([
            ['company_id' => $foreignCompany->id],
            ['metadata' => ['direction' => 'outflow']],
            ['reconciliation_status' => 'ignored'],
        ] as $attributes) {
            $other->update(['company_id' => $line->company_id, 'metadata' => $line->metadata, 'reconciliation_status' => 'pending', ...$attributes]);
            foreach ([false, true] as $includeCompositions) {
                try {
                    $service->get($this->company->id, collect([$line, $other]), $includeCompositions);
                    $this->fail('Expected an invalid selection to be rejected.');
                } catch (ValidationException $exception) {
                    $this->assertArrayHasKey('selection', $exception->errors());
                }
            }
        }
        // The passed model is pending, but the persisted record is not.
        DB::table('bank_statement_lines')->where('id', $line->id)->update(['reconciliation_status' => 'reconciled']);
        $this->expectException(ValidationException::class);
        $service->get($this->company->id, collect([$line]), includeCompositions: true);
    }

    public function test_recommendation_failures_are_reported_without_disabling_manual_search(): void
    {
        Log::spy();
        $line = $this->importLine('CREDIT', '100.00', 'recommendations-failure');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $this->mock(BankStatementMovementEligibilityService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('queryForLine')->once()->andThrow(new \RuntimeException('Search unavailable'));
        });

        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));
        $this->assertSame([], $response['records']);
        $this->assertSame(1, $response['failed_lines']);
        $this->assertSame('error', $line->fresh()->suggestionsStatus());
        $manual = app(SearchBankReconciliationCandidates::class)->search($this->company->id, collect([$line]), 'cash_movement');
        $this->assertSame($movement->id, $manual['records'][0]['id']);
    }

    public function test_bulk_recommendations_preserve_successful_results_when_one_line_fails(): void
    {
        Log::spy();
        $line = $this->importLine('CREDIT', '100.00', 'recommendations-partial-failure');
        $other = $this->duplicatePendingLine($line, 100);
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $eligibility = new BankStatementMovementEligibilityService;
        $this->mock(BankStatementMovementEligibilityService::class, function (MockInterface $mock) use ($line, $eligibility): void {
            $mock->shouldReceive('queryForLine')->twice()->andReturnUsing(function (BankStatementLine $candidateLine) use ($line, $eligibility) {
                if ($candidateLine->id === $line->id) {
                    throw new \RuntimeException('Search unavailable for one line');
                }

                return $eligibility->queryForLine($candidateLine);
            });
        });

        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line, $other]));

        $this->assertSame(1, $response['failed_lines']);
        $this->assertSame($movement->id, $response['records'][0]['id']);
        $this->assertSame([$other->id], $response['records'][0]['statement_line_ids']);
        $this->assertSame('error', $line->fresh()->suggestionsStatus());
        $this->assertSame('ready', $other->fresh()->suggestionsStatus());
    }

    #[DataProvider('reconciliationTypes')]
    public function test_both_statement_screens_expose_recommendations_and_revalidate_selection_on_confirmation(string $type, string $bankType, string $amount): void
    {
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->user->companyAccesses()->create([
            'company_id' => $this->company->id, 'permissions' => ['cash_movements.access'],
            'panels' => ['admin' => true], 'navigation' => [],
        ]);
        $line = $this->importLine($bankType, $amount, 'recommendations-ui');
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();

        foreach ([ListBankStatementLines::class, LinesRelationManager::class] as $screen) {
            DB::table($installment->getTable())->where('id', $installment->id)->update(['ignored_at' => null]);
            $options = $screen === LinesRelationManager::class ? ['ownerRecord' => $line->import, 'pageClass' => ViewBankStatementImport::class] : [];
            $component = Livewire::test($screen, $options)
                ->assertTableColumnExists('suggestions_count')
                ->assertTableColumnExists('metadata.suggestions.0.label')
                ->assertTableColumnExists('suggestion_confidence')
                ->assertTableActionExists('refresh_suggestions')
                ->mountTableAction('reconcile_multiple', $line);
            view()->share('errors', new ViewErrorBag);
            $html = $component->instance()->getSchemaComponent('mountedActionSchema0.selection')->toHtml();
            $this->assertStringContainsString('Sugestões recomendadas', $html);
            $response = $component->instance()->callSchemaComponentMethod('mountedActionSchema0.selection', 'loadSuggestions', []);
            $this->assertSame($type, $response['records'][0]['type']);
            $this->assertSame($installment->id, $response['records'][0]['id']);
            $this->assertSame([], $response['bundles']);
            $advanced = $component->instance()->callSchemaComponentMethod('mountedActionSchema0.selection', 'loadCompositions', []);
            $this->assertSame($installment->id, $advanced['records'][0]['id']);
            DB::table($installment->getTable())->where('id', $installment->id)->update(['ignored_at' => now()]);

            $component->setTableActionData([
                'selection' => ['type' => $type, 'items' => [['id' => $installment->id, 'amount' => 100]]],
            ])->callMountedTableAction()
                ->assertNotified('Confira a seleção antes de conciliar');
            $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
            $this->assertDatabaseCount('cash_movements', 0);
        }
    }

    public function test_discovery_margins_are_broader_than_confirmation_margins(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'scoring-discovery-window');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 99, ['transaction_date' => '2026-04-16']);
        $tooFarInValue = $this->createCashMovement(CashMovementDirection::INFLOW, 94.99);
        $tooFarInDate = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['transaction_date' => '2026-04-19']);
        $suggestions = app(SuggestBankStatementMatchesService::class)->suggestForLine($line);

        $this->assertSame([$movement->id], array_column($suggestions, 'origin_id'));
        $this->assertTrue($suggestions[0]['assessment']['requires_review']);
        $this->assertNotSame('high', $suggestions[0]['assessment']['confidence']);
        $this->assertNotContains($tooFarInValue->id, array_column($suggestions, 'origin_id'));
        $this->assertNotContains($tooFarInDate->id, array_column($suggestions, 'origin_id'));
        $this->assertFalse(app(BankStatementMovementEligibilityService::class)->queryForLine($line)->exists());
        $this->assertNull($this->resolveService->reconcileWithCashMovement($line, $movement->id));
        $this->assertArrayHasKey('exception_reason', $this->resolveService->getErrors());
    }

    public function test_tax_document_identification_ranks_the_correct_installment_above_anonymous_movements(): void
    {
        $this->supplier->update(['document_number' => '04252011000110']);
        $installment = $this->createPayableInstallmentForRollback();
        $anonymous = $this->createCashMovement(CashMovementDirection::OUTFLOW, 100, ['description' => 'Movimento sem identificação']);
        $line = $this->importLine('DEBIT', '-100.00', 'scoring-tax-document');
        $line->update(['description' => 'PIX 04.252.011/0001-10']);
        $recommendations = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));

        $this->assertSame('payable', $recommendations['records'][0]['type']);
        $this->assertSame($installment->id, $recommendations['records'][0]['id']);
        $this->assertSame('high', $recommendations['records'][0]['confidence']);
        $this->assertSame('Alta confiança', $recommendations['records'][0]['confidence_label']);
        $this->assertFalse($recommendations['records'][0]['ambiguous']);
        $this->assertSame(40, $recommendations['records'][0]['assessment']['points']['tax_document']);
        $this->assertSame($anonymous->id, $recommendations['records'][1]['id']);
        $this->assertContains('CPF/CNPJ válido corresponde à contraparte.', $recommendations['records'][0]['evidence']);
    }

    public function test_equally_plausible_candidates_are_not_presented_as_unique_high_confidence_matches(): void
    {
        $this->customer->update(['name' => 'José da Silva']);
        $first = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['counterparty_partner_id' => $this->customer->id]);
        $second = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['counterparty_partner_id' => $this->customer->id]);
        $line = $this->importLine('CREDIT', '100.00', 'scoring-ambiguity');
        $line->update(['description' => 'PIX JOSE DA SILVA']);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));

        $this->assertSame([$first->id, $second->id], array_column($response['records'], 'id'));
        foreach ($response['records'] as $record) {
            $this->assertSame('medium', $record['confidence']);
            $this->assertTrue($record['ambiguous']);
            $this->assertTrue($record['requires_review']);
            $this->assertSame(0, $record['assessment']['score_gap']);
        }
    }

    public function test_manual_and_snapshot_counterparty_names_are_used_to_identify_movements(): void
    {
        $manual = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['description' => 'Registro avulso', 'manual_counterparty_name' => 'José da Silva']);
        $snapshot = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['description' => 'Registro avulso', 'participants_snapshot' => ['counterparty_partner_name' => 'Maria Pereira']]);
        $line = $this->importLine('CREDIT', '100.00', 'scoring-counterparty');
        $line->update(['description' => 'PIX JOSE DA SILVA']);
        $service = app(SuggestBankStatementMatchesService::class);
        $this->assertSame($manual->id, $service->suggestForLine($line)[0]['origin_id']);
        $line->update(['description' => 'PIX MARIA PEREIRA']);
        $suggestions = $service->suggestForLine($line);
        $this->assertSame($snapshot->id, $suggestions[0]['origin_id']);
        $this->assertSame('high', $suggestions[0]['assessment']['confidence']);
    }

    public function test_an_exact_reference_distinguishes_two_strong_candidates_for_the_same_counterparty(): void
    {
        $this->supplier->update(['name' => 'José da Silva', 'document_number' => '04252011000110']);
        $first = $this->createPayableInstallmentForRollback();
        $first->accountPayable->update(['document_number' => '12345']);
        $secondParent = $first->accountPayable->replicate();
        $secondParent->document_number = '54321';
        $secondParent->save();
        $second = $first->replicate();
        $second->account_payable_id = $secondParent->id;
        $second->save();
        $line = $this->importLine('DEBIT', '-100.00', 'scoring-reference-ranking');
        $line->update(['description' => 'PIX JOSE DA SILVA 04.252.011/0001-10 NF 12345']);
        $suggestions = app(SuggestBankStatementMatchesService::class)->suggestForLine($line);

        $this->assertSame([$first->id, $second->id], array_column($suggestions, 'origin_id'));
        $this->assertSame(30, $suggestions[0]['score'] - $suggestions[1]['score']);
        $this->assertFalse($suggestions[0]['assessment']['ambiguous']);
        $this->assertSame('high', $suggestions[0]['assessment']['confidence']);
    }

    #[DataProvider('reconciliationTypes')]
    public function test_installments_can_be_identified_by_manual_counterparty_names(string $type, string $bankType, string $amount): void
    {
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $parent = $type === 'receivable' ? $installment->accountReceivable : $installment->accountPayable;
        $parent->update([$type === 'receivable' ? 'customer_id' : 'supplier_id' => null, 'manual_counterparty_name' => 'José da Silva']);
        $line = $this->importLine($bankType, $amount, 'scoring-manual-installment');
        $line->update(['description' => 'PIX JOSE DA SILVA']);
        $installment->update(['due_date' => $line->transaction_date]);

        $suggestions = app(SuggestBankStatementMatchesService::class)->suggestForLine($line);

        $this->assertSame($installment->id, $suggestions[0]['origin_id']);
        $this->assertSame('high', $suggestions[0]['assessment']['confidence']);
        $this->assertStringContainsString('José da Silva', $suggestions[0]['label']);
    }

    public function test_relative_discovery_window_has_a_monetary_cap(): void
    {
        $line = $this->importLine('CREDIT', '10000.00', 'scoring-relative-window');
        $within = $this->createCashMovement(CashMovementDirection::INFLOW, 9990);
        $outside = $this->createCashMovement(CashMovementDirection::INFLOW, 9949.99);

        $suggestions = app(SuggestBankStatementMatchesService::class)->suggestForLine($line);

        $this->assertSame([$within->id], array_column($suggestions, 'origin_id'));
        $this->assertNotContains($outside->id, array_column($suggestions, 'origin_id'));
        $this->assertSame(1000, $suggestions[0]['assessment']['amount_difference_cents']);
        $this->assertSame('medium', $suggestions[0]['assessment']['confidence']);
    }

    public function test_description_column_opens_read_only_details_with_bank_name_memo_and_stored_data(): void
    {
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->user->companyAccesses()->create([
            'company_id' => $this->company->id, 'permissions' => ['cash_movements.access'],
            'panels' => ['admin' => true], 'navigation' => [],
        ]);
        $memo = 'PIX enviado com histórico completo para conferência do lançamento bancário e identificação do favorecido.';
        $ofx = str_replace('<FITID>details-name', '<NAME>JOSE DA SILVA</NAME><FITID>details-name', $this->buildOfx('237', [[
            'type' => 'DEBIT', 'date' => '20260411', 'amount' => '-150.00', 'fitid' => 'details-name', 'memo' => $memo,
        ]]));
        $import = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $ofx, 'detalhes.ofx', $this->user->id);
        $line = $import->lines()->sole();
        $before = $line->getRawOriginal();
        $component = Livewire::test(LinesRelationManager::class, ['ownerRecord' => $import, 'pageClass' => ViewBankStatementImport::class])
            ->assertSee('Parte: JOSE DA SILVA')
            ->mountTableAction('view_statement_line', $line);
        $action = $component->instance()->getMountedActions()[0];
        $this->assertSame('view_statement_line', $action->getName());
        $this->assertSame('view_statement_line', $component->instance()->getTable()->getColumn('description')->getAction()->getName());
        $this->assertNull($action->getModalSubmitAction());
        $renderEntries = fn ($component): string => collect($component->instance()->getSchema('mountedActionSchema0')->getFlatComponents())
            ->filter(fn ($entry) => $entry instanceof TextEntry)
            ->map(fn ($entry) => $entry->toHtml())->implode('');
        $html = $renderEntries($component);
        foreach (['Parte informada pelo banco (NAME)', 'Histórico original (MEMO)', 'JOSE DA SILVA', $memo, 'details-name', 'Metadados armazenados (JSON)'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertSame($before, $line->fresh()->getRawOriginal());
        $this->assertDatabaseCount('cash_movements', 0);

        $line->update(['metadata' => array_merge($line->metadata, ['raw' => []]), 'reconciliation_status' => 'ignored']);
        $component = Livewire::test(LinesRelationManager::class, ['ownerRecord' => $import, 'pageClass' => ViewBankStatementImport::class])
            ->mountTableAction('view_statement_line', $line);
        $html = $renderEntries($component);
        $this->assertStringContainsString('Não informado no OFX', $html);

        $foreign = $this->duplicatePendingLine($line, 100);
        $foreign->update(['company_id' => Company::factory()->create()->id, 'description' => 'LANCAMENTO_OUTRA_EMPRESA']);
        Livewire::test(LinesRelationManager::class, ['ownerRecord' => $import, 'pageClass' => ViewBankStatementImport::class])
            ->assertCanNotSeeTableRecords([$foreign])
            ->mountTableAction('view_statement_line', $foreign)
            ->assertActionNotMounted();
    }

    public function test_opening_recommendations_does_not_run_the_composition_search(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'deferred-compositions');
        $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $this->mock(SuggestBankReconciliationCompositions::class, fn (MockInterface $mock) => $mock->shouldNotReceive('suggest'));

        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));

        $this->assertCount(1, $response['records']);
        $this->assertSame([], $response['bundles']);
        $this->assertFalse($response['advanced_truncated']);
        $this->assertFalse($response['advanced_error']);
        $evaluation = BankReconciliationEvaluation::where('token', $response['evaluation_token'])->sole();
        $this->assertSame([], $evaluation->recommendations['bundles']);
    }

    public static function compositionIdentityCases(): array
    {
        return [
            'same registered partner and compatible name' => ['registered', true],
            'different registered partners with the same name' => ['different_partners', false],
            'same partner without bank identification' => ['no_identification', false],
            'same partner with only a weak name match' => ['weak_name', false],
            'same normalized manual counterparty' => ['manual', true],
            'document reference without a counterparty' => ['no_party', false],
            'conflicting tax documents despite matching names' => ['document_conflict', false],
            'identified counterparty outside the date window' => ['outside_date_window', false],
        ];
    }

    #[DataProvider('compositionIdentityCases')]
    public function test_compositions_require_the_same_identified_counterparty(string $scenario, bool $expected): void
    {
        $this->customer->update(['name' => 'José da Silva', 'document_number' => '52998224725']);
        $this->supplier->update(['name' => 'José da Silva']);
        $line = $this->importLine('CREDIT', '100.00', 'composition-identity');
        $line->update(['description' => match ($scenario) {
            'no_identification' => 'PIX recebido',
            'weak_name' => 'PIX JOSE',
            'no_party' => 'PIX NF 1234',
            'document_conflict' => 'PIX JOSE DA SILVA CPF 111.444.777-35',
            default => 'PIX JOSE DA SILVA',
        }]);
        $attributes = match ($scenario) {
            'manual' => ['manual_counterparty_name' => 'José da Silva'],
            'no_party' => ['description' => 'Nota fiscal 1234'],
            default => ['counterparty_partner_id' => $this->customer->id],
        };
        $first = $this->createCashMovement(CashMovementDirection::INFLOW, 40, $attributes);
        $second = $this->createCashMovement(CashMovementDirection::INFLOW, 60, [
            ...$attributes,
            ...match ($scenario) {
                'different_partners' => ['counterparty_partner_id' => $this->supplier->id],
                'manual' => ['manual_counterparty_name' => 'JOSE DA SILVA'],
                'outside_date_window' => ['transaction_date' => '2026-01-01'],
                default => [],
            },
        ]);

        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]), includeCompositions: true);

        $this->assertFalse($response['advanced_error']);
        $combinations = collect($response['bundles'])->where('kind', 'combination');
        if ($expected) {
            $this->assertCount(1, $combinations);
            $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($combinations->first()['items'], 'id'));
        } else {
            $this->assertCount(0, $combinations);
        }
    }

    public function test_compositions_return_at_most_two_proposals_and_record_only_those_in_the_evaluation(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'composition-limit');
        $line->update(['description' => 'PIX JOSE DA SILVA']);
        foreach ([40, 60, 30, 70, 20, 80] as $amount) {
            $this->createCashMovement(CashMovementDirection::INFLOW, $amount, ['manual_counterparty_name' => 'José da Silva']);
        }
        config(['bank_reconciliation.suggestions.maximum_advanced_suggestions' => 20]);

        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]), includeCompositions: true);

        $this->assertCount(2, $response['bundles']);
        $this->assertTrue($response['bundles'][0]['ambiguous']);
        $evaluation = BankReconciliationEvaluation::where('token', $response['evaluation_token'])->sole();
        $this->assertCount(2, $evaluation->recommendations['bundles']);
    }

    #[DataProvider('reconciliationTypes')]
    public function test_advanced_suggestions_find_installment_compositions_and_apply_them_through_the_existing_group_flow(string $type, string $bankType, string $amount): void
    {
        ($type === 'receivable' ? $this->customer : $this->supplier)->update(['name' => 'José da Silva']);
        $first = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $first->update(['original_amount' => 40, 'due_amount' => 40, 'balance_amount' => 40]);
        $second = $first->replicate();
        $second->fill(['sequence_number' => '02', 'original_amount' => 60, 'due_amount' => 60, 'balance_amount' => 60])->save();
        $line = $this->importLine($bankType, $amount, 'advanced-composition');
        $line->update(['description' => 'PIX JOSE DA SILVA']);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]), includeCompositions: true);
        $this->assertFalse($response['advanced_error']);
        $bundle = collect($response['bundles'])->firstWhere('kind', 'combination');
        $this->assertNotNull($bundle);
        $this->assertSame($type, $bundle['type']);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($bundle['items'], 'id'));
        $this->assertSame(10000, $bundle['total_cents']);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame($bundle['key'], BankReconciliationEvaluation::where('token', $response['evaluation_token'])->sole()->recommendations['bundles'][0]['key']);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], $type,
            array_map(fn ($item) => ['id' => $item['id'], 'amount' => $item['suggested_amount']], $bundle['items']), $this->user->id);
        $this->assertEquals(0, $first->fresh()->balance_amount);
        $this->assertEquals(0, $second->fresh()->balance_amount);
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
    }

    public function test_advanced_movement_compositions_link_existing_records_without_creating_payments(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'advanced-movements');
        $line->update(['description' => 'PIX JOSE DA SILVA']);
        $first = $this->createCashMovement(CashMovementDirection::INFLOW, 40, ['manual_counterparty_name' => 'José da Silva']);
        $second = $this->createCashMovement(CashMovementDirection::INFLOW, 60, ['manual_counterparty_name' => 'José da Silva']);
        $reversed = $this->createCashMovement(CashMovementDirection::INFLOW, 40, ['reversed_at' => now()]);
        $foreign = $this->createCashMovement(CashMovementDirection::INFLOW, 60, ['company_id' => Company::factory()->create()->id]);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]), includeCompositions: true);
        $bundle = collect($response['bundles'])->firstWhere('kind', 'combination');
        $this->assertFalse($response['advanced_error']);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($bundle['items'], 'id'));
        $this->assertNotContains($reversed->id, array_column($bundle['items'], 'id'));
        $this->assertNotContains($foreign->id, array_column($bundle['items'], 'id'));
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'cash_movement', $bundle['items'], $this->user->id);
        $this->assertDatabaseCount('cash_movements', 4);
        $this->assertCount(2, $line->fresh()->cashMovements);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
    }

    public function test_advanced_compositions_support_three_items_and_expose_search_limits(): void
    {
        $this->supplier->update(['name' => 'José da Silva']);
        $first = $this->createPayableInstallmentForRollback();
        $first->update(['original_amount' => 20, 'due_amount' => 20, 'balance_amount' => 20]);
        foreach ([30, 50] as $index => $amount) {
            $copy = $first->replicate();
            $copy->fill(['sequence_number' => (string) ($index + 2), 'original_amount' => $amount, 'due_amount' => $amount, 'balance_amount' => $amount])->save();
        }
        $line = $this->importLine('DEBIT', '-100.00', 'advanced-triple');
        $line->update(['description' => 'PIX JOSE DA SILVA']);
        $service = app(GetBankReconciliationSuggestions::class);
        $response = $service->get($this->company->id, collect([$line]), includeCompositions: true);
        $this->assertFalse($response['advanced_error']);
        $this->assertCount(3, collect($response['bundles'])->firstWhere('kind', 'combination')['items']);
        config(['bank_reconciliation.suggestions.composition_candidate_limit' => 1]);
        $response = $service->get($this->company->id, collect([$line]), includeCompositions: true);
        $this->assertTrue($response['advanced_truncated']);
        $this->assertSame([], $response['bundles']);
    }

    #[DataProvider('reconciliationTypes')]
    public function test_advanced_partial_suggestions_explain_and_preserve_the_remaining_installment_balance(string $type, string $bankType, string $amount): void
    {
        ($type === 'receivable' ? $this->customer : $this->supplier)->update(['name' => 'José da Silva']);
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $line = $this->importLine($bankType, $type === 'receivable' ? '40.00' : '-40.00', 'advanced-partial');
        $line->update(['description' => 'PIX JOSE DA SILVA']);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]), includeCompositions: true);
        $this->assertFalse($response['advanced_error']);
        $bundle = collect($response['bundles'])->firstWhere('kind', 'partial');
        $this->assertNotNull($bundle);
        $this->assertSame($installment->id, $bundle['items'][0]['id']);
        $this->assertEquals(40, $bundle['items'][0]['suggested_amount']);
        $this->assertStringContainsString('60,00 em aberto', $bundle['reason']);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], $type, [['id' => $installment->id, 'amount' => $bundle['items'][0]['suggested_amount']]], $this->user->id);
        $this->assertEquals(60, $installment->fresh()->balance_amount);
    }

    public static function advancedAdjustments(): array
    {
        return [
            'recebimento com acréscimo' => ['receivable', 'CREDIT', '105.00', 500, ['interest_amount' => 3, 'fine_amount' => 2]],
            'pagamento com acréscimo' => ['payable', 'DEBIT', '-105.00', 500, ['interest_amount' => 3, 'fine_amount' => 2]],
            'recebimento com desconto' => ['receivable', 'CREDIT', '95.00', -500, ['discount_amount' => 5]],
            'pagamento com desconto' => ['payable', 'DEBIT', '-95.00', -500, ['discount_amount' => 5]],
        ];
    }

    #[DataProvider('advancedAdjustments')]
    public function test_advanced_adjustment_suggestions_require_explicit_charges_and_apply_them_once(string $type, string $bankType, string $amount, int $difference, array $charges): void
    {
        ($type === 'receivable' ? $this->customer : $this->supplier)->update(['name' => 'José da Silva']);
        $installment = $type === 'receivable' ? $this->createReceivableInstallmentForRollback() : $this->createPayableInstallmentForRollback();
        $line = $this->importLine($bankType, $amount, 'advanced-adjustment');
        $line->update(['description' => 'PIX JOSE DA SILVA']);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]), includeCompositions: true);
        $this->assertFalse($response['advanced_error']);
        $bundle = collect($response['bundles'])->firstWhere('kind', 'adjustment');
        $this->assertNotNull($bundle);
        $this->assertSame($difference, $bundle['items'][0]['adjustment_expected_cents']);
        $this->assertArrayNotHasKey('interest_amount', $bundle['items'][0]);
        $this->assertEquals(100, $installment->fresh()->balance_amount);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], $type, [[
            'id' => $installment->id, 'amount' => $bundle['items'][0]['suggested_amount'], ...$charges,
        ]], $this->user->id);
        $this->assertEquals(0, $installment->fresh()->balance_amount);
    }

    public function test_advanced_suggestions_match_multiple_bank_lines_to_one_existing_movement(): void
    {
        $line = $this->importLine('CREDIT', '40.00', 'advanced-aggregate');
        $line->update(['description' => 'PIX JOSE DA SILVA']);
        $other = $this->duplicatePendingLine($line, 60);
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['manual_counterparty_name' => 'José da Silva']);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line, $other]), includeCompositions: true);
        $this->assertFalse($response['advanced_error']);
        $bundle = collect($response['bundles'])->firstWhere('kind', 'aggregate');
        $this->assertSame($movement->id, $bundle['items'][0]['id']);
        $this->assertSame(10000, $bundle['total_cents']);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id, $other->id], 'cash_movement', $bundle['items'], $this->user->id);
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
        $this->assertSame('reconciled', $other->fresh()->reconciliation_status->value);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    public function test_business_days_holidays_and_bank_profiles_affect_suggestions_without_waiving_date_exceptions(): void
    {
        config(['bank_reconciliation.holidays' => ['2026-04-13']]);
        $line = $this->importLine('CREDIT', '100.00', 'advanced-business-days');
        $line->update(['transaction_date' => '2026-04-10']);
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['transaction_date' => '2026-04-14']);
        $service = app(SuggestBankStatementMatchesService::class);
        $suggestion = $service->suggestForLine($line)[0];
        $this->assertSame(4, $suggestion['assessment']['date_difference_days']);
        $this->assertSame(1, $suggestion['assessment']['business_date_difference_days']);
        $this->assertSame(12, $suggestion['assessment']['points']['date']);
        $this->assertTrue($suggestion['assessment']['requires_review']);
        $this->assertNull($this->resolveService->reconcileWithCashMovement($line, $movement->id));
        $movement->update(['transaction_date' => '2026-04-18']);
        $this->assertSame([], $service->suggestForLine($line));
        config(['bank_reconciliation.bank_profiles.237.movement_date_window_days' => 10]);
        $this->assertSame($movement->id, $service->suggestForLine($line)[0]['origin_id']);
    }

    public function test_composition_failures_do_not_discard_individual_recommendations(): void
    {
        Log::spy();
        $line = $this->importLine('CREDIT', '100.00', 'advanced-failure');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $this->mock(SuggestBankReconciliationCompositions::class, function (MockInterface $mock): void {
            $mock->shouldReceive('suggest')->once()->andThrow(new \RuntimeException('Composition unavailable'));
        });

        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]), includeCompositions: true);

        $this->assertTrue($response['advanced_error']);
        $this->assertSame([], $response['bundles']);
        $this->assertSame($movement->id, $response['records'][0]['id']);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_quality_snapshots_track_rejection_rank_and_reversal_without_overwriting_the_consulted_options(): void
    {
        $this->actingAs($this->user);
        $line = $this->importLine('CREDIT', '100.00', 'quality-snapshot');
        $get = app(GetBankReconciliationSuggestions::class);
        $get->get($this->company->id, collect([$line]));
        $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $selected = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $response = $get->get($this->company->id, collect([$line]));
        $evaluation = BankReconciliationEvaluation::query()->where('token', $response['evaluation_token'])->firstOrFail();
        $snapshot = $evaluation->recommendations;
        $quality = app(BankReconciliationQualityService::class);
        $quality->reject($this->company->id, collect([$line]), $evaluation->token, $this->user->id);
        $quality->reject($this->company->id, collect([$line]), $evaluation->token, $this->user->id);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $selected->id]], $this->user->id, evaluationToken: $evaluation->token);
        $decision = BankReconciliationDecision::query()->sole();
        $this->assertSame($evaluation->id, $decision->evaluation_id);
        $this->assertSame(2, $decision->individual_rank);
        $this->assertSame($snapshot, $evaluation->fresh()->recommendations);
        $metrics = app(BankReconciliationQualityReport::class)->summary($this->company->id);
        $this->assertSame(2, $metrics['attempts']);
        $this->assertSame(1, $metrics['evaluated_lines']);
        $this->assertSame(100.0, $metrics['coverage_percent']);
        $this->assertSame(0.0, $metrics['top1_percent']);
        $this->assertSame(100.0, $metrics['top3_percent']);
        $this->assertSame(1, $metrics['explicit_rejections']);
        $this->assertNotNull($metrics['average_duration_ms']);
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Correspondência incorreta.'));
        $metrics = app(BankReconciliationQualityReport::class)->summary($this->company->id);
        $this->assertSame(0.0, $metrics['top3_percent']);
        $this->assertSame(100.0, $metrics['reversal_percent']);
        $this->assertNotNull($decision->fresh()->reversed_at);
    }

    public function test_quality_does_not_attribute_a_foreign_stale_or_different_user_consultation(): void
    {
        $this->actingAs($this->user);
        $line = $this->importLine('CREDIT', '100.00', 'quality-context');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));
        $quality = app(BankReconciliationQualityService::class);
        foreach ([[$this->company->id, User::factory()->create()->id], [Company::factory()->create()->id, $this->user->id]] as [$companyId, $userId]) {
            try {
                $quality->reject($companyId, collect([$line]), $response['evaluation_token'], $userId);
                $this->fail('A consultation from another user or company cannot receive feedback.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('suggestions', $exception->errors());
            }
        }
        $line->update(['description' => 'Dados alterados depois da consulta']);
        try {
            $quality->reject($this->company->id, collect([$line]), $response['evaluation_token'], $this->user->id);
            $this->fail('Changed bank data must invalidate the previous consultation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('suggestions', $exception->errors());
        }
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $movement->id]], $this->user->id, evaluationToken: $response['evaluation_token']);
        $this->assertNull(BankReconciliationDecision::query()->sole()->evaluation_id);
        $this->assertNull(BankReconciliationEvaluation::query()->sole()->rejected_at);
    }

    public function test_quality_counts_a_choice_outside_the_snapshot_and_never_invents_rates_without_samples(): void
    {
        $this->actingAs($this->user);
        $report = app(BankReconciliationQualityReport::class);
        $this->assertNull($report->summary($this->company->id)['top1_percent']);
        $this->assertNull($report->summary($this->company->id)['coverage_percent']);
        $line = $this->importLine('CREDIT', '100.00', 'quality-outside');
        $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $later = $this->createCashMovement(CashMovementDirection::INFLOW, 200);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));
        $later->update(['amount' => 100]);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $later->id]], $this->user->id, evaluationToken: $response['evaluation_token']);
        $this->assertSame(1, $report->summary($this->company->id)['outside_suggestions']);
        $this->assertSame(0.0, $report->summary($this->company->id)['top3_percent']);
        $foreign = BankReconciliationDecision::query()->sole()->replicate();
        $foreign->fill(['company_id' => Company::factory()->create()->id, 'financial_account_id' => null, 'import_id' => null, 'line_id' => null, 'evaluation_id' => null, 'group_id' => null])->save();
        $this->assertSame(1, $report->summary($this->company->id)['confirmed_decisions']);
    }

    public function test_quality_feedback_is_rolled_back_with_the_financial_transaction(): void
    {
        $this->actingAs($this->user);
        $line = $this->importLine('CREDIT', '100.00', 'quality-rollback');
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));
        try {
            DB::transaction(function () use ($line, $movement, $response): void {
                app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $movement->id]], $this->user->id, evaluationToken: $response['evaluation_token']);
                throw new \RuntimeException('Abort outer transaction');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Abort outer transaction', $exception->getMessage());
        }
        $this->assertDatabaseCount('bank_reconciliation_decisions', 0);
        $this->assertDatabaseCount('bank_reconciliation_evaluations', 1);
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
    }

    public function test_history_requires_distinct_confirmed_lines_and_is_revoked_after_a_reversal(): void
    {
        $lines = $this->confirmHistoricalAlias(3);
        $line = $this->historicalAliasLine();
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['counterparty_partner_id' => $this->customer->id]);
        $scorer = app(BankStatementMatchScorer::class);
        $assessment = $scorer->assess($line, $movement);
        $this->assertSame(10, $assessment['points']['history']);
        $this->assertSame('medium', $assessment['confidence']);
        $this->assertSame([], $assessment['conflicts']);
        $this->assertSame(100.0, app(BankReconciliationQualityReport::class)->summary($this->company->id)['top1_percent']);
        $this->assertNotNull($this->resolveService->reverseReconciliation($lines[0]->fresh(), $this->user->id, 'Escolha revista pelo operador.'));
        $this->assertSame(0, $scorer->assess($line, $movement)['points']['history']);
        $this->assertSame(66.7, app(BankReconciliationQualityReport::class)->summary($this->company->id)['top1_percent']);
        $this->assertDatabaseCount('bank_reconciliation_decisions', 3);
    }

    public function test_history_does_not_generalize_conflicting_choices_or_override_a_tax_document_conflict(): void
    {
        $this->confirmHistoricalAlias(3);
        $line = $this->historicalAliasLine();
        $this->customer->update(['document_number' => '52998224725']);
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['counterparty_partner_id' => $this->customer->id]);
        $line->update(['description' => 'PIX 111.444.777-35']);
        $assessment = app(BankStatementMatchScorer::class)->assess($line, $movement);
        $this->assertSame(0, $assessment['points']['history']);
        $this->assertContains('tax_document_conflict', $assessment['conflicts']);
        $line->update(['description' => 'PIX RECEBIDO']);
        $other = Partner::create(['name' => 'Maria Pereira', 'document_type' => 'CPF', 'document_number' => '11144477735', 'created_by' => $this->user->id]);
        $alternative = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['counterparty_partner_id' => $other->id]);
        app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $alternative->id]], $this->user->id);
        $next = $this->historicalAliasLine();
        $this->assertSame(0, app(BankStatementMatchScorer::class)->assess($next, $movement)['points']['history']);
    }

    public function test_history_is_scoped_by_company_and_account_and_can_be_disabled(): void
    {
        $this->confirmHistoricalAlias(3);
        $line = $this->historicalAliasLine();
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['counterparty_partner_id' => $this->customer->id]);
        $scorer = app(BankStatementMatchScorer::class);
        $this->assertSame(10, $scorer->assess($line, $movement)['points']['history']);
        $otherAccount = $this->financialAccount->replicate();
        $otherAccount->name = 'Outra conta';
        $otherAccount->save();
        $line->financial_account_id = $otherAccount->id;
        $this->assertSame(0, $scorer->assess($line, $movement)['points']['history']);
        $line->financial_account_id = $this->financialAccount->id;
        $line->company_id = Company::factory()->create()->id;
        $this->assertSame(0, $scorer->assess($line, $movement)['points']['history']);
        $line->company_id = $this->company->id;
        config(['bank_reconciliation.history.enabled' => false]);
        $this->assertSame(0, $scorer->assess($line, $movement)['points']['history']);
    }

    public function test_quality_report_and_reviewed_dataset_are_available_in_the_import_list(): void
    {
        $this->user->companies()->attach($this->company, ['role' => 'member', 'is_active' => true]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
        $this->user->companyAccesses()->create([
            'company_id' => $this->company->id, 'permissions' => ['cash_movements.access'],
            'panels' => ['admin' => true], 'navigation' => [],
        ]);
        Livewire::test(ListBankStatementImports::class)->mountAction('reconciliation_quality')
            ->assertMountedActionModalSee('Cobertura das linhas consultadas')
            ->assertMountedActionModalSee('Ainda não há decisões registradas')
            ->callAction('export_reconciliation_reviews')
            ->assertFileDownloaded('conciliacoes-revisadas.json');
    }

    private function historicalAliasLine(): BankStatementLine
    {
        $line = $this->importLine('CREDIT', '100.00', 'quality-alias-'.Str::uuid());
        $line->update(['description' => 'PIX RECEBIDO', 'metadata' => array_merge($line->metadata, [
            'raw' => array_merge(data_get($line->metadata, 'raw', []), ['name' => 'ACME LIQUIDACOES']),
        ])]);

        return $line;
    }

    private function confirmHistoricalAlias(int $count): array
    {
        $this->actingAs($this->user);
        $this->customer->update(['name' => 'José da Silva']);
        $lines = [];
        for ($index = 0; $index < $count; $index++) {
            $line = $this->historicalAliasLine();
            $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['counterparty_partner_id' => $this->customer->id]);
            $response = app(GetBankReconciliationSuggestions::class)->get($this->company->id, collect([$line]));
            app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $movement->id]], $this->user->id, evaluationToken: $response['evaluation_token']);
            $lines[] = $line;
        }

        return $lines;
    }

    public static function nameOnlyTransactionIdentities(): array
    {
        return ['com FITID' => ['NAME-ONLY'], 'sem FITID' => ['']];
    }

    #[DataProvider('nameOnlyTransactionIdentities')]
    public function test_reimport_updates_a_name_only_change_and_refreshes_pending_suggestions_without_changing_identity(string $fitid): void
    {
        $first = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['manual_counterparty_name' => 'José da Silva']);
        $second = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['manual_counterparty_name' => 'Maria Pereira']);
        $original = $this->buildNamedOfx('JOSE DA SILVA', $fitid);
        $import = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $original, 'nome-original.ofx', $this->user->id);
        $this->assertNotNull($import, $this->importService->getMessageUser());
        $line = $import->lines()->sole();
        $this->assertSame($first->id, $line->suggestions()[0]['origin_id']);
        $identity = [$line->id, $line->external_id, $line->transaction_key, $line->source_payload_hash];

        $corrected = $this->buildNamedOfx('MARIA PEREIRA', $fitid);
        $reimport = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $corrected, 'nome-corrigido.ofx', $this->user->id);
        $this->assertNotNull($reimport, $this->importService->getMessageUser());
        $updated = $reimport->lines()->sole();
        $this->assertSame($identity, [$updated->id, $updated->external_id, $updated->transaction_key, $updated->source_payload_hash]);
        $this->assertSame('MARIA PEREIRA', data_get($updated->metadata, 'raw.name'));
        $this->assertSame('PIX RECEBIDO', $updated->description);
        $this->assertSame('pending', $updated->reconciliation_status->value);
        $this->assertSame($second->id, $updated->suggestions()[0]['origin_id']);
        $this->assertSame(1, $reimport->runs()->latest('id')->first()->summary['updated']);
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
        $this->assertNull($this->importService->importFromString($this->company->id, $this->financialAccount->id, $corrected, 'arquivo-renomeado.ofx', $this->user->id));
        $this->assertStringContainsString('já foi processado', $this->importService->getMessageUser());
    }

    public static function reconciledNameOnlyFlows(): array
    {
        return ['vínculo individual' => [false], 'conciliação em grupo' => [true]];
    }

    #[DataProvider('reconciledNameOnlyFlows')]
    public function test_reimport_name_only_changes_require_review_and_preserve_financial_links_and_decision_history(bool $group): void
    {
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100, ['manual_counterparty_name' => 'José da Silva']);
        $import = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $this->buildNamedOfx('JOSE DA SILVA'), 'original.ofx', $this->user->id);
        $line = $import->lines()->sole();
        if ($group) {
            app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'cash_movement', [['id' => $movement->id]], $this->user->id);
        } else {
            $this->assertNotNull($this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id));
        }
        $line->refresh();
        $links = [$line->cash_movement_id, $line->bank_reconciliation_group_id, $line->reconciled_at->toDateTimeString()];
        $decision = BankReconciliationDecision::query()->sole()->getRawOriginal();
        $movementData = $movement->fresh()->getRawOriginal();
        // Older records may rely on metadata.line_hash instead of source_payload_hash.
        $line->update(['source_payload_hash' => null]);

        $reimport = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $this->buildNamedOfx('MARIA PEREIRA'), 'corrigido.ofx', $this->user->id);
        $this->assertNotNull($reimport, $this->importService->getMessageUser());
        $updated = $reimport->lines()->sole();
        $this->assertSame($line->id, $updated->id);
        $this->assertSame('needs_review', $updated->reconciliation_status->value);
        $this->assertSame('MARIA PEREIRA', data_get($updated->metadata, 'raw.name'));
        $this->assertSame($links, [$updated->cash_movement_id, $updated->bank_reconciliation_group_id, $updated->reconciled_at->toDateTimeString()]);
        $this->assertSame($movementData, $movement->fresh()->getRawOriginal());
        $this->assertSame($decision, BankReconciliationDecision::query()->sole()->getRawOriginal());
        $this->assertSame(1, $reimport->runs()->latest('id')->first()->summary['needs_review']);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertSame($group ? 1 : 0, DB::table('bank_statement_allocations')->count());
    }

    public static function unchangedLegacyNameCases(): array
    {
        return ['hash existente' => [false, false], 'hash legado' => [true, false], 'nome ausente no legado' => [true, true]];
    }

    #[DataProvider('unchangedLegacyNameCases')]
    public function test_reimport_preserves_unchanged_names_in_current_and_legacy_reconciled_records(bool $legacyHash, bool $withoutName): void
    {
        $ofx = $this->buildNamedOfx($withoutName ? null : 'JOSE DA SILVA');
        $import = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $ofx, 'original.ofx', $this->user->id);
        $line = $import->lines()->sole();
        $movement = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $this->assertNotNull($this->resolveService->reconcileWithCashMovement($line, $movement->id, $this->user->id));
        $line->refresh();
        if ($legacyHash) {
            $line->update(['source_payload_hash' => null]);
        }
        if ($withoutName) {
            $metadata = $line->metadata;
            $metadata['raw']['name'] = '';
            $line->update(['metadata' => $metadata]);
        }

        $reimport = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $ofx."\n", 'reimportado.ofx', $this->user->id);
        $this->assertNotNull($reimport, $this->importService->getMessageUser());
        $updated = $reimport->lines()->sole();
        $this->assertSame('reconciled', $updated->reconciliation_status->value);
        $this->assertNull($updated->needs_review_at);
        $this->assertSame($line->id, $updated->id);
        $this->assertSame($movement->id, $updated->cash_movement_id);
        $this->assertSame(1, $reimport->runs()->latest('id')->first()->summary['preserved']);
        $this->assertSame(0, $reimport->runs()->latest('id')->first()->summary['needs_review']);
    }

    public static function addedAndRemovedNames(): array
    {
        return ['nome acrescentado' => [null, 'MARIA PEREIRA'], 'nome removido' => ['JOSE DA SILVA', null]];
    }

    #[DataProvider('addedAndRemovedNames')]
    public function test_reimport_detects_added_and_removed_names(?string $originalName, ?string $newName): void
    {
        $import = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $this->buildNamedOfx($originalName), 'original.ofx', $this->user->id);
        $id = $import->lines()->sole()->id;
        $reimport = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $this->buildNamedOfx($newName), 'atualizado.ofx', $this->user->id);
        $this->assertNotNull($reimport, $this->importService->getMessageUser());
        $this->assertSame($id, $reimport->lines()->sole()->id);
        $this->assertSame($newName, data_get($reimport->lines()->sole()->metadata, 'raw.name'));
        $this->assertSame(1, $reimport->runs()->latest('id')->first()->summary['updated']);
    }

    public function test_reimport_name_only_changes_on_an_ignored_line_request_review_without_creating_movements(): void
    {
        $import = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $this->buildNamedOfx('JOSE DA SILVA'), 'original.ofx', $this->user->id);
        $line = $import->lines()->sole();
        $this->assertNotNull($this->resolveService->ignore($line, $this->user->id, 'Lançamento desconsiderado após conferência.'));
        $reimport = $this->importService->importFromString($this->company->id, $this->financialAccount->id, $this->buildNamedOfx('MARIA PEREIRA'), 'atualizado.ofx', $this->user->id);
        $this->assertNotNull($reimport, $this->importService->getMessageUser());
        $this->assertSame('needs_review', $line->fresh()->reconciliation_status->value);
        $this->assertSame('MARIA PEREIRA', data_get($line->fresh()->metadata, 'raw.name'));
        $this->assertDatabaseCount('cash_movements', 0);
    }

    #[DataProvider('reconciledNameOnlyFlows')]
    public function test_unlink_only_preserves_created_receipts_and_relinking_does_not_create_or_delete_a_payment(bool $group): void
    {
        $installment = $this->createReceivableInstallmentForRollback();
        $line = $this->importLine('CREDIT', '100.00', 'KEEP-CREATED');
        if ($group) {
            app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'receivable', [['id' => $installment->id, 'amount' => 100]], $this->user->id);
        } else {
            $this->assertNotNull($this->resolveService->reconcileWithReceivableInstallment($line, $installment->id, [], $this->user->id));
        }
        $payment = AccountReceivableInstallmentPayment::sole();
        $movement = CashMovement::sole();
        $before = $movement->getRawOriginal();

        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Apenas o vínculo estava errado.', false), $this->resolveService->getMessageUser());
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
        $this->assertSame($before, $movement->fresh()->getRawOriginal());
        $this->assertSame(0.0, $installment->fresh()->balance_amount);
        $this->assertDatabaseHas('account_receivable_installment_payments', ['id' => $payment->id]);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertDatabaseCount('bank_statement_allocations', 0);

        $this->assertNotNull($this->resolveService->reconcileWithCashMovement($line->fresh(), $movement->id, $this->user->id));
        $this->assertDatabaseCount('account_receivable_installment_payments', 1);
        // The same movement is now pre-existing to this new decision, even though its origin is bank_statement.
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Corrigir novamente o vínculo.', true));
        $this->assertDatabaseHas('account_receivable_installment_payments', ['id' => $payment->id]);
        $this->assertDatabaseCount('cash_movements', 1);
    }

    #[DataProvider('reconciledNameOnlyFlows')]
    public function test_removing_a_receipt_created_by_reconciliation_never_posts_a_reversal_in_the_current_month(bool $group): void
    {
        $installment = $this->createReceivableInstallmentForRollback();
        $line = $this->importLine('CREDIT', '100.00', 'DELETE-CREATED');
        if ($group) {
            app(ReconcileBankStatementGroupService::class)->reconcile($this->company->id, [$line->id], 'receivable', [['id' => $installment->id, 'amount' => 100]], $this->user->id);
        } else {
            $this->assertNotNull($this->resolveService->reconcileWithReceivableInstallment($line, $installment->id, [], $this->user->id));
        }
        $this->travelTo(now()->parse('2026-05-11'));
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Baixa criada incorretamente.', true), $this->resolveService->getMessageUser());
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
        $this->assertSame('pending', $line->fresh()->reconciliation_status->value);
        $this->travelBack();
    }

    public function test_unlink_only_preserves_a_manual_movement_created_by_the_import(): void
    {
        $line = $this->importLine('CREDIT', '100.00', 'KEEP-MANUAL');
        $resolved = $this->resolveService->createManualMovement($line, ['financial_category_id' => $this->cashCategory->id], $this->user->id);
        $movement = CashMovement::findOrFail($resolved->cash_movement_id);
        $this->assertNotNull($this->resolveService->reverseReconciliation($resolved, $this->user->id, 'Preservar o movimento.', false));
        $this->assertDatabaseHas('cash_movements', ['id' => $movement->id]);
        $this->assertNull($movement->fresh()->reversed_at);
    }

    public function test_legacy_original_and_reversal_can_be_deleted_together_from_the_reversal_record(): void
    {
        $installment = $this->createReceivableInstallmentForRollback();
        $line = $this->importLine('CREDIT', '100.00', 'LEGACY-PAIR');
        $resolved = $this->resolveService->reconcileWithReceivableInstallment($line, $installment->id, [], $this->user->id);
        $original = CashMovement::findOrFail($resolved->cash_movement_id);
        $payment = AccountReceivableInstallmentPayment::sole();
        // Reproduce the old path: deleting a reconciled receipt left its original and a reversal.
        $receivables = app(AccountReceivableService::class);
        $this->assertTrue($receivables->deleteInstallmentPayment($payment));
        $reversal = $original->reversals()->sole();
        $cash = app(CashMovementService::class);
        $this->assertFalse($cash->deleteSafely($reversal, $this->user->id));
        $this->assertDatabaseCount('cash_movements', 2);

        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Desvincular baixa legada já removida.', false));
        $this->assertTrue($cash->deleteSafely($reversal, $this->user->id), $cash->getMessageUser());
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
        $this->assertDatabaseHas('audit_entries', ['auditable_type' => CashMovement::class, 'auditable_id' => $original->id, 'event' => 'financial_record.deleted']);
        $this->assertDatabaseHas('audit_entries', ['auditable_type' => CashMovement::class, 'auditable_id' => $reversal->id, 'event' => 'financial_record.deleted']);
    }

    public function test_actual_receipt_return_uses_selected_date_reopens_balance_and_preserves_reconciliation(): void
    {
        $installment = $this->createReceivableInstallmentForRollback();
        $line = $this->importLine('CREDIT', '100.00', 'ACTUAL-RETURN');
        $resolved = $this->resolveService->reconcileWithReceivableInstallment($line, $installment->id, [], $this->user->id);
        $movement = CashMovement::findOrFail($resolved->cash_movement_id);
        $cash = app(CashMovementService::class);
        $reversal = $cash->reverseMovement($movement, '2026-05-05', 'Devolução efetiva ao cliente.', $this->user->id);
        $this->assertNotNull($reversal, $cash->getMessageUser());
        $this->assertSame('2026-05-05', $reversal->transaction_date->toDateString());
        $this->assertSame(CashMovementDirection::OUTFLOW, $reversal->direction);
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
        $this->assertSame($movement->id, $line->fresh()->cash_movement_id);
        $this->assertNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Não remover uma devolução posterior junto com a conciliação.', true));
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertNull($cash->reverseMovement($movement, '2026-05-06', 'Não duplicar a devolução.', $this->user->id));
        $this->assertDatabaseCount('cash_movements', 2);
        $returnLine = $this->importLine('DEBIT', '-100.00', 'RETURN-BANK-LINE');
        $returnLine->update(['transaction_date' => '2026-05-05']);
        $this->assertTrue(app(BankStatementCandidateEligibilityService::class)->movementsForLine($returnLine)->whereKey($reversal->id)->exists());
        $this->assertNotNull($this->resolveService->reconcileWithCashMovement($returnLine, $reversal->id, $this->user->id), $this->resolveService->getMessageUser());
        $this->assertNotNull($this->resolveService->reverseReconciliation($returnLine->fresh(), $this->user->id, 'Corrigir somente o vínculo da devolução.', false));
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Corrigir o vínculo do recebimento original.', false));
        $this->assertNotNull($this->resolveService->reconcileWithCashMovement($line->fresh(), $movement->id, $this->user->id), $this->resolveService->getMessageUser());
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
        $this->assertDatabaseCount('cash_movements', 2);
    }

    public function test_actual_payable_return_reopens_the_installment_and_does_not_unlink_the_original_payment(): void
    {
        $installment = $this->createPayableInstallmentForRollback();
        $line = $this->importLine('DEBIT', '-100.00', 'PAYABLE-RETURN');
        $resolved = $this->resolveService->reconcileWithPayableInstallment($line, $installment->id, [], $this->user->id);
        $movement = CashMovement::findOrFail($resolved->cash_movement_id);
        $cash = app(CashMovementService::class);
        $reversal = $cash->reverseMovement($movement, '2026-05-05', 'Valor devolvido pelo fornecedor.', $this->user->id);
        $this->assertNotNull($reversal, $cash->getMessageUser());
        $this->assertSame(CashMovementDirection::INFLOW, $reversal->direction);
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
        $this->assertSame(100.0, (float) AccountPayableInstallmentPayment::sole()->returned_amount);
        $this->assertDatabaseCount('cash_movements', 2);
    }

    public function test_deletion_is_blocked_if_only_the_reversal_is_still_reconciled(): void
    {
        $original = $this->createCashMovement(CashMovementDirection::INFLOW, 100);
        $reversal = $this->createCashMovement(CashMovementDirection::OUTFLOW, 100, ['reversal_of_id' => $original->id, 'origin_type' => null]);
        $line = $this->importLine('DEBIT', '-100.00', 'LINKED-REVERSAL');
        $line->update(['cash_movement_id' => $reversal->id, 'reconciliation_status' => 'reconciled']);
        $cash = app(CashMovementService::class);
        $this->assertFalse($cash->deleteSafely($original, $this->user->id));
        $this->assertDatabaseCount('cash_movements', 2);
        $this->assertSame($reversal->id, $line->fresh()->cash_movement_id);
    }

    public function test_failed_receipt_correction_restores_the_bank_link_without_creating_a_reversal(): void
    {
        $installment = $this->createReceivableInstallmentForRollback();
        $line = $this->importLine('CREDIT', '100.00', 'BLOCKED-CORRECTION');
        $this->assertNotNull($this->resolveService->reconcileWithReceivableInstallment($line, $installment->id, [], $this->user->id));
        AccountReceivableInstallmentPayment::sole()->update(['bank_confirmed_at' => now()]);
        $this->assertNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Não pode remover confirmação bancária.', true));
        $this->assertSame('reconciled', $line->fresh()->reconciliation_status->value);
        $this->assertNotNull($line->fresh()->cash_movement_id);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->assertSame(0.0, $installment->fresh()->balance_amount);
    }

    public function test_correcting_an_invoice_receipt_removes_the_mistake_without_reversing_or_removing_the_invoice_link(): void
    {
        $installment = $this->createReceivableInstallmentForRollback();
        app(InvoiceFinancialLinkService::class)->recordGenerated($installment->accountReceivable, $this->user->id);
        $link = $installment->accountReceivable->invoiceLinks()->sole();
        $line = $this->importLine('CREDIT', '100.00', 'INVOICE-CORRECTION');
        $this->assertNotNull($this->resolveService->reconcileWithReceivableInstallment($line, $installment->id, [], $this->user->id));
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Recebimento de fatura lançado incorretamente.', true), $this->resolveService->getMessageUser());
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
        $this->assertNotNull($link->fresh());
        $this->assertSame([], app(InvoiceReceiptReversalService::class)->blockers($installment->accountReceivable->fresh()));
    }

    public function test_an_old_invoice_correction_pair_can_be_removed_when_the_receipt_was_preserved_as_returned(): void
    {
        $installment = $this->createReceivableInstallmentForRollback();
        app(InvoiceFinancialLinkService::class)->recordGenerated($installment->accountReceivable, $this->user->id);
        $line = $this->importLine('CREDIT', '100.00', 'OLD-INVOICE-PAIR');
        $this->assertNotNull($this->resolveService->reconcileWithReceivableInstallment($line, $installment->id, [], $this->user->id));
        $payment = AccountReceivableInstallmentPayment::sole();
        app(InvoiceReceiptReversalService::class)->reverseManual($payment, $this->user->id);
        $this->assertNotNull($this->resolveService->reverseReconciliation($line->fresh(), $this->user->id, 'Desvincular correção antiga.', false));
        $cash = app(CashMovementService::class);
        $this->assertTrue($cash->deleteSafely(CashMovement::whereNotNull('reversal_of_id')->sole(), $this->user->id), $cash->getMessageUser());
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseCount('account_receivable_installment_payments', 0);
        $this->assertSame(100.0, $installment->fresh()->balance_amount);
    }

    private function buildNamedOfx(?string $name, string $fitid = 'NAME-ONLY'): string
    {
        $ofx = $this->buildOfx('237', [[
            'type' => 'CREDIT', 'date' => '20260411', 'amount' => '100.00', 'fitid' => $fitid, 'memo' => 'PIX RECEBIDO',
        ]]);

        return $name === null ? $ofx : str_replace('<MEMO>', '<NAME>'.htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</NAME>'."\n".'<MEMO>', $ofx);
    }

    private function importLine(string $type, string $amount, string $fitid): BankStatementLine
    {
        $import = $this->importService->importFromString(
            $this->company->id,
            $this->financialAccount->id,
            $this->buildOfx('237', [[
                'type' => $type,
                'date' => '20260411',
                'amount' => $amount,
                'fitid' => $fitid,
                'memo' => 'Lançamento de teste',
            ]]),
            "{$fitid}.ofx",
            $this->user->id,
        );

        return $import?->lines()->where('external_id', $fitid)->sole() ?? throw new \RuntimeException('Não foi possível importar a linha de teste.');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createCashMovement(CashMovementDirection $direction, float $amount, array $attributes = []): CashMovement
    {
        return CashMovement::create([
            'company_id' => $this->company->id,
            'financial_account_id' => $this->financialAccount->id,
            'financial_category_id' => $this->cashCategory->id,
            'direction' => $direction->value,
            'transaction_date' => '2026-04-11',
            'amount' => $amount,
            'description' => 'Movimento de teste',
            'origin_type' => 'manual',
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<int, array<string, string>>  $transactions
     */
    private function buildOfx(string $bankId, array $transactions): string
    {
        $body = collect($transactions)->map(function (array $transaction): string {
            return <<<OFX
<STMTTRN>
<TRNTYPE>{$transaction['type']}
<DTPOSTED>{$transaction['date']}120000[-3:BRT]
<TRNAMT>{$transaction['amount']}
<FITID>{$transaction['fitid']}
<MEMO>{$transaction['memo']}
</STMTTRN>
OFX;
        })->implode("\n");

        return <<<OFX
OFXHEADER:100
DATA:OFXSGML
VERSION:102
SECURITY:NONE
ENCODING:USASCII
CHARSET:1252
COMPRESSION:NONE
OLDFILEUID:NONE
NEWFILEUID:NONE

<OFX>
<BANKMSGSRSV1>
<STMTTRNRS>
<STMTRS>
<CURDEF>BRL
<BANKACCTFROM>
<BANKID>{$bankId}
<BRANCHID>1234
<ACCTID>12345-6
<ACCTTYPE>CHECKING
</BANKACCTFROM>
<BANKTRANLIST>
<DTSTART>20260401000000[-3:BRT]
<DTEND>20260430000000[-3:BRT]
{$body}
</BANKTRANLIST>
<LEDGERBAL>
<BALAMT>1200.00
<DTASOF>20260430000000[-3:BRT]
</LEDGERBAL>
</STMTRS>
</STMTTRNRS>
</BANKMSGSRSV1>
</OFX>
OFX;
    }
}
