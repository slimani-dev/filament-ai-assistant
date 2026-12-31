<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class FillForm extends PageTool
{
    public function description(): string
    {
        return 'Fills fields of the open form, in front of the user, without saving. The field names and options are given with the open page. Give the name of an option or a related record, never an id. Not for correcting texts the user wrote: use suggest_texts.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'fields' => $schema->array()->items($schema->object([
                'field' => $schema->string()->description('Field name, as given with the open page.')->required(),
                'value' => $schema->string()->description('Text, number, yes/no, a date as YYYY-MM-DD, or the name of an option.')->required(),
            ]))->required(),
        ];
    }

    protected function use(Request $request): array
    {
        return $this->page->fill(array_map(fn (array $item): array => ['field' => (string) ($item['field'] ?? ''), 'value' => $item['value'] ?? null], $this->items($request, 'fields')));
    }
}
