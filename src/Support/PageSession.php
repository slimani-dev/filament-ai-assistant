<?php

namespace Slimani\AiAssistant\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Slimani\AiAssistant\Reply;

/**
 * The page somebody had open when they asked, kept until the answer is written in a queue, together
 * with what the assistant wants to show in the chat and do on that page.
 */
class PageSession
{
    private const int MINUTES = 30;

    /** Seconds the browser gets to do something. */
    private const int WAIT = 15;

    /** Only to look again: not worth more. */
    private const int LOOK = 5;

    private function __construct(private readonly string $id) {}

    /**
     * @param  list<string>  $selected
     * @param  list<string>  $around
     * @param  array<string, mixed>  $before  state path => old value of what was changed in the form and not saved
     */
    public static function start(string $id, ?string $snapshot, array $selected = [], ?string $url = null, array $around = [], array $before = []): self
    {
        // Encrypted: the state of a form holds what was typed in it.
        Cache::put(self::key($id), Crypt::encryptString(json_encode(['snapshot' => $snapshot, 'selected' => $selected, 'url' => $url, 'around' => $around, 'before' => $before])), now()->addMinutes(self::MINUTES));

        return new self($id);
    }

    public static function find(string|int|null $id): ?self
    {
        return $id !== null && Cache::has(self::key((string) $id)) ? new self((string) $id) : null;
    }

    public function page(): ?OpenPage
    {
        $state = $this->state();

        return $state === [] ? null : rescue(fn (): ?OpenPage => OpenPage::fromSnapshot($state['snapshot'], $state['selected'], $state['url'], $state['around'] ?? []));
    }

    /** @return array<string, mixed> */
    public function before(): array
    {
        return $this->state()['before'] ?? [];
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $kept = Cache::get(self::key($this->id));

        return $kept === null ? [] : json_decode(Crypt::decryptString($kept), true);
    }

    /** Asks the browser how the page looks now. False when it does not answer: then the page as it was stays. */
    public function lookAgain(): bool
    {
        $key = self::key($this->id);

        if (config('queue.default') === 'sync' || Cache::has("{$key}.away")) {
            return false;
        }

        $seen = $this->inBrowser([['type' => 'look', 'path' => parse_url((string) ($this->state()['url'] ?? ''), PHP_URL_PATH) ?: null]], self::LOOK);
        // Closed or elsewhere: not waited for again at every step.
        $seen || Cache::put("{$key}.away", true, now()->addMinute());

        return $seen;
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

        return $this->inBrowser($actions, self::WAIT) ? 'done' : 'lost';
    }

    /** @param  list<array<string, mixed>>  $actions */
    private function inBrowser(array $actions, int $seconds): bool
    {
        $id = (string) Str::ulid();
        $key = self::key($this->id);
        Cache::put("{$key}.live", ['id' => $id, 'actions' => $actions], now()->addMinute());

        for ($end = microtime(true) + $seconds; microtime(true) < $end; usleep(200_000)) {
            if (Cache::get("{$key}.done") === $id) {
                return true;
            }
        }

        // Too late now: it must not happen by surprise.
        Cache::forget("{$key}.live");

        return false;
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
     * @param  array<string, mixed>  $before
     */
    public function done(string $action, ?string $snapshot, array $selected, ?string $url, array $around, array $before = []): void
    {
        self::start($this->id, $snapshot, $selected, $url, $around, $before);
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
        return "filament-ai-assistant.page.{$id}";
    }
}
