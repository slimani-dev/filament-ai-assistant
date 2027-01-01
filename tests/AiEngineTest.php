<?php

use Filament\Facades\Filament;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\Data\ToolCall;
use Livewire\Livewire;
use Slimani\AiAssistant\Ai\PanelAgent;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Engines\AiEngine;
use Slimani\AiAssistant\Jobs\AnswerMessage;
use Slimani\AiAssistant\Livewire\AssistantPanel;
use Slimani\AiAssistant\PageTools;
use Slimani\AiAssistant\Support\PageSession;
use Slimani\AiAssistant\Tests\Fixtures\HelpDeskAgent;
use Slimani\AiAssistant\Tests\Fixtures\Models\Team;
use Slimani\AiAssistant\Tests\Fixtures\Models\Ticket;
use Slimani\AiAssistant\Tests\Fixtures\Models\User;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages\CreateTicket;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages\EditTicket;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages\ListTickets;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\TicketResource;
use Slimani\AiAssistant\Tests\Fixtures\Tools\CountTickets;

it('answers with the page tools and the tools of the app', function () {
    PanelAgent::fake([
        new ToolCall('c1', 'show_table_summary', []), new ToolCall('c2', 'CountTickets', []), 'Two tickets.',
        new ToolCall('c3', 'open_page', ['page' => 'tickets', 'mode' => 'create', 'fields' => [['field' => 'title', 'value' => 'Call, now']]]), 'The form is ready.',
    ]);
    Ticket::query()->create(['title' => 'A']);
    Ticket::query()->create(['title' => 'B']);
    $page = json_encode(Livewire::test(ListTickets::class)->snapshot);
    $panel = Livewire::test(AssistantPanel::class)->call('ask', 'sum up this table', $page, [], 'https://site.test/admin/tickets')->call('poll');

    $panel->assertSee('Two tickets.')->assertSee('sla-stats', false)->assertDispatched('sla-answered', actions: []);
    expect(CountTickets::$seen)->toBe('2')->and(app()->bound(PageTools::class))->toBeFalse();

    $panel->call('ask', 'new ticket', $page, [], 'https://site.test/admin/tickets')->call('poll')->assertSee('The form is ready.')
        ->assertDispatched('sla-answered', actions: [['type' => 'open', 'url' => TicketResource::getUrl('create'), 'fill' => [['field' => 'title', 'value' => 'Call, now']]]]);

    $actions = $panel->instance()->fillOpened([['field' => 'title', 'value' => 'Call, now']], json_encode(Livewire::test(CreateTicket::class)->snapshot), TicketResource::getUrl('create'));
    expect($actions[0]['fields'][0])->toMatchArray(['path' => 'data.title', 'value' => 'Call, now']);
});

it('tells the model about the app and the open page', function () {
    Ticket::query()->create(['title' => 'Call bank']);
    app()->instance(PageTools::class, new PageTools(openOn(Livewire::test(ListTickets::class))));

    expect((new PanelAgent)->instructions())->toContain('This is a help desk.')->toContain('Call bank')->toContain('look_up');
    app()->forgetInstance(PageTools::class);
    expect((new PanelAgent)->instructions())->not->toContain('open_page')->and((new PanelAgent)->tools())->toHaveCount(2);
});

it('keeps what was done on another page out of a chat that goes on', function () {
    PanelAgent::fake([
        new ToolCall('c1', 'fill_form', ['fields' => [['field' => 'title', 'value' => 'First text']]]), new ToolCall('c2', 'CountTickets', []), 'Filled.',
        new ToolCall('c3', 'suggest_texts', ['texts' => [['field' => 'title', 'text' => 'Second, better']]]), 'Proposed.', 'Shorter.',
    ]);
    $ticket = Ticket::query()->create(['title' => 'Second']);
    $other = Ticket::query()->create(['title' => 'Third']);
    $open = fn (Ticket $ticket): array => [json_encode(Livewire::test(EditTicket::class, ['record' => $ticket->id])->snapshot), [], TicketResource::getUrl('edit', ['record' => $ticket])];
    $panel = Livewire::test(AssistantPanel::class)
        ->call('ask', 'write it', json_encode(Livewire::test(CreateTicket::class)->snapshot), [], TicketResource::getUrl('create'))->call('poll')
        ->call('ask', 'correct it', ...$open($ticket))->call('poll')->assertSee('Proposed.');

    $history = function (Ticket $ticket) use ($panel, $open): array {
        app()->instance(PageTools::class, new PageTools(PageSession::start('1', ...$open($ticket))));
        $id = Cache::get(AiEngine::memory('admin.'.$this->user->id, $panel->get('current')));

        return collect((new PanelAgent)->continue($id, $this->user)->messages())->all();
    };

    // On the same page a proposal can still be talked about; the tools of the app always stay.
    $same = $history($ticket);
    expect(json_encode($same))->toContain('Second, better')->toContain('CountTickets')->toContain('Filled.')->not->toContain('First text')
        ->and(end($same)->content)->toContain('The open page is now');
    expect(json_encode($history($other)))->toContain('CountTickets')->toContain('Proposed.')->not->toContain('Second, better')->not->toContain('First text');

    // Every call that is left has its result.
    $ids = fn (string $class, string $list): array => collect($same)->whereInstanceOf($class)->flatMap(fn ($message) => $message->{$list}->pluck('id'))->sort()->values()->all();
    expect($ids(AssistantMessage::class, 'toolCalls'))->toBe($ids(ToolResultMessage::class, 'toolResults'))->toHaveCount(2);
});

it('is translated when the panel used the language before', function () {
    expect(__('Proofread this form', [], 'ar'))->not->toBe('Proofread this form');
});

it('asks before a tool that needs a yes, and acts once', function (bool $yes) {
    PanelAgent::fake([new ToolCall('c1', 'CloseTickets', ['priority' => 'low']), 'As you wish.']);
    Ticket::query()->create(['title' => 'A', 'priority' => 'low']);
    $panel = Livewire::test(AssistantPanel::class)->call('ask', 'close the low ones')->call('poll')->assertSee('Close tickets')->assertSee('priority: low');
    expect(Ticket::query()->count())->toBe(1);

    $token = collect(collect($panel->viewData('messages'))->last()['blocks'])->firstWhere('type', 'approval')['token'];
    $panel->call('decide', $token, $yes)->call('poll')->assertSee('As you wish.')->call('decide', $token, true);
    expect(Ticket::query()->count())->toBe($yes ? 0 : 1);
})->with([true, false]);

it('remembers every chat by itself and forgets a deleted one', function () {
    PanelAgent::fake(['First.', 'Second.', 'Third.']);
    $panel = Livewire::test(AssistantPanel::class)->call('ask', 'one')->call('poll');
    $first = $panel->get('current');
    $panel->call('start')->call('ask', 'two')->call('poll')->call('choose', $first)->call('ask', 'three')->call('poll')->assertSee('First.')->assertSee('Third.')->assertDontSee('Second.');

    $id = Cache::get(AiEngine::memory('admin.'.$this->user->id, $first));
    expect(Conversation::query()->count())->toBe(2)->and(Conversation::query()->find($id)->messages()->count())->toBe(4);
    $panel->call('forget', $first)->assertSet('current', '');
    expect(Conversation::query()->pluck('id')->all())->not->toContain($id)->toHaveCount(1);
});

it('gives an answer only to the one who asked', function () {
    PanelAgent::fake(['Private.']);
    $panel = Livewire::test(AssistantPanel::class)->call('ask', 'hi');
    $token = collect($panel->viewData('messages'))->last()['pending'];
    expect((new AiEngine)->check($token)->blocks[0]['text'])->toBe('Private.');

    $this->actingAs(User::query()->create(['name' => 'Other', 'email' => 'other@example.com']));
    expect((new AiEngine)->check($token)->blocks[0]['text'])->toContain('no longer available');
    Livewire::test(AssistantPanel::class)->assertDontSee('Private.');

    auth()->logout();
    Livewire::test(AssistantPanel::class)->assertForbidden();
});

it('works in a queue as the user, in their tenant, and leaves nobody signed in', function () {
    [$ours, $theirs] = [Team::query()->create(['name' => 'Ours']), Team::query()->create(['name' => 'Theirs'])];
    $this->user->teams()->attach($ours);
    $ours->tickets()->create(['title' => 'Ours']);
    $theirs->tickets()->createMany([['title' => 'Not ours'], ['title' => 'Nor this']]);
    Filament::setCurrentPanel('teams');
    Filament::setTenant($ours);
    Queue::fake();
    PanelAgent::fake([new ToolCall('c1', 'CountTickets', []), 'One.']);
    Livewire::test(AssistantPanel::class)->call('ask', 'how many');
    $job = Queue::pushed(AnswerMessage::class)->sole();

    // The worker: no user, no tenant, no panel.
    Filament::setTenant(null, isQuiet: true);
    Filament::setCurrentPanel(null);
    auth()->forgetUser();
    unserialize(serialize($job))->handle();
    expect(CountTickets::$seen)->toBe('1')->and(auth()->hasUser())->toBeFalse()->and(Filament::getTenant())->toBeNull();

    // Taken out of the team while the message waited.
    Filament::setCurrentPanel('teams');
    $this->actingAs($this->user);
    Filament::setTenant($ours);
    Livewire::test(AssistantPanel::class)->call('ask', 'again');
    $this->user->teams()->detach($ours);
    expect(fn () => Queue::pushed(AnswerMessage::class)->last()->handle())->toThrow(Exception::class);
});

it('says what is wrong, in words', function () {
    Queue::fake();
    $panel = Livewire::test(AssistantPanel::class)->call('ask', 'hi')->call('poll')->assertSee('wire:poll', false);
    $refused = new InvalidApiKeyException('openai', new Response(new GuzzleHttp\Psr7\Response(401)));
    Queue::pushed(AnswerMessage::class)->sole()->failed($refused);
    $panel->call('poll')->assertSee('key is missing')->assertDontSee('wire:poll', false);

    // Nobody works on the queue.
    $panel->call('start')->call('ask', 'hello');
    $this->travel(11)->minutes();
    $panel->call('poll')->assertSee('The queue worker may not be running');
});

it('limits the messages of a minute', function () {
    AssistantPlugin::get()->rateLimit(1);
    PanelAgent::fake(['One.']);
    Livewire::test(AssistantPanel::class)->call('ask', 'a')->call('ask', 'b')->assertSee('You have used all your messages');
});

it('sends files, keeps them private and cleans up', function () {
    Storage::fake('local');
    PanelAgent::fake(['A red square.', 'Two lines.', 'Still here.']);
    $panel = Livewire::test(AssistantPanel::class)
        ->set('files', [UploadedFile::fake()->image('shot.png', 40, 40), UploadedFile::fake()->createWithContent('list.csv', "name,price\nNail,20")])
        ->call('ask', '')->call('poll')->assertSee('A red square.')->assertSee('list.csv');
    PanelAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'Nail,20') && $prompt->attachments->count() === 1);
    expect(Storage::disk('local')->allFiles('filament-ai-assistant'))->toHaveCount(2);

    $this->travel(40)->days();
    $this->artisan('filament-ai-assistant:prune')->assertSuccessful();
    expect(Storage::disk('local')->allFiles('filament-ai-assistant'))->toBe([]);

    $panel->set('files', [UploadedFile::fake()->createWithContent('run.sh', "\x7fELF\x02\x01\x01")])->call('ask', 'look')->assertSee('I can read pictures, PDF and text files');
});

it('suggests what fits the page, or what the app says', function () {
    $titles = fn (): array => array_column((new AiEngine)->suggestions(openOn(Livewire::test(ListTickets::class))->page()), 'title');
    expect($titles())->toContain('Sum up this table', 'Prepare a new ticket');

    AssistantPlugin::get()->suggestions(fn ($page): ?array => $page?->hasTable() ? [['icon' => 'heroicon-o-star', 'title' => 'Mine', 'hint' => 'Own']] : null);
    expect($titles())->toBe(['Mine'])->and((new AiEngine)->suggestions(null)[0]['title'])->toBe('What can you do here?');

    AssistantPlugin::get()->suggestions(fn ($page, array $defaults): array => [['icon' => 'heroicon-o-star', 'title' => 'Mine', 'hint' => 'Own', 'prompt' => 'A longer question'], ...$defaults]);
    expect($titles())->toContain('Mine', 'Sum up this table')
        ->and(Livewire::test(AssistantPanel::class)->instance()->look()['suggestions'][0])->toMatchArray(['title' => 'Mine', 'prompt' => 'A longer question']);
});

it('shows the suggestions of a page only while it is open', function () {
    $ticket = Ticket::query()->create(['title' => 'A']);
    $titles = fn ($page): array => array_column(Livewire::test(AssistantPanel::class)->instance()->look(json_encode($page->snapshot))['suggestions'], 'title');

    expect($titles(Livewire::test(EditTicket::class, ['record' => $ticket->id])))->toContain('Split this ticket', 'Proofread this form')
        ->and($titles(Livewire::test(ListTickets::class)))->toContain('Sum up this table')->not->toContain('Split this ticket');

    // Both on an empty chat; the buttons stay once it has messages.
    PanelAgent::fake(['Hello.']);
    Livewire::test(AssistantPanel::class)->assertSee('sla-cards', false)->assertSee('sla-quick', false)
        ->call('ask', 'hi')->call('poll')->assertSee('Hello.')->assertDontSee('sla-cards', false)->assertSee('sla-quick', false);
});

it('does what the page is for with a file that comes without a word', function (string $name, string $content, string $text, bool $known) {
    Storage::fake('local');
    AssistantPlugin::get()->agent(HelpDeskAgent::class);
    HelpDeskAgent::fake([new ToolCall('c1', 'LoadSkill', ['name' => 'read-invoice']), new ToolCall('c2', 'take_file', []), 'Filled.']);
    $create = json_encode(Livewire::test(CreateTicket::class)->snapshot);
    $panel = Livewire::test(AssistantPanel::class)->set('files', [UploadedFile::fake()->createWithContent($name, $content)])
        ->call('ask', $text, $create, [], TicketResource::getUrl('create'))->call('poll')->assertSee('Filled.')->assertSee($known ? 'Read the invoice' : $name);

    HelpDeskAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'First load the skill “read-invoice”') === $known);
    $kept = Conversation::query()->sole()->messages()->get()->toJson();
    expect($kept)->toContain('Copy the amount as it is written');
    $panel->assertDispatched('sla-answered', fn (string $event, array $data): bool => $data['actions'][0]['fields'][0] === ['path' => 'data.title', 'value' => $name]);
})->with([
    'its type' => ['invoice.pdf', '%PDF-1.4 x', '', true],
    'with words' => ['invoice.pdf', '%PDF-1.4 x', 'What is this?', false],
    'another type' => ['list.csv', "a,b\n1,2", '', false],
]);

it('is there from the first paint of a page', function () {
    $page = $this->get(TicketResource::getUrl())->assertOk()->getContent();
    [$head, $body] = explode('</head>', $page, 2);

    expect($head)->toContain("localStorage.getItem('sla-open')")->and($body)->toMatch('/<aside class="sla-panel"(?![^>]*x-cloak)/')->toContain('livewire:navigating.window')->toContain('<span>Assistant</span>');

    AssistantPlugin::get()->label(fn (): string => 'Help desk');
    $this->get(TicketResource::getUrl())->assertSee('<span>Help desk</span>', false);

    // Nobody to ask for on the sign-in page.
    AssistantPlugin::get()->label(fn (): string => auth()->user()->name);
    auth()->logout();
    $this->get(Filament::getCurrentPanel()->getLoginUrl())->assertOk()->assertDontSee('sla-open', false);
});

it('has every text in French and Arabic', function (string $locale) {
    $files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__))), '~/(src|resources/views)/.*\.php$~');
    $texts = collect(iterator_to_array($files, false))->reject(fn (SplFileInfo $file): bool => str_contains($file->getPathname(), '/vendor/'))->flatMap(function (SplFileInfo $file): array {
        preg_match_all("/(?:__|trans_choice)\('((?:[^'\\\\]|\\\\.)*)'/u", file_get_contents($file->getPathname()), $matches);

        return $matches[1];
    })->unique();
    $translated = json_decode(file_get_contents(dirname(__DIR__)."/lang/{$locale}.json"), true, flags: JSON_THROW_ON_ERROR);

    expect($texts->count())->toBeGreaterThan(80)->and($texts->diff(array_keys($translated))->values()->all())->toBe([]);

    foreach ($translated as $text => $translation) {
        preg_match_all('/:[a-z]+/', explode('|', $text)[0], $names);
        foreach ($names[0] as $name) {
            expect($translation)->toContain($name);
        }
    }
})->with(['fr', 'ar']);

it('counts in English when the app falls back to another language', function () {
    app()->setFallbackLocale('ar');

    expect(trans_choice('Worked :seconds s · :count step|Worked :seconds s · :count steps', 2, ['seconds' => 3]))->toBe('Worked 3 s · 2 steps');
});
