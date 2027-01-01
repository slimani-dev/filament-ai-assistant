<?php

namespace Slimani\AiAssistant;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Str;

/** An answer: blocks drawn in the chat, and actions the browser carries out on the open page. */
class Reply
{
    /** @var list<array<string, mixed>> */
    public array $blocks = [];

    /** @var list<array<string, mixed>> */
    public array $actions = [];

    /** @var list<string> what was looked at or done, shown above the answer */
    public array $steps = [];

    /** The model that wrote it, as shown by AssistantPlugin::showModel(). */
    public ?string $model = null;

    /** Input and output together, as shown by AssistantPlugin::showUsage(). */
    public ?int $tokens = null;

    /** It was written without the web search it should have had: the chat says so. */
    public bool $missedWeb = false;

    /** Set when the answer comes later (Engines\Deferred). */
    public ?string $pending = null;

    public static function pending(string $token): self
    {
        $reply = new self;
        $reply->pending = $token;

        return $reply;
    }

    public static function make(?string $text = null): self
    {
        $reply = new self;

        return $text === null ? $reply : $reply->text($text);
    }

    /** Text written by a model: Markdown, its HTML is dropped. */
    public function markdown(string $text): self
    {
        return $this->block('markdown', ['text' => $text]);
    }

    public function writtenBy(?string $model, ?int $tokens = null): self
    {
        $this->model = $model;
        $this->tokens = $tokens;

        return $this;
    }

    /**
     * Pages of the web the answer comes from, or the citations of a laravel/ai response.
     *
     * @param  iterable<mixed>  $sources
     */
    public function sources(iterable $sources): self
    {
        $sources = collect($sources)->map(fn (mixed $source): array => $source instanceof Arrayable ? $source->toArray() : (array) $source)
            ->filter(fn (array $source): bool => preg_match('~^https?://[^/\s]+~i', (string) ($source['url'] ?? '')) === 1)
            ->unique('url')->take(8)
            ->map(fn (array $source): array => ['url' => $source['url'], 'title' => Str::limit(Str::squish((string) ($source['title'] ?? '')), 80) ?: (string) parse_url($source['url'], PHP_URL_HOST)])
            ->values()->all();

        return $sources === [] ? $this : $this->block('sources', ['sources' => $sources]);
    }

    public function approval(string $token, string $text): self
    {
        return $this->block('approval', ['token' => $token, 'text' => $text]);
    }

    public function step(string $step): self
    {
        $this->steps[] = $step;

        return $this;
    }

    public function text(string $text): self
    {
        return $this->block('text', ['text' => $text]);
    }

    /** @param  list<array{label: string, value: string, hint?: string}>  $items */
    public function stats(array $items): self
    {
        return $this->block('stats', ['items' => $items]);
    }

    /**
     * What a table does not show at a glance: how its rows split, and what is missing in which record.
     *
     * @param  list<array{label: string, parts: list<array{label: string, count: int, percent: int}>}>  $groups
     * @param  list<array{label: string, count: int, records: list<array{label: string, url: ?string}>}>  $gaps
     */
    public function insights(array $groups, array $gaps): self
    {
        return $groups === [] && $gaps === [] ? $this : $this->block('insights', ['groups' => $groups, 'gaps' => $gaps]);
    }

    /** @param  list<array{label: string, value: string, state?: string}>  $fields */
    public function fields(string $title, array $fields): self
    {
        return $this->block('fields', ['title' => $title, 'fields' => $fields]);
    }

    /** @param  list<array{path: string, label: string, old: string, new: string, diff: list<array{0: string, 1: string}>}>  $changes */
    public function changes(array $changes): self
    {
        return $this->block('changes', ['changes' => $changes]);
    }

    /**
     * Where to go from this answer. The browser hides the ones that lead to the page already open.
     *
     * @param  list<array{label: string, url: string, icon: string}|null>  $links  the first is the main one
     */
    public function view(array $links): self
    {
        $links = array_values(array_filter($links));

        return $links === [] ? $this : $this->block('view', ['links' => $links]);
    }

    /**
     * @param  list<array{label: string, value: string}>  $facts
     * @param  list<array{label: string, url: string, icon: string}|null>  $links
     */
    public function record(string $type, string $title, string $icon, array $facts, array $links): self
    {
        return $this->block('record', ['kind' => $type, 'title' => $title, 'icon' => $icon, 'facts' => $facts, 'links' => array_values(array_filter($links))]);
    }

    /**
     * Opens a page without a full reload.
     *
     * @param  list<array{field: string, value: mixed}>  $fill  put in its form once it is open
     */
    public function open(string $url, array $fill = []): self
    {
        $this->actions[] = ['type' => 'open', 'url' => $url, 'fill' => $fill];

        return $this;
    }

    /** @param  list<array{path: string, value: mixed}>  $fields  in order: a field others depend on comes first */
    public function fill(array $fields, ?string $path = null): self
    {
        $this->actions[] = ['type' => 'fill', 'fields' => $fields, 'path' => $path];

        return $this;
    }

    public function refresh(): self
    {
        $this->actions[] = ['type' => 'refresh'];

        return $this;
    }

    /** Presses the form's own button; then the chat shows what was saved. */
    public function submit(string $method, ?string $path = null): self
    {
        $this->actions[] = ['type' => 'submit', 'method' => $method, 'path' => $path];

        return $this;
    }

    /** Takes the fields that were not filled in after all out of what is shown. @param  list<string>  $labels */
    public function withoutFields(array $labels): self
    {
        foreach ($this->blocks as $index => $block) {
            if ($block['type'] === 'fields') {
                $this->blocks[$index]['fields'] = array_values(array_filter($block['fields'], fn (array $field): bool => ! in_array($field['label'], $labels, true)));
            }
        }

        $this->blocks = array_values(array_filter($this->blocks, fn (array $block): bool => $block['type'] !== 'fields' || $block['fields'] !== []));

        return $this;
    }

    /** @param  array<string, mixed>  $data */
    private function block(string $type, array $data): self
    {
        $this->blocks[] = ['type' => $type, ...$data];

        return $this;
    }
}
