<?php

namespace Slimani\AiAssistant\Tests\Fixtures\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Slimani\AiAssistant\Tests\Fixtures\Models\Ticket;

class CountTickets implements Tool
{
    /** What it saw, for the tests. */
    public static ?string $seen = null;

    public function description(): string
    {
        return 'Counts the tickets.';
    }

    public function handle(Request $request): string
    {
        return self::$seen = (string) Ticket::query()->count();
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
