<?php

namespace Slimani\Assistant;

use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Concerns\EvaluatesClosures;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Slimani\Assistant\Engines\Engine;
use Slimani\Assistant\Engines\ScriptedEngine;

class AssistantPlugin implements Plugin
{
    use EvaluatesClosures;

    /** @var class-string<Engine> */
    protected string $engine = ScriptedEngine::class;

    protected bool|Closure $visible = true;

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

    /** @param  class-string<Engine>  $engine  what understands the messages; the tools and the chat stay the same */
    public function engine(string $engine): static
    {
        $this->engine = $engine;

        return $this;
    }

    public function getEngine(): Engine
    {
        return app($this->engine);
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
