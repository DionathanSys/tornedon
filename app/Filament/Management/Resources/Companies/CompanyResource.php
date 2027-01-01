<?php

namespace App\Filament\Management\Resources\Companies;

use App\Filament\Management\Resources\Companies\Pages\CreateCompany;
use App\Filament\Management\Resources\Companies\Pages\EditCompany;
use App\Filament\Management\Resources\Companies\Pages\ListCompanies;
use App\Filament\Management\Resources\Companies\RelationManagers\InvoiceSequenceRelationManager;
use App\Filament\Management\Resources\Companies\RelationManagers\NfeSequencesRelationManager;
use App\Filament\Management\Resources\Companies\RelationManagers\NfseSequencesRelationManager;
use App\Filament\Management\Resources\Companies\RelationManagers\ProductionOrderSequenceRelationManager;
use App\Filament\Management\Resources\Companies\RelationManagers\ProductionRequestSequenceRelationManager;
use App\Filament\Management\Resources\Companies\RelationManagers\ProductSequenceRelationManager;
use App\Filament\Management\Resources\Companies\RelationManagers\QuoteSequenceRelationManager;
use App\Filament\Management\Resources\Companies\RelationManagers\RequisitionSequenceRelationManager;
use App\Filament\Management\Resources\Companies\RelationManagers\ServiceOrderSequenceRelationManager;
use App\Filament\Management\Resources\Companies\RelationManagers\ServiceSequenceRelationManager;
use App\Filament\Management\Resources\Companies\Schemas\CompanyCertificateSchema;
use App\Filament\Management\Resources\Companies\Support\CompanyCertificateOverview;
use App\Models\Company;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class CompanyResource extends Resource
{
    protected static ?string $model = Company::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Gestao';

    protected static ?string $modelLabel = 'Empresa';

    protected static ?string $pluralModelLabel = 'Empresas';

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        $metadata = array_map(fn (string $column): string => 'company_digital_certificates.'.$column, [
            'id', 'company_id', 'status', 'holder_document', 'holder_name', 'issuer',
            'valid_from', 'valid_until', 'activated_at', 'integranotas_environment',
            'integranotas_synced_at', 'created_at',
        ]);

        return parent::getEloquentQuery()->with([
            'activeDigitalCertificate' => fn ($query) => $query->select($metadata),
            'pendingDigitalCertificate' => fn ($query) => $query->select($metadata),
            'latestDigitalCertificate' => fn ($query) => $query->select($metadata),
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Empresa')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label('Nome')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('document_number')
                        ->label('Documento')
                        ->maxLength(255),
                    TextInput::make('email')
                        ->label('E-mail')
                        ->email()
                        ->maxLength(255),
                    TextInput::make('phone')
                        ->label('Telefone')
                        ->maxLength(255),
                    TextInput::make('state_tax_id')
                        ->label('Inscricao estadual')
                        ->maxLength(255),
                    TextInput::make('municipal_tax_id')
                        ->label('Inscricao municipal')
                        ->maxLength(255),
                    Toggle::make('is_active')
                        ->label('Ativa')
                        ->default(true),
                ]),
            Section::make('Endereco')
                ->columns(2)
                ->schema([
                    TextInput::make('address.street')
                        ->label('Rua'),
                    TextInput::make('address.number')
                        ->label('Numero'),
                    TextInput::make('address.complement')
                        ->label('Complemento'),
                    TextInput::make('address.zip_code')
                        ->label('CEP'),
                    TextInput::make('address.city')
                        ->label('Cidade'),
                    TextInput::make('address.state')
                        ->label('UF'),
                ]),
            CompanyCertificateSchema::make(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('document_number')
                    ->label('Documento')
                    ->searchable(),
                TextColumn::make('certificate_status')
                    ->label('Certificado A1')
                    ->state(fn (Company $record): string => CompanyCertificateOverview::status($record))
                    ->formatStateUsing(fn (string $state): string => CompanyCertificateOverview::labels()[$state])
                    ->badge()->color(fn (string $state): string => CompanyCertificateOverview::color($state)),
                TextColumn::make('activeDigitalCertificate.valid_until')
                    ->label('Validade do A1')->dateTime('d/m/Y H:i')->sortable()->placeholder('—'),
                TextColumn::make('certificate_update')
                    ->label('Atualização do A1')
                    ->state(fn (Company $record): string => CompanyCertificateOverview::pendingLabel($record))
                    ->badge()->color(fn (Company $record): string => $record->pendingDigitalCertificate ? 'warning' : 'gray'),
                TextColumn::make('email')
                    ->label('E-mail')
                    ->searchable(),
                TextColumn::make('users_count')
                    ->label('Usuarios')
                    ->counts('users')
                    ->badge(),
                IconColumn::make('is_active')
                    ->label('Ativa')
                    ->boolean(),
                TextColumn::make('updated_at')
                    ->label('Atualizada em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('digital_certificate_status')
                    ->label('Situação do certificado')
                    ->options([
                        ...CompanyCertificateOverview::labels(),
                        'valid' => 'Válido (mais de 60 dias)',
                        'pending' => 'Com atualização pendente',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => CompanyCertificateOverview::applyFilter($query, $data['value'] ?? null)),
            ])
            ->defaultSort('name');
    }

    public static function getRelations(): array
    {
        return [
            RelationGroup::make('Sequências', [
                NfeSequencesRelationManager::class,
                NfseSequencesRelationManager::class,
                ProductSequenceRelationManager::class,
                ServiceSequenceRelationManager::class,
                QuoteSequenceRelationManager::class,
                RequisitionSequenceRelationManager::class,
                ServiceOrderSequenceRelationManager::class,
                ProductionOrderSequenceRelationManager::class,
                ProductionRequestSequenceRelationManager::class,
                InvoiceSequenceRelationManager::class,
            ]),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCompanies::route('/'),
            'create' => CreateCompany::route('/create'),
            'edit' => EditCompany::route('/{record}/edit'),
        ];
    }
}
