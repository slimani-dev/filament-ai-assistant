# Skills

A skill is a set of instructions for one kind of work. The model sees only its name and description, and reads the rest when the work comes up. So they can be long without costing anything in other chats.

They are the skills of `laravel/ai`: a folder with a `SKILL.md`, and other files next to it if you need them.

```
resources/skills/read-invoice/SKILL.md
```

```md
---
name: read-invoice
description: Fills in a purchase from an invoice in PDF. Use it when an invoice is attached.
---
1. Read the number, the date, the supplier and the lines from the PDF.
2. Fill in the form with fill_form. Leave out what is not in the PDF.
3. Call attach_invoice, so the PDF is kept with the purchase.
```

```php
AssistantPlugin::make()->skills(resource_path('skills'))
```

`->skills()` also takes `Laravel\Ai\Skills\Skill` objects, a list, or a closure to choose for the signed-in user. A skill gives no permissions: what the assistant can do is in its [tools](tools.md).

## On a page

A [suggestion](pages.md#assistantsuggestions) can name a skill. Choosing it sends the message together with the skill to use:

```php
public function assistantSuggestions(): array
{
    return [[
        'icon' => 'heroicon-o-document-magnifying-glass',
        'title' => __('Read an invoice'),
        'hint' => __('Drop the PDF here'),
        'skill' => 'read-invoice',
        'files' => ['application/pdf'],
        'auto_send' => true,
    ]];
}
```

| | |
|---|---|
| `skill` | the name of a skill given to `->skills()` |
| `files` | mime types, `image/*` works too. Files of these types sent **without any text** run this suggestion. With text, the text counts |
| `auto_send` | such a file is sent as soon as it is dropped or attached, without pressing Send |

`auto_send` is off unless you set it: the file goes to your AI provider at once, and the user cannot take it back. Nothing is sent by itself while something is typed, while an answer is being written, or when the user hides the page from the assistant.

`files` and `auto_send` also work without a skill, with a `prompt`.

## Keeping the file

A [tool of your own](tools.md#tools-that-work-on-the-open-page) can take the file and put it in the form:

```php
protected function use(Request $request): array
{
    $file = $this->page->files()[0] ?? null;

    if ($file === null) {
        return ['error' => 'No file was sent with this message.'];
    }

    $path = 'invoices/'.Str::ulid().'.pdf';
    Storage::disk('local')->put($path, Storage::disk($file['disk'])->get($file['path']));
    $invoice = InvoiceFile::create(['path' => $path, 'name' => $file['name']]);

    return $this->page->set('invoice_file_id', $invoice->id, shown: $file['name']);
}
```

Check the type (`$file['mime']`) and the permissions of the user, as in any upload.
