<?php

namespace Slimani\AiAssistant\Support;

use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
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
            return [null, __(':field cannot be edited.', ['field' => $label])];
        }

        return match (true) {
            $field instanceof Select, $field instanceof Radio, $field instanceof ToggleButtons => self::option($field, $typed, $label),
            $field instanceof DateTimePicker => self::date($field, $typed, $label),
            $field instanceof Toggle, $field instanceof Checkbox => [in_array(mb_strtolower($typed), ['yes', 'on', 'true', '1', 'oui', 'نعم'], true), null],
            $field instanceof TextInput && $field->isNumeric() => is_numeric($number = str_replace([' ', ','], ['', '.'], $typed))
                ? [$number + 0, null]
                : [null, __(':field must be a number.', ['field' => $label])],
            $field instanceof TextInput, $field instanceof Textarea, $field instanceof MarkdownEditor => [$typed, null],
            $field instanceof RichEditor => RichText::hasMoreThanText($field->getRawState())
                ? [null, __('“:field” has pictures or blocks that a new text would remove.', ['field' => $label])]
                : [RichText::document($field, $typed), null],
            $field instanceof TagsInput => [collect(preg_split('/[,،;\n]+/u', $typed))->map(fn (string $tag): string => trim($tag))->filter()->unique()->values()->all(), null],
            default => [null, __('I cannot fill this field yet: :field.', ['field' => $label])],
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
            return [null, __('Which one for “:field”? :choices', ['field' => $label, 'choices' => $same->pluck('name')->take(6)->implode(__(', '))])];
        }

        return $found === null
            ? [null, __('Nothing in “:field” matches “:text”.', ['field' => $label, 'text' => $typed])]
            : [$field instanceof Select && $field->isMultiple() ? [$found['key']] : $found['key'], null];
    }

    /** @return array{0: mixed, 1: ?string} */
    private static function date(DateTimePicker $field, string $typed, string $label): array
    {
        try {
            $date = Date::parse(self::DATES[mb_strtolower($typed)] ?? $typed);
        } catch (Throwable) {
            return [null, __('I do not understand the date “:text” for “:field”.', ['text' => $typed, 'field' => $label])];
        }

        return [$field instanceof DatePicker ? $date->format('Y-m-d') : $date->format('Y-m-d H:i:s'), null];
    }
}
