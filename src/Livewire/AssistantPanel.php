<?php

namespace Slimani\AiAssistant\Livewire;

use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Slimani\AiAssistant\AssistantPlugin;
use Slimani\AiAssistant\Engines\Deferred;
use Slimani\AiAssistant\Engines\Limited;
use Slimani\AiAssistant\PageTools;
use Slimani\AiAssistant\Reply;
use Slimani\AiAssistant\Support\OpenPage;
use Slimani\AiAssistant\Support\PageSession;
use Slimani\AiAssistant\Support\Suggestions;

class AssistantPanel extends Component
{
    use WithFileUploads;

    private const int MAX_FILES = 5;

    private const int MAX_KILOBYTES = 10240;

    private const array FILES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'application/pdf', 'text/plain', 'text/csv', 'text/markdown', 'application/json'];

    /** @var array<int, mixed>  uploaded, waiting for the message they go with */
    public array $files = [];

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
     * @param  list<string>  $selected  keys of the ticked table rows
     * @param  list<string>  $around  the state of the widgets and tables inside the page
     * @param  list<?string>  $previews  a small picture of each file, made by the browser
     * @param  ?string  $before  JSON: what was changed in the form and not saved, with its old values
     */
    public function ask(string $message, ?string $snapshot = null, array $selected = [], ?string $url = null, array $around = [], array $previews = [], ?string $before = null): void
    {
        $files = array_values(array_filter($this->files, fn (mixed $file): bool => $file instanceof UploadedFile));
        $this->files = [];
        $refused = Validator::make(['files' => $files], ['files' => ['max:'.self::MAX_FILES], 'files.*' => ['mimetypes:'.implode(',', self::FILES), 'max:'.self::MAX_KILOBYTES]])->fails();

        $message = mb_substr(trim($message), 0, 4000);

        if ($message === '' && $files === []) {
            return;
        }

        $sent = array_map(fn (UploadedFile $file, ?string $preview): array => [
            'name' => $file->getClientOriginalName(),
            'preview' => preg_match('~^data:image/(webp|jpeg|png);base64,[A-Za-z0-9+/=]{1,60000}$~', (string) $preview) ? $preview : null,
        ], $files, array_slice(array_pad($previews, count($files), null), 0, count($files)));

        if ($refused) {
            $this->add(Reply::make(__('I can read pictures, PDF and text files: at most :count, up to :size MB each.', ['count' => self::MAX_FILES, 'size' => self::MAX_KILOBYTES / 1024])), $message, $sent);

            return;
        }

        $this->current = $this->current ?: (string) Str::ulid();

        // Files without a word: what this page does with such files.
        $meant = $message === '' ? Suggestions::on($this->page($snapshot, $selected, $url))->forFiles(array_map(fn (UploadedFile $file): string => (string) $file->getMimeType(), $files)) : null;

        $reply = AssistantPlugin::get()->getEngine()->reply(
            match (true) {
                $meant !== null => Suggestions::sent($meant),
                $message === '' => __('Have a look at this.'),
                default => $message,
            },
            fn (string $id): PageSession => PageSession::start($id, $snapshot, array_map(strval(...), $selected), $url, array_map(strval(...), $around), self::before($before)),
            $files,
            $this->current,
        );

        $this->add($reply, $meant['title'] ?? $message, $sent);
    }

    /**
     * The form the assistant opened is there: fill in what it prepared.
     *
     * @param  list<array{field: string, value: mixed}>  $values
     * @return list<array<string, mixed>> what the browser does next
     */
    public function fillOpened(array $values, ?string $snapshot = null, ?string $url = null): array
    {
        $page = $this->page($snapshot, [], $url);

        if (! $page?->hasForm()) {
            return [];
        }

        [$reply] = PageTools::fillReply($page, $values);
        $this->add($reply);

        return $reply->actions;
    }

    /**
     * Fields changed by the user while the answer was written: their text stays, the assistant's is proposed.
     *
     * @param  list<array{path: string, value: mixed}>  $fields
     */
    public function kept(array $fields, ?string $snapshot = null, ?string $url = null): void
    {
        $page = $this->page($snapshot, [], $url);
        $reply = $page?->hasForm() ? PageTools::keptReply($page, $fields) : null;
        $reply === null || $this->add($reply);
    }

    public function saved(?string $snapshot = null): void
    {
        $this->add(PageTools::saved($this->page($snapshot)));
    }

    /**
     * @param  list<string>  $selected
     * @return array{title: ?string, detail: ?string, suggestions: list<array<string, mixed>>}
     */
    public function look(?string $snapshot = null, array $selected = []): array
    {
        $page = $this->page($snapshot, $selected);

        return [
            'title' => $page?->title(),
            'detail' => match (true) {
                $page?->hasTable() => $page->selectedCount() ? __('ticked: :count', ['count' => $page->selectedCount()]) : __('rows: :count', ['count' => $page->rows()->count()]),
                $page?->hasForm() => __('form'),
                default => null,
            },
            'suggestions' => array_map(fn (array $item): array => [...$item, 'icon' => svg($item['icon'])->toHtml()], Suggestions::on($page)->items),
        ];
    }

    /** Asked by the browser while an answer is being written. */
    public function poll(): void
    {
        $engine = AssistantPlugin::get()->getEngine();
        $conversations = $this->conversations();

        foreach ($conversations[$this->current]['messages'] ?? [] as $index => $message) {
            if (($message['pending'] ?? null) === null || ! $engine instanceof Deferred) {
                continue;
            }

            if (! $reply = $engine->check($message['pending'])) {
                // It wants something done on the page before it goes on.
                if ($now = PageSession::find($message['pending'])?->takeActions()) {
                    $this->dispatch('sla-act', token: $message['pending'], id: $now['id'], actions: $now['actions']);
                }

                continue;
            }

            $conversations[$this->current]['messages'][$index] = [
                ...$message, 'id' => (string) Str::ulid(), 'pending' => null,
                'blocks' => $reply->blocks, 'steps' => $reply->steps, 'seconds' => max(1, time() - $message['at']),
                'model' => $reply->model, 'tokens' => $reply->tokens, 'missed_web' => $reply->missedWeb,
            ];
            $this->store($conversations);
            $this->dispatch('sla-answered', actions: $reply->actions);
        }
    }

    /**
     * The browser did what the assistant asked for in the middle of its answer.
     *
     * @param  list<string>  $selected
     * @param  list<string>  $around
     */
    public function acted(string $token, string $id, ?string $snapshot = null, array $selected = [], ?string $url = null, array $around = [], ?string $before = null): void
    {
        $waiting = collect($this->conversations())->flatMap(fn (array $conversation): array => array_column($conversation['messages'], 'pending'));

        // Only for an answer of this user.
        if ($waiting->contains($token)) {
            PageSession::find($token)?->done($id, $snapshot, array_map(strval(...), $selected), $url, array_map(strval(...), $around), self::before($before));
        }

        $this->skipRender();
    }

    public function decide(string $token, bool $approved): void
    {
        $engine = AssistantPlugin::get()->getEngine();
        $conversations = $this->conversations();

        foreach ($conversations[$this->current]['messages'] ?? [] as $index => $message) {
            $approval = collect($message['blocks'] ?? [])->search(fn (array $block): bool => $block['type'] === 'approval' && $block['token'] === $token);

            if ($approval === false || ! $engine instanceof Deferred) {
                continue;
            }

            $engine->decide($token, $approved);
            $conversations[$this->current]['messages'][$index]['blocks'][$approval] = ['type' => 'text', 'text' => $approved ? '✓ '.__('Approved') : '✕ '.__('Refused')];
            $conversations[$this->current]['messages'][$index]['id'] = (string) Str::ulid();
            $conversations[$this->current]['messages'][] = [
                'id' => (string) Str::ulid(), 'from' => 'assistant', 'pending' => $token, 'at' => time(), 'blocks' => [], 'steps' => [], 'seconds' => 0,
            ];
            $this->store($conversations);

            return;
        }
    }

    public function start(): void
    {
        $engine = AssistantPlugin::get()->getEngine();
        $engine instanceof Deferred && $engine->forget();
        $this->current = '';
    }

    public function choose(string $id): void
    {
        $this->current = isset($this->conversations()[$id]) ? $id : '';
    }

    public function forget(string $id): void
    {
        $conversations = $this->conversations();

        if (! isset($conversations[$id])) {
            return;
        }

        $this->store(array_diff_key($conversations, [$id => true]));
        $engine = AssistantPlugin::get()->getEngine();
        $engine instanceof Deferred && $engine->delete($id);

        if ($this->current === $id) {
            $this->current = '';
        }
    }

    /** @param  list<array{name: string, preview: ?string}>  $files */
    private function add(Reply $reply, ?string $asked = null, array $files = []): void
    {
        $conversations = $this->conversations();

        $this->current = $this->current ?: (string) Str::ulid();

        $messages = $conversations[$this->current]['messages'] ?? [];

        if ($asked !== null) {
            $messages[] = ['id' => (string) Str::ulid(), 'from' => 'user', 'text' => $asked, 'files' => $files];
        }

        $messages[] = [
            'id' => (string) Str::ulid(), 'from' => 'assistant', 'pending' => $reply->pending, 'at' => time(),
            'blocks' => $reply->blocks, 'steps' => [], 'seconds' => 0, 'model' => $reply->model, 'tokens' => $reply->tokens, 'missed_web' => $reply->missedWeb,
        ];

        $conversation = ['title' => $conversations[$this->current]['title'] ?? (($asked ?: ($files[0]['name'] ?? null)) ?: __('New conversation')), 'messages' => array_slice($messages, -40)];
        unset($conversations[$this->current]);

        // Newest first, the last ten.
        $this->store(array_slice([$this->current => $conversation, ...$conversations], 0, 10, true));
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
        $tenant = Filament::getTenant();

        return 'filament-assistant.'.Filament::getCurrentOrDefaultPanel()->getId().'.'.Filament::auth()->id().($tenant === null ? '' : '.'.$tenant->getKey());
    }

    /** @return array<string, mixed> */
    private static function before(?string $json): array
    {
        $before = json_decode((string) $json, true);

        return is_array($before) ? $before : [];
    }

    /** @param  list<string>  $selected */
    private function page(?string $snapshot, array $selected = [], ?string $url = null): ?OpenPage
    {
        return rescue(fn (): ?OpenPage => OpenPage::fromSnapshot($snapshot, array_map(strval(...), $selected), $url));
    }

    public function render(): View
    {
        $conversations = $this->conversations();
        $plugin = AssistantPlugin::get();
        $engine = $plugin->getEngine();

        return view('filament-ai-assistant::panel', [
            'showModel' => $plugin->showsModel(),
            'showUsage' => $plugin->showsUsage(),
            'limits' => $engine instanceof Limited && $plugin->showsLimits() ? $engine->limits() : null,
            'disclaimer' => $plugin->getDisclaimer(),
            'settings' => $plugin->getSettings(),
            'conversations' => array_map(fn (array $conversation): string => $conversation['title'], $conversations),
            'waiting' => collect($conversations[$this->current]['messages'] ?? [])->contains(fn (array $message): bool => ($message['pending'] ?? null) !== null),
            'messages' => $conversations[$this->current]['messages'] ?? [],
            'greeting' => match (true) {
                now()->hour < 12 => __('Good morning.'),
                now()->hour < 18 => __('Good afternoon.'),
                default => __('Good evening.'),
            },
        ]);
    }
}
