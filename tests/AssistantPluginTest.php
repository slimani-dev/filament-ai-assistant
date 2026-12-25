<?php

use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\Pages\ViewTask;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Slimani\Assistant\Engines\ScriptedEngine;
use Slimani\Assistant\Livewire\AssistantPanel;
use Slimani\Assistant\Support\OpenPage;
use Slimani\Assistant\Support\Proofreader;
use Slimani\Assistant\Support\Resources;

beforeEach(function () {
    config(['assistant.enabled' => true, 'ai.providers.gemini.key' => 'test']);
    $this->actingAs(User::factory()->create());
});

function seen(Testable $page, array $selected = []): ?OpenPage
{
    return OpenPage::fromSnapshot(json_encode($page->snapshot), $selected);
}

function says(string $message, ?OpenPage $page = null)
{
    return (new ScriptedEngine)->reply($message, $page, new Resources);
}

it('reads a table with its search and only the ticked rows', function () {
    $tasks = collect(['Call bank', 'Call client', 'Write report'])->map(fn (string $title) => Task::factory()->create(['title' => $title]));
    $page = Livewire::test(ListTasks::class);

    expect(seen($page)->rows()->count())->toBe(3)
        ->and(seen($page, [(string) $tasks[2]->id])->rows()->pluck('title')->all())->toBe(['Write report'])
        ->and(seen($page->searchTable('Call'))->rows()->count())->toBe(2);
});

it('refuses a page state that was changed in the browser', function () {
    $state = Livewire::test(ListTasks::class)->snapshot;
    $state['data']['tableSearch'] = 'changed';

    expect(fn () => OpenPage::fromSnapshot(json_encode($state)))->toThrow(Exception::class);
});

it('reads unsaved values and finds what to fill', function () {
    $project = Project::factory()->create(['name' => 'Harbour site']);
    $page = Livewire::test(CreateTask::class)->fillForm(['title' => 'Not saved']);
    $reply = says('fill: project=harbour, priority=high, due date=2027-01-05', seen($page));

    expect(seen($page)->fieldValue(seen($page)->field('title')))->toBe('Not saved')
        ->and(collect($reply->actions[0]['fields'])->pluck('value', 'path')->all())
        ->toEqual(['data.project_id' => $project->id, 'data.priority' => 'high', 'data.due_at' => '2027-01-05']);
});

it('asks which one instead of guessing', function () {
    Project::factory()->create(['name' => 'Harbour site']);
    Project::factory()->create(['name' => 'Harbour app']);
    $reply = says('set project to harbour', seen(Livewire::test(CreateTask::class)));

    expect($reply->actions)->toBe([])->and($reply->blocks[0]['text'])->toContain('Which one for “Project”?');
});

it('opens the form and carries the values over', function () {
    expect(says('new task: title=Call, now, priority=high')->actions[0])
        ->toBe(['type' => 'open', 'url' => TaskResource::getUrl('create'), 'then' => 'fill: title=Call, now, priority=high']);
});

it('corrects text but leaves addresses alone', function () {
    expect(Proofreader::fix('i recieve teh teh file , see https://x.test/teh'))->toBe('I receive the file, see https://x.test/teh')
        ->and(Proofreader::fix('Costs 12 345.00 DA, node.js v2.1'))->toBe('Costs 12 345.00 DA, node.js v2.1');
});

it('keeps conversations and never answers a visitor', function () {
    $panel = Livewire::test(AssistantPanel::class)->call('ask', 'help')->assertSee('Phrases');
    $first = $panel->get('current');
    $panel->call('start')->assertDontSee('Phrases')->call('choose', $first)->assertSee('Phrases')->call('forget', $first)->assertSet('current', '');

    auth()->logout();
    Livewire::test(AssistantPanel::class)->assertForbidden();
});

it('shows what was saved, with only the buttons this user may use', function () {
    $task = Task::factory()->create(['title' => 'Call bank']);
    $block = says('saved', seen(Livewire::test(ViewTask::class, ['record' => $task->getRouteKey()])))->blocks[0];

    expect($block['type'])->toBe('record')->and($block['title'])->toBe('Call bank')
        ->and(array_column($block['links'], 'url'))->toBe([
            TaskResource::getUrl('view', ['record' => $task]), TaskResource::getUrl('edit', ['record' => $task]), TaskResource::getUrl(),
        ]);
});

it('gives buttons for what an answer created or names', function () {
    $old = Project::factory()->create(['name' => 'Harbour site', 'created_at' => now()->subDay()]);
    Project::factory()->create(['name' => 'Other one', 'created_at' => now()->subDay()]);
    $new = Task::factory()->create(['title' => 'Call bank', 'project_id' => $old->id]);

    expect(array_column((new Resources)->mentioned('Added “Call bank” to Harbour site.', now()->subMinute()), 'label'))->toBe(['Call bank', 'Harbour site']);
});

it('sums up a table instead of repeating it', function () {
    Task::factory()->count(2)->create(['priority' => 'high', 'due_at' => now()]);
    $late = Task::factory()->create(['title' => 'No date', 'priority' => 'low', 'due_at' => null]);
    $blocks = collect(says('read this table', seen(Livewire::test(ListTasks::class)))->blocks)->keyBy('type');
    $gap = collect($blocks['insights']['gaps'])->first(fn (array $gap): bool => $gap['records'][0]['label'] === 'No date');

    expect($blocks)->not->toHaveKey('table')
        ->and($blocks['stats']['items'][0]['value'])->toBe('3')
        ->and(collect($blocks['insights']['groups'])->pluck('parts')->flatten(1)->pluck('count', 'label')->all())->toMatchArray(['High' => 2, 'Low' => 1])
        ->and($gap['records'][0]['url'])->toBe(TaskResource::getUrl('edit', ['record' => $late]));
});

it('has every text in French and Arabic', function (string $locale) {
    $package = base_path('packages/filament-assistant');
    $files = [...File::allFiles("{$package}/src"), ...File::allFiles("{$package}/resources/views")];
    $texts = collect($files)->flatMap(function ($file): array {
        preg_match_all("/(?:__|trans_choice)\('((?:[^'\\\\]|\\\\.)*)'/u", $file->getContents(), $matches);

        return $matches[1];
    })->unique();
    $translated = json_decode(file_get_contents("{$package}/lang/{$locale}.json"), true);

    expect($texts->count())->toBeGreaterThan(100)->and($texts->diff(array_keys($translated))->values()->all())->toBe([]);

    foreach ($translated as $text => $translation) {
        preg_match_all('/:[a-z]+/', explode('|', $text)[0], $names);
        foreach ($names[0] as $name) {
            expect($translation)->toContain($name);
        }
    }
})->with(['fr', 'ar']);

it('understands its own suggestions in every language', function (string $locale) {
    app()->setLocale($locale);
    Task::factory()->create(['title' => 'Call bank']);
    $engine = new ScriptedEngine;

    foreach ([Livewire::test(ListTasks::class), Livewire::test(CreateTask::class)] as $page) {
        foreach ($engine->suggestions(seen($page)) as $suggestion) {
            expect(says($suggestion['send'], seen($page))->understood)->toBeTrue($suggestion['send']);
        }
    }

    expect(says(__('help'))->understood)->toBeTrue()
        ->and(says(__('open :page', ['page' => TaskResource::getPluralModelLabel()]))->actions[0]['url'])->toBe(TaskResource::getUrl());
})->with(['en', 'fr', 'ar']);
