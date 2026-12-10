<?php

namespace App\Filament\Clusters\Financial\Resources\BankStatementImports\RelationManagers\Actions;

use App\Enum\Financial\BankStatementLineStatus;
use App\Filament\Clusters\Financial\Resources\CashMovements\Actions\MovementFinancialActions;
use App\Models\BankStatementLine;
use App\Services\Financial\BankStatement\ResolveBankStatementLineService;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

final class ReverseStatementLineReconciliationAction
{
    public static function make(): Action
    {
        return Action::make('reverse_statement_line_reconciliation')
            ->label('Desfazer conciliação')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->visible(fn (BankStatementLine $record): bool => $record->reconciliation_status === BankStatementLineStatus::RECONCILED || ($record->bank_reconciliation_group_id && $record->reconciliation_status === BankStatementLineStatus::NEEDS_REVIEW))
            ->modalDescription(fn (BankStatementLine $record): string => self::description($record))
            ->schema(fn (Schema $schema, BankStatementLine $record) => $schema->components(self::fields($record)))
            ->action(function (BankStatementLine $record, array $data): void {
                $service = app(ResolveBankStatementLineService::class);
                $delete = ($data['mode'] ?? 'keep') === 'delete_created';
                MovementFinancialActions::authorizeUndo($record, $delete);
                $reversed = $service->reverseReconciliation($record, auth()->id(), (string) $data['reason'], $delete);

                Notification::make()
                    ->title($reversed ? $service->getMessageUser() : ($service->getMessageUser() ?: 'Erro ao desfazer conciliação.'))
                    ->{$reversed ? 'success' : 'danger'}()
                    ->send();
            })
            ->after(function (Component $livewire): void {
                if (method_exists($livewire, 'resetTable')) {
                    $livewire->resetTable();
                }
            });
    }

    public static function createdRecords(BankStatementLine $line): bool
    {
        if ($line->bank_reconciliation_group_id) {
            $group = DB::table('bank_reconciliation_groups')->where('company_id', $line->company_id)->find($line->bank_reconciliation_group_id);
            if (! $group) {
                return false;
            }

            return $group->operation_type === 'retained_receipt'
                || ! empty(json_decode($group->metadata, true)['payments']);
        }

        return in_array(data_get($line->metadata, 'decision.type'), ['account_receivable_installment', 'account_payable_installment'], true)
            || (data_get($line->metadata, 'decision.type') === 'manual'
                && (int) data_get($line->metadata, 'decision.created_cash_movement_id') === (int) $line->cash_movement_id
                && $line->cash_movement_id !== null);
    }

    public static function description(BankStatementLine $line): string
    {
        $description = self::createdRecords($line)
            ? 'Esta conciliação criou registros financeiros. Você pode removê-los junto com o vínculo ou manter os registros. Nenhum estorno será gerado.'
            : 'Somente o vínculo bancário será desfeito. Movimentos existentes e baixas serão preservados, sem gerar estorno ou alterar saldos.';
        if ($line->bank_reconciliation_group_id) {
            $description .= ' A ação afeta todo o grupo: '.BankStatementLine::query()->where('company_id', $line->company_id)
                ->where('bank_reconciliation_group_id', $line->bank_reconciliation_group_id)->get()
                ->map(fn ($member) => sprintf('#%d %s (R$ %s)', $member->id, $member->description, number_format((float) $member->amount, 2, ',', '.')))->implode('; ');
        }

        return $description;
    }

    public static function fields(BankStatementLine $line): array
    {
        return [
            Radio::make('mode')->label('Como deseja desfazer?')
                ->options(self::createdRecords($line) ? [
                    'delete_created' => 'Desfazer conciliação e remover os registros criados por ela',
                    'keep' => 'Desfazer somente o vínculo e manter os registros financeiros',
                ] : ['keep' => 'Desfazer somente o vínculo'])
                ->default(self::createdRecords($line) ? 'delete_created' : 'keep')->required(),
            Textarea::make('reason')->label('Motivo do desfazimento')->rows(3)->required(),
        ];
    }
}
