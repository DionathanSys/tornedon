<?php

namespace App\Filament\Clusters\Financial\RelationManagers;

use App\Filament\RelationManagers\AttachmentsRelationManager;

class AccountAttachmentsRelationManager extends AttachmentsRelationManager
{
    protected static ?string $title = 'Documentos';

    public function isReadOnly(): bool
    {
        return false;
    }
}
