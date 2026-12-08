<?php

declare(strict_types=1);

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Allowlist HTML sanitizer for administrator-authored lesson text.
 *
 * The editor is a convenience, never a trust boundary. Every block body is
 * sanitized again on write and once more on render. The allowlist covers the
 * formatting the editor offers: headings, lists, quotes, links, tables,
 * inline images served by this application, code and simple alignment.
 *
 * Unknown elements are unwrapped (their text survives), dangerous elements are
 * removed with their contents, every on* attribute is dropped because it is
 * never allowed, and URL attributes are checked against explicit schemes.
 */
final class HtmlSanitizer
{
    public const MAX_INPUT = 300000;

    /** @var array<string, bool> */
    private const ALLOWED = [
        'p' => true, 'div' => true, 'br' => true, 'hr' => true,
        'h2' => true, 'h3' => true, 'h4' => true,
        'strong' => true, 'b' => true, 'em' => true, 'i' => true,
        'u' => true, 's' => true, 'strike' => true, 'del' => true,
        'ul' => true, 'ol' => true, 'li' => true,
        'blockquote' => true, 'pre' => true, 'code' => true,
        'a' => true, 'img' => true,
        'table' => true, 'thead' => true, 'tbody' => true, 'tfoot' => true,
        'tr' => true, 'th' => true, 'td' => true, 'caption' => true,
    ];

    /** @var array<string, bool> */
    private const BLOCK_TAGS = [
        'p' => true, 'div' => true, 'h2' => true, 'h3' => true, 'h4' => true,
        'li' => true, 'blockquote' => true, 'td' => true, 'th' => true,
    ];

    /** @var array<string, bool> */
    private const DANGEROUS = [
        'script' => true, 'style' => true, 'iframe' => true, 'object' => true,
        'embed' => true, 'form' => true, 'input' => true, 'textarea' => true,
        'select' => true, 'option' => true, 'button' => true, 'link' => true,
        'meta' => true, 'base' => true, 'svg' => true, 'math' => true,
        'template' => true, 'audio' => true, 'video' => true, 'source' => true,
        'track' => true, 'canvas' => true, 'map' => true, 'area' => true,
        'frame' => true, 'frameset' => true, 'applet' => true,
    ];

    public static function sanitize(?string $html): string
    {
        if ($html === null) {
            return '';
        }

        $html = trim($html);

        if ($html === '') {
            return '';
        }

        if (strlen($html) > self::MAX_INPUT) {
            $html = substr($html, 0, self::MAX_INPUT);
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $loaded = $doc->loadHTML(
            '<?xml encoding="UTF-8"><div id="nv-sanitizer-root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded === false) {
            return '';
        }

        $root = null;

        foreach ($doc->childNodes as $child) {
            if ($child instanceof DOMElement && $child->getAttribute('id') === 'nv-sanitizer-root') {
                $root = $child;
                break;
            }
        }

        if ($root === null) {
            return '';
        }

        self::cleanChildren($root);

        $output = '';

        foreach ($root->childNodes as $child) {
            $output .= $doc->saveHTML($child);
        }

        return trim($output);
    }

    private static function cleanChildren(DOMNode $parent): void
    {
        for ($node = $parent->firstChild; $node !== null;) {
            $next = $node->nextSibling;

            if ($node->nodeType === XML_COMMENT_NODE || $node->nodeType === XML_PI_NODE) {
                $parent->removeChild($node);
                $node = $next;
                continue;
            }

            if ($node->nodeType !== XML_ELEMENT_NODE) {
                $node = $next;
                continue;
            }

            /** @var DOMElement $element */
            $element = $node;
            $name    = strtolower($element->nodeName);

            if (isset(self::DANGEROUS[$name])) {
                $parent->removeChild($element);
                $node = $next;
                continue;
            }

            // Unwrap spans and unknown markup so their safe children survive.
            if (!isset(self::ALLOWED[$name])) {
                self::cleanChildren($element);
                self::unwrap($parent, $element);
                $node = $next;
                continue;
            }

            self::cleanAttributes($element, $name);
            self::cleanChildren($element);

            if ($name === 'img' && !$element->hasAttribute('src')) {
                $parent->removeChild($element);
                $node = $next;
                continue;
            }

            if ($name === 'a' && !$element->hasAttribute('href')) {
                self::unwrap($parent, $element);
                $node = $next;
                continue;
            }

            $node = $next;
        }
    }

    private static function unwrap(DOMNode $parent, DOMElement $element): void
    {
        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }

    private static function cleanAttributes(DOMElement $element, string $tag): void
    {
        $remove = [];

        foreach ($element->attributes as $attribute) {
            $name  = strtolower($attribute->nodeName);
            $value = $attribute->nodeValue;

            if (str_starts_with($name, 'on') || !self::attributeAllowed($tag, $name)) {
                $remove[] = $attribute->nodeName;
                continue;
            }

            if ($name === 'href') {
                $safe = self::safeHref($value);

                if ($safe === null) {
                    $remove[] = $attribute->nodeName;
                } else {
                    $element->setAttribute('href', $safe);
                }
                continue;
            }

            if ($name === 'src') {
                $safe = self::safeImageSrc($value);

                if ($safe === null) {
                    $remove[] = $attribute->nodeName;
                } else {
                    $element->setAttribute('src', $safe);
                }
                continue;
            }

            if ($name === 'dir') {
                $value = strtolower(trim($value));

                if (!in_array($value, ['rtl', 'ltr', 'auto'], true)) {
                    $remove[] = $attribute->nodeName;
                }
                continue;
            }

            if ($name === 'style') {
                $style = self::safeStyle($value);

                if ($style === '') {
                    $remove[] = $attribute->nodeName;
                } else {
                    $element->setAttribute('style', $style);
                }
                continue;
            }

            if (in_array($name, ['colspan', 'rowspan'], true)) {
                if (preg_match('/^\d{1,2}$/', trim($value)) !== 1) {
                    $remove[] = $attribute->nodeName;
                } else {
                    $element->setAttribute($name, (string) max(1, min(20, (int) $value)));
                }
                continue;
            }

            if ($name === 'start') {
                if (preg_match('/^-?\d{1,4}$/', trim($value)) !== 1) {
                    $remove[] = $attribute->nodeName;
                }
                continue;
            }

            if ($name === 'target') {
                $value = strtolower(trim($value));

                if ($value !== '_blank') {
                    $remove[] = $attribute->nodeName;
                }
                continue;
            }

            if ($name === 'rel') {
                // Normalized after the loop when the link is external.
                continue;
            }
        }

        foreach ($remove as $name) {
            $element->removeAttribute($name);
        }

        if ($tag === 'a' && $element->hasAttribute('href')) {
            $href = (string) $element->getAttribute('href');

            if (preg_match('#^https?://#i', $href) === 1) {
                $element->setAttribute('rel', 'noopener noreferrer');
            } else {
                $element->removeAttribute('target');
                $element->removeAttribute('rel');
            }
        }

        if ($tag === 'img') {
            $element->setAttribute('loading', 'lazy');
            $element->setAttribute('decoding', 'async');
            $element->removeAttribute('target');
            $element->removeAttribute('rel');
        }
    }

    private static function attributeAllowed(string $tag, string $name): bool
    {
        $global = ['dir', 'style', 'title'];

        if (in_array($name, $global, true)) {
            return in_array($tag, [
                'p', 'div', 'h2', 'h3', 'h4', 'li', 'blockquote', 'td', 'th', 'a', 'img',
            ], true) || $name === 'title';
        }

        if ($tag === 'a') {
            return in_array($name, ['href', 'target', 'rel'], true);
        }

        if ($tag === 'img') {
            return in_array($name, ['src', 'alt', 'width', 'height'], true);
        }

        if ($tag === 'ol') {
            return $name === 'start';
        }

        if ($tag === 'td' || $tag === 'th') {
            return in_array($name, ['colspan', 'rowspan', 'scope'], true);
        }

        return false;
    }

    private static function safeHref(string $value): ?string
    {
        $value = trim($value);

        if ($value === '' || strlen($value) > 2048) {
            return null;
        }

        // Reject control characters and whitespace that can smuggle a scheme.
        if (preg_match('/[\x00-\x20\x7F]/', $value) === 1 && preg_match('#^https?://#i', $value) !== 1) {
            return null;
        }

        if (preg_match('#^(https?://|mailto:|tel:)#i', $value) === 1) {
            return $value;
        }

        if (str_starts_with($value, '#')) {
            return $value;
        }

        if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
            return $value;
        }

        return null;
    }

    private static function safeImageSrc(string $value): ?string
    {
        $value = trim($value);

        if ($value === '' || strlen($value) > 2048) {
            return null;
        }

        if (!str_starts_with($value, '/') || str_starts_with($value, '//')) {
            return null;
        }

        if (preg_match('#/media/(lesson|thumb)/\d+(?:\?[A-Za-z0-9=&_.-]{0,80})?$#', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private static function safeStyle(string $style): string
    {
        $allowed = [];
        $parts   = explode(';', $style);

        foreach ($parts as $part) {
            if (strpos($part, ':') === false) {
                continue;
            }

            [$property, $value] = explode(':', $part, 2);
            $property = strtolower(trim($property));
            $value    = trim($value);

            if ($property === 'text-align'
                && in_array(strtolower($value), ['left', 'right', 'center', 'justify'], true)
            ) {
                $allowed['text-align'] = strtolower($value);
            }

            if ($property === 'direction'
                && in_array(strtolower($value), ['rtl', 'ltr'], true)
            ) {
                $allowed['direction'] = strtolower($value);
            }

            if ($property === 'unicode-bidi'
                && in_array(strtolower($value), ['embed', 'isolate', 'isolate-override', 'plaintext'], true)
            ) {
                $allowed['unicode-bidi'] = strtolower($value);
            }
        }

        $output = [];

        foreach ($allowed as $property => $value) {
            $output[] = $property . ': ' . $value;
        }

        return implode('; ', $output);
    }
}
