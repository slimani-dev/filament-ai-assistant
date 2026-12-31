<button type="button" class="sla-open" x-data x-on:click="$dispatch('sla-toggle')" aria-label="{{ $label }}" title="{{ __('Ask the assistant') }}">
    <x-filament::icon icon="heroicon-o-sparkles" /><span>{{ $label }}</span>
</button>
