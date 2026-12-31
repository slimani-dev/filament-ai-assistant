<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class SaveForm extends PageTool
{
    public function description(): string
    {
        return 'Presses the save button of the open form. Only when the user clearly asked to save in the last message.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function use(Request $request): array
    {
        return $this->page->save();
    }
}
