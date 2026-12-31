<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ShowTableSummary extends PageTool
{
    public function description(): string
    {
        return 'For the open table: shows cards with the number of rows, exact totals, how the rows split (by status, client…) and which records miss a value, with links to complete them. Use it to sum up a table or to count or add up anything in it.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function use(Request $request): array
    {
        return $this->page->summary();
    }
}
