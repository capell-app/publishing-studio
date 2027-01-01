<?php

declare(strict_types=1);

namespace Capell\PublishingStudio\Support;

use Illuminate\Support\HtmlString;

/** Text somebody typed, for use inside an email written in Markdown: shown as typed, line breaks kept. */
final class EmailText
{
    public static function literal(string $text): HtmlString
    {
        // Markdown treats character references as text. The plain-text mail renderer decodes them.
        $encoded = preg_replace_callback('/[[:punct:]]/', static fn (array $match): string => '&#' . ord($match[0]) . ';', trim($text)) ?? '';

        // Without the u flag \R matches single bytes and cuts letters such as "Å" and "х" in half.
        return new HtmlString(preg_replace('/\s*\R\s*/u', "<br>\n", $encoded) ?? '');
    }
}
