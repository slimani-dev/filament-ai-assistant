<?php

namespace Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Slimani\AiAssistant\Tests\Fixtures\Models\Ticket;

class TicketResource extends Resource
{
    public const array PRIORITIES = ['low' => 'Low', 'high' => 'High'];

    protected static ?string $model = Ticket::class;

    protected static ?string $recordTitleAttribute = 'title';

    public static function canEdit(Model $record): bool
    {
        return $record->getAttribute('title') !== 'Locked';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required(),
            Select::make('priority')->options(self::PRIORITIES),
            Select::make('owner_id')->label('Owner')->relationship('owner', 'name')->searchable(),
            DatePicker::make('due_at')->label('Due date'),
            RichEditor::make('body'),
            TextInput::make('api_token')->label('Token'),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([TextEntry::make('title'), TextEntry::make('priority'), TextEntry::make('api_token')]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->searchable()->sortable(),
                TextColumn::make('priority')->formatStateUsing(fn (string $state): string => self::PRIORITIES[$state]),
                TextColumn::make('due_at')->label('Due date')->date(),
                TextColumn::make('price')->numeric(),
            ])
            ->filters([SelectFilter::make('priority')->options(self::PRIORITIES)]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTickets::route('/'),
            'create' => Pages\CreateTicket::route('/create'),
            'view' => Pages\ViewTicket::route('/{record}'),
            'edit' => Pages\EditTicket::route('/{record}/edit'),
        ];
    }
}
