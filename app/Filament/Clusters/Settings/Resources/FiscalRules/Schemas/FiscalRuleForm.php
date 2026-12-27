<?php

namespace App\Filament\Clusters\Settings\Resources\FiscalRules\Schemas;

use App\Enum\FiscalDocument\OperationNature;
use App\Enum\Product\Origin as ProductOrigin;
use App\Enum\Tax\CofinsCst;
use App\Enum\Tax\IbsCbsCst;
use App\Enum\Tax\IbsCbsSource;
use App\Enum\Tax\IcmsCsosn;
use App\Enum\Tax\IcmsCst;
use App\Enum\Tax\PisCst;
use App\Enum\Tax\StateTaxIndicator;
use App\Enum\Tax\TaxRegime;
use App\Models\FiscalProfile;
use App\Models\FiscalRule;
use App\Models\Service;
use App\Services\Fiscal\IbsCbsCatalog;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class FiscalRuleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(['md' => 2, 'lg' => 12])
            ->components([
                Section::make('Contexto da Regra')
                    ->columnSpanFull()
                    ->columns(['md' => 2, 'lg' => 12])
                    ->schema([
                        Select::make('fiscal_profile_id')
                            ->label('Perfil Fiscal')
                            ->relationship(
                                name: 'fiscalProfile',
                                titleAttribute: 'id',
                                modifyQueryUsing: fn (Builder $query): Builder => $query->where('company_id', Filament::getTenant()?->id),
                            )
                            ->getOptionLabelFromRecordUsing(
                                fn (FiscalProfile $record): string => sprintf(
                                    '#%d - %s',
                                    $record->id,
                                    $record->tax_regime?->description() ?? (string) $record->tax_regime,
                                ),
                            )
                            ->searchable()
                            ->preload()
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Set $set, mixed $state): void {
                                $profile = FiscalProfile::query()
                                    ->where('company_id', Filament::getTenant()?->id)
                                    ->find($state);

                                $set('tax_regime', $profile?->tax_regime?->value ?? $profile?->tax_regime);
                            })
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        Select::make('document_type')->label('Modelo fiscal')->options(['nfe' => 'NF-e', 'nfse' => 'NFS-e'])
                            ->default('nfe')->required()->live()->disabled(fn (?FiscalRule $record) => $record !== null)->dehydrated()
                            ->afterStateUpdated(function (Set $set, string $state) {
                                foreach (['operation_nature', 'cfop', 'product_origin', 'is_custom_manufacturing', 'has_st', 'ncm_prefix', 'recipient_type',
                                    'is_final_consumer', 'cst_icms', 'csosn', 'cst_pis', 'cst_cofins', 'cst_ipi', 'aliquota_icms', 'aliquota_pis', 'aliquota_cofins', 'aliquota_ipi'] as $field) {
                                    $set($field, null);
                                }
                                $set('is_interestadual', $state === 'nfe' ? false : null);
                                $set('rtc', true);
                                $set('valid_from', '2027-01-01');
                                $set('ibs_cbs_source', null);
                                $set('classificacao_tributaria_ibs_cbs', null);
                            })->columnSpanFull(),
                        Select::make('operation_nature')
                            ->visible(fn (Get $get) => ($get('document_type') ?? 'nfe') === 'nfe')
                            ->live()
                            ->label('Natureza da Operação')
                            ->options(OperationNature::toSelectArray())
                            ->searchable()
                            ->native(false)
                            ->required()
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        Select::make('tax_regime')
                            ->label('Regime Tributário')
                            ->options(TaxRegime::toSelectArray())
                            ->native(false)
                            ->disabled()
                            ->dehydrated()
                            ->required()
                            ->columnSpan(['md' => 1, 'lg' => 2]),
                        TextInput::make('priority')
                            ->label('Prioridade')
                            ->integer()
                            ->required()
                            ->default(0)
                            ->minValue(0)
                            ->helperText('Maior valor = maior prioridade no desempate entre regras.')
                            ->columnSpan(['md' => 1, 'lg' => 1]),
                        Toggle::make('is_active')
                            ->label('Regra ativa')
                            ->default(true)
                            ->inline(false)
                            ->required()
                            ->columnSpan(['md' => 1, 'lg' => 1]),
                    ]),

                Section::make('Critérios de Correspondência')
                    ->visible(fn (Get $get) => ($get('document_type') ?? 'nfe') === 'nfe')
                    ->description('Preencha apenas o que deve ser obrigatório para a regra. Campos em branco significam "qualquer valor".')
                    ->columnSpanFull()
                    ->columns(['md' => 2, 'lg' => 12])
                    ->schema([
                        Toggle::make('is_interestadual')
                            ->label('Operação interestadual')
                            ->default(false)
                            ->inline(false)
                            ->required()
                            ->columnSpan(['md' => 1, 'lg' => 2]),
                        Select::make('product_origin')
                            ->label('Origem do Produto')
                            ->options(ProductOrigin::toSelectArray())
                            ->native(false)
                            ->searchable()
                            ->placeholder('Qualquer origem')
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        Select::make('is_custom_manufacturing')
                            ->label('Fabricação Própria?')
                            ->options(self::nullableBooleanOptions())
                            ->afterStateHydrated(fn (Select $component, ?object $record): mixed => $component->state(self::nullableBooleanToSelectState($record?->is_custom_manufacturing)))
                            ->dehydrateStateUsing(fn (mixed $state): ?bool => self::nullableBooleanFromSelectState($state))
                            ->native(false)
                            ->placeholder('Qualquer')
                            ->helperText('Use “Qualquer” quando a regra servir para produtos próprios e de terceiros.')
                            ->columnSpan(['md' => 1, 'lg' => 2]),
                        Select::make('has_st')
                            ->label('Produto com ST?')
                            ->options(self::nullableBooleanOptions())
                            ->afterStateHydrated(fn (Select $component, ?object $record): mixed => $component->state(self::nullableBooleanToSelectState($record?->has_st)))
                            ->dehydrateStateUsing(fn (mixed $state): ?bool => self::nullableBooleanFromSelectState($state))
                            ->native(false)
                            ->placeholder('Qualquer')
                            ->helperText('Deixe em branco para não filtrar por substituição tributária.')
                            ->columnSpan(['md' => 1, 'lg' => 2]),
                        Select::make('recipient_type')
                            ->label('Tipo de Destinatário')
                            ->options(StateTaxIndicator::toSelectArray())
                            ->native(false)
                            ->placeholder('Qualquer tipo')
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        Select::make('is_final_consumer')
                            ->label('Consumidor final?')
                            ->options(self::nullableBooleanOptions())
                            ->afterStateHydrated(fn (Select $component, ?object $record): mixed => $component->state(self::nullableBooleanToSelectState($record?->is_final_consumer)))
                            ->dehydrateStateUsing(fn (mixed $state): ?bool => self::nullableBooleanFromSelectState($state))
                            ->native(false)
                            ->placeholder('Qualquer')
                            ->helperText('Deixe em branco para aceitar consumidor final e não final.')
                            ->columnSpan(['md' => 1, 'lg' => 2]),
                        TextInput::make('ncm_prefix')
                            ->label('Prefixo NCM')
                            ->placeholder('Ex: 2710')
                            ->maxLength(8)
                            ->rule('regex:/^[0-9]{2,8}$/')
                            ->helperText('Informe de 2 a 8 dígitos para casar com o início do NCM.')
                            ->columnSpan(['md' => 1, 'lg' => 3]),
                    ]),

                Section::make('Resultado Fiscal')
                    ->visible(fn (Get $get) => ($get('document_type') ?? 'nfe') === 'nfe')
                    ->columnSpanFull()
                    ->columns(['md' => 2, 'lg' => 12])
                    ->schema([
                        TextInput::make('cfop')
                            ->label('CFOP')
                            ->required()
                            ->maxLength(4)
                            ->rule('regex:/^[0-9]{4}$/')
                            ->placeholder('Ex: 5102')
                            ->columnSpan(['md' => 1, 'lg' => 2]),
                        Select::make('cst_icms')
                            ->label('CST ICMS')
                            ->options(IcmsCst::toSelectArray())
                            ->searchable()
                            ->native(false)
                            ->visible(fn (Get $get): bool => ! self::isSimplesRegime($get('tax_regime')))
                            ->columnSpan(['md' => 1, 'lg' => 5]),
                        Select::make('csosn')
                            ->label('CSOSN')
                            ->options(IcmsCsosn::toSelectArray())
                            ->searchable()
                            ->native(false)
                            ->visible(fn (Get $get): bool => self::isSimplesRegime($get('tax_regime')))
                            ->columnSpan(['md' => 1, 'lg' => 5]),
                        Select::make('cst_pis')
                            ->label('CST PIS')
                            ->options(PisCst::toSelectArray())
                            ->searchable()
                            ->native(false)
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        Select::make('cst_cofins')
                            ->label('CST COFINS')
                            ->options(CofinsCst::toSelectArray())
                            ->searchable()
                            ->native(false)
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        TextInput::make('cst_ipi')
                            ->label('CST IPI')
                            ->maxLength(3)
                            ->rule('regex:/^[0-9]{2,3}$/')
                            ->placeholder('Ex: 50')
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        TextInput::make('aliquota_icms')
                            ->label('Alíquota ICMS (%)')
                            ->numeric()
                            ->step(0.0001)
                            ->minValue(0)
                            ->maxValue(100)
                            ->columnSpan(['md' => 1, 'lg' => 3]),
                        TextInput::make('aliquota_pis')
                            ->label('Alíquota PIS (%)')
                            ->numeric()
                            ->step(0.0001)
                            ->minValue(0)
                            ->maxValue(100)
                            ->columnSpan(['md' => 1, 'lg' => 3]),
                        TextInput::make('aliquota_cofins')
                            ->label('Alíquota COFINS (%)')
                            ->numeric()
                            ->step(0.0001)
                            ->minValue(0)
                            ->maxValue(100)
                            ->columnSpan(['md' => 1, 'lg' => 3]),
                        TextInput::make('aliquota_ipi')
                            ->label('Alíquota IPI (%)')
                            ->numeric()
                            ->step(0.0001)
                            ->minValue(0)
                            ->maxValue(100)
                            ->columnSpan(['md' => 1, 'lg' => 3]),
                    ]),

                Section::make('IBS/CBS')
                    ->description('Determinação e memória de cálculo de 2027. A transmissão RTC depende da adequação e homologação dos contratos de emissão.')
                    ->columnSpanFull()
                    ->columns(['md' => 2, 'lg' => 12])
                    ->schema([
                        Toggle::make('rtc')
                            ->label('Regra da reforma tributária (2027)')
                            ->default(false)->live()->dehydrated(false)
                            ->afterStateHydrated(fn (Toggle $component, ?FiscalRule $record) => $component->state($record?->ibs_cbs_source !== null))
                            ->disabled(fn (?FiscalRule $record, Get $get) => $record !== null || $get('document_type') === 'nfse')
                            ->afterStateUpdated(function (Set $set, bool $state) {
                                $set('ibs_cbs_source', null);
                                $set('classificacao_tributaria_ibs_cbs', null);
                                if ($state) {
                                    $set('valid_from', '2027-01-01');
                                }
                            })->columnSpanFull(),
                        Select::make('cst_ibs_cbs')
                            ->label('CST IBS/CBS')
                            ->live()->required(fn (Get $get) => $get('rtc'))
                            ->afterStateUpdated(function (Set $set) {
                                $set('classificacao_tributaria_ibs_cbs', null);
                                $set('ibs_cbs_source', null);
                            })
                            ->options(IbsCbsCst::toSelectArray())
                            ->searchable()
                            ->native(false)
                            ->placeholder('Não informar')
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        Select::make('classificacao_tributaria_ibs_cbs')
                            ->label('Classificação Tributária')
                            ->options(function (Get $get, ?FiscalRule $record) {
                                $options = app(IbsCbsCatalog::class)->options($get('cst_ibs_cbs'), $get('valid_from') ?: today()->toDateString(), $get('document_type') ?? 'nfe');
                                if (! $get('rtc') && $record?->classificacao_tributaria_ibs_cbs && $record->cst_ibs_cbs === $get('cst_ibs_cbs')) {
                                    $options += [$record->classificacao_tributaria_ibs_cbs => $record->classificacao_tributaria_ibs_cbs.' (legado)'];
                                }

                                return $options;
                            })->searchable()->live()->native(false)
                            ->required(fn (Get $get) => $get('rtc') || filled($get('cst_ibs_cbs')))
                            ->afterStateUpdated(fn (Set $set) => $set('ibs_cbs_source', null))
                            ->helperText('cClassTrib do modelo escolhido conforme CST e início da vigência; catálogo não implica suporte a todos os cálculos.')
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        Select::make('indicador_doacao_ibs_cbs')
                            ->label('Indicador Doação')
                            ->options([
                                '0' => '0 - Não',
                                '1' => '1 - Sim',
                            ])
                            ->native(false)
                            ->placeholder('Não informar')
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        Select::make('ibs_cbs_source')
                            ->label('Origem das alíquotas')->visible(fn (Get $get) => $get('rtc'))
                            ->required()->live()->columnSpanFull()
                            ->options(fn (Get $get) => app(IbsCbsCatalog::class)->sources($get('classificacao_tributaria_ibs_cbs'), $get('operation_nature'), $get('tax_regime'), $get('document_type') ?? 'nfe'))
                            ->helperText('Devoluções utilizam a origem. Grupos especiais sem tratamento implementado não ficam disponíveis.'),
                        Textarea::make('rtc_base_policy.basis')
                            ->label('Fundamento das bases (contador)')
                            ->visible(fn (Get $get) => $get('rtc'))
                            ->helperText('Confirme os componentes e exclusões. A base parte do total menos descontos já rateados, mais frete, seguro e despesas do item. Não altera o preço comercial.')
                            ->maxLength(2000)->columnSpanFull(),
                        Select::make('service_id')->label('Serviço específico (opcional)')->searchable()->nullable()
                            ->visible(fn (Get $get) => $get('document_type') === 'nfse')
                            ->options(fn () => Service::where('company_id', Filament::getTenant()?->id)->orderBy('name')->pluck('name', 'id'))->columnSpanFull(),
                        TextInput::make('nfse_operation_code')->label('cIndOp padrão da regra NFS-e')->nullable()->maxLength(6)->rule('regex:/^[0-9]{6}$/D')
                            ->visible(fn (Get $get) => $get('document_type') === 'nfse')->columnSpanFull(),
                        Select::make('nfse_personal_use')->label('Uso/consumo pessoal padrão da regra NFS-e')->nullable()
                            ->visible(fn (Get $get) => $get('document_type') === 'nfse')->options(['1' => 'Sim', '0' => 'Não'])
                            ->formatStateUsing(fn ($state) => $state === null ? null : ($state ? '1' : '0'))
                            ->dehydrateStateUsing(fn ($state) => filled($state) ? (bool) (int) $state : null)->columnSpanFull(),
                        Select::make('rtc_base_policy.nfse.adjustments')->label('Ajustes de bases NFS-e')
                            ->visible(fn (Get $get) => $get('document_type') === 'nfse')->nullable()
                            ->options(['none' => 'Sem ajustes, deduções, reembolso, repasse ou benefício municipal'])
                            ->helperText('Tratamentos especiais de ajuste exigem contrato próprio. Não presume ausência por falta de cadastro.')->columnSpanFull(),
                        Select::make('rtc_base_policy.nfse.travel')->label('Deslocamento na NFS-e')
                            ->visible(fn (Get $get) => $get('document_type') === 'nfse')->nullable()
                            ->options(['none' => 'Não há deslocamento nesta operação', 'service' => 'Integra o serviço com o mesmo tratamento, uma vez por OS'])
                            ->helperText('Informe com o contador. Não altera o valor comercial da OS ou da fatura.')->columnSpanFull(),
                        Select::make('rtc_base_policy.nfse.bases')->label('Bases NFS-e — operação interna 2027 a 2032')
                            ->visible(fn (Get $get) => $get('document_type') === 'nfse')->nullable()
                            ->options(['nt009_2027' => 'NT 009: ISS no líquido; receita SN sem deduzir ISS; base regular deduz ISS'])
                            ->columnSpanFull(),
                        Select::make('rtc_base_policy.nfse.authority')->label('Responsabilidade de cálculo na NFS-e nacional')
                            ->visible(fn (Get $get) => $get('document_type') === 'nfse')->nullable()
                            ->options(['provider' => 'Autorizador calcula valores finais; percentuais locais manuais são memória de conferência'])
                            ->helperText('O schema DPS não recebe alíquotas/valores IBS/CBS. SN/misto dependem dos campos ainda não mapeados pelo provedor.')->columnSpanFull(),
                        Select::make('rtc_base_policy.contributions')->label('Transição PIS/Cofins — operação de 2027')
                            ->visible(fn (Get $get) => $get('rtc'))->nullable()
                            ->options(['omit_2027' => 'PIS/Cofins inaplicáveis nesta operação — não enviar grupos legados'])
                            ->helperText('Confirmação manual com o contador. Sem seleção, o cálculo interno permanece, mas a emissão fica pendente.')->columnSpanFull(),
                        Select::make('rtc_base_policy.ipi')->label('Tratamento do IPI')
                            ->visible(fn (Get $get) => $get('rtc') && $get('document_type') !== 'nfse')->nullable()
                            ->options(['not_applicable' => 'Inaplicável — não enviar grupo', 'provided' => 'Grupo manual sem destaque, com CST/cEnq informados no item'])
                            ->columnSpanFull(),
                        Select::make('rtc_base_policy.totalization')->label('Totalização fiscal RTC')
                            ->visible(fn (Get $get) => $get('rtc') && $get('document_type') !== 'nfse')->nullable()
                            ->options(['commercial' => 'Valor fiscal igual ao comercial (SN / sem tributos regulares por fora)',
                                'add_regular' => 'Tributos regulares por fora — conferir total fiscal e conciliação comercial'])
                            ->helperText('Não altera preços ou financeiro. Regular por fora com valor positivo em faturas permanece bloqueado até conciliar a parcela faturada.')->columnSpanFull(),
                        Select::make('rtc_base_policy.icms')->label('Tributos a excluir da base ICMS integral')
                            ->visible(fn (Get $get) => $get('rtc') && $get('document_type') !== 'nfse')->multiple()->default([])
                            ->options(['ipi' => 'IPI', 'pis' => 'PIS', 'cofins' => 'COFINS'])
                            ->columnSpanFull(),
                        Select::make('rtc_base_policy.sn')
                            ->label('Tributos a excluir da receita/base SN')
                            ->visible(fn (Get $get) => $get('rtc') && $get('document_type') !== 'nfse')
                            ->multiple()->default([])
                            ->options(['icms' => 'ICMS', 'iss' => 'ISS', 'pis' => 'PIS', 'cofins' => 'COFINS', 'ipi' => 'IPI'])
                            ->helperText('Vazio confirma nenhuma exclusão, mediante o fundamento registrado. Os valores excluídos precisam estar informados no item.')
                            ->columnSpan(['md' => 1, 'lg' => 6]),
                        Select::make('rtc_base_policy.regular')
                            ->label('Tributos a excluir da base regular')
                            ->visible(fn (Get $get) => $get('rtc') && $get('document_type') !== 'nfse')
                            ->multiple()->default([])
                            ->options(['icms' => 'ICMS', 'iss' => 'ISS', 'pis' => 'PIS', 'cofins' => 'COFINS', 'ipi' => 'IPI'])
                            ->columnSpan(['md' => 1, 'lg' => 6]),
                        TextInput::make('aliquota_ibs_estadual')
                            ->visible(fn (Get $get) => self::usesFixedRates($get))->required(fn (Get $get) => $get('rtc'))
                            ->label('Alíquota IBS Estadual (%)')
                            ->numeric()
                            ->step(0.0001)
                            ->minValue(0)
                            ->maxValue(100)
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        TextInput::make('aliquota_ibs_municipal')
                            ->visible(fn (Get $get) => self::usesFixedRates($get))->required(fn (Get $get) => $get('rtc'))
                            ->label('Alíquota IBS Municipal (%)')
                            ->numeric()
                            ->step(0.0001)
                            ->minValue(0)
                            ->maxValue(100)
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                        TextInput::make('aliquota_cbs')
                            ->visible(fn (Get $get) => self::usesFixedRates($get))->required(fn (Get $get) => $get('rtc'))
                            ->label('Alíquota CBS (%)')
                            ->numeric()
                            ->step(0.0001)
                            ->minValue(0)
                            ->maxValue(100)
                            ->columnSpan(['md' => 1, 'lg' => 4]),
                    ]),

                Section::make('Vigência e Observações')
                    ->columnSpanFull()
                    ->columns(['md' => 2, 'lg' => 12])
                    ->schema([
                        DatePicker::make('valid_from')
                            ->live()->required(fn (Get $get) => $get('rtc'))
                            ->minDate(fn (Get $get) => $get('rtc') ? '2027-01-01' : null)
                            ->label('Válida a partir de')
                            ->columnSpan(['md' => 1, 'lg' => 3]),
                        DatePicker::make('valid_until')
                            ->label('Válida até')
                            ->afterOrEqual('valid_from')
                            ->columnSpan(['md' => 1, 'lg' => 3]),
                        Textarea::make('description')
                            ->label('Descrição')
                            ->rows(2)
                            ->maxLength(255)
                            ->columnSpan(['md' => 2, 'lg' => 6]),
                    ]),
            ]);
    }

    private static function usesFixedRates(Get $get): bool
    {
        return ! $get('rtc') || $get('ibs_cbs_source') === IbsCbsSource::SPECIFIC->value;
    }

    private static function isSimplesRegime(?string $regime): bool
    {
        return in_array($regime, [TaxRegime::MEI->value, TaxRegime::SIMPLES_NACIONAL->value], true);
    }

    /**
     * @return array<string, string>
     */
    private static function nullableBooleanOptions(): array
    {
        return [
            '1' => 'Sim',
            '0' => 'Não',
        ];
    }

    private static function nullableBooleanToSelectState(mixed $state): ?string
    {
        return match ($state) {
            true, 1, '1' => '1',
            false, 0, '0' => '0',
            default => null,
        };
    }

    private static function nullableBooleanFromSelectState(mixed $state): ?bool
    {
        return match ($state) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => null,
        };
    }
}
