<?php

namespace App\Filament\Management\Resources\Announcements\Pages;

use App\Filament\Management\Resources\Announcements\AnnouncementResource;
use App\Support\AnnouncementContent;
use Filament\Resources\Pages\EditRecord;

class EditAnnouncement extends EditRecord
{
    protected static string $resource = AnnouncementResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['details'] = AnnouncementContent::forEditor($data['details'] ?? null);

        return $data;
    }
}
