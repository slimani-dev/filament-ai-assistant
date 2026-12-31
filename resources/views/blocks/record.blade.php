<div class="sla-card sla-record">
    <header>
        <span><x-filament::icon :icon="$icon" /></span>
        <div><small>{{ __('Saved: :item', ['item' => $kind]) }}</small><strong dir="auto">{{ $title }}</strong></div>
    </header>
    @if ($facts !== [])
        <ul>@foreach ($facts as $fact)<li dir="auto"><small>{{ $fact['label'] }}</small> {{ \Illuminate\Support\Str::limit($fact['value'], 40) }}</li>@endforeach</ul>
    @endif
    @include('filament-ai-assistant::blocks.view', ['links' => $links])
</div>
