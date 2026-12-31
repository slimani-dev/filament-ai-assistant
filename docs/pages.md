# Pages

## What is read

Nothing to set up for resources, relation managers, widgets and pages with a form or a table.

- **Tables**: all rows that match the search and filters (not only the page of the table), or the ticked ones, with the values as shown in the cells.
- **Forms**: visible fields with their label, type, options and value, also when it is not saved yet, and what was changed since the form was opened.
- **Records**: the entries of the infolist, and which are empty.
- **Around it**: charts, figures and tables on the page, by their title.
- **On top**: when a modal or slide-over with a form is open, that form is "the page".

## Custom pages

Three methods, all optional, on any Livewire page of the panel.

### `assistantContext()`

What the page shows. Keep it small, it goes with every message. Do not put secrets in it.

```php
/** @return array<string, mixed> */
public function assistantContext(): array
{
    return ['week' => $this->week, 'meetings' => $this->meetings()->map->only(['id', 'title', 'time'])->all()];
}
```

### `assistantSuggestions()`

Suggestions that belong to this page: cards on an empty chat, and buttons above the text box. They come before the usual ones, and leave when the user opens another page.

```php
/** @return list<array<string, mixed>> */
public function assistantSuggestions(): array
{
    return [[
        'icon' => 'heroicon-o-document-magnifying-glass',
        'title' => __('Read an invoice'),
        'hint' => __('Fills in this form from a PDF you attach'),
        'prompt' => __('Fill in this form from the attached PDF. Leave out what is not in it.'),
    ]];
}
```

`prompt` is what is sent; without it, the title. `skill`, `files` and `auto_send` are for [skills](skills.md). For suggestions on every page, use `->suggestions()` on the plugin.

### `assistantControls()`

Public properties the assistant may change, in front of the user. With `keys` (value => name) it must choose one; without, it can write any text.

```php
/** @return array<string, array{path: string, keys?: array<string, string>, current: ?string}> */
public function assistantControls(): array
{
    return [
        'view' => ['path' => 'view', 'keys' => ['week' => 'Week', 'month' => 'Month'], 'current' => $this->view],
        'day (YYYY-MM-DD)' => ['path' => 'day', 'current' => $this->day],
    ];
}
```

The name is what the model sees: write there what a value should look like. The value is set with `$wire.$set()`, so your `updated…()` hooks run as usual. Validate it as anything that comes from a browser.

## What is never read

Password inputs, fields and entries whose name contains password, secret, token, credential or api key, and everything inside a `Builder` field. For a page the user may not open, nothing is read.

To keep data away from the assistant, use the permissions of the resource: `look_up` reads what the user may read, and no more. `->visible()` on the plugin decides who gets the assistant at all.

## Languages

The interface comes in English, French and Arabic. Texts are JSON translations: put your own in `lang/{locale}.json` to change or add some. The assistant answers in the language it is written to.
