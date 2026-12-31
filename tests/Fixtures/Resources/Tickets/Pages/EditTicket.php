<?php

namespace Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages;

use Filament\Resources\Pages\EditRecord;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\TicketResource;

class EditTicket extends EditRecord
{
    protected static string $resource = TicketResource::class;
}
