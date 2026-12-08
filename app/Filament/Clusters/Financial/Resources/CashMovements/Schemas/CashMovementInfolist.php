<?php

namespace App\Filament\Clusters\Financial\Resources\CashMovements\Schemas;

use App\Filament\Clusters\Financial\Resources\CashMovements\Support\MovementHistory;
use App\Filament\Clusters\Financial\Resources\CashMovements\Support\MovementHistoryExport;
use App\Filament\Clusters\Financial\Resources\Components\FinancialRecordAudit;
use App\Models\CashMovement;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Js;

final class CashMovementInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Detalhes do movimento')->columns(3)->columnSpanFull()->schema([
                TextEntry::make('id')->label('Movimento')->formatStateUsing(fn ($state) => '#'.$state),
                TextEntry::make('direction')->label('Tipo')->badge()
                    ->formatStateUsing(fn ($state) => $state?->description())->color(fn ($state) => $state?->color()),
                TextEntry::make('reconciliation_status')->label('Conciliação')->badge()
                    ->state(fn (CashMovement $record) => $record->hasStatementLinks() ? 'Conciliado' : 'Não conciliado'),
                TextEntry::make('description')->label('Descrição')->columnSpanFull(),
                TextEntry::make('transaction_date')->label('Data financeira')->date('d/m/Y'),
                TextEntry::make('amount')->label('Valor')->money('BRL'),
                TextEntry::make('financialAccount.name')->label('Conta'),
                TextEntry::make('counterparty_label')->label('Parceiro'),
                TextEntry::make('origin_label')->label('Origem'),
                TextEntry::make('tracking_label')->label('De / Para'),
                TextEntry::make('created_at')->label('Registrado em')->dateTime('d/m/Y H:i:s'),
                TextEntry::make('updated_at')->label('Última atualização')->dateTime('d/m/Y H:i:s'),
                TextEntry::make('reversed_at')->label('Estornado em')->dateTime('d/m/Y H:i:s')->placeholder('Não estornado'),
                TextEntry::make('notes')->label('Observações')->placeholder('Sem observações')->columnSpanFull(),
            ]),
            self::history(),
            FinancialRecordAudit::authorship(),
        ]);
    }

    public static function history(): Section
    {
        return Section::make('Origem e histórico')
            ->description('Vínculos da movimentação. A data financeira pode ser retroativa; os horários indicam quando cada registro foi criado ou atualizado. Fuso: '.config('app.timezone').'.')
            ->columnSpanFull()
            ->headerActions([
                FinancialRecordAudit::historyAction()->label('Ver alterações'),
                self::copyAction('json', 'Copiar JSON'),
                self::copyAction('md', 'Copiar Markdown'),
            ])
            ->schema([
                ViewEntry::make('movement_history')->hiddenLabel()
                    ->state(fn (CashMovement $record): array => app(MovementHistory::class)->entries($record))
                    ->view('filament.financial.movement-history'),
            ]);
    }

    private static function copyAction(string $format, string $label): Action
    {
        return Action::make('copy_history_'.$format)->label($label)->icon('heroicon-o-clipboard-document')
            ->alpineClickHandler(function (CashMovement $record) use ($format): string {
                $content = Js::from(app(MovementHistoryExport::class)->content($record, $format));

                return "if (!navigator.clipboard) { \$tooltip('Cópia disponível apenas em conexão HTTPS.', { timeout: 3000 }); } else { navigator.clipboard.writeText({$content}).then(() => { \$tooltip('Histórico copiado!', { timeout: 2000 }); }).catch(() => { \$tooltip('Não foi possível copiar. Verifique a permissão da área de transferência.', { timeout: 3000 }); }); }";
            });
    }
}
