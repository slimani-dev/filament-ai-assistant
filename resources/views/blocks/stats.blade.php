<div class="sla-stats">
    @foreach ($items as $item)
        <div class="sla-card"><small>{{ $item['label'] }}</small><strong>{{ $item['value'] }}</strong>@if (filled($item['hint'] ?? null))<em>{{ $item['hint'] }}</em>@endif</div>
    @endforeach
</div>
