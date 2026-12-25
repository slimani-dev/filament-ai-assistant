<div class="sla-card sla-fields">
    <h4>{{ $title }}</h4>
    <dl>
        @foreach ($fields as $field)
            <div @class(['sla-is-'.($field['state'] ?? '') => filled($field['state'] ?? null)])><dt>{{ $field['label'] }}</dt><dd dir="auto">{{ $field['value'] }}</dd></div>
        @endforeach
    </dl>
</div>
