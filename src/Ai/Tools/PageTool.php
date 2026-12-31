<?php

namespace Slimani\AiAssistant\Ai\Tools;

use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Slimani\AiAssistant\PageTools;

/** A tool that works on the page beside the chat. Extend it to make your own. */
abstract class PageTool implements Tool
{
    public function __construct(protected PageTools $page) {}

    /** What the model calls it: ReadPage is read_page. */
    public function name(): string
    {
        return Str::snake(class_basename($this));
    }

    public function handle(Request $request): string
    {
        $result = $this->use($request);

        // The chat goes on while the user opens other pages: PanelAgent::messages() needs to know which one this was.
        return (string) json_encode($result + ['on_page' => $this->page->address()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> what the model gets to read */
    abstract protected function use(Request $request): array;

    /** The list of objects a model sent, also when it wrote it as text. @return list<array<string, mixed>> */
    protected function items(Request $request, string $name): array
    {
        $items = $request[$name] ?? [];
        $items = is_string($items) ? json_decode($items, true) : $items;

        return array_values(array_filter(is_array($items) ? $items : [], is_array(...)));
    }

    protected function text(Request $request, string $name): ?string
    {
        $value = $request[$name] ?? null;

        return is_scalar($value) && filled($value) ? (string) $value : null;
    }
}
