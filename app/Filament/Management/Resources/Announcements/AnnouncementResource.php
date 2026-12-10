<?php

namespace App\Filament\Management\Resources\Announcements;

use App\Filament\Management\Resources\Announcements\Pages\CreateAnnouncement;
use App\Filament\Management\Resources\Announcements\Pages\EditAnnouncement;
use App\Filament\Management\Resources\Announcements\Pages\ListAnnouncements;
use App\Models\Announcement;
use App\Models\User;
use App\Services\Announcements\AnnouncementPages;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class AnnouncementResource extends Resource
{
    protected static ?string $model = Announcement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = 'Atualizações';

    protected static ?int $navigationSort = PHP_INT_MAX - 1;

    protected static ?string $modelLabel = 'Comunicado';

    protected static ?string $pluralModelLabel = 'Comunicados';

    protected static bool $isScopedToTenant = false;

    public static function canViewAny(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->canAccessManagementPanel();
    }

    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    public static function canEdit(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function canDelete(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('Título')->required()->maxLength(255)->columnSpanFull(),
            Textarea::make('summary')->label('Resumo')->required()->maxLength(500)->rows(2)->columnSpanFull(),
            RichEditor::make('details')->label('Detalhes')->required()->columnSpanFull()
                ->toolbarButtons([
                    ['bold', 'italic', 'underline', 'strike', 'link'],
                    ['h2', 'h3', 'bulletList', 'orderedList', 'blockquote'],
                    ['undo', 'redo'],
                ])
                ->fileAttachments(false)
                ->helperText('Use a barra para formatar o texto. Emojis podem ser digitados ou colados, como ✨ 🚀 📋. Para mudanças relevantes, publique um novo comunicado: editar não reinicia as leituras.'),
            Select::make('type')->label('Tipo')->options(Announcement::TYPES)->default('feature')->required(),
            Toggle::make('is_published')->label('Publicado')->default(false),
            DateTimePicker::make('starts_at')->label('Exibir a partir de')->seconds(false),
            DateTimePicker::make('ends_at')->label('Exibir até')->seconds(false)->after('starts_at'),
            Repeater::make('targets')->label('Destinos')->relationship()->minItems(1)->defaultItems(1)
                ->rules([fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                    $destinations = collect($value)->map(fn ($target) => ($target['panel'] ?? '').'|'.($target['page'] ?? ''));
                    if ($destinations->unique()->count() !== $destinations->count()) {
                        $fail('Não repita o mesmo painel e tela nos destinos.');
                    }
                }])
                ->columns(2)->columnSpanFull()->schema([
                    Select::make('panel')->label('Painel')->required()
                        ->options(fn () => app(AnnouncementPages::class)->panels())->live()
                        ->afterStateUpdated(fn (Set $set) => $set('page', null)),
                    Select::make('page')->label('Tela')->required()->searchable()
                        ->options(fn (Get $get) => app(AnnouncementPages::class)->pages($get('panel'))),
                ])
                ->helperText('O mesmo comunicado pode aparecer em várias telas. A leitura é única por usuário, em todos os painéis e empresas. Não repita o mesmo destino.'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->label('Título')->searchable()->wrap(),
            TextColumn::make('type')->label('Tipo')->formatStateUsing(fn ($state) => Announcement::TYPES[$state] ?? $state),
            IconColumn::make('is_published')->label('Publicado')->boolean(),
            TextColumn::make('starts_at')->label('Início')->dateTime('d/m/Y H:i')->sortable(),
            TextColumn::make('ends_at')->label('Fim')->dateTime('d/m/Y H:i')->sortable(),
        ])->recordActions([EditAction::make(), DeleteAction::make()])
            ->toolbarActions([CreateAction::make()->label('Novo comunicado')])->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAnnouncements::route('/'),
            'create' => CreateAnnouncement::route('/create'),
            'edit' => EditAnnouncement::route('/{record}/edit'),
        ];
    }
}
