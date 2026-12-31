<?php

namespace Slimani\AiAssistant\Tests\Fixtures\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Slimani\AiAssistant\Ai\Tools\PageTool;

class TakeFile extends PageTool
{
    public function description(): string
    {
        return 'Puts the attached file in the form.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function use(Request $request): array
    {
        return $this->page->set('title', $this->page->files()[0]['name']);
    }
}
