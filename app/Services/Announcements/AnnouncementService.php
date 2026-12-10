<?php

namespace App\Services\Announcements;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AnnouncementService
{
    public function cache(): Repository
    {
        return Cache::store(config('announcements.cache_store'));
    }

    public function catalog(string $panel): array
    {
        return $this->cache()->remember('announcements:catalog:'.$panel, config('announcements.cache_ttl'), function () use ($panel) {
            // One query, including all destinations for this panel. Scheduled entries are cached too.
            return DB::table('announcements as a')
                ->join('announcement_targets as t', 't.announcement_id', '=', 'a.id')
                ->where('t.panel', $panel)->where('a.is_published', true)
                ->where(fn ($query) => $query->whereNull('a.ends_at')->orWhere('a.ends_at', '>', now()))
                ->select('a.*', 't.page')->orderByDesc('a.id')->get()
                ->map(fn ($row) => (array) $row)->all();
        });
    }

    public function available(string $panel, string $page): array
    {
        return collect($this->catalog($panel))->filter(fn ($item) => in_array($item['page'], ['*', $page], true)
            && (! $item['starts_at'] || now()->gte($item['starts_at']))
            && (! $item['ends_at'] || now()->lt($item['ends_at']))
        )->unique('id')->values()->all();
    }

    public function unread(User $user, string $panel, string $page): array
    {
        $items = $this->available($panel, $page);
        if ($items === []) {
            return [];
        }
        $read = $this->cache()->remember('announcements:reads:user:'.$user->id, config('announcements.cache_ttl'),
            fn () => DB::table('announcement_reads')->where('user_id', $user->id)->pluck('announcement_id')->all());

        return array_values(array_filter($items, fn ($item) => ! in_array($item['id'], $read)));
    }

    public function markRead(User $user, int $id, string $panel, string $page): void
    {
        // Validate against the database so stale caches cannot authorize unpublished announcements.
        $allowed = Announcement::query()->whereKey($id)->where('is_published', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->whereHas('targets', fn ($q) => $q->where('panel', $panel)->whereIn('page', ['*', $page]))->exists();
        abort_unless($allowed, 404);

        DB::transaction(function () use ($user, $id) {
            DB::table('announcement_reads')->insertOrIgnore([
                'user_id' => $user->id, 'announcement_id' => $id, 'read_at' => now(),
            ]);
            DB::afterCommit(fn () => $this->cache()->forget('announcements:reads:user:'.$user->id));
        });
    }

    public function invalidateCatalogs(): void
    {
        foreach (array_keys(app(AnnouncementPages::class)->panels()) as $panel) {
            $this->cache()->forget('announcements:catalog:'.$panel);
        }
    }
}
