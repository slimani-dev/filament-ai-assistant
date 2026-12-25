<?php

namespace Slimani\Assistant;

use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Slimani\Assistant\Livewire\AssistantPanel;

class AssistantServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'filament-assistant');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        Livewire::component('filament-assistant-panel', AssistantPanel::class);
        FilamentAsset::register([
            Css::make('assistant', __DIR__.'/../resources/css/assistant.css'),
        ], 'slimani/filament-assistant');
    }
}
