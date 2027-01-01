<?php

namespace Slimani\AiAssistant\Livewire;

use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Chats\Chats;
use Slimani\AiAssistant\Chats\Telegram;
use Slimani\AiAssistant\Models\AssistantChat;
use Slimani\AiAssistant\Models\AssistantSettings;
use Slimani\AiAssistant\SettingsPart;
use Slimani\AiAssistant\SettingsTab;
use Slimani\AiAssistant\Support\Settings;
use Slimani\AiAssistant\Support\Web;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * The settings inside the chat: for everyone, and of each user. Keys go in and never come back out.
 *
 * @property-read Schema $form
 */
class AssistantSetup extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions, InteractsWithSchemas;

    private const string MODEL_NAME = 'regex:~^[A-Za-z0-9][A-Za-z0-9._:/@-]*$~';

    /** @var array<string, mixed> */
    public array $data = [];

    /** Connects the Telegram account of whoever opens it, once. */
    #[Locked]
    public ?string $invitation = null;

    public function boot(): void
    {
        abort_unless(AssistantPlugin::get()->isVisible() && ($this->manages() || $this->personal() || AssistantPlugin::get()->offersTelegram()), 403);
    }

    public function mount(): void
    {
        $this->load();
    }

    public function placeholder(): string
    {
        return '<div class="sla-setup"></div>';
    }

    private function manages(): bool
    {
        return AssistantPlugin::get()->managesSettings();
    }

    /** They may have something of their own, or this. */
    private function personal(?SettingsPart $part = null): bool
    {
        return $part === null ? AssistantPlugin::get()->hasPersonalSettings() : AssistantPlugin::get()->allowsPersonal($part);
    }

    /** @return array<string, SettingsTab> */
    private function tabs(): array
    {
        return $this->manages() ? AssistantPlugin::get()->getSettingsTabs() : [];
    }

    private function load(): void
    {
        $settings = app(Settings::class);
        $shared = $this->manages() ? $settings->shared() : [];
        $mine = $this->personal() ? $settings->personal() : [];
        $models = fn (array $rows): array => array_map(fn (array $row): array => [...Arr::only($row, ['id', 'provider', 'model', 'url']), 'key' => null, 'has_key' => filled($row['key'] ?? null)], $rows);

        $servers = fn (array $rows): array => array_map(fn (array $server): array => [...Arr::only($server, ['id', 'name', 'url', 'ask', 'enabled']), 'token' => null, 'has_token' => filled($server['token']), 'tools' => array_column($server['tools'], 'name')], $rows);
        $telegram = fn (array $settings): array => ['on' => $settings['telegram']['on'] ?? false, 'token' => null, 'has_token' => filled($settings['telegram']['token'] ?? null)];

        $this->form->fill([
            'shared' => [
                'telegram' => $telegram($shared),
                'models' => $models($shared['models'] ?? []),
                'servers' => $servers($shared['servers'] ?? []),
                'skills' => $shared['skills'] ?? [],
                'tavily_key' => null, 'has_tavily' => filled($shared['tavily_key'] ?? null),
                'instructions' => $shared['instructions'] ?? null,
            ],
            'tabs' => array_map(fn (SettingsTab $tab): array => $tab->fill(), $this->tabs()),
            'mine' => [
                'models' => $models($mine['models'] ?? []), 'instructions' => $mine['instructions'] ?? null, 'skills' => $mine['skills'] ?? [], 'servers' => $servers($mine['servers'] ?? []),
                'tavily_key' => null, 'has_tavily' => filled($mine['tavily_key'] ?? null), 'telegram' => $telegram($mine),
            ],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $manages = fn (): bool => $this->manages();
        $own = fn (SettingsPart $part): bool => $this->personal($part) && match ($part) {
            SettingsPart::Web => AssistantPlugin::get()->usesTavily(),
            SettingsPart::Mcp => Settings::supportsServers(),
            default => true,
        };

        return $schema->statePath('data')->components([
            Tabs::make()->contained(false)->tabs([
                Tab::make(__('Model'))->visible($manages)->schema([
                    $this->modelsField('shared')->helperText(__('The first one answers. The next takes over when it is at its limit or down, then the ones of the application.')),
                ]),
                Tab::make(__('Web'))->visible(fn (): bool => $this->manages() && AssistantPlugin::get()->usesTavily())->schema([
                    ...$this->tavilyFields('shared', __('For searching the web. tavily.com gives one for free; without it only a few searches work. What is searched is sent to Tavily.')),
                ]),
                Tab::make('MCP')->visible(fn (): bool => $this->manages() && Settings::supportsServers())->schema([$this->serversField('shared')]),
                Tab::make(__('Skills'))->visible($manages)->schema([$this->skillsField('shared')]),
                Tab::make(__('Instructions'))->visible($manages)->schema([
                    $this->instructionsField('shared')->helperText(__('Added to every message of everyone.')),
                ]),
                Tab::make(__('Mine'))->visible(fn (): bool => $own(SettingsPart::Models) || $own(SettingsPart::Instructions) || $own(SettingsPart::Skills) || $own(SettingsPart::Web) || $own(SettingsPart::Mcp))->schema([
                    $this->modelsField('mine')->helperText(__('Your own keys, used first and only for you.'))->visible(fn (): bool => $own(SettingsPart::Models)),
                    $this->instructionsField('mine')->helperText(__('Added to your messages only.'))->visible(fn (): bool => $own(SettingsPart::Instructions)),
                    $this->skillsField('mine')->helperText(__('For you only, beside those for everyone.'))->visible(fn (): bool => $own(SettingsPart::Skills)),
                    Group::make($this->tavilyFields('mine', __('Used for your searches instead of the one for everyone.')))->visible(fn (): bool => $own(SettingsPart::Web)),
                    $this->serversField('mine')->visible(fn (): bool => $own(SettingsPart::Mcp)),
                ]),
                Tab::make('Telegram')->visible(fn (): bool => AssistantPlugin::get()->usesTelegram() && ($this->manages() || AssistantPlugin::get()->offersTelegram()))->schema($this->telegramFields()),
                ...array_values(Arr::map($this->tabs(), fn (SettingsTab $tab, string $name): Tab => Tab::make($tab->label())->schema([Group::make($tab->fields())->statePath("tabs.{$name}")]))),
            ]),
        ]);
    }

    /** @return array<int, mixed> */
    private function tavilyFields(string $for, string $help): array
    {
        return [
            Hidden::make("{$for}.has_tavily"),
            TextInput::make("{$for}.tavily_key")->label(__('Tavily key'))->password()->autocomplete('new-password')->maxLength(200)
                ->placeholder(fn (Get $get): ?string => $get("{$for}.has_tavily") ? __('Saved. Type here to replace it') : null)
                ->helperText($help)
                ->hintAction(Action::make('removeKey')->label(__('Remove'))->color('danger')->visible(fn (Get $get): bool => (bool) $get("{$for}.has_tavily"))
                    ->action(fn (Set $set) => $set("{$for}.has_tavily", false))),
        ];
    }

    /**
     * @param  array<string, mixed>  $typed
     * @param  array<string, mixed>  $saved
     */
    private function tavilyKey(string $for, array $typed, array $saved): ?string
    {
        $key = trim((string) ($typed['tavily_key'] ?? ''));

        if ($key !== '' && ! Web::accepts($key)) {
            throw ValidationException::withMessages(["data.{$for}.tavily_key" => __(':provider did not accept this key.', ['provider' => 'Tavily'])]);
        }

        // The tab may not be there: then nothing was removed.
        return $key ?: (($typed['has_tavily'] ?? true) ? ($saved['tavily_key'] ?? null) : null);
    }

    /** @return array<int, mixed> */
    private function telegramFields(): array
    {
        $plugin = AssistantPlugin::get();
        $bot = fn (string $for): array => [
            Hidden::make("{$for}.telegram.has_token"),
            Toggle::make("{$for}.telegram.on")->label(__('On'))->live(),
            TextInput::make("{$for}.telegram.token")->label(__('Token of the bot'))->password()->autocomplete('new-password')->maxLength(200)->regex('/^\d+:[\w-]{20,}$/')
                ->visible(fn (Get $get): bool => (bool) $get("{$for}.telegram.on"))
                ->required(fn (Get $get): bool => $get("{$for}.telegram.on") && ! $get("{$for}.telegram.has_token"))
                ->placeholder(fn (Get $get): ?string => $get("{$for}.telegram.has_token") ? __('Saved. Type here to replace it') : null)
                ->helperText(__('@BotFather gives it. One bot works for one site only. Kept encrypted and never shown again.')),
        ];

        return [
            Section::make(__('My account'))->compact()->visible(fn (): bool => $plugin->allowsTelegram() && Chats::bot() !== null)
                ->description(fn (): string => ($chat = $this->chat()) === null
                    ? __('Talk to the assistant from Telegram, with text, voice notes, pictures and files. It can do there what you may do here.')
                    : __('Connected to :name. What you ask and the answers pass through Telegram.', ['name' => $chat->name]))
                ->schema([Actions::make([
                    Action::make('connectTelegram')->label(__('Connect my Telegram'))->visible(fn (): bool => $this->invitation === null && $this->chat() === null)
                        ->action(function (): void {
                            abort_unless(AssistantPlugin::get()->allowsTelegram() && ($bot = Chats::bot()) !== null, 403);
                            $this->invitation = Chats::invitation($bot);
                        }),
                    Action::make('openTelegram')->label(__('Open Telegram and press Start'))->visible(fn (): bool => $this->invitation !== null && $this->chat() === null)
                        ->url(fn (): ?string => $this->invitation, shouldOpenInNewTab: true)->tooltip(__('Works once, for 10 minutes. Do not share it.')),
                    Action::make('disconnectTelegram')->label(__('Disconnect'))->color('danger')->requiresConfirmation()->visible(fn (): bool => $this->chat() !== null)
                        ->action(function (): void {
                            $this->chat()?->delete();
                            $this->invitation = null;
                        }),
                ])]),
            Section::make(__('Bot for everyone'))->compact()->visible(fn (): bool => $this->manages())
                ->description(fn (): string => $this->telegramProblem() ?? __('Everyone who may use the assistant connects their own account to it.'))->schema($bot('shared')),
            Section::make(__('My own bot'))->compact()->collapsed(fn (): bool => ! ($this->data['mine']['telegram']['on'] ?? false))->visible(fn (): bool => $this->personal(SettingsPart::Telegram) && $plugin->allowsTelegram())
                ->description(__('Only for you, instead of the one for everyone.'))->schema($bot('mine')),
        ];
    }

    private function chat(): ?AssistantChat
    {
        $bot = Chats::bot();

        return $bot === null ? null : Chats::mine($bot);
    }

    /** What is wrong with the bot for everyone, asked once a minute. */
    private function telegramProblem(): ?string
    {
        $settings = app(Settings::class)->sharedRecord();
        $telegram = $settings === null ? null : Chats::telegram($settings);

        return $telegram === null ? null : (Cache::remember("filament-ai-assistant.telegram.{$settings->id}.problem", 60, fn (): string => rescue(fn (): string => (string) $telegram->problem(Chats::webhook($settings)), fn (Throwable $exception): string => $exception->getMessage(), false)) ?: null);
    }

    /**
     * @param  array<string, mixed>  $typed
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    private function telegram(string $for, array $typed, array $saved): array
    {
        $token = trim((string) ($typed['token'] ?? '')) ?: ($saved['token'] ?? null);
        $on = (bool) ($typed['on'] ?? false) && filled($token);

        if ($on && $token !== ($saved['token'] ?? null)) {
            try {
                $username = (new Telegram($token))->username();
            } catch (Throwable $exception) {
                throw ValidationException::withMessages(["data.{$for}.telegram.token" => $exception->getMessage()]);
            }
        }

        return ['on' => $on, 'token' => $token, 'username' => $username ?? $saved['username'] ?? null, 'secret' => $saved['secret'] ?? Str::random(48)];
    }

    /**
     * After saving: the address at Telegram has the number of the record.
     *
     * @param  array<string, mixed>  $before
     */
    private function switchTelegram(?AssistantSettings $settings, array $before): void
    {
        $now = $settings->data['telegram'] ?? [];

        if ($settings === null || ! ($now['on'] ?? false) && ! ($before['on'] ?? false)) {
            return;
        }

        Cache::forget("filament-ai-assistant.telegram.{$settings->id}.problem");
        $address = Chats::webhook($settings);

        if (($before['on'] ?? false) && (! $now['on'] || $before['token'] !== $now['token'])) {
            rescue(fn () => (new Telegram($before['token']))->disconnect($address), report: false);
        }

        if (! $now['on']) {
            return;
        }

        try {
            (new Telegram($now['token']))->connect($address, $now['secret']);
        } catch (Throwable $exception) {
            $settings->update(['data' => [...$settings->data, 'telegram' => [...$now, 'on' => false]]]);
            app()->forgetInstance(Settings::class);
            Notification::make()->danger()->persistent()->title(__('The bot was not connected'))->body(e($exception->getMessage()))->send();
        }
    }

    private function instructionsField(string $for): Textarea
    {
        return Textarea::make("{$for}.instructions")->label(__('Always keep in mind'))->rows(8)->maxLength(4000)->extraInputAttributes(['dir' => 'auto']);
    }

    private function modelsField(string $for): Repeater
    {
        $names = $this->providers($for);
        $own = $for === 'mine';

        return Repeater::make("{$for}.models")->label(__('Models'))->addActionLabel(__('Add a model'))->defaultItems(0)->maxItems(20)->reorderable()->collapsible()
            ->collapsed(fn (): bool => true)
            ->itemLabel(fn (array $state): string => implode(' · ', array_filter([$names[$state['provider'] ?? ''] ?? __('New model'), $state['model'] ?? null])))
            ->schema([
                Hidden::make('id'), Hidden::make('has_key'),
                Select::make('provider')->label(__('Provider'))->options($names)->in(array_keys($names))->native(false)->required()->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('model', null);
                        $set('has_key', false);
                    }),
                TextInput::make('url')->label(__('Address'))->url()->startsWith(['https://', 'http://'])->maxLength(500)->live(onBlur: true)->placeholder('https://…/v1')
                    ->required()->visible(fn (Get $get): bool => $get('provider') === 'openai-compatible'),
                TextInput::make('key')->visible(fn (Get $get): bool => ! $this->isOfEngine($get('provider')))->label(__('API key'))->password()->autocomplete('new-password')->maxLength(500)->live(onBlur: true)
                    ->required(fn (Get $get): bool => ! $get('has_key') && ! $this->sharesKey($for, $get('provider')) && ! $this->keepsKey($for, $get('id'), $get('provider')) && ($own || ! in_array($get('provider'), ['openai-compatible', null], true) && blank(config("ai.providers.{$get('provider')}.key"))))
                    ->placeholder(fn (Get $get): ?string => $get('has_key') ? __('Saved. Type here to replace it') : null)
                    ->helperText(fn (Get $get): string => ! $get('has_key') && blank($get('key')) && $this->sharesKey($for, $get('provider')) ? __('Without one, the key of your other :provider model is used.', ['provider' => $names[$get('provider')]]) : (! $own && ! $get('has_key') && $get('provider') !== 'openai-compatible' && filled(config("ai.providers.{$get('provider')}.key")) ? __('Without one, the key of the application is used.') : __('Kept encrypted and never shown again.'))),
                Select::make('model')->label(__('Model'))->native(false)->searchable()->placeholder(__('The usual one of the provider'))
                    ->required(fn (Get $get): bool => $get('provider') === 'openai-compatible')
                    ->options(fn (Get $get): array => $this->modelNames($for, $get))
                    ->getSearchResultsUsing(fn (string $search, Get $get): array => $this->search($search, $this->modelNames($for, $get)))
                    ->getOptionLabelUsing(fn (?string $value): ?string => $value)
                    ->rule(self::MODEL_NAME),
            ]);
    }

    /** @return array<string, string> an address of their own is only for those who manage the panel: the server would call it */
    private function providers(string $for): array
    {
        $names = array_map(fn (array $provider): string => $provider[0], Settings::PROVIDERS);

        return $for === 'mine' ? $names : [...$names, 'openai-compatible' => __('Other, OpenAI compatible'), ...array_map(fn (array $provider): string => $provider['label'], AssistantPlugin::get()->getEngineProviders())];
    }

    private function serversField(string $for): Repeater
    {
        return Repeater::make("{$for}.servers")->label(__('MCP servers'))->hiddenLabel($for === 'shared')->addActionLabel(__('Add a server'))->defaultItems(0)->maxItems(15)->reorderable(false)->collapsible()
            ->collapsed(fn (): bool => true)
            ->itemLabel(fn (array $state): string => ($state['name'] ?? null) ?: __('New server'))
            ->schema([
                Hidden::make('id'), Hidden::make('has_token'), Hidden::make('tools'),
                TextInput::make('name')->label(__('Name'))->required()->maxLength(40)->distinct()->live(onBlur: true)->placeholder('Notion'),
                TextInput::make('url')->label(__('Address'))->required()->url()->startsWith($for === 'mine' ? ['https://'] : ['https://', 'http://'])->maxLength(500)->placeholder('https://…/mcp')
                    ->helperText(__('Only add servers you trust: they receive what the assistant sends them.')),
                TextInput::make('token')->label(__('Token'))->password()->autocomplete('new-password')->maxLength(4000)
                    ->placeholder(fn (Get $get): string => $get('has_token') ? __('Saved. Type here to replace it') : __('Only if the server asks for one')),
                Toggle::make('ask')->label(__('Ask before it changes something'))->default(true),
                Toggle::make('enabled')->label(__('On'))->default(true)
                    ->helperText(fn (Get $get): ?string => filled($get('tools')) ? trans_choice(':count tool|:count tools', count($get('tools'))).': '.Str::limit(implode(', ', $get('tools')), 160) : null),
            ]);
    }

    private function skillsField(string $for): Repeater
    {
        return Repeater::make("{$for}.skills")->label(__('Skills'))->hiddenLabel($for === 'shared')->addActionLabel(__('Add a skill'))->defaultItems(0)->maxItems(40)->reorderable(false)->collapsible()
            ->collapsed(fn (): bool => true)
            ->itemLabel(fn (array $state): string => ($state['name'] ?? null) ?: __('New skill'))
            ->schema([
                TextInput::make('name')->label(__('Name'))->required()->maxLength(60)->distinct()->live(onBlur: true)->placeholder('answer-a-complaint')
                    ->regex('/^[\pL\pN][\pL\pN _-]*$/u'),
                Textarea::make('description')->label(__('When to use it'))->required()->rows(2)->maxLength(500)->extraInputAttributes(['dir' => 'auto']),
                Textarea::make('instructions')->label(__('What to do'))->required()->rows(8)->maxLength(30000)->live(onBlur: true)->extraInputAttributes(['dir' => 'auto'])
                    ->helperText(__('You can paste a whole SKILL.md here.'))
                    ->afterStateUpdated(fn (Set $set, ?string $state) => $this->readSkillFile($set, (string) $state)),
                Toggle::make('enabled')->label(__('On'))->default(true),
            ]);
    }

    /** Its name and description are at the top of the file. */
    private function readSkillFile(Set $set, string $text): void
    {
        if (preg_match('/\A\s*---\R(.*?)\R---\R?(.*)\z/s', $text, $parts) !== 1) {
            return;
        }

        $top = rescue(fn (): mixed => Yaml::parse($parts[1]), report: false);

        if (is_array($top)) {
            is_scalar($top['name'] ?? null) && $set('name', Str::limit((string) $top['name'], 60, ''));
            is_scalar($top['description'] ?? null) && $set('description', Str::limit((string) $top['description'], 500, ''));
            $set('instructions', trim($parts[2]));
        }
    }

    /**
     * @param  array<string, string>  $models
     * @return array<string, string>
     */
    private function search(string $search, array $models): array
    {
        $found = array_filter($models, fn (string $model): bool => Str::contains($model, $search, ignoreCase: true));

        // A name the list does not have yet can be typed.
        return array_slice([...$found, trim($search) => trim($search)], 0, 60);
    }

    /** @return array<string, string> */
    private function modelNames(string $for, Get $get): array
    {
        $provider = (string) $get('provider');
        $url = $provider === 'openai-compatible' ? (string) $get('url') : null;

        if ($for === 'shared' && $this->isOfEngine($provider)) {
            $models = rescue(fn (): array => AssistantPlugin::get()->getEngineProviders()[$provider]['models'](), [], false);

            return array_combine($models, $models);
        }

        if (! array_key_exists($provider, $this->providers($for)) || ($url !== null && ! Str::isUrl($url, ['http', 'https']))) {
            return [];
        }

        $key = trim((string) $get('key')) ?: $this->savedKey($for, ['id' => $get('id'), 'provider' => $provider, 'url' => $url])
            ?? ($url === null ? trim((string) Settings::keyOf($this->data[$for]['models'] ?? [], $provider)) ?: Settings::keyOf($this->saved($for), $provider) : null);

        if (blank($key) && $url === null && ($for === 'mine' || blank(config("ai.providers.{$provider}.key")))) {
            return [];
        }

        $models = rescue(fn (): array => Settings::modelsOf($provider, $key, $url), [], false);

        return array_combine($models, $models);
    }

    /** Only the engine of the application knows it: it has no key here. */
    private function isOfEngine(?string $provider): bool
    {
        return array_key_exists((string) $provider, AssistantPlugin::get()->getEngineProviders());
    }

    /** Another model of this provider has a key: one is enough. */
    private function sharesKey(string $for, ?string $provider): bool
    {
        return $provider !== 'openai-compatible' && collect($this->data[$for]['models'] ?? [])
            ->contains(fn (array $row): bool => ($row['provider'] ?? null) === $provider && (filled($row['key'] ?? null) || ($row['has_key'] ?? false)));
    }

    /** It was saved beside one that had the key. */
    private function keepsKey(string $for, ?string $id, ?string $provider): bool
    {
        $saved = $this->saved($for);

        return $id !== null && collect($saved)->contains(fn (array $row): bool => $row['id'] === $id && $row['provider'] === $provider) && Settings::keyOf($saved, (string) $provider) !== null;
    }

    /** @return list<array<string, mixed>> */
    private function saved(string $for): array
    {
        $settings = app(Settings::class);

        return ($for === 'mine' ? $settings->personal() : $settings->shared())['models'] ?? [];
    }

    /**
     * Only for the provider and the host it was given for.
     *
     * @param  array<string, mixed>  $row
     */
    private function savedKey(string $for, array $row): ?string
    {
        $old = collect($this->saved($for))->firstWhere('id', $row['id'] ?? null);

        return $old !== null && $old['provider'] === $row['provider'] && self::sameHost($old['url'] ?? null, $row['url'] ?? null) ? $old['key'] : null;
    }

    private static function sameHost(?string $one, ?string $other): bool
    {
        $host = fn (?string $url): array => Arr::only(parse_url((string) $url) ?: [], ['scheme', 'host', 'port']);

        return $host($one) == $host($other);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $settings = app(Settings::class);
        [$sharedBefore, $mineBefore] = [$this->manages() ? $settings->shared() : [], $this->personal() ? $settings->personal() : []];
        $plugin = AssistantPlugin::get();
        $skills = fn (string $for): array => array_values(array_map(fn (array $skill): array => Arr::only($skill, ['name', 'description', 'instructions', 'enabled']), $data[$for]['skills'] ?? []));
        $shared = $this->manages() ? [
            'models' => $this->models('shared', $data['shared']['models'] ?? []),
            // Without laravel/mcp the tab is not there: what was saved stays.
            'servers' => Settings::supportsServers() ? $this->servers('shared', $data['shared']['servers'] ?? []) : ($sharedBefore['servers'] ?? []),
            'skills' => $skills('shared'),
            'telegram' => $plugin->usesTelegram() ? $this->telegram('shared', $data['shared']['telegram'] ?? [], $sharedBefore['telegram'] ?? []) : ($sharedBefore['telegram'] ?? []),
            'tavily_key' => $this->tavilyKey('shared', $data['shared'] ?? [], $sharedBefore),
            'instructions' => trim((string) ($data['shared']['instructions'] ?? '')) ?: null,
        ] : null;
        // A part they may not have now keeps what was saved: it is not used, and is there when they may again.
        $mine = $this->personal() ? [...$mineBefore, ...array_filter([
            'models' => $this->personal(SettingsPart::Models) ? $this->models('mine', $data['mine']['models'] ?? []) : null,
            'instructions' => $this->personal(SettingsPart::Instructions) ? trim((string) ($data['mine']['instructions'] ?? '')) : null,
            'skills' => $this->personal(SettingsPart::Skills) ? $skills('mine') : null,
            'servers' => $this->personal(SettingsPart::Mcp) && Settings::supportsServers() ? $this->servers('mine', $data['mine']['servers'] ?? []) : null,
            'tavily_key' => $this->personal(SettingsPart::Web) && $plugin->usesTavily() ? (string) $this->tavilyKey('mine', $data['mine'] ?? [], $mineBefore) : null,
            'telegram' => $this->personal(SettingsPart::Telegram) && $plugin->allowsTelegram() ? $this->telegram('mine', $data['mine']['telegram'] ?? [], $mineBefore['telegram'] ?? []) : null,
        ], fn (mixed $value): bool => $value !== null)] : null;

        foreach ($this->tabs() as $name => $tab) {
            $tab->save($data['tabs'][$name] ?? []);
        }

        $shared === null || $settings->saveShared($shared);
        $mine === null || $settings->savePersonal($mine);
        $shared === null || $this->switchTelegram($settings->sharedRecord(), $sharedBefore['telegram'] ?? []);
        $mine === null || $this->switchTelegram($settings->personalRecord(), $mineBefore['telegram'] ?? []);
        $this->invitation = null;
        $this->load();
        Notification::make()->success()->title(__('Saved'))->send();
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function models(string $for, array $rows): array
    {
        validator($rows, ['*.provider' => ['required', Rule::in(array_keys($this->providers($for)))]])->validate();
        $models = [];

        foreach ($rows as $index => $row) {
            $typed = $this->isOfEngine($row['provider']) ? '' : trim((string) ($row['key'] ?? ''));
            $url = $row['provider'] === 'openai-compatible' ? rtrim((string) $row['url'], '/') : null;
            $key = $typed ?: $this->savedKey($for, [...$row, 'url' => $url]);

            // One that was just typed: does the provider take it?
            if ($typed !== '') {
                try {
                    Settings::modelsOf($row['provider'], $typed, $url);
                } catch (Throwable) {
                    throw ValidationException::withMessages(["data.{$for}.models.{$index}.key" => __(':provider did not accept this key.', ['provider' => $this->providers($for)[$row['provider']]])]);
                }
            }

            $models[$index] = ['id' => $row['id'] ?? (string) Str::ulid(), 'provider' => $row['provider'], 'model' => $row['model'] ?? null, 'key' => $key, 'url' => $url];
        }

        foreach ($models as $index => $model) {
            if (filled($model['key']) || $model['url'] !== null || Settings::keyOf($models, $model['provider']) !== null) {
                continue;
            }

            // The one that had the key for both was taken away: this one keeps it.
            $key = $this->keepsKey($for, $model['id'], $model['provider']) && ($for === 'mine' || blank(config("ai.providers.{$model['provider']}.key"))) ? Settings::keyOf($this->saved($for), $model['provider']) : null;

            // What the browser says about saved keys counts for nothing.
            if ($for === 'mine' && blank($key)) {
                throw ValidationException::withMessages(["data.mine.models.{$index}.key" => __('Your own key is needed here.')]);
            }

            $models[$index]['key'] = $key;
        }

        return array_values($models);
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function servers(string $for, array $rows): array
    {
        $settings = app(Settings::class);
        $saved = collect(($for === 'mine' ? $settings->personal() : $settings->shared())['servers'] ?? []);

        return array_values(array_map(function (array $row) use ($for, $saved): array {
            $old = $saved->firstWhere('id', $row['id'] ?? null);
            // A saved token is only for the server it was given for.
            $same = $old !== null && self::sameHost($old['url'], $row['url']);
            $server = [
                'id' => $old['id'] ?? (string) Str::ulid(), 'name' => $row['name'], 'url' => $row['url'], 'enabled' => (bool) $row['enabled'], 'ask' => (bool) $row['ask'],
                'token' => trim((string) ($row['token'] ?? '')) ?: ($same ? $old['token'] : null), 'tools' => $same ? $old['tools'] : [],
            ];

            if ($server['enabled']) {
                try {
                    $server['tools'] = Settings::toolsOf($server, public: $for === 'mine');
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->warning()->persistent()->title(__(':name does not answer', ['name' => $server['name']]))->send();
                }
            }

            return $server;
        }, $rows));
    }

    public function render(): View
    {
        return view('filament-ai-assistant::setup', ['waiting' => $this->invitation !== null && $this->chat() === null]);
    }
}
