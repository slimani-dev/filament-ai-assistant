<?php

namespace Slimani\AiAssistant\Support;

use Illuminate\Support\Str;
use Slimani\AiAssistant\AssistantPlugin;

/** What the chat offers for the open page: its own suggestions first, then those of every page. */
class Suggestions
{
    /** @param  list<array{icon: string, title: string, hint?: string, prompt?: string, skill?: string, files?: list<string>, auto_send?: bool}>  $items */
    private function __construct(public readonly array $items) {}

    public static function on(?OpenPage $page): self
    {
        return new self(collect([...$page?->suggestions() ?? [], ...AssistantPlugin::get()->getEngine()->suggestions($page)])->unique('title')->values()->all());
    }

    /**
     * The one for files that came without a word. Every file must be of a type it takes.
     *
     * @param  list<string>  $types  mime types, as found in the files themselves
     * @return array<string, mixed>|null
     */
    public function forFiles(array $types): ?array
    {
        return $types === [] ? null : collect($this->items)
            ->first(fn (array $item): bool => ($item['files'] ?? []) !== [] && collect($types)->every(fn (string $type): bool => Str::is($item['files'], $type)));
    }

    /** The skill that goes with a message, when it is one of these suggestions. */
    public function skill(string $message): ?string
    {
        return collect($this->items)->first(fn (array $item): bool => filled($item['skill'] ?? null) && self::sent($item) === $message)['skill'] ?? null;
    }

    /** @param  array<string, mixed>  $item */
    public static function sent(array $item): string
    {
        return trim($item['prompt'] ?? $item['title']);
    }
}
