<?php

namespace Slimani\AiAssistant\Support;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Builder as BuilderField;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\HandleComponents;

use function Livewire\trigger;

/**
 * The page the user is looking at, rebuilt on the server from the state Livewire signed for the
 * browser: same filters, search, ticked rows and unsaved form values. A changed state is refused.
 */
class OpenPage
{
    private const string SECRET = '/password|secret|token|credential|api_?key/i';

    /**
     * @param  list<string>  $selected
     * @param  list<string>  $around
     */
    private function __construct(public readonly Component $component, private readonly array $selected, private readonly ?string $url = null, private readonly array $around = []) {}

    /**
     * @param  list<string>  $selected  keys of the ticked table rows
     * @param  list<string>  $around  the state of the widgets and tables inside the page
     */
    public static function fromSnapshot(?string $snapshot, array $selected = [], ?string $url = null, array $around = []): ?self
    {
        $state = json_decode((string) $snapshot, true);

        if (! is_array($state) || ! isset($state['data'], $state['memo'], $state['checksum'])) {
            return null;
        }

        // Not loaded yet: there is nothing to read.
        if (($state['memo']['lazyLoaded'] ?? true) === false) {
            return null;
        }

        [$component, $context] = app(HandleComponents::class)->fromSnapshot($state);
        trigger('hydrate', $component, $state['memo'], $context);

        $page = new self($component, $selected, $url, $around);

        return $page->isAllowed() ? $page : null;
    }

    private function isAllowed(): bool
    {
        if ($this->component instanceof RelationManager) {
            return $this->component::canViewForRecord($this->component->getOwnerRecord(), $this->component->getPageClass());
        }

        if ($this->component instanceof Widget) {
            return $this->component::canView();
        }

        if (! $this->component instanceof ResourcePage) {
            return ! method_exists($this->component, 'canAccess') || $this->component::canAccess();
        }

        $resource = $this->component::getResource();
        $record = $this->record();

        return $resource::canAccess() && match (true) {
            $this->component instanceof EditRecord => $record && $resource::canEdit($record),
            $record !== null => $resource::canView($record),
            default => true,
        };
    }

    public function title(): string
    {
        $component = $this->component;

        if (($window = $this->window()) !== null) {
            return self::plain($window->getModalHeading()) ?: Str::headline((string) $window->getName());
        }

        return self::plain(match (true) {
            $component instanceof RelationManager => $component::getTitle($component->getOwnerRecord(), $component->getPageClass()),
            $component instanceof HasTable && $component instanceof Widget => $component->getTable()->getHeading(),
            $component instanceof Widget => method_exists($component, 'getHeading') ? self::ask($component, 'getHeading') : null,
            method_exists($component, 'getTitle') => $component->getTitle(),
            default => null,
        }) ?: Str::headline(class_basename($component));
    }

    /** Where the page is, so nothing is filled in on another one. */
    public function path(): ?string
    {
        return $this->url === null ? null : parse_url($this->url, PHP_URL_PATH);
    }

    /** @return class-string|null */
    public function resource(): ?string
    {
        return $this->component instanceof ResourcePage ? $this->component::getResource() : null;
    }

    public function record(): ?Model
    {
        if (! method_exists($this->component, 'getRecord')) {
            return null;
        }

        $record = rescue(fn () => $this->component->getRecord(), report: false);

        return $record instanceof Model ? $record : null;
    }

    public function hasTable(): bool
    {
        return $this->component instanceof HasTable && $this->window() === null;
    }

    public function hasForm(): bool
    {
        return $this->window() !== null || (! $this->component instanceof ViewRecord && $this->fields()->isNotEmpty());
    }

    /** The window or slide-over that is open over the page, when it has a form. */
    public function window(): ?Action
    {
        $component = $this->component;

        if (! method_exists($component, 'getMountedAction') || blank($component->mountedActions ?? [])) {
            return null;
        }

        return rescue(fn (): ?Action => collect($this->windowForm()?->getFlatFields())->isEmpty() ? null : $component->getMountedAction(), report: false);
    }

    private function windowForm(): ?Schema
    {
        return $this->component->getSchema('mountedActionSchema'.array_key_last($this->component->mountedActions));
    }

    /** The method that saves the open form. Any other window can send, pay or delete: its button is the user's. */
    public function submitMethod(): ?string
    {
        $window = $this->window();

        return match (true) {
            $window instanceof CreateAction, $window instanceof EditAction => 'callMountedAction',
            $window !== null => null,
            $this->component instanceof CreateRecord => 'create',
            $this->component instanceof EditRecord => 'save',
            default => null,
        };
    }

    /**
     * A page of a resource read without opening it, as this user would see it.
     *
     * @param  class-string  $resource
     */
    public static function visit(string $resource, ?Model $record = null): ?self
    {
        $name = match (true) {
            $record === null => 'index',
            $resource::hasPage('view') && $resource::canView($record) => 'view',
            $resource::hasPage('edit') && $resource::canEdit($record) => 'edit',
            default => null,
        };

        if ($name === null || ! $resource::hasPage($name)) {
            return null;
        }

        $html = Livewire::mount($resource::getPages()[$name]->getPage(), $record === null ? [] : ['record' => $record->{$resource::getRecordRouteKeyName() ?? $record->getRouteKeyName()}]);
        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
        $states = array_map(fn (string $state): string => html_entity_decode($state, ENT_QUOTES), $found[1]);

        return self::fromSnapshot($states[0] ?? null, around: array_slice($states, 1));
    }

    // --- What is around the main content -----------------------------------------------------

    /** @return Collection<string, self>  the charts, figures and tables of the page, by title */
    public function parts(): Collection
    {
        $parts = collect();

        foreach ($this->around as $snapshot) {
            $part = rescue(fn (): ?self => self::fromSnapshot($snapshot, url: $this->url), report: false);

            if ($part !== null && ($part->component instanceof Widget || $part->hasTable())) {
                $title = $part->title();
                $parts[$parts->has($title) ? $title.' '.($parts->count() + 1) : $title] = $part;
            }
        }

        // Tables below a record load late in the browser: read them here. With one of them open, only that one.
        $sections = $this->sections();
        $active = $this->component->activeRelationManager ?? null;

        foreach ($this->url === null || blank($active) ? $sections : $sections->filter(fn (array $section): bool => $section['tab'] === (string) $active) as $section) {
            if (! $parts->has($section['title']) && $part = $this->section($section)) {
                $parts[$section['title']] = $part;
            }
        }

        return $parts;
    }

    /** @return Collection<int, array{tab: string, title: string, class: class-string}>  the tables below a record */
    private function sections(): Collection
    {
        if (! method_exists($this->component, 'getCachedRelationManagers') || $this->record() === null) {
            return collect();
        }

        return collect($this->component->getCachedRelationManagers())->flatMap(fn ($manager, $tab): array => array_map(function ($manager) use ($tab): array {
            $class = self::ask($this->component, 'normalizeRelationManagerClass', $manager);

            return ['tab' => (string) $tab, 'title' => self::plain($class::getTitle($this->record(), $this->component::class)), 'class' => $class];
        }, $manager instanceof RelationGroup ? $manager->getManagers() : [$manager]))->values();
    }

    /** @param  array{class: class-string}  $section */
    private function section(array $section): ?self
    {
        return rescue(function () use ($section): ?self {
            $html = Livewire::mount($section['class'], ['ownerRecord' => $this->record(), 'pageClass' => $this->component::class]);

            return preg_match('/wire:snapshot="([^"]*)"/', $html, $found) ? self::fromSnapshot(html_entity_decode($found[1], ENT_QUOTES), url: $this->url) : null;
        }, report: false);
    }

    public function part(?string $title): ?self
    {
        if (blank($title) || mb_strtolower($title) === mb_strtolower($this->title())) {
            return $this;
        }

        $part = self::match($this->parts()->map(fn (self $part, string $name): array => [$name, $part])->values(), $title, fn (array $item): array => [$item[0]]);
        $section = $part === null ? self::match($this->sections(), $title, fn (array $section): array => [$section['title']]) : null;

        return $part[1] ?? ($section === null ? null : $this->section($section));
    }

    /** Whether the browser has this part, so it can be changed there. */
    public function shows(self $part): bool
    {
        return $part === $this || collect($this->around)->contains(fn (string $state): bool => (json_decode($state, true)['memo']['id'] ?? null) === $part->component->getId());
    }

    /** @return array<string, mixed>|null  the figures of a widget */
    public function figures(): ?array
    {
        $widget = $this->component;

        if (! $widget instanceof Widget || $this->hasTable()) {
            return null;
        }

        $about = method_exists($widget, 'getDescription') ? self::plain(self::ask($widget, 'getDescription')) : '';

        return array_filter(['about' => $about]) + match (true) {
            $widget instanceof StatsOverviewWidget => ['figures' => array_map(fn ($stat): string => trim(self::plain($stat->getLabel()).': '.self::plain($stat->getValue()).' ('.self::plain($stat->getDescription()).')', ' ()'), self::ask($widget, 'getCachedStats'))],
            $widget instanceof ChartWidget => ['chart' => $this->chart(self::ask($widget, 'getCachedData'))],
            method_exists($widget, 'getViewData') => ['data' => self::harmless(self::ask($widget, 'getViewData'))],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function chart(array $data): array
    {
        return array_map(function (array $set) use ($data): array {
            $values = collect($set['data'] ?? [])->filter(fn (mixed $value): bool => is_numeric($value));
            $labels = $data['labels'] ?? [];

            return [
                'what' => self::plain($set['label'] ?? ''), 'points' => $values->count(), 'total' => $values->sum(), 'highest' => $values->max(),
                'values' => $values->filter(fn ($value): bool => (float) $value !== 0.0)->take(100)->mapWithKeys(fn ($value, $key): array => [self::plain($labels[$key] ?? $key) => $value])->all(),
                'note' => 'Points that are not listed are 0.',
            ];
        }, array_values($data['datasets'] ?? []));
    }

    /** Plain values only, without anything named like a secret. */
    private static function harmless(mixed $data, int $depth = 0): mixed
    {
        if ($data instanceof Collection) {
            $data = $data->all();
        }

        if (! is_array($data)) {
            return is_scalar($data) || $data instanceof \BackedEnum || $data instanceof \DateTimeInterface ? Str::limit(self::plain($data), 200) : null;
        }

        return $depth > 3 ? null : collect($data)->take(30)
            ->reject(fn ($value, $key): bool => preg_match(self::SECRET, (string) $key) === 1)
            ->map(fn ($value) => self::harmless($value, $depth + 1))->filter(fn ($value): bool => filled($value))->all();
    }

    // --- What can be changed about the view: search, filters, order, tabs, periods -------------

    /** @return Collection<string, array{current: ?string, options?: list<string>, path: string, field?: Field, keys?: array<array-key, string>, call?: string}> */
    public function controls(): Collection
    {
        $component = $this->component;
        $controls = collect();
        $choice = fn (string $path, array $names, mixed $current): array => ['path' => $path, 'keys' => $names, 'options' => array_values($names), 'current' => $names[$current ?? ''] ?? null];

        if (method_exists($component, 'getCachedTabs') && $tabs = $component->getCachedTabs()) {
            $controls['tab'] = $choice('activeTab', array_map(fn ($tab): string => self::plain($tab->getLabel()), $tabs), $component->activeTab);
        }

        if (method_exists($component, 'getCachedRelationManagers') && count($managers = $component->getCachedRelationManagers()) > 1) {
            $names = array_map(fn ($manager): string => self::plain($manager instanceof RelationGroup
                ? $manager->getLabel()
                : self::ask($component, 'normalizeRelationManagerClass', $manager)::getTitle($component->getRecord(), $component::class)), $managers);

            // The page can have tabs of its own beside these: keep them all, in the order shown.
            if ($component->hasCombinedRelationManagerTabsWithContent()) {
                $tabs = array_filter($component->getTabComponents());
                $names = array_replace($tabs, array_map(fn ($tab): string => self::plain($tab->getLabel()), $tabs), $names);
                $names[''] = ($names[''] ?? '') ?: 'Overview';
            }

            $controls['section'] = $choice('activeRelationManager', $names, $component->activeRelationManager);
        }

        if ($component instanceof ChartWidget && $filters = self::ask($component, 'getFilters')) {
            $controls['filter'] = $choice('filter', array_map(self::plain(...), $filters), $component->filter);
        }

        if ($component instanceof HasTable) {
            $table = $component->getTable();

            if ($table->isSearchable()) {
                $controls['search'] = ['path' => 'tableSearch', 'current' => $component->tableSearch ?: null];
            }

            $sortable = $this->columns()->filter(fn (Column $column): bool => $column->isSortable())->map(fn (Column $column): string => self::plain($column->getLabel()));

            if ($sortable->isNotEmpty()) {
                $names = $sortable->flatMap(fn (string $label, string $name): array => ["{$name}:asc" => "{$label} asc", "{$name}:desc" => "{$label} desc"])->all();
                $controls['sort'] = $choice('tableSort', $names, $component->tableSort);
            }

            if (count($groups = $table->getGroups()) > 1 && ! method_exists($component, 'assistantControls')) {
                $names = collect($groups)->mapWithKeys(fn ($group): array => [$group->getId().':asc' => self::plain($group->getLabel())])->all();
                $controls['group'] = $choice('tableGrouping', $names, $component->tableGrouping);
            }

            $controls = $controls->merge($this->filterControls($component->getTableFiltersForm(), $table->hasDeferredFilters() ? 'applyTableFilters' : null));
        } elseif (! $component instanceof Widget && method_exists($component, 'getFiltersForm')) {
            $controls = $controls->merge($this->filterControls($component->getFiltersForm(), null));
        }

        // What only this page has: [name => [path, keys (value => label) or none for free text, current]].
        foreach (method_exists($component, 'assistantControls') ? $component->assistantControls() : [] as $name => $control) {
            $controls[$name] = isset($control['keys']) ? $choice($control['path'], $control['keys'], $control['current'] ?? null) : ['path' => $control['path'], 'current' => $control['current'] ?? null];
        }

        return $controls;
    }

    /** What the page wants the assistant to know besides its rows and fields. @return array<string, mixed> */
    public function context(): array
    {
        return method_exists($this->component, 'assistantContext') ? $this->component->assistantContext() : [];
    }

    /** Of this page only, before those of every page. @return array<int, array{icon: string, title: string, hint?: string, prompt?: string}> */
    public function suggestions(): array
    {
        return method_exists($this->component, 'assistantSuggestions') ? $this->component->assistantSuggestions() : [];
    }

    /** @return array<string, array<string, mixed>> */
    private function filterControls(Schema $form, ?string $call): array
    {
        return collect($form->getFlatFields())->mapWithKeys(function (Field $field) use ($call): array {
            $options = $field instanceof Select || $field instanceof Radio || $field instanceof ToggleButtons
                ? collect($field->getOptions())->flatten()->map(self::plain(...))->take(30)->values()->all() : null;

            return [self::plain($field->getLabel()) ?: $field->getName() => array_filter([
                'path' => $field->getStatePath(), 'field' => $field, 'options' => $options, 'current' => $this->fieldValue($field) ?: null, 'call' => $call,
            ])];
        })->all();
    }

    /** @return array{0: ?array{path: string, value: mixed, call: ?string}, 1: ?string}  what to set, or why it cannot be set */
    public function change(string $name, string $value): array
    {
        $controls = $this->controls();
        $control = self::match($controls->map(fn (array $control, string $key): array => ['name' => $key] + $control)->values(), $name, fn (array $control): array => [$control['name']]);

        if ($control === null) {
            return [null, "“{$this->title()}” has no control “{$name}”. It has: ".($controls->keys()->implode(', ') ?: 'none').'.'];
        }

        $set = fn (mixed $value): array => [['path' => $control['path'], 'value' => $value, 'call' => $control['call'] ?? null], null];

        if (isset($control['field'])) {
            if (blank($value)) {
                return $set($control['field'] instanceof Select && $control['field']->isMultiple() ? [] : null);
            }

            [$read, $problem] = FieldValue::read($control['field'], $value);

            return $problem === null ? $set($read) : [null, $problem];
        }

        if (! isset($control['keys'])) {
            return $set($value);
        }

        $option = self::match(collect($control['keys'])->map(fn (string $label, $key): array => ['key' => (string) $key, 'label' => $label])->values(), $value, fn (array $option): array => [$option['label'], $option['key']]);

        return $option === null
            ? [null, "“{$name}” has no “{$value}”. It has: ".implode(', ', $control['options']).'.']
            : $set($option['key']);
    }

    /** Some of Filament's methods are only meant for the component itself. */
    private static function ask(Component $component, string $method, mixed ...$arguments): mixed
    {
        return (fn () => $this->{$method}(...$arguments))->call($component);
    }

    // --- Tables ------------------------------------------------------------------------------

    /** Every row matching the current search and filters, or only the ticked ones: not just this page of rows. */
    public function rows(): Builder
    {
        /** @var Builder $query */
        $query = clone $this->component->getFilteredSortedTableQuery();

        return $this->selected === [] ? $query : $query->whereKey($this->selected);
    }

    public function selectedCount(): int
    {
        return count($this->selected);
    }

    /** @return Collection<string, Column> */
    public function columns(): Collection
    {
        return collect($this->component->getTable()->getVisibleColumns())
            // A column only shown on phones repeats what the others say.
            ->filter(fn ($column): bool => $column instanceof Column && ! $column instanceof ImageColumn
                && blank($column->getHiddenFrom()) && filled(self::plain($column->getLabel())));
    }

    public function column(string $label): ?Column
    {
        return self::match($this->columns(), $label, fn (Column $column): array => [self::plain($column->getLabel()), $column->getName()]);
    }

    /** What the cell shows on screen: "Paid", not 3. A dash drawn for "nothing" is nothing. */
    public function cell(Column $column, Model $record): string
    {
        $text = $this->cellText($column, $record);

        return in_array($text, ['—', '–', '-'], true) ? '' : $text;
    }

    private function cellText(Column $column, Model $record): string
    {
        $column->record($record);
        $column->clearCachedState();

        // Drawn by a view of the app: read the text it shows.
        if ($column instanceof ViewColumn) {
            return self::plain(new HtmlString(preg_replace('~<(script|style|svg|template)\b.*?</\1>~is', '', $column->toHtml())));
        }

        $state = $column->getState();
        $values = is_iterable($state) ? collect($state) : collect([$state]);

        return $values
            ->map(fn ($value): string => self::plain($column instanceof TextColumn ? $column->formatState($value) : $value))
            ->filter(filled(...))
            ->implode(', ');
    }

    /** Rows read for a summary; counts and totals always use every row. */
    public const int SAMPLE = 300;

    /**
     * How the rows split, and what is missing.
     *
     * @return array{groups: list<array{label: string, parts: list<array{label: string, count: int, percent: int}>}>, gaps: list<array{label: string, records: Collection<int, Model>}>}
     */
    public function insights(): array
    {
        $records = $this->rows()->limit(self::SAMPLE)->get();
        $groups = $gaps = [];

        foreach ($this->columns() as $column) {
            $label = self::plain($column->getLabel());
            $values = $records->map(fn (Model $record): string => $this->cell($column, $record));
            $filled = $values->filter(filled(...));

            // Empty everywhere is a field nobody uses, not something to chase.
            if ($filled->isNotEmpty() && $filled->count() < $values->count()) {
                $gaps[] = ['label' => $label, 'records' => $records->filter(fn (Model $record, int $index): bool => blank($values[$index]))->values()];
            }

            $counts = $filled->countBy()->sortDesc();

            // A few values that repeat: a status, a client. Not names, dates or amounts.
            if ($counts->count() >= 2 && $counts->count() <= 6 && $counts->max() > 1 && $filled->contains(fn (string $value): bool => ! is_numeric($value))) {
                $groups[] = ['label' => $label, 'parts' => $counts->map(fn (int $count, string $value): array => [
                    'label' => $value, 'count' => $count, 'percent' => (int) round($count * 100 / $filled->count()),
                ])->values()->all()];
            }
        }

        return ['groups' => array_slice($groups, 0, 3), 'gaps' => $gaps];
    }

    /** @return Collection<int, Column>  money and number columns worth adding up */
    public function amounts(): Collection
    {
        return $this->columns()
            ->filter(fn (Column $column): bool => $column instanceof TextColumn && ($column->isMoney() || $column->isNumeric()))
            ->reject(fn (Column $column): bool => (bool) preg_match('/(^|_)(id|sort|order|year|rate)$/', $column->getName()))
            ->values();
    }

    /** @return array{sum: float, count: int}|null  null when the column is not a number */
    public function total(Column $column): ?array
    {
        $values = $this->rows()->get()->map(function (Model $record) use ($column) {
            $column->record($record);
            $column->clearCachedState();

            return $column->getState();
        })->filter(filled(...));

        return $values->every(fn ($value): bool => is_numeric($value))
            ? ['sum' => (float) $values->sum(), 'count' => $values->count()]
            : null;
    }

    // --- Forms -------------------------------------------------------------------------------

    /** @return Collection<string, Field>  visible fields by state path; passwords are never read */
    public function fields(): Collection
    {
        $schema = match (true) {
            $this->window() !== null => $this->windowForm(),
            method_exists($this->component, 'getSchema') => $this->component->getSchema('form'),
            default => null,
        };

        return collect($schema?->getFlatFields() ?? [])
            ->filter(fn (Field $field): bool => ! self::isSecret($field) && ! self::isInsideBuilder($field) && filled(self::plain($field->getLabel())))
            ->keyBy(fn (Field $field): string => $field->getStatePath());
    }

    public function field(string $label): ?Field
    {
        return self::match($this->fields(), $label, fn (Field $field): array => [self::plain($field->getLabel()), $field->getName()]);
    }

    public function fieldValue(Field $field, int $limit = 200): string
    {
        $state = $field->getRawState();

        return match (true) {
            $field instanceof Select && ! $field->isMultiple() => blank($state) ? '' : self::plain($field->getOptionLabel()),
            $field instanceof Select => self::plain(implode(', ', $field->getOptionLabels())),
            $field instanceof Toggle, $field instanceof Checkbox => $state ? __('Yes') : __('No'),
            $field instanceof RichEditor => Str::limit(RichText::text($state), $limit),
            $field instanceof TagsInput => implode(', ', (array) $state),
            $field instanceof Repeater => __('Lines: :count', ['count' => count((array) $state)]),
            is_array($state) => __('Items: :count', ['count' => count(array_filter($state))]),
            default => self::plain($state),
        };
    }

    /** A value this field had or could get, as text. */
    public function valueText(Field $field, mixed $value, int $limit = 6000): string
    {
        return Str::limit(match (true) {
            blank($value) => '',
            $field instanceof RichEditor => RichText::text($value),
            $field instanceof Select, $field instanceof Radio, $field instanceof ToggleButtons => collect((array) $value)
                ->map(fn (mixed $key): string => is_scalar($key) ? self::plain(collect($field->getOptions())->mapWithKeys(fn (mixed $option, int|string $at): array => is_array($option) ? $option : [$at => $option])->get($key) ?? $key) : '')
                ->implode(', '),
            $field instanceof TagsInput => implode(', ', (array) $value),
            is_array($value) => __('Items: :count', ['count' => count(array_filter($value))]),
            default => is_string($value) ? $value : self::plain($value),
        }, $limit);
    }

    /**
     * @param  array<string, mixed>  $before  old values by state path, from the browser
     * @return list<array{field: string, label: string, before?: string}>
     */
    public function unsavedChanges(array $before): array
    {
        if ($before === []) {
            return [];
        }

        return $this->fields()->map(function (Field $field, string $path) use ($before): ?array {
            $change = ['field' => $field->getName(), 'label' => self::plain($field->getLabel())];

            if (! array_key_exists($path, $before)) {
                // Something inside it: files, lines.
                return collect($before)->keys()->contains(fn (string $changed): bool => str_starts_with($changed, "{$path}.")) ? $change : null;
            }

            $old = $this->valueText($field, $before[$path]);

            // An editor may write the same text in another way when it loads.
            return self::plain($old) === self::plain($this->valueText($field, $field->getRawState())) ? null : [...$change, 'before' => $old === '' ? '(empty)' : $old];
        })->filter()->values()->all();
    }

    /** @return Collection<string, Field> */
    public function missingFields(): Collection
    {
        return $this->fields()->filter(fn (Field $field): bool => $field->isRequired() && ! $field->isDisabled() && blank($field->getRawState()));
    }

    // --- View pages --------------------------------------------------------------------------

    /** @return list<string>  names of what this page shows without a value */
    public function emptyEntries(): array
    {
        $filled = array_column($this->entries(), 'label');
        $schema = method_exists($this->component, 'getSchema') ? $this->component->getSchema('infolist') : null;

        return collect($schema?->getFlatComponents() ?? [])
            ->filter(fn ($entry): bool => $entry instanceof TextEntry && blank($entry->getState()))
            ->map(fn (Entry $entry): string => self::plain($entry->getLabel()))
            ->filter(filled(...))->diff($filled)->unique()->values()->all();
    }

    /** @return list<array{label: string, value: string}> */
    public function entries(int $limit = 3000): array
    {
        $schema = method_exists($this->component, 'getSchema') ? $this->component->getSchema('infolist') : null;

        return collect($schema?->getFlatComponents() ?? [])
            ->filter(fn ($entry): bool => $entry instanceof Entry && ! self::isNested($entry->getState()) && ! preg_match(self::SECRET, $entry->getName()))
            ->map(function (Entry $entry) use ($limit): array {
                $state = $entry->getState();
                $value = collect(is_iterable($state) ? $state : [$state])
                    ->map(fn ($item): string => self::plain($entry instanceof TextEntry ? $entry->formatState($item) : $item))
                    ->filter(filled(...))->implode(', ');

                return ['label' => self::plain($entry->getLabel()), 'value' => Str::limit($value, $limit)];
            })
            ->filter(fn (array $entry): bool => filled($entry['label']) && filled($entry['value']))
            ->values()->all();
    }

    // -----------------------------------------------------------------------------------------

    /** Blocks of a page builder can hold anything, passwords included: they are never read. */
    private static function isInsideBuilder(Field $field): bool
    {
        for ($parent = $field->getContainer()->getParentComponent(); $parent !== null; $parent = $parent->getContainer()->getParentComponent()) {
            if ($parent instanceof Block || $parent instanceof BuilderField) {
                return true;
            }
        }

        return false;
    }

    /** Lists of blocks or rows are not a value to show, and may hold secrets. */
    private static function isNested(mixed $state): bool
    {
        return is_iterable($state) && collect($state)->contains(fn (mixed $item): bool => is_array($item));
    }

    private static function isSecret(Field $field): bool
    {
        return ($field instanceof TextInput && $field->isPassword())
            || preg_match(self::SECRET, $field->getStatePath()) === 1;
    }

    public static function plain(mixed $value): string
    {
        $value = match (true) {
            $value instanceof \BackedEnum => method_exists($value, 'getLabel') ? $value->getLabel() : $value->value,
            $value instanceof Htmlable => str_replace('<', ' <', $value->toHtml()),
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $value ? __('Yes') : __('No'),
            is_scalar($value) => $value,
            $value instanceof \Stringable => (string) $value,
            default => '',
        };

        return Str::squish(html_entity_decode(strip_tags((string) $value)));
    }

    /**
     * The item whose name is the closest to what was typed: exact, then the start, then a small typing mistake.
     *
     * @template T
     *
     * @param  Collection<array-key, T>  $items
     * @return T|null
     */
    public static function match(Collection $items, string $typed, \Closure $names): mixed
    {
        $clean = fn (string $name): string => Str::of($name)->ascii()->lower()->replace(['_', '-'], ' ')->squish()->value();
        $typed = $clean($typed);
        $score = fn ($item): int => collect($names($item))->filter()->map(function (string $name) use ($clean, $typed): int {
            $name = $clean($name);

            return match (true) {
                $name === $typed => 0,
                $typed !== '' && (str_starts_with($name, $typed) || str_contains(" {$name} ", " {$typed} ")) => 1,
                mb_strlen($typed) > 3 && levenshtein($name, $typed) <= 2 => 2,
                default => 9,
            };
        })->min() ?? 9;

        $best = $items->sortBy($score)->first();

        return $best !== null && $score($best) < 9 ? $best : null;
    }
}
