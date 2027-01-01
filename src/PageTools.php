<?php

namespace Slimani\AiAssistant;

use Filament\Forms\Components\Field;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ViewColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Slimani\AiAssistant\Support\FieldValue;
use Slimani\AiAssistant\Support\OpenPage;
use Slimani\AiAssistant\Support\PageSession;
use Slimani\AiAssistant\Support\Resources;
use Slimani\AiAssistant\Support\RichText;
use Slimani\AiAssistant\Support\TextDiff;

/**
 * What an AI can do with the page beside the chat. Every method returns data for the model, and adds
 * what the user sees (cards, buttons) and what happens on the page to the session.
 */
class PageTools
{
    /** In every message a long text is cut; read_page gives it whole. */
    private const int SHORT = 6000;

    private const int WHOLE = 60000;

    private ?OpenPage $page;

    /** @param  list<array{disk: string, path: string, name: string, mime: string}>  $files  sent with the message */
    public function __construct(private readonly PageSession $session, private readonly Resources $resources = new Resources, private readonly array $files = [], private readonly bool $away = false)
    {
        $this->page = $session->page();
    }

    /** The user writes from outside the panel, such as Telegram: no page is open. */
    public function isAway(): bool
    {
        return $this->away;
    }

    /** @return array<string, mixed> */
    public function read(int $rows = 30, int $skip = 0, ?string $part = null): array
    {
        // More may have been typed since the message was sent.
        if ($this->page?->hasForm() && $this->session->lookAgain()) {
            $this->page = $this->session->page();
        }

        $page = $this->page?->part($part);

        if ($page === null) {
            return ['error' => $this->page === null ? 'No page the user allows you to read is open.' : "The page has no part “{$part}”.", 'parts' => $this->page?->parts()->keys()->all()];
        }

        $this->session->push(Reply::make()->step(__('Read :page', ['page' => $page->title()])));

        return $this->describe($page, min(100, max(1, $rows)), max(0, $skip), withParts: blank($part), text: self::WHOLE);
    }

    /** Which page is open, down to the record in a slide-over: to tell an earlier page from this one. */
    public function address(): ?string
    {
        $window = $this->page?->window();

        return $this->page === null ? null : implode('#', array_filter([$this->page->path(), $window?->getName(), $window?->getRecord()?->getKey()], filled(...)));
    }

    /**
     * For your own tools: what a field of the open form holds, as the form keeps it (the id behind a select, the key
     * of a file). By its exact name or state path. Null for a field that is not there, not visible, or a secret.
     */
    public function state(string $field): mixed
    {
        return $this->exactly($field)?->getRawState();
    }

    /**
     * For your own tools: puts a value in a field of the open form as the form keeps it, for fields fill() cannot do,
     * such as a file. Nothing is checked, so never pass on what the model wrote: give what your tool made or looked up.
     *
     * @param  ?string  $shown  the value in words, for the chat
     * @return array<string, mixed>
     */
    public function set(string $field, mixed $state, ?string $shown = null): array
    {
        $item = $this->exactly($field);

        if ($item === null || $item->isDisabled()) {
            return ['error' => "There is no field “{$field}” in the open form that can be changed."];
        }

        [$path, $label, $old] = [$item->getStatePath(), OpenPage::plain($item->getLabel()), $item->getRawState()];
        $reply = Reply::make()->step(__('Fields filled in the open form: :count', ['count' => 1]))
            ->fields(__('Filled in, not saved yet'), [['label' => $label, 'value' => Str::limit($shown ?? $this->page->valueText($item, $state), 200), 'state' => 'done']]);
        $how = $this->session->act(Reply::make()->fill([['path' => $path, 'value' => $state]], $this->page->path())->actions);
        $this->page = $this->session->page();

        // Changed by the user meanwhile: the browser left it and shows ours as a proposal.
        if ($how === 'done' && $state != $old && $this->page?->fields()->get($path)?->getRawState() == $old) {
            return ['error' => "“{$label}” was not changed: the user may have changed it meanwhile."];
        }

        $this->session->push($reply);

        return ['filled' => [$label], 'note' => 'Nothing is saved yet.'] + ($how === 'done' ? [] : ['screen' => self::pending($how)['note']]);
    }

    /**
     * For your own tools: the files the user sent with this message.
     *
     * @return list<array{disk: string, path: string, name: string, mime: string}>
     */
    public function files(): array
    {
        return $this->files;
    }

    private function exactly(string $field): ?Field
    {
        $fields = $this->page?->fields();

        return $fields?->get($field) ?? $fields?->first(fn (Field $item): bool => $item->getName() === $field);
    }

    /** The open page in short, for the assistant to know from the start. @return array<string, mixed>|null */
    public function overview(): ?array
    {
        return $this->page === null ? null : $this->describe($this->page, 12, 0);
    }

    /** @return array<string, mixed> */
    private function describe(OpenPage $page, int $rows, int $skip, bool $withParts = true, int $text = self::SHORT): array
    {
        $controls = $page->controls()->map(fn (array $control): array => array_filter(['now' => $control['current'] ?? null, 'options' => $control['options'] ?? null]) ?: ['now' => 'not set'])->all();

        return ['title' => $page->title()] + array_filter([
            'window' => $page->window() === null ? null : 'This is a window or slide-over open over the page, and its form is what the user means by “this”.',
            'controls' => $controls,
        ]) + $page->context() + ($page->figures() ?? match (true) {
            $page->hasTable() => $this->table($page, $rows, $skip),
            $page->hasForm() => $this->form($page, $text),
            default => ['kind' => 'record', 'fields' => $page->entries(), 'empty' => $page->emptyEntries()],
        }) + ($withParts ? array_filter(['parts' => $page->parts()->map(fn (OpenPage $part): array => $this->describe($part, min($rows, 10), 0, false))->all()]) : []);
    }

    /**
     * Search, filters, order, tabs and periods of the page, or of a chart or table on it.
     *
     * @param  list<array{part?: ?string, control: string, value: ?string}>  $changes
     * @return array<string, mixed>
     */
    public function changeView(array $changes): array
    {
        $done = $problems = $parts = [];
        $how = 'done';

        foreach ($changes as $change) {
            $part = $this->page?->part($change['part'] ?? null);

            if ($part === null) {
                $problems[] = 'No part “'.($change['part'] ?? '').'”. There is: '.($this->page?->parts()->keys()->implode(', ') ?: 'nothing').'.';

                continue;
            }

            if (! $this->page->shows($part)) {
                $problems[] = "“{$part->title()}” is not loaded on the user’s screen. Change the section to it first; you can already read it with read_page.";

                continue;
            }

            [$set, $problem] = $part->change($change['control'], (string) ($change['value'] ?? ''));

            if ($problem !== null) {
                $problems[] = $problem;

                continue;
            }

            // One at a time: a tab can bring other filters.
            $how = $this->session->act([['type' => 'set', 'component' => $part->component->getId(), 'path' => $this->page->path(), ...['key' => $set['path'], 'value' => $set['value'], 'call' => $set['call']]]]);
            $this->session->push(Reply::make()->step(__('Changed :control in :page', ['control' => $change['control'], 'page' => $part->title()])));
            $done[] = $change['control'];
            $parts[] = $change['part'] ?? null;
            $this->page = $this->session->page();
        }

        // Only the part that changed, when it is just one.
        $only = count(array_unique($parts)) === 1 && filled($parts[0]) ? $this->page?->part($parts[0]) : null;

        return array_filter(['changed' => $done, 'problems' => $problems]) + match (true) {
            $done === [] => [],
            $how === 'done' => ['page_now' => $only === null ? $this->overview() : $this->describe($only, 15, 0, false)],
            default => self::pending($how),
        };
    }

    /**
     * Another page, read without opening it.
     *
     * @return array<string, mixed>
     */
    public function lookUp(string $page, ?string $record = null, ?string $search = null, int $rows = 20): array
    {
        [$resource, $found, $error] = $this->locate($page, $record);

        if ($error !== null) {
            return $error;
        }

        $read = rescue(fn (): ?OpenPage => OpenPage::visit($resource, $found), report: false);

        if ($read === null) {
            return ['error' => 'The user may not read this, or it is locked.'];
        }

        if ($found === null && filled($search)) {
            $read->component->tableSearch = $search;
        }

        $this->session->push(Reply::make()->step(__('Read :page', ['page' => $read->title()])));

        return $this->describe($read, min(100, max(1, $rows)), 0);
    }

    /**
     * @param  list<array{page: string, record?: ?string}>  $items
     * @return array<string, mixed>
     */
    public function buttons(array $items): array
    {
        $links = $problems = [];

        foreach (array_slice($items, 0, 4) as $item) {
            [$resource, $record, $error] = $this->locate($item['page'], $item['record'] ?? null);
            $link = $error !== null ? null : ($record === null ? $this->resources->listLink($resource) : $this->resources->button($resource, $record));
            $link === null ? $problems[] = $error ?? 'The user may not open this.' : $links[] = $link;
        }

        $this->session->push(Reply::make()->view($links));

        return array_filter(['buttons_under_your_answer' => array_column($links, 'label'), 'problems' => $problems]);
    }

    /** @return array{0: ?class-string, 1: ?Model, 2: ?array<string, mixed>}  the resource, the record, or what is wrong */
    private function locate(string $page, ?string $record): array
    {
        $resource = $this->resources->find($page);

        if ($resource === null) {
            return [null, null, ['error' => "No page called “{$page}”.", 'pages' => $this->resources->all()->map(fn (string $item): string => $item::getPluralModelLabel())->all()]];
        }

        if (blank($record)) {
            return [$resource, null, null];
        }

        $found = $this->resources->records($resource, $record);

        return $found->count() === 1 ? [$resource, $found->first(), null] : [$resource, null, $found->isEmpty()
            ? ['error' => "Nothing matches “{$record}”."]
            : ['error' => 'Several match. Ask the user which one.', 'matches' => $found->map(fn (Model $item): array => ['id' => $item->getKey(), 'title' => OpenPage::plain($resource::getRecordTitle($item))])->values()->all()]];
    }

    /** @return array{note: string} */
    private static function pending(string $how): array
    {
        return ['note' => $how === 'later'
            ? 'It happens on the user’s screen together with your answer. You cannot read the result.'
            : 'The user’s browser did not answer, so it may not have happened. Say so.'];
    }

    /**
     * Shows the split, the totals and the gaps of the open table as cards, counted by the database.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $page = $this->page;

        if (! $page?->hasTable()) {
            return ['error' => 'The open page is not a table. Use read_page.'];
        }

        $total = $page->rows()->count();
        ['groups' => $groups, 'gaps' => $gaps] = $page->insights();
        $amounts = $page->amounts()->take(3)
            ->map(fn (Column $column): ?array => ($sum = $page->total($column)) === null ? null : [
                'label' => __('Total :column', ['column' => OpenPage::plain($column->getLabel())]), 'value' => Number::format($sum['sum'], maxPrecision: 2),
            ])->filter()->values()->all();
        $missing = array_map(fn (array $gap): array => [
            'label' => $gap['label'], 'count' => $gap['records']->count(),
            'records' => $gap['records']->take(4)->map(fn (Model $record): array => ['label' => $this->name($page, $record), 'url' => $this->editUrl($page, $record)])->all(),
        ], $gaps);

        $reply = Reply::make()->step(__('Read :page with its search and filters', ['page' => $page->title()]))
            ->stats([['label' => $page->selectedCount() ? __('Ticked') : $page->title(), 'value' => (string) $total], ...$amounts])
            ->insights($groups, $missing);

        if ($total > OpenPage::SAMPLE) {
            $reply->text(__('The split and the gaps are from the first :count rows.', ['count' => OpenPage::SAMPLE]));
        }

        $this->session->push($reply);

        return ['shown_to_the_user' => 'These numbers are now on the user’s screen as cards. Do not repeat them: say what matters in one or two sentences.',
            'rows' => $total, 'totals' => $amounts, 'split' => $groups,
            'missing' => array_map(fn (array $gap): array => ['label' => $gap['label'], 'count' => $gap['count'], 'examples' => array_column($gap['records'], 'label')], $missing)];
    }

    /**
     * @param  list<array{field: string, value: mixed}>  $values
     * @return array<string, mixed>
     */
    public function fill(array $values): array
    {
        if (! $this->page?->hasForm()) {
            return ['error' => 'No form is open. Use open_page with create or edit, and give it the fields.'];
        }

        [$reply, $done, $problems] = self::fillReply($this->page, $values);
        $actions = $reply->actions;
        $reply->actions = [];
        $how = $actions === [] ? 'done' : $this->session->act($actions);
        $this->page = $this->session->page();

        // Left as they were typed meanwhile, with a proposal in the chat.
        $open = $how === 'done' && $this->page?->hasForm() ? $this->page->fields() : collect();
        $kept = collect($actions[0]['fields'] ?? [])
            ->map(fn (array $item): ?Field => ($field = $open->get($item['path'])) !== null && $this->page->valueText($field, $field->getRawState()) !== $this->page->valueText($field, $item['value']) ? $field : null)
            ->filter()->map(fn (Field $field): string => OpenPage::plain($field->getLabel()))->values()->all();
        $this->session->push($reply->withoutFields($kept));

        return ['filled' => array_values(array_diff($done, $kept))] + ($kept === [] ? [] : ['kept_the_users_text' => $kept, 'kept_note' => 'The user changed these while you worked, so they were not overwritten. Your version is in the chat for the user to accept.'])
            + ['problems' => $problems, 'note' => 'The user sees the filled fields. Nothing is saved: the user checks and saves, unless you were asked to save.']
            + ($how === 'done' ? ['still_missing' => $this->page?->hasForm() ? $this->page->missingFields()->map(fn (Field $field): string => OpenPage::plain($field->getLabel()))->values()->all() : []] : ['screen' => self::pending($how)['note']]);
    }

    /**
     * @param  list<array{field: string, value: mixed}>  $values
     * @return array{0: Reply, 1: list<string>, 2: list<string>}
     */
    public static function fillReply(OpenPage $page, array $values): array
    {
        $fill = $done = $problems = [];

        foreach ($values as $item) {
            $field = $page->field((string) ($item['field'] ?? ''));

            if ($field === null) {
                $problems[] = __('There is no field “:field” here.', ['field' => $item['field'] ?? '']);

                continue;
            }

            $typed = is_bool($item['value'] ?? '') ? ($item['value'] ? 'yes' : 'no') : (string) ($item['value'] ?? '');
            [$value, $problem] = FieldValue::read($field, $typed);

            if ($problem !== null) {
                $problems[] = $problem;

                continue;
            }

            $fill[] = ['path' => $field->getStatePath(), 'value' => $value, 'live' => $field->isLive() || $field->isLiveOnBlur()];
            $done[] = ['label' => OpenPage::plain($field->getLabel()), 'value' => Str::limit($field instanceof RichEditor ? RichText::text($value) : self::shown($field, $value, $typed), 200), 'state' => 'done'];
        }

        // Fields that change others go first.
        usort($fill, fn (array $a, array $b): int => $b['live'] <=> $a['live']);

        $reply = Reply::make();
        $done === [] ?: $reply->step(__('Fields filled in the open form: :count', ['count' => count($done)]))
            ->fields(__('Filled in, not saved yet'), $done)->fill($fill, $page->path());
        $problems === [] ?: $reply->text(implode("\n", $problems));

        return [$reply, array_column($done, 'label'), $problems];
    }

    /**
     * For fields that changed after they were read: the value of the assistant beside the user’s, to accept or not.
     *
     * @param  list<array{path: string, value: mixed}>  $fields
     */
    public static function keptReply(OpenPage $page, array $fields): ?Reply
    {
        $open = $page->fields();
        $changes = [];

        foreach ($fields as $item) {
            $field = $open->get((string) ($item['path'] ?? ''));
            $new = $item['value'] ?? null;

            if ($field === null || $field->isDisabled()) {
                continue;
            }

            $changes[] = [
                'path' => $field->getStatePath(), 'label' => OpenPage::plain($field->getLabel()), 'old' => $field->getRawState(), 'new' => $new,
                'diff' => TextDiff::words($page->fieldValue($field, 6000), $page->valueText($field, $new)),
            ];
        }

        return $changes === [] ? null : Reply::make(__('You changed this while I was working, so I left it as you wrote it. My version, if you want it:'))->changes($changes);
    }

    /**
     * Proposes new versions of texts in the open form, each with Accept and Undo.
     *
     * @param  list<array{field: string, text: string}>  $texts
     * @return array<string, mixed>
     */
    public function suggest(array $texts): array
    {
        if (! $this->page?->hasForm()) {
            return ['error' => 'No form is open.'];
        }

        $changes = $problems = [];

        foreach ($texts as $item) {
            $field = $this->page->field((string) ($item['field'] ?? ''));

            $rich = $field instanceof RichEditor;

            if ($field === null || (! $rich && ! self::isPlainText($field)) || $field->isDisabled() || ($rich && RichText::hasMoreThanText($field->getRawState()))) {
                $problems[] = 'Cannot propose a text for “'.($item['field'] ?? '').'”: not a text field, or it has pictures or blocks. Write it in your answer instead.';

                continue;
            }

            $old = $rich ? $field->getRawState() : (string) $field->getRawState();
            $new = (string) ($item['text'] ?? '');

            if ($rich && $new !== '') {
                $new = RichText::document($field, $new);
            }

            if ($new !== '' && $new !== $old) {
                $changes[] = [
                    'path' => $field->getStatePath(), 'label' => OpenPage::plain($field->getLabel()), 'old' => $old, 'new' => $new,
                    'diff' => $rich ? TextDiff::words(RichText::text($old), RichText::text($new)) : TextDiff::words($old, $new),
                ];
            }
        }

        $changes === [] ?: $this->session->push(Reply::make()->step(__('Text fields checked: :count', ['count' => count($texts)]))->changes($changes));

        return ['proposed' => array_column($changes, 'label'), 'problems' => $problems, 'note' => 'The user sees each change marked, with Accept and Undo. Do not repeat the texts.'];
    }

    /**
     * @param  list<array{field: string, value: mixed}>  $values  filled in once the form is open
     * @return array<string, mixed>
     */
    public function open(string $page, ?string $record = null, ?string $mode = null, array $values = []): array
    {
        [$resource, $found, $error] = $this->locate($page, $mode === 'create' ? null : $record);

        if ($error !== null) {
            return $error;
        }

        if ($mode === 'create') {
            return $resource::hasPage('create') && $resource::canCreate()
                ? $this->goTo($resource::getUrl('create'), __('New :item', ['item' => $resource::getModelLabel()]), $values)
                : ['error' => 'The user cannot create this from a page.'];
        }

        if ($found === null) {
            return $this->goTo($resource::getUrl(), OpenPage::plain($resource::getPluralModelLabel()));
        }

        $links = collect($this->resources->recordLinks($resource, $found))->keyBy('page');
        $link = $links->get($mode === 'edit' || $values !== [] ? 'edit' : 'view') ?? $links->first();

        return $link === null
            ? ['error' => 'The user may not open this record.']
            : $this->goTo($link['url'], OpenPage::plain($resource::getRecordTitle($found)), $values);
    }

    /** @return array<string, mixed> */
    public function save(): array
    {
        $method = $this->page?->submitMethod();

        if ($method === null) {
            return ['error' => $this->page?->window() === null ? 'No form that can be saved is open.' : 'The button of this window is for the user to press: ask them to check it and press it.'];
        }

        $this->session->push(Reply::make()->step(__('Pressed the form’s save button'))->submit($method, $this->page->path()));

        return ['note' => 'The form is being saved with its own button. The user then sees a card with the saved record, or the fields to correct. Do not say it is saved, say you are saving it.'];
    }

    /** After a real save: what was saved, and where to go from there. */
    public static function saved(?OpenPage $page): Reply
    {
        $resource = $page?->resource();
        $record = $page?->record();
        $resources = new Resources;

        if ($resource === null || $record === null) {
            return Reply::make(__('Saved.'))->view($resource ? [$resources->listLink($resource)] : []);
        }

        $facts = collect($page->entries(200))->whenEmpty(fn () => $page->fields()
            ->map(fn (Field $field): array => ['label' => OpenPage::plain($field->getLabel()), 'value' => $page->fieldValue($field)])
            ->filter(fn (array $fact): bool => filled($fact['value']))->values());
        $title = OpenPage::plain($resource::getRecordTitle($record));

        return Reply::make()->record(
            $resource::getModelLabel(), $title, 'heroicon-o-check',
            $facts->reject(fn (array $fact): bool => $fact['value'] === $title)->take(3)->values()->all(),
            [...$resources->recordLinks($resource, $record), $resources->listLink($resource)],
        );
    }

    /** @return array<string, mixed> */
    private function goTo(string $url, string $label, array $values = []): array
    {
        $this->session->push(Reply::make()->step(__('Opened :page', ['page' => $label]))
            ->view([['label' => $label, 'url' => $url, 'icon' => 'heroicon-o-arrow-top-right-on-square']]));

        // Filled in with the answer when the browser cannot be waited for.
        $how = $this->session->act(Reply::make()->open($url, config('queue.default') === 'sync' ? $values : [])->actions);

        if ($how !== 'done') {
            return ['opened' => $label] + self::pending($how);
        }

        $this->page = $this->session->page();

        return ['opened' => $label] + ($values === [] ? ['page_now' => $this->overview()] : $this->fill($values));
    }

    /** @return array<string, mixed> */
    private function table(OpenPage $page, int $limit, int $skip): array
    {
        $columns = $page->columns();

        return [
            'kind' => 'table',
            'rows_total' => $page->rows()->count(),
            'only_ticked_rows' => $page->selectedCount() > 0,
            'skipped' => $skip,
            'rows' => $page->rows()->skip($skip)->limit($limit)->get()->map(fn (Model $record): array => [
                'id' => $record->getKey(),
                ...$columns->mapWithKeys(fn (Column $column): array => [OpenPage::plain($column->getLabel()) => Str::limit($page->cell($column, $record), 160)])->filter(filled(...))->all(),
            ])->all(),
            'kind_note' => 'With the user’s search and filters. An absent column is empty. For counts and totals use show_table_summary, do not add up rows yourself.',
        ];
    }

    /** @return array<string, mixed> */
    private function form(OpenPage $page, int $limit): array
    {
        return [
            'kind' => 'form',
            'note' => 'With what was typed and not saved yet. unsaved_changes: what is different since the user opened or last saved this form, with the text before.',
            'fields' => $page->fields()->map(fn (Field $field): array => array_filter([
                'field' => $field->getName(),
                'label' => OpenPage::plain($field->getLabel()),
                'type' => Str::snake(class_basename($field), ' '),
                'value' => Str::limit($value = match (true) {
                    self::isPlainText($field) => (string) $field->getRawState(),
                    $field instanceof RichEditor => RichText::html($field->getRawState()),
                    default => $page->fieldValue($field, self::WHOLE),
                }, $limit),
                'cut' => mb_strlen($value) > $limit ? 'Use read_page for the whole text before rewriting it.' : null,
                'options' => $this->options($field),
                'required' => $field->isRequired(),
                'read_only' => $field->isDisabled(),
            ], fn (mixed $value): bool => ! in_array($value, [null, false, '', []], true)))->values()->all(),
            'missing' => $page->missingFields()->map(fn (Field $field): string => OpenPage::plain($field->getLabel()))->values()->all(),
        ] + array_filter(['unsaved_changes' => $page === $this->page ? $page->unsavedChanges($this->session->before()) : []]);
    }

    private static function isPlainText(?Field $field): bool
    {
        return $field instanceof TextInput || $field instanceof Textarea || $field instanceof MarkdownEditor;
    }

    /** @return list<string> */
    private function options(Field $field): array
    {
        if (! $field instanceof Select && ! $field instanceof Radio && ! $field instanceof ToggleButtons) {
            return [];
        }

        $options = collect($field->getOptions())->flatten()->map(OpenPage::plain(...))->values();

        return $options->count() > 40 ? [...$options->take(40)->all(), '… and more, write the name to search'] : $options->all();
    }

    /** The name of the chosen option, not its key. */
    private static function shown(Field $field, mixed $value, string $typed): string
    {
        if ($field instanceof Select && ! $field->isMultiple()) {
            $name = collect($field->getOptions())->reduce(fn (?string $found, $option, $key): ?string => $found
                ?? (is_array($option) ? (isset($option[$value]) ? OpenPage::plain($option[$value]) : null) : ((string) $key === (string) $value ? OpenPage::plain($option) : null)));

            return $name ?? $typed;
        }

        return is_scalar($value) && ! is_bool($value) ? (string) $value : $typed;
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

    private function editUrl(OpenPage $page, Model $record): ?string
    {
        $resource = $page->resource();

        if ($resource === null || ! $record instanceof ($resource::getModel())) {
            return null;
        }

        $links = collect($this->resources->recordLinks($resource, $record))->keyBy('page');

        return ($links->get('edit') ?? $links->first())['url'] ?? null;
    }
}
