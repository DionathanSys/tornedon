<?php

namespace App\Filament\Bpo\Resources;

use App\Filament\Bpo\Resources\CashMovements\Actions\MovementActions;
use App\Filament\Bpo\Resources\CashMovements\Pages;
use App\Filament\Clusters\Financial\Resources\CashMovements\Schemas\CashMovementForm;
use App\Filament\Clusters\Financial\Resources\CashMovements\Tables\CashMovementsTable;
use App\Filament\Clusters\Financial\Resources\Components\FinancialRecordAudit;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Enums\ColumnManagerLayout;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class CashMovementResource extends \App\Filament\Clusters\Financial\Resources\CashMovements\CashMovementResource
{
    public static function form(Schema $schema): Schema
    {
        return CashMovementForm::configure($schema, bpoLayout: true);
    }

    public static function table(Table $table): Table
    {
        $table = CashMovementsTable::configure($table);

        return $table->recordAction(null)
            ->recordActions([ActionGroup::make([...MovementActions::records(), FinancialRecordAudit::historyAction()])->label('Ações')->icon('heroicon-o-bars-3')], RecordActionsPosition::BeforeColumns)
            ->toolbarActions(MovementActions::toolbar())
            ->columnManagerLayout(ColumnManagerLayout::Modal)
            ->columnManagerColumns(['default' => 1, 'md' => 3])
            ->columnManagerWidth(Width::FiveExtraLarge)
            ->columnManagerTriggerAction(fn (Action $action) => $action->slideOver(false))
            ->filtersLayout(FiltersLayout::Modal)
            ->filtersFormColumns(['default' => 1, 'md' => 3])
            ->filtersFormWidth(Width::FiveExtraLarge)
            ->filtersTriggerAction(fn (Action $action) => $action->slideOver(false))
            ->defaultPaginationPageOption(15)->paginated([15, 30, 50]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListMovements::route('/'), 'create' => Pages\CreateMovement::route('/create'), 'view' => Pages\ViewMovement::route('/{record}'), 'edit' => Pages\EditMovement::route('/{record}/edit')];
    }

    public static function canEdit(Model $record): bool
    {
        return parent::canEdit($record) && $record->origin_type === 'manual'
            && blank($record->transfer_group_id) && $record->reversal_of_id === null && $record->reversed_at === null
            && ! $record->hasStatementLinks();
    }
}
