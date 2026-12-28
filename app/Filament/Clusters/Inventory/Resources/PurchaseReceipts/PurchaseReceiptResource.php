<?php

namespace App\Filament\Clusters\Inventory\Resources\PurchaseReceipts;

use App\Filament\RelationManagers\AttachmentsRelationManager;
use App\Models\CompanyPartner;
use App\Models\PurchaseReceipt;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class PurchaseReceiptResource extends Resource
{
    protected static ?string $model = PurchaseReceipt::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static string|UnitEnum|null $navigationGroup = 'Estoque';

    protected static ?string $modelLabel = 'Ordem de compra';

    protected static ?string $pluralModelLabel = 'Ordens de compra';

    protected static ?int $navigationSort = 5;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('company_id', Filament::getTenant()->id);
    }

    public static function supplierOptions(): array
    {
        return CompanyPartner::where('company_id', Filament::getTenant()->id)->where('is_active', true)
            ->with('partner')->get()->filter(fn ($link) => in_array('supplier', $link->type ?? [], true))
            ->mapWithKeys(fn ($link) => [$link->partner_id => $link->partner?->name])->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Dados da ordem de compra')->icon('heroicon-o-clipboard-document-list')->compact()
                ->disabled(fn (?PurchaseReceipt $record) => $record && $record->status !== 'draft')
                ->columns(['md' => 6])->columnSpanFull()->schema([
                    Select::make('supplier_id')->label('Fornecedor')->options(fn () => self::supplierOptions())->searchable()->native(false)->required()->columnSpan(['md' => 2]),
                    TextInput::make('order_number')->label('Nº da ordem de compra')->placeholder('Ex.: OC-123')
                        ->helperText('Informe o número da ordem emitida pelo fornecedor.')->required()->maxLength(100),
                    DatePicker::make('received_at')->label('Recebido em')->default(today())->required()->columnSpan(['md' => 2]),
                    TextEntry::make('receipt_status')->label('Situação')->badge()
                        ->state(fn (?PurchaseReceipt $record) => PurchaseReceipt::STATUSES[$record?->status ?? 'draft'])
                        ->color(fn (?PurchaseReceipt $record) => match ($record?->status) {
                            'pending', 'partial' => 'warning', 'linked' => 'success', 'canceled' => 'danger', default => 'gray',
                        }),
                ]),
            ReceiptItemsForm::section(),
            Section::make('Observações')->compact()->collapsible()->collapsed(fn (?PurchaseReceipt $record) => blank($record?->notes))
                ->columnSpanFull()->schema([Textarea::make('notes')->hiddenLabel()->rows(2)->maxLength(5000)
                ->disabled(fn (?PurchaseReceipt $record) => $record && $record->status !== 'draft')]),
            ReceiptItemsForm::summary(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('received_at', 'desc')->columns([
            TextColumn::make('order_number')->label('Nº da ordem de compra')->searchable()->sortable(),
            TextColumn::make('supplier.name')->label('Fornecedor')->searchable()->sortable(),
            TextColumn::make('received_at')->label('Recebido em')->date('d/m/Y')->sortable(),
            TextColumn::make('status')->label('Situação')->badge()->formatStateUsing(fn ($state) => PurchaseReceipt::STATUSES[$state] ?? $state),
            TextColumn::make('confirmed_at')->label('Confirmado em')->dateTime('d/m/Y H:i')->toggleable(),
        ])->filters([
            SelectFilter::make('status')->label('Situação')->options(PurchaseReceipt::STATUSES),
            SelectFilter::make('supplier_id')->label('Fornecedor')->options(fn () => self::supplierOptions())->searchable(),
            Filter::make('period')->label('Período')->schema([
                DatePicker::make('from')->label('De'), DatePicker::make('until')->label('Até'),
            ])->query(fn (Builder $query, array $data) => $query
                ->when($data['from'] ?? null, fn ($query, $date) => $query->whereDate('received_at', '>=', $date))
                ->when($data['until'] ?? null, fn ($query, $date) => $query->whereDate('received_at', '<=', $date))),
        ])->recordActions([EditAction::make()->label('Abrir')]);
    }

    public static function getRelations(): array
    {
        return [RelationManagers\ItemsRelationManager::class, AttachmentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPurchaseReceipts::route('/'),
            'create' => Pages\CreatePurchaseReceipt::route('/create'),
            'edit' => Pages\EditPurchaseReceipt::route('/{record}/edit'),
        ];
    }
}
