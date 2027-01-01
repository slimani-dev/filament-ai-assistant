# Filament AI Assistant

[![Tests](https://img.shields.io/github/actions/workflow/status/slimani-dev/filament-ai-assistant/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/slimani-dev/filament-ai-assistant/actions/workflows/run-tests.yml)
[![PHPStan](https://img.shields.io/github/actions/workflow/status/slimani-dev/filament-ai-assistant/phpstan.yml?branch=main&label=phpstan&style=flat-square)](https://github.com/slimani-dev/filament-ai-assistant/actions/workflows/phpstan.yml)
[![Latest version](https://img.shields.io/packagist/v/slimani/filament-ai-assistant.svg?style=flat-square)](https://packagist.org/packages/slimani/filament-ai-assistant)
[![License](https://img.shields.io/packagist/l/slimani/filament-ai-assistant.svg?style=flat-square)](LICENSE)

An AI assistant that sits beside your Filament pages. It sees what is on the screen, also what was typed and not saved yet, and works the page with you: it fills forms, corrects texts, filters tables, opens pages, and uses the tools you write.

![The assistant filled a form that is not saved yet](https://raw.githubusercontent.com/slimani-dev/filament-ai-assistant/main/art/fill-form.png)

## What it does

- **Reads the open page**: tables with their search, filters and ticked rows, forms with unsaved changes, records, charts, figures, slide-overs.
- **Fills forms in front of the user**, with real options ("the client called Harbour"), and never saves by itself. A field the user changed meanwhile is not overwritten: the new value is proposed instead.
- **Corrects texts** with every change marked, and Accept and Undo. Plain text, Markdown and rich editors.
- **Works the page**: search, filters, order, tabs, chart periods.
- **Sums up tables** with numbers counted by the database, not by the model.
- **Knows the rest of the panel**: it reads or opens any resource, with the permissions of the user.
- **Searches the web** when you allow it, and shows where an answer comes from.
- **Goes on with another model** when the first is at its limit or down, and can use a key of each user.
- **Settings in the chat**: models and keys, MCP servers, skills and instructions, for everyone and for each user.
- **Uses your own tools**, and asks the user first for the ones that need a yes.
- Files (pictures, PDF, text), several chats, a resizable panel, dark mode, mobile, English, French and Arabic (right to left).

It works with every text provider of [laravel/ai](https://laravel.com/docs/ai): OpenAI, Anthropic, Gemini, Ollama, OpenRouter and others.

## Requirements

PHP 8.3+, Laravel 12.62+ or 13.15+, Filament 5, and a queue worker (recommended).

## Installation

```bash
composer require slimani/filament-ai-assistant
php artisan filament:assets
```

Conversations are remembered with `laravel/ai`. If your app does not use it yet, publish its config and tables:

```bash
php artisan vendor:publish --provider="Laravel\Ai\AiServiceProvider"
php artisan migrate
```

Put the key of your provider in `.env`, such as `OPENAI_API_KEY=…`, and choose the default provider in `config/ai.php`.

Add the plugin to your panel:

```php
use Slimani\AiAssistant\AssistantPlugin;

$panel->plugin(
    AssistantPlugin::make()
        ->instructions('This is the back office of a news website. Articles are written in French.')
);
```

Run a queue worker, and an **Assistant** button appears in the top bar.

```bash
php artisan queue:work
```

> With `QUEUE_CONNECTION=sync` it works too, but the request waits for the answer, and what the assistant does on the page happens together with the answer instead of during it.

> With `->spa()` on the panel the chat stays where it is while pages change beside it. Without it pages load in full, and the chat is drawn again with each of them.

## Options

```php
AssistantPlugin::make()
    ->instructions(fn (): string => 'You talk to '.auth()->user()->name.'.')
    ->provider('gemini', 'the-model-you-want')            // default: config/ai.php
    ->provider(['gemini' => null, 'openai' => null])      // or several, tried in this order
    ->tools([SearchArticles::class, PublishArticle::class])
    ->label(fn (): string => __('Newsroom assistant'))    // the button in the top bar, “Assistant” by default
    ->visible(fn (): bool => auth()->user()->isEditor())  // who sees the assistant
    ->models([…])                                         // instead of provider(), see “Several models”
    ->webSearch()                                         // off by default, see “Web search”
    ->rateLimit(20, perDay: 200)                          // messages of each user in a minute, and in 24 hours
    ->showModel()                                         // under each answer: the model that wrote it
    ->showUsage()                                         // … and the tokens it took
    ->showLimits()                                        // under the text box: messages left, and when they come back
    ->disclaimer('AI can make mistakes.')                 // your own words under the text box, or false for none
    ->suggestions(fn (?OpenPage $page): ?array => null)   // see “Suggestions”
    ->settings(fn (): bool => auth()->user()->isAdmin())  // a gear with the settings, see “Settings in the chat”
    ->telegram()                                          // off by default, see “Telegram”
    ->agent(MyAgent::class)                               // see "Your own agent"
    ->engine(MyEngine::class);                            // see "Your own engine"
```

`showLimits()` counts the messages of `rateLimit()`, not what is left at your provider, which does not tell. Behind a shared key the provider can refuse earlier; then the chat says when to ask again.

The `show…` options and `disclaimer()` also take a closure, to show them to some users only.

### Web search

```php
->webSearch(max: 5, allow: ['laravel.com', 'filamentphp.com'], city: 'Algiers', country: 'DZ')
```

The provider of the model does the search, and the sources are shown as links under the answer. The assistant looks in your application first, and is told to keep private data out of its searches and to say what comes from the web.

| Provider | Search | `max` | `allow` | Place | `fetch` |
|---|---|---|---|---|---|
| Anthropic, OpenRouter | ✓ | ✓ | ✓ | ✓ | ✓ |
| OpenAI, Azure OpenAI | ✓ | | ✓ | ✓ | |
| xAI | ✓ | | ✓ | | |
| Gemini 3 and later | ✓ | | | | ✓ |
| Groq | ✓ | | | | |

- Other providers, and the Gemma models, answer without searching.
- With `allow`, a provider that cannot keep to the list does not search at all.
- `fetch: true` also lets the model open a page by its address. An address can carry data out of your application, so use it together with `allow`.
- Searches are billed by the provider, apart from the tokens, and some plans have none. When only the search is refused, the assistant answers without it, the chat says “Could not reach the web”, and a warning is logged.

#### With any model

Some models have no search, and some plans refuse it. Then let [Tavily](https://tavily.com) search:

```php
->webSearch(allow: ['laravel.com'])->tavily(config('services.tavily.key'))
```

- It works with every model that can use tools, and `max` (searches in one answer), `allow` and `country` apply to all of them.
- The user can name a site: “look on example.com for …” searches only there.
- The assistant can also read a page: one it found, an address the user wrote, or a page of the same site linked there. Your server opens it and keeps its links, social profiles, pictures and the data it gives to search engines, so “complete my profile from example.com” works. Private addresses are refused. Tavily reads the pages that need JavaScript.
- For a picture in a file field, write a tool: `app(Web::class)->picture($url)` gives the contents of a picture of a page that was read, and `PageTools::set()` puts what you saved in the field. With `fetch: true` any address, see above.
- A key is free for a number of searches each month. Without one Tavily takes only a few requests from each internet address, and may refuse the first one where many share it.
- With `settings()` the key can be put in the settings of the chat instead.
- What is searched is sent to Tavily.

### Several models

The first one answers. The next takes over when it is at its limit, down, or its key is refused:

```php
use Slimani\AiAssistant\AiModel;

->models(fn (): array => [
    AiModel::make('gemini', 'the-model-you-want')->key(auth()->user()->ai_key)->label('Your own key'),
    AiModel::make('gemini', 'a-smaller-model'),
    AiModel::make('openai'),
])
```

- The closure is asked for every answer, with the user signed in, so each user can have models and a key of their own.
- `key()` is used instead of the one in `config/ai.php`. A model given an empty key is left out. Keep keys in a column with the `encrypted` cast.
- `label()` is shown by `showModel()` instead of the name of the model.
- A model that reached its limit is not asked first again until the time its provider gave, or for a minute.
- Another model takes over only before the first step is done. Later it could do something twice, so the answer stops and says so.

### Settings in the chat

A gear at the top of the chat, for what you would rather not put in code:

```php
->settings(fn (): bool => auth()->user()->isAdmin(), personal: true)
```

- **The first argument** says who sets things for everyone: the models in order with their keys, MCP servers, skills, and instructions. These people decide what the assistant is told and which servers it talks to, so keep them few.
- **`personal`** says what users may have of their own. It is used for that user only, before what is set for everyone: see below.
- What is chosen there comes first, then the models in your code or `config/ai.php`.
- With tenants, each tenant has its own settings.
- MCP servers need `composer require laravel/mcp`. The assistant asks before it uses a tool that the server does not mark as read-only.

#### Of each user

What is set for everyone is the default. Each user can have their own beside it, and you choose what:

```php
->settings(
    fn (): bool => auth()->user()->isAdmin(),
    personal: ['models', 'web', 'instructions', 'skills' => fn (): bool => auth()->user()->isEditor()],
)
```

| Part | The user's own | And the one for everyone |
|---|---|---|
| `models` | asked first | takes over when theirs is at its limit |
| `web` | their Tavily key is used | not used for them |
| `mcp` | added to their chats | stays |
| `skills` | added; one with the same name replaces it | stays |
| `instructions` | added | stays |
| `telegram` | their own bot | not offered to them |

- `personal: true` allows all of them except `mcp`, `false` none. A closure can return a list too, and `SettingsPart` has the names.
- `mcp` must be named: your server then calls addresses that users give. Only `https` addresses on the public internet are called.
- A part you turn off is no longer used at once. What was saved in it stays, for when you turn it on again.

Everything is kept encrypted in one table, and keys are never shown again. Run `php artisan migrate` to create it.

Something else to set in your application? Add a tab. You keep what is entered:

```php
use Slimani\AiAssistant\SettingsTab;

class SignatureTab extends SettingsTab
{
    public function label(): string { return 'Signature'; }

    public function fields(): array { return [Textarea::make('text')->maxLength(500)]; }

    public function fill(): array { return ['text' => app(MailSettings::class)->signature]; }

    public function save(array $data): void { /* … or $this->refuse('text', 'Too long.') */ }
}
```

```php
->settingsTabs([SignatureTab::class])
```

For a screen of your own, give a Livewire component: `->settings(MyAssistantSettings::class)`.

### Telegram

Users talk to the same assistant from their phone, with text, voice notes, pictures, PDF and text files:

```php
->settings(fn (): bool => auth()->user()->isAdmin())->telegram()
```

1. Run `php artisan migrate`. A queue worker must run, and the site needs `https`.
2. Make a bot with [@BotFather](https://t.me/BotFather) and put its token in the settings of the chat, under Telegram. It is connected when you save.
3. Each user opens the settings, presses “Connect my Telegram”, then Start in Telegram. The link works once, for 10 minutes.

- It answers only connected accounts, in private chats, as their user: the same permissions, tenant, tools, limits and instructions as in the panel, checked again for each message.
- No page is open there. It can read the pages of the panel and use your tools, the web and MCP servers, but not fill in forms. What needs approval is asked with two buttons.
- `/new` starts a new conversation and `/stop` disconnects the account.
- Voice notes are written down by the first of your models whose provider can (OpenAI, Gemini, Groq, Mistral, OpenRouter…), then by `ai.default_for_transcription`.
- A bot works for one site. One that already works elsewhere is refused, not taken over.
- `telegram()` takes a closure to say who may. With `telegram` in `personal`, a user can bring a bot of their own.
- Messages and answers pass through Telegram, and bot chats there are not end-to-end encrypted.
- It needs the engine of the plugin, not one of your own.

### Suggestions

Cards on an empty chat, and small buttons above the text box all the time. They follow the open page. Return null to keep those of the plugin, or change them; `prompt` is sent instead of the title:

```php
->suggestions(fn (?OpenPage $page, array $defaults): ?array => $page?->resource() === InvoiceResource::class ? [
    ['icon' => 'heroicon-o-document-text', 'title' => 'Read an invoice', 'hint' => 'From a PDF you attach', 'prompt' => 'Fill in this form from the attached PDF. Leave out what is not in it.'],
    ...$defaults,
] : null)
```

For one page only, put them on that page: [`assistantSuggestions()`](docs/pages.md#assistantsuggestions).

### Skills

Longer instructions for one kind of work, which the assistant reads only when it needs them. They are [skills of laravel/ai](https://laravel.com/docs/ai): a folder with a `SKILL.md`.

```php
->skills(resource_path('skills'))
```

A page can offer one as a suggestion, and use it for files that are dropped without a word: [Skills](docs/skills.md).

Queue, time limit and file disk are in the config:

```bash
php artisan vendor:publish --tag="filament-ai-assistant-config"
```

Files sent in the chat stay on that disk. Clean them up from your scheduler:

```php
Schedule::command('filament-ai-assistant:prune --days=30')->daily();
```

## Your own tools

A tool is a class of `laravel/ai` (`php artisan make:tool SearchArticles`):

```php
class SearchArticles implements Tool
{
    public function description(): string
    {
        return 'Finds articles by a word in their title.';
    }

    public function handle(Request $request): string
    {
        return Article::query()->where('title', 'like', "%{$request['word']}%")
            ->limit(10)->get(['id', 'title', 'status'])->toJson();
    }

    public function schema(JsonSchema $schema): array
    {
        return ['word' => $schema->string()->required()];
    }
}
```

It runs with the user signed in, so `auth()->user()`, policies and the Filament tenant work as usual. **Check permissions in your tools as you would in a controller.**

[More about tools](docs/tools.md): asking for a yes, tools that work on the open page, tools per user, Laravel MCP tools.

## Your own pages

Resources and widgets need nothing. A custom page can tell the assistant what it shows and what can be changed:

```php
public string $day = '2027-01-05';

public function assistantContext(): array
{
    return ['meetings' => $this->meetings()->map->only(['id', 'title', 'time'])->all()];
}

public function assistantControls(): array
{
    return ['day (YYYY-MM-DD)' => ['path' => 'day', 'current' => $this->day]];
}
```

[More about pages](docs/pages.md): what is read, controls with choices, slide-overs, what is never read.

## Your own agent

Extend `Slimani\AiAssistant\Ai\PanelAgent` to change the general instructions, the page tools, the middleware or the length of the memory, and give it to `->agent()`. [Example](docs/engines.md#your-own-agent)

## Your own engine

The chat and the page tools do not depend on `laravel/ai`. Implement `Slimani\AiAssistant\Engines\Engine` to answer with anything else. [How](docs/engines.md)

## Privacy and safety

- What is on the open page is sent to your AI provider with each message. The user can hide the page with the eye button under the chat.
- Password fields, and fields or entries named like a secret (password, secret, token, credential, api key), are never read. Blocks of a `Builder` are never read either.
- The state of the page comes signed from Livewire: a changed one is refused. Everything is read with the resource's own permissions.
- Nothing is saved or deleted by the page tools. Only a create or edit form can be saved, with its own button, when the user asks.
- The state of the page is kept encrypted in the cache while an answer is written. Conversations are stored by `laravel/ai` in your database.

## Something does not work

| | |
|---|---|
| "Working…" for minutes | No queue worker is running, or it was not restarted after a deploy (`php artisan queue:restart`). |
| No styles | `php artisan filament:assets` |
| "The AI is not connected" | The key in `.env` is missing or wrong. |
| A slow answer comes twice | Set `ASSISTANT_TIMEOUT` below the `retry_after` of the queue connection. |
| Links open the wrong domain | Links are made in the queue: set `APP_URL`. |
| It does not do things on the page | The cache must be shared by the web server and the worker: not `array`. |

## Development

```bash
composer install
composer test
composer analyze
composer pint
```

See [CONTRIBUTING](CONTRIBUTING.md), [CHANGELOG](CHANGELOG.md) and [SECURITY](SECURITY.md). MIT license.
