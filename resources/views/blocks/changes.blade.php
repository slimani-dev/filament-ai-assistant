<div class="sla-changes" x-data="{ changes: @js($changes), done: {}, async all() { for (const [i, c] of this.changes.entries()) if (! this.done[i] && await this.put(c)) this.done[i] = true } }">
    @foreach ($changes as $index => $change)
        <div class="sla-card sla-change">
            <h4>{{ $change['label'] }}</h4>
            <p dir="auto">@foreach ($change['diff'] as [$kind, $words])@if ($kind === 'same'){{ $words }}@elseif ($kind === 'old')<del>{{ $words }}</del>@else<ins>{{ $words }}</ins>@endif @endforeach</p>
            <footer>
                <button type="button" class="sla-yes" x-show="! done[{{ $index }}]" x-on:click="if (await put(changes[{{ $index }}])) done[{{ $index }}] = true">{{ __('Accept') }}</button>
                <span x-show="done[{{ $index }}]" x-cloak>✓ {{ __('Accepted') }}</span>
                <button type="button" x-show="done[{{ $index }}]" x-cloak x-on:click="if (await put(changes[{{ $index }}], true)) done[{{ $index }}] = false">{{ __('Undo') }}</button>
            </footer>
        </div>
    @endforeach
    @if (count($changes) > 1)
        <div class="sla-chips"><button type="button" x-on:click="all()">{{ __('Accept all') }}</button></div>
    @endif
</div>
