<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Slimani\AiAssistant\Support\Web;

class ReadWebPage implements Tool
{
    public function __construct(private readonly Web $web) {}

    public function name(): string
    {
        return 'read_web_page';
    }

    public function description(): string
    {
        return 'Reads the text of one web page: one that search_web found, or an address the user wrote.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['url' => $schema->string()->description('The address of the page.')->required()];
    }

    public function handle(Request $request): string
    {
        return (string) json_encode($this->web->read((string) $request['url']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
