<?php

namespace Slimani\AiAssistant\Jobs;

use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\UrlCitation;
use RuntimeException;
use Slimani\AiAssistant\Ai\Middleware\UseModels;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Engines\AiEngine;
use Slimani\AiAssistant\Exceptions\AnswerCutShort;
use Slimani\AiAssistant\PageTools;
use Slimani\AiAssistant\Support\Answer;
use Slimani\AiAssistant\Support\Attachments;
use Slimani\AiAssistant\Support\PageSession;
use Slimani\AiAssistant\Support\Refusal;
use Slimani\AiAssistant\Support\Suggestions;
use Slimani\AiAssistant\Support\Web;
use Throwable;

/** Asks the model, as the user who wrote the message: same panel, same tenant, same permissions. */
class AnswerMessage implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** Waiting for the previous message counts as a try; a real error is never repeated, it could act twice. */
    public int $tries = 60;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    /** @param  list<array{path: string, name: string, mime: string}>  $files */
    public function __construct(
        public string $token,
        public string $owner,
        public string $panel,
        public Model&Authenticatable $user,
        public ?Model $tenant,
        public string $locale,
        public string $message = '',
        public array $files = [],
        public ?bool $approved = null,
    ) {
        $this->timeout = config('filament-ai-assistant.timeout');
        $this->onConnection(config('filament-ai-assistant.queue.connection') ?: null);
        $this->onQueue(config('filament-ai-assistant.queue.queue') ?: null);
    }

    /** @param  list<array{path: string, name: string, mime: string}>  $files */
    public static function start(Answer $answer, string $owner, string $message = '', array $files = [], ?bool $approved = null): void
    {
        $user = Filament::auth()->user();

        if (! $user instanceof Model) {
            throw new RuntimeException('The assistant needs a user that is an Eloquent model.');
        }

        dispatch(new self($answer->token, $owner, Filament::getCurrentOrDefaultPanel()->getId(), $user, Filament::getTenant(), app()->getLocale(), $message, $files, $approved));
    }

    /** @return list<WithoutOverlapping> one message at a time, so answers follow the conversation */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("filament-ai-assistant.{$this->owner}"))->releaseAfter(3)->expireAfter($this->timeout + 10)];
    }

    public function handle(): void
    {
        $answer = Answer::find($this->token, $this->owner);

        // Already answered, or started by a worker that died: never twice.
        if (! $answer?->claim(Answer::PENDING, Answer::WORKING)) {
            return;
        }

        $this->asUser(function () use ($answer): void {
            $session = PageSession::find($this->token);
            // After a yes this is a new job, for the same message.
            $this->approved === null ? $answer->update(['files' => $this->files]) : $this->files = $answer->get('files') ?? [];
            $session === null || app()->instance(PageTools::class, new PageTools($session, files: Attachments::stored($this->files)));

            // After a yes the message is the one it was asked for.
            $this->approved === null ? $answer->update(['message' => $this->message]) : $this->message = (string) $answer->get('message');
            // "And my photo": of the site named a message earlier.
            $sites = AiEngine::memory($this->owner, (string) $answer->get('conversation')).'.sites';
            $web = AssistantPlugin::get()->getWeb(implode(' ', [...Cache::get($sites, []), $this->message]));

            if ($web !== null) {
                app()->instance(Web::class, $web);
                $web->addresses() === [] || Cache::put($sites, array_slice(array_values(array_unique($web->addresses())), -20), now()->addDay());
            }

            try {
                $this->ask($answer);
            } finally {
                app()->forgetInstance(PageTools::class);
                app()->forgetInstance(Web::class);
                UseModels::missedWeb();
            }
        });
    }

    public function failed(?Throwable $exception): void
    {
        $locale = app()->getLocale();
        app()->setLocale($this->locale);
        Answer::find($this->token, $this->owner)?->update(['status' => Answer::DONE, 'text' => match (true) {
            Refusal::find($exception, InvalidApiKeyException::class) !== null => __('The AI is not connected: its key is missing or was refused.'),
            Refusal::find($exception, InsufficientCreditsException::class) !== null => __('The AI account has no credit left.'),
            // After a yes the action may already have run.
            $this->approved !== true && Refusal::find($exception, AnswerCutShort::class) === null && Refusal::find($exception, RateLimitedException::class, ProviderOverloadedException::class) !== null => ($seconds = Refusal::retryAfter($exception)) !== null
                ? __('The AI service has reached its limit. You can ask again :time.', ['time' => now()->addSeconds($seconds)->diffForHumans()])
                : __('The AI service has no room right now. Wait a minute and ask again.'),
            default => __('Something went wrong and I could not finish. Check what was saved before asking again.'),
        }]);
        app()->setLocale($locale);
    }

    private function ask(Answer $answer): void
    {
        $memory = AiEngine::memory($this->owner, (string) $answer->get('conversation'));
        $agent = app(AssistantPlugin::get()->getAgent())->continueOrStart(Cache::get($memory), as: $this->user);

        $skill = $this->approved === null ? Suggestions::on(PageSession::find($this->token)?->page())->skill($this->message) : null;

        $response = $agent->prompt(
            match ($this->approved) {
                null => Attachments::prompt($this->message.($skill === null ? '' : "\n\n(First load the skill “{$skill}”, then follow it.)"), $this->files),
                true => Decision::approveAll(),
                false => Decision::rejectAll('The user said no. Do not try again unless asked.'),
            },
            $this->approved === null ? Attachments::visible($this->files) : [],
            // A yes goes to the provider that asked: another one cannot go on from there.
            $this->approved === null ? null : $this->asked($agent->provider(), $answer->get('provider')),
        );

        $response->conversationId === null || Cache::put($memory, $response->conversationId, now()->addDays(30));
        $approvals = $response->pendingApprovals->map->toArray()->values()->all();

        $answer->update([
            'status' => $approvals === [] ? Answer::DONE : Answer::ASKING,
            'text' => trim($response->text) ?: ($approvals === [] ? __('Done.') : null),
            'approvals' => $approvals,
            'provider' => $response->meta->provider === null ? null : [$response->meta->provider => $response->meta->model],
            ...$this->about($answer, $response),
        ]);
    }

    /**
     * @param  array<array-key, mixed>|string|null  $providers
     * @param  array<string, ?string>|null  $asked
     * @return array<string, ?string>|null
     */
    private function asked(array|string|null $providers, ?array $asked): ?array
    {
        $name = (string) array_key_first($asked ?? []);

        // A key of its own that was changed since: what is set now answers.
        return str_starts_with($name, 'ondemand_') && ! (is_array($providers) && array_key_exists($name, $providers)) ? null : $asked;
    }

    /**
     * What is shown under the answer. After a yes the tokens of the question count too.
     *
     * @return array{model: ?string, missed_web: bool, tokens: int, sources: list<array<string, mixed>>}
     */
    private function about(Answer $answer, AgentResponse $response): array
    {
        $web = app()->bound(Web::class) ? app(Web::class) : null;

        return [
            'model' => AssistantPlugin::get()->findModel((string) $response->meta->provider)?->getLabel() ?? $response->meta->model,
            'missed_web' => UseModels::missedWeb() || $web?->failed(),
            'tokens' => (int) $answer->get('tokens') + $response->usage->totalTokens(),
            // Each step has its own: it may search, then use a tool, then answer.
            'sources' => $response->steps->flatMap(fn (Step $step): array => $step->meta->citations->all())
                ->concat($response->meta->citations)->whereInstanceOf(UrlCitation::class)
                ->map(fn (UrlCitation $citation): array => ['url' => $citation->url, 'title' => $citation->title])
                // Found before a yes, then after it.
                ->concat($answer->get('sources') ?? [])->concat($web?->sources() ?? [])->unique('url')->values()->all(),
        ];
    }

    /** A queue worker knows nobody: sign the user in for this answer only, and check again that they may be here. */
    private function asUser(callable $work): void
    {
        $panel = Filament::getPanel($this->panel);
        $guard = $panel->auth();
        $before = [
            'panel' => Filament::getCurrentPanel(), 'tenant' => Filament::getTenant(), 'locale' => app()->getLocale(),
            'guard' => Auth::getDefaultDriver(), 'user' => $guard->hasUser() ? $guard->user() : null,
        ];

        try {
            Filament::setCurrentPanel($panel);
            Auth::shouldUse($panel->getAuthGuard());
            $guard->setUser($this->user);
            app()->setLocale($this->locale);
            $this->enter($panel);
            $work();
        } finally {
            $before['user'] === null ? $guard->forgetUser() : $guard->setUser($before['user']);
            Auth::shouldUse($before['guard']);
            Filament::setTenant($before['tenant'], isQuiet: true);
            Filament::setCurrentPanel($before['panel']);
            app()->setLocale($before['locale']);
        }
    }

    private function enter(Panel $panel): void
    {
        abort_if($this->user instanceof FilamentUser && ! $this->user->canAccessPanel($panel), 403);

        if (! $panel->hasTenancy()) {
            return;
        }

        abort_unless($this->tenant !== null && $this->user instanceof HasTenants && $this->user->canAccessTenant($this->tenant), 403);
        Filament::setTenant($this->tenant);
        // Filament limits the queries to the tenant when a panel boots, which only a web request does.
        $panel->bootTenancy();
    }
}
