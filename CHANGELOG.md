# Changelog

All notable changes to `filament-ai-assistant` will be documented in this file.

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
