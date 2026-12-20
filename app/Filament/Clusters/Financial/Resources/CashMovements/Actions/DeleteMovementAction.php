<?php

namespace App\Filament\Clusters\Financial\Resources\CashMovements\Actions;

use App\Models\BankStatementLine;
use App\Models\CashMovement;
use App\Services\Access\CompanyAuthorization;
use App\Services\Access\RoleRecordScope;
use App\Services\Financial\BankStatement\ResolveBankStatementLineService;
use App\Services\Financial\CashMovementService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class DeleteMovementAction
{
    public static function make(?CashMovementListingAccess $access = null): Action
    {
        return Action::make('delete_safely')->label('Excluir registro')->icon('heroicon-o-trash')->color('danger')
            ->visible(fn (CashMovement $record) => ! (($record->reversalOf ?? $record)->origin_type === 'manual' && filled(($record->reversalOf ?? $record)->transfer_group_id)))
            ->authorize(fn (CashMovement $record, $livewire) => MovementFinancialActions::can($record, 'delete', $livewire, $access))
            ->requiresConfirmation()->modalHeading('Excluir registro financeiro')->modalWidth('4xl')
            ->modalDescription('Confira o movimento original, os estornos associados e as pendências antes de confirmar a exclusão.')
            ->modalContent(fn (CashMovement $record) => view('filament.financial.cash-movement-deletion', self::summary($record)))
            ->modalSubmitActionLabel('Excluir os registros listados')
            ->modalSubmitAction(fn (Action $action, CashMovement $record) => $action->disabled(self::links($record, false)->exists()))
            ->extraModalFooterActions(fn (CashMovement $record) => [
                Action::make('unlink_deletion_reconciliations')->label('Desfazer conciliações pendentes')->icon('heroicon-o-link-slash')->color('warning')
                    ->record($record)
                    ->visible(fn () => self::links($record, false)->exists())
                    ->authorize(fn () => self::canUnlink($record))
                    ->modalHeading('Resolver conciliações antes de excluir')->modalWidth('4xl')
                    ->modalDescription('Esta etapa desfaz somente os vínculos bancários. Os movimentos e as baixas serão preservados para você conferir e excluir na próxima confirmação. Conciliações compostas serão desfeitas por inteiro.')
                    ->modalContent(fn () => view('filament.financial.cash-movement-deletion', [...self::summary($record), 'unlinking' => true]))
                    ->modalSubmitActionLabel('Desfazer vínculos e voltar à exclusão')
                    ->schema([Textarea::make('reason')->label('Motivo do desfazimento')->required()->maxLength(2000)])
                    ->action(function (Action $action, array $data) use ($record): void {
                        abort_unless(MovementFinancialActions::can($record->fresh(), 'delete'), 403);
                        try {
                            DB::transaction(function () use ($record, $data): void {
                                $lines = self::links($record)->orderBy('id')->get();
                                abort_unless($lines->count() === self::links($record, false)->count(), 403);
                                foreach ($lines as $line) {
                                    $line = $line->fresh();
                                    // A preceding line may already have unlinked this entire group.
                                    if (! $line->hasFinancialEffect()) {
                                        continue;
                                    }
                                    MovementFinancialActions::authorizeUndo($line, false);
                                    $service = app(ResolveBankStatementLineService::class);
                                    if (! $service->reverseReconciliation($line, auth()->id(), $data['reason'], false)) {
                                        throw ValidationException::withMessages(['reason' => $service->getMessageUser() ?: 'Não foi possível desfazer a conciliação.']);
                                    }
                                }
                            });
                        } catch (ValidationException $exception) {
                            Notification::make()->title('As conciliações foram preservadas')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();
                            $action->halt();
                        }
                        Notification::make()->title('Conciliações desfeitas')->body('Confira os registros e confirme a exclusão neste modal.')->success()->send();
                    }),
            ])
            ->action(function (Action $action, CashMovement $record): void {
                abort_unless(MovementFinancialActions::can($record->fresh(), 'delete'), 403);
                $service = app(CashMovementService::class);
                if (! $service->deleteSafely($record, auth()->id())) {
                    Notification::make()->title('Exclusão não realizada')->body($service->getMessageUser())->danger()->send();
                    $action->halt();
                }
                Notification::make()->title($service->getMessageUser() ?: $service->getMessage())->success()->send();
            });
    }

    /** Include both the selected movement and its complete original/reversal family. */
    private static function movementIds(CashMovement $record): array
    {
        abort_unless((int) $record->company_id === (int) Filament::getTenant()?->id, 403);
        $originalId = $record->reversal_of_id ?: $record->id;

        return DB::table('cash_movements')->where('company_id', $record->company_id)
            ->where(fn ($query) => $query->where('id', $originalId)->orWhere('reversal_of_id', $originalId))->pluck('id')->all();
    }

    private static function links(CashMovement $record, bool $visibleOnly = true): Builder
    {
        $ids = self::movementIds($record);
        $query = BankStatementLine::query()->where('company_id', $record->company_id);
        if (! $visibleOnly) {
            $query->withoutGlobalScope(RoleRecordScope::class);
        } elseif (Filament::getCurrentPanel()?->getId() === 'bpo') {
            $query->whereHas('import', fn ($imports) => app(CompanyAuthorization::class)->scopeQuery($imports, auth()->user(), Filament::getTenant(), 'bank_statements.view'));
        }

        return $query->where(fn ($query) => $query->whereIn('cash_movement_id', $ids)
            ->orWhereIn('id', DB::table('bank_statement_allocations')->select('bank_statement_line_id')->whereIn('cash_movement_id', $ids)));
    }

    private static function canUnlink(CashMovement $record): bool
    {
        $lines = self::links($record)->get();
        if ($lines->isEmpty() || $lines->count() !== self::links($record, false)->count()) {
            return false;
        }
        try {
            foreach ($lines as $line) {
                MovementFinancialActions::authorizeUndo($line, false);
            }
        } catch (AuthorizationException|HttpException) {
            return false;
        }

        return true;
    }

    private static function summary(CashMovement $record): array
    {
        $ids = self::movementIds($record);
        $movements = CashMovement::where('company_id', $record->company_id)->whereIn('id', $ids)
            ->with(['financialAccount', 'counterpartyPartner', 'counterpartyFinancialAccount'])->orderBy('id')->get();
        $links = self::links($record)->with(['financialAccount', 'import'])->orderBy('id')->get();
        $blocked = self::links($record, false)->exists();
        $linkedIds = DB::table('bank_statement_lines')->whereIn('cash_movement_id', $ids)->pluck('cash_movement_id')
            ->merge(DB::table('bank_statement_allocations')->whereIn('cash_movement_id', $ids)->pluck('cash_movement_id'))->unique();
        $allocations = DB::table('bank_statement_allocations')->whereIn('cash_movement_id', $ids)->get();
        $groups = BankStatementLine::where('company_id', $record->company_id)
            ->whereIn('bank_reconciliation_group_id', $links->pluck('bank_reconciliation_group_id')->filter())
            ->with(['cashMovement.financialAccount', 'cashMovements.financialAccount'])
            ->orderBy('id')->get()->groupBy('bank_reconciliation_group_id');

        return [
            'movements' => $movements,
            'selectedId' => $record->id,
            'linkedIds' => $linkedIds,
            'links' => $links,
            'allocations' => $allocations,
            'groups' => $groups,
            'blocked' => $blocked,
            'canUnlink' => $blocked && self::canUnlink($record),
            'hiddenLinkCount' => self::links($record, false)->count() - $links->count(),
            'unlinking' => false,
        ];
    }
}
