<?php

namespace Slimani\AiAssistant\Tests;

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\ServiceProvider;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Tests\Fixtures\Models\Team;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\TicketResource;
use Slimani\AiAssistant\Tests\Fixtures\Tools\CloseTickets;
use Slimani\AiAssistant\Tests\Fixtures\Tools\CountTickets;

/** One plain panel, and one with tenants. */
class PanelsProvider extends ServiceProvider
{
    public function register(): void
    {
        // As an app does that translates a label of its panel before the packages boot.
        $this->app->booting(fn (): string => __('Dashboard', [], 'ar'));
        Filament::registerPanel(fn (): Panel => $this->panel('admin')->default());
        Filament::registerPanel(fn (): Panel => $this->panel('teams')->tenant(Team::class));
    }

    private function panel(string $id): Panel
    {
        return Panel::make()->id($id)->path($id)->login()->resources([TicketResource::class])->plugin(
            AssistantPlugin::make()->instructions(fn (): string => 'This is a help desk.')->skills(__DIR__.'/Fixtures/skills')->tools([CountTickets::class])->tools(fn (): array => [new CloseTickets]),
        );
    }
}
