<?php

use App\Ai\Assistant;
use App\Ai\MessageLanguage;
use App\Ai\PanelEngine;
use App\Filament\Resources\Notes\Pages\EditNote;
use App\Filament\Resources\Notes\Pages\ViewNote;
use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\Pages\ViewTask;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\AssistantRequest;
use App\Models\CompanyNote;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Responses\Data\ToolCall;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Slimani\Assistant\Livewire\AssistantPanel;
use Slimani\Assistant\PageTools;
use Slimani\Assistant\Support\OpenPage;
use Slimani\Assistant\Support\PageSession;
use Slimani\Assistant\Support\Resources;
use Slimani\Assistant\Support\TextDiff;

beforeEach(function () {
    config(['assistant.enabled' => true, 'assistant.engine' => 'api', 'ai.providers.gemini.key' => 'test']);
    Filament::setCurrentPanel('admin');
    $this->actingAs(User::factory()->create());
});

function openOn(Testable $page, array $selected = [], string $url = 'https://site.test/admin/here'): PageSession
{
    return PageSession::start('1', json_encode($page->snapshot), $selected, $url);
}

it('reads a table with its search and only the ticked rows', function () {
    $tasks = collect(['Call bank', 'Call client', 'Write report'])->map(fn (string $title) => Task::factory()->create(['title' => $title]));
    $page = Livewire::test(ListTasks::class);

    expect((new PageTools(openOn($page)))->read()['rows_total'])->toBe(3)
        ->and((new PageTools(openOn($page, [(string) $tasks[2]->id])))->read()['rows'][0])->toMatchArray(['id' => $tasks[2]->id, 'Title' => 'Write report'])
        ->and((new PageTools(openOn($page->searchTable('Call'))))->read()['rows_total'])->toBe(2);
});

it('refuses a page state that was changed in the browser', function () {
    $state = Livewire::test(ListTasks::class)->snapshot;
    $state['data']['tableSearch'] = 'changed';

    expect(fn () => OpenPage::fromSnapshot(json_encode($state)))->toThrow(Exception::class);
});

it('never gives a credential of a note to the AI', function () {
    $note = CompanyNote::factory()->create(['title' => 'Hosting', 'blocks' => [
        ['type' => 'credential', 'data' => ['label' => 'cPanel', 'username' => 'root-user', 'password' => 'hunter2-secret', 'url' => 'https://panel.example']],
        ['type' => 'secret', 'data' => ['label' => 'Key', 'value' => 'sk-very-secret']],
    ]]);

    // Even while he has unlocked them on the screen.
    ViewNote::unlockSecrets();

    foreach ([ViewNote::class, EditNote::class] as $class) {
        $session = openOn(Livewire::test($class, ['record' => $note->getRouteKey()]));
        $read = json_encode((new PageTools($session))->read());

        expect($read)->not->toContain('error')->toContain('Kind')->not->toContain('hunter2')->not->toContain('root-user')->not->toContain('sk-very')
            // Nor in clear in the cache while the answer is written.
            ->and(Cache::get('filament-assistant.page.1'))->not->toContain('Hosting');
    }
});

it('reads unsaved values and fills with real options', function () {
    $project = Project::factory()->create(['name' => 'Harbour site']);
    $session = openOn(Livewire::test(CreateTask::class)->fillForm(['title' => 'Not saved']));
    $tools = new PageTools($session);
    $title = collect($tools->read()['fields'])->firstWhere('field', 'title');
    $result = $tools->fill([['field' => 'project_id', 'value' => 'harbour'], ['field' => 'priority', 'value' => 'high'], ['field' => 'due_at', 'value' => '2027-01-05'], ['field' => 'colour', 'value' => 'red']]);
    $reply = $session->pull();

    expect($title['value'])->toBe('Not saved')->and($title['required'])->toBeTrue()
        ->and($result['filled'])->toHaveCount(3)->and($result['problems'])->toHaveCount(1)
        ->and(collect($reply->actions[0]['fields'])->pluck('value', 'path')->all())->toEqual(['data.project_id' => $project->id, 'data.priority' => 'high', 'data.due_at' => '2027-01-05'])
        ->and($reply->actions[0]['path'])->toBe('/admin/here')
        ->and($session->pull()->actions)->toBe([]);
});

it('asks which one instead of guessing', function () {
    Project::factory()->create(['name' => 'Harbour site']);
    Project::factory()->create(['name' => 'Harbour app']);
    $tools = new PageTools(openOn(Livewire::test(CreateTask::class)));

    expect($tools->fill([['field' => 'project_id', 'value' => 'harbour']])['problems'][0])->toContain('Harbour app')
        ->and($tools->open('projects', 'harbour')['matches'])->toHaveCount(2)
        ->and($tools->open('spaceships')['pages'])->toContain('tasks');
});

it('proposes texts to accept and only for text fields', function () {
    $session = openOn(Livewire::test(CreateTask::class)->fillForm(['title' => 'Call teh client']));
    $result = (new PageTools($session))->suggest([['field' => 'title', 'text' => 'Call the client'], ['field' => 'priority', 'text' => 'High']]);

    expect($result['proposed'])->toBe(['Title'])->and($result['problems'])->toHaveCount(1)
        ->and($session->pull()->blocks[0]['changes'][0]['diff'])->toBe([['same', 'Call '], ['old', 'teh '], ['new', 'the '], ['same', 'client']])
        ->and(TextDiff::words('same', 'same'))->toBe([['same', 'same']]);
});

it('sums up a table with counted numbers', function () {
    Task::factory()->count(2)->create(['priority' => 'high', 'due_at' => now()]);
    $late = Task::factory()->create(['title' => 'No date', 'priority' => 'low', 'due_at' => null]);
    $session = openOn(Livewire::test(ListTasks::class));
    (new PageTools($session))->summary();
    $blocks = collect($session->pull()->blocks)->keyBy('type');
    $gap = collect($blocks['insights']['gaps'])->first(fn (array $gap): bool => $gap['records'][0]['label'] === 'No date');

    expect($blocks['stats']['items'][0]['value'])->toBe('3')
        ->and(collect($blocks['insights']['groups'])->pluck('parts')->flatten(1)->pluck('count', 'label')->all())->toMatchArray(['High' => 2, 'Low' => 1])
        ->and($gap['records'][0]['url'])->toBe(TaskResource::getUrl('edit', ['record' => $late]));
});

it('sends every message to the AI, which works on the open page', function () {
    Assistant::fake([
        new ToolCall('c1', 'show_table_summary', []), 'One task has no date.',
        new ToolCall('c2', 'open_page', ['page' => 'tasks', 'mode' => 'create', 'fields' => [['field' => 'title', 'value' => 'Call, now']]]), 'The form is ready.',
    ]);
    Task::factory()->count(2)->create(['priority' => 'high']);
    $page = json_encode(Livewire::test(ListTasks::class)->snapshot);
    $panel = Livewire::test(AssistantPanel::class)->call('ask', 'sum up this table', $page, [], 'https://site.test/admin/tasks');

    expect(AssistantRequest::sole()->prompt)->toBe('sum up this table');
    $panel->call('poll')->assertSee('One task has no date.')->assertSee('sla-stats', false)->assertDispatched('sla-answered', actions: []);

    $panel->call('ask', 'new task call, now', $page, [], 'https://site.test/admin/tasks')->call('poll')->assertSee('The form is ready.')
        ->assertDispatched('sla-answered', actions: [['type' => 'open', 'url' => TaskResource::getUrl('create'), 'fill' => [['field' => 'title', 'value' => 'Call, now']]]]);
    expect(Task::count())->toBe(2)->and(cache()->get('assistant:answering'))->toBeNull();

    $actions = $panel->instance()->fillOpened([['field' => 'title', 'value' => 'Call, now']], json_encode(Livewire::test(CreateTask::class)->snapshot), TaskResource::getUrl('create'));
    expect($actions[0]['fields'][0])->toMatchArray(['path' => 'data.title', 'value' => 'Call, now']);
});

it('says so when the AI is not connected, and never answers a visitor', function () {
    config(['assistant.enabled' => false]);
    app()->detectEnvironment(fn (): string => 'local');
    Livewire::test(AssistantPanel::class)->call('ask', 'how many')->assertSee('The AI is not connected on this site.');
    expect(AssistantRequest::count())->toBe(0);

    auth()->logout();
    Livewire::test(AssistantPanel::class)->assertForbidden();
});

it('names the language to answer in', function (string $message, string $language) {
    expect(MessageLanguage::remind($message))->toBe("{$message}\n\n(Answer in {$language}.)");
})->with([
    ['What should I deal with first today?', 'English'],
    ['Quelles tâches sont en retard ?', 'French'],
    ['ما الذي ينقص في هذا النموذج؟', 'the language and script of this message'],
    ['wach kayen lyoum?', 'the language and script of this message'],
]);

it('keeps conversations', function () {
    Assistant::fake(['Hello there.']);
    $panel = Livewire::test(AssistantPanel::class)->call('ask', 'hi')->call('poll')->assertSee('Hello there.');
    $first = $panel->get('current');
    $panel->call('start')->assertDontSee('Hello there.')->call('choose', $first)->assertSee('Hello there.')->call('forget', $first)->assertSet('current', '');
});

it('shows what was saved, with only the buttons this user may use', function () {
    $task = Task::factory()->create(['title' => 'Call bank']);
    $block = PageTools::saved(OpenPage::fromSnapshot(json_encode(Livewire::test(ViewTask::class, ['record' => $task->getRouteKey()])->snapshot)))->blocks[0];

    expect($block['type'])->toBe('record')->and($block['title'])->toBe('Call bank')
        ->and(array_column($block['links'], 'url'))->toBe([
            TaskResource::getUrl('view', ['record' => $task]), TaskResource::getUrl('edit', ['record' => $task]), TaskResource::getUrl(),
        ]);
});

it('gives buttons for what an answer names', function () {
    $old = Project::factory()->create(['name' => 'Harbour site', 'created_at' => now()->subDay()]);
    Task::factory()->create(['title' => 'Call bank', 'project_id' => $old->id]);

    expect(array_column((new Resources)->mentioned('Added “Call bank” to Harbour site.', now()->subMinute()), 'label'))->toBe(['Call bank', 'Harbour site']);
});

it('has every text in French and Arabic', function (string $locale) {
    $package = base_path('packages/filament-assistant');
    $texts = fn (array $files) => collect($files)->flatMap(function ($file): array {
        preg_match_all("/(?:__|trans_choice)\('((?:[^'\\\\]|\\\\.)*)'/u", is_string($file) ? File::get($file) : $file->getContents(), $matches);

        return $matches[1];
    })->unique();
    $plugin = $texts([...File::allFiles("{$package}/src"), ...File::allFiles("{$package}/resources/views")]);
    $translated = File::json("{$package}/lang/{$locale}.json");

    expect($plugin->count())->toBeGreaterThan(60)
        ->and($plugin->diff(array_keys($translated))->values()->all())->toBe([])
        ->and($texts([app_path('Ai/PanelEngine.php')])->diff(array_keys(File::json(lang_path("{$locale}.json"))))->values()->all())->toBe([]);

    foreach ($translated as $text => $translation) {
        preg_match_all('/:[a-z]+/', explode('|', $text)[0], $names);
        foreach ($names[0] as $name) {
            expect($translation)->toContain($name);
        }
    }

    app()->setLocale($locale);
    expect((new PanelEngine)->suggestions(null))->toHaveCount(3);
})->with(['fr', 'ar']);
