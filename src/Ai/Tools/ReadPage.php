<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class ReadPage extends PageTool
{
    public function description(): string
    {
        return 'Reads more of the open page than you were given with the message: further rows of a table, or one part of the page (a chart, figures, a table) in full. A form is read again as it is right now: use it when the user may have typed since the message.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'rows' => $schema->integer()->description('How many table rows to read, at most 100. Default 30.'),
            'skip' => $schema->integer()->description('Rows to skip, to read further in a long table.'),
            'part' => $schema->string()->description('Title of one part of the page. Leave out for the page itself.'),
        ];
    }

    protected function use(Request $request): array
    {
        return $this->page->read((int) ($request['rows'] ?? 30), (int) ($request['skip'] ?? 0), $this->text($request, 'part'));
    }
}
