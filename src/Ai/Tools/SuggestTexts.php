<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class SuggestTexts extends PageTool
{
    public function description(): string
    {
        return 'Proposes corrected or rewritten texts for the open form: each change is shown marked, with Accept and Undo. Use it to proofread, improve, shorten or translate. Send the whole new text of a field, only for fields that change. Keep names, numbers, prices, links and code exactly as they are.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'texts' => $schema->array()->items($schema->object([
                'field' => $schema->string()->description('Field name, as given with the open page.')->required(),
                'text' => $schema->string()->description('The complete new text of that field.')->required(),
            ]))->required(),
        ];
    }

    protected function use(Request $request): array
    {
        return $this->page->suggest(array_map(fn (array $item): array => ['field' => (string) ($item['field'] ?? ''), 'text' => (string) ($item['text'] ?? '')], $this->items($request, 'texts')));
    }
}
