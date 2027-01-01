# Changelog

All notable changes to `filament-ai-assistant` will be documented in this file.

## v0.14.0 - 2027-01-01

### Added
- `->settingsTabs()`: tabs of your own in the settings of the chat.
- `->engineProvider()`: what only your own engine can answer with, offered among the models in the settings.
- A Tavily key is checked when it is saved. It costs no search.

## v0.13.0 - 2027-01-01

### Added
- `->telegram()`: users talk to the assistant from Telegram with text, voice notes, pictures and files, each with an account they connect and with their own permissions. The bot is set in the settings of the chat.
- Users can have more of their own in the settings: a Tavily key, skills, MCP servers and a Telegram bot, used instead of or beside the ones for everyone. `personal:` takes a list, to allow each part by itself.
- A saved Tavily key can be removed.

### Changed
- `personal: true` now allows all of this except MCP servers. Name the parts to keep what it was: `personal: ['models', 'instructions']`.
- Run `php artisan migrate`: there is a new table.

## v0.12.0 - 2027-01-01

### Added
- With `->tavily()` a page is opened by your server first, and its links, social profiles, pictures and structured data are kept. Tavily left out links that are only an icon. It still reads the pages that need JavaScript.
- An address stays known for the rest of the chat, and the pages it links to on the same site can be read too.
- `Web::picture()` for your own tools: a picture of a page that was read.
- Settings of the chat: one key is enough for all the models of a provider.

## v0.11.1 - 2027-01-01

### Added
- With `->tavily()` the user can name a site, and the assistant searches only there.

### Fixed
- An address the user wrote without `https://` or `www.` could not be read.
- The chat says “Could not reach the web”: it may be a page that could not be opened, not only a search.
- With web search on, the reminder to answer in the language of the user was no longer the last one.

## v0.11.0 - 2027-01-01

### Added
- `->tavily()`: searches the web with Tavily instead of the provider of the model, so every model that can use tools can search, and `allow` works with all of them. The key can also be put in the settings of the chat.
- With it the assistant can read a page it found, or an address the user wrote.

## v0.10.1 - 2027-01-01

### Fixed
- When the web search was refused, or the model has none, the assistant could answer from memory as if it had searched. It is now told to say so, and the chat shows “Could not search the web” under the answer.
- Texts with a number were shown in the fallback language of the app to users in English.

## v0.10.0 - 2027-01-01

Run `php artisan migrate` and `php artisan filament:assets` after the update.

### Added
- `->settings()` comes with a screen of its own, behind the gear of the chat: models in order with their keys, MCP servers (with `laravel/mcp`), skills and instructions. Give a closure to say who may change them.
- `->settings(personal: true)`: each user can add keys and instructions of their own, used for them only and before the others.
- `AiModel::url()`: another address of the same kind of API.

### Changed
- `->settings()` takes a boolean or a closure too. A Livewire component of your own works as before.

## v0.9.0 - 2027-01-01

### Added
- `->webSearch()`: the assistant searches the web with the search of its provider, and shows the sources under the answer. Off by default.
- `->models()` with `AiModel`: several models in order, each with a key of its own if you want, such as one for each user. The next takes over when one is at its limit, down or refused.
- `->showModel()`, `->showUsage()` and `->showLimits()`: the model and tokens of each answer, and the messages left with the time they come back. Off by default.
- `->disclaimer()`: a line under the text box, “AI can make mistakes. Check what matters.” by default. Your own words, or false for none.
- `->rateLimit(20, perDay: 200)`: a limit for 24 hours too.
- For your own engine: `Reply::writtenBy()`, `Reply::sources()` and the `Engines\Limited` interface.

### Changed
- When the provider is at its limit, the chat says when to ask again if the provider tells it.

### Fixed
- With several providers, one that failed in the middle of an answer made the next one start from the beginning, which could repeat what was already done. The answer now stops there.

## v0.8.0 - 2026-12-31

### Added
- `->label()` on the plugin: the words on the button in the top bar.

### Changed
- The button in the top bar says "Assistant", not "Ask".
- A message that was being typed is still there after a page that loads in full, in the same tab.

### Fixed
- The chat no longer flashes or jumps when another page opens: its place, width, scroll and cursor are kept. In a panel without `->spa()` it is there from the first paint.

## v0.7.0 - 2026-12-31

### Added
- `->skills()` on the plugin: skills of `laravel/ai` (folders with a `SKILL.md`, or `Skill` objects).
- A suggestion can name a `skill`, and the types of `files` it is for: such a file sent without a word runs it, where “Have a look at this.” was sent before.
- `auto_send` on such a suggestion sends the file as soon as it is dropped. Off by default.
- `PageTools::files()` and `PageTools::set()` for your own tools: the files of the message, and a value for a field that `fill()` cannot do.
- Files can be dropped anywhere on the chat, not only on the text box.

### Changed
- The buttons above the text box wrap when there is no room, instead of running off the edge.

## v0.6.0 - 2026-12-31

### Added
- The suggestions of the open page are also small buttons above the text box, so they stay once the chat has messages.
- Pages can have their own suggestions with `assistantSuggestions()`: they show only while that page is open.
- `PageTools::state()` gives your own tools what a field of the open form holds, such as the key of a chosen file.
- A suggestion can have a `prompt`: what is sent instead of its title.
- The closure of `suggestions()` gets the suggestions of the plugin as its second argument, to add to them.

### Fixed
- Choosing a suggestion no longer empties the text box.

## v0.5.2 - 2026-12-31

### Fixed
- A chat that goes on with another record open no longer proposes the texts of the record before: what the page tools did on other pages is left out of what the model gets, and the open page is named again.
- The French and Arabic texts also load when the app translates something before the package boots.

## v0.5.1 - 2026-12-31

### Changed
- Releases are immutable from this one on: a published version cannot be moved.
- The Composer archive no longer has the documentation and development files. The documentation is on GitHub.
- GitHub Actions are pinned to commits, and Dependabot watches them and the Composer packages.

## v0.5.0 - 2026-12-31

First public release. Before, this was an internal package named `slimani/filament-assistant`.

### Added
- **Works on its own**: an engine on `laravel/ai` with nine page tools, approvals, files and a memory for every chat, answering from a queue as the user who asked.
- Plugin options `instructions()`, `provider()`, `tools()`, `agent()`, `suggestions()` and `rateLimit()`.
- Filament tenants: answers are written inside the tenant, and each tenant has its own chats.
- `filament-ai-assistant:prune` for old files.
- Documentation, tests, French and Arabic for the new texts.

### Changed (from `slimani/filament-assistant` 0.4)
- The namespace is `Slimani\AiAssistant`, and the names of the plugin, views and assets are `filament-ai-assistant`.
- `Engine::reply()` gets the id of the conversation, and `Deferred` has a new method `delete()`.
