@foreach ($groups as $group)
    <div class="sla-card sla-split">
        <h4>{{ $group['label'] }}</h4>
        <ul>
            @foreach ($group['parts'] as $part)
                <li><span dir="auto">{{ $part['label'] }}</span><b>{{ $part['count'] }}</b><i style="--part: {{ $part['percent'] }}%"></i></li>
            @endforeach
        </ul>
    </div>
@endforeach
@if ($gaps !== [])
    <div class="sla-card sla-gaps">
        <h4>{{ __('Missing') }}</h4>
        @foreach ($gaps as $gap)
            <div>
                <strong>{{ $gap['label'] }} <b>{{ $gap['count'] }}</b></strong>
                <p>
                    @foreach ($gap['records'] as $record)
                        @if ($record['url'])<a href="{{ $record['url'] }}" wire:navigate dir="auto" title="{{ __('Fill it in') }}">{{ $record['label'] }}</a>@else<span dir="auto">{{ $record['label'] }}</span>@endif
                    @endforeach
                    @if ($gap['count'] > count($gap['records']))<small dir="ltr">+{{ $gap['count'] - count($gap['records']) }}</small>@endif
                </p>
            </div>
        @endforeach
    </div>
@endif
