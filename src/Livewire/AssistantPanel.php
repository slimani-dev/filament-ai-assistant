<?php

namespace Slimani\Assistant\Livewire;

use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Slimani\Assistant\AssistantPlugin;
use Slimani\Assistant\Support\OpenPage;
use Slimani\Assistant\Support\Resources;

class AssistantPanel extends Component
{
    /** The open conversation; empty for a new one. */
    #[Locked]
    public string $current = '';

    public function boot(): void
    {
        abort_unless(AssistantPlugin::get()->isVisible(), 403);
    }

    public function mount(): void
    {
        $this->current = (string) array_key_first($this->conversations());
    }

    /**
     * @param  list<string>  $selected
     * @return list<array<string, mixed>>  what the browser does next
     */
    public function ask(string $message, ?string $snapshot = null, array $selected = [], bool $quiet = false): array
    {
        $message = mb_substr(trim($message), 0, 4000);

        if ($message === '') {
            return [];
        }

        $started = microtime(true);
        $reply = AssistantPlugin::get()->getEngine()->reply($message, $this->page($snapshot, $selected), new Resources);
        $conversations = $this->conversations();

        if (! isset($conversations[$this->current])) {
            $this->current = (string) Str::ulid();
        }

        $messages = $conversations[$this->current]['messages'] ?? [];

        if (! $quiet) {
            $messages[] = ['id' => (string) Str::ulid(), 'from' => 'user', 'text' => $message];
        }

        $messages[] = [
            'id' => (string) Str::ulid(), 'from' => 'assistant',
            'blocks' => $reply->blocks, 'steps' => $reply->steps, 'seconds' => max(0.1, round(microtime(true) - $started, 1)),
        ];

        $conversation = ['title' => $conversations[$this->current]['title'] ?? $message, 'messages' => array_slice($messages, -40)];
        unset($conversations[$this->current]);

        // Newest first, the last ten.
        $this->store(array_slice([$this->current => $conversation, ...$conversations], 0, 10, true));

        return $reply->actions;
    }

    /**
     * @param  list<string>  $selected
     * @return array{title: ?string, detail: ?string, suggestions: list<array<string, string>>}
     */
    public function look(?string $snapshot = null, array $selected = []): array
    {
        $page = $this->page($snapshot, $selected);

        return [
            'title' => $page?->title(),
            'detail' => match (true) {
                $page?->hasTable() => $page->selectedCount() ? $page->selectedCount().' ticked' : $page->rows()->count().' rows',
                $page?->hasForm() => 'form',
                default => null,
            },
            'suggestions' => array_map(fn (array $item): array => [
                ...$item, 'icon' => svg($item['icon'])->toHtml(),
            ], AssistantPlugin::get()->getEngine()->suggestions($page)),
        ];
    }

    public function start(): void
    {
        $this->current = '';
    }

    public function choose(string $id): void
    {
        $this->current = isset($this->conversations()[$id]) ? $id : '';
    }

    public function forget(string $id): void
    {
        $this->store(array_diff_key($this->conversations(), [$id => true]));

        if ($this->current === $id) {
            $this->current = '';
        }
    }

    /** @return array<string, array{title: string, messages: list<array<string, mixed>>}> */
    private function conversations(): array
    {
        return Cache::get($this->key(), []);
    }

    /** Not in the session: two requests at once would overwrite each other there. */
    private function store(array $conversations): void
    {
        Cache::put($this->key(), $conversations, now()->addDays(30));
    }

    private function key(): string
    {
        return 'filament-assistant.'.Filament::getCurrentOrDefaultPanel()->getId().'.'.Filament::auth()->id();
    }

    /** @param  list<string>  $selected */
    private function page(?string $snapshot, array $selected): ?OpenPage
    {
        return rescue(fn (): ?OpenPage => OpenPage::fromSnapshot($snapshot, array_map(strval(...), $selected)));
    }

    public function render(): View
    {
        $conversations = $this->conversations();

        return view('filament-assistant::panel', [
            'conversations' => array_map(fn (array $conversation): string => $conversation['title'], $conversations),
            'messages' => $conversations[$this->current]['messages'] ?? [],
            'greeting' => match (true) {
                now()->hour < 12 => 'Good morning.',
                now()->hour < 18 => 'Good afternoon.',
                default => 'Good evening.',
            },
        ]);
    }
}
