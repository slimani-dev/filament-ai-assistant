{{-- Every paragraph and list has its own direction: answers mix Arabic and English. --}}
@php($html = \Illuminate\Support\Str::markdown($text, ['html_input' => 'strip', 'allow_unsafe_links' => false]))
<div class="sla-md" dir="auto">{!! preg_replace(['/<(p|ul|ol|h[1-6]|blockquote|table)>/', '/<li>(\s*)<p dir="auto">/'], ['<$1 dir="auto">', '<li>$1<p>'], $html) !!}</div>
