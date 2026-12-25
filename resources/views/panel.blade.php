<div class="sla" x-data="slimaniAssistant($wire)" x-on:sla-toggle.window="toggle()" x-on:livewire:navigated.window="arrived()" x-on:sla-answered.window="answered($event.detail.actions)"
    x-on:keydown.escape.window="if (menu) menu = false; else if (wide) wide = false; else if (open && window.innerWidth < 1024) toggle()">
    <aside class="sla-panel" :class="wide && 'sla-wide'" x-show="open" x-cloak aria-label="{{ __('Assistant') }}"
        x-on:pointermove.passive="light($event)" x-on:pointerleave="mouse = null">
        <header class="sla-head">
            <div class="sla-menu" x-on:click.outside="menu = false">
                <button type="button" class="sla-title" x-on:click="menu = ! menu" :aria-expanded="menu">
                    <span dir="auto">{{ $conversations[$current] ?? __('New conversation') }}</span><x-filament::icon icon="heroicon-m-chevron-down" />
                </button>
                <div class="sla-menu-list" x-show="menu" x-cloak x-transition.opacity.duration.100ms>
                    @forelse ($conversations as $id => $title)
                        <div wire:key="c-{{ $id }}" @class(['sla-current' => $id === $current])>
                            <button type="button" dir="auto" x-on:click="menu = false; $wire.choose('{{ $id }}')">{{ $title }}</button>
                            <button type="button" wire:click="forget('{{ $id }}')" title="{{ __('Delete') }}" aria-label="{{ __('Delete conversation') }}"><x-filament::icon icon="heroicon-o-trash" /></button>
                        </div>
                    @empty
                        <p>{{ __('No conversations yet') }}</p>
                    @endforelse
                </div>
            </div>
            <button type="button" x-on:click="$wire.start(); $refs.prompt.focus()" title="{{ __('New conversation') }}" aria-label="{{ __('New conversation') }}"><x-filament::icon icon="heroicon-o-plus" /></button>
            <button type="button" class="sla-expand" x-on:click="wide = ! wide" title="{{ __('Full width') }}" aria-label="{{ __('Full width') }}" :aria-pressed="wide"><x-filament::icon icon="heroicon-o-arrows-pointing-out" /></button>
            <button type="button" x-on:click="toggle()" title="{{ __('Close') }}" aria-label="{{ __('Close') }}"><x-filament::icon icon="heroicon-o-x-mark" /></button>
        </header>
        <canvas class="sla-dots" x-ref="dots" wire:ignore aria-hidden="true"></canvas>

        <div class="sla-body" x-ref="body">
            @if ($messages === [])
                <div class="sla-empty" x-show="! busy">
                    <span class="sla-orb" aria-hidden="true"><x-filament::icon icon="heroicon-s-sparkles" /></span>
                    <h3>{{ $greeting }}</h3>
                    <p>{{ __('What are we doing today?') }}</p>
                    <div class="sla-cards">
                        <template x-for="item in context.suggestions" :key="item.title">
                            <button type="button" x-on:click="send(item.title)">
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
                            <div class="sla-working" role="status"><i></i> {{ __('Working…') }}</div>
                        @endif
                        @if ($message['steps'] !== [])
                            <details class="sla-steps">
                                <summary>{{ trans_choice('Worked :seconds s · :count step|Worked :seconds s · :count steps', count($message['steps']), ['seconds' => $message['seconds']]) }}<x-filament::icon icon="heroicon-m-chevron-down" /></summary>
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
                <span wire:poll.1s="poll" hidden></span>
            @endif

            <div class="sla-user" dir="auto" x-show="busy && sent" x-cloak x-text="sent"></div>
            <div class="sla-working" x-show="busy" x-cloak role="status"><i></i> {{ __('Working…') }}</div>
        </div>

        <footer class="sla-foot">
            <form class="sla-composer" x-on:submit.prevent="send(draft)">
                <textarea x-ref="prompt" x-model="draft" rows="1" :dir="draft ? 'auto' : null" maxlength="4000" placeholder="{{ __('Ask anything') }}" aria-label="{{ __('Message') }}"
                    x-on:input="$el.style.height = 'auto'; $el.style.height = Math.min($el.scrollHeight, 160) + 'px'"
                    x-on:keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); send(draft) }"></textarea>
                <div class="sla-row">
                    <button type="button" class="sla-context" x-on:click="reading = ! reading; look()" :aria-pressed="reading" :class="reading || 'sla-context-off'" :title="reading ? {{ \Illuminate\Support\Js::from(__('Reading the open page. Click to stop')) }} : {{ \Illuminate\Support\Js::from(__('Click to let me read the open page')) }}">
                        <span x-show="reading"><x-filament::icon icon="heroicon-o-eye" /></span>
                        <span x-show="! reading" x-cloak><x-filament::icon icon="heroicon-o-eye-slash" /></span>
                        <span x-text="! reading ? {{ \Illuminate\Support\Js::from(__('Page hidden')) }} : (context.title ? context.title + (context.detail ? ' · ' + context.detail : '') : {{ \Illuminate\Support\Js::from(__('No page to read')) }})"></span>
                    </button>
                    <button type="submit" class="sla-send" :disabled="busy || ! draft.trim()" aria-label="{{ __('Send') }}"><x-filament::icon icon="heroicon-m-arrow-up" /></button>
                </div>
            </form>
        </footer>
    </aside>

    @include('filament-assistant::script')
</div>
