<div class="sla-sources">
    <small>{{ __('From the web') }}</small>
    @foreach ($sources as $source)
        <a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer nofollow" title="{{ $source['url'] }}"><x-filament::icon icon="heroicon-m-globe-alt" /><span dir="auto">{{ $source['title'] }}</span></a>
    @endforeach
</div>
