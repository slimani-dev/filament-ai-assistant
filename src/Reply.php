<?php

namespace Slimani\Assistant;

/** An answer: blocks drawn in the chat, and actions the browser carries out on the open page. */
class Reply
{
    /** @var list<array<string, mixed>> */
    public array $blocks = [];

    /** @var list<array<string, mixed>> */
    public array $actions = [];

    /** @var list<string> what was looked at or done, shown above the answer */
    public array $steps = [];

    /** Set when the answer comes later (Engines\Deferred). */
    public ?string $pending = null;

    /** False when a fixed-phrase engine could not make sense of the message, so another engine may try. */
    public bool $understood = true;

    public static function pending(string $token): self
    {
        $reply = new self;
        $reply->pending = $token;

        return $reply;
    }

    public static function unsure(string $text): self
    {
        $reply = self::make($text);
        $reply->understood = false;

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
     * @param  list<string>  $columns
     * @param  list<array{cells: list<string>, url: ?string}>  $rows
     */
    public function table(array $columns, array $rows, ?string $note = null): self
    {
        return $this->block('table', ['columns' => $columns, 'rows' => $rows, 'note' => $note]);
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

    /** @param  list<array{title: string, hint: string, url: string}>  $links */
    public function links(array $links): self
    {
        return $this->block('links', ['links' => $links]);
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

    /** @param  list<string>  $messages  sent as if typed when clicked */
    public function buttons(array $messages): self
    {
        return $this->block('buttons', ['messages' => $messages]);
    }

    /** Opens a page without a full reload; $then is sent as a message once it is open. */
    public function open(string $url, ?string $then = null): self
    {
        $this->actions[] = ['type' => 'open', 'url' => $url, 'then' => $then];

        return $this;
    }

    /** @param  list<array{path: string, value: mixed}>  $fields  in order: a field others depend on comes first */
    public function fill(array $fields): self
    {
        $this->actions[] = ['type' => 'fill', 'fields' => $fields];

        return $this;
    }

    public function refresh(): self
    {
        $this->actions[] = ['type' => 'refresh'];

        return $this;
    }

    /** Presses the form's own button; $then is sent once it really saved. */
    public function submit(string $method, ?string $then = null): self
    {
        $this->actions[] = ['type' => 'submit', 'method' => $method, 'then' => $then];

        return $this;
    }

    /** @param  array<string, mixed>  $data */
    private function block(string $type, array $data): self
    {
        $this->blocks[] = ['type' => $type, ...$data];

        return $this;
    }
}
