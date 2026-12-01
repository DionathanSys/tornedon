<?php

namespace App\Filament\Clusters\Financial\RelationManagers;

use App\Filament\Clusters\Financial\Resources\Components\FinancialRecordAudit;
use App\Services\Audit\FinancialRecordHistory;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

/** Uses the existing ownership relation; history itself is read through the audit service. */
class AccountHistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Histórico';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return parent::canViewForRecord($ownerRecord, $pageClass)
            && (auth()->user()?->canViewAuditLogs() ?? false);
    }

    #[On('refresh-installments')]
    #[On('refresh-payments')]
    public function refreshHistory(): void
    {
        $this->getOwnerRecord()->refresh();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->record($this->getOwnerRecord())->components([
            FinancialRecordAudit::authorship()->collapsed(false),
            View::make('filament.financial.record-history')->viewData(fn () => [
                'entries' => app(FinancialRecordHistory::class)->query($this->getOwnerRecord())
                    ->orderByDesc('occurred_at')->orderByDesc('id')->limit(100)->get(),
            ]),
        ]);
    }
}
