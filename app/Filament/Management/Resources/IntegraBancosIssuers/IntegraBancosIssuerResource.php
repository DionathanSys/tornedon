<?php

namespace App\Filament\Management\Resources\IntegraBancosIssuers;

use App\Filament\Management\Resources\IntegraBancosIssuers\Pages\ListIntegraBancosIssuers;
use App\Filament\Support\IntegraBancosAction;
use App\Models\Company;
use App\Models\IntegraBancosIntegration;
use App\Models\IntegraBancosIssuer;
use App\Services\Financial\Banking\IntegraBancosProvisioningService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use UnitEnum;

class IntegraBancosIssuerResource extends Resource
{
    protected static ?string $model = IntegraBancosIssuer::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office';

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?string $modelLabel = 'Emitente Integra Bancos';

    protected static ?string $pluralModelLabel = 'Emitentes Integra Bancos';

    public static function form(Schema $schema): Schema
    {
        $fields = [];
        foreach (['nome' => 'Nome fantasia', 'razao' => 'Razão social', 'telefone' => 'Telefone (somente números)', 'email' => 'E-mail', 'rua' => 'Rua', 'numero' => 'Número', 'complemento' => 'Complemento', 'bairro' => 'Bairro', 'codigo_municipio' => 'Código IBGE do município', 'nome_municipio' => 'Município', 'uf' => 'UF', 'cep' => 'CEP (somente números)'] as $key => $label) {
            $fields[] = TextInput::make('registration.'.$key)->label($label)->maxLength(60)->required(! in_array($key, ['email', 'complemento'], true));
        }

        return $schema->components([
            Section::make('Vínculo')->columns(2)->schema([
                Select::make('company_id')->label('Empresa')->options(fn () => Company::where('is_active', true)->pluck('name', 'id'))
                    ->searchable()->required()->disabledOn('edit')->live()->afterStateUpdated(function ($state, Set $set): void {
                        $company = Company::find($state);
                        if (! $company) {
                            return;
                        }
                        $address = (array) $company->address;
                        $set('registration', [
                            'nome' => $company->name, 'razao' => $company->name, 'telefone' => preg_replace('/\D/', '', $company->phone ?? ''), 'email' => $company->email,
                            'rua' => $address['street'] ?? '', 'numero' => $address['number'] ?? '', 'complemento' => $address['complement'] ?? '',
                            'bairro' => $address['neighborhood'] ?? '', 'codigo_municipio' => $address['city_code'] ?? '',
                            'nome_municipio' => $address['city'] ?? '', 'uf' => $address['state'] ?? '', 'cep' => preg_replace('/\D/', '', $address['zip_code'] ?? ''),
                        ]);
                    }),
                Select::make('integra_bancos_integration_id')->label('Integração / ambiente')->options(fn () => IntegraBancosIntegration::pluck('environment', 'id'))->required()->disabledOn('edit'),
                TextInput::make('existing_api_key')->label('Chave de emitente já existente (opcional)')->password()->revealable()->autocomplete('new-password')
                    ->helperText('Use para vincular um emitente já cadastrado no provedor. Vazio mantém a chave atual.')->dehydrated(fn ($state): bool => filled($state)),
            ]),
            Section::make('Dados enviados à Integra Bancos')->description('CPF/CNPJ é obtido do cadastro da empresa. Após salvar, execute Cadastrar no provedor ou Atualizar no provedor.')->columns(2)->schema($fields),
        ]);
    }

    public static function prepare(array $data, ?IntegraBancosIssuer $record = null): array
    {
        if ($record) {
            $data['company_id'] = $record->company_id;
            $data['integra_bancos_integration_id'] = $record->integra_bancos_integration_id;
        }
        Validator::make($data, [
            'company_id' => ['required', Rule::exists('companies', 'id'), Rule::unique('integra_bancos_issuers')->where('integra_bancos_integration_id', $data['integra_bancos_integration_id'] ?? null)->ignore($record?->id)],
            'integra_bancos_integration_id' => ['required', Rule::exists('integra_bancos_integrations', 'id')],
        ])->validate();
        $credentials = (array) $record?->credentials;
        $credentials['webhook_token'] ??= Str::random(64);
        if (filled($data['existing_api_key'] ?? null)) {
            $credentials['x_api_key'] = $data['existing_api_key'];
            $data['status'] = 'registered';
            $data['registered_at'] = now();
        }
        unset($data['existing_api_key']);

        return [...$data, 'credentials' => $credentials];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('company.name')->label('Empresa')->searchable(),
            TextColumn::make('integration.environment')->label('Ambiente')->badge(),
            TextColumn::make('status')->label('Situação')->badge()->formatStateUsing(fn ($state) => match ($state) {
                'pending' => 'Pendente', 'registered' => 'Vinculado', 'registering' => 'Cadastrando', 'uncertain' => 'Conferir no provedor', 'rejected' => 'Rejeitado', default => $state,
            }),
            TextColumn::make('registered_at')->label('Vinculado em')->dateTime('d/m/Y H:i'),
        ])->recordActions([
            EditAction::make()->mutateDataUsing(fn (array $data, IntegraBancosIssuer $record): array => static::prepare($data, $record)),
            Action::make('register')->label('Cadastrar no provedor')->authorize('update')->requiresConfirmation()
                ->visible(fn (IntegraBancosIssuer $record): bool => in_array($record->status, ['pending', 'rejected'], true))
                ->action(function (IntegraBancosIssuer $record, Action $action): void {
                    Gate::authorize('update', $record);
                    IntegraBancosAction::run($action, function () use ($record): void {
                        app(IntegraBancosProvisioningService::class)->register($record);
                        Notification::make()->title('Emitente cadastrado na Integra Bancos')->success()->send();
                    });
                }),
            Action::make('synchronize')->label('Atualizar no provedor / webhook')->authorize('update')->requiresConfirmation()
                ->visible(fn (IntegraBancosIssuer $record): bool => $record->status === 'registered')
                ->action(function (IntegraBancosIssuer $record, Action $action): void {
                    Gate::authorize('update', $record);
                    IntegraBancosAction::run($action, function () use ($record): void {
                        app(IntegraBancosProvisioningService::class)->update($record);
                        Notification::make()->title('Dados e webhook atualizados na Integra Bancos')->success()->send();
                    });
                }),
        ])->toolbarActions([CreateAction::make()->label('Emitente')->mutateDataUsing(fn (array $data): array => static::prepare($data))]);
    }

    public static function getPages(): array
    {
        return ['index' => ListIntegraBancosIssuers::route('/')];
    }
}
