<?php

namespace Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages;

use Filament\Resources\Pages\EditRecord;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\TicketResource;

class EditTicket extends EditRecord
{
    protected static string $resource = TicketResource::class;

    /** @return list<array<string, string>> */
    public function assistantSuggestions(): array
    {
        return [['icon' => 'heroicon-o-star', 'title' => 'Split this ticket', 'prompt' => 'Propose two tickets for this one']];
    }
}
