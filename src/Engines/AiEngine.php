<?php

namespace Slimani\AiAssistant\Engines;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Ai\Models\Conversation;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Jobs\AnswerMessage;
use Slimani\AiAssistant\Models\AssistantChat;
use Slimani\AiAssistant\Reply;
use Slimani\AiAssistant\Support\Answer;
use Slimani\AiAssistant\Support\Attachments;
use Slimani\AiAssistant\Support\OpenPage;
use Slimani\AiAssistant\Support\PageSession;

/** The engine that comes with the plugin: any provider of laravel/ai, answering from a queue. */
class AiEngine implements Deferred, Engine, Limited
{
    /** Seconds after which nobody is working on an answer any more. */
    private const int LOST = 600;

    public function reply(string $message, Closure $keepPage, array $files = [], string $conversation = ''): Reply
    {
        $refused = self::refuse();

        if ($refused !== null) {
            return Reply::make($refused);
        }

        $answer = Answer::start(self::owner(), $conversation);
        $keepPage($answer->token);
        AnswerMessage::start($answer, self::owner(), $message, Attachments::store($files));

        return Reply::pending($answer->token);
    }

    /**
     * A message from outside the panel, as the user who is signed in. The answer goes back there.
     *
     * @param  list<array{path: string, name: string, mime: string}>  $files
     * @return ?string why it is not answered
     */
    public function askFrom(AssistantChat $chat, string $message, array $files = []): ?string
    {
        $refused = self::refuse();

        if ($refused === null) {
            $answer = Answer::start(self::owner(), $chat->conversation);
            $answer->update(['chat' => $chat->id]);
            // No page is open; other pages can be looked up.
            PageSession::start($answer->token, null);
            AnswerMessage::start($answer, self::owner(), $message, $files);
        }

        return $refused;
    }

    /** Counts the message, or says why it cannot be answered. */
    private static function refuse(): ?string
    {
        if (Filament::hasTenancy() && Filament::getTenant() === null) {
            return __('Open one of your workspaces first.');
        }

        if (AssistantPlugin::get()->getModels() === []) {
            return __('The AI is not connected: its key is missing or was refused.');
        }

        foreach (self::limiters() as $key => [$limit]) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                return __('You have used all your messages. You can write again :time.', ['time' => now()->addSeconds(RateLimiter::availableIn($key))->diffForHumans()]);
            }
        }

        foreach (self::limiters() as $key => [, $seconds]) {
            RateLimiter::hit($key, $seconds);
        }

        return null;
    }

    public function check(string $token): ?Reply
    {
        $answer = Answer::find($token, self::owner());

        if ($answer === null) {
            return Reply::make(__('This answer is no longer available. Ask again.'));
        }

        if ($answer->is(Answer::PENDING) || $answer->is(Answer::WORKING)) {
            return now()->getTimestamp() - $answer->get('since') < self::LOST ? null : Reply::make(__('No answer came. The queue worker may not be running.'));
        }

        // The words first, then the cards and what happens on the page.
        $reply = Reply::make();
        blank($answer->get('text')) ?: $reply->markdown($answer->get('text'));
        $page = PageSession::find($token)?->pull() ?? Reply::make();
        $reply->blocks = [...$reply->blocks, ...$page->blocks];
        $reply->steps = $page->steps;
        $reply->actions = $page->actions;
        $reply->sources($answer->get('sources') ?? [])->writtenBy($answer->get('model'), $answer->get('tokens'));
        $reply->missedWeb = (bool) $answer->get('missed_web');

        return $answer->is(Answer::ASKING) ? $reply->approval($token, self::describe($answer->get('approvals') ?? [])) : $reply;
    }

    public function limits(): ?array
    {
        return collect(self::limiters())->map(fn (array $limiter, string $key): array => [
            'left' => RateLimiter::remaining($key, $limiter[0]),
            'limit' => $limiter[0],
            'resets' => RateLimiter::attempts($key) > 0 ? now()->getTimestamp() + RateLimiter::availableIn($key) : null,
        ])->sortBy('left')->first();
    }

    /** @return array<string, array{int, int}> how many messages in how many seconds */
    private static function limiters(): array
    {
        $plugin = AssistantPlugin::get();
        $key = 'filament-ai-assistant:'.self::owner();

        return array_filter([$key => [$plugin->getRateLimit(), 60], "{$key}:day" => [$plugin->getDailyLimit(), 86400]], fn (array $limiter): bool => $limiter[0] !== null);
    }

    public function decide(string $token, bool $approved): void
    {
        $answer = Answer::find($token, self::owner());

        if ($answer?->claim(Answer::ASKING, Answer::PENDING)) {
            AnswerMessage::start($answer, self::owner(), approved: $approved);
        }
    }

    /** Every chat is remembered by itself: nothing to do for a new one. */
    public function forget(): void {}

    public function delete(string $conversation): void
    {
        Cache::forget(self::memory(self::owner(), $conversation).'.sites');
        $id = Cache::pull(self::memory(self::owner(), $conversation));
        $stored = $id === null ? null : Conversation::query()->find($id);

        if ($stored !== null) {
            $stored->messages()->delete();
            $stored->delete();
        }
    }

    public function suggestions(?OpenPage $page): array
    {
        $defaults = $this->defaultSuggestions($page);

        return array_values(AssistantPlugin::get()->getSuggestions($page, $defaults) ?? $defaults);
    }

    /** @return list<array{icon: string, title: string, hint: string}> */
    private function defaultSuggestions(?OpenPage $page): array
    {
        $suggest = fn (string $icon, string $title, string $hint): array => ['icon' => "heroicon-o-{$icon}", 'title' => $title, 'hint' => $hint];
        $resource = $page?->resource();

        return array_values(array_filter(match (true) {
            $page?->hasTable() => [
                $suggest('table-cells', __('Sum up this table'), __('How it splits, totals, what is missing')),
                $suggest('fire', __('What should I deal with first here?'), __('What is late, stuck or incomplete')),
                $resource !== null && $resource::hasPage('create') && $resource::canCreate()
                    ? $suggest('plus', __('Prepare a new :item', ['item' => $resource::getModelLabel()]), __('Tell me the details and I fill it in')) : null,
            ],
            $page?->hasForm() => [
                $suggest('pencil', __('Proofread this form'), __('Spelling and style, you accept each change')),
                $suggest('exclamation-circle', __('What is missing in this form?'), __('Before you save')),
                $suggest('sparkles', __('Make these texts more professional'), __('Same meaning, better wording')),
            ],
            $page?->record() !== null => [
                $suggest('document-text', __('What should I know about this?'), __('This record and what is linked to it')),
                $suggest('forward', __('What is the next step here?'), __('From what is filled in and what is missing')),
            ],
            default => [
                $suggest('light-bulb', __('What can you do here?'), __('The pages and tools I can use for you')),
            ],
        }));
    }

    /** Who is asking, and where: nobody else gets the answer. */
    public static function owner(): string
    {
        return implode('.', array_filter([Filament::getCurrentOrDefaultPanel()->getId(), Filament::auth()->id(), Filament::getTenant()?->getKey()], filled(...)));
    }

    /** Where the id of the stored conversation of a chat is kept. */
    public static function memory(string $owner, string $conversation): string
    {
        return "filament-ai-assistant.conversation.{$owner}.{$conversation}";
    }

    /** @param  list<array{tool: string, arguments: array<string, mixed>, reason: ?string}>  $approvals */
    public static function describe(array $approvals): string
    {
        return collect($approvals)->map(function (array $approval): string {
            $lines = collect(Arr::dot($approval['arguments']))
                ->reject(fn (mixed $value): bool => $value === null || $value === '' || $value === [])
                ->map(fn (mixed $value, string $key): string => '- '.str_replace('_', ' ', $key).': '.Str::limit(Str::squish(strip_tags(is_bool($value) ? ($value ? __('Yes') : __('No')) : (string) $value)), 300))
                ->implode("\n");

            return implode("\n", array_filter(['**'.__(Str::ucfirst(Str::lower(Str::headline($approval['tool'])))).'**', $approval['reason'] ?? null, $lines]));
        })->implode("\n\n");
    }
}
