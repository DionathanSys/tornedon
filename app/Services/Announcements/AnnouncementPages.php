<?php

namespace App\Services\Announcements;

use App\Filament\Bpo\Pages\CashFlow;
use App\Filament\Bpo\Pages\Portfolio;
use Filament\Facades\Filament;

class AnnouncementPages
{
    private array $resolvedPages = [];

    public function panels(): array
    {
        return collect(Filament::getPanels())->mapWithKeys(fn ($panel) => [
            $panel->getId() => match ($panel->getId()) {
                'admin' => 'Admin', 'operation' => 'Operação', 'mobile' => 'Mobile',
                'management' => 'Management', 'bpo' => 'BPO', default => $panel->getId(),
            },
        ])->all();
    }

    public function pages(?string $panel): array
    {
        if (isset($this->resolvedPages[$panel ?? ''])) {
            return $this->resolvedPages[$panel];
        }
        if (! $panel || ! isset(Filament::getPanels()[$panel])) {
            return [];
        }

        $instance = Filament::getPanel($panel);
        $pages = ['*' => 'Todas as telas do painel'];
        foreach ($instance->getPages() as $page) {
            $pages[$page] = $page::getNavigationLabel();
        }
        if ($panel === 'bpo') {
            foreach ([Portfolio::class, CashFlow::class] as $page) {
                $pages[$page] = $page::getNavigationLabel();
            }
        }
        foreach ($instance->getResources() as $resource) {
            foreach ($resource::getPages() as $name => $registration) {
                $pages[$registration->getPage()] = $resource::getPluralModelLabel().' → '.match ($name) {
                    'index' => 'Listagem', 'create' => 'Criação', 'edit' => 'Edição', 'view' => 'Detalhes', default => $name,
                };
            }
        }

        return $this->resolvedPages[$panel] = $pages;
    }
}
