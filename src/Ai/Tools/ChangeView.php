<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ChangeView extends PageTool
{
    public function description(): string
    {
        return 'Changes what the open page shows, in front of the user: the period or filter of a chart, the search, filters, order or tab of a table, the section below a record. Returns the page as it is afterwards, so you can answer from the new numbers. The controls and their options are listed with the open page and with each of its parts.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'changes' => $schema->array()->items($schema->object([
                'part' => $schema->string()->description('Title of the chart or table on the page, as listed in its parts. Leave out for the page itself.'),
                'control' => $schema->string()->description('Name of the control: filter, search, sort, tab, section, or the name of a table filter.')->required(),
                'value' => $schema->string()->description('One of its options, or text to search. Empty clears it.')->required(),
            ]))->required(),
        ];
    }

    protected function use(Request $request): array
    {
        return $this->page->changeView(array_map(fn (array $change): array => ['part' => $change['part'] ?? null, 'control' => (string) ($change['control'] ?? ''), 'value' => is_scalar($change['value'] ?? null) ? (string) $change['value'] : null], $this->items($request, 'changes')));
    }
}
