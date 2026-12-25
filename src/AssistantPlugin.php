<?php

namespace Slimani\Assistant;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Concerns\EvaluatesClosures;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Livewire\Component;
use Slimani\Assistant\Engines\Engine;

class AssistantPlugin implements Plugin
{
    use EvaluatesClosures;

    /** @var class-string<Engine> */
    protected string $engine;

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
        return Filament::getCurrentOrDefaultPanel()->getPlugin('filament-assistant');
    }

    public function getId(): string
    {
        return 'filament-assistant';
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
            fn (): string => $this->isVisible() ? view('filament-assistant::button')->render() : '',
        );

        $panel->renderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => $this->isVisible()
                ? Blade::render("@persist('filament-assistant') @livewire('filament-assistant-panel') @endpersist")
                : '',
        );
    }

    public function boot(Panel $panel): void {}
}
