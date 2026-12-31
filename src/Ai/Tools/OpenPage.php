<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class OpenPage extends PageTool
{
    public function description(): string
    {
        return 'Takes the user to another page of the panel: a list, one record, or a form to create or edit, with fields already filled in. Use it when the user wants to see, open or go to something, or to prepare something to check. Returns what the opened page shows, so you can go on from there.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->string()->description('What it lists, as in the menu.')->required(),
            'record' => $schema->string()->description('Id or name of one record. Leave out for the list or to create.'),
            'mode' => $schema->string()->enum(['view', 'edit', 'create'])->description('Default: view.'),
            'fields' => $schema->array()->items($schema->object([
                'field' => $schema->string()->description('Field name or label.')->required(),
                'value' => $schema->string()->description('Text, number, a date as YYYY-MM-DD, or the name of an option or related record.')->required(),
            ]))->description('Only with edit or create.'),
        ];
    }

    protected function use(Request $request): array
    {
        return $this->page->open((string) $this->text($request, 'page'), $this->text($request, 'record'), $this->text($request, 'mode'), $this->items($request, 'fields'));
    }
}
