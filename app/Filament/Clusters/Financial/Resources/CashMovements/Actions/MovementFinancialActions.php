<?php

namespace App\Filament\Clusters\Financial\Resources\CashMovements\Actions;

use App\Filament\Bpo\Resources\BankStatementImportResource;
use App\Filament\Clusters\Financial\Resources\BankStatementImports\RelationManagers\Actions\ReverseStatementLineReconciliationAction;
use App\Models\AccountPayableInstallmentPayment;
use App\Models\AccountReceivableInstallmentPayment;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\CashMovement;
use App\Services\Access\CompanyAuthorization;
use App\Services\Access\RoleRecordScope;
use App\Services\Financial\BankStatement\ResolveBankStatementLineService;
use App\Services\Financial\CashMovementService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

final class MovementFinancialActions
{
    public static function make(): array
    {
        return [
            Action::make('reverse_movement')->label('Estorno')->icon('heroicon-o-arrow-uturn-left')->color('warning')
                ->visible(fn (CashMovement $record) => ! ($record->origin_type === 'manual' && filled($record->transfer_group_id)) && ! $record->reversal_of_id && ! $record->reversed_at)
                ->authorize(fn (CashMovement $record, $livewire) => self::can($record, 'reverse', $livewire))
                ->modalDescription('Registra uma movimentação inversa na data efetiva do estorno. O movimento original e seus vínculos bancários serão preservados.')
                ->schema([
                    DatePicker::make('date')->label('Data efetiva do estorno')->default(now()->toDateString())->required(),
                    Textarea::make('reason')->label('Motivo')->required()->maxLength(2000),
                ])
                ->action(function (Action $action, CashMovement $record, array $data): void {
                    abort_unless(self::can($record->fresh(), 'reverse'), 403);
                    $service = app(CashMovementService::class);
                    self::notify($action, $service->reverseMovement($record, $data['date'], $data['reason'], auth()->id()) !== null, $service);
                }),
            Action::make('delete_safely')->label('Excluir registro')->icon('heroicon-o-trash')->color('danger')
                ->visible(fn (CashMovement $record) => ! (($record->reversalOf ?? $record)->origin_type === 'manual' && filled(($record->reversalOf ?? $record)->transfer_group_id)))
                ->authorize(fn (CashMovement $record, $livewire) => self::can($record, 'delete', $livewire))
                ->requiresConfirmation()->modalHeading('Excluir registro financeiro')
                ->modalDescription(fn (CashMovement $record) => 'Serão removidos a baixa, quando houver, o movimento original e seus estornos associados. Nenhum novo estorno será criado. Desfaça os vínculos bancários antes de excluir. Registros: '.self::deletionRecords($record))
                ->action(function (Action $action, CashMovement $record): void {
                    abort_unless(self::can($record->fresh(), 'delete'), 403);
                    $service = app(CashMovementService::class);
                    self::notify($action, $service->deleteSafely($record, auth()->id()), $service);
                }),
            Action::make('reverse_movement_reconciliation')->label('Desfazer conciliação')->icon('heroicon-o-link-slash')
                ->visible(fn (CashMovement $record) => $record->hasStatementLinks())
                ->authorize(fn (CashMovement $record, $livewire) => self::can($record, 'view', $livewire) && self::canBank('reverse', $livewire))
                ->schema(fn (CashMovement $record) => [
                    Select::make('line_id')->label('Conciliação bancária')->options(self::linkedLines($record)->get()->mapWithKeys(fn ($line) => [$line->id => self::lineLabel($line)]))
                        ->default(fn () => self::linkedLines($record)->value('id'))->live()->required(),
                    Radio::make('mode')->label('Como deseja desfazer?')
                        ->options(function (Get $get) use ($record) {
                            $line = self::linkedLines($record)->find($get('line_id'));

                            return $line && ReverseStatementLineReconciliationAction::createdRecords($line)
                                ? ['keep' => 'Desfazer somente o vínculo', 'delete_created' => 'Desfazer e remover os registros criados pela conciliação']
                                : ['keep' => 'Desfazer somente o vínculo'];
                        })->default('keep')->required(),
                    Textarea::make('reason')->label('Motivo')->required(),
                ])
                ->modalDescription('Em conciliações compostas, a ação afeta todo o grupo. Remover registros criados desfaz também suas baixas. Nenhum estorno será gerado.')
                ->action(function (Action $action, CashMovement $record, array $data): void {
                    abort_unless(self::can($record->fresh(), 'view'), 403);
                    $line = self::linkedLines($record)->findOrFail($data['line_id']);
                    $delete = $data['mode'] === 'delete_created';
                    self::authorizeUndo($line, $delete);
                    $service = app(ResolveBankStatementLineService::class);
                    self::notify($action, $service->reverseReconciliation($line, auth()->id(), $data['reason'], $delete) !== null, $service);
                }),
            Action::make('open_reconciliation')->label('Abrir conciliação')->icon('heroicon-o-link')
                ->authorize(fn (CashMovement $record, $livewire) => self::can($record, 'view', $livewire) && self::canBank('view', $livewire))
                ->modalHeading('Conciliação do movimento')->modalSubmitActionLabel('Vincular movimento')
                ->modalSubmitAction(fn (Action $action, CashMovement $record) => $action->visible(! $record->hasStatementLinks()))
                ->modalDescription(fn (CashMovement $record) => $record->hasStatementLinks()
                    ? 'Abra a importação para conferir a conciliação existente.'
                    : 'Selecione um item bancário pendente. O movimento existente será vinculado sem criar outra baixa.')
                ->schema(fn (CashMovement $record) => [
                    TextEntry::make('linked_imports')->label('Conciliações existentes')->visible($record->hasStatementLinks())
                        ->state(fn () => new HtmlString(self::linkedLines($record)->get()->map(fn ($line) => '<a class="text-primary-600 underline" href="'.e(self::importUrl($line)).'">'.e('Abrir importação · '.self::lineLabel($line)).'</a>')->implode('<br>'))),
                    Select::make('line_id')->label('Item do extrato bancário')->searchable()->required()
                        ->visible(! $record->hasStatementLinks())
                        ->options(self::pendingLines($record)->orderByDesc('transaction_date')->get()->mapWithKeys(fn ($line) => [$line->id => self::lineLabel($line)])),
                    Textarea::make('exception_reason')->label('Justificativa de diferença de data ou valor')->visible(! $record->hasStatementLinks()),
                ])
                ->action(function (Action $action, CashMovement $record, array $data): void {
                    abort_unless(self::can($record->fresh(), 'view'), 403);
                    $line = self::pendingLines($record)->findOrFail($data['line_id']);
                    self::authorizeBankLine($line, 'update');
                    $service = app(ResolveBankStatementLineService::class);
                    self::notify($action, $service->reconcileWithCashMovement($line, $record->id, auth()->id(), ['exception_reason' => $data['exception_reason'] ?? null]) !== null, $service);
                }),
        ];
    }

    public static function can(CashMovement $record, string $ability, ?object $livewire = null): bool
    {
        if ((int) $record->company_id !== (int) Filament::getTenant()?->id) {
            return false;
        }
        $original = $record->reversalOf ?? $record;
        if ((int) $original->company_id !== (int) $record->company_id) {
            return false;
        }
        $records = $ability === 'delete' ? $original->reversals->collect()->prepend($original) : collect([$record]);
        if (Filament::getCurrentPanel()?->getId() !== 'bpo') {
            return $records->every(fn ($item) => (int) $item->company_id === (int) $record->company_id
                && Gate::allows('view', $item) && Gate::allows($ability === 'reverse' ? 'update' : $ability, $item));
        }
        $access = app(CompanyAuthorization::class);
        $permissions = $livewire && method_exists($livewire, 'movementPermissionScopes')
            ? $livewire->movementPermissionScopes()
            : $access->effectivePermissions(auth()->user(), Filament::getTenant());
        foreach ($records as $item) {
            if ((int) $item->company_id !== (int) Filament::getTenant()->id
                || ! $access->recordMatchesScopes($item, auth()->user(), $permissions['cash_movements.view'] ?? [])
                || ! $access->recordMatchesScopes($item, auth()->user(), $permissions['cash_movements.'.$ability] ?? [])) {
                return false;
            }
        }
        if (in_array($ability, ['delete', 'reverse'], true)) {
            $title = match ($original->origin_type) {
                AccountReceivableInstallmentPayment::class => $original->receivablePayment?->installment?->accountReceivable,
                AccountPayableInstallmentPayment::class => $original->payablePayment?->installment?->accountPayable,
                default => null,
            };
            $module = $original->origin_type === AccountPayableInstallmentPayment::class ? 'account_payables' : 'account_receivables';
            if (! $title && in_array($original->origin_type, [AccountReceivableInstallmentPayment::class, AccountPayableInstallmentPayment::class], true)
                && DB::table((new ($original->origin_type))->getTable())->where('id', $original->origin_id)->exists()) {
                return false;
            }
            if ($title && ! $access->recordMatchesScopes($title, auth()->user(), $permissions[$module.'.reverse'] ?? [])) {
                return false;
            }
        }

        return $ability !== 'reverse' || ($access->recordMatchesScopes($record, auth()->user(), $permissions['cash_movements.update'] ?? [])
            && ! empty($permissions['cash_movements.create']));
    }

    public static function authorizeUndo(BankStatementLine $line, bool $deleteCreated): void
    {
        self::authorizeBankLine($line, 'reverse');
        $lines = $line->bank_reconciliation_group_id
            ? BankStatementLine::withoutGlobalScope(RoleRecordScope::class)->where('company_id', $line->company_id)->where('bank_reconciliation_group_id', $line->bank_reconciliation_group_id)->get()
            : collect([$line]);
        foreach ($lines as $member) {
            self::authorizeBankLine($member, 'reverse');
            if (! $deleteCreated || ! ReverseStatementLineReconciliationAction::createdRecords($member)) {
                continue;
            }
            foreach ($member->cashMovements->merge($member->cashMovement ? [$member->cashMovement] : []) as $movement) {
                abort_unless(self::can($movement, 'delete'), 403);
            }
        }
    }

    private static function authorizeBankLine(BankStatementLine $line, string $ability): void
    {
        abort_unless((int) $line->company_id === (int) Filament::getTenant()?->id, 403);
        Gate::authorize('view', $line->import);
        Gate::authorize('update', $line->import);
        if (Filament::getCurrentPanel()?->getId() === 'bpo') {
            abort_unless(app(CompanyAuthorization::class)->allowsRecord(auth()->user(), Filament::getTenant(), 'bank_statements.view', $line->import), 403);
            abort_unless(app(CompanyAuthorization::class)->allowsRecord(auth()->user(), Filament::getTenant(), 'bank_statements.'.$ability, $line->import), 403);
        }
    }

    private static function linkedLines(CashMovement $record): Builder
    {
        return self::bankLines()->where('company_id', Filament::getTenant()->id)
            ->where(fn ($query) => $query->where('cash_movement_id', $record->id)
                ->orWhereHas('cashMovements', fn ($query) => $query->where('cash_movements.id', $record->id)));
    }

    private static function pendingLines(CashMovement $record): Builder
    {
        return self::bankLines()->where('company_id', Filament::getTenant()->id)
            ->where('financial_account_id', $record->financial_account_id)->where('reconciliation_status', 'pending')
            ->whereNull('cash_movement_id')->whereNull('bank_reconciliation_group_id')->whereDoesntHave('cashMovements')
            ->where('metadata->direction', $record->direction->value);
    }

    private static function bankLines(): Builder
    {
        $query = BankStatementLine::query();
        if (Filament::getCurrentPanel()?->getId() === 'bpo') {
            $query->whereHas('import', fn ($imports) => app(CompanyAuthorization::class)->scopeQuery($imports, auth()->user(), Filament::getTenant(), 'bank_statements.view'));
        }

        return $query;
    }

    private static function canBank(string $ability, object $livewire): bool
    {
        if (Filament::getCurrentPanel()?->getId() !== 'bpo') {
            return Gate::allows('viewAny', BankStatementImport::class);
        }
        $permissions = method_exists($livewire, 'movementPermissionScopes') ? $livewire->movementPermissionScopes()
            : app(CompanyAuthorization::class)->effectivePermissions(auth()->user(), Filament::getTenant());

        return ! empty($permissions['bank_statements.view']) && ! empty($permissions['bank_statements.'.$ability]);
    }

    private static function lineLabel(BankStatementLine $line): string
    {
        return '#'.$line->id.' · '.$line->transaction_date->format('d/m/Y').' · R$ '.number_format((float) $line->amount, 2, ',', '.').' · '.$line->description;
    }

    private static function importUrl(BankStatementLine $line): string
    {
        $resource = Filament::getCurrentPanel()?->getId() === 'bpo'
            ? BankStatementImportResource::class
            : \App\Filament\Clusters\Financial\Resources\BankStatementImports\BankStatementImportResource::class;

        return $resource::getUrl('view', ['record' => $line->bank_statement_import_id]);
    }

    private static function deletionRecords(CashMovement $record): string
    {
        $original = $record->reversalOf ?? $record;

        return $original->reversals()->get()->prepend($original)->map(fn ($item) => '#'.$item->id.' · '.$item->transaction_date->format('d/m/Y').' · R$ '.number_format((float) $item->amount, 2, ',', '.'))->implode('; ');
    }

    private static function notify(Action $action, bool $success, object $service): void
    {
        Notification::make()->title($service->getMessageUser() ?: $service->getMessage())->{$success ? 'success' : 'danger'}()->send();
        if (! $success) {
            $action->halt();
        }
    }
}
