<?php

namespace Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages;

use Filament\Resources\Pages\CreateRecord;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\TicketResource;

class CreateTicket extends CreateRecord
{
    protected static string $resource = TicketResource::class;

    /** @return list<array<string, mixed>> */
    public function assistantSuggestions(): array
    {
        return [['icon' => 'heroicon-o-star', 'title' => 'Read the invoice', 'prompt' => 'Fill in this form from the PDF', 'skill' => 'read-invoice', 'files' => ['application/pdf']]];
    }
}
