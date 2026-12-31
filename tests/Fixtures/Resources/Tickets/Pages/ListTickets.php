<?php

namespace Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages;

use Filament\Resources\Pages\ListRecords;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\TicketResource;

class ListTickets extends ListRecords
{
    protected static string $resource = TicketResource::class;

    public string $shape = 'list';

    /** @return array<string, mixed> */
    public function assistantContext(): array
    {
        return ['opening_hours' => '9 to 5'];
    }

    /** @return array<string, array<string, mixed>> */
    public function assistantControls(): array
    {
        return ['layout' => ['path' => 'shape', 'keys' => ['list' => 'List', 'board' => 'Board'], 'current' => $this->shape]];
    }
}
