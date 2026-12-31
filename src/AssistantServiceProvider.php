<?php

namespace Slimani\AiAssistant;

use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Slimani\AiAssistant\Commands\PruneFiles;
use Slimani\AiAssistant\Livewire\AssistantPanel;

class AssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/filament-ai-assistant.php', 'filament-ai-assistant');
        // Not in boot(): a panel that translates a label before that has already loaded the language, without these texts.
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'filament-ai-assistant');
        Livewire::component('filament-ai-assistant-panel', AssistantPanel::class);
        FilamentAsset::register([
            Css::make('assistant', __DIR__.'/../resources/css/assistant.css'),
        ], 'slimani/filament-ai-assistant');

        if ($this->app->runningInConsole()) {
            $this->commands([PruneFiles::class]);
            $this->publishes([__DIR__.'/../config/filament-ai-assistant.php' => config_path('filament-ai-assistant.php')], 'filament-ai-assistant-config');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/filament-ai-assistant')], 'filament-ai-assistant-views');
        }
    }
}
