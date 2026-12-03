<?php

namespace App\Filament\Clusters\Financial\Resources\SefazDistributionNsus;

use App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\Actions\SefazListingAccess;
use App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\SefazDistributionDocumentResource;
use App\Filament\Clusters\Financial\Resources\SefazDistributionNsus\Pages\ListSefazDistributionNsus;
use App\Models\SefazDistributionDocument;
use App\Models\SefazDistributionNsu;
use App\Services\Fiscal\Sefaz\SefazNsuQueryService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class SefazDistributionNsuResource extends Resource
{
    protected static ?string $model = SefazDistributionNsu::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-queue-list';

    protected static string|UnitEnum|null $navigationGroup = 'Financeiro';

    protected static ?string $navigationLabel = 'NSUs da SEFAZ';

    protected static ?string $modelLabel = 'NSU da SEFAZ';

    protected static ?string $pluralModelLabel = 'NSUs da SEFAZ';

    public static function canViewAny(): bool
    {
        return Filament::getTenant() !== null && auth()->user()?->canAccessTenant(Filament::getTenant())
            && Gate::allows('viewAny', SefazDistributionDocument::class);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('company_id', Filament::getTenant()->id)
            ->with('document:id,company_id,document_key,document_number');
    }

    public static function table(Table $table): Table
    {
        $access = new SefazListingAccess;

        return $table->modifyQueryUsing(function (Builder $query, bool $isResolvingRecord): void {
            if (! $isResolvingRecord) {
                $query->select([
                    'sefaz_distribution_nsus.id', 'company_id', 'nsu', 'schema',
                    'sefaz_distribution_document_id', 'query_status', 'query_requested_at',
                    'queried_at', 'last_error',
                ])->withCount('receipts');
            }
        })->columns([
            TextColumn::make('nsu')->label('NSU')->searchable()->sortable()->copyable(),
            TextColumn::make('schema')->label('Schema')->searchable(),
            TextColumn::make('document.document_key')->label('Chave do DF-e')->searchable()->copyable(),
            TextColumn::make('document.document_number')->label('NF-e'),
            TextColumn::make('receipts_count')->label('Recebimentos'),
            TextColumn::make('query_status')->label('Consulta')->badge()->formatStateUsing(fn (string $state): string => self::statuses()[$state] ?? $state),
            TextColumn::make('query_requested_at')->label('Solicitação')->dateTime('d/m/Y H:i'),
            TextColumn::make('queried_at')->label('Consultado em')->dateTime('d/m/Y H:i'),
            TextColumn::make('last_error')->label('Erro')->limit(80)->tooltip(fn ($state) => $state),
        ])->filters([
            SelectFilter::make('query_status')->label('Consulta')->options(self::statuses()),
        ])->recordActions([
            Action::make('queryXml')->label('Buscar XML')->icon('heroicon-o-arrow-path')
                ->authorize(fn (SefazDistributionNsu $record): bool => $access->canQueryNsu((int) $record->company_id))
                ->requiresConfirmation()->modalDescription('Consulta este NSU na SEFAZ. O retorno pode ser um resumo, XML completo ou nenhum documento.')
                ->action(function (SefazDistributionNsu $record): void {
                    abort_unless((int) $record->company_id === (int) Filament::getTenant()->id, 403);
                    app(SefazNsuQueryService::class)->request(Filament::getTenant(), $record->nsu, auth()->user());
                    Notification::make()->title('Busca do NSU solicitada')->success()->send();
                }),
            Action::make('openDocument')->label('Abrir DF-e')->visible(fn (SefazDistributionNsu $record): bool => $record->sefaz_distribution_document_id !== null)
                ->url(fn (SefazDistributionNsu $record): ?string => $record->sefaz_distribution_document_id ? SefazDistributionDocumentResource::getUrl('view', ['record' => $record->sefaz_distribution_document_id]) : null),
            Action::make('receipts')->label('Recebimentos')->modalSubmitAction(false)->modalCancelActionLabel('Fechar')
                ->modalContent(fn (SefazDistributionNsu $record) => view('filament.sefaz.nsu-receipts', ['receipts' => $record->receipts()->latest('id')->get()])),
        ])->defaultSort('nsu', 'desc')
            ->poll(function (ListSefazDistributionNsus $livewire): ?string {
                $records = $livewire->getTableRecords();
                $records = $records instanceof Collection ? $records : collect($records->items());

                return $records->contains(fn ($record): bool => in_array($record->query_status, ['queued', 'running'], true)) ? '15s' : null;
            });
    }

    public static function statuses(): array
    {
        return ['received' => 'Recebido', 'queued' => 'Na fila', 'running' => 'Consultando', 'completed' => 'Concluído', 'not_found' => 'Não localizado', 'rejected' => 'Recebimento rejeitado', 'failed' => 'Falha'];
    }

    public static function getPages(): array
    {
        return ['index' => ListSefazDistributionNsus::route('/')];
    }
}
