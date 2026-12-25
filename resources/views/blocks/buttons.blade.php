<div class="sla-chips">
    @foreach ($messages as $text)
        <button type="button" x-on:click="send(@js($text))">{{ $text }}</button>
    @endforeach
</div>
