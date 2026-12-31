<?php

namespace Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages;

use Filament\Resources\Pages\CreateRecord;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\TicketResource;

class CreateTicket extends CreateRecord
{
    protected static string $resource = TicketResource::class;
}
