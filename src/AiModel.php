<?php

namespace Slimani\AiAssistant;

use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Ai;
use Laravel\Ai\Enums\Lab;

/** One model of AssistantPlugin::models(): a provider of config/ai.php, with another key when you give one. */
class AiModel
{
    private bool $ownKey = false;

    private ?string $key = null;

    private ?string $url = null;

    private ?string $label = null;

    private bool $webSearch;

    final public function __construct(public readonly string $provider, public readonly ?string $model = null)
    {
        // The API refuses its search beside the page tools for these.
        $this->webSearch = ! str_starts_with((string) $model, 'gemma');
    }

    public static function make(Lab|string $provider, ?string $model = null): static
    {
        return new static($provider instanceof Lab ? $provider->value : $provider, $model);
    }

    /** Instead of the key of config/ai.php. A model given an empty key is left out. */
    public function key(#[\SensitiveParameter] ?string $key): static
    {
        $this->ownKey = true;
        $this->key = $key;

        return $this;
    }

    /** Another address of the same kind of API. The key of config/ai.php is never sent there. */
    public function url(?string $url): static
    {
        $this->url = $url;

        return $this;
    }

    /** Shown by showModel() instead of the name of the model. */
    public function label(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function webSearch(bool $condition = true): static
    {
        $this->webSearch = $condition;

        return $this;
    }

    public function searchesWeb(): bool
    {
        return $this->webSearch;
    }

    public function isUsable(): bool
    {
        return ! $this->ownKey || filled($this->key);
    }

    /** Has a key of its own, or one in config/ai.php. */
    public function hasKey(): bool
    {
        return $this->ownKey ? filled($this->key) : filled(config("ai.providers.{$this->provider}.key")) || in_array($this->provider, ['ollama', 'openai-compatible'], true);
    }

    /** Registers it with laravel/ai and returns the name it has there. */
    public function register(): string
    {
        return Ai::build([
            ...['driver' => $this->provider],
            ...config("ai.providers.{$this->provider}") ?? [],
            ...filled($this->url) ? ['url' => $this->url] : [],
            ...$this->ownKey || filled($this->url) ? ['key' => $this->key] : [],
            // Two models of one provider are two entries.
            'assistant_model' => $this->model,
        ])->name();
    }

    /** After the provider refused it: the next answers start with another model until then. */
    public static function rest(string $name, int $seconds): void
    {
        Cache::put(self::restKey($name), true, max(1, min($seconds, 3600)));
    }

    public static function isResting(string $name): bool
    {
        return Cache::has(self::restKey($name));
    }

    private static function restKey(string $name): string
    {
        return 'filament-ai-assistant.rest.'.hash('sha256', $name);
    }
}
