<?php

namespace Slimani\AiAssistant\Tests;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\AiServiceProvider;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Slimani\AiAssistant\AssistantServiceProvider;
use Slimani\AiAssistant\Tests\Fixtures\Models\User;
use Slimani\AiAssistant\Tests\Fixtures\Tools\CountTickets;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        CountTickets::$seen = null;
        Filament::setCurrentPanel('admin');
        $this->user = User::query()->create(['name' => 'Sara', 'email' => 'sara@example.com']);
        $this->actingAs($this->user);
    }

    protected function getPackageProviders($app): array
    {
        return [
            LivewireServiceProvider::class, BladeIconsServiceProvider::class, BladeHeroiconsServiceProvider::class,
            SupportServiceProvider::class, ActionsServiceProvider::class, SchemasServiceProvider::class, FormsServiceProvider::class, InfolistsServiceProvider::class,
            NotificationsServiceProvider::class, TablesServiceProvider::class, WidgetsServiceProvider::class, FilamentServiceProvider::class,
            AiServiceProvider::class, AssistantServiceProvider::class, PanelsProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        tap($app->make(Repository::class), function (Repository $config): void {
            $config->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
            $config->set('database.default', 'testing');
            $config->set('cache.default', 'array');
            $config->set('session.driver', 'array');
            $config->set('queue.default', 'sync');
            $config->set('auth.providers.users.model', User::class);
            $config->set('ai.providers.openai.key', 'test');
        });
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/ai/database/migrations');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('team_user', function (Blueprint $table): void {
            $table->foreignId('team_id');
            $table->foreignId('user_id');
        });
        Schema::create('tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable();
            $table->foreignId('owner_id')->nullable();
            $table->string('title');
            $table->string('priority')->default('low');
            $table->date('due_at')->nullable();
            $table->integer('price')->nullable();
            $table->text('body')->nullable();
            $table->string('api_token')->nullable();
            $table->timestamps();
        });
    }
}
