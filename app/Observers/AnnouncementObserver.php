<?php

namespace App\Observers;

use App\Services\Announcements\AnnouncementService;
use Illuminate\Database\Eloquent\Model;

class AnnouncementObserver
{
    public function saved(Model $model): void
    {
        $model->getConnection()->afterCommit(fn () => app(AnnouncementService::class)->invalidateCatalogs());
    }

    public function deleted(Model $model): void
    {
        $this->saved($model);
    }
}
