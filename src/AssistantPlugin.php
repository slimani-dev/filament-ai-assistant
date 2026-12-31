<?php

namespace Slimani\AiAssistant;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Concerns\EvaluatesClosures;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Skills\Skill;
use Livewire\Component;
use Slimani\AiAssistant\Ai\PanelAgent;
use Slimani\AiAssistant\Engines\AiEngine;
use Slimani\AiAssistant\Engines\Engine;
use Slimani\AiAssistant\Support\OpenPage;

class AssistantPlugin implements Plugin
{
    use EvaluatesClosures;

    /** @var class-string<Engine> */
    protected string $engine = AiEngine::class;

    /** @var class-string<PanelAgent> */
    protected string $agent = PanelAgent::class;

    /** @var Lab|array<array-key, mixed>|string|Closure|null */
    protected Lab|array|string|Closure|null $provider = null;

    protected string|Closure|null $model = null;

    protected string|Closure|null $instructions = null;

    /** @var list<array<int, object|class-string>|Closure> */
    protected array $tools = [];

    protected ?Closure $suggestions = null;

    protected string|Closure|null $label = null;

    /** @var list<string|Skill|array<int, string|Skill>|Closure> */
    protected array $skills = [];

    protected int $rateLimit = 20;

    protected bool|Closure $visible = true;

    /** @var class-string<Component>|null */
    protected ?string $settings = null;

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static */
        return Filament::getCurrentOrDefaultPanel()->getPlugin('filament-ai-assistant');
    }

    public function getId(): string
    {
        return 'filament-ai-assistant';
    }

    /** @param  class-string<Engine>  $engine  the AI that answers: what understands the messages; the tools and the chat stay the same */
    public function engine(string $engine): static
    {
        $this->engine = $engine;

        return $this;
    }

    public function getEngine(): Engine
    {
        return app($this->engine);
    }

    /** @param  class-string<PanelAgent>  $agent  to change what has no setting here */
    public function agent(string $agent): static
    {
        $this->agent = $agent;

        return $this;
    }

    /** @return class-string<PanelAgent> */
    public function getAgent(): string
    {
        return $this->agent;
    }

    /**
     * A provider of config/ai.php, by default the one set there. Several are tried in order: ['gemini' => 'a-model', 'openai' => null].
     *
     * @param  Lab|array<array-key, mixed>|string|Closure|null  $provider
     */
    public function provider(Lab|array|string|Closure|null $provider, string|Closure|null $model = null): static
    {
        $this->provider = $provider;
        $this->model = $model;

        return $this;
    }

    /** @return array<array-key, mixed>|string|null */
    public function getProvider(): array|string|null
    {
        $provider = $this->evaluate($this->provider);

        return $provider instanceof Lab ? $provider->value : $provider;
    }

    public function getModel(): ?string
    {
        return $this->evaluate($this->model);
    }

    /** What your application is and how the assistant should work in it, added to the general instructions. */
    public function instructions(string|Closure|null $instructions): static
    {
        $this->instructions = $instructions;

        return $this;
    }

    public function getInstructions(): ?string
    {
        return $this->evaluate($this->instructions);
    }

    /**
     * Your own tools: classes or objects of laravel/ai or laravel/mcp. A closure is asked for every answer, with the user signed in.
     *
     * @param  array<int, object|class-string>|Closure  $tools
     */
    public function tools(array|Closure $tools): static
    {
        $this->tools[] = $tools;

        return $this;
    }

    /** @return list<object> */
    public function getTools(): array
    {
        return collect($this->tools)->flatMap(fn (array|Closure $tools): array => [...$this->evaluate($tools)])
            ->map(fn (object|string $tool): object => is_string($tool) ? app($tool) : $tool)->values()->all();
    }

    /**
     * The cards of an empty chat and the buttons above the text box. A prompt is what is sent instead of the title.
     *
     * @param  Closure(?OpenPage $page, list<array{icon: string, title: string, hint: string}> $defaults): ?array<int, array{icon: string, title: string, hint: string, prompt?: string}>  $suggestions  null for the ones that come with the plugin
     */
    public function suggestions(Closure $suggestions): static
    {
        $this->suggestions = $suggestions;

        return $this;
    }

    /**
     * @param  list<array{icon: string, title: string, hint: string}>  $defaults
     * @return array<int, array{icon: string, title: string, hint: string, prompt?: string}>|null
     */
    public function getSuggestions(?OpenPage $page, array $defaults = []): ?array
    {
        return $this->suggestions === null ? null : ($this->suggestions)($page, $defaults);
    }

    /**
     * Instructions the model reads only when it needs them: a directory with a SKILL.md in each of its folders, or
     * Skill objects of laravel/ai. Give a closure to choose for the signed-in user. Can be called several times.
     *
     * @param  string|Skill|array<int, string|Skill>|Closure(): array<int, string|Skill>  $skills
     */
    public function skills(string|Skill|array|Closure $skills): static
    {
        $this->skills[] = $skills;

        return $this;
    }

    /** @return list<string|Skill> */
    public function getSkills(): array
    {
        return collect($this->skills)->flatMap(fn (string|Skill|array|Closure $skills): array => match (true) {
            $skills instanceof Closure => [...$this->evaluate($skills)],
            is_array($skills) => $skills,
            default => [$skills],
        })->values()->all();
    }

    /** The words on the button in the top bar. Give a closure to translate them. */
    public function label(string|Closure|null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->evaluate($this->label) ?? __('Assistant');
    }

    /** Messages of one user in a minute. */
    public function rateLimit(int $perMinute): static
    {
        $this->rateLimit = $perMinute;

        return $this;
    }

    public function getRateLimit(): int
    {
        return $this->rateLimit;
    }

    /** @param  class-string<Component>  $component  opened by the gear at the top of the chat */
    public function settings(string $component): static
    {
        $this->settings = $component;

        return $this;
    }

    public function getSettings(): ?string
    {
        return $this->settings;
    }

    public function visible(bool|Closure $condition = true): static
    {
        $this->visible = $condition;

        return $this;
    }

    public function isVisible(): bool
    {
        return Filament::auth()->check() && (bool) $this->evaluate($this->visible);
    }

    public function register(Panel $panel): void
    {
        $panel->renderHook(
            PanelsRenderHook::GLOBAL_SEARCH_AFTER,
            fn (): string => $this->part('button', fn (): array => ['label' => $this->getLabel()]),
        );

        $panel->renderHook(
            PanelsRenderHook::HEAD_END,
            fn (): string => $this->part('early'),
        );

        $panel->renderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => $this->isVisible()
                // Another tenant is another chat, on a page of its own.
                ? Blade::render('@persist($name) @livewire(\'filament-ai-assistant-panel\') @endpersist', ['name' => implode('-', array_filter(['filament-ai-assistant', Filament::getTenant()?->getKey()]))])
                : '',
        );
    }

    public function boot(Panel $panel): void {}

    /** @param  ?Closure(): array<string, mixed>  $data  only asked for when there is somebody to show it to */
    private function part(string $name, ?Closure $data = null): string
    {
        return $this->isVisible() ? view("filament-ai-assistant::{$name}", $data === null ? [] : $data())->render() : '';
    }
}
