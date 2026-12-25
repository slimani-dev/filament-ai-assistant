<div class="sla-card sla-table">
    <div>
        <table>
            <thead><tr>@foreach ($columns as $column)<th>{{ $column }}</th>@endforeach</tr></thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        @foreach ($row['cells'] as $cell)
                            <td dir="auto">@if ($loop->first && $row['url'])<a href="{{ $row['url'] }}" wire:navigate>{{ \Illuminate\Support\Str::limit($cell, 60) ?: '—' }}</a>@else{{ \Illuminate\Support\Str::limit($cell, 60) ?: '—' }}@endif</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($note)<footer>{{ $note }}</footer>@endif
</div>
