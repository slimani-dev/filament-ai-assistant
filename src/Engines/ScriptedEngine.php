<?php

namespace Slimani\Assistant\Engines;

use Filament\Forms\Components\Field;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ViewColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Slimani\Assistant\Reply;
use Slimani\Assistant\Support\FieldValue;
use Slimani\Assistant\Support\OpenPage;
use Slimani\Assistant\Support\Proofreader;
use Slimani\Assistant\Support\Resources;

/** No AI: fixed phrases run the same tools an AI engine will call. For trying the plugin and for its tests. */
class ScriptedEngine implements Engine
{
    private const array PHRASES = [
        'sum up this table', 'how many', 'refresh', 'proofread', 'what is missing', 'check this form', 'check this page', 'help', 'save it',
    ];

    public function reply(string $message, ?OpenPage $page, Resources $resources): Reply
    {
        $text = $this->canonical(trim($message));
        $is = function (string $pattern) use ($text): ?array {
            return preg_match("/^(?:{$pattern})[.!?؟]*$/ui", $text, $match) ? array_slice($match, 1) : null;
        };

        $reply = match (true) {
            $is('help|aide|\?') !== null => $this->help($page),
            ($m = $is('(?:new|create|add|nouveau|nouvelle|ajoute|ajouter|cr[ée]er|إضافة|اضافة|أضف|اضف)\s+(?:an?\s+|une?\s+)?(.+?)(?:\s*[:]\s*|\s+with\s+|\s+avec\s+)(.+=.+)')) !== null => $this->create($resources, $m[0], $m[1]),
            ($m = $is('(?:new|create|add|nouveau|nouvelle|ajoute|ajouter|cr[ée]er|إضافة|اضافة|أضف|اضف)\s+(?:an?\s+|une?\s+)?(.+)')) !== null => $this->create($resources, $m[0]),
            ($m = $is('fill\s*:\s*(.+)')) !== null => $this->fill($page, $m[0]),
            ($m = $is('(?:set|change|mets|mettre|غيّر|غير|اجعل)\s+(.+?)\s+(?:to|=|à|إلى|الى)\s+(.+)')) !== null => $this->fill($page, "{$m[0]}={$m[1]}"),
            $is('(?:what is this|(?:read|check|sum up|summari[sz]e)(?: (?:this|the)(?: page| form| table)?)?|lis|résume|summary|summari[sz]e(?: this)?)') !== null => $this->read($page),
            ($m = $is('(?:total|sum|somme|مجموع|إجمالي)(?:\s+(?:of|de|du))?\s+(.+)')) !== null => $this->total($page, $m[0]),
            $is('(?:count|how many|combien)(?: rows| lignes)?') !== null => $this->count($page),
            $is('(?:what is missing|what\'?s missing|missing|qu\'?est-ce qui manque)') !== null => $this->missing($page),
            $is('(?:proofread|check spelling|fix(?: the)? (?:text|spelling|mistakes)|corrige)(?: this)?(?: page| form)?') !== null => $this->proofread($page),
            $is('(?:refresh|reload|actualise)') !== null => Reply::make(__('Refreshed. Filters and page stay as they were.'))->refresh(),
            $is('(?:save|save it|enregistre)') !== null => $this->save($page),
            $is('saved') !== null => $this->saved($page, $resources),
            ($m = $is('(?:open|go to|show|ouvre|ouvrir|افتح|فتح)\s+(?:the\s+|les?\s+|la\s+)?(.+)')) !== null => $this->open($resources, $m[0]),
            ($m = $is('(?:find|search|cherche|chercher|trouve|ابحث عن|بحث عن)\s+(.+)')) !== null => $this->find($resources, $m[0]),
            default => Reply::unsure(__('This is the version without AI: it only knows fixed phrases. Try one of these.'))->buttons(array_column($this->suggestions($page), 'send')),
        };

        foreach ($reply->actions as $action) {
            $reply->step(match ($action['type']) {
                'open' => __('Opened :page', ['page' => urldecode((string) parse_url($action['url'], PHP_URL_PATH))]),
                'fill' => __('Fields filled in the open form: :count', ['count' => count($action['fields'])]),
                'submit' => __('Pressed the form’s save button'),
                default => __('Refreshed the open page'),
            });
        }

        return $reply;
    }

    /** A phrase in any language the plugin speaks, as the English one the patterns know. */
    private function canonical(string $text): string
    {
        $clean = fn (string $phrase): string => mb_strtolower(rtrim($phrase, ' .!?؟'));

        foreach (self::PHRASES as $phrase) {
            foreach (['fr', 'ar'] as $locale) {
                if ($clean($text) === $clean(__($phrase, locale: $locale))) {
                    return $phrase;
                }
            }
        }

        return $text;
    }

    public function suggestions(?OpenPage $page): array
    {
        $resources = (new Resources)->all();
        $creatable = fn (?string $resource): bool => $resource !== null && $resource::hasPage('create') && $resource::canCreate();
        $current = $page?->resource();
        $create = $creatable($current) ? $current : $resources->first($creatable);
        $new = $create === null ? null : ['heroicon-o-plus', __('New :item', ['item' => $create::getModelLabel()]), __('Open the form'), __('new :item', ['item' => $create::getModelLabel()])];
        $first = $resources->first();

        return array_map(fn (array $item): array => array_combine(['icon', 'title', 'hint', 'send'], $item), array_values(array_filter(match (true) {
            $page?->hasTable() => [
                ['heroicon-o-table-cells', __('Sum up this table'), __('How it splits, totals, what is missing'), __('sum up this table')],
                ['heroicon-o-calculator', __('How many?'), __('Count the rows, or the ticked ones'), __('how many')],
                $new,
                ['heroicon-o-arrow-path', __('Refresh'), __('Without losing your filters'), __('refresh')],
            ],
            $page?->hasForm() => [
                ['heroicon-o-pencil', __('Proofread'), __('Check the texts of this form'), __('proofread')],
                ['heroicon-o-exclamation-circle', __('What is missing?'), __('Required fields still empty'), __('what is missing')],
                ['heroicon-o-document-text', __('Check this form'), __('Ready to save?'), __('check this form')],
            ],
            $page?->record() !== null => [
                ['heroicon-o-document-text', __('Check this page'), __('What is still empty'), __('check this page')],
                $new,
            ],
            default => [
                $first === null ? null : ['heroicon-o-folder-open', __('Open :page', ['page' => $first::getPluralModelLabel()]), __('Go straight to the list'), __('open :page', ['page' => $first::getPluralModelLabel()])],
                $new,
                ['heroicon-o-question-mark-circle', __('What can you do?'), __('The phrases I understand'), __('help')],
            ],
        })));
    }

    private function help(?OpenPage $page): Reply
    {
        return Reply::make(__('What I understand without AI:'))->fields(__('Phrases'), [
            ['label' => __('Any page'), 'value' => __('open <list> · find <text> · new <item> · refresh')],
            ['label' => __('Create'), 'value' => __('new <item>: <field>=<value>, <field>=<value>')],
            ['label' => __('On a table'), 'value' => __('sum up this table · how many · total <column> (ticked rows only, if any)')],
            ['label' => __('On a form'), 'value' => __('set <field> to <value> · what is missing · proofread · save it')],
        ])->buttons(array_column($this->suggestions($page), 'send'));
    }

    private function read(?OpenPage $page): Reply
    {
        if ($page === null) {
            return Reply::unsure(__('I do not see a page I can read here.'));
        }

        return match (true) {
            $page->hasTable() => $this->readTable($page),
            $page->hasForm() => $this->readForm($page),
            default => $this->readRecord($page),
        };
    }

    /** The table is on the screen already: say what it does not show at a glance. */
    private function readTable(OpenPage $page): Reply
    {
        $total = $page->rows()->count();

        if ($total === 0) {
            return Reply::make(__('Nothing here with your current search and filters.'));
        }

        ['groups' => $groups, 'gaps' => $gaps] = $page->insights();
        $amounts = $page->amounts()->take(3)
            ->map(fn (Column $column): ?array => ($sum = $page->total($column)) === null ? null : [
                'label' => __('Total :column', ['column' => OpenPage::plain($column->getLabel())]), 'value' => Number::format($sum['sum'], maxPrecision: 2),
            ])->filter()->values()->all();
        $missing = array_map(fn (array $gap): array => [
            'label' => $gap['label'], 'count' => $gap['records']->count(),
            'records' => $gap['records']->take(4)->map(fn (Model $record): array => ['label' => $this->name($page, $record), 'url' => $this->url($page, $record, 'edit')])->all(),
        ], $gaps);

        $reply = Reply::make()->step(__('Read :page with its search and filters', ['page' => $page->title()]))
            ->stats([['label' => $page->selectedCount() ? __('Ticked') : $page->title(), 'value' => (string) $total], ...$amounts])
            ->insights($groups, $missing);

        if ($total > OpenPage::SAMPLE) {
            $reply->text(__('The split and the gaps are from the first :count rows.', ['count' => OpenPage::SAMPLE]));
        }

        return $groups === [] && $gaps === [] && $amounts === [] ? $reply->text(__('Nothing is missing, and there is nothing to group.')) : $reply;
    }

    private function readForm(OpenPage $page): Reply
    {
        $missing = $page->missingFields();
        $empty = $page->fields()->reject(fn (Field $field): bool => $field->isDisabled() || $field->isRequired() || filled($page->fieldValue($field)));
        $mistakes = $page->textFields()->filter(fn (Field $field): bool => Proofreader::fix((string) $field->getRawState()) !== trim((string) $field->getRawState()));
        $names = fn ($fields): string => $fields->map(fn (Field $field): string => OpenPage::plain($field->getLabel()))->implode(__(', '));

        $facts = array_values(array_filter([
            $missing->isEmpty() ? null : ['label' => __('Required'), 'value' => $names($missing), 'state' => 'missing'],
            $mistakes->isEmpty() ? null : ['label' => __('Text to check'), 'value' => $names($mistakes)],
            $empty->isEmpty() ? null : ['label' => __('Left empty'), 'value' => $names($empty)],
        ]));

        $reply = Reply::make($missing->isEmpty() ? __('Ready to save.') : __('Not ready to save yet.'))->step(__('Read the form :page, with your unsaved changes', ['page' => $page->title()]));
        $facts === [] ?: $reply->fields($page->title(), $facts);

        return $reply->buttons([...($mistakes->isEmpty() ? [] : [__('proofread')]), ...($missing->isEmpty() ? [__('save it')] : [])]);
    }

    private function readRecord(OpenPage $page): Reply
    {
        $empty = $page->emptyEntries();
        $links = $page->resource() && $page->record() ? (new Resources)->recordLinks($page->resource(), $page->record()) : [];

        if ($page->entries() === [] && $empty === []) {
            return Reply::unsure(__('This page has nothing I can read yet.'));
        }

        return Reply::make($empty === [] ? __('Everything is filled in here.') : __('Still empty here: :fields.', ['fields' => implode(__(', '), $empty)]))
            ->step(__('Read :page', ['page' => $page->title()]))->view($links);
    }

    private function name(OpenPage $page, Model $record): string
    {
        $resource = $page->resource();
        $name = $resource !== null && $record instanceof ($resource::getModel()) ? OpenPage::plain($resource::getRecordTitle($record)) : '';
        $first = $page->columns()->first();

        // A first name alone is not enough when the table shows the full one.
        $shown = $first === null || $first instanceof ViewColumn ? '' : $page->cell($first, $record);

        return Str::limit(str_contains($shown, $name) && $shown !== '' ? $shown : $name, 40) ?: '#'.$record->getKey();
    }

    private function total(?OpenPage $page, string $label): Reply
    {
        if (! $page?->hasTable()) {
            return Reply::unsure(__('Open a table first.'));
        }

        $column = $page->column($label);

        if ($column === null) {
            return Reply::unsure(__('There is no column “:column” here. Columns: :columns.', [
                'column' => $label, 'columns' => $page->columns()->map(fn ($column): string => OpenPage::plain($column->getLabel()))->implode(__(', ')),
            ]));
        }

        $total = $page->total($column);
        $name = OpenPage::plain($column->getLabel());

        return $total === null
            ? Reply::make(__(':column is not a number, so it has no total.', ['column' => $name]))
            : Reply::make()->step(__('Added up :column on every matching row', ['column' => $name]))->stats([
                ['label' => __('Total :column', ['column' => $name]), 'value' => Number::format($total['sum'], maxPrecision: 2), 'hint' => $page->selectedCount() ? __('ticked rows only') : __('all filtered rows')],
                ['label' => __('Rows'), 'value' => (string) $total['count']],
            ])->view([$this->back($page)]);
    }

    private function count(?OpenPage $page): Reply
    {
        return $page?->hasTable()
            ? Reply::make()->stats([['label' => $page->title(), 'value' => (string) $page->rows()->count(), 'hint' => $page->selectedCount() ? __('ticked') : __('with your search and filters')]])->view([$this->back($page)])
            : Reply::unsure(__('Open a table first.'));
    }

    private function missing(?OpenPage $page): Reply
    {
        if (! $page?->hasForm()) {
            return Reply::unsure(__('Open a form first.'));
        }

        $missing = $page->missingFields();

        return $missing->isEmpty()
            ? Reply::make(__('Nothing required is missing.'))->buttons([__('save it')])
            : Reply::make()->fields(__('Still required'), $missing->map(fn (Field $field): array => ['label' => OpenPage::plain($field->getLabel()), 'value' => __('empty'), 'state' => 'missing'])->values()->all());
    }

    private function proofread(?OpenPage $page): Reply
    {
        if (! $page?->hasForm()) {
            return Reply::unsure(__('Open a form first.'));
        }

        $changes = $page->textFields()
            ->map(fn (Field $field, string $path): array => ['path' => $path, 'label' => OpenPage::plain($field->getLabel()), 'old' => (string) $field->getRawState()])
            ->map(fn (array $change): array => [...$change, 'new' => Proofreader::fix($change['old'])])
            ->filter(fn (array $change): bool => $change['new'] !== $change['old'])
            ->map(fn (array $change): array => [...$change, 'diff' => Proofreader::diff($change['old'], $change['new'])])
            ->values()->all();

        return $changes === []
            ? Reply::make(__('No mistakes found by the simple rules. Grammar and style need the AI engine.'))
            : Reply::make(__('I found this. Nothing is saved until you save the form.'))->step(__('Text fields checked: :count', ['count' => $page->textFields()->count()]))->changes($changes);
    }

    private function fill(?OpenPage $page, string $pairs): Reply
    {
        if (! $page?->hasForm()) {
            return Reply::unsure(__('Open a form first, or write: new <item>: <field>=<value>'));
        }

        $fill = $done = $problems = [];
        $known = false;

        // A comma only separates when another "name=" follows, so texts may contain commas.
        foreach (preg_split('/,\s*(?=[^,=]+=)/u', $pairs) ?: [] as $pair) {
            [$label, $typed] = array_pad(explode('=', $pair, 2), 2, '');
            $field = $page->field(trim($label));

            if ($field === null) {
                $problems[] = __('There is no field “:field” here.', ['field' => trim($label)]);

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
        $done === [] ?: $reply->fields(__('Filled in, not saved yet'), $done)->fill($fill);
        $problems === [] ?: $reply->text(implode("\n", $problems));

        return $done === [] ? $reply : $reply->buttons([__('what is missing'), __('save it')]);
    }

    private function create(Resources $resources, string $name, ?string $pairs = null): Reply
    {
        $resource = $resources->find($name);

        if ($resource === null) {
            return Reply::unsure(__('I do not know “:name” in this panel.', ['name' => $name]));
        }

        if (! $resource::hasPage('create') || ! $resource::canCreate()) {
            return Reply::make(__('You cannot create this from a page here: :item.', ['item' => $resource::getModelLabel()]));
        }

        return Reply::make(__('Opening the form: :item.', ['item' => $resource::getModelLabel()]))
            ->open($resource::getUrl('create'), $pairs === null ? null : "fill: {$pairs}")
            ->view([['label' => __('New :item', ['item' => $resource::getModelLabel()]), 'url' => $resource::getUrl('create'), 'icon' => 'heroicon-o-plus']]);
    }

    private function open(Resources $resources, string $name): Reply
    {
        $resource = $resources->find($name);

        if ($resource !== null) {
            return Reply::make(__('Opening :page.', ['page' => $resource::getPluralModelLabel()]))->open($resource::getUrl())->view([$resources->listLink($resource)]);
        }

        $found = $resources->search($name);

        return count($found) === 1
            ? Reply::make(__('Opening :page.', ['page' => $found[0]['title']]))->open($found[0]['url'])->view([['label' => $found[0]['title'], 'url' => $found[0]['url'], 'icon' => 'heroicon-o-eye']])
            : $this->results($name, $found);
    }

    private function find(Resources $resources, string $text): Reply
    {
        return $this->results($text, $resources->search($text));
    }

    /** @param  list<array{title: string, hint: string, url: string}>  $found */
    private function results(string $text, array $found): Reply
    {
        return $found === [] ? Reply::unsure(__('Nothing found for “:text”.', ['text' => $text]))->step(__('Searched everywhere for “:text”', ['text' => $text])) : Reply::make()->step(__('Searched everywhere for “:text”', ['text' => $text]))->links($found);
    }

    private function save(?OpenPage $page): Reply
    {
        $method = $page?->submitMethod();

        return match (true) {
            $method === null => Reply::unsure(__('There is no form to save here.')),
            $page->missingFields()->isNotEmpty() => $this->missing($page),
            default => Reply::make(__('Saving with the form’s own button.'))->submit($method, 'saved'),
        };
    }

    /** After a real save: what was saved, and where to go from there. */
    private function saved(?OpenPage $page, Resources $resources): Reply
    {
        $resource = $page?->resource();
        $record = $page?->record();

        if ($resource === null || $record === null) {
            return Reply::make(__('Saved.'))->view($resource ? [$resources->listLink($resource)] : []);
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
        return $page->url() === null ? null : ['label' => __('Open :page', ['page' => $page->title()]), 'url' => $page->url(), 'icon' => 'heroicon-o-arrow-top-right-on-square'];
    }

    private function url(OpenPage $page, Model $record, string $first = 'view'): ?string
    {
        $resource = $page->resource();

        return match (true) {
            $resource === null || ! $record instanceof ($resource::getModel()) => null,
            $first === 'edit' && $resource::hasPage('edit') && $resource::canEdit($record) => $resource::getUrl('edit', ['record' => $record]),
            $resource::hasPage('view') && $resource::canView($record) => $resource::getUrl('view', ['record' => $record]),
            $resource::hasPage('edit') && $resource::canEdit($record) => $resource::getUrl('edit', ['record' => $record]),
            default => null,
        };
    }
}
