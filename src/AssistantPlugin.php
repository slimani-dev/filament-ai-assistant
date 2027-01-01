<?php

namespace Slimani\AiAssistant;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Concerns\EvaluatesClosures;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Providers\Tools\WebFetch;
use Laravel\Ai\Providers\Tools\WebSearch;
use Laravel\Ai\Skills\Skill;
use Livewire\Component;
use Slimani\AiAssistant\Ai\PanelAgent;
use Slimani\AiAssistant\Ai\Tools\ReadWebPage;
use Slimani\AiAssistant\Ai\Tools\SearchWeb;
use Slimani\AiAssistant\Chats\Chats;
use Slimani\AiAssistant\Engines\AiEngine;
use Slimani\AiAssistant\Engines\Engine;
use Slimani\AiAssistant\Support\OpenPage;
use Slimani\AiAssistant\Support\Settings;
use Slimani\AiAssistant\Support\Web;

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

    /** @var array<int, AiModel>|Closure|null */
    protected array|Closure|null $models = null;

    /** @var array<string, AiModel> the ones of this answer, by their name in laravel/ai */
    protected array $registered = [];

    protected bool|Closure $webSearch = false;

    /** @var array{max: ?int, allow: list<string>, city: ?string, region: ?string, country: ?string, fetch: bool} */
    protected array $webOptions = ['max' => 5, 'allow' => [], 'city' => null, 'region' => null, 'country' => null, 'fetch' => false];

    protected bool $tavily = false;

    protected string|Closure|null $tavilyKey = null;

    protected bool|Closure $telegram = false;

    /** @var list<class-string<SettingsTab>> */
    protected array $settingsTabs = [];

    /** @var array<string, array{label: string, models: Closure}> */
    protected array $engineProviders = [];

    protected bool|Closure $showModel = false;

    protected bool|Closure $showUsage = false;

    protected bool|Closure $showLimits = false;

    protected string|bool|Closure $disclaimer = true;

    protected string|Closure|null $instructions = null;

    /** @var list<array<int, object|class-string>|Closure> */
    protected array $tools = [];

    protected ?Closure $suggestions = null;

    protected string|Closure|null $label = null;

    /** @var list<string|Skill|array<int, string|Skill>|Closure> */
    protected array $skills = [];

    protected int $rateLimit = 20;

    protected ?int $dailyLimit = null;

    protected bool|Closure $visible = true;

    /** @var class-string<Component>|bool|Closure */
    protected string|bool|Closure $settings = false;

    /** @var bool|array<array-key, SettingsPart|string|bool|Closure>|Closure */
    protected bool|array|Closure $personalSettings = false;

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
        $models = $this->getModels();

        if ($models !== null) {
            return $this->registerModels($models);
        }

        $provider = $this->evaluate($this->provider);

        return $provider instanceof Lab ? $provider->value : $provider;
    }

    public function getModel(): ?string
    {
        return $this->evaluate($this->model);
    }

    /**
     * The models that can answer, the first one first. The next takes over when one is at its limit, down or refused.
     * A closure is asked for every answer, with the user signed in. Used instead of provider().
     *
     * @param  array<int, AiModel>|Closure(): array<int, AiModel>  $models
     */
    public function models(array|Closure|null $models): static
    {
        $this->models = $models;

        return $this;
    }

    /** @return list<AiModel>|null the user's own, then those of the settings, then yours; null when there is only provider() */
    public function getModels(): ?array
    {
        $chosen = array_values(array_filter([...Settings::models($this->personalSettings()), ...Settings::models($this->sharedSettings())], fn (AiModel $model): bool => $model->hasKey()));
        $models = $this->models === null ? null : array_values(array_filter([...$this->evaluate($this->models)], fn (AiModel $model): bool => $model->isUsable()));

        if ($chosen === []) {
            return $models;
        }

        $models ??= array_values(collect(Provider::formatProviderAndModelList($this->evaluate($this->provider) ?? config('ai.default'), $this->getModel()))
            ->map(fn (?string $model, string $provider): AiModel => AiModel::make($provider, $model))->all());

        return [...$chosen, ...array_values(array_filter($models, fn (AiModel $model): bool => $model->hasKey()))];
    }

    /** @return array<string, mixed> */
    protected function sharedSettings(): array
    {
        return $this->settings === false || is_string($this->settings) ? [] : app(Settings::class)->shared();
    }

    /** @return array<string, mixed> */
    protected function personalSettings(): array
    {
        $parts = $this->getPersonalSettings();

        return $parts === [] ? [] : array_intersect_key(app(Settings::class)->personal(), array_flip(array_map(fn (SettingsPart $part): string => $part->key(), $parts)));
    }

    public function findModel(string $name): ?AiModel
    {
        return $this->registered[$name] ?? null;
    }

    /**
     * @param  list<AiModel>  $models
     * @return array<string, ?string>
     */
    protected function registerModels(array $models): array
    {
        $this->registered = [];

        foreach ($models as $model) {
            $this->registered[$model->register()] ??= $model;
        }

        // Those that just refused wait behind the others.
        return collect($this->registered)->map(fn (AiModel $model): ?string => $model->model)
            ->sortBy(fn (?string $model, string $name): int => (int) AiModel::isResting($name))->all();
    }

    /**
     * Lets the model search the web, with the search of its provider. Providers without one answer without it.
     *
     * @param  ?int  $max  searches in one call to the model
     * @param  list<string>  $allow  only these sites; providers that cannot limit it then do not search
     * @param  bool  $fetch  also open a page by its address (Anthropic, Gemini, OpenRouter)
     */
    public function webSearch(bool|Closure $condition = true, ?int $max = 5, array $allow = [], ?string $city = null, ?string $region = null, ?string $country = null, bool $fetch = false): static
    {
        $this->webSearch = $condition;
        $this->webOptions = compact('max', 'allow', 'city', 'region', 'country', 'fetch');

        return $this;
    }

    /**
     * Searches with Tavily instead of the provider, so every model can: also those without a search, or on a plan
     * without one. Turned on by webSearch(), whose limits apply. A key set in the settings of the chat comes first.
     *
     * @param  string|Closure|null  $key  without one Tavily takes a few requests, enough to try it
     */
    public function tavily(string|Closure|null $key = null): static
    {
        $this->tavily = true;
        $this->tavilyKey = $key;

        return $this;
    }

    public function usesTavily(): bool
    {
        return $this->tavily;
    }

    /** One for each answer; null when the provider searches, or nobody. */
    public function getWeb(string $message = ''): ?Web
    {
        if (! $this->tavily || ! $this->evaluate($this->webSearch)) {
            return null;
        }

        ['max' => $max, 'allow' => $allow, 'country' => $country, 'fetch' => $fetch] = $this->webOptions;

        return new Web(($this->personalSettings()['tavily_key'] ?? null) ?: ($this->sharedSettings()['tavily_key'] ?? null) ?: $this->evaluate($this->tavilyKey), $max, $allow, $country, $message, $fetch);
    }

    /** @return list<object> */
    public function getWebTools(): array
    {
        if (! $this->evaluate($this->webSearch)) {
            return [];
        }

        if ($this->tavily) {
            $web = app()->bound(Web::class) ? app(Web::class) : $this->getWeb();

            return $web === null ? [] : [new SearchWeb($web), new ReadWebPage($web)];
        }

        ['max' => $max, 'allow' => $allow, 'city' => $city, 'region' => $region, 'country' => $country, 'fetch' => $fetch] = $this->webOptions;

        return [(new WebSearch($max, $allow))->location($city, $region, $country), ...$fetch ? [new WebFetch($max, $allow)] : []];
    }

    /** Under each answer, the model that wrote it. */
    public function showModel(bool|Closure $condition = true): static
    {
        $this->showModel = $condition;

        return $this;
    }

    public function showsModel(): bool
    {
        return (bool) $this->evaluate($this->showModel);
    }

    /** Under each answer, the tokens it took. */
    public function showUsage(bool|Closure $condition = true): static
    {
        $this->showUsage = $condition;

        return $this;
    }

    public function showsUsage(): bool
    {
        return (bool) $this->evaluate($this->showUsage);
    }

    /** Under the text box, the messages left and when they come back. */
    public function showLimits(bool|Closure $condition = true): static
    {
        $this->showLimits = $condition;

        return $this;
    }

    public function showsLimits(): bool
    {
        return (bool) $this->evaluate($this->showLimits);
    }

    /** The line under the text box. Your own words, or false for none. */
    public function disclaimer(string|bool|Closure $disclaimer): static
    {
        $this->disclaimer = $disclaimer;

        return $this;
    }

    public function getDisclaimer(): ?string
    {
        $disclaimer = $this->evaluate($this->disclaimer);

        return match (true) {
            $disclaimer === true => __('AI can make mistakes. Check what matters.'),
            blank($disclaimer) => null,
            default => $disclaimer,
        };
    }

    /** What your application is and how the assistant should work in it, added to the general instructions. */
    public function instructions(string|Closure|null $instructions): static
    {
        $this->instructions = $instructions;

        return $this;
    }

    public function getInstructions(): ?string
    {
        return implode("\n\n", array_filter([
            $this->evaluate($this->instructions),
            filled($shared = $this->sharedSettings()['instructions'] ?? null) ? "Standing instructions for everyone:\n{$shared}" : null,
            filled($own = $this->personalSettings()['instructions'] ?? null) ? "Standing instructions of this user, for their answers:\n{$own}" : null,
        ])) ?: null;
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
            ->map(fn (object|string $tool): object => is_string($tool) ? app($tool) : $tool)
            ->concat(Settings::tools($this->sharedSettings()))->concat(Settings::tools($this->personalSettings(), public: true))
            ->values()->all();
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
        })->concat(collect([...Settings::skills($this->personalSettings()), ...Settings::skills($this->sharedSettings())])->unique(fn (Skill $skill): string => Str::slug($skill->name)))->values()->all();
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

    /** Messages of one user in a minute, and in 24 hours. */
    public function rateLimit(int $perMinute, ?int $perDay = null): static
    {
        $this->rateLimit = $perMinute;
        $this->dailyLimit = $perDay;

        return $this;
    }

    public function getRateLimit(): int
    {
        return $this->rateLimit;
    }

    public function getDailyLimit(): ?int
    {
        return $this->dailyLimit;
    }

    /**
     * The gear at the top of the chat: models with their keys, MCP servers, skills and instructions.
     *
     * @param  class-string<Component>|bool|Closure  $settings  who sets them for everyone, or a Livewire component of your own
     * @param  bool|array<array-key, SettingsPart|string|bool|Closure>|Closure  $personal  what users may have of their own, for them only:
     *                                                                                     true for all but MCP servers, or a list such as ['models', 'web', 'skills' => fn (): bool => …]
     */
    public function settings(string|bool|Closure $settings = true, bool|array|Closure $personal = false): static
    {
        $this->settings = $settings;
        $this->personalSettings = $personal;

        return $this;
    }

    /**
     * Lets users talk to the assistant from Telegram, each with an account they connect and with their own permissions.
     * Whoever manages settings() gives it a bot there.
     *
     * @param  bool|Closure  $condition  who may
     */
    public function telegram(bool|Closure $condition = true): static
    {
        $this->telegram = $condition;

        return $this;
    }

    /** With the engine of the plugin: another engine has its own ways. */
    public function usesTelegram(): bool
    {
        return $this->telegram !== false && $this->settings !== false && ! is_string($this->settings) && $this->getEngine() instanceof AiEngine;
    }

    /** The signed in user may. */
    public function allowsTelegram(): bool
    {
        return $this->usesTelegram() && $this->isVisible() && $this->evaluate($this->telegram) === true;
    }

    /** There is a bot to talk to, or the user may bring one. */
    public function offersTelegram(): bool
    {
        return $this->allowsTelegram() && ($this->allowsPersonal(SettingsPart::Telegram) || Chats::bot() !== null);
    }

    public function managesSettings(): bool
    {
        return ! is_string($this->settings) && $this->evaluate($this->settings) === true;
    }

    public function hasPersonalSettings(): bool
    {
        return $this->getPersonalSettings() !== [];
    }

    /**
     * Tabs of your own in the settings of the chat.
     *
     * @param  list<class-string<SettingsTab>>  $tabs
     */
    public function settingsTabs(array $tabs): static
    {
        $this->settingsTabs = $tabs;

        return $this;
    }

    /** @return array<string, SettingsTab> */
    public function getSettingsTabs(): array
    {
        return collect($this->settingsTabs)->map(fn (string $tab): SettingsTab => app($tab))->filter(fn (SettingsTab $tab): bool => $tab->isVisible())
            ->keyBy(fn (SettingsTab $tab): string => $tab->name())->all();
    }

    /**
     * Something only your own engine() can answer with, offered among the models in the settings. Without a key.
     * Your engine finds it in app(Settings::class)->shared()['models'].
     *
     * @param  Closure(): list<string>  $models  the names to choose from
     */
    public function engineProvider(string $name, string $label, Closure $models): static
    {
        $this->engineProviders[$name] = ['label' => $label, 'models' => $models];

        return $this;
    }

    /** @return array<string, array{label: string, models: Closure}> */
    public function getEngineProviders(): array
    {
        return $this->engineProviders;
    }

    /** @return list<SettingsPart> what the signed in user may have of their own */
    public function getPersonalSettings(): array
    {
        $chosen = is_string($this->settings) ? false : $this->evaluate($this->personalSettings);

        if (! is_array($chosen)) {
            // MCP servers make your server call addresses users give: only when you name it.
            return $chosen === true ? array_values(array_filter(SettingsPart::cases(), fn (SettingsPart $part): bool => $part !== SettingsPart::Mcp)) : [];
        }

        $parts = [];

        foreach ($chosen as $name => $part) {
            [$part, $allowed] = is_int($name) ? [$part, true] : [$name, $this->evaluate($part) === true];
            $allowed && $parts[] = $part instanceof SettingsPart ? $part : SettingsPart::from($part);
        }

        return $parts;
    }

    public function allowsPersonal(SettingsPart $part): bool
    {
        return in_array($part, $this->getPersonalSettings(), true);
    }

    public function getSettings(): ?string
    {
        return match (true) {
            is_string($this->settings) => $this->settings,
            $this->managesSettings() || $this->hasPersonalSettings() || $this->offersTelegram() => 'filament-ai-assistant-setup',
            default => null,
        };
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
