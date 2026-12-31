<?php

namespace Slimani\AiAssistant\Tests\Fixtures\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Slimani\AiAssistant\Tests\Fixtures\Models\Ticket;

/** Asks first. */
class CloseTickets implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function description(): string
    {
        return 'Deletes all tickets of a priority.';
    }

    public function handle(Request $request): string
    {
        return 'Closed: '.Ticket::query()->where('priority', $request['priority'])->delete();
    }

    public function schema(JsonSchema $schema): array
    {
        return ['priority' => $schema->string()->required()];
    }
}
