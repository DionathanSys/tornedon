<?php

namespace App\Filament\Management\Resources\Announcements\Pages;

use App\Filament\Management\Resources\Announcements\AnnouncementResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAnnouncement extends CreateRecord
{
    protected static string $resource = AnnouncementResource::class;

    protected ?bool $hasDatabaseTransactions = true;
}
