<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Responses\Data\ToolCall;
use Livewire\Livewire;
use Slimani\AiAssistant\Ai\PanelAgent;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Livewire\AssistantPanel;
use Slimani\AiAssistant\Livewire\AssistantSetup;
use Slimani\AiAssistant\Support\Settings;
use Slimani\AiAssistant\Support\Web;

beforeEach(function () {
    Http::preventStrayRequests();
});

function found(string ...$urls): array
{
    return ['results' => array_map(fn (string $url): array => ['url' => $url, 'title' => "About {$url}", 'content' => 'Laravel 13 is out.'], $urls)];
}

it('searches with any model and shows the sources', function () {
    Http::fake(['api.tavily.com/search' => Http::response(found('https://laravel.com/docs', 'https://evil.test/x', 'https://notlaravel.com')), 'api.tavily.com/extract' => Http::response(['results' => [['raw_content' => 'The whole page']]])]);
    AssistantPlugin::get()->webSearch(allow: ['laravel.com'], country: 'DZ')->tavily('the-key');
    PanelAgent::fake([new ToolCall('c1', 'search_web', ['query' => 'laravel version']), new ToolCall('c2', 'read_web_page', ['url' => 'https://laravel.com/docs']), 'Laravel 13.']);

    Livewire::test(AssistantPanel::class)->call('ask', 'which version?')->call('poll')->assertSee('Laravel 13.')
        ->assertSee('https://laravel.com/docs')->assertDontSee('evil.test')->assertDontSee('notlaravel.com')->assertDontSee('Could not reach the web');
    Http::assertSentInOrder([
        fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer the-key') && $request['include_domains'] === ['laravel.com'] && $request['country'] === 'algeria',
        fn (Request $request): bool => $request['urls'] === ['https://laravel.com/docs'],
    ]);
    expect(app()->bound(Web::class))->toBeFalse();
});

it('reads only pages that were found or that the user wrote', function () {
    Http::fake(['api.tavily.com/search' => Http::response(found('https://found.test/a/')), 'api.tavily.com/extract' => Http::response(['results' => [['raw_content' => 'Text']]])]);
    $web = new Web('k', message: 'Look at https://given.test/page?a=1, please');
    $web->search('x');

    expect($web->read('https://found.test/a'))->toHaveKey('text')->and($web->read('https://given.test/page?a=1'))->toHaveKey('text')
        ->and($web->read('https://evil.test/?data=secret'))->toHaveKey('error')->and($web->read('https://given.test/page?a=secret'))->toHaveKey('error')
        ->and($web->read('file:///etc/passwd'))->toHaveKey('error')
        ->and((new Web('k', any: true))->read('https://other.test'))->toHaveKey('text')
        ->and((new Web('k', allow: ['ok.test'], any: true))->read('https://notok.test'))->toHaveKey('error');
});

it('says so when it is refused, and does not ask again until later', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 'ip_rate_limit_exceeded']], 429, ['Retry-After' => '600'])]);
    AssistantPlugin::get()->webSearch()->tavily();
    $calls = [new ToolCall('c1', 'search_web', ['query' => 'news']), 'I could not search.'];
    PanelAgent::fake([...$calls, ...$calls, ...$calls, 'Hello.']);
    $ask = fn () => Livewire::test(AssistantPanel::class)->call('start')->call('ask', 'news?')->call('poll')->assertSee('Could not reach the web');

    $ask();
    $ask();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Tavily-Access-Mode', 'keyless') && ! $request->hasHeader('Authorization'));
    $this->travel(601)->seconds();
    $ask();
    Http::assertSentCount(2);

    // Nothing was searched: nothing to say.
    Livewire::test(AssistantPanel::class)->call('start')->call('ask', 'hi')->call('poll')->assertSee('Hello.')->assertDontSee('Could not reach the web');
});

it('stops after the searches of one answer', function () {
    Http::fake(['*' => Http::response(found('https://a.test'))]);
    $web = new Web('k', max: 1);
    $web->search('one');
    expect($web->search('two'))->toHaveKey('error')->and($web->failed())->toBeFalse();
    Http::assertSentCount(1);
});

it('uses the key of the settings first, and never shows it', function () {
    Http::fake(['*' => Http::response(found('https://a.test'))]);
    AssistantPlugin::get()->settings()->webSearch()->tavily('code-key');
    Livewire::test(AssistantSetup::class)->set('data.shared.tavily_key', 'typed-key')->call('save')->assertHasNoErrors()->assertDontSee('typed-key');
    Livewire::test(AssistantSetup::class)->assertDontSee('typed-key')->call('save');
    expect(app(Settings::class)->shared()['tavily_key'])->toBe('typed-key');

    AssistantPlugin::get()->getWeb()->search('x');
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer typed-key'));
    expect(AssistantPlugin::get()->webSearch(false)->getWeb())->toBeNull();
});

it('searches one site when the user names it', function () {
    Http::fake(['api.tavily.com/search' => Http::response(found('https://www.aps.dz/%D8%A7/1', 'https://other.test/a')), 'api.tavily.com/extract' => Http::response(['results' => [['raw_content' => 'Text']]])]);
    $web = new Web('k', message: 'Look on aps.dz, or bank.dz/rates. Mine is me@private.test');

    expect(array_column($web->search('news', 'https://www.aps.dz/')['results'], 'url'))->toBe(['https://www.aps.dz/%D8%A7/1'])
        ->and($web->read('https://www.aps.dz/ا/1'))->toHaveKey('text')
        ->and($web->read('aps.dz'))->toHaveKey('text')->and($web->read('https://www.aps.dz/'))->toHaveKey('text')->and($web->read('javascript:alert(1)'))->toHaveKey('error')->and($web->read('https://bank.dz/rates'))->toHaveKey('text')
        ->and($web->read('https://private.test'))->toHaveKey('error')->and($web->read('https://bank.dz/?data=secret'))->toHaveKey('error')
        ->and((new Web('k', allow: ['ok.test']))->search('x', 'notok.test'))->toHaveKey('error');
    Http::assertSent(fn (Request $request): bool => ($request['include_domains'] ?? null) === ['aps.dz']);
});
