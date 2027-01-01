<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Slimani\AiAssistant\Support\Web;

class SearchWeb implements Tool
{
    public function __construct(private readonly Web $web) {}

    public function name(): string
    {
        return 'search_web';
    }

    public function description(): string
    {
        return 'Searches the web. Only for what is not on the open page or in the other tools: news, prices, rules, facts about the world.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('What to search for, in a few words. Never names of clients, amounts, emails or other private data.')->required(),
            'site' => $schema->string()->description('Only on this site, such as example.com. When the user names one.'),
        ];
    }

    public function handle(Request $request): string
    {
        return (string) json_encode($this->web->search((string) $request['query'], isset($request['site']) ? (string) $request['site'] : null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
