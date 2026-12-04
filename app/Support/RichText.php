<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Cleans the HTML produced by the rich text editor (including content pasted
 * from Word, Excel or web pages) while keeping its formatting.
 */
class RichText
{
    private const TAGS = [
        'p', 'br', 'div', 'span', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'sub', 'sup',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'hr', 'a',
        'ul', 'ol', 'li', 'table', 'caption', 'colgroup', 'col', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
    ];

    // Removed together with their content. Any other unknown tag is unwrapped.
    private const DROPPED = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript', 'head', 'title'];

    private const ATTRIBUTES = [
        'style', 'align', 'valign', 'colspan', 'rowspan', 'span', 'width', 'height',
        'border', 'cellpadding', 'cellspacing', 'start', 'type', 'href',
    ];

    private const STYLES = '/^(color|background-color|font-size|font-weight|font-style|text-align|text-decoration|text-indent|text-transform|vertical-align|line-height|white-space|list-style-type|width|height|(margin|padding)(-(top|right|bottom|left))?|border(-(top|right|bottom|left|collapse|spacing|color|style|width))*)$/';

    /**
     * HTML safe to print unescaped. Values saved before the editor existed are
     * plain text: they are escaped and keep their line breaks.
     */
    public static function render(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '';
        }

        return self::isHtml($value) ? self::clean($value) : nl2br(e($value));
    }

    /**
     * Value to store: cleaned HTML, untouched plain text, or null when empty.
     */
    public static function sanitize(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        if (!self::isHtml($value)) {
            return $value;
        }

        return self::clean($value) ?: null;
    }

    private static function isHtml(string $value): bool
    {
        return (bool) preg_match('/<\/?[a-z][^>]*>/i', $value);
    }

    public static function clean(string $html): string
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $document->getElementsByTagName('body')->item(0);
        if (!$body) {
            return '';
        }

        self::cleanChildren($body);

        $result = '';
        foreach ($body->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        // An editor left empty still sends markup such as <p>&nbsp;</p>.
        $text = trim(str_replace("\u{A0}", ' ', $body->textContent));
        if ($text === '' && !preg_match('/<(table|hr)\b/i', $result)) {
            return '';
        }

        return trim($result);
    }

    private static function cleanChildren(DOMNode $parent): void
    {
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node->nodeType === XML_TEXT_NODE) {
                continue;
            }

            if (!$node instanceof DOMElement) {
                $parent->removeChild($node);
                continue;
            }

            $tag = strtolower($node->nodeName);

            if (in_array($tag, self::DROPPED, true)) {
                $parent->removeChild($node);
                continue;
            }

            self::cleanChildren($node);

            if (!in_array($tag, self::TAGS, true)) {
                while ($node->firstChild) {
                    $parent->insertBefore($node->firstChild, $node);
                }
                $parent->removeChild($node);
                continue;
            }

            self::cleanAttributes($node);
        }
    }

    private static function cleanAttributes(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->nodeName);
            $value = trim($attribute->value);

            if (!in_array($name, self::ATTRIBUTES, true)) {
                $element->removeAttribute($attribute->nodeName);
            } elseif ($name === 'href' && !preg_match('/^(https?:|mailto:|tel:)/i', $value)) {
                $element->removeAttribute($attribute->nodeName);
            } elseif ($name === 'style') {
                $style = self::cleanStyle($value);
                $style === ''
                    ? $element->removeAttribute('style')
                    : $element->setAttribute('style', $style);
            }
        }
    }

    private static function cleanStyle(string $style): string
    {
        $kept = [];

        foreach (explode(';', $style) as $declaration) {
            [$property, $value] = array_pad(explode(':', $declaration, 2), 2, '');
            $property = strtolower(trim($property));
            $value = trim($value);

            if ($value === '' || !preg_match(self::STYLES, $property) || preg_match('/url\s*\(|expression|[\\\\<>@]/i', $value)) {
                continue;
            }

            $kept[] = $property . ': ' . $value;
        }

        return implode('; ', $kept);
    }
}
