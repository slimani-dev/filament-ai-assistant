# Tools

A tool is something the assistant can do. The plugin comes with tools for the open page; you add the ones of your app.

```php
AssistantPlugin::make()->tools([SearchArticles::class, PublishArticle::class])
```

Classes are made by the container. Objects are fine too, and `->tools()` can be called several times.

## Who may use what

Give a closure. It is called for every answer, with the user signed in:

```php
->tools(fn (): array => auth()->user()->isAdmin() ? [RefundOrder::class] : [])
```

Tools run in a queue, as the user who wrote the message, in the panel and tenant they wrote from. Still check permissions inside the tool: a model can be talked into calling it with anything.

```php
public function handle(Request $request): string
{
    $article = Article::findOrFail($request['id']);
    Gate::authorize('update', $article);
    // …
}
```

## Asking first

For what costs money, is public or cannot be undone. The chat shows what will be done, with the exact values, and two buttons:

```php
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;

class PublishArticle implements Approvable, Tool
{
    use InteractsWithApprovals;
    // …
}
```

To ask only sometimes:

```php
protected function needsApproval(Request $request): Approval|bool
{
    return $request['amount'] > 1000;
}
```

## Tools that work on the open page

Extend `PageTool`. `$this->page` is `Slimani\AiAssistant\PageTools`, with everything the built-in tools use:

```php
use Laravel\Ai\Tools\Request;
use Slimani\AiAssistant\Ai\Tools\PageTool;

class PrepareInvoice extends PageTool
{
    public function description(): string
    {
        return 'Opens a new invoice for a client, filled in from the last one.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['client' => $schema->string()->required()];
    }

    protected function use(Request $request): array
    {
        $last = Invoice::query()->whereRelation('client', 'name', $request['client'])->latest()->first();

        return $this->page->open('invoices', mode: 'create', values: [
            ['field' => 'client_id', 'value' => $request['client']],
            ['field' => 'terms', 'value' => $last?->terms],
        ]);
    }
}
```

A page tool needs an open page, so register it on your own agent and not with `->tools()`:

```php
class MyAgent extends PanelAgent
{
    public const array PAGE_TOOLS = [...parent::PAGE_TOOLS, PrepareInvoice::class];
}
```

| `$this->page->` | |
|---|---|
| `read($rows, $skip, $part)` | the page, or a part of it, as it is now |
| `state($field)` | what a field of the open form holds, not as text: the id behind a select (often as a string), the key of a file. By its exact name; null for a secret |
| `set($field, $state, $shown)` | puts a value in a field as the form keeps it, for what `fill` cannot do, such as a file. Nothing is checked: never pass on what the model wrote. `$shown` is the value in words, for the chat |
| `files()` | the files sent with this message: `disk`, `path`, `name`, `mime` |
| `lookUp($page, $record, $search, $rows)` | another page, without opening it |
| `open($page, $record, $mode, $values)` | goes there; `$mode` is view, edit or create |
| `changeView($changes)` | search, filters, order, tabs, periods |
| `fill($values)` | fills the open form, by field name or label |
| `suggest($texts)` | proposes texts, with Accept and Undo |
| `summary()` | cards with counted numbers |
| `save()` | presses the save button of the form |
| `buttons($items)` | buttons under the answer |

## Built-in tools

`read_page`, `look_up`, `open_page`, `change_view`, `show_table_summary`, `fill_form`, `suggest_texts`, `save_form`, `show_buttons`. Take one out by leaving it out of `PAGE_TOOLS` on your own agent.

## Laravel MCP tools

Tools of an MCP server made with `laravel/mcp` work as they are:

```php
->tools([App\Mcp\Tools\ListTasks::class])
```

To ask first, wrap one: `(new McpServerTool(app(DeleteTasks::class)))->requireApproval()`.

## Writing good tools

- Say in the description **when** to use it, not only what it does.
- Accept names and answer with ids: "Several match, ask which one" with the choices beats an exception.
- Return little. Ten rows with four columns are read better than everything.
- Return what was really saved, so the assistant can say it.
