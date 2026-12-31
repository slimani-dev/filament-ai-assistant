<?php

namespace Slimani\AiAssistant\Support;

use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\RichEditor\StateCasts\RichEditorStateCast;
use Illuminate\Support\Str;

/** The text of a rich editor: HTML for the AI, a document for the editor. */
class RichText
{
    private const array PLAIN_NODES = [
        'doc', 'paragraph', 'text', 'heading', 'bulletList', 'orderedList', 'listItem', 'blockquote', 'codeBlock', 'hardBreak', 'horizontalRule', 'table', 'tableRow', 'tableHeader', 'tableCell',
    ];

    public static function html(mixed $state): string
    {
        return blank($state) ? '' : rescue(fn (): string => RichContentRenderer::make($state)->toHtml(), '', false);
    }

    public static function text(mixed $state): string
    {
        return OpenPage::plain(preg_replace('~</(?:p|h[1-6]|li|blockquote|pre|td|th)>|<br[^>]*>~i', '$0 ', self::html($state)));
    }

    /**
     * What the editor stores for an HTML or Markdown text. Scripts and unknown tags are dropped.
     *
     * @return array<string, mixed>
     */
    public static function document(RichEditor $field, string $text): array
    {
        $html = preg_match('~</?(p|h[1-6]|ul|ol|li|strong|em|b|i|u|a|br|blockquote|table)\b~i', $text) === 1
            ? $text
            : Str::markdown($text, ['html_input' => 'strip', 'allow_unsafe_links' => false]);

        return json_decode(json_encode((new RichEditorStateCast($field))->set(Str::sanitizeHtml(trim($html)))), true);
    }

    /** Pictures, blocks, mentions: a new text would lose them. */
    public static function hasMoreThanText(mixed $state): bool
    {
        $state = is_string($state) ? RichContentRenderer::make($state)->toArray() : json_decode(json_encode($state), true);

        return is_array($state) && self::isSpecial($state);
    }

    /** @param  array<string, mixed>  $node */
    private static function isSpecial(array $node): bool
    {
        return ! in_array($node['type'] ?? 'doc', self::PLAIN_NODES, true)
            || collect($node['content'] ?? [])->contains(fn (mixed $child): bool => is_array($child) && self::isSpecial($child));
    }
}
