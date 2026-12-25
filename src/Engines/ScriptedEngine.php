<?php

namespace Slimani\Assistant\Engines;

use Filament\Forms\Components\Field;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Number;
use Slimani\Assistant\Reply;
use Slimani\Assistant\Support\FieldValue;
use Slimani\Assistant\Support\OpenPage;
use Slimani\Assistant\Support\Proofreader;
use Slimani\Assistant\Support\Resources;

/** No AI: fixed phrases run the same tools an AI engine will call. For trying the plugin and for its tests. */
class ScriptedEngine implements Engine
{
    public function reply(string $message, ?OpenPage $page, Resources $resources): Reply
    {
        $text = trim($message);
        $is = function (string $pattern) use ($text): ?array {
            return preg_match("/^(?:{$pattern})[.!?]*$/ui", $text, $match) ? array_slice($match, 1) : null;
        };

        $reply = match (true) {
            $is('help|aide|\?') !== null => $this->help($page),
            ($m = $is('(?:new|create|add|nouveau|nouvelle|ajoute)\s+(?:an?\s+|une?\s+)?(.+?)(?:\s*[:]\s*|\s+with\s+|\s+avec\s+)(.+=.+)')) !== null => $this->create($resources, $m[0], $m[1]),
            ($m = $is('(?:new|create|add|nouveau|nouvelle|ajoute)\s+(?:an?\s+|une?\s+)?(.+)')) !== null => $this->create($resources, $m[0]),
            ($m = $is('fill\s*:\s*(.+)')) !== null => $this->fill($page, $m[0]),
            ($m = $is('(?:set|change|mets)\s+(.+?)\s+(?:to|=|à)\s+(.+)')) !== null => $this->fill($page, "{$m[0]}={$m[1]}"),
            $is('(?:what is this|read|read (?:this|the) (?:page|form|table)|lis|résume|summary|summari[sz]e(?: this)?)') !== null => $this->read($page),
            ($m = $is('(?:total|sum|somme)(?:\s+(?:of|de|du))?\s+(.+)')) !== null => $this->total($page, $m[0]),
            $is('(?:count|how many|combien)(?: rows| lignes)?') !== null => $this->count($page),
            $is('(?:what is missing|what\'?s missing|missing|qu\'?est-ce qui manque)') !== null => $this->missing($page),
            $is('(?:proofread|check spelling|fix(?: the)? (?:text|spelling|mistakes)|corrige)(?: this)?(?: page| form)?') !== null => $this->proofread($page),
            $is('(?:refresh|reload|actualise)') !== null => Reply::make('Refreshed. Filters and page stay as they were.')->refresh(),
            $is('(?:save|save it|enregistre)') !== null => $this->save($page),
            $is('saved') !== null => $this->saved($page, $resources),
            ($m = $is('(?:open|go to|show|ouvre)\s+(?:the\s+|les?\s+|la\s+)?(.+)')) !== null => $this->open($resources, $m[0]),
            ($m = $is('(?:find|search|cherche)\s+(.+)')) !== null => $this->find($resources, $m[0]),
            default => Reply::unsure('This is the version without AI: it only knows fixed phrases. Try one of these.')->buttons(array_column($this->suggestions($page), 'send')),
        };

        foreach ($reply->actions as $action) {
            $reply->step(match ($action['type']) {
                'open' => 'Opened '.parse_url($action['url'], PHP_URL_PATH),
                'fill' => 'Filled '.count($action['fields']).' field(s) in the open form',
                'submit' => 'Pressed the form’s save button',
                default => 'Refreshed the open page',
            });
        }

        return $reply;
    }

    public function suggestions(?OpenPage $page): array
    {
        $resources = (new Resources)->all();
        $creatable = fn (?string $resource): bool => $resource !== null && $resource::hasPage('create') && $resource::canCreate();
        $current = $page?->resource();
        $create = $creatable($current) ? $current : $resources->first($creatable);
        $new = $create === null ? null : ['heroicon-o-plus', "New {$create::getModelLabel()}", 'Open the form', "new {$create::getModelLabel()}"];
        $first = $resources->first();

        return array_map(fn (array $item): array => array_combine(['icon', 'title', 'hint', 'send'], $item), array_values(array_filter(match (true) {
            $page?->hasTable() => [
                ['heroicon-o-table-cells', 'Read this table', 'With your search and filters', 'read this table'],
                ['heroicon-o-calculator', 'How many?', 'Count the rows, or the ticked ones', 'how many'],
                $new,
                ['heroicon-o-arrow-path', 'Refresh', 'Without losing your filters', 'refresh'],
            ],
            $page?->hasForm() => [
                ['heroicon-o-pencil', 'Proofread', 'Check the texts of this form', 'proofread'],
                ['heroicon-o-exclamation-circle', 'What is missing?', 'Required fields still empty', 'what is missing'],
                ['heroicon-o-document-text', 'Read this form', 'Including unsaved changes', 'read this form'],
            ],
            $page?->record() !== null => [
                ['heroicon-o-document-text', 'Read this page', 'Everything shown here', 'read this page'],
                $new,
            ],
            default => [
                $first === null ? null : ['heroicon-o-folder-open', "Open {$first::getPluralModelLabel()}", 'Go straight to the list', "open {$first::getPluralModelLabel()}"],
                $new,
                ['heroicon-o-question-mark-circle', 'What can you do?', 'The phrases I understand', 'help'],
            ],
        })));
    }

    private function help(?OpenPage $page): Reply
    {
        return Reply::make('What I understand without AI:')->fields('Phrases', [
            ['label' => 'Any page', 'value' => 'open <list> · find <text> · new <item> · refresh'],
            ['label' => 'Create', 'value' => 'new <item>: <field>=<value>, <field>=<value>'],
            ['label' => 'On a table', 'value' => 'read this table · how many · total <column> (ticked rows only, if any)'],
            ['label' => 'On a form', 'value' => 'set <field> to <value> · what is missing · proofread · save it'],
        ])->buttons(array_column($this->suggestions($page), 'send'));
    }

    private function read(?OpenPage $page): Reply
    {
        if ($page === null) {
            return Reply::unsure('I do not see a page I can read here.');
        }

        if ($page->hasTable()) {
            $columns = $page->columns()->take(3);
            $total = $page->rows()->count();
            $rows = $page->rows()->limit(8)->get()->map(fn (Model $record): array => [
                'cells' => $columns->map(fn ($column): string => $page->cell($column, $record))->values()->all(),
                'url' => $this->url($page, $record),
            ])->all();

            return Reply::make($page->selectedCount() ? "The {$total} rows you ticked in {$page->title()}:" : "{$page->title()}: {$total} rows with your current search and filters.")
                ->step("Read {$page->title()} with its search and filters")->step("Counted {$total} rows, showed ".count($rows))
                ->table($columns->map(fn ($column): string => OpenPage::plain($column->getLabel()))->values()->all(), $rows, $total > 8 ? 'and '.($total - 8).' more' : null)->view([$this->back($page)]);
        }

        if ($page->hasForm()) {
            return Reply::make('Including what you typed and did not save yet:')->step("Read the form {$page->title()}")->fields($page->title(), $page->fields()->map(fn (Field $field): array => [
                'label' => OpenPage::plain($field->getLabel()),
                'value' => filled($value = $page->fieldValue($field)) ? $value : '—',
                'state' => $field->isRequired() && blank($field->getRawState()) ? 'missing' : '',
            ])->values()->all());
        }

        $entries = $page->entries();

        return $entries === [] ? Reply::make("{$page->title()} has nothing I can read yet.") : Reply::make()->step("Read {$page->title()}")->fields($page->title(), $entries)
            ->view($page->resource() && $page->record() ? (new Resources)->recordLinks($page->resource(), $page->record()) : [$this->back($page)]);
    }

    private function total(?OpenPage $page, string $label): Reply
    {
        if (! $page?->hasTable()) {
            return Reply::unsure('Open a table first.');
        }

        $column = $page->column($label);

        if ($column === null) {
            return Reply::unsure("There is no column “{$label}” here. Columns: ".$page->columns()->map(fn ($column): string => OpenPage::plain($column->getLabel()))->implode(', ').'.');
        }

        $total = $page->total($column);
        $name = OpenPage::plain($column->getLabel());

        return $total === null
            ? Reply::make("{$name} is not a number, so it has no total.")
            : Reply::make()->step("Added up {$name} on every matching row")->stats([
                ['label' => "Total {$name}", 'value' => Number::format($total['sum'], maxPrecision: 2), 'hint' => $page->selectedCount() ? 'ticked rows only' : 'all filtered rows'],
                ['label' => 'Rows', 'value' => (string) $total['count']],
            ])->view([$this->back($page)]);
    }

    private function count(?OpenPage $page): Reply
    {
        return $page?->hasTable()
            ? Reply::make()->stats([['label' => $page->title(), 'value' => (string) $page->rows()->count(), 'hint' => $page->selectedCount() ? 'ticked' : 'with your search and filters']])->view([$this->back($page)])
            : Reply::unsure('Open a table first.');
    }

    private function missing(?OpenPage $page): Reply
    {
        if (! $page?->hasForm()) {
            return Reply::unsure('Open a form first.');
        }

        $missing = $page->missingFields();

        return $missing->isEmpty()
            ? Reply::make('Nothing required is missing.')->buttons(['save it'])
            : Reply::make()->fields('Still required', $missing->map(fn (Field $field): array => ['label' => OpenPage::plain($field->getLabel()), 'value' => 'empty', 'state' => 'missing'])->values()->all());
    }

    private function proofread(?OpenPage $page): Reply
    {
        if (! $page?->hasForm()) {
            return Reply::unsure('Open a form first.');
        }

        $changes = $page->textFields()
            ->map(fn (Field $field, string $path): array => ['path' => $path, 'label' => OpenPage::plain($field->getLabel()), 'old' => (string) $field->getRawState()])
            ->map(fn (array $change): array => [...$change, 'new' => Proofreader::fix($change['old'])])
            ->filter(fn (array $change): bool => $change['new'] !== $change['old'])
            ->map(fn (array $change): array => [...$change, 'diff' => Proofreader::diff($change['old'], $change['new'])])
            ->values()->all();

        return $changes === []
            ? Reply::make('No mistakes found by the simple rules. Grammar and style need the AI engine.')
            : Reply::make('I found this. Nothing is saved until you save the form.')->step("Checked {$page->textFields()->count()} text field(s)")->changes($changes);
    }

    private function fill(?OpenPage $page, string $pairs): Reply
    {
        if (! $page?->hasForm()) {
            return Reply::unsure('Open a form first, or write: new <item>: <field>=<value>');
        }

        $fill = $done = $problems = [];
        $known = false;

        // A comma only separates when another "name=" follows, so texts may contain commas.
        foreach (preg_split('/,\s*(?=[^,=]+=)/u', $pairs) ?: [] as $pair) {
            [$label, $typed] = array_pad(explode('=', $pair, 2), 2, '');
            $field = $page->field(trim($label));

            if ($field === null) {
                $problems[] = 'There is no field “'.trim($label).'” here.';

                continue;
            }

            $known = true;
            [$value, $problem] = FieldValue::read($field, trim($typed));

            if ($problem !== null) {
                $problems[] = $problem;

                continue;
            }

            $fill[] = ['path' => $field->getStatePath(), 'value' => $value, 'live' => $field->isLive() || $field->isLiveOnBlur()];
            $done[] = ['label' => OpenPage::plain($field->getLabel()), 'value' => trim($typed), 'state' => 'done'];
        }

        // Fields that change others go first.
        usort($fill, fn (array $a, array $b): int => $b['live'] <=> $a['live']);

        $reply = Reply::make();
        $reply->understood = $done !== [] || $known;
        $done === [] ?: $reply->fields('Filled in, not saved yet', $done)->fill($fill);
        $problems === [] ?: $reply->text(implode("\n", $problems));

        return $done === [] ? $reply : $reply->buttons(['what is missing', 'save it']);
    }

    private function create(Resources $resources, string $name, ?string $pairs = null): Reply
    {
        $resource = $resources->find($name);

        if ($resource === null) {
            return Reply::unsure("I do not know “{$name}” in this panel.");
        }

        if (! $resource::hasPage('create') || ! $resource::canCreate()) {
            return Reply::make("You cannot create {$resource::getModelLabel()} from a page here.");
        }

        return Reply::make("Opening a new {$resource::getModelLabel()}.")
            ->open($resource::getUrl('create'), $pairs === null ? null : "fill: {$pairs}")
            ->view([['label' => "New {$resource::getModelLabel()}", 'url' => $resource::getUrl('create'), 'icon' => 'heroicon-o-plus']]);
    }

    private function open(Resources $resources, string $name): Reply
    {
        $resource = $resources->find($name);

        if ($resource !== null) {
            return Reply::make("Opening {$resource::getPluralModelLabel()}.")->open($resource::getUrl())->view([$resources->listLink($resource)]);
        }

        $found = $resources->search($name);

        return count($found) === 1
            ? Reply::make("Opening {$found[0]['title']}.")->open($found[0]['url'])->view([['label' => $found[0]['title'], 'url' => $found[0]['url'], 'icon' => 'heroicon-o-eye']])
            : $this->results($name, $found);
    }

    private function find(Resources $resources, string $text): Reply
    {
        return $this->results($text, $resources->search($text));
    }

    /** @param  list<array{title: string, hint: string, url: string}>  $found */
    private function results(string $text, array $found): Reply
    {
        return $found === [] ? Reply::unsure("Nothing found for “{$text}”.")->step("Searched every resource for “{$text}”") : Reply::make()->step("Searched every resource for “{$text}”")->links($found);
    }

    private function save(?OpenPage $page): Reply
    {
        $method = $page?->submitMethod();

        return match (true) {
            $method === null => Reply::unsure('There is no form to save here.'),
            $page->missingFields()->isNotEmpty() => $this->missing($page),
            default => Reply::make('Saving with the form’s own button.')->submit($method, 'saved'),
        };
    }

    /** After a real save: what was saved, and where to go from there. */
    private function saved(?OpenPage $page, Resources $resources): Reply
    {
        $resource = $page?->resource();
        $record = $page?->record();

        if ($resource === null || $record === null) {
            return Reply::make('Saved.')->view($resource ? [$resources->listLink($resource)] : []);
        }

        $facts = collect($page->entries())->whenEmpty(fn () => $page->fields()
            ->map(fn (Field $field): array => ['label' => OpenPage::plain($field->getLabel()), 'value' => $page->fieldValue($field)])
            ->filter(fn (array $fact): bool => filled($fact['value']))->values());
        $title = OpenPage::plain($resource::getRecordTitle($record));

        return Reply::make()->record(
            $resource::getModelLabel(), $title, 'heroicon-o-check',
            $facts->reject(fn (array $fact): bool => $fact['value'] === $title)->take(3)->values()->all(),
            [...$resources->recordLinks($resource, $record), $resources->listLink($resource)],
        );
    }

    /** @return array{label: string, url: string, icon: string}|null */
    private function back(OpenPage $page): ?array
    {
        return $page->url() === null ? null : ['label' => "Open {$page->title()}", 'url' => $page->url(), 'icon' => 'heroicon-o-arrow-top-right-on-square'];
    }

    private function url(OpenPage $page, Model $record): ?string
    {
        $resource = $page->resource();

        return match (true) {
            $resource === null || ! $record instanceof ($resource::getModel()) => null,
            $resource::hasPage('view') && $resource::canView($record) => $resource::getUrl('view', ['record' => $record]),
            $resource::hasPage('edit') && $resource::canEdit($record) => $resource::getUrl('edit', ['record' => $record]),
            default => null,
        };
    }
}
