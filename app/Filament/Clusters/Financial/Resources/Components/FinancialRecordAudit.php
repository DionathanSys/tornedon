<?php

namespace App\Filament\Clusters\Financial\Resources\Components;

use App\Services\Audit\FinancialRecordHistory;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final class FinancialRecordAudit
{
    public static function authorship(): Section
    {
        return Section::make('Autoria')->columns(4)->columnSpanFull()
            ->collapsible()
            ->collapsed()
            ->headerActions([self::historyAction()])
            ->schema([
                TextEntry::make('created_by_name')->label('Criado por')
                    ->state(fn (Model $record): string => $record->created_by_name ?? $record->createdBy?->name ?? 'Não registrado'),
                TextEntry::make('created_at')->label('Criado em')->dateTime('d/m/Y H:i:s'),
                TextEntry::make('updated_by_name')->label('Última alteração por')
                    ->state(fn (Model $record): string => $record->updated_by_name ?? $record->updatedBy?->name ?? 'Não registrado'),
                TextEntry::make('updated_at')->label('Última alteração em')->dateTime('d/m/Y H:i:s'),
            ]);
    }

    public static function configure(Table $table): Table
    {
        $columns = collect($table->getColumns())->keyBy(fn ($column) => $column->getName());
        foreach ([
            TextColumn::make('created_by_name')->label('Criado por')
                ->state(fn (Model $record): string => $record->created_by_name ?? $record->createdBy?->name ?? 'Não registrado'),
            TextColumn::make('created_at')->label('Criado em')->dateTime('d/m/Y H:i:s')
                ->sortable($columns->get('created_at')?->isSortable() ?? false),
            TextColumn::make('updated_by_name')->label('Última alteração por')
                ->state(fn (Model $record): string => $record->updated_by_name ?? $record->updatedBy?->name ?? 'Não registrado'),
            TextColumn::make('updated_at')->label('Última alteração em')->dateTime('d/m/Y H:i:s'),
        ] as $column) {
            $columns->put($column->getName(), $column->toggleable(isToggledHiddenByDefault: true));
        }

        $table->columns($columns->values()->all())
            ->modifyQueryUsing(function (Builder $query, Table $table): Builder {
                foreach (['created_by_name' => 'createdBy', 'updated_by_name' => 'updatedBy'] as $column => $relation) {
                    if (! $table->getColumn($column)->isToggledHidden()) {
                        $query->with($relation.':id,name');
                    }
                }

                return $query;
            });

        $actions = $table->getRecordActions();
        foreach ($actions as $action) {
            if ($action instanceof ActionGroup) {
                $action->actions([...$action->getActions(), self::historyAction()]);

                return $table->recordActions($actions);
            }
        }

        return $table->pushRecordActions([self::historyAction()]);
    }

    public static function historyAction(): Action
    {
        // Resolve once per table/request, rather than querying permissions per row.
        $canViewHistory = Auth::user()?->canViewAuditLogs() ?? false;

        return Action::make('financial_history')->label('Histórico')->icon('heroicon-o-clock')
            ->visible($canViewHistory)
            ->modalHeading('Histórico financeiro')->modalWidth(Width::SevenExtraLarge)
            ->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
            ->modalContent(fn (Model $record) => view('filament.financial.record-history', [
                'entries' => app(FinancialRecordHistory::class)->query($record)
                    ->orderByDesc('occurred_at')->orderByDesc('id')->limit(100)->get(),
            ]));
    }
}
