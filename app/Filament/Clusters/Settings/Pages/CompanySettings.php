<?php

namespace App\Filament\Clusters\Settings\Pages;

use App\Filament\Clusters\Settings\SettingsCluster;
use App\Filament\Concerns\AuthorizesCompanyPermission;
use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Services\Access\CompanyAuthorization;
use App\Services\Company\CompanyLogoStorageService;
use App\Services\Fiscal\Certificates\CertificateException;
use App\Services\Fiscal\Certificates\DigitalCertificateAccess;
use App\Services\Fiscal\Certificates\DigitalCertificateRotation;
use App\Services\Fiscal\Certificates\IntegranotasCertificateClient;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

class CompanySettings extends Page implements Forms\Contracts\HasForms
{
    use AuthorizesCompanyPermission {
        rolePageAllowed as protected canEditCompany;
    }
    use Forms\Concerns\InteractsWithForms;

    protected static function rolePageAllowed(): bool
    {
        return static::canEditCompany() || app(DigitalCertificateAccess::class)->allows('view') || app(DigitalCertificateAccess::class)->allows();
    }

    public function canSaveCompany(): bool
    {
        return static::canEditCompany();
    }

    protected static function rolePagePermission(): string
    {
        return 'company.update';
    }

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office';

    protected string $view = 'filament.clusters.settings.pages.company-settings';

    // protected static ?string $cluster = SettingsCluster::class;

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?string $navigationLabel = 'Identidade da Empresa';

    protected static ?string $title = 'Identidade da Empresa';

    protected static ?int $navigationSort = 0;

    public ?array $data = [];

    public function mount(): void
    {
        /** @var Company|null $company */
        $company = Filament::getTenant();

        if (! $company) {
            $this->form->fill([]);

            return;
        }

        $this->form->fill([
            'name' => $company->name,
            'email' => $company->email,
            'phone' => $company->phone,
            'document_number' => $company->document_number,
            'logo_path' => $company->logo_path ? [$company->logo_path] : [],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Logo da Empresa')
                    ->visible(fn () => static::canEditCompany())
                    ->description('Imagem exibida nos documentos PDF gerados pelo sistema.')
                    ->icon('heroicon-o-photo')
                    ->schema([
                        Forms\Components\FileUpload::make('logo_path')
                            ->label('Logo')
                            ->image()
                            ->disk(config('uploads.logo_disk'))
                            ->visibility('private')
                            ->directory(fn () => 'logos/'.(Filament::getTenant()?->id ?? 'tmp'))
                            ->getUploadedFileUsing(function (string $file): ?array {
                                /** @var Company|null $company */
                                $company = Filament::getTenant();

                                if (! $company || $file !== $company->logo_path) {
                                    return null;
                                }

                                try {
                                    $disk = Storage::disk(config('uploads.logo_disk'));

                                    if (! $disk->exists($file)) {
                                        return null;
                                    }

                                    return [
                                        'name' => basename($file),
                                        'size' => $disk->size($file),
                                        'type' => $disk->mimeType($file),
                                        'url' => URL::temporarySignedRoute(
                                            'companies.logo',
                                            now()->addMinutes(config('filament.temporary_file_url_expiry_minutes', 30))->endOfHour(),
                                            ['company' => $company],
                                            absolute: false,
                                        ),
                                    ];
                                } catch (\Throwable) {
                                    return null;
                                }
                            })
                            ->getUploadedFileNameForStorageUsing(
                                fn (TemporaryUploadedFile $file): string => 'logo_'.now()->format('YmdHis').'.'.$file->getClientOriginalExtension()
                            )
                            ->imagePreviewHeight('80')
                            ->maxSize(2048)
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp', 'image/svg+xml'])
                            ->helperText('PNG, JPG, WebP ou SVG. Tamanho máximo: 2 MB.')
                            ->columnSpanFull()
                            ->automaticallyResizeImagesToWidth('100')
                            ->automaticallyResizeImagesToHeight('100'),
                    ]),

                Section::make('Dados da Empresa')
                    ->visible(fn () => static::canEditCompany())
                    ->description('Informações básicas exibidas nos documentos.')
                    ->icon('heroicon-o-identification')
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->label('Razão Social / Nome')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('document_number')
                            ->label('CNPJ / CPF')
                            ->maxLength(18),
                        Forms\Components\TextInput::make('email')
                            ->label('E-mail')
                            ->email()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('phone')
                            ->label('Telefone')
                            ->tel()
                            ->maxLength(20),
                    ])
                    ->columns(['md' => 2, 'lg' => 2]),

                Section::make('Certificado Digital')
                    ->description('Gestão única do A1 para IntegraNotas, consulta DF-e e manifestações diretas na SEFAZ.')
                    ->icon('heroicon-o-shield-check')
                    ->schema([
                        TextEntry::make('certificate_access')->label('Como acessar')
                            ->state(fn () => $this->certificateAccessMessage())->columnSpanFull(),
                        TextEntry::make('certificate_status')->label('Situação')->state(fn () => $this->certificateStatus())
                            ->visible(fn () => app(DigitalCertificateAccess::class)->allows('view') || app(DigitalCertificateAccess::class)->allows()),
                    ])
                    ->columns(['md' => 2, 'lg' => 2]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        abort_unless(static::canEditCompany(), 403);
        /** @var Company|null $company */
        $company = Filament::getTenant();

        if (! $company) {
            Notification::make()
                ->title('Erro')
                ->body('Empresa não identificada.')
                ->danger()
                ->send();

            return;
        }

        $data = $this->form->getState();

        try {
            $logoService = app(CompanyLogoStorageService::class);
            $newLogoPath = is_array($data['logo_path']) ? (reset($data['logo_path']) ?: null) : ($data['logo_path'] ?: null);
            $documentNumber = $this->normalizeDocumentNumber($data['document_number'] ?? null);

            Log::info('CompanySettings: salvando configuracoes da empresa', [
                'company_id' => $company->id,
                'user_id' => Auth::id(),
            ]);

            if ($newLogoPath !== $company->logo_path) {
                $logoService->save($company, $newLogoPath);
            }

            $company->update([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'document_number' => $documentNumber,
                'updated_by' => Auth::id(),
            ]);

            Log::info('CompanySettings: configuracoes da empresa salvas com sucesso', [
                'company_id' => $company->id,
                'user_id' => Auth::id(),
                'certificate' => $this->describeCertificatePath($company->fresh()->certificate),
            ]);

            Notification::make()
                ->title('Configurações salvas')
                ->body('As informações da empresa foram atualizadas.')
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Log::error('CompanySettings: erro ao salvar configuracoes da empresa', [
                'company_id' => $company->id,
                'user_id' => Auth::id(),
                'certificate' => $this->describeCertificatePath($company->certificate),
                'erro' => $e->getMessage(),
            ]);

            Notification::make()
                ->title('Erro ao salvar')
                ->body('Ocorreu um erro: '.$e->getMessage())
                ->danger()
                ->send();
        }
    }

    private function normalizeDocumentNumber(?string $documentNumber): ?string
    {
        if (! filled($documentNumber)) {
            return null;
        }

        $normalized = preg_replace('/\D+/', '', $documentNumber);

        return filled($normalized) ? $normalized : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('consultRemoteCertificate')->label('Consultar certificado na IntegraNotas')
                ->visible(fn () => app(DigitalCertificateAccess::class)->allows('view') || app(DigitalCertificateAccess::class)->allows())
                ->action(function (): void {
                    abort_unless(app(DigitalCertificateAccess::class)->allows('view') || app(DigitalCertificateAccess::class)->allows(), 403);
                    try {
                        [$environment, $token] = app(DigitalCertificateRotation::class)->configuration(Filament::getTenant());
                        $metadata = app(IntegranotasCertificateClient::class)->metadata($environment, $token);
                        Notification::make()->title('Certificado remoto — '.($environment === 1 ? 'Produção' : 'Homologação'))
                            ->body('Validade informada: '.$metadata['valid_until'].'. A API não fornece fingerprint; a mesma validade não comprova que é a versão local.')
                            ->info()->send();
                    } catch (\Throwable) {
                        Notification::make()->title('Não foi possível consultar o certificado remoto')->body('Confira ambiente, token e disponibilidade da IntegraNotas.')->danger()->send();
                    }
                }),
            Action::make('updateDigitalCertificate')
                ->label('Atualizar certificado digital')->icon('heroicon-o-shield-check')
                ->visible(fn () => app(DigitalCertificateAccess::class)->allows())
                ->modalDescription('O mesmo A1 será enviado à IntegraNotas no Ambiente Ativo e usado na SEFAZ. Em caso de resultado incerto, utilize Retomar atualização pendente para reenviar a mesma versão.')
                ->fillForm(fn () => ['environment' => $this->certificateEnvironment()])
                ->beforeFormValidated(fn () => $this->throttleCertificateAction())
                ->schema([
                    Forms\Components\Select::make('environment')->label('Ambiente IntegraNotas confirmado')
                        ->options([1 => 'Produção', 2 => 'Homologação'])->disabled()->dehydrated()->required(),
                    Forms\Components\FileUpload::make('a1')->label('Certificado A1 (.pfx ou .p12)')
                        ->storeFiles(false)->fetchFileInformation(false)->previewable(false)
                        ->maxSize(1024)->rules(['extensions:pfx,p12'])->required(),
                    Forms\Components\TextInput::make('a1_password')->label('Senha do certificado')
                        ->password()->autocomplete('off')->maxLength(1024)->required(),
                    Forms\Components\TextInput::make('current_password')->label('Sua senha de acesso')
                        ->password()->autocomplete('current-password')->currentPassword(guard: Filament::getAuthGuard())->required(),
                ])
                ->action(function (array $data): void {
                    abort_unless(app(DigitalCertificateAccess::class)->allows(), 403);
                    $file = $data['a1'] ?? null;
                    if (! $file instanceof TemporaryUploadedFile || $file->getSize() > 1048576 ||
                        ! in_array(strtolower($file->getClientOriginalExtension()), ['pfx', 'p12'], true)) {
                        throw ValidationException::withMessages(['a1' => 'Envie um arquivo A1 válido de até 1 MB.']);
                    }
                    try {
                        app(DigitalCertificateRotation::class)->rotate(Filament::getTenant(), $file->get(), $data['a1_password'], (int) $data['environment']);
                        Notification::make()->title('Certificado atualizado na IntegraNotas e na SEFAZ')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Atualização não concluída')
                            ->body($e instanceof CertificateException ? $e->getMessage() : 'Falha interna. Confira a situação e retome a versão pendente antes de outro envio.')
                            ->danger()->send();
                    } finally {
                        $file->delete();
                        $this->mountedActions = [];
                        unset($data);
                    }
                }),
            Action::make('resumeDigitalCertificate')->label('Retomar atualização pendente')
                ->visible(fn () => app(DigitalCertificateAccess::class)->allows() && CompanyDigitalCertificate::where('company_id', Filament::getTenant()?->id)->whereIn('status', ['pending', 'reconciliation_required'])->exists())
                ->modalDescription('Reenvia explicitamente o mesmo certificado pendente ao ambiente e token originais. Não utiliza comparação apenas por titular/validade para presumir sincronização.')
                ->beforeFormValidated(fn () => $this->throttleCertificateAction())
                ->schema([
                    Forms\Components\TextInput::make('current_password')->label('Sua senha de acesso')->password()
                        ->currentPassword(guard: Filament::getAuthGuard())->required(),
                ])
                ->action(function (): void {
                    abort_unless(app(DigitalCertificateAccess::class)->allows(), 403);
                    try {
                        app(DigitalCertificateRotation::class)->resume(Filament::getTenant());
                        Notification::make()->title('Atualização retomada e concluída')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Retomada não concluída')
                            ->body($e instanceof CertificateException ? $e->getMessage() : 'Falha interna; versão pendente preservada.')
                            ->danger()->send();
                    } finally {
                        $this->mountedActions = [];
                    }
                }),
        ];
    }

    private function certificateEnvironment(): ?int
    {
        try {
            return app(DigitalCertificateRotation::class)->configuration(Filament::getTenant())[0];
        } catch (CertificateException) {
            return null;
        }
    }

    private function certificateAccessMessage(): string
    {
        $access = app(DigitalCertificateAccess::class);
        if ($access->allows()) {
            return 'Utilize o botão “Atualizar certificado digital” no topo desta página para enviar o A1 e a senha. A consulta do certificado na IntegraNotas também está no topo.';
        }
        if ($access->allows('view')) {
            return 'Seu usuário pode consultar o certificado. Para atualizá-lo, solicite a permissão “Atualizar certificado digital” (digital_certificate.update) ao responsável pela equipe.';
        }
        if (app(CompanyAuthorization::class)->requiresRoleAuthorization(Filament::auth()->user(), Filament::getTenant(), Filament::getCurrentPanel()?->getId())) {
            return 'Seu papel não tem acesso ao certificado digital. Solicite as permissões “Consultar certificado digital” (digital_certificate.view) e “Atualizar certificado digital” (digital_certificate.update) ao responsável pela equipe.';
        }

        return 'Seu vínculo permite acessar o cadastro da empresa, mas a gestão do certificado digital está restrita ao proprietário (owner) nos vínculos antigos. Acesse com o proprietário ou solicite a configuração de um papel com as permissões específicas de certificado digital.';
    }

    private function throttleCertificateAction(): void
    {
        abort_unless(app(DigitalCertificateAccess::class)->allows(), 403);
        $key = 'digital-certificate-auth:'.Filament::auth()->id().':'.Filament::getTenant()->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages(['current_password' => 'Muitas tentativas. Aguarde cinco minutos.']);
        }
        RateLimiter::hit($key, 300);
    }

    private function certificateStatus(): string
    {
        $company = Filament::getTenant()->fresh();
        $record = CompanyDigitalCertificate::where('company_id', $company->id)->where('status', 'active')->find($company->active_digital_certificate_id);
        if (! $record) {
            return $company->certificate ? 'Migração pendente ou arquivo antigo indisponível. Consulte o diagnóstico de migração.' : 'Nenhum certificado disponível para DF-e. O certificado remoto da IntegraNotas não é alterado por esta situação.';
        }
        $validity = $record->valid_until->isPast() ? 'EXPIRADO' : 'Válido até '.$record->valid_until->format('d/m/Y');
        try {
            [$environment, $token] = app(DigitalCertificateRotation::class)->configuration($company);
            $configurationMatches = $record->integranotas_environment === $environment &&
                is_string($record->token_hash) && hash_equals($record->token_hash, hash('sha256', $token));
        } catch (CertificateException) {
            $configurationMatches = false;
        }
        $remote = $record->integranotas_synced_at && $configurationMatches
            ? 'IntegraNotas: sincronização confirmada em '.$record->integranotas_synced_at->format('d/m/Y H:i')
            : 'IntegraNotas: sincronização não confirmada para o ambiente atual';

        return $record->holder_name.' — '.$validity.'. '.$remote.'. SEFAZ: versão criptografada no R2.';
    }

    /**
     * @return array{name:?string,extension:?string,path_hash:?string}
     */
    private function describeCertificatePath(?string $path): array
    {
        if (! filled($path)) {
            return [
                'name' => null,
                'extension' => null,
                'path_hash' => null,
            ];
        }

        return [
            'name' => basename($path),
            'extension' => strtolower(pathinfo($path, PATHINFO_EXTENSION)),
            'path_hash' => substr(sha1($path), 0, 12),
        ];
    }
}
