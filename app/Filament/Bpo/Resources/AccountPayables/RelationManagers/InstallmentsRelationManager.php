<?php

namespace App\Filament\Bpo\Resources\AccountPayables\RelationManagers;

use App\Filament\Bpo\Resources\Concerns\HasCompactFinancialRelationship;
use App\Models\AccountPayableInstallment;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Support\Js;

class InstallmentsRelationManager extends \App\Filament\Clusters\Financial\Resources\AccountPayables\RelationManagers\InstallmentsRelationManager
{
    use HasCompactFinancialRelationship;

    protected static bool $isLazy = false;

    public function table(Table $table): Table
    {
        $table = parent::table($table);
        $table->columns(array_filter($table->getColumns(), fn ($column): bool => $column->getName() !== 'bank_slip_code'));

        foreach ($table->getRecordActions() as $group) {
            if ($group instanceof ActionGroup) {
                $group->actions([
                    ...$group->getActions(),
                    Action::make('copy_bank_slip_code')
                        ->label('Copiar código do boleto')
                        ->icon(Heroicon::ClipboardDocument)
                        ->visible(fn (AccountPayableInstallment $record): bool => filled($record->bank_slip_code))
                        ->alpineClickHandler(function (AccountPayableInstallment $record): string {
                            $code = Js::from($record->bank_slip_code);

                            return "navigator.clipboard.writeText({$code}).then(() => { \$tooltip('Código do boleto copiado', { timeout: 2000 }); }).catch(() => { \$tooltip('Não foi possível copiar o código', { timeout: 3000 }); });";
                        }),
                ]);
            }
        }

        $table->recordActions($table->getRecordActions());

        return $this->compactFinancialTable($table, payments: false)
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns);
    }
}
