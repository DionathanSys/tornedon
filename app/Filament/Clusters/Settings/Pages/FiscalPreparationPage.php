<?php

namespace App\Filament\Clusters\Settings\Pages;

use App\Filament\Concerns\AuthorizesCompanyPermission;
use App\Models\Company;
use App\Models\User;
use App\Services\Fiscal\FiscalCompanyPreparationService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use UnitEnum;

class FiscalPreparationPage extends Page
{
    use AuthorizesCompanyPermission;

    protected string $view = 'filament.clusters.settings.pages.fiscal-preparation';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?int $navigationSort = 10;

    protected static ?string $title = 'Preparação fiscal 2027';

    public array $data = [];

    #[Locked]
    public ?array $report = null;

    protected static function rolePageAllowed(): bool
    {
        $company = Filament::getTenant();
        $actor = Filament::auth()->user();

        return $company instanceof Company && $actor instanceof User
            && app(FiscalCompanyPreparationService::class)->canInspect($company, $actor);
    }

    public function mount(): void
    {
        $this->form->fill(['date' => '2027-01-01']);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            DatePicker::make('date')->label('Data para verificar os cadastros')->required()->minDate('2027-01-01')
                ->helperText('Esta data consulta vigências; não define datas de emissão, competência ou prestação.'),
        ]);
    }

    public function inspect(FiscalCompanyPreparationService $service): void
    {
        $data = $this->form->getState();
        $this->report = $service->inspect(Filament::getTenant(), Filament::auth()->user(), $data['date']);
    }
}
