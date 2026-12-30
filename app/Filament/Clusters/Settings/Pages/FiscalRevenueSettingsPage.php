<?php

namespace App\Filament\Clusters\Settings\Pages;

use App\Enum\Tax\IbsCbsRegime;
use App\Enum\Tax\FiscalActivity;
use App\Filament\Concerns\AuthorizesCompanyPermission;
use App\Models\FiscalEffectiveRate;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRevenueCategory;
use App\Services\Fiscal\FiscalRevenueService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use UnitEnum;

class FiscalRevenueSettingsPage extends Page
{
    use AuthorizesCompanyPermission;

    protected string $view = 'filament.clusters.settings.pages.fiscal-revenue-settings';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?int $navigationSort = 9;

    protected static ?string $title = 'Enquadramentos tributários';

    #[Locked]
    public ?int $categoryId = null;

    #[Locked]
    public ?int $rateId = null;

    #[Locked]
    public ?string $editor = null;

    public array $categoryData = [];

    public array $rateData = [];

    #[Computed]
    public function categories(): Collection
    {
        $company = Filament::getTenant();

        return FiscalRevenueCategory::whereBelongsTo($company)
            ->with(['rates' => fn ($query) => $query->where('company_id', $company->id)->orderByDesc('valid_from')])
            ->orderBy('name')->get();
    }

    #[Computed]
    public function periods(): Collection
    {
        return FiscalRegimePeriod::whereBelongsTo(Filament::getTenant())->orderByDesc('valid_from')->get();
    }

    public function categoryForm(Schema $schema): Schema
    {
        return $schema->statePath('categoryData')->columns(['default' => 1, 'md' => 12])->components([
            TextInput::make('code')->label('Código')->required()->maxLength(30)
                ->columnSpan(['md' => 3]),
            TextInput::make('name')->label('Nome')->required()->maxLength(120)
                ->columnSpan(['md' => 9]),
            Select::make('item_type')->label('Aplicação')->native(false)->required()->live()
                ->options(['product' => 'Produtos', 'service' => 'Serviços'])
                ->columnSpan(['md' => 3]),
            TextInput::make('activity_type')->label('Atividade')->required()->maxLength(60)
                ->datalist(['Revenda', 'Fabricação própria', 'Fabricação sob encomenda', 'Prestação de serviços'])
                ->columnSpan(['md' => 9]),
            Select::make('activity_scope')->label('Aplicação fiscal permitida')->native(false)
                ->options(fn (Get $get) => FiscalActivity::options($get('item_type') ?? ''))
                ->placeholder('Qualquer atividade deste tipo')->nullable()->columnSpan(['md' => 6]),
            Select::make('simples_annex')->label('Anexo do Simples')->native(false)
                ->options(collect(['I', 'II', 'III', 'IV', 'V'])->mapWithKeys(fn ($v) => [$v => $v])->all())
                ->columnSpan(['md' => 3]),
            TextInput::make('simples_activity_code')->label('Código da atividade (cAtvSN)')->maxLength(4)
                ->columnSpan(['md' => 3])
                ->visible(fn (Get $get) => $get('item_type') === 'service'),
            Textarea::make('description')->label('Orientações da contabilidade')->rows(2)->maxLength(1000)->columnSpanFull(),
            Toggle::make('is_active')->label('Ativo')->default(true)->columnSpanFull(),
        ]);
    }

    public function rateForm(Schema $schema): Schema
    {
        $inputs = [];
        foreach (FiscalEffectiveRate::PERCENTAGES as $key => $label) {
            $inputs[] = TextInput::make($key)->label($label)->suffix('%')->inputMode('decimal')
                ->required(! in_array($key, ['icms_rate', 'iss_rate'], true))
                ->visible(function (Get $get) use ($key) {
                    $period = $this->periods->find($get('fiscal_regime_period_id'));
                    if (! $period) {
                        return false;
                    }
                    $total = $period->ibs_cbs_regime === IbsCbsRegime::SIMPLES_DAS;

                    return match ($key) {
                        'ibs_rate' => $total,
                        'ibs_state_rate', 'ibs_city_rate' => ! $total,
                        'icms_rate' => $this->categories->find($this->categoryId)?->item_type === 'product',
                        'iss_rate' => $this->categories->find($this->categoryId)?->item_type === 'service',
                        default => true,
                    };
                });
        }

        return $schema->statePath('rateData')->columns(2)->components([
            Select::make('fiscal_regime_period_id')->label('Vigência do regime')->native(false)->required()->live()->columnSpanFull()
                ->disabled(fn () => $this->rateId !== null)->dehydrated()
                ->options(fn () => $this->periods->mapWithKeys(fn ($period) => [$period->id => $period->valid_from->format('d/m/Y').' a '.($period->valid_until?->format('d/m/Y') ?? 'sem término').' · '.$period->ibs_cbs_regime->description()])->all()),
            DatePicker::make('valid_from')->label('Início da aplicação')->required(),
            DatePicker::make('valid_until')->label('Fim da aplicação (inclusive)')->afterOrEqual('valid_from'),
            TextInput::make('reference_period')->label('Competência de referência')->type('month')->columnSpanFull(),
            ...$inputs,
            Textarea::make('notes')->label('Observações')->rows(2)->maxLength(1000)->columnSpanFull(),
        ]);
    }

    public function editCategory(?int $id = null): void
    {
        $category = $id ? $this->categories->find($id) : null;
        abort_if($id && ! $category, 404);
        $this->resetValidation();
        $this->editor = 'category';
        $this->categoryId = $category?->id;
        $this->categoryForm->fill($category?->attributesToArray() ?? ['is_active' => true]);
    }

    public function editRate(int $categoryId, ?int $id = null, bool $duplicate = false): void
    {
        $category = $this->categories->find($categoryId);
        abort_unless($category, 404);
        $rate = $id ? $category->rates->find($id) : null;
        abort_if(($id || $duplicate) && ! $rate, 404);
        $this->resetValidation();
        $this->editor = 'rate';
        $this->categoryId = $categoryId;
        $this->rateId = $duplicate ? null : $rate?->id;
        $this->rateForm->fill($duplicate ? $rate->only(array_keys(FiscalEffectiveRate::PERCENTAGES)) : ($rate?->attributesToArray() ?? []));
    }

    public function closeEditor(): void
    {
        $this->reset('categoryId', 'rateId', 'editor', 'categoryData', 'rateData');
        $this->resetValidation();
    }

    public function save(FiscalRevenueService $service): void
    {
        abort_unless($this->editor, 400);
        $category = $this->editor === 'category';
        $data = $category ? $this->categoryForm->getState() : $this->rateForm->getState();
        try {
            if ($category) {
                $service->saveCategory(Filament::getTenant(), Filament::auth()->user(), $data, $this->categoryId);
            } else {
                $service->saveRate(Filament::getTenant(), Filament::auth()->user(), $this->categoryId, $data, $this->rateId);
            }
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $errors) {
                $this->addError($this->editor.'Data.'.$field, $errors[0]);
            }

            return;
        }

        unset($this->categories);
        $this->closeEditor();
        Notification::make()->title($category ? 'Enquadramento salvo.' : 'Alíquotas salvas.')->success()->send();
    }
}
