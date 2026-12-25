<?php

namespace Slimani\Assistant\Support;

use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Support\Collection;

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

    /** @return list<array{title: string, hint: string, url: string}> */
    public function search(string $text, int $limit = 8): array
    {
        return collect(Filament::getGlobalSearchProvider()->getResults($text)?->getCategories() ?? [])
            ->flatMap(fn (iterable $results, string $category): array => collect($results)->map(fn (GlobalSearchResult $result): array => [
                'title' => OpenPage::plain($result->title), 'hint' => $category, 'url' => $result->url,
            ])->all())
            ->take($limit)->values()->all();
    }
}
