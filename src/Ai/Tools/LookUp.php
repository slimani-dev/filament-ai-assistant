<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class LookUp extends PageTool
{
    public function description(): string
    {
        return 'Reads any other page of the panel without opening it: a list, with an optional search, or one record with everything on it.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->string()->description('What it lists, as in the menu. A wrong name returns the list of pages.')->required(),
            'record' => $schema->string()->description('Id or name of one record.'),
            'search' => $schema->string()->description('Text to search in the list.'),
            'rows' => $schema->integer()->description('At most 100. Default 20.'),
        ];
    }

    protected function use(Request $request): array
    {
        return $this->page->lookUp((string) $this->text($request, 'page'), $this->text($request, 'record'), $this->text($request, 'search'), (int) ($request['rows'] ?? 20));
    }
}
