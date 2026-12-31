<?php

namespace Slimani\AiAssistant\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/** One answer of the AI engine, from the question until the chat has shown it. Kept encrypted in the cache. */
class Answer
{
    public const string PENDING = 'pending';

    public const string WORKING = 'working';

    /** It wants to do something that needs a yes. */
    public const string ASKING = 'asking';

    public const string DONE = 'done';

    private const int DAYS = 7;

    /** @param  array<string, mixed>  $state */
    private function __construct(public readonly string $token, private array $state) {}

    public static function start(string $owner, string $conversation): self
    {
        $answer = new self((string) Str::ulid(), []);
        $answer->update(['owner' => $owner, 'conversation' => $conversation, 'status' => self::PENDING, 'since' => now()->getTimestamp()]);

        return $answer;
    }

    /** Only for the one who asked. */
    public static function find(string $token, string $owner): ?self
    {
        $kept = Cache::get(self::key($token));
        $state = $kept === null ? null : json_decode(Crypt::decryptString($kept), true);

        return is_array($state) && $state['owner'] === $owner ? new self($token, $state) : null;
    }

    public function get(string $name): mixed
    {
        return $this->state[$name] ?? null;
    }

    public function is(string $status): bool
    {
        return $this->state['status'] === $status;
    }

    /** @param  array<string, mixed>  $change */
    public function update(array $change): void
    {
        $this->state = [...$this->state, ...$change];
        Cache::put(self::key($this->token), Crypt::encryptString(json_encode($this->state)), now()->addDays(self::DAYS));
    }

    /** Moves on from one status to the next, once: a double click or a repeated job finds it already moved. */
    public function claim(string $from, string $to): bool
    {
        return (bool) Cache::lock(self::key($this->token).'.lock', 10)->block(5, function () use ($from, $to): bool {
            $now = self::find($this->token, $this->state['owner']);

            if ($now === null || ! $now->is($from)) {
                return false;
            }

            $this->state = $now->state;
            $this->update(['status' => $to, 'since' => now()->getTimestamp()]);

            return true;
        });
    }

    private static function key(string $token): string
    {
        return "filament-ai-assistant.answer.{$token}";
    }
}
