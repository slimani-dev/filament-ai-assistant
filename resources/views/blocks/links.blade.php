<div class="sla-card sla-links">
    @foreach ($links as $link)
        <a href="{{ $link['url'] }}" wire:navigate><span dir="auto">{{ $link['title'] }}</span><small>{{ $link['hint'] }}</small><x-filament::icon icon="heroicon-m-chevron-right" /></a>
    @endforeach
</div>
