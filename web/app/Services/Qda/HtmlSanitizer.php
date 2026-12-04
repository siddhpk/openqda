<?php

namespace App\Services\Qda;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer as SymfonySanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Cleans the HTML of a document before OpenQDA stores it (converted uploads
 * and edited texts). Uploaded documents come from anywhere and, in the laptop
 * edition, reach every collaborator: only text structure stays (headings,
 * paragraphs, lists, tables, emphasis, links and images); scripts, event
 * handlers, styles, forms, frames and javascript: or relative links go.
 *
 * Only tags and attributes are removed, never text, so the characters a
 * coding refers to stay where they are.
 */
final class HtmlSanitizer
{
    /** Old or office-specific wrappers whose text is kept without the tag. */
    private const UNWRAP = ['font', 'center', 'big', 'tt', 'strike', 'nobr', 'o:p', 'st1:personname', 'form', 'label', 'fieldset', 'legend'];

    private static ?SymfonySanitizer $sanitizer = null;

    private static function sanitizer(): SymfonySanitizer
    {
        if (self::$sanitizer) {
            return self::$sanitizer;
        }
        $config = (new HtmlSanitizerConfig)
            ->allowSafeElements()
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowMediaSchemes(['http', 'https', 'data'])
            ->allowRelativeLinks(false)
            ->allowRelativeMedias(false)
            ->dropAttribute('style', '*')
            ->dropAttribute('class', '*')
            ->dropAttribute('id', '*')
            ->withMaxInputLength(-1);
        foreach (self::UNWRAP as $element) {
            $config = $config->blockElement($element);
        }

        return self::$sanitizer = new SymfonySanitizer($config);
    }

    /**
     * A whole page keeps its <html><body> frame (as the converters write
     * it); a fragment (an edited text) stays a fragment.
     */
    public static function clean(string $html): string
    {
        if (trim($html) === '') {
            return $html;
        }
        if (preg_match('/<body[^>]*>(.*)<\/body>/is', $html, $m)) {
            return '<html><body>'.self::sanitizer()->sanitize($m[1]).'</body></html>';
        }
        if (preg_match('/<html[\s>]/i', $html)) {
            // a page without a body element: drop the head, keep the rest
            $html = preg_replace('/<head[^>]*>.*?<\/head>/is', '', $html) ?? '';

            return '<html><body>'.self::sanitizer()->sanitize($html).'</body></html>';
        }

        return self::sanitizer()->sanitize($html);
    }
}
