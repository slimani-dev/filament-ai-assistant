<?php

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Slimani\AiAssistant\PageTools;
use Slimani\AiAssistant\Support\OpenPage;
use Slimani\AiAssistant\Support\PageSession;
use Slimani\AiAssistant\Support\TextDiff;
use Slimani\AiAssistant\Tests\Fixtures\Models\Ticket;
use Slimani\AiAssistant\Tests\Fixtures\Models\User;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages\CreateTicket;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages\EditTicket;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages\ListTickets;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\Pages\ViewTicket;
use Slimani\AiAssistant\Tests\Fixtures\Resources\Tickets\TicketResource;

it('reads a table with its search and only the ticked rows', function () {
    $tickets = collect(['Call bank', 'Call client', 'Write report'])->map(fn (string $title) => Ticket::query()->create(['title' => $title]));
    $page = Livewire::test(ListTickets::class);

    expect((new PageTools(openOn($page)))->read()['rows_total'])->toBe(3)
        ->and((new PageTools(openOn($page, [(string) $tickets[2]->id])))->read()['rows'][0])->toMatchArray(['id' => $tickets[2]->id, 'Title' => 'Write report'])
        ->and((new PageTools(openOn($page->searchTable('Call'))))->read()['rows_total'])->toBe(2);
});

it('gives a tool the state of a field, never of a secret', function () {
    $owner = User::query()->create(['name' => 'Ali', 'email' => 'ali@example.com']);
    $ticket = Ticket::query()->create(['title' => 'Hosting', 'owner_id' => $owner->id, 'api_token' => 'very-hidden']);
    $tools = new PageTools(openOn(Livewire::test(EditTicket::class, ['record' => $ticket->id])->set('data.title', 'Typed')));

    expect($tools->state('owner_id'))->toEqual($owner->id)->and($tools->state('data.title'))->toBe('Typed')
        ->and($tools->state('api_token'))->toBeNull()->and($tools->state('titel'))->toBeNull()
        ->and($tools->set('api_token', 'x'))->toHaveKey('error')->and($tools->set('titel', 'x'))->toHaveKey('error')->and($tools->set('title', 'New'))->toHaveKey('filled');
});

it('refuses a page state that was changed in the browser', function () {
    $state = Livewire::test(ListTickets::class)->snapshot;
    $state['data']['tableSearch'] = 'changed';

    expect(fn () => OpenPage::fromSnapshot(json_encode($state)))->toThrow(Exception::class);
});

it('never reads secrets, or a page this user may not open', function () {
    $ticket = Ticket::query()->create(['title' => 'Hosting', 'api_token' => 'very-hidden']);

    foreach ([ViewTicket::class, EditTicket::class] as $class) {
        $read = json_encode((new PageTools(openOn(Livewire::test($class, ['record' => $ticket->id]))))->read());
        expect($read)->toContain('Hosting')->not->toContain('very-hidden')->and(Cache::get('filament-ai-assistant.page.1'))->not->toContain('Hosting');
    }

    $page = Livewire::test(EditTicket::class, ['record' => $ticket->id]);
    $ticket->update(['title' => 'Locked']);
    expect((new PageTools(openOn($page)))->read())->toHaveKey('error');
});

it('reads unsaved values and fills with real options', function () {
    $owner = User::query()->create(['name' => 'Amine', 'email' => 'amine@example.com']);
    $session = openOn(Livewire::test(CreateTicket::class)->fillForm(['title' => 'Not saved']));
    $tools = new PageTools($session);
    $title = collect($tools->read()['fields'])->firstWhere('field', 'title');
    $result = $tools->fill([['field' => 'owner', 'value' => 'amine'], ['field' => 'priority', 'value' => 'high'], ['field' => 'due_at', 'value' => '2027-01-05'], ['field' => 'colour', 'value' => 'red']]);
    $reply = $session->pull();

    expect($title['value'])->toBe('Not saved')->and($title['required'])->toBeTrue()
        ->and($result['filled'])->toHaveCount(3)->and($result['problems'])->toHaveCount(1)
        ->and(collect($reply->actions[0]['fields'])->pluck('value', 'path')->all())->toEqual(['data.owner_id' => $owner->id, 'data.priority' => 'high', 'data.due_at' => '2027-01-05'])
        ->and($session->pull()->actions)->toBe([]);
});

it('tells what was changed and not saved, and proposes instead of overwriting', function () {
    $ticket = Ticket::query()->create(['title' => 'Call bank', 'priority' => 'low']);
    $page = Livewire::test(EditTicket::class, ['record' => $ticket->id])->fillForm(['title' => 'Call the bank']);
    $session = PageSession::start('1', json_encode($page->snapshot), [], 'https://site.test/admin/here', [], ['data.title' => 'Call bank', 'data.priority' => 'low']);

    expect((new PageTools($session))->overview()['unsaved_changes'])->toBe([['field' => 'title', 'label' => 'Title', 'before' => 'Call bank']])
        ->and(PageTools::keptReply($session->page(), [['path' => 'data.title', 'value' => 'Yours']])->blocks[1]['changes'][0])->toMatchArray(['old' => 'Call the bank', 'new' => 'Yours']);
});

it('proposes corrected texts, plain and rich', function () {
    $ticket = Ticket::query()->create(['title' => 'Call teh client', 'body' => '<p>Some <strong>bold</strong> text.</p>']);
    $session = openOn(Livewire::test(EditTicket::class, ['record' => $ticket->id]));
    $result = (new PageTools($session))->suggest([['field' => 'title', 'text' => 'Call the client'], ['field' => 'body', 'text' => '<p>Some <strong>bold</strong> words.</p>'], ['field' => 'priority', 'text' => 'High']]);
    $changes = $session->pull()->blocks[0]['changes'];

    expect($result['proposed'])->toBe(['Title', 'Body'])->and($result['problems'])->toHaveCount(1)
        ->and($changes[0]['diff'])->toBe([['same', 'Call '], ['old', 'teh '], ['new', 'the '], ['same', 'client']])
        ->and($changes[1]['diff'])->toBe([['same', 'Some bold '], ['old', 'text.'], ['new', 'words.']])
        ->and(TextDiff::words('same', 'same'))->toBe([['same', 'same']]);
});

it('sums up a table with counted numbers', function () {
    foreach ([['A', 'high', 10, now()], ['B', 'high', 20, now()], ['No date', 'low', 5, null]] as [$title, $priority, $price, $due]) {
        Ticket::query()->create(['title' => $title, 'priority' => $priority, 'price' => $price, 'due_at' => $due]);
    }

    $session = openOn(Livewire::test(ListTickets::class));
    $result = (new PageTools($session))->summary();
    $blocks = collect($session->pull()->blocks)->keyBy('type');

    expect($result['rows'])->toBe(3)->and($blocks['stats']['items'][1])->toMatchArray(['label' => 'Total Price', 'value' => '35'])
        ->and(collect($blocks['insights']['groups'])->pluck('parts')->flatten(1)->pluck('count', 'label')->all())->toMatchArray(['High' => 2, 'Low' => 1])
        ->and($blocks['insights']['gaps'][0]['records'][0]['label'])->toBe('No date');
});

it('works the table by the names on the screen, and the controls of the page itself', function () {
    $session = openOn(Livewire::test(ListTickets::class));
    $tools = new PageTools($session);
    $page = $tools->overview();
    $result = $tools->changeView([['control' => 'Priority', 'value' => 'High'], ['control' => 'search', 'value' => 'bank'], ['control' => 'sort', 'value' => 'Title desc'], ['control' => 'layout', 'value' => 'board']]);

    expect(array_keys($page['controls']))->toContain('search', 'sort', 'Priority', 'layout')->and($page['opening_hours'])->toBe('9 to 5')
        ->and($result)->not->toHaveKey('problems')
        ->and(collect($session->pull()->actions)->pluck('value')->all())->toBe(['high', 'bank', 'title:desc', 'board']);
});

it('works the page in the middle of an answer and reads the result', function () {
    config(['queue.default' => 'database']);
    Ticket::query()->create(['title' => 'Call bank']);
    Ticket::query()->create(['title' => 'Paint wall']);
    $session = openOn(Livewire::test(ListTickets::class));

    // The browser, answering at once.
    Event::listen(KeyWritten::class, function (KeyWritten $event) use ($session): void {
        if (str_ends_with($event->key, '.live')) {
            $todo = $session->takeActions();
            $session->done($todo['id'], json_encode(Livewire::test(ListTickets::class)->set($todo['actions'][0]['key'], $todo['actions'][0]['value'])->snapshot), [], 'https://site.test/admin/tickets', []);
        }
    });

    $result = (new PageTools($session))->changeView([['control' => 'search', 'value' => 'bank']]);

    expect($result['page_now']['rows_total'])->toBe(1)->and($session->pull()->actions)->toBe([]);
});

it('reads, opens and links other pages, with the permissions of the user', function () {
    $ticket = Ticket::query()->create(['title' => 'Call bank', 'api_token' => 'very-hidden']);
    Ticket::query()->create(['title' => 'Call client']);
    $session = openOn(Livewire::test(ListTickets::class));
    $tools = new PageTools($session);

    expect($tools->lookUp('tickets', search: 'bank')['rows'][0]['Title'])->toBe('Call bank')
        ->and(json_encode($tools->lookUp('tickets', 'Call bank')))->toContain('Call bank')->not->toContain('very-hidden')
        ->and($tools->open('tickets', 'call')['matches'])->toHaveCount(2)
        ->and($tools->open('spaceships')['pages'])->toBe(['tickets'])
        ->and($tools->buttons([['page' => 'tickets', 'record' => (string) $ticket->id]])['buttons_under_your_answer'])->toBe(['Ticket: Call bank']);

    $block = PageTools::saved(OpenPage::fromSnapshot(json_encode(Livewire::test(ViewTicket::class, ['record' => $ticket->id])->snapshot)))->blocks[0];
    expect($block['title'])->toBe('Call bank')->and(array_column($block['links'], 'url'))->toContain(TicketResource::getUrl('edit', ['record' => $ticket]));
});
