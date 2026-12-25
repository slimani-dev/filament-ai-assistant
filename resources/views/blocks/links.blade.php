<div class="sla-card sla-links">
    @foreach ($links as $link)
        <a href="{{ $link['url'] }}" wire:navigate><span dir="auto">{{ $link['title'] }}</span><small>{{ $link['hint'] }}</small></a>
    @endforeach
</div>
