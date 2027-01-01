# Agents and engines

## Your own agent

For most changes. The agent is a normal [laravel/ai agent](https://laravel.com/docs/ai#agents).

```php
use Laravel\Ai\Attributes\MaxSteps;
use Slimani\AiAssistant\Ai\PanelAgent;
use Slimani\AiAssistant\Ai\Tools;

#[MaxSteps(20)]
class NewsroomAgent extends PanelAgent
{
    // Without the save button.
    public const array PAGE_TOOLS = [
        Tools\ReadPage::class, Tools\LookUp::class, Tools\OpenPage::class,
        Tools\ChangeView::class, Tools\FillForm::class, Tools\SuggestTexts::class,
    ];

    protected function role(): string
    {
        return parent::role()."\n- Follow the style guide: short titles, no exclamation marks.";
    }

    protected function maxConversationMessages(): int
    {
        return 20;
    }
}
```

```php
AssistantPlugin::make()->agent(NewsroomAgent::class)
```

Test it with `NewsroomAgent::fake(['An answer.'])`.

## Your own engine

An engine gets the message and returns a `Reply`. It can be a few lines without any AI:

```php
use Slimani\AiAssistant\Engines\Engine;
use Slimani\AiAssistant\PageTools;
use Slimani\AiAssistant\Reply;

class CountingEngine implements Engine
{
    public function reply(string $message, Closure $keepPage, array $files = [], string $conversation = ''): Reply
    {
        // Keeps the open page under an id of yours, for PageTools.
        $session = $keepPage((string) Str::ulid());
        (new PageTools($session))->summary();

        // What the tools want to show and do.
        return $session->pull();
    }

    public function suggestions(?OpenPage $page): array
    {
        return [['icon' => 'heroicon-o-table-cells', 'title' => 'Sum up', 'hint' => 'Totals and gaps']];
    }
}
```

### Answering later

Implement `Deferred` too, and return `Reply::pending($token)`. The chat asks `check($token)` every second until it gets a `Reply`.

| | |
|---|---|
| `check($token)` | the answer, or null while it is written. **Check that it belongs to the user.** |
| `decide($token, $approved)` | the yes or no to `Reply::approval()` |
| `forget()` | a new conversation begins |
| `delete($conversation)` | a chat was deleted |

The settings of the chat work with your engine too: read them with `app(Settings::class)->shared()`. Something only your engine can answer with is offered there beside the models:

```php
->engine(MyEngine::class)->settings()
->engineProvider('my-agent', 'My agent', fn (): array => ['small', 'large'])
```

Implement `Limited` for `->showLimits()`: `limits()` returns the messages left, the limit, and when they come back.

`Slimani\AiAssistant\Engines\AiEngine` and `Jobs\AnswerMessage` are the complete example.

### What a reply can hold

```php
Reply::make('Text')
    ->markdown('**Text of a model**, its HTML is dropped')
    ->stats([['label' => 'Rows', 'value' => '12']])
    ->fields('Filled in', [['label' => 'Title', 'value' => 'Hello']])
    ->view([['label' => 'Open', 'url' => $url, 'icon' => 'heroicon-o-eye']])
    ->approval($token, 'Delete 3 tasks?')
    ->step('Read the table')      // shown above the answer
    ->writtenBy('a-model', 1234)  // for showModel() and showUsage()
    ->sources([['url' => $url, 'title' => 'A page']]) // links to the web, under the answer
    ->open($url)                  // these happen on the page
    ->fill([['path' => 'data.title', 'value' => 'Hello']])
    ->refresh();
```
