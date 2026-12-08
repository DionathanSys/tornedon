<?php

namespace Tests\Unit;

use App\Models\AuditEntry;
use App\Support\Audit\FinancialHistoryPresentation;
use Tests\TestCase;

class FinancialHistoryPresentationTest extends TestCase
{
    public function test_changes_format_financial_values_and_preserve_false_and_zero(): void
    {
        $entry = new AuditEntry(['diff' => [
            'amount' => ['before' => 0, 'after' => 350],
            'paid' => ['before' => false, 'after' => true],
            'transaction_date' => ['before' => null, 'after' => '2026-11-06T03:00:00.000000Z'],
            'direction' => ['before' => 'inflow', 'after' => 'outflow'],
        ]]);

        $changes = array_column(FinancialHistoryPresentation::changes($entry), null, 'field');

        $this->assertSame('Valor', $changes['amount']['label']);
        $this->assertSame('R$ 0,00', $changes['amount']['before']);
        $this->assertSame('R$ 350,00', $changes['amount']['after']);
        $this->assertSame('Não', $changes['paid']['before']);
        $this->assertSame('Sim', $changes['paid']['after']);
        $this->assertSame('Não informado', $changes['transaction_date']['before']);
        $this->assertSame('06/11/2026', $changes['transaction_date']['after']);
        $this->assertSame('Saída', $changes['direction']['after']);
    }

    public function test_legacy_snapshots_render_comparison_and_escape_record_content(): void
    {
        $entry = new AuditEntry([
            'summary' => 'Registro atualizado',
            'before' => ['amount' => 350, 'description' => 'Original'],
            'after' => ['amount' => 350, 'description' => '<script>alert(1)</script>'],
        ]);

        $changes = FinancialHistoryPresentation::changes($entry);
        $this->assertCount(1, $changes);
        $this->assertSame('Descrição', $changes[0]['label']);

        $html = view('filament.financial.record-history', ['entries' => collect([$entry])])->render();

        $this->assertStringContainsString('Antes', $html);
        $this->assertStringContainsString('Depois', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }
}
