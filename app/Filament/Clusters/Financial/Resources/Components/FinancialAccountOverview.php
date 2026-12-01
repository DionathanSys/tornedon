<?php

namespace App\Filament\Clusters\Financial\Resources\Components;

use App\Filament\Clusters\Financial\Resources\FiscalDocuments\FiscalDocumentResource;
use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Support\Financial\FinancialAccountSummaryData;
use App\Support\Financial\Money;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

final class FinancialAccountOverview
{
    public static function configure(Schema $schema, FinancialAccountSummaryData $summary): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'sm' => 2, 'lg' => 4])->columnSpanFull()->schema([
                self::indicator('Valor atualizado', $summary->updatedAmount, "{$summary->installmentsCount} parcela(s)"),
                self::indicator('Valor liquidado', $summary->settledAmount, number_format($summary->settlementPercentage, 1, ',', '.').'% liquidado', 'success'),
                self::indicator('Saldo em aberto', $summary->outstandingAmount, "{$summary->openInstallmentsCount} parcela(s) aberta(s)", 'warning'),
                self::indicator('Saldo vencido', $summary->overdueAmount, "{$summary->overdueInstallmentsCount} parcela(s) vencida(s)", $summary->overdueAmount > 0 ? 'danger' : 'gray'),
            ]),
            View::make('filament.financial.account-progress')->viewData(['summary' => $summary])->columnSpanFull(),
            Section::make('Dados da obrigação')->compact()->columns(['default' => 1, 'sm' => 2, 'lg' => 3])->columnSpanFull()->schema([
                TextEntry::make('counterparty_label')->label(fn ($record) => $record instanceof AccountPayable ? 'Fornecedor' : 'Cliente')
                    ->helperText(fn (AccountPayable|AccountReceivable $record) => ($record instanceof AccountPayable ? $record->supplier : $record->customer)?->document_number),
                TextEntry::make('document_number')->label('Documento')->placeholder('Não informado'),
                TextEntry::make('consideration')->label('Consideração financeira')->badge()
                    ->state($summary->ignoredInstallmentsCount === 0 ? 'Considerada' : ($summary->ignoredInstallmentsCount === $summary->installmentsCount ? 'Desconsiderada' : 'Parcialmente desconsiderada'))
                    ->color($summary->ignoredInstallmentsCount > 0 ? 'warning' : 'gray')
                    ->helperText($summary->ignoredInstallmentsCount > 0 ? 'Saldo considerado nos indicadores: R$ '.number_format($summary->consideredOutstandingAmount / 100, 2, ',', '.').'. O saldo real é preservado.' : null),
                TextEntry::make('description')->label('Descrição')->placeholder('Não informada')->columnSpanFull(),
                TextEntry::make('fiscalDocument.document_number')->label('Documento fiscal de origem')->placeholder('Não informado')
                    ->url(fn (AccountPayable|AccountReceivable $record) => $record instanceof AccountPayable && $record->fiscalDocument
                        && (int) $record->fiscalDocument->company_id === (int) $record->company_id && FiscalDocumentResource::canEdit($record->fiscalDocument)
                        ? FiscalDocumentResource::getUrl('edit', ['record' => $record->fiscalDocument]) : null)
                    ->visible(fn (AccountPayable|AccountReceivable $record) => $record instanceof AccountPayable && $record->fiscal_document_id !== null),
            ]),
            Section::make('Vencimentos')->compact()->columnSpanFull()->columns(2)
                ->visible($summary->outstandingAmount > 0)->schema([
                    TextEntry::make('oldest_overdue')->label('Vencimento mais antigo em atraso')
                        ->state($summary->oldestOverdueDate)->date('d/m/Y')->color('danger')
                        ->helperText("{$summary->overdueInstallmentsCount} parcela(s) vencida(s)")->visible($summary->overdueInstallmentsCount > 0),
                    TextEntry::make('next_due')->label('Próximo vencimento (hoje ou futuro)')
                        ->state($summary->nextDueDate)->date('d/m/Y')->placeholder('Sem vencimento futuro'),
                ]),
        ]);
    }

    private static function indicator(string $label, int $amount, string $description, string $color = 'gray'): Section
    {
        return Section::make()->compact()->schema([
            TextEntry::make(str($label)->slug()->toString())->label($label)->state(Money::decimal($amount))
                ->money('BRL')->size('lg')->weight('bold')->color($color)->helperText($description),
        ]);
    }
}
