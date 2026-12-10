<?php

namespace App\Livewire;

use App\Models\User;
use App\Services\Announcements\AnnouncementPages;
use App\Services\Announcements\AnnouncementService;
use Filament\Facades\Filament;
use Livewire\Attributes\Locked;
use Livewire\Component;

class PageAnnouncements extends Component
{
    #[Locked]
    public string $panel;

    #[Locked]
    public string $page;

    public function mount(string $panel, string $page): void
    {
        $this->panel = $panel;
        $this->page = $page;
        $this->authorizeContext();
    }

    protected function authorizeContext(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User && $user->isActive(), 403);
        abort_unless(Filament::getCurrentPanel()?->getId() === $this->panel, 403);
        abort_unless($user->canAccessPanel(Filament::getPanel($this->panel)), 403);
        abort_unless($this->page !== '*' && isset(app(AnnouncementPages::class)->pages($this->panel)[$this->page]), 403);

        return $user;
    }

    public function markRead(int $id): void
    {
        app(AnnouncementService::class)->markRead($this->authorizeContext(), $id, $this->panel, $this->page);
    }

    public function render()
    {
        return view('livewire.page-announcements', [
            'announcements' => app(AnnouncementService::class)->unread($this->authorizeContext(), $this->panel, $this->page),
        ]);
    }
}
