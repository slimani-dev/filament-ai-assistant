<div class="sla-card sla-table">
    <div>
        <table>
            <thead><tr>@foreach ($columns as $column)<th>{{ $column }}</th>@endforeach<th></th></tr></thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        @foreach ($row['cells'] as $cell)
                            <td dir="auto">@if ($loop->first && $row['url'])<a href="{{ $row['url'] }}" wire:navigate>{{ \Illuminate\Support\Str::limit($cell, 60) ?: '—' }}</a>@else{{ \Illuminate\Support\Str::limit($cell, 60) ?: '—' }}@endif</td>
                        @endforeach
                        <td class="sla-go">@if ($row['url'])<a href="{{ $row['url'] }}" wire:navigate title="{{ __('View') }}" aria-label="{{ __('View') }} {{ $row['cells'][0] ?? '' }}"><x-filament::icon icon="heroicon-o-eye" /></a>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($note)<footer>{{ $note }}</footer>@endif
</div>
