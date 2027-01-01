<div class="sla" x-data="filamentAiAssistant($wire)" x-on:sla-toggle.window="toggle()" x-on:livewire:navigating.window="leaving($event)" x-on:livewire:navigated.window="arrived()" x-on:sla-answered.window="answered($event.detail.actions)" x-on:sla-act.window="act($event.detail)"
    x-on:keydown.escape.window="if (menu) menu = false; else if (settings) { if (! document.querySelector('.fi-modal.fi-modal-open')) settings = false; } else if (wide) wide = false; else if (open && window.innerWidth < 1024) toggle()">
    {{-- An open window covers the button of the top bar. --}}
    <button type="button" class="sla-float" x-show="! open" x-cloak x-on:click="toggle()" title="{{ __('Ask the assistant') }}" aria-label="{{ __('Ask the assistant') }}"><x-filament::icon icon="heroicon-o-sparkles" /></button>

    {{-- Not cloaked: on a full load it is there from the first paint, see early.blade.php. --}}
    <aside class="sla-panel" :class="wide && 'sla-wide'" x-show="open" aria-label="{{ __('Assistant') }}"
        x-on:pointermove.passive="light($event)" x-on:pointerleave="$el.classList.remove('sla-lit')"
        x-on:dragover="if (! settings) { $event.preventDefault(); dragging = true; }" x-on:dragleave="if (! $el.contains($event.relatedTarget)) dragging = false" x-on:drop="if (! settings) { $event.preventDefault(); dragging = false; attach($event.dataTransfer.files); }">
        <div class="sla-edge" role="separator" aria-orientation="vertical" tabindex="0" title="{{ __('Drag to resize') }}" aria-label="{{ __('Drag to resize') }}" x-show="! wide" :class="resizing && 'sla-moving'"
            x-on:pointerdown.prevent="resizing = true; $el.setPointerCapture($event.pointerId)" x-on:pointermove="drag($event)" x-on:pointerup="resizing = false" x-on:pointercancel="resizing = false"
            x-on:dblclick="resize(0)" x-on:keydown.left.prevent="nudge(24)" x-on:keydown.right.prevent="nudge(-24)" x-on:resize.window="fit()"></div>
        <header class="sla-head">
            <div class="sla-menu" x-on:click.outside="menu = false">
                <button type="button" class="sla-title" x-on:click="menu = ! menu" :aria-expanded="menu">
                    <span dir="auto">{{ $conversations[$current] ?? __('New conversation') }}</span><x-filament::icon icon="heroicon-m-chevron-down" />
                </button>
                <div class="sla-menu-list" x-show="menu" x-cloak x-transition.opacity.duration.100ms>
                    @forelse ($conversations as $id => $title)
                        <div wire:key="c-{{ $id }}" @class(['sla-current' => $id === $current])>
                            <button type="button" dir="auto" x-on:click="menu = settings = false; $wire.choose('{{ $id }}')">{{ $title }}</button>
                            <button type="button" wire:click="forget('{{ $id }}')" title="{{ __('Delete') }}" aria-label="{{ __('Delete conversation') }}"><x-filament::icon icon="heroicon-o-trash" /></button>
                        </div>
                    @empty
                        <p>{{ __('No conversations yet') }}</p>
                    @endforelse
                </div>
            </div>
            <button type="button" x-on:click="settings = false; $wire.start(); $refs.prompt.focus()" title="{{ __('New conversation') }}" aria-label="{{ __('New conversation') }}"><x-filament::icon icon="heroicon-o-plus" /></button>
            @if ($settings)
                <button type="button" x-on:click="settings = ! settings; menu = false" title="{{ __('Settings') }}" aria-label="{{ __('Settings') }}" :aria-expanded="settings"><x-filament::icon icon="heroicon-o-cog-6-tooth" /></button>
            @endif
            <button type="button" class="sla-expand" x-on:click="wide = ! wide" title="{{ __('Full width') }}" aria-label="{{ __('Full width') }}" :aria-pressed="wide"><x-filament::icon icon="heroicon-o-arrows-pointing-out" /></button>
            <button type="button" x-on:click="toggle()" title="{{ __('Close') }}" aria-label="{{ __('Close') }}"><x-filament::icon icon="heroicon-o-x-mark" /></button>
        </header>

        @if ($settings)
            <section class="sla-settings" x-show="settings" x-cloak aria-label="{{ __('Settings') }}">
                <button type="button" class="sla-back" x-on:click="settings = false"><x-filament::icon icon="heroicon-m-arrow-left" />{{ __('Back to the chat') }}</button>
                @livewire($settings, ['lazy' => true], key('sla-settings'))
            </section>
        @endif

        <div class="sla-body" x-ref="body" x-show="! settings">
            @if ($messages === [])
                <div class="sla-empty" x-show="! busy">
                    <span class="sla-orb" aria-hidden="true"><x-filament::icon icon="heroicon-s-sparkles" /></span>
                    <h3>{{ $greeting }}</h3>
                    <p>{{ __('What are we doing today?') }}</p>
                    <div class="sla-cards">
                        <template x-for="item in context.suggestions" :key="item.title">
                            <button type="button" x-on:click="send(item.prompt || item.title, draft)">
                                <span x-html="item.icon"></span>
                                <span><strong x-text="item.title"></strong><small x-text="item.hint"></small></span>
                            </button>
                        </template>
                    </div>
                </div>
            @endif

            @foreach ($messages as $message)
                @if ($message['from'] === 'user')
                    <div class="sla-user" dir="auto" wire:key="m-{{ $message['id'] }}">@includeWhen($message['files'] ?? [], 'filament-ai-assistant::files', ['files' => $message['files'] ?? []]){{ $message['text'] }}</div>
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
                            @includeIf('filament-ai-assistant::blocks.'.$block['type'], $block)
                        @endforeach
                        @if (($message['pending'] ?? null) === null && $about = array_filter([($message['missed_web'] ?? false) ? __('Could not search the web') : null, $showModel ? $message['model'] ?? null : null, $showUsage && ($message['tokens'] ?? 0) ? __(':count tokens', ['count' => \Illuminate\Support\Number::format($message['tokens'])]) : null]))
                            <small class="sla-about"><bdi>{!! implode('</bdi> · <bdi>', array_map(e(...), $about)) !!}</bdi></small>
                        @endif
                    </div>
                @endif
            @endforeach

            @if ($waiting)
                <span wire:poll.1s="poll" hidden></span>
            @endif

            <div class="sla-user" dir="auto" x-show="busy && sent" x-cloak x-text="sent"></div>
            <div class="sla-working" x-show="busy" x-cloak role="status"><i></i> {{ __('Working…') }}</div>
        </div>
        {{-- As down() does it, before the first paint. --}}
        <script>(() => { const body = document.currentScript.previousElementSibling, asked = [...body.querySelectorAll('.sla-user')].filter((el) => ! el.hasAttribute('x-cloak')).pop(); if (asked) body.scrollTop = asked.offsetTop - 16; })()</script>

        <footer class="sla-foot" x-show="! settings">
            {{-- The cards leave with the first message; these stay. --}}
            <fieldset class="sla-quick" x-show="context.suggestions.length" x-cloak aria-label="{{ __('Suggestions') }}" @disabled($waiting)>
                <template x-for="item in context.suggestions" :key="item.title">
                    <button type="button" x-on:click="send(item.prompt || item.title, draft)" :disabled="busy" :title="item.hint">
                        <span x-html="item.icon"></span><span dir="auto" x-text="item.title"></span>
                    </button>
                </template>
            </fieldset>
            <form class="sla-composer" x-on:submit.prevent="send(draft)" :class="dragging && 'sla-drop'">
                <div class="sla-files" x-show="files.length" x-cloak>
                    <template x-for="(file, index) in files" :key="file.key">
                        <span class="sla-file" dir="auto">
                            <template x-if="file.preview"><img :src="file.preview" alt=""></template>
                            <template x-if="! file.preview"><x-filament::icon icon="heroicon-o-document" /></template>
                            <span x-text="file.name"></span>
                            <button type="button" x-on:click="files.splice(index, 1); $refs.prompt.focus()" :disabled="busy" aria-label="{{ __('Remove the file') }}"><x-filament::icon icon="heroicon-m-x-mark" /></button>
                        </span>
                    </template>
                </div>
                <textarea x-ref="prompt" x-model="draft" rows="1" :dir="draft ? 'auto' : null" maxlength="4000" placeholder="{{ __('Ask anything') }}" aria-label="{{ __('Message') }}"
                    x-on:paste="paste($event)"
                    x-on:input="$el.style.height = 'auto'; $el.style.height = Math.min($el.scrollHeight, 160) + 'px'"
                    x-on:keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); send(draft) }"></textarea>
                <div class="sla-row">
                    <button type="button" class="sla-context" x-on:click="reading = ! reading; look()" :aria-pressed="reading" :class="reading || 'sla-context-off'" :title="reading ? {{ \Illuminate\Support\Js::from(__('Reading the open page. Click to stop')) }} : {{ \Illuminate\Support\Js::from(__('Click to let me read the open page')) }}">
                        <span x-show="reading"><x-filament::icon icon="heroicon-o-eye" /></span>
                        <span x-show="! reading" x-cloak><x-filament::icon icon="heroicon-o-eye-slash" /></span>
                        <span x-text="! reading ? {{ \Illuminate\Support\Js::from(__('Page hidden')) }} : (context.title ? context.title + (context.detail ? ' · ' + context.detail : '') : {{ \Illuminate\Support\Js::from(__('No page to read')) }})"></span>
                    </button>
                    <input type="file" x-ref="picker" multiple hidden accept="image/*,application/pdf,text/*,.md,.csv,.json" x-on:change="attach($el.files); $el.value = ''">
                    <button type="button" class="sla-clip" x-on:click="$refs.picker.click()" title="{{ __('Attach files. You can also paste or drop them here') }}" aria-label="{{ __('Attach files') }}"><x-filament::icon icon="heroicon-o-paper-clip" /></button>
                    <button type="submit" class="sla-send" :disabled="busy || ! (draft.trim() || files.length)" aria-label="{{ __('Send') }}"><x-filament::icon icon="heroicon-m-arrow-up" /></button>
                </div>
            </form>
            @if ($limits || $disclaimer)
                <p class="sla-note">
                    @if ($disclaimer)<span dir="auto">{{ $disclaimer }}</span>@endif
                    @if ($limits)
                        <span dir="auto" x-data="{ now: Date.now() / 1000, ends: @js($limits['resets']), timer: null, init() { this.timer = setInterval(() => this.now = Date.now() / 1000, 1000) }, destroy() { clearInterval(this.timer) } }" wire:key="limits-{{ $limits['left'] }}-{{ $limits['resets'] }}">
                            <span x-show="! ends || ends > now">{{ __($limits['label'] ?? ':left of :limit messages left', ['left' => $limits['left'], 'limit' => $limits['limit']]) }}</span>
                            <span x-show="ends && ends <= now" x-cloak>{{ __($limits['label'] ?? ':left of :limit messages left', ['left' => $limits['limit'], 'limit' => $limits['limit']]) }}</span>
                            <span x-show="ends > now" x-cloak x-text="'· ' + resets(ends - now)"></span>
                        </span>
                    @endif
                </p>
            @endif
        </footer>
    </aside>

    @include('filament-ai-assistant::script')
</div>
