<?php

namespace App\Filament\Clusters\Settings\Pages;

use App\Enum\FiscalDocument\OperationNature;
use App\Enum\Tax\CofinsCst;
use App\Enum\Tax\IbsCbsRegime;
use App\Enum\Tax\FiscalActivity;
use App\Filament\Schemas\FiscalRevenueFields;
use App\Enum\Tax\IcmsCst;
use App\Enum\Tax\PisCst;
use App\Enum\Tax\TaxRegime;
use App\Filament\Clusters\Settings\SettingsCluster;
use App\Models\FiscalProfile;
use App\Models\FiscalRegimePeriod;
use App\Services\Fiscal\FiscalRegimePeriodService;
use App\Services\Fiscal\FiscalRevenueAssignmentService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use UnitEnum;

class FiscalProfileSettingsPage extends Page implements Forms\Contracts\HasForms
{
    use Forms\Concerns\InteractsWithForms;
    use \App\Filament\Concerns\AuthorizesCompanyPermission;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    protected string $view = 'filament.clusters.settings.pages.fiscal-profile-settings';

    // protected static ?string $cluster = SettingsCluster::class;

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?string $navigationLabel = 'Perfil Fiscal';

    protected static ?string $title = 'Configuração do Perfil Fiscal';

    protected static ?int $navigationSort = 8;

    public ?array $data = [];

    public array $periodData = [];

    public array $defaultsData = [];

    public function defaultsForm(Schema $schema): Schema
    {
        $fields = [];
        foreach (FiscalActivity::cases() as $activity) {
            $fields[] = FiscalRevenueFields::categorySelect($activity->itemType(), $activity->profileField(), $activity)
                ->placeholder('Não configurado');
        }

        return $schema->statePath('defaultsData')->columns(2)->components($fields);
    }

    public function saveDefaults(FiscalRevenueAssignmentService $service): void
    {
        $data = $this->defaultsForm->getState();
        try {
            $service->saveDefaults(Filament::getTenant(), Filament::auth()->user(), $data);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError('defaultsData.'.$field, $messages[0]);
            }

            return;
        }
        unset($this->savedProfile);
        Notification::make()->title('Enquadramentos padrões salvos.')->success()->send();
    }

    #[Locked]
    public ?int $editingPeriodId = null;

    #[Computed]
    public function savedProfile(): ?FiscalProfile
    {
        $company = Filament::getTenant();

        return $company->fiscalProfile()->with(['regimePeriods' => fn ($query) => $query
            ->where('company_id', $company->id)->orderByDesc('valid_from')])->first();
    }

    public function regimeForm(Schema $schema): Schema
    {
        return $schema->statePath('periodData')->columns(2)->components([
            Forms\Components\Select::make('ibs_cbs_regime')
                ->label('Recolhimento de IBS e CBS')->required()->columnSpanFull()
                ->options(function () {
                    $profile = $this->savedProfile;
                    $regime = $this->editingPeriodId ? $profile?->regimePeriods->find($this->editingPeriodId)?->tax_regime : $profile?->tax_regime;

                    return IbsCbsRegime::optionsFor($regime);
                })->helperText('Selecione a forma de recolhimento confirmada com a contabilidade.')->live(),
            Forms\Components\DatePicker::make('valid_from')->label('Início da vigência')->minDate('2027-01-01')->required()
                ->helperText('Primeiro dia de aplicação desta configuração, a partir de janeiro de 2027.'),
            Forms\Components\DatePicker::make('valid_until')->label('Fim (inclusive)')->afterOrEqual('valid_from')
                ->helperText('Este dia ainda pertence à vigência. Deixe em branco se não houver data final.'),
            Forms\Components\Textarea::make('notes')->label('Fundamento ou observações')->rows(2)->maxLength(1000)
                ->helperText('Registre a orientação contábil. Obrigatório para IBS no regime regular com CBS no DAS.')
                ->required(fn (Get $get) => $get('ibs_cbs_regime') === IbsCbsRegime::IBS_REGULAR_CBS_DAS->value)
                ->columnSpanFull(),
        ]);
    }

    public function editPeriod(?int $id = null): void
    {
        $period = $id === null ? null : FiscalRegimePeriod::whereBelongsTo(Filament::getTenant())->findOrFail($id);
        $this->editingPeriodId = $id;
        $this->resetValidation();
        $this->regimeForm->fill($period?->attributesToArray() ?? []);
    }

    public function savePeriod(FiscalRegimePeriodService $service): void
    {
        $data = $this->regimeForm->getState();
        try {
            $service->save(Filament::getTenant(), Filament::auth()->user(), $data, $this->editingPeriodId);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError('periodData.'.$field, $messages[0]);
            }

            return;
        }

        unset($this->savedProfile);
        $this->editPeriod();
        Notification::make()->title('Vigência de IBS/CBS salva.')->success()->send();
    }

    public static function canAccess(): bool
    {
        return static::rolePageAllowed();
    }

    public function mount(): void
    {
        $profile = $this->savedProfile;
        $this->regimeForm->fill();
        $this->defaultsForm->fill($profile?->attributesToArray() ?? []);

        $this->form->fill([
            'tax_regime' => $profile?->tax_regime?->value,
            'cnae_principal' => $profile?->cnae_principal,

            // ICMS
            'icms_cst_default' => $profile?->icms_cst_default,
            'icms_csosn_default' => $profile?->icms_csosn_default,
            'icms_aliquota_interna' => $profile?->icms_aliquota_interna,
            'icms_reducao_base' => $profile?->icms_reducao_base,
            'icms_modalidade_base_calculo' => $profile?->icms_modalidade_base_calculo,

            // ICMS ST
            'icms_st_aliquota' => $profile?->icms_st_aliquota,
            'icms_st_mva' => $profile?->icms_st_mva,
            'icms_st_reducao_base' => $profile?->icms_st_reducao_base,

            // Interestaduais
            'icms_aliquotas_interestaduais' => $profile?->icms_aliquotas_interestaduais ?? [],

            // PIS
            'pis_cst_default' => $profile?->pis_cst_default,
            'pis_aliquota_default' => $profile?->pis_aliquota_default,

            // COFINS
            'cofins_cst_default' => $profile?->cofins_cst_default,
            'cofins_aliquota_default' => $profile?->cofins_aliquota_default,

            // IPI
            'ipi_cst_default' => $profile?->ipi_cst_default,
            'ipi_aliquota_default' => $profile?->ipi_aliquota_default,
            'ipi_enquadramento' => $profile?->ipi_enquadramento,

            // CFOP
            'cfop_rules' => collect($profile?->cfop_rules ?? [])
                ->filter(fn ($rule) => is_array($rule))
                ->map(fn ($rule, $nature) => [
                    'operation_nature' => $nature,
                    'cfop' => $rule['default_cfop'] ?? null,
                    'cfop_exceptions' => $rule['exceptions'] ?? [],
                ])
                ->values()
                ->toArray(),

            // Info adicional
            'additional_tax_information_default' => $profile?->additional_tax_information_default,
            'additional_taxpayer_information_default' => $profile?->additional_taxpayer_information_default,
            'taxpayer_observations_default' => $this->toKeyValueState($profile?->taxpayer_observations_default),
            'tax_observations_default' => $this->toKeyValueState($profile?->tax_observations_default),
            'informacoes_complementares_padrao' => $profile?->informacoes_complementares_padrao,

            // NFS-e / ISS
            'iss_rate_default' => $profile?->iss_rate_default,
            'iss_withheld_default' => $profile?->iss_withheld_default ?? false,
            'allow_unconditional_discount_nfse' => $profile?->allow_unconditional_discount_nfse ?? false,
            'nfse_special_tax_regime' => $profile?->nfse_special_tax_regime,
            'default_service_code' => $profile?->default_service_code,
            'service_cnae_code' => $profile?->service_cnae_code,
            'default_nbs_code' => $profile?->default_nbs_code,
            'default_municipal_tax_code' => $profile?->default_municipal_tax_code,
            'default_service_city_code' => $profile?->default_service_city_code,
            'default_nfse_additional_information' => $profile?->default_nfse_additional_information,

            // NFS-e Nacional
            'nfse_nacional_regime_apuracao' => $profile?->nfse_nacional_regime_apuracao,
            'nfse_nacional_cst_default' => $profile?->nfse_nacional_cst_default,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                // Regime Tributário
                \Filament\Schemas\Components\Section::make('Regime Tributário')
                    ->description('Define o regime tributário da empresa e impacta diretamente o cálculo de todos os impostos.')
                    ->icon('heroicon-o-building-office')
                    ->schema([
                        Forms\Components\Select::make('tax_regime')
                            ->label('Regime Tributário')
                            ->options(TaxRegime::toSelectArray())
                            ->native(false)
                            ->required()
                            ->reactive()
                            ->afterStateUpdated(fn (Set $set, ?string $state) => $this->applyRegimeDefaults($set, $state))
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('cnae_principal')
                            ->label('CNAE Principal')
                            ->maxLength(10)
                            ->placeholder('Ex: 4520-0/01')
                            ->columnSpan(['md' => 1]),
                    ])
                    ->columns(['md' => 2]),

                // ICMS
                \Filament\Schemas\Components\Section::make('ICMS')
                    ->description('Configuração padrão do ICMS para operações de saída.')
                    ->icon('heroicon-o-receipt-percent')
                    ->schema([
                        // Somente exibe CST para regime normal, ocultar para Simples/MEI
                        Forms\Components\Select::make('icms_cst_default')
                            ->label('CST ICMS Padrão')
                            ->options(IcmsCst::toSelectArray())
                            ->native(false)
                            ->visible(fn (Get $get) => $this->isRegimeNormal($get('tax_regime')))
                            ->columnSpan(['md' => 1]),

                        // Somente exibe CSOSN para Simples/MEI, ocultar para regime normal
                        Forms\Components\Select::make('icms_csosn_default')
                            ->label('CSOSN Padrão')
                            ->options(self::csosnOptions())
                            ->native(false)
                            ->visible(fn (Get $get) => $this->isRegimeSimplesOrMei($get('tax_regime')))
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('icms_aliquota_interna')
                            ->label('Alíquota Interna (%)')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('%')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('icms_reducao_base')
                            ->label('Redução de Base (%)')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('%')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\Select::make('icms_modalidade_base_calculo')
                            ->label('Modalidade Base de Cálculo')
                            ->options([
                                '0' => '0 - Margem Valor Agregado (%)',
                                '1' => '1 - Pauta (Valor)',
                                '2' => '2 - Preço Tabelado Máx. (Valor)',
                                '3' => '3 - Valor da operação',
                            ])
                            ->native(false)
                            ->columnSpan(['md' => 1]),
                    ])
                    ->columns(['md' => 2])
                    ->collapsible(),

                // ICMS ST
                \Filament\Schemas\Components\Section::make('ICMS Substituição Tributária')
                    ->description('Configuração padrão do ICMS-ST. Preencha apenas se aplicável.')
                    ->icon('heroicon-o-arrows-right-left')
                    ->schema([
                        Forms\Components\TextInput::make('icms_st_aliquota')
                            ->label('Alíquota ST (%)')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('%')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('icms_st_mva')
                            ->label('MVA (%)')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('%')
                            ->helperText('Margem de Valor Agregado')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('icms_st_reducao_base')
                            ->label('Redução de Base ST (%)')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('%')
                            ->columnSpan(['md' => 1]),
                    ])
                    ->columns(['md' => 3])
                    ->collapsible()
                    ->collapsed(),

                // Alíquotas Interestaduais
                \Filament\Schemas\Components\Section::make('Alíquotas Interestaduais')
                    ->description('Alíquotas de ICMS para vendas interestaduais por UF de destino.')
                    ->icon('heroicon-o-map')
                    ->schema([
                        Forms\Components\KeyValue::make('icms_aliquotas_interestaduais')
                            ->label('')
                            ->keyLabel('UF')
                            ->valueLabel('Alíquota (%)')
                            ->keyPlaceholder('Ex: SP')
                            ->valuePlaceholder('Ex: 12')
                            ->columnSpanFull(),
                    ])
                    ->collapsible()
                    ->collapsed(),

                // PIS
                \Filament\Schemas\Components\Section::make('PIS')
                    ->description('Configuração padrão do PIS.')
                    ->icon('heroicon-o-receipt-percent')
                    ->schema([
                        Forms\Components\Select::make('pis_cst_default')
                            ->label('CST PIS Padrão')
                            ->options(PisCst::toSelectArray())
                            ->native(false)
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('pis_aliquota_default')
                            ->label('Alíquota PIS (%)')
                            ->numeric()
                            ->step(0.0001)
                            ->suffix('%')
                            ->columnSpan(['md' => 1]),
                    ])
                    ->columns(['md' => 2])
                    ->collapsible(),

                // COFINS
                \Filament\Schemas\Components\Section::make('COFINS')
                    ->description('Configuração padrão do COFINS.')
                    ->icon('heroicon-o-receipt-percent')
                    ->schema([
                        Forms\Components\Select::make('cofins_cst_default')
                            ->label('CST COFINS Padrão')
                            ->options(CofinsCst::toSelectArray())
                            ->native(false)
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('cofins_aliquota_default')
                            ->label('Alíquota COFINS (%)')
                            ->numeric()
                            ->step(0.0001)
                            ->suffix('%')
                            ->columnSpan(['md' => 1]),
                    ])
                    ->columns(['md' => 2])
                    ->collapsible(),

                // IPI
                \Filament\Schemas\Components\Section::make('IPI')
                    ->description('Configuração padrão do IPI. Preencha apenas se aplicável.')
                    ->icon('heroicon-o-beaker')
                    ->schema([
                        Forms\Components\TextInput::make('ipi_cst_default')
                            ->label('CST IPI Padrão')
                            ->maxLength(3)
                            ->placeholder('Ex: 50, 99')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('ipi_aliquota_default')
                            ->label('Alíquota IPI (%)')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('%')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('ipi_enquadramento')
                            ->label('Código Enquadramento Legal')
                            ->maxLength(10)
                            ->placeholder('Ex: 999')
                            ->columnSpan(['md' => 1]),
                    ])
                    ->columns(['md' => 3])
                    ->collapsible()
                    ->collapsed(),

                // CFOP Rules
                \Filament\Schemas\Components\Section::make('Regras de CFOP por Operação')
                    ->description('Define automaticamente o CFOP com base na natureza da operação.')
                    ->icon('heroicon-o-document-magnifying-glass')
                    ->schema([
                        Forms\Components\Repeater::make('cfop_rules')
                            ->hiddenLabel()
                            ->compact()
                            ->schema([
                                Forms\Components\Select::make('operation_nature')
                                    ->label('Natureza da Operação')
                                    ->options(OperationNature::toSelectArray())
                                    ->native(false)
                                    ->required()
                                    ->columnSpan(['md' => 1]),

                                Forms\Components\TextInput::make('cfop')
                                    ->label('CFOP Padrão')
                                    ->required()
                                    ->maxLength(4)
                                    ->placeholder('Ex: 5102')
                                    ->columnSpan(['md' => 1]),

                                Forms\Components\KeyValue::make('cfop_exceptions')
                                    ->label('Exceções por Prefixo NCM')
                                    ->keyLabel('Prefixo NCM')
                                    ->valueLabel('CFOP')
                                    ->keyPlaceholder('Ex: 2710')
                                    ->valuePlaceholder('Ex: 5405')
                                    ->helperText('Quando o NCM do item começar com o prefixo informado, será usado o CFOP da exceção.')
                                    ->columnSpanFull(),
                            ])
                            ->columns(['md' => 2])
                            ->addActionLabel('Adicionar regra CFOP')
                            ->defaultItems(0)
                            ->reorderable(false)
                            ->columnSpanFull(),
                    ])
                    ->collapsible(),

                // Informações complementares
                \Filament\Schemas\Components\Section::make('Informações Complementares')
                    ->description('Texto padrão para informações adicionais da NF-e.')
                    ->icon('heroicon-o-document-text')
                    ->schema([
                        Forms\Components\Textarea::make('additional_tax_information_default')
                            ->label('Informações adicionais de interesse do fisco (infAdFisco)')
                            ->rows(3)
                            ->minLength(1)
                            ->maxLength(2000)
                            ->columnSpanFull(),

                        Forms\Components\Textarea::make('additional_taxpayer_information_default')
                            ->label('Informações adicionais de interesse do contribuinte (infCpl)')
                            ->rows(4)
                            ->minLength(1)
                            ->maxLength(5000)
                            ->columnSpanFull(),

                        Forms\Components\KeyValue::make('taxpayer_observations_default')
                            ->label('Observações do Contribuinte')
                            ->keyLabel('Campo')
                            ->valueLabel('Texto')
                            ->keyPlaceholder('Ex: obs1')
                            ->valuePlaceholder('Texto da observação')
                            ->columnSpanFull(),

                        Forms\Components\KeyValue::make('tax_observations_default')
                            ->label('Observações do Fisco')
                            ->keyLabel('Campo')
                            ->valueLabel('Texto')
                            ->keyPlaceholder('Ex: obs_fisco1')
                            ->valuePlaceholder('Texto da observação')
                            ->columnSpanFull(),
                    ])
                    ->collapsible()
                    ->collapsed(),

                // NFS-e / ISS
                \Filament\Schemas\Components\Section::make('NFS-e / ISS')
                    ->description('Configuração padrão para emissão de Notas Fiscais de Serviço.')
                    ->icon('heroicon-o-wrench-screwdriver')
                    ->schema([
                        Forms\Components\TextInput::make('iss_rate_default')
                            ->label('Alíquota ISS Padrão (%)')
                            ->numeric()
                            ->step(0.01)
                            ->suffix('%')
                            ->helperText('Alíquota ISS usada quando o serviço não tem alíquota própria.')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\Toggle::make('iss_withheld_default')
                            ->label('ISS Retido por Padrão')
                            ->helperText('Se ativado, novos itens de NFS-e terão ISS retido por padrão.')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\Toggle::make('allow_unconditional_discount_nfse')
                            ->label('Permite desconto incondicionado')
                            ->helperText('Quando ativado, o desconto das ordens de serviço será enviado como desconto incondicionado na NFS-e.')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\Select::make('nfse_special_tax_regime')
                            ->label('Regime Especial de Tributação')
                            ->options([
                                '0' => '0 - Nenhum',
                                '1' => '1 - Microempresa Municipal',
                                '2' => '2 - Estimativa',
                                '3' => '3 - Sociedade de Profissionais',
                                '4' => '4 - Cooperativa',
                                '5' => '5 - MEI',
                                '6' => '6 - ME/EPP',
                            ])
                            ->native(false)
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('default_service_code')
                            ->label('Código Serviço Padrão (LC 116)')
                            ->maxLength(10)
                            ->placeholder('Ex: 14.01')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('service_cnae_code')
                            ->label('CNAE Serviço')
                            ->maxLength(7)
                            ->placeholder('Ex: 6201500')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('default_nbs_code')
                            ->label('Código NBS Padrão')
                            ->maxLength(9)
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('default_municipal_tax_code')
                            ->label('Código Tributação Município')
                            ->maxLength(20)
                            ->helperText('Código do item da lista de serviços no município.')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('default_service_city_code')
                            ->label('Código Município Prestação (IBGE)')
                            ->maxLength(7)
                            ->helperText('Código IBGE padrão usado no campo codigo_municipio_prestacao da NFS-e.')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\Textarea::make('default_nfse_additional_information')
                            ->label('Informações Complementares NFS-e (padrão)')
                            ->rows(3)
                            ->maxLength(2000)
                            ->helperText('Texto padrão nas informações complementares de cada NFS-e emitida.')
                            ->columnSpanFull(),
                    ])
                    ->columns(['md' => 2])
                    ->collapsible()
                    ->collapsed(),

                // NFS-e Nacional
                \Filament\Schemas\Components\Section::make('NFS-e Nacional')
                    ->description('Configurações específicas para emissão de NFS-e no modelo Nacional (DPS). Estes campos só são utilizados quando o modelo de NFS-e da empresa está definido como "Nacional".')
                    ->icon('heroicon-o-globe-alt')
                    ->schema([
                        Forms\Components\Select::make('nfse_nacional_regime_apuracao')
                            ->label('Regime de Apuração')
                            ->options([
                                '1' => '1 - Tributos federais e municipais pelo SN',
                                '2' => '2 - Tributos federais pelo SN e ISSQN por fora do SN',
                                '3' => '3 - Tributos federais e municipais por fora do SN',
                            ])
                            ->native(false)
                            ->helperText('Campo exigido na NFS-e Nacional para emitentes do Simples Nacional ME/EPP. Use as opções oficiais retornadas pela API/governo.')
                            ->columnSpan(['md' => 1]),

                        Forms\Components\TextInput::make('nfse_nacional_cst_default')
                            ->label('CST Padrão (Tributos Nacionais)')
                            ->maxLength(10)
                            ->placeholder('Ex: 00, 01, 06')
                            ->helperText('Código de Situação Tributária padrão para PIS/COFINS/INSS/IR/CSLL na NFS-e Nacional. Se omitido, será usado "00".')
                            ->columnSpan(['md' => 1]),
                    ])
                    ->columns(['md' => 2])
                    ->collapsible()
                    ->collapsed(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $companyId = Filament::getTenant()?->id;
        $userId = Auth::id();

        // Criar ou atualizar FiscalProfile
        $profile = FiscalProfile::updateOrCreate(
            ['company_id' => $companyId],
            [
                'tax_regime' => $data['tax_regime'],
                'cnae_principal' => $data['cnae_principal'] ?? null,
                'is_active' => true,
                'updated_by' => $userId,
            ]
        );

        if ($profile->wasRecentlyCreated) {
            $profile->update(['created_by' => $userId]);
        }

        $profile->update([
            // ICMS
            'icms_cst_default' => $data['icms_cst_default'] ?? null,
            'icms_csosn_default' => $data['icms_csosn_default'] ?? null,
            'icms_aliquota_interna' => $data['icms_aliquota_interna'] ?? null,
            'icms_reducao_base' => $data['icms_reducao_base'] ?? null,
            'icms_modalidade_base_calculo' => $data['icms_modalidade_base_calculo'] ?? null,

            // ICMS ST
            'icms_st_aliquota' => $data['icms_st_aliquota'] ?? null,
            'icms_st_mva' => $data['icms_st_mva'] ?? null,
            'icms_st_reducao_base' => $data['icms_st_reducao_base'] ?? null,

            // Interestaduais
            'icms_aliquotas_interestaduais' => $data['icms_aliquotas_interestaduais'] ?? null,

            // PIS
            'pis_cst_default' => $data['pis_cst_default'] ?? null,
            'pis_aliquota_default' => $data['pis_aliquota_default'] ?? null,

            // COFINS
            'cofins_cst_default' => $data['cofins_cst_default'] ?? null,
            'cofins_aliquota_default' => $data['cofins_aliquota_default'] ?? null,

            // IPI
            'ipi_cst_default' => $data['ipi_cst_default'] ?? null,
            'ipi_aliquota_default' => $data['ipi_aliquota_default'] ?? null,
            'ipi_enquadramento' => $data['ipi_enquadramento'] ?? null,

            // CFOP
            'cfop_rules' => collect($data['cfop_rules'] ?? [])
                ->filter(fn (array $rule) => ! empty($rule['operation_nature']) && ! empty($rule['cfop']))
                ->mapWithKeys(function (array $rule): array {
                    $exceptions = collect($rule['cfop_exceptions'] ?? [])
                        ->filter(fn ($cfop, $prefix) => ! empty($prefix) && ! empty($cfop))
                        ->toArray();

                    return [
                        $rule['operation_nature'] => [
                            'default_cfop' => $rule['cfop'],
                            'exceptions' => $exceptions,
                        ],
                    ];
                })
                ->toArray(),

            // Info complementar
            'additional_tax_information_default' => $data['additional_tax_information_default'] ?? null,
            'additional_taxpayer_information_default' => $data['additional_taxpayer_information_default'] ?? null,
            'taxpayer_observations_default' => $this->toPayloadObservationList($data['taxpayer_observations_default'] ?? []),
            'tax_observations_default' => $this->toPayloadObservationList($data['tax_observations_default'] ?? []),
            'informacoes_complementares_padrao' => $data['informacoes_complementares_padrao'] ?? null,

            // NFS-e / ISS
            'iss_rate_default' => $data['iss_rate_default'] ?? null,
            'iss_withheld_default' => $data['iss_withheld_default'] ?? false,
            'allow_unconditional_discount_nfse' => $data['allow_unconditional_discount_nfse'] ?? false,
            'nfse_special_tax_regime' => $data['nfse_special_tax_regime'] ?? null,
            'default_service_code' => $data['default_service_code'] ?? null,
            'service_cnae_code' => $data['service_cnae_code'] ?? null,
            'default_nbs_code' => $data['default_nbs_code'] ?? null,
            'default_municipal_tax_code' => $data['default_municipal_tax_code'] ?? null,
            'default_service_city_code' => $data['default_service_city_code'] ?? null,
            'default_nfse_additional_information' => $data['default_nfse_additional_information'] ?? null,

            // NFS-e Nacional
            'nfse_nacional_regime_apuracao' => $data['nfse_nacional_regime_apuracao'] ?? null,
            'nfse_nacional_cst_default' => $data['nfse_nacional_cst_default'] ?? null,
        ]);

        Notification::make()
            ->title('Perfil fiscal salvo com sucesso!')
            ->body('As configurações do perfil fiscal foram atualizadas.')
            ->success()
            ->send();
        unset($this->savedProfile);
    }

    /**
     * Aplica defaults sugeridos ao trocar de regime tributário.
     */
    private function applyRegimeDefaults(Set $set, ?string $regimeValue): void
    {
        if ($regimeValue === null) {
            return;
        }

        $regime = TaxRegime::tryFrom($regimeValue);

        if ($regime === null) {
            return;
        }

        match ($regime) {
            TaxRegime::MEI => $this->setMeiDefaults($set),
            TaxRegime::SIMPLES_NACIONAL => $this->setSimplesDefaults($set),
            TaxRegime::LUCRO_PRESUMIDO => $this->setLucroPresumidoDefaults($set),
            TaxRegime::LUCRO_REAL => $this->setLucroRealDefaults($set),
        };
    }

    private function setMeiDefaults(Set $set): void
    {
        $set('icms_csosn_default', '102');
        $set('icms_cst_default', null);
        $set('icms_aliquota_interna', 0);
        $set('pis_cst_default', '99');
        $set('pis_aliquota_default', 0);
        $set('cofins_cst_default', '99');
        $set('cofins_aliquota_default', 0);
    }

    private function setSimplesDefaults(Set $set): void
    {
        $set('icms_csosn_default', '102');
        $set('icms_cst_default', null);
        $set('icms_aliquota_interna', 0);
        $set('pis_cst_default', '49');
        $set('pis_aliquota_default', 0);
        $set('cofins_cst_default', '49');
        $set('cofins_aliquota_default', 0);
    }

    private function setLucroPresumidoDefaults(Set $set): void
    {
        $set('icms_cst_default', '00');
        $set('icms_csosn_default', null);
        $set('icms_modalidade_base_calculo', '3');
        $set('pis_cst_default', '01');
        $set('pis_aliquota_default', 1.65);
        $set('cofins_cst_default', '01');
        $set('cofins_aliquota_default', 7.60);
    }

    private function setLucroRealDefaults(Set $set): void
    {
        $set('icms_cst_default', '00');
        $set('icms_csosn_default', null);
        $set('icms_modalidade_base_calculo', '3');
        $set('pis_cst_default', '01');
        $set('pis_aliquota_default', 1.65);
        $set('cofins_cst_default', '01');
        $set('cofins_aliquota_default', 7.60);
    }

    private function isRegimeNormal(?string $regime): bool
    {
        return in_array($regime, [TaxRegime::LUCRO_PRESUMIDO->value, TaxRegime::LUCRO_REAL->value]);
    }

    private function isRegimeSimplesOrMei(?string $regime): bool
    {
        return in_array($regime, [TaxRegime::MEI->value, TaxRegime::SIMPLES_NACIONAL->value]);
    }

    public static function csosnOptions(): array
    {
        return [
            '101' => '101 - Tributada com permissão de crédito',
            '102' => '102 - Tributada sem permissão de crédito',
            '103' => '103 - Isenção do ICMS para faixa de receita bruta',
            '201' => '201 - Tributada com permissão de crédito e com cobrança do ICMS por ST',
            '202' => '202 - Tributada sem permissão de crédito e com cobrança do ICMS por ST',
            '203' => '203 - Isenção do ICMS para faixa de receita bruta e com cobrança do ICMS por ST',
            '300' => '300 - Imune',
            '400' => '400 - Não tributada',
            '500' => '500 - ICMS cobrado anteriormente por ST ou por antecipação',
            '900' => '900 - Outros',
        ];
    }

    /**
     * Normaliza o estado para o componente KeyValue.
     *
     * Aceita tanto formato legado [{campo,texto}] quanto formato associativo {campo: texto}.
     */
    private function toKeyValueState(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        // Formato legado: lista de objetos [{campo, texto}]
        if (array_is_list($value)) {
            return collect($value)
                ->filter(fn ($item) => is_array($item))
                ->mapWithKeys(function (array $item): array {
                    $key = trim((string) ($item['campo'] ?? ''));
                    $text = trim((string) ($item['texto'] ?? ''));

                    return $key !== '' ? [$key => $text] : [];
                })
                ->toArray();
        }

        // Formato já associativo
        return collect($value)
            ->mapWithKeys(function ($text, $key): array {
                $normalizedKey = trim((string) $key);
                $normalizedText = trim((string) $text);

                return $normalizedKey !== '' ? [$normalizedKey => $normalizedText] : [];
            })
            ->toArray();
    }

    /**
     * Converte o estado do KeyValue para o formato persistido/consumido no payload.
     */
    private function toPayloadObservationList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        // Se já estiver no formato legado, apenas normaliza.
        if (array_is_list($value)) {
            return collect($value)
                ->filter(fn ($item) => is_array($item))
                ->map(fn (array $item) => [
                    'campo' => trim((string) ($item['campo'] ?? '')),
                    'texto' => trim((string) ($item['texto'] ?? '')),
                ])
                ->filter(fn (array $item) => $item['campo'] !== '' || $item['texto'] !== '')
                ->values()
                ->toArray();
        }

        // Formato do KeyValue: {campo: texto}
        return collect($value)
            ->map(fn ($text, $key) => [
                'campo' => trim((string) $key),
                'texto' => trim((string) $text),
            ])
            ->filter(fn (array $item) => $item['campo'] !== '' || $item['texto'] !== '')
            ->values()
            ->toArray();
    }
}
