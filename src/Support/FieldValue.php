<?php

namespace Slimani\Assistant\Support;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Illuminate\Support\Facades\Date;
use Throwable;

/** Turns what somebody wrote into what the field stores, using the field's own options and search. */
class FieldValue
{
    private const array DATES = ['aujourd\'hui' => 'today', 'demain' => 'tomorrow', 'hier' => 'yesterday', 'غدا' => 'tomorrow', 'اليوم' => 'today'];

    /** @return array{0: mixed, 1: ?string}  the value, or a sentence saying why it cannot be used */
    public static function read(Field $field, string $typed): array
    {
        $typed = trim($typed, " \"'");
        $label = OpenPage::plain($field->getLabel());

        if ($field->isDisabled()) {
            return [null, "{$label} cannot be edited."];
        }

        return match (true) {
            $field instanceof Select, $field instanceof Radio, $field instanceof ToggleButtons => self::option($field, $typed, $label),
            $field instanceof DateTimePicker => self::date($field, $typed, $label),
            $field instanceof Toggle => [in_array(mb_strtolower($typed), ['yes', 'on', 'true', '1', 'oui'], true), null],
            $field instanceof TextInput && $field->isNumeric() => is_numeric($number = str_replace([' ', ','], ['', '.'], $typed))
                ? [$number + 0, null]
                : [null, "{$label} must be a number."],
            $field instanceof TextInput, $field instanceof Textarea => [$typed, null],
            default => [null, "I cannot fill {$label} yet."],
        };
    }

    /** @return array{0: mixed, 1: ?string} */
    private static function option(Select|Radio|ToggleButtons $field, string $typed, string $label): array
    {
        $options = $field->getOptions();

        if ($field instanceof Select && $field->isSearchable()) {
            $options = $field->getSearchResults($typed) + $options;
        }

        // Grouped options: one flat list.
        $flat = [];
        foreach ($options as $key => $option) {
            is_array($option) ? $flat += $option : $flat[$key] = $option;
        }

        $names = collect($flat)->map(fn ($name, $key): array => ['key' => $key, 'name' => OpenPage::plain($name)])->values();
        $found = OpenPage::match($names, $typed, fn (array $option): array => [$option['name'], (string) $option['key']]);
        $same = $names->filter(fn (array $option): bool => str_contains(mb_strtolower($option['name']), mb_strtolower($typed)));

        if ($found !== null && mb_strtolower($found['name']) !== mb_strtolower($typed) && $same->count() > 1) {
            return [null, "Which {$label}? ".$same->pluck('name')->take(6)->implode(', ')];
        }

        return $found === null
            ? [null, "No {$label} matches “{$typed}”."]
            : [$field instanceof Select && $field->isMultiple() ? [$found['key']] : $found['key'], null];
    }

    /** @return array{0: mixed, 1: ?string} */
    private static function date(DateTimePicker $field, string $typed, string $label): array
    {
        try {
            $date = Date::parse(self::DATES[mb_strtolower($typed)] ?? $typed);
        } catch (Throwable) {
            return [null, "I do not understand the date “{$typed}” for {$label}."];
        }

        return [$field instanceof DatePicker ? $date->format('Y-m-d') : $date->format('Y-m-d H:i:s'), null];
    }
}
