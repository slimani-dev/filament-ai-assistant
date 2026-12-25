{{-- The main one is filled, the others are quiet; a link to the page already open is hidden. --}}
<div class="sla-view">
    @foreach ($links as $link)
        <a href="{{ $link['url'] }}" wire:navigate x-show="elsewhere(@js($link['url']))"><x-filament::icon :icon="$link['icon']" /><span dir="auto">{{ $link['label'] }}</span></a>
    @endforeach
</div>
