<?php

namespace App\Filament\Shared\Pages;

use App\Models\Announcement;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Livewire\WithPagination;
use UnitEnum;

class AnnouncementHistory extends Page
{
    use WithPagination;

    protected static ?string $title = 'Novidades';

    protected static ?string $slug = 'novidades';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = 'Atualizações';

    protected static ?int $navigationSort = PHP_INT_MAX;

    protected string $view = 'filament.shared.pages.announcement-history';

    protected Width|string|null $maxContentWidth = Width::FiveExtraLarge;

    public function getLayout(): string
    {
        return match (Filament::getCurrentPanel()->getId()) {
            'operation' => 'components.operation.layout',
            'bpo' => 'components.bpo.layout',
            default => parent::getLayout(),
        };
    }

    public function announcements()
    {
        return Announcement::query()->where('is_published', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->whereHas('targets', fn ($q) => $q->where('panel', Filament::getCurrentPanel()->getId()))
            ->addSelect(['read_at' => DB::table('announcement_reads')
                ->select('read_at')->whereColumn('announcement_id', 'announcements.id')
                ->where('user_id', Filament::auth()->id())->limit(1)])
            ->orderByDesc('id')->paginate(15);
    }
}
