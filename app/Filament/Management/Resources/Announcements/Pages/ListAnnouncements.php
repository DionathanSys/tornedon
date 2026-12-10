<?php

namespace App\Filament\Management\Resources\Announcements\Pages;

use App\Filament\Management\Resources\Announcements\AnnouncementResource;
use Filament\Resources\Pages\ListRecords;

class ListAnnouncements extends ListRecords
{
    protected static string $resource = AnnouncementResource::class;
}
