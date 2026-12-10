<?php

namespace App\Filament\Management\Resources\Announcements\Pages;

use App\Filament\Management\Resources\Announcements\AnnouncementResource;
use Filament\Resources\Pages\EditRecord;

class EditAnnouncement extends EditRecord
{
    protected static string $resource = AnnouncementResource::class;

    protected ?bool $hasDatabaseTransactions = true;
}
