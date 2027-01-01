<?php

use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Providers\Tools\WebFetch;
use Laravel\Ai\Providers\Tools\WebSearch;
use Livewire\Livewire;
use Slimani\AiAssistant\Ai\PanelAgent;
use Slimani\AiAssistant\AiModel;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Engines\AiEngine;
use Slimani\AiAssistant\Livewire\AssistantPanel;
use Slimani\AiAssistant\Reply;
use Slimani\AiAssistant\Tests\Fixtures\Models\Ticket;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['ai.conversations.generate_title' => false, 'ai.providers.openai-compatible' => ['driver' => 'openai-compatible', 'url' => 'https://ai.test/v1', 'key' => 'shared-key']]);
});

/** @param  array<string, mixed>  $message */
function completion(array $message, int $tokens = 1200)
{
    return Http::response(['id' => 'x', 'object' => 'chat.completion', 'model' => 'served', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', ...$message], 'finish_reason' => isset($message['tool_calls']) ? 'tool_calls' : 'stop']], 'usage' => ['prompt_tokens' => $tokens, 'completion_tokens' => 34, 'total_tokens' => $tokens + 34]]);
}

/** @return list<string> the model and key of each request */
function asked(): array
{
    return Http::recorded()->map(fn (array $sent): string => $sent[0]['model'].' '.str_replace('Bearer ', '', $sent[0]->header('Authorization')[0]))->all();
}

it('uses the key of the user first, and the next model when that one is at its limit', function () {
    AssistantPlugin::get()->showModel()->showUsage()->models(fn (): array => [
        AiModel::make('openai-compatible', 'big')->key("key-of-{$this->user->id}")->label('Big model'),
        AiModel::make('openai-compatible', 'nobody')->key(null),
        AiModel::make('openai-compatible', 'small'),
    ]);
    $limited = true;
    Http::fake(function (Request $request) use (&$limited) {
        return $request['model'] === 'big' && $limited ? Http::response(['error' => ['message' => 'slow down']], 429, ['Retry-After' => '40']) : completion(['content' => "From {$request['model']}."]);
    });

    $panel = Livewire::test(AssistantPanel::class)->call('ask', 'one')->call('poll')->assertSee('From small.')->assertSee('served')->assertSee('1,234 tokens');
    expect(asked())->toBe(["big key-of-{$this->user->id}", 'small shared-key']);

    // It is left alone until it has room again.
    $limited = false;
    $panel->call('ask', 'two')->call('poll');
    expect(asked()[2])->toBe('small shared-key');
    $this->travel(41)->seconds();
    $panel->call('ask', 'three')->call('poll')->assertSee('From big.')->assertSee('Big model');
});

it('never starts again with another model once a tool was used', function () {
    AssistantPlugin::get()->models([AiModel::make('openai-compatible', 'first'), AiModel::make('openai-compatible', 'second')]);
    Ticket::query()->create(['title' => 'A']);
    Http::fakeSequence()
        ->pushResponse(completion(['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'CountTickets', 'arguments' => '{}']]]]))
        ->push(['error' => ['message' => 'slow down']], 429, ['Retry-After' => '40'])
        ->whenEmpty(completion(['content' => 'Twice.']));

    try {
        Livewire::test(AssistantPanel::class)->call('ask', 'count');
    } catch (Throwable) {
        // The sync queue throws what a worker would report.
    }
    expect(asked())->toBe(['first shared-key', 'first shared-key']);
});

it('goes on after a refused key, and says so when no model is left', function () {
    AssistantPlugin::get()->models([AiModel::make('openai-compatible', 'mine')->key('wrong'), AiModel::make('openai-compatible', 'next')]);
    Http::fake(fn (Request $request) => $request['model'] === 'mine' ? Http::response(['error' => ['message' => 'no']], 401) : completion(['content' => 'Here.']));
    Livewire::test(AssistantPanel::class)->call('ask', 'hi')->call('poll')->assertSee('Here.');

    AssistantPlugin::get()->models(fn (): array => [AiModel::make('openai-compatible', 'mine')->key('')]);
    Livewire::test(AssistantPanel::class)->call('ask', 'hi')->assertSee('key is missing');
});

it('offers the web only to models that can search it, within the sites given', function (string $provider, ?string $model, array $allow, bool $searches) {
    AssistantPlugin::get()->webSearch(max: 3, allow: $allow, country: 'DZ')->models([AiModel::make($provider, $model)->key('k')]);
    Http::fake(['*' => Http::response(['error' => ['message' => 'stop here']], 400)]);

    try {
        Livewire::test(AssistantPanel::class)->call('ask', 'what is new?');
    } catch (Throwable) {
    }

    // Refused with the web, it is asked once more without.
    expect(Http::recorded())->toHaveCount($searches ? 2 : 1)->and(Http::recorded()->last()[0]->body())->not->toContain('You can search the web');
    $sent = Http::recorded()->first()[0]->body();
    expect(str_contains($sent, 'You can search the web'))->toBe($searches)
        ->and(preg_match('/"(google_search|web_search[a-z0-9_]*)"/', $sent) === 1)->toBe($searches)
        ->and(str_contains($sent, 'look_up') || str_contains($sent, 'CountTickets'))->toBeTrue();
})->with([
    'anthropic' => ['anthropic', 'claude-x', ['laravel.com'], true],
    'openai' => ['openai', 'gpt-x', ['laravel.com'], true],
    'gemini' => ['gemini', 'gemini-x', [], true],
    'gemini cannot keep to a list' => ['gemini', 'gemini-x', ['laravel.com'], false],
    'gemma' => ['gemini', 'gemma-x', [], false],
    'no search of its own' => ['mistral', 'mistral-x', [], false],
]);

it('answers without the web when only the search is refused', function () {
    AssistantPlugin::get()->webSearch()->models([AiModel::make('openai', 'gpt-x')->key('k')]);
    Http::fake(fn (Request $request) => str_contains($request->body(), 'web_search')
        ? Http::response(['error' => ['message' => 'no search on this plan']], 429, ['Retry-After' => '30'])
        : Http::response(['id' => 'r', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-x', 'output' => [['type' => 'message', 'id' => 'm', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'From what I know.', 'annotations' => []]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]));

    $panel = Livewire::test(AssistantPanel::class)->call('ask', 'news?')->call('poll')->assertSee('From what I know.')->assertSee('Could not search the web');
    expect(Http::recorded()->last()[0]->body())->toContain('You cannot search the web for this answer');
    expect(Http::recorded())->toHaveCount(2);
    // Not tried again with every message.
    $panel->call('ask', 'more?')->call('poll');
    expect(Http::recorded())->toHaveCount(3)->and(Http::recorded()->last()[0]->body())->toContain('You cannot search the web for this answer');

    // Nothing to say when the search is off.
    AssistantPlugin::get()->webSearch(false);
    Livewire::test(AssistantPanel::class)->call('start')->call('ask', 'hi')->call('poll')->assertSee('From what I know.')->assertDontSee('Could not search the web');
    expect(Http::recorded()->last()[0]->body())->not->toContain('You cannot search the web');
});

it('searches only when asked to', function () {
    $web = fn (): array => array_map(get_class(...), AssistantPlugin::get()->getWebTools());
    expect($web())->toBe([]);
    AssistantPlugin::get()->webSearch();
    expect($web())->toBe([WebSearch::class])->and(collect((new PanelAgent)->tools())->whereInstanceOf(WebSearch::class))->toHaveCount(1);
    AssistantPlugin::get()->webSearch(fetch: true);
    expect($web())->toBe([WebSearch::class, WebFetch::class]);
    AssistantPlugin::get()->webSearch(fn (): bool => false);
    expect($web())->toBe([]);
});

it('shows the sources of the web, only real addresses', function () {
    $block = Reply::make()->sources([['url' => 'https://laravel.com/docs', 'title' => '<b>Docs</b>'], ['url' => 'https://laravel.com/docs'], ['url' => 'javascript:alert(1)'], ['url' => 'https://php.net/x', 'title' => null]])->blocks[0];

    expect(array_column($block['sources'], 'title'))->toBe(['<b>Docs</b>', 'php.net']);
    expect(view('filament-ai-assistant::blocks.sources', $block)->render())->toContain('rel="noopener noreferrer nofollow"')->not->toContain('<b>Docs');
});

it('keeps the sources of every step', function () {
    AssistantPlugin::get()->webSearch()->models([AiModel::make('openai', 'gpt-x')->key('k')]);
    $text = fn (string $text, string $url): array => ['type' => 'message', 'id' => 'm', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => [['type' => 'url_citation', 'url' => $url, 'title' => "Page of {$text}", 'start_index' => 0, 'end_index' => 1]]]]];
    $answer = fn (array $output): array => ['id' => 'r', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-x', 'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    Http::fakeSequence()
        ->push($answer([$text('First', 'https://one.test/a'), ['type' => 'function_call', 'id' => 'f', 'call_id' => 'c1', 'name' => 'CountTickets', 'arguments' => '{}', 'status' => 'completed']]))
        ->push($answer([$text('Second', 'https://two.test/b')]));

    Livewire::test(AssistantPanel::class)->call('ask', 'look')->call('poll')->assertSee('https://one.test/a')->assertSee('https://two.test/b')->assertSee('From the web')->assertDontSee('Could not search the web');
});

it('shows what is left and when it comes back', function () {
    PanelAgent::fake(['One.', 'Two.']);
    AssistantPlugin::get()->rateLimit(5, perDay: 2)->showLimits();
    expect((new AiEngine)->limits())->toBe(['left' => 2, 'limit' => 2, 'resets' => null]);

    $this->freezeTime();
    $panel = Livewire::test(AssistantPanel::class)->assertSee('2 of 2 messages left')->call('ask', 'a')->assertSee('1 of 2 messages left');
    expect((new AiEngine)->limits()['resets'])->toBe(now()->getTimestamp() + 86400);
    $panel->call('ask', 'b')->call('ask', 'c')->assertSee('You can write again 1 day from now');
});

it('has a line under the text box, in the words of the app', function () {
    $panel = fn () => Livewire::test(AssistantPanel::class);
    $panel()->assertSee('AI can make mistakes')->assertDontSee('messages left');
    AssistantPlugin::get()->disclaimer(fn (): string => 'Ask Sara when in doubt.');
    $panel()->assertSee('Ask Sara when in doubt.')->assertDontSee('AI can make mistakes');
    AssistantPlugin::get()->disclaimer(false);
    $panel()->assertDontSee('sla-note', false);
    expect(Filament::getCurrentPanel())->not->toBeNull();
});
