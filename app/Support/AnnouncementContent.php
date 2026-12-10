<?php

namespace App\Support;

use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Support\HtmlString;

class AnnouncementContent
{
    public static function forEditor(?string $content): string
    {
        $content ??= '';

        // Older announcements were stored as plain text, including line breaks.
        if (! preg_match('/<\/?(?:p|div|br|strong|em|b|i|u|s|h[1-6]|ul|ol|li|blockquote|a)(?:\s|\/?>)/i', $content)) {
            return '<p>'.nl2br(e($content)).'</p>';
        }

        return $content;
    }

    public static function render(?string $content): HtmlString
    {
        return new HtmlString(RichContentRenderer::make(static::forEditor($content))->toHtml());
    }
}
