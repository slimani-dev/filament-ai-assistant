<?php

namespace Slimani\Assistant\Support;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** What the panel contains, as far as this user may see it. */
class Resources
{
    /** @return Collection<int, class-string> */
    public function all(): Collection
    {
        return collect(Filament::getResources())->filter(fn (string $resource): bool => $resource::canAccess())->values();
    }

    /** @return class-string|null */
    public function find(string $name): ?string
    {
        return OpenPage::match($this->all(), $name, fn (string $resource): array => [
            $resource::getModelLabel(), $resource::getPluralModelLabel(), (string) $resource::getNavigationLabel(), class_basename($resource::getModel()),
        ]);
    }

    /**
     * Records by id or by what their title contains; one exact title wins.
     *
     * @param  class-string  $resource
     * @return Collection<int, Model>
     */
    public function records(string $resource, string $wanted): Collection
    {
        $query = fn () => $resource::getEloquentQuery();
        $title = $resource::getRecordTitleAttribute();

        if (ctype_digit($wanted) && $record = $query()->find((int) $wanted)) {
            return collect([$record]);
        }

        if ($title === null || ! Schema::hasColumn((new ($resource::getModel()))->getTable(), $title)) {
            return collect();
        }

        $found = $query()->where($title, 'like', '%'.str_replace(['%', '_'], ' ', $wanted).'%')->limit(6)->get()->toBase();
        $exact = $found->filter(fn (Model $record): bool => mb_strtolower(OpenPage::plain($record->getAttribute($title))) === mb_strtolower($wanted));

        return $exact->count() === 1 ? $exact->values() : $found;
    }

    /** @return array{label: string, url: string, icon: string} */
    public function listLink(string $resource): array
    {
        return ['label' => __('All :items', ['items' => $resource::getPluralModelLabel()]), 'url' => $resource::getUrl(), 'icon' => 'heroicon-o-list-bullet'];
    }

    /** @return list<array{label: string, url: string, icon: string}>  only what this user may open */
    public function recordLinks(string $resource, Model $record): array
    {
        return array_values(array_filter([
            $resource::hasPage('view') && $resource::canView($record)
                ? ['page' => 'view', 'label' => __('View :item', ['item' => $resource::getModelLabel()]), 'url' => $resource::getUrl('view', ['record' => $record]), 'icon' => 'heroicon-o-eye'] : null,
            $resource::hasPage('edit') && $resource::canEdit($record)
                ? ['page' => 'edit', 'label' => __('Edit'), 'url' => $resource::getUrl('edit', ['record' => $record]), 'icon' => 'heroicon-o-pencil-square'] : null,
        ]));
    }

    /**
     * Buttons for the records an answer talks about: the ones it names, or else the ones it just created.
     *
     * @return list<array{label: string, url: string, icon: string}>
     */
    public function mentioned(string $text, ?\DateTimeInterface $since = null, int $limit = 3): array
    {
        $new = $named = [];

        foreach ($this->all() as $resource) {
            $model = $resource::getModel();
            $table = (new $model)->getTable();
            $title = $resource::getRecordTitleAttribute();

            if ($title === null || ! Schema::hasColumn($table, $title)) {
                continue;
            }

            foreach ($resource::getEloquentQuery()->latest((new $model)->getKeyName())->limit(300)->get() as $record) {
                $name = OpenPage::plain($record->getAttribute($title));
                $isNew = $since !== null && $record->getAttribute('created_at') >= $since;
                $position = mb_strlen($name) > 3 ? mb_stripos($text, $name) : false;

                if (! $isNew && $position === false) {
                    continue;
                }

                $link = $this->recordLinks($resource, $record)[0] ?? null;

                if ($link !== null) {
                    $link['label'] = Str::limit($name, 32) ?: $link['label'];
                    $position === false ? $new[] = $link : $named[] = [...$link, 'at' => $position];
                }
            }
        }

        // Records can also be created by something else at the same moment: what the answer names comes first.
        return ($named === [] ? collect($new) : collect($named)->sortBy('at')->map(fn (array $link): array => array_diff_key($link, ['at' => true])))
            ->unique('url')->take($limit)->values()->all();
    }
}
