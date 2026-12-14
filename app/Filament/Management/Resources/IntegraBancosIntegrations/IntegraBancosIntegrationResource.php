<?php

namespace App\Filament\Management\Resources\IntegraBancosIntegrations;

use App\Filament\Management\Resources\IntegraBancosIntegrations\Pages\ListIntegraBancosIntegrations;
use App\Filament\Support\IntegraBancosAction;
use App\Models\IntegraBancosIntegration;
use App\Services\Financial\Banking\Providers\IntegraBancosTokenManager;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class IntegraBancosIntegrationResource extends Resource
{
    protected static ?string $model = IntegraBancosIntegration::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?string $modelLabel = 'Integração Integra Bancos';

    protected static ?string $pluralModelLabel = 'Integra Bancos — Softhouse';

    public static function form(Schema $schema): Schema
    {
        $fields = [Select::make('environment')->label('Ambiente')->options(['sandbox' => 'Homologação', 'production' => 'Produção'])
            ->required()->unique(ignoreRecord: true)->disabledOn('edit')];
        foreach (['client_id' => 'Client ID', 'client_secret' => 'Client Secret', 'username' => 'E-mail OAuth', 'password' => 'Senha OAuth', 'secret_key' => 'Chave de criptografia (32 bytes)'] as $key => $label) {
            $field = TextInput::make('credential_'.$key)->label($label)->password()->revealable()->autocomplete('new-password')
                ->required(fn (?IntegraBancosIntegration $record): bool => ! $record)->dehydrated(fn ($state): bool => filled($state));
            if ($key === 'secret_key') {
                $field->length(32);
            }
            $fields[] = $field;
        }

        return $schema->components([Section::make('Credenciais da softhouse')->description('Separadas por ambiente e armazenadas criptografadas. Deixe campos vazios na edição para preservar os valores. Alterar a identidade OAuth invalida os tokens anteriores.')->columns(2)->schema($fields)]);
    }

    public static function prepare(array $data, ?IntegraBancosIntegration $record = null): array
    {
        $credentials = (array) $record?->credentials;
        foreach (['client_id', 'client_secret', 'username', 'password', 'secret_key'] as $field) {
            if (filled($data['credential_'.$field] ?? null)) {
                $credentials[$field] = $data['credential_'.$field];
            }
            unset($data['credential_'.$field]);
        }
        if (strlen($credentials['secret_key'] ?? '') !== 32) {
            throw ValidationException::withMessages(['credential_secret_key' => 'A chave deve conter exatamente 32 bytes.']);
        }

        return [...$data, 'credentials' => $credentials];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('environment')->label('Ambiente')->badge(),
            TextColumn::make('issuers_count')->label('Emitentes')->counts('issuers'),
            TextColumn::make('updated_at')->label('Atualização')->dateTime('d/m/Y H:i'),
        ])->recordActions([
            EditAction::make()->mutateDataUsing(fn (array $data, IntegraBancosIntegration $record): array => static::prepare($data, $record)),
            Action::make('authenticate')->label('Verificar autenticação')->authorize('update')->action(function (IntegraBancosIntegration $record, Action $action): void {
                Gate::authorize('update', $record);
                IntegraBancosAction::run($action, function () use ($record): void {
                    app(IntegraBancosTokenManager::class)->token($record);
                    Notification::make()->title('Token OAuth disponível')->success()->send();
                });
            }),
        ])->toolbarActions([CreateAction::make()->label('Integração da softhouse')->mutateDataUsing(fn (array $data): array => static::prepare($data))]);
    }

    public static function getPages(): array
    {
        return ['index' => ListIntegraBancosIntegrations::route('/')];
    }
}
