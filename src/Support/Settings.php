<?php

namespace Slimani\AiAssistant\Support;

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\Skills\Skill;
use Laravel\Mcp\Client;
use Laravel\Mcp\Client\Primitives\Tool;
use Laravel\Mcp\WebClient;
use Slimani\AiAssistant\Ai\ServerTool;
use Slimani\AiAssistant\AiModel;
use Slimani\AiAssistant\Models\AssistantSettings;

/**
 * What was chosen in the settings of the chat: for everyone in the panel (or the tenant), and by each user for themselves.
 *
 * @phpstan-type ModelRow array{id: string, provider: string, model: ?string, key: ?string, url: ?string}
 * @phpstan-type ServerRow array{id: string, name: string, url: string, token: ?string, ask: bool, enabled: bool, tools: list<array<string, mixed>>}
 * @phpstan-type SkillRow array{name: string, description: string, instructions: string, enabled: bool}
 */
class Settings
{
    /** Name, and where its models are listed. */
    public const array PROVIDERS = [
        'gemini' => ['Google Gemini', 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=500'],
        'anthropic' => ['Anthropic Claude', 'https://api.anthropic.com/v1/models?limit=200'],
        'openai' => ['OpenAI', 'https://api.openai.com/v1/models'],
        'deepseek' => ['DeepSeek', 'https://api.deepseek.com/models'],
        'mistral' => ['Mistral', 'https://api.mistral.ai/v1/models'],
        'groq' => ['Groq', 'https://api.groq.com/openai/v1/models'],
        'xai' => ['xAI Grok', 'https://api.x.ai/v1/models'],
        'openrouter' => ['OpenRouter', 'https://openrouter.ai/api/v1/models'],
    ];

    /** @var array<string, array<string, mixed>> read once in a request or a job */
    private array $read = [];

    /** @return array<string, mixed> */
    public function shared(): array
    {
        return $this->get($this->scope());
    }

    /** @return array<string, mixed> */
    public function personal(): array
    {
        return $this->get($this->personalScope());
    }

    /** The record behind shared(). */
    public function sharedRecord(): ?AssistantSettings
    {
        return AssistantSettings::query()->firstWhere('scope', $this->scope());
    }

    /** The record behind personal(). */
    public function personalRecord(): ?AssistantSettings
    {
        return AssistantSettings::query()->firstWhere('scope', $this->personalScope());
    }

    /** @param  array<string, mixed>  $data */
    public function saveShared(array $data): void
    {
        $this->put($this->scope(), $data);
    }

    /** @param  array<string, mixed>  $data */
    public function savePersonal(array $data): void
    {
        $this->put($this->personalScope(), $data);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<AiModel>
     */
    public static function models(array $settings): array
    {
        return array_values(array_map(function (array $row) use ($settings): AiModel {
            $model = AiModel::make($row['provider'], $row['model'] ?? null)->url($row['url'] ?? null);

            // Without one of its own it uses the key of another model of this provider, then the one of config/ai.php.
            $key = ($row['key'] ?? null) ?: (blank($row['url'] ?? null) ? self::keyOf($settings['models'], $row['provider']) : null);

            return blank($key) ? $model : $model->key($key);
        }, $settings['models'] ?? []));
    }

    /**
     * The key given with any model of this provider.
     *
     * @param  array<array-key, array<string, mixed>>  $rows
     */
    public static function keyOf(array $rows, string $provider): ?string
    {
        return collect($rows)->first(fn (array $row): bool => ($row['provider'] ?? null) === $provider && blank($row['url'] ?? null) && filled($row['key'] ?? null))['key'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<Skill>
     */
    public static function skills(array $settings): array
    {
        return collect($settings['skills'] ?? [])->where('enabled', true)
            ->map(fn (array $skill): Skill => new Skill($skill['name'], $skill['description'], $skill['instructions']))->values()->all();
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  bool  $public  only servers on the public internet
     * @return list<ServerTool>
     */
    public static function tools(array $settings, bool $public = false): array
    {
        return ! self::supportsServers() ? [] : collect($settings['servers'] ?? [])->where('enabled', true)
            ->flatMap(function (array $server) use ($public): array {
                $client = self::client($server, $public);

                return array_map(fn (array $tool): ServerTool => new ServerTool(Tool::from($client, $tool), $server['name'], $server['ask']), $server['tools']);
            })
            ->unique(fn (ServerTool $tool): string => $tool->name())->values()->all();
    }

    /** With laravel/mcp installed. */
    public static function supportsServers(): bool
    {
        return class_exists(Client::class);
    }

    /**
     * What a server can do. Kept with it: a message does not wait for every server.
     *
     * @param  array{url: string, token: ?string}  $server
     * @return list<array<string, mixed>>
     */
    public static function toolsOf(array $server, bool $public = false): array
    {
        $client = self::client($server, $public);

        try {
            return $client->tools()->map(fn (Tool $tool): array => [
                'name' => $tool->name, 'title' => $tool->title, 'description' => mb_substr((string) $tool->description, 0, 1000),
                'inputSchema' => $tool->inputSchema, 'annotations' => $tool->annotations,
            ])->values()->all();
        } finally {
            rescue(fn () => $client->disconnect(), report: false);
        }
    }

    /** @return list<string> what the provider offers with this key; throws when it refuses */
    public static function modelsOf(string $provider, #[\SensitiveParameter] ?string $key = null, ?string $url = null): array
    {
        $key = trim((string) $key) ?: (blank($url) ? config("ai.providers.{$provider}.key") : null);
        $address = isset(self::PROVIDERS[$provider]) ? self::PROVIDERS[$provider][1] : rtrim((string) ($url ?: config("ai.providers.{$provider}.url")), '/').'/models';

        return Cache::remember('filament-ai-assistant.models.'.hash('sha256', $address.'|'.$key), now()->addDay(), function () use ($provider, $key, $address): array {
            $http = Http::timeout(10)->acceptJson();
            $answer = (match (true) {
                blank($key) => $http,
                $provider === 'gemini' => $http->withHeaders(['x-goog-api-key' => $key]),
                $provider === 'anthropic' => $http->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01']),
                default => $http->withToken($key),
            })->get($address)->throw();

            // Those that make pictures or read aloud cannot chat.
            return collect($answer->json('models') ?? $answer->json('data') ?? $answer->json())
                ->filter(fn (mixed $model): bool => is_array($model) && in_array('generateContent', $model['supportedGenerationMethods'] ?? ['generateContent'], true))
                ->map(fn (array $model): string => Str::after((string) ($model['id'] ?? $model['name'] ?? ''), 'models/'))
                ->reject(fn (string $model): bool => $model === '' || preg_match('/embed|tts|whisper|image|imagen|veo|audio|dall-e|moderation|realtime|transcribe/i', $model) === 1)
                ->unique()->sort()->values()->all();
        });
    }

    /** @param  array{url: string, token?: ?string}  $server */
    public static function client(array $server, bool $public = false): Client
    {
        $client = ($public ? new WebClient(new PublicTransport($server['url'])) : Client::web($server['url']))->withTimeout(20);

        return filled($server['token'] ?? null) ? $client->withToken($server['token']) : $client;
    }

    /** @return array<string, mixed> */
    private function get(string $scope): array
    {
        return $this->read[$scope] ??= AssistantSettings::query()->firstWhere('scope', $scope)->data ?? [];
    }

    /** @param  array<string, mixed>  $data */
    private function put(string $scope, array $data): void
    {
        AssistantSettings::query()->updateOrCreate(['scope' => $scope], ['data' => $data]);
        $this->read[$scope] = $data;
    }

    private function scope(): string
    {
        $tenant = Filament::getTenant()?->getKey();

        return Filament::getCurrentOrDefaultPanel()->getId().($tenant === null ? '' : "|tenant:{$tenant}");
    }

    /** One for a person in all their tenants. */
    private function personalScope(): string
    {
        return Filament::getCurrentOrDefaultPanel()->getId().'|user:'.Filament::auth()->id();
    }
}
