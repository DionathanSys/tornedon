<?php

namespace App\Filament\Management\Resources\Banks;

use App\Filament\Management\Resources\Banks\Pages\CreateBank;
use App\Filament\Management\Resources\Banks\Pages\EditBank;
use App\Filament\Management\Resources\Banks\Pages\ListBanks;
use App\Filament\Support\IntegraBancosAction;
use App\Models\Bank;
use App\Models\User;
use App\Services\Financial\Banking\IntegraBancosAuthSchema;
use App\Services\Financial\Banking\IntegraBancosBankCatalogService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class BankResource extends Resource
{
    protected static ?string $model = Bank::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?string $modelLabel = 'Banco';

    protected static ?string $pluralModelLabel = 'Bancos';

    protected static ?int $navigationSort = 10;

    public static function canViewAny(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->canManageProviders();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Cadastro do banco')
                ->columns(2)
                ->schema([
                    TextInput::make('code')
                        ->label('Codigo')
                        ->required()
                        ->maxLength(20),
                    TextInput::make('name')
                        ->label('Nome')
                        ->required()
                        ->maxLength(255),
                    Toggle::make('is_active')
                        ->label('Ativo')
                        ->default(true),
                ]),
            Section::make('Integra Bancos')->description('Sincronize o contrato do provedor e habilite este banco para as empresas. Ajustes manuais nos campos são preservados nas próximas sincronizações.')->schema([
                Toggle::make('integrabancos_enabled')->label('Habilitar integração para as empresas')->default(false)
                    ->afterStateHydrated(fn (Toggle $component, ?Bank $record) => $component->state((bool) data_get($record?->metadata, 'integrabancos.enabled', false))),
                ...static::credentialEditors(),
            ]),
        ]);
    }

    public static function credentialEditors(): array
    {
        $editors = [];
        foreach (['boleto' => 'Credenciais de boleto', 'pix' => 'Credenciais de PIX'] as $modality => $label) {
            $editors[] = Repeater::make('auth_fields_'.$modality)->label($label)->defaultItems(0)->columns(3)
                ->addActionLabel('Adicionar campo de credencial')->collapsible()->itemLabel(fn (array $state): ?string => $state['label'] ?? $state['name'] ?? null)
                ->afterStateHydrated(fn (Repeater $component, ?Bank $record) => $component->state(app(IntegraBancosAuthSchema::class)->editorFields($record?->integraBancosAuthSchema($modality) ?? [])))
                ->schema([
                    TextInput::make('name')->label('Nome na API')->required()->regex('/^[a-zA-Z_][a-zA-Z0-9_]*$/'),
                    TextInput::make('label')->label('Rótulo no formulário')->required()->maxLength(255),
                    Select::make('type')->label('Tipo')->options(['string' => 'Texto', 'boolean' => 'Sim/não', 'integer' => 'Inteiro', 'number' => 'Número'])->default('string')->required(),
                    Toggle::make('required')->label('Obrigatório')->default(true),
                    Toggle::make('file')->label('Arquivo enviado em Base64')->default(false),
                    TextInput::make('max_length')->label('Tamanho máximo do texto')->numeric()->minValue(1),
                    TextInput::make('min_length')->label('Tamanho mínimo do texto')->numeric()->minValue(0),
                    Textarea::make('description')->label('Orientação para a empresa')->columnSpanFull()->maxLength(4000),
                    TextInput::make('pattern')->label('Expressão regular (opcional)'),
                    Textarea::make('options')->label('Valores permitidos (lista JSON opcional)')->rules(['nullable', 'json']),
                ]);
        }

        return $editors;
    }

    public static function prepare(array $data, ?Bank $record = null): array
    {
        $metadata = (array) $record?->metadata;
        $contract = $metadata['integrabancos'] ?? [];
        $schemas = app(IntegraBancosAuthSchema::class);
        foreach (['boleto', 'pix'] as $modality) {
            if (! array_key_exists('auth_fields_'.$modality, $data)) {
                continue;
            }
            $edited = $schemas->fromEditor($data['auth_fields_'.$modality] ?? []);
            $current = $schemas->fromEditor($schemas->editorFields($record?->integraBancosAuthSchema($modality) ?? []));
            if ($edited !== $current) {
                $contract['auth_overrides'][$modality] = $edited;
            }
        }
        $contract['enabled'] = (bool) ($data['integrabancos_enabled'] ?? $contract['enabled'] ?? false);
        if ($contract['enabled'] && ((! ($contract['available'] ?? false)) || (int) ($contract['provider_code'] ?? -1) !== (int) ($data['code'] ?? $record?->code))) {
            throw ValidationException::withMessages(['integrabancos_enabled' => 'Sincronize o contrato deste banco antes de habilitá-lo.']);
        }
        $metadata['integrabancos'] = $contract;

        return [...Arr::only($data, ['code', 'name', 'is_active']), 'metadata' => $metadata];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->label('Codigo')->searchable()->sortable(),
                TextColumn::make('name')->label('Nome')->searchable()->sortable(),
                IconColumn::make('is_active')->label('Ativo')->boolean(),
                IconColumn::make('metadata.integrabancos.available')->label('Disponível na Integra Bancos')->boolean(),
                IconColumn::make('metadata.integrabancos.enabled')->label('Integração habilitada')->boolean(),
                TextColumn::make('metadata.integrabancos.synced_at')->label('Contrato sincronizado')->dateTime('d/m/Y H:i'),
            ])
            ->recordActions([
                EditAction::make()->iconButton()->mutateDataUsing(fn (array $data, Bank $record): array => static::prepare($data, $record)),
                Action::make('contract')->label('Ver contrato sincronizado')->visible(fn (Bank $record) => filled(data_get($record->metadata, 'integrabancos.synced_at')))
                    ->schema([Textarea::make('contract')->label('Contrato e alterações da última sincronização')->rows(18)->disabled()
                        ->default(fn (Bank $record) => json_encode(data_get($record->metadata, 'integrabancos'), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))])->modalSubmitAction(false),
                Action::make('restore_auth')->label('Usar campos do provedor')->requiresConfirmation()
                    ->visible(fn (Bank $record) => ! empty(data_get($record->metadata, 'integrabancos.auth_overrides')))
                    ->action(function (Bank $record): void {
                        Gate::authorize('update', $record);
                        $metadata = (array) $record->fresh()->metadata;
                        unset($metadata['integrabancos']['auth_overrides']);
                        $record->update(['metadata' => $metadata]);
                        Notification::make()->title('Campos do contrato sincronizado restaurados')->success()->send();
                    }),
            ])
            ->toolbarActions([
                CreateAction::make()->label('Banco')->mutateDataUsing(fn (array $data): array => static::prepare($data)),
                Action::make('sync_integrabancos')->label('Sincronizar Integra Bancos')->requiresConfirmation()
                    ->modalDescription('Atualiza os contratos por código bancário e cadastra bancos ausentes. Preserva nomes locais, situação, habilitação e ajustes manuais. Novos bancos ficam com a integração desabilitada até sua revisão.')
                    ->action(function (Action $action): void {
                        $user = Filament::auth()->user();
                        abort_unless($user instanceof User && $user->canManageProviders(), 403);
                        IntegraBancosAction::run($action, function (): void {
                            $result = app(IntegraBancosBankCatalogService::class)->synchronize();
                            Notification::make()->title('Catálogo Integra Bancos sincronizado')
                                ->body($result['created'].' bancos novos; '.$result['updated'].' atualizados; '.count($result['changed']).' com alterações nos campos; '.count($result['availability_changed']).' com disponibilidade alterada. Habilite os bancos desejados na edição.')->success()->send();
                        });
                    }),
            ])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBanks::route('/'),
            'create' => CreateBank::route('/create'),
            'edit' => EditBank::route('/{record}/edit'),
        ];
    }
}
