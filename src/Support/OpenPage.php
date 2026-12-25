<?php

namespace Slimani\Assistant\Support;

use Filament\Forms\Components\Builder as BuilderField;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Pages\ViewRecord;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Mechanisms\HandleComponents\HandleComponents;

use function Livewire\trigger;

/**
 * The page the user is looking at, rebuilt on the server from the state Livewire signed for the
 * browser: same filters, search, ticked rows and unsaved form values. A changed state is refused.
 */
class OpenPage
{
    /** @param  list<string>  $selected */
    private function __construct(public readonly Component $component, private readonly array $selected, private readonly ?string $url = null) {}

    /** @param  list<string>  $selected  keys of the ticked table rows */
    public static function fromSnapshot(?string $snapshot, array $selected = [], ?string $url = null): ?self
    {
        $state = json_decode((string) $snapshot, true);

        if (! is_array($state) || ! isset($state['data'], $state['memo'], $state['checksum'])) {
            return null;
        }

        [$component, $context] = app(HandleComponents::class)->fromSnapshot($state);
        trigger('hydrate', $component, $state['memo'], $context);

        $page = new self($component, $selected, $url);

        return $page->isAllowed() ? $page : null;
    }

    private function isAllowed(): bool
    {
        if (! $this->component instanceof ResourcePage) {
            return true;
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
        $title = method_exists($this->component, 'getTitle') ? $this->component->getTitle() : class_basename($this->component);

        return self::plain($title);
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
        return $this->component instanceof HasTable;
    }

    public function hasForm(): bool
    {
        return ! $this->component instanceof ViewRecord && $this->fields()->isNotEmpty();
    }

    /** The method that saves the open form. */
    public function submitMethod(): ?string
    {
        return match (true) {
            $this->component instanceof CreateRecord => 'create',
            $this->component instanceof EditRecord => 'save',
            default => null,
        };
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
        $schema = method_exists($this->component, 'getSchema') ? $this->component->getSchema('form') : null;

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
            $field instanceof Toggle => $state ? __('Yes') : __('No'),
            $field instanceof RichEditor => Str::limit(self::plain($field->getState()), $limit),
            $field instanceof Repeater => __('Lines: :count', ['count' => count((array) $state)]),
            is_array($state) => __('Items: :count', ['count' => count(array_filter($state))]),
            default => self::plain($state),
        };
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
    public function entries(): array
    {
        $schema = method_exists($this->component, 'getSchema') ? $this->component->getSchema('infolist') : null;

        return collect($schema?->getFlatComponents() ?? [])
            ->filter(fn ($entry): bool => $entry instanceof Entry && ! self::isNested($entry->getState()) && ! preg_match('/password|secret|token|credential/i', $entry->getName()))
            ->map(function (Entry $entry): array {
                $state = $entry->getState();
                $value = collect(is_iterable($state) ? $state : [$state])
                    ->map(fn ($item): string => self::plain($entry instanceof TextEntry ? $entry->formatState($item) : $item))
                    ->filter(filled(...))->implode(', ');

                return ['label' => self::plain($entry->getLabel()), 'value' => Str::limit($value, 200)];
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
            || preg_match('/password|secret|token|credential|api_?key/i', $field->getStatePath()) === 1;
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
