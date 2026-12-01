<?php

namespace App\Filament\Clusters\Financial\RelationManagers;

use App\Filament\RelationManagers\AttachmentsRelationManager;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;

class AccountAttachmentsRelationManager extends AttachmentsRelationManager
{
    protected static ?string $title = 'Documentos';

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->recordActionsAlignment('start');
    }

    public function isReadOnly(): bool
    {
        return false;
    }
}
