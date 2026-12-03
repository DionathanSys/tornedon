<?php

namespace App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\Actions;

use App\Models\SefazDistributionDocument;
use App\Services\Fiscal\Sefaz\EditSefazDistributionDocumentService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

class EditDetectedDocumentAction
{
    public static function make(): Action
    {
        return Action::make('editDetectedDocument')
            ->label('Editar DF-e')->icon('heroicon-o-pencil-square')
            ->authorize(fn (SefazDistributionDocument $record): bool => auth()->user()?->isActive()
                && auth()->user()->isSuperAdmin()
                && auth()->user()->canAccessTenant($record->company)
                && (int) Filament::getTenant()?->id === (int) $record->company_id)
            ->fillForm(fn (SefazDistributionDocument $record): array => $record->only(['document_key', 'document_number', 'document_series', 'issuer_name', 'total_amount', 'issued_at']))
            ->schema([
                TextInput::make('document_key')->label('Chave de acesso')->required()->length(44),
                TextInput::make('document_number')->label('Número')->maxLength(20),
                TextInput::make('document_series')->label('Série')->maxLength(3),
                TextInput::make('issuer_name')->label('Emitente')->maxLength(255),
                TextInput::make('total_amount')->label('Valor total')->numeric()->minValue(0),
                DateTimePicker::make('issued_at')->label('Emissão'),
                Textarea::make('reason')->label('Motivo da edição')->required()->minLength(10)->maxLength(2000),
            ])
            ->action(function (SefazDistributionDocument $record, array $data): void {
                abort_unless((int) Filament::getTenant()?->id === (int) $record->company_id, 403);
                app(EditSefazDistributionDocumentService::class)->update($record, $data, auth()->user());
                Notification::make()->title('DF-e atualizado e alteração auditada')->success()->send();
            });
    }
}
