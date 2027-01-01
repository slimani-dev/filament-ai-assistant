<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Responses\Data\ToolCall;
use Livewire\Livewire;
use Slimani\AiAssistant\Ai\PanelAgent;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Livewire\AssistantPanel;
use Slimani\AiAssistant\Livewire\AssistantSetup;
use Slimani\AiAssistant\Support\PageReader;
use Slimani\AiAssistant\Support\Settings;
use Slimani\AiAssistant\Support\Web;

beforeEach(function () {
    Http::preventStrayRequests();
    // Not reachable from here: Tavily reads them.
    PageReader::$resolveUsing = fn (string $host): array => [];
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

it('refuses a key Tavily does not know', function () {
    Http::fake(['api.tavily.com/usage' => Http::response([], 401)]);
    AssistantPlugin::get()->settings()->webSearch()->tavily();
    Livewire::test(AssistantSetup::class)->set('data.shared.tavily_key', 'bad-key')->call('save')->assertHasErrors('data.shared.tavily_key');
    expect(app(Settings::class)->shared())->toBe([]);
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

function site(): string
{
    return '<html><head><title>Sara &amp; co</title><meta name="description" content="A journalist"><meta property="og:image" content="/me.png">'
        .'<script type="application/ld+json">{"@type":"Person","name":"Sara"}</script><script>var secret = 1</script></head><body><h1>سارة</h1><p>'.str_repeat('Writes about culture. ', 20).'</p>'
        .'<a href="https://www.facebook.com/sara"><i class="icon"></i></a><a href="https://facebook.com/sharer/sharer.php?u=x">Share</a><a href="/cv" aria-label="My CV"></a><a href="https://other.test/x">Other</a><a href="javascript:alert(1)">No</a></body></html>';
}

it('keeps the links, profiles, pictures and data of a page', function () {
    PageReader::$resolveUsing = fn (string $host): array => ['93.184.216.34'];
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    Http::fake(['sara.test/me.png' => Http::response($png, 200, ['Content-Type' => 'image/png']), 'sara.test*' => Http::response(site(), 200, ['Content-Type' => 'text/html'])]);
    $web = new Web(message: 'complete my profile from sara.test');
    $page = $web->read('sara.test');

    expect($page)->toMatchArray(['title' => 'Sara & co', 'profiles' => ['https://www.facebook.com/sara'], 'data' => '{"@type":"Person","name":"Sara"}'])
        ->and($page['text'])->toContain('A journalist', 'سارة', 'Writes about culture.')->not->toContain('secret')
        ->and($page['links'])->toContain(['text' => 'My CV', 'url' => 'https://sara.test/cv'])->and(array_column($page['links'], 'url'))->not->toContain('javascript:alert(1)')
        ->and($page['pictures'][0]['url'])->toBe('https://sara.test/me.png')
        ->and($web->read('https://sara.test/cv'))->toHaveKey('text')->and($web->read('https://other.test/x'))->toHaveKey('error')
        ->and($web->picture('https://sara.test/me.png'))->toMatchArray(['mime' => 'image/png', 'name' => 'me.png'])
        ->and($web->picture('https://sara.test/other.png'))->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'tavily'));
});

it('never opens a private address, also after a redirect', function (string $url, array $addresses) {
    PageReader::$resolveUsing = fn (string $host): array => $host === 'inside.test' ? ['10.0.0.5'] : $addresses;
    Http::fake(['moved.test*' => Http::response('', 302, ['Location' => 'http://inside.test/admin']), '*' => Http::response(site(), 200, ['Content-Type' => 'text/html'])]);

    expect((new PageReader(fn (): bool => true))->page($url))->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => ! str_contains($request->url(), 'moved.test'));
})->with([
    ['https://a.test', ['127.0.0.1']], ['https://a.test', ['93.184.216.34', '192.168.1.1']], ['https://a.test', ['169.254.169.254']], ['https://a.test', ['100.64.0.1']],
    ['https://a.test', ['::1']], ['https://a.test', ['::ffff:10.0.0.1']], ['https://a.test', ['fd00::1']],
    ['http://127.0.0.1', ['93.184.216.34']], ['http://localhost', ['93.184.216.34']], ['http://a.test:6379', ['93.184.216.34']], ['https://moved.test', ['93.184.216.34']],
]);

it('remembers the site named earlier in the chat', function () {
    PageReader::$resolveUsing = fn (string $host): array => ['93.184.216.34'];
    Http::fake(['sara.test*' => Http::response(site(), 200, ['Content-Type' => 'text/html'])]);
    AssistantPlugin::get()->webSearch()->tavily();
    PanelAgent::fake(['Which fields?', new ToolCall('a', 'read_web_page', ['url' => 'https://sara.test']), 'Found Facebook.', new ToolCall('b', 'read_web_page', ['url' => 'https://sara.test']), 'Refused.']);

    Livewire::test(AssistantPanel::class)->call('ask', 'use sara.test')->call('poll')->call('ask', 'and my facebook')->call('poll')->assertSee('Found Facebook.');
    Http::assertSentCount(1);
    Livewire::test(AssistantPanel::class)->call('start')->call('ask', 'hi')->call('poll')->assertSee('Refused.');
    Http::assertSentCount(1);
});
