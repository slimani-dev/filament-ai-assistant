{{-- What was sent with a message. --}}
<span class="sla-files">
    @foreach ($files as $file)
        @if ($file['preview'])
            <img src="{{ $file['preview'] }}" alt="{{ $file['name'] }}" title="{{ $file['name'] }}">
        @else
            <span class="sla-file" dir="auto"><x-filament::icon icon="heroicon-o-document" />{{ $file['name'] }}</span>
        @endif
    @endforeach
</span>
