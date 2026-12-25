<?php

namespace Slimani\Assistant\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Slimani\Assistant\Reply;

/**
 * The page somebody had open when they asked, kept until the answer is written in a queue, together
 * with what the assistant wants to show in the chat and do on that page.
 */
class PageSession
{
    private const int MINUTES = 30;

    /** Seconds the browser gets to do something. */
    private const int WAIT = 15;

    private function __construct(private readonly string $id) {}

    /**
     * @param  list<string>  $selected
     * @param  list<string>  $around
     */
    public static function start(string $id, ?string $snapshot, array $selected = [], ?string $url = null, array $around = []): self
    {
        // Encrypted: the state of a form holds what was typed in it.
        Cache::put(self::key($id), Crypt::encryptString(json_encode(['snapshot' => $snapshot, 'selected' => $selected, 'url' => $url, 'around' => $around])), now()->addMinutes(self::MINUTES));

        return new self($id);
    }

    public static function find(string|int|null $id): ?self
    {
        return $id !== null && Cache::has(self::key((string) $id)) ? new self((string) $id) : null;
    }

    public function page(): ?OpenPage
    {
        $state = json_decode(Crypt::decryptString(Cache::get(self::key($this->id))), true);

        return rescue(fn (): ?OpenPage => OpenPage::fromSnapshot($state['snapshot'], $state['selected'], $state['url'], $state['around'] ?? []));
    }

    /**
     * Does something on the page now and waits until it is done, so the assistant can go on from there.
     *
     * @param  list<array<string, mixed>>  $actions
     * @return 'done'|'later'|'lost' later: it happens together with the answer
     */
    public function act(array $actions): string
    {
        // Nobody can answer while the same process is busy here.
        if ($actions === [] || config('queue.default') === 'sync') {
            $this->push(tap(Reply::make(), fn (Reply $reply) => $reply->actions = $actions));

            return 'later';
        }

        $id = (string) Str::ulid();
        $key = self::key($this->id);
        Cache::put("{$key}.live", ['id' => $id, 'actions' => $actions], now()->addMinute());

        for ($end = microtime(true) + self::WAIT; microtime(true) < $end; usleep(200_000)) {
            if (Cache::get("{$key}.done") === $id) {
                return 'done';
            }
        }

        // Too late now: it must not happen by surprise.
        Cache::forget("{$key}.live");

        return 'lost';
    }

    /** What the browser has to do now, handed out once. @return array{id: string, actions: list<array<string, mixed>>}|null */
    public function takeActions(): ?array
    {
        return Cache::pull(self::key($this->id).'.live');
    }

    /**
     * The browser did it, and this is how the page looks now.
     *
     * @param  list<string>  $selected
     * @param  list<string>  $around
     */
    public function done(string $action, ?string $snapshot, array $selected, ?string $url, array $around): void
    {
        self::start($this->id, $snapshot, $selected, $url, $around);
        Cache::put(self::key($this->id).'.done', $action, now()->addMinute());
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
