<?php

namespace App\Filament\Clusters\Financial\Resources\BankAccountConnections;

use App\Filament\Clusters\Financial\BankingCluster;
use App\Filament\Clusters\Financial\Resources\BankAccountConnections\Pages\ListBankAccountConnections;
use App\Filament\Support\IntegraBancosAction;
use App\Models\Bank;
use App\Models\BankAccountConnection;
use App\Models\BillingProvider;
use App\Models\FinancialAccount;
use App\Models\IntegraBancosIssuer;
use App\Services\Financial\Banking\IntegraBancosAuthSchema;
use App\Services\Financial\Banking\IntegraBancosProvisioningService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class BankAccountConnectionResource extends Resource
{
    protected static ?string $model = BankAccountConnection::class;

    protected static ?string $cluster = BankingCluster::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    protected static ?string $modelLabel = 'Banco integrado';

    protected static ?string $pluralModelLabel = 'Bancos integrados';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('company_id', Filament::getTenant()->id);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Banco da empresa')->description('O emitente deve ser provisionado no Management. Cada banco possui um único cadastro por empresa e ambiente.')->columns(2)->schema([
                Select::make('integra_bancos_issuer_id')->label('Emitente / ambiente')->required()
                    ->disabled(fn (?BankAccountConnection $record): bool => filled($record?->integra_bancos_issuer_id))->dehydrated()
                    ->options(fn () => IntegraBancosIssuer::with('integration')->where('company_id', Filament::getTenant()->id)->where('status', 'registered')->get()
                        ->mapWithKeys(fn ($issuer) => [$issuer->id => $issuer->integration->environment === 'production' ? 'Produção' : 'Homologação'])),
                Select::make('bank_id')->label('Banco')->required()->searchable()->disabledOn('edit')
                    ->rules(fn (Get $get, ?BankAccountConnection $record): array => [Rule::unique('bank_account_connections', 'bank_id')
                        ->where('company_id', Filament::getTenant()->id)
                        ->where('environment', IntegraBancosIssuer::where('company_id', Filament::getTenant()->id)->find($get('integra_bancos_issuer_id'))?->integration?->environment)
                        ->ignore($record?->id)])
                    ->options(fn () => Bank::where('is_active', true)->get()->filter(fn (Bank $bank) => $bank->supportsIntegraBancosCredentials())->pluck('display_name', 'id')),
                Select::make('financial_account_id')->label('Conta financeira')->required()->searchable()
                    ->options(fn () => FinancialAccount::where('company_id', Filament::getTenant()->id)->where('is_active', true)->pluck('name', 'id')),
                Select::make('status')->label('Situação')->options(['inactive' => 'Inativo', 'active' => 'Ativo', 'suspended' => 'Emissão suspensa (acompanhar boletos)'])->default('inactive')->required()
                    ->helperText('Ative após configurar as credenciais e homologar as operações.'),
            ]),
            Section::make('Parâmetros operacionais')->description('Dados do contrato bancário, como convênio, carteira, conta e chave PIX. Não informe senhas nestes campos.')->schema([
                Textarea::make('settings.cobranca')->label('Boleto (JSON)')->rows(6)
                    ->formatStateUsing(fn ($state) => json_encode($state ?: new \stdClass, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))
                    ->rules(['nullable', 'json'])->dehydrateStateUsing(fn ($state) => json_decode($state ?: '{}', true)),
                Textarea::make('settings.pix')->label('PIX (JSON)')->rows(4)
                    ->formatStateUsing(fn ($state) => json_encode($state ?: new \stdClass, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))
                    ->rules(['nullable', 'json'])->dehydrateStateUsing(fn ($state) => json_decode($state ?: '{}', true)),
                Select::make('settings.webhook_amount_mode')->label('Valores recebidos no webhook')->options([
                    'unknown' => 'Não homologado — revisar parciais', 'incremental' => 'Valor de cada recebimento', 'cumulative' => 'Total acumulado recebido',
                ])->default('unknown')->required(),
            ]),
        ]);
    }

    public static function prepare(array $data, ?BankAccountConnection $record = null): array
    {
        Gate::authorize($record ? 'update' : 'create', $record ?? BankAccountConnection::class);
        $company = Filament::getTenant();
        $issuer = IntegraBancosIssuer::with('integration')->where('company_id', $company->id)->where('status', 'registered')->find($data['integra_bancos_issuer_id'] ?? null);
        Validator::make($data, [
            'integra_bancos_issuer_id' => ['required', Rule::in($issuer ? [$issuer->id] : [])],
            'financial_account_id' => ['required', Rule::exists('financial_accounts', 'id')->where('company_id', $company->id)->where('is_active', true)],
            'status' => ['required', Rule::in(['active', 'inactive', 'suspended'])],
        ])->validate();
        $bankId = $record?->bank_id ?? ($data['bank_id'] ?? null);
        $bank = Bank::where('is_active', true)->find($bankId);
        Validator::make(['bank_id' => $bankId], ['bank_id' => ['required', Rule::in($bank?->supportsIntegraBancosCredentials() ? [$bank->id] : []),
            Rule::unique('bank_account_connections')->where('company_id', $company->id)->where('environment', $issuer->integration->environment)->ignore($record?->id),
        ]])->validate();
        $settings = [...(array) $record?->settings, ...Arr::only($data['settings'] ?? [], ['cobranca', 'pix', 'webhook_amount_mode'])];

        return [
            'company_id' => $company->id, 'bank_id' => $bankId, 'financial_account_id' => $data['financial_account_id'],
            'integra_bancos_issuer_id' => $issuer->id, 'environment' => $issuer->integration->environment,
            'billing_provider_id' => BillingProvider::where('key', 'integrabancos')->firstOrFail()->id,
            'settings' => $settings, 'status' => $data['status'],
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('bank.name')->label('Banco')->searchable(),
            TextColumn::make('financialAccount.name')->label('Conta financeira'),
            TextColumn::make('environment')->label('Ambiente')->badge(),
            TextColumn::make('status')->label('Situação')->badge(),
            TextColumn::make('settings.banking_auth.boleto.status')->label('Credenciais boleto')->placeholder('Não enviadas')->formatStateUsing(static::credentialStatusLabel(...)),
            TextColumn::make('settings.banking_auth.pix.status')->label('Credenciais PIX')->placeholder('Não enviadas')->formatStateUsing(static::credentialStatusLabel(...)),
        ])->recordActions([
            EditAction::make()->mutateDataUsing(fn (array $data, BankAccountConnection $record): array => static::prepare($data, $record)),
            static::credentialsAction('boleto'),
            static::credentialsAction('pix'),
        ])->toolbarActions([CreateAction::make()->label('Integrar banco')->mutateDataUsing(fn (array $data): array => static::prepare($data))]);
    }

    public static function credentialsAction(string $modality): Action
    {
        return Action::make('credentials_'.$modality)->label('Credenciais '.($modality === 'pix' ? 'PIX' : 'boleto'))->authorize('update')
            ->visible(fn (BankAccountConnection $record): bool => $record->integra_bancos_issuer_id !== null && $record->bank->supportsIntegraBancosCredentials($modality))
            ->modalDescription('Envia as credenciais ao banco via Integra Bancos. Senhas e arquivos não serão guardados no cadastro local. Aceitação não equivale à homologação de emissão.')
            ->schema(function (BankAccountConnection $record) use ($modality): array {
                Gate::authorize('update', $record);
                if (! $record->bank->supportsIntegraBancosCredentials($modality)) {
                    return [];
                }
                $fields = [];
                foreach (app(IntegraBancosAuthSchema::class)->fields($record->bank, $modality) as $name => $definition) {
                    if ($definition['file']) {
                        $field = FileUpload::make($name)->storeFiles(false)->maxSize(5120);
                    } elseif ($definition['type'] === 'boolean') {
                        $field = Toggle::make($name);
                    } elseif ($definition['enum'] !== null) {
                        $field = Select::make($name)->options(collect($definition['enum'])->mapWithKeys(fn ($value) => [(string) $value => (string) $value])->all());
                    } else {
                        $field = TextInput::make($name)->autocomplete('new-password');
                        if (in_array($definition['type'], ['integer', 'number'], true)) {
                            $field->numeric();
                        } else {
                            $field->password()->revealable();
                        }
                    }
                    // File rules apply after the backend converts uploads to Base64.
                    $fields[] = $field->label($definition['label'])->helperText($definition['description'])
                        ->required($definition['required'])->rules($definition['file'] ? [] : $definition['rules']);
                }

                return $fields;
            })->action(function (BankAccountConnection $record, array $data, Action $action) use ($modality): void {
                Gate::authorize('update', $record);
                IntegraBancosAction::run($action, function () use ($record, $modality, $data): void {
                    app(IntegraBancosProvisioningService::class)->submitCredentials($record, $modality, $data);
                    Notification::make()->title('Credenciais aceitas pela Integra Bancos')->body('Homologue emissão e recebimento antes de ativar a operação.')->success()->send();
                });
            });
    }

    public static function credentialStatusLabel(?string $state): string
    {
        return match ($state) {
            'accepted' => 'Aceitas', 'rejected' => 'Rejeitadas', 'sending' => 'Enviando', 'uncertain' => 'Conferir envio', default => $state ?? 'Não enviadas',
        };
    }

    public static function getPages(): array
    {
        return ['index' => ListBankAccountConnections::route('/')];
    }
}
