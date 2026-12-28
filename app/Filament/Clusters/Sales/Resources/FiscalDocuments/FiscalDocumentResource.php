<?php

namespace App\Filament\Clusters\Sales\Resources\FiscalDocuments;

use App\Enum\FiscalDocument\OperationType;
use App\Filament\Clusters\Sales\Resources\FiscalDocuments\Pages\CreateFiscalDocument;
use App\Filament\Clusters\Sales\Resources\FiscalDocuments\Pages\EditFiscalDocument;
use App\Filament\Clusters\Sales\Resources\FiscalDocuments\Pages\ListFiscalDocuments;
use App\Filament\Clusters\Sales\Resources\FiscalDocuments\Schemas\FiscalDocumentForm;
use App\Filament\Clusters\Sales\Resources\FiscalDocuments\Tables\FiscalDocumentsTable;
use App\Models\FiscalDocument;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class FiscalDocumentResource extends Resource
{
    protected static ?string $model = FiscalDocument::class;

    protected static ?string $recordTitleAttribute = 'document_number';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::DocumentText;

    protected static ?string $slug = 'nf-saida';

    protected static string|UnitEnum|null $navigationGroup = 'Vendas';

    protected static ?string $modelLabel = 'Nota de Saída';

    protected static ?string $pluralModelLabel = 'Notas de Saída';

    protected static ?int $navigationSort = 5;

    public static function getGloballySearchableAttributes(): array
    {
        return ['document_number', 'document_key'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return filled($record->document_key) ? ['Chave de acesso' => $record->document_key] : [];
    }

    public static function form(Schema $schema): Schema
    {
        return FiscalDocumentForm::configure($schema);
    }

    /**
     * Restringe o resource às notas de saída da empresa atual.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['taxDetail', 'payload'])
            ->where('company_id', Filament::getTenant()->id)
            ->where('operation_type', OperationType::SAIDA->value);
    }

    public static function table(Table $table): Table
    {
        return FiscalDocumentsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFiscalDocuments::route('/'),
            'create' => CreateFiscalDocument::route('/create'),
            'edit' => EditFiscalDocument::route('/{record}/edit'),
        ];
    }
}
