<div class="sla" x-data="slimaniAssistant($wire)" x-on:sla-toggle.window="toggle()" x-on:livewire:navigated.window="arrived()" x-on:sla-answered.window="refresh(true)"
    x-on:keydown.escape.window="if (menu) menu = false; else if (wide) wide = false; else if (open && window.innerWidth < 1024) toggle()">
    <aside class="sla-panel" :class="wide && 'sla-wide'" x-show="open" x-cloak aria-label="Assistant">
        <header class="sla-head">
            <div class="sla-menu" x-on:click.outside="menu = false">
                <button type="button" class="sla-title" x-on:click="menu = ! menu" :aria-expanded="menu">
                    <span dir="auto">{{ $conversations[$current] ?? 'New conversation' }}</span><x-filament::icon icon="heroicon-m-chevron-down" />
                </button>
                <div class="sla-menu-list" x-show="menu" x-cloak x-transition.opacity.duration.100ms>
                    @forelse ($conversations as $id => $title)
                        <div wire:key="c-{{ $id }}" @class(['sla-current' => $id === $current])>
                            <button type="button" dir="auto" x-on:click="menu = false; $wire.choose('{{ $id }}')">{{ $title }}</button>
                            <button type="button" wire:click="forget('{{ $id }}')" title="Delete" aria-label="Delete conversation"><x-filament::icon icon="heroicon-o-trash" /></button>
                        </div>
                    @empty
                        <p>No conversations yet</p>
                    @endforelse
                </div>
            </div>
            <button type="button" x-on:click="$wire.start(); $refs.prompt.focus()" title="New conversation" aria-label="New conversation"><x-filament::icon icon="heroicon-o-plus" /></button>
            <button type="button" class="sla-expand" x-on:click="wide = ! wide" title="Full width" aria-label="Full width" :aria-pressed="wide"><x-filament::icon icon="heroicon-o-arrows-pointing-out" /></button>
            <button type="button" x-on:click="toggle()" title="Close" aria-label="Close"><x-filament::icon icon="heroicon-o-x-mark" /></button>
        </header>

        <div class="sla-body" x-ref="body">
            @if ($messages === [])
                <div class="sla-empty" x-show="! busy">
                    <span class="sla-orb" aria-hidden="true"><x-filament::icon icon="heroicon-s-sparkles" /></span>
                    <h3>{{ $greeting }}</h3>
                    <p>What are we doing today?</p>
                    <div class="sla-cards">
                        <template x-for="item in context.suggestions" :key="item.send">
                            <button type="button" x-on:click="send(item.send)">
                                <span x-html="item.icon"></span>
                                <span><strong x-text="item.title"></strong><small x-text="item.hint"></small></span>
                            </button>
                        </template>
                    </div>
                </div>
            @endif

            @foreach ($messages as $message)
                @if ($message['from'] === 'user')
                    <div class="sla-user" dir="auto" wire:key="m-{{ $message['id'] }}">{{ $message['text'] }}</div>
                @else
                    <div class="sla-answer" wire:key="m-{{ $message['id'] }}">
                        @if ($message['pending'] ?? null)
                            <div class="sla-working" role="status"><i></i> Working…</div>
                        @endif
                        @if ($message['steps'] !== [])
                            <details class="sla-steps">
                                <summary>Worked {{ $message['seconds'] }}s · {{ count($message['steps']) }} {{ \Illuminate\Support\Str::plural('step', count($message['steps'])) }}<x-filament::icon icon="heroicon-m-chevron-down" /></summary>
                                <ol>@foreach ($message['steps'] as $step)<li dir="auto">{{ $step }}</li>@endforeach</ol>
                            </details>
                        @endif
                        @foreach ($message['blocks'] as $block)
                            @includeIf('filament-assistant::blocks.'.$block['type'], $block)
                        @endforeach
                    </div>
                @endif
            @endforeach

            @if ($waiting)
                <span wire:poll.2s="poll" hidden></span>
            @endif

            <div class="sla-user" dir="auto" x-show="busy && sent" x-cloak x-text="sent"></div>
            <div class="sla-working" x-show="busy" x-cloak role="status"><i></i> Working…</div>
        </div>

        <footer class="sla-foot">
            <form class="sla-composer" x-on:submit.prevent="send(draft)">
                <textarea x-ref="prompt" x-model="draft" rows="1" dir="auto" maxlength="4000" placeholder="Ask anything, or “help”" aria-label="Message"
                    x-on:input="$el.style.height = 'auto'; $el.style.height = Math.min($el.scrollHeight, 160) + 'px'"
                    x-on:keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); send(draft) }"></textarea>
                <div class="sla-row">
                    <button type="button" class="sla-context" x-on:click="reading = ! reading; look()" :aria-pressed="reading" :class="reading || 'sla-context-off'" :title="reading ? 'Reading the open page. Click to stop' : 'Click to let me read the open page'">
                        <span x-show="reading"><x-filament::icon icon="heroicon-o-eye" /></span>
                        <span x-show="! reading" x-cloak><x-filament::icon icon="heroicon-o-eye-slash" /></span>
                        <span x-text="! reading ? 'Page hidden' : (context.title ? context.title + (context.detail ? ' · ' + context.detail : '') : 'No page to read')"></span>
                    </button>
                    <button type="submit" class="sla-send" :disabled="busy || ! draft.trim()" aria-label="Send"><x-filament::icon icon="heroicon-m-arrow-up" /></button>
                </div>
            </form>
        </footer>
    </aside>

    @include('filament-assistant::script')
</div>
