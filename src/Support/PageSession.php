<?php

namespace Slimani\Assistant\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Slimani\Assistant\Reply;

/**
 * The page somebody had open when they asked, kept until the answer is written in a queue, together
 * with what the assistant wants to show in the chat and do on that page.
 */
class PageSession
{
    private const int MINUTES = 30;

    private function __construct(private readonly string $id) {}

    /** @param  list<string>  $selected */
    public static function start(string $id, ?string $snapshot, array $selected = [], ?string $url = null): self
    {
        // Encrypted: the state of a form holds what was typed in it.
        Cache::put(self::key($id), Crypt::encryptString(json_encode(['snapshot' => $snapshot, 'selected' => $selected, 'url' => $url])), now()->addMinutes(self::MINUTES));

        return new self($id);
    }

    public static function find(string|int|null $id): ?self
    {
        return $id !== null && Cache::has(self::key((string) $id)) ? new self((string) $id) : null;
    }

    public function page(): ?OpenPage
    {
        $state = json_decode(Crypt::decryptString(Cache::get(self::key($this->id))), true);

        return rescue(fn (): ?OpenPage => OpenPage::fromSnapshot($state['snapshot'], $state['selected'], $state['url']));
    }

    /** Adds to the answer being written. */
    public function push(Reply $part): void
    {
        $sofar = $this->parts();

        Cache::put(self::key($this->id).'.parts', [
            'blocks' => [...$sofar['blocks'], ...$part->blocks],
            'steps' => [...$sofar['steps'], ...$part->steps],
            'actions' => [...$sofar['actions'], ...$part->actions],
        ], now()->addMinutes(self::MINUTES));
    }

    /** Everything added since the last time, once: an action must not run twice. */
    public function pull(): Reply
    {
        $reply = Reply::make();
        ['blocks' => $reply->blocks, 'steps' => $reply->steps, 'actions' => $reply->actions] = $this->parts();
        Cache::forget(self::key($this->id).'.parts');

        return $reply;
    }

    /** @return array{blocks: list<array<string, mixed>>, steps: list<string>, actions: list<array<string, mixed>>} */
    private function parts(): array
    {
        return Cache::get(self::key($this->id).'.parts', ['blocks' => [], 'steps' => [], 'actions' => []]);
    }

    private static function key(string $id): string
    {
        return "filament-assistant.page.{$id}";
    }
}
