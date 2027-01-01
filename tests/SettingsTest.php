<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Slimani\AiAssistant\Ai\PanelAgent;
use Slimani\AiAssistant\Ai\ServerTool;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Livewire\AssistantPanel;
use Slimani\AiAssistant\Livewire\AssistantSetup;
use Slimani\AiAssistant\Support\Settings;
use Slimani\AiAssistant\Tests\Fixtures\Models\User;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['ai.default' => 'openai-compatible', 'ai.conversations.generate_title' => false, 'ai.providers.openai-compatible' => ['driver' => 'openai-compatible', 'url' => 'https://ai.test/v1', 'key' => 'app-key']]);
    Http::fake([
        'api.mistral.ai/v1/models' => fn (Request $request) => $request->hasHeader('Authorization', 'Bearer bad') ? Http::response([], 401) : Http::response(['data' => [['id' => 'mistral-small']]]),
        '*/models' => Http::response(['data' => [['id' => 'one']]]),
        '*' => fn (Request $request) => Http::response(['id' => 'x', 'object' => 'chat.completion', 'model' => 'm', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'From '.$request->url()], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]]),
    ]);
    $this->manager = true;
    AssistantPlugin::get()->settings(fn (): bool => $this->manager, personal: true);
    // Each request starts with nothing in mind.
    $this->fresh = function (): void {
        app()->forgetInstance(Settings::class);
    };
});

/** @return list<string> the address and key of each message */
function messagesSent(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST')->map(fn (array $sent): string => parse_url($sent[0]->url(), PHP_URL_HOST).' '.str_replace('Bearer ', '', $sent[0]->header('Authorization')[0] ?? '-'))->values()->all();
}

it('answers with the key of each user first, then the one for everyone, then the application', function () {
    Livewire::test(AssistantSetup::class)->set('data.shared.models', [['provider' => 'mistral', 'model' => 'mistral-small', 'key' => 'shared-key']])
        ->set('data.mine.models', [['provider' => 'mistral', 'model' => 'mistral-small', 'key' => 'sara-key']])->call('save')->assertHasNoErrors();
    ($this->fresh)();
    Livewire::test(AssistantPanel::class)->call('ask', 'hi')->call('poll')->assertSee('https://api.mistral.ai');

    $this->actingAs(User::query()->create(['name' => 'Omar', 'email' => 'omar@example.com']));
    ($this->fresh)();
    Livewire::test(AssistantPanel::class)->call('ask', 'hi')->call('poll');
    expect(messagesSent())->toBe(['api.mistral.ai sara-key', 'api.mistral.ai shared-key'])
        ->and(array_map(fn ($model): string => $model->provider, AssistantPlugin::get()->getModels()))->toBe(['mistral', 'openai-compatible']);

    // No longer allowed: kept, not used.
    $this->actingAs($this->user);
    AssistantPlugin::get()->settings(fn (): bool => true, personal: false);
    expect(AssistantPlugin::get()->getModels())->toHaveCount(2);
});

it('never shows a key again, and keeps it until another is typed', function () {
    $save = fn (array $change) => Livewire::test(AssistantSetup::class)->tap(function ($setup) use ($change): void {
        $key = array_key_first($setup->get('data.shared.models'));
        foreach ($change as $name => $value) {
            $setup->set("data.shared.models.{$key}.{$name}", $value);
        }
    })->call('save')->assertHasNoErrors();
    Livewire::test(AssistantSetup::class)->set('data.shared.models', [['provider' => 'openai-compatible', 'url' => 'https://one.test/v1', 'model' => 'one', 'key' => 'top-secret']])->call('save')->assertHasNoErrors()->assertDontSee('top-secret');
    ($this->fresh)();

    $setup = Livewire::test(AssistantSetup::class)->assertDontSee('top-secret');
    expect(json_encode($setup->snapshot))->not->toContain('top-secret')->and(json_encode(DB::table('filament_ai_assistant_settings')->get()))->not->toContain('top-secret')->not->toContain('one.test');

    $save(['model' => 'two', 'url' => 'https://one.test/v2']);
    ($this->fresh)();
    expect(app(Settings::class)->shared()['models'][0])->toMatchArray(['model' => 'two', 'key' => 'top-secret']);

    // Another host does not get it, nor the one of the application.
    $save(['url' => 'https://evil.test/v1']);
    ($this->fresh)();
    expect(app(Settings::class)->shared()['models'][0]['key'])->toBeNull();
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'evil.test') && $request->hasHeader('Authorization') && $request->header('Authorization')[0] !== 'Bearer '))->toBeEmpty();
});

it('refuses a key the provider refuses', function () {
    Livewire::test(AssistantSetup::class)->set('data.mine.models', [['provider' => 'mistral', 'key' => 'bad']])->call('save')->assertHasErrors();
    expect(DB::table('filament_ai_assistant_settings')->count())->toBe(0);
});

it('lets a user change only their own', function () {
    app(Settings::class)->saveShared(['models' => [['id' => 'a', 'provider' => 'mistral', 'model' => null, 'key' => 'shared-key', 'url' => null]], 'instructions' => 'Be brief.']);
    $this->manager = false;

    Livewire::test(AssistantSetup::class)->assertDontSee('Be brief.')
        ->set('data.shared.instructions', 'Taken over')->set('data.shared.models', [])
        ->set('data.mine.instructions', 'Call me Sara.')->call('save')->assertHasNoErrors();
    expect(app(Settings::class)->shared()['instructions'])->toBe('Be brief.')->and((new PanelAgent)->instructions())->toContain('Be brief.')->toContain('Call me Sara.');

    // An address of their own would make the server call it; the key of everyone cannot be borrowed by its id.
    Livewire::test(AssistantSetup::class)->set('data.mine.models', [['provider' => 'openai-compatible', 'url' => 'http://169.254.169.254', 'model' => 'x', 'key' => 'k']])->call('save')->assertHasErrors();
    Livewire::test(AssistantSetup::class)->set('data.mine.models', [['id' => 'a', 'has_key' => true, 'provider' => 'mistral', 'key' => null]])->call('save')->assertHasErrors();

    AssistantPlugin::get()->settings(fn (): bool => false);
    Livewire::test(AssistantSetup::class)->assertForbidden();
    Livewire::test(AssistantPanel::class)->assertDontSee('sla-settings', false);
});

it('gives the model the skills and the tools of the servers that are on', function () {
    $tool = fn (string $name, bool $reads): array => ['name' => $name, 'title' => null, 'description' => 'Does it', 'inputSchema' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]], 'annotations' => ['readOnlyHint' => $reads]];
    $server = ['id' => '1', 'name' => 'My Notes', 'url' => 'https://notes.test/mcp', 'token' => null, 'ask' => true, 'enabled' => true, 'tools' => [$tool('search', true), $tool('delete page', false)]];
    app(Settings::class)->saveShared([
        'servers' => [$server, [...$server, 'id' => '2', 'name' => 'Off', 'enabled' => false]],
        'skills' => [['name' => 'complaint', 'description' => 'For complaints', 'instructions' => 'Be kind.', 'enabled' => true], ['name' => 'old', 'description' => 'x', 'instructions' => 'x', 'enabled' => false]],
    ]);

    $tools = collect((new PanelAgent)->tools())->whereInstanceOf(ServerTool::class);
    $asks = fn (ServerTool $tool): bool => $tool->shouldRequestApproval(new Laravel\Ai\Tools\Request([])) !== null;
    expect($tools->map->name()->values()->all())->toBe(['my_notes_search', 'my_notes_delete_page'])->and($tools->map($asks)->values()->all())->toBe([false, true]);
    expect(collect(AssistantPlugin::get()->getSkills())->filter(fn ($skill): bool => is_object($skill))->pluck('name')->values()->all())->toBe(['complaint']);
});

it('reads a pasted skill file, and saves a server that does not answer', function () {
    $setup = Livewire::test(AssistantSetup::class)->set('data.shared.skills', ['s' => ['name' => '', 'description' => '', 'instructions' => '', 'enabled' => true]])
        ->set('data.shared.skills.s.instructions', "---\nname: refunds\ndescription: When money goes back\n---\nAsk for the order.")
        ->set('data.shared.servers', [['name' => 'Down', 'url' => 'https://down.test/mcp', 'ask' => true, 'enabled' => true]])
        ->call('save')->assertHasNoErrors()->assertNotified('Down does not answer');
    expect(app(Settings::class)->shared()['skills'][0])->toMatchArray(['name' => 'refunds', 'description' => 'When money goes back', 'instructions' => 'Ask for the order.'])
        ->and(app(Settings::class)->shared()['servers'][0]['tools'])->toBe([]);
});

it('needs one key for all the models of a provider, in the order given', function () {
    Livewire::test(AssistantSetup::class)->set('data.shared.models', [
        ['provider' => 'mistral', 'model' => 'large', 'key' => 'one-key'], ['provider' => 'mistral', 'model' => 'small', 'key' => null],
    ])->call('save')->assertHasNoErrors()->assertDontSee('one-key');
    ($this->fresh)();
    Livewire::test(AssistantSetup::class)->call('save')->assertHasNoErrors();
    ($this->fresh)();

    expect(array_map(fn ($model): array => [$model->model, $model->hasKey()], AssistantPlugin::get()->getModels()))->toBe([['large', true], ['small', true], [null, true]]);

    // Without the one that had it.
    $setup = Livewire::test(AssistantSetup::class);
    $setup->set('data.shared.models', array_slice($setup->get('data.shared.models'), 1))->call('save')->assertHasNoErrors();
    ($this->fresh)();
    expect(app(Settings::class)->shared()['models'])->toHaveCount(1)->and(app(Settings::class)->shared()['models'][0])->toMatchArray(['model' => 'small', 'key' => 'one-key']);

    // Never to another provider.
    Livewire::test(AssistantSetup::class)->set('data.shared.models', [['provider' => 'mistral', 'key' => 'one-key'], ['provider' => 'groq', 'key' => null]])->call('save')->assertHasErrors();
});
