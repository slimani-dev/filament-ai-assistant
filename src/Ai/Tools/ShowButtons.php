<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ShowButtons extends PageTool
{
    public function description(): string
    {
        return 'Puts up to 4 buttons under your answer that open records or lists. Use it when your answer is about specific records the user will want to open next, never for the page already open and never as a guess.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'items' => $schema->array()->items($schema->object([
                'page' => $schema->string()->description('What it lists, as in the menu.')->required(),
                'record' => $schema->string()->description('Id of the record. Leave out for the whole list.'),
            ]))->required(),
        ];
    }

    protected function use(Request $request): array
    {
        return $this->page->buttons(array_map(fn (array $item): array => ['page' => (string) ($item['page'] ?? ''), 'record' => isset($item['record']) ? (string) $item['record'] : null], $this->items($request, 'items')));
    }
}
