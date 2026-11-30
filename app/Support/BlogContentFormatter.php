<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Str;

/**
 * Turns editor-authored blog HTML into clean, consistently structured article
 * markup on the server, so the page arrives already formatted (it used to be
 * restyled by JavaScript after load, which caused a visible "jump").
 *
 * Adds: figures with captions, code blocks with a language bar + copy button,
 * pull quotes, Note/Tip/Important/Warning callouts, responsive embeds,
 * scrollable tables, heading anchors + a table of contents, safe links.
 */
class BlogContentFormatter
{
    private const DROP_TAGS = ['script', 'style', 'link', 'meta', 'noscript', 'object', 'embed', 'form', 'input', 'button'];

    private const STRIP_ATTRIBUTES = [
        'style', 'class', 'id', 'align', 'bgcolor', 'border', 'cellpadding', 'cellspacing',
        'color', 'face', 'size', 'width', 'height', 'valign', 'dir', 'lang',
    ];

    private const CALLOUT_TYPES = [
        'note' => 'note',
        'tip' => 'tip',
        'pro tip' => 'tip',
        'important' => 'important',
        'key takeaway' => 'tip',
        'warning' => 'warning',
        'caution' => 'warning',
    ];

    /**
     * @return array{html: string, toc: array<int, array{id: string, text: string}>, reading_minutes: int}
     */
    public static function format(?string $html): array
    {
        $html = trim((string) $html);
        if ($html === '') {
            return ['html' => '', 'toc' => [], 'reading_minutes' => 0];
        }

        $html = BlogMedia::normalizeHtml($html);

        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8"><div id="__blog_root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($doc);
        $root = $xpath->query('//*[@id="__blog_root"]')->item(0);
        if (!$root instanceof DOMElement) {
            return ['html' => $html, 'toc' => [], 'reading_minutes' => self::readingMinutes(strip_tags($html))];
        }

        self::dropUnsafe($xpath, $root);
        self::unwrapTags($xpath, $root, ['font', 'span']);
        self::cleanAttributes($xpath, $root);
        self::removeEmptyParagraphs($xpath, $root);
        $toc = self::headings($doc, $xpath, $root);
        self::figures($doc, $xpath, $root);
        self::codeBlocks($doc, $xpath, $root);
        self::quotes($doc, $xpath, $root);
        self::callouts($doc, $xpath, $root);
        self::lists($doc, $xpath, $root);
        self::tables($doc, $xpath, $root);
        self::embeds($doc, $xpath, $root);
        self::links($xpath, $root);

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }

        return [
            'html' => trim($out),
            'toc' => count($toc) >= 3 ? $toc : [],
            'reading_minutes' => self::readingMinutes($root->textContent),
        ];
    }

    private static function readingMinutes(string $text): int
    {
        $words = str_word_count(trim(preg_replace('/\s+/u', ' ', $text) ?? ''));

        return $words > 0 ? max(1, (int) round($words / 220)) : 0;
    }

    private static function dropUnsafe(DOMXPath $xpath, DOMElement $root): void
    {
        foreach (self::DROP_TAGS as $tag) {
            foreach (iterator_to_array($xpath->query('.//' . $tag, $root)) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }
        // Only https embeds from the page's iframe allow-list survive.
        foreach (iterator_to_array($xpath->query('.//iframe', $root)) as $iframe) {
            $src = trim((string) $iframe->getAttribute('src'));
            if (!preg_match('#^https://#i', $src)) {
                $iframe->parentNode?->removeChild($iframe);
            }
        }
    }

    private static function unwrapTags(DOMXPath $xpath, DOMElement $root, array $tags): void
    {
        foreach ($tags as $tag) {
            foreach (iterator_to_array($xpath->query('.//' . $tag, $root)) as $node) {
                self::unwrap($node);
            }
        }
    }

    private static function unwrap(DOMNode $node): void
    {
        $parent = $node->parentNode;
        if (!$parent) {
            return;
        }
        while ($node->firstChild) {
            $parent->insertBefore($node->firstChild, $node);
        }
        $parent->removeChild($node);
    }

    private static function cleanAttributes(DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//*', $root)) as $el) {
            if (!$el instanceof DOMElement) {
                continue;
            }
            $language = '';
            if (in_array($el->tagName, ['pre', 'code'], true)
                && preg_match('/(?:language|lang)-([a-z0-9+#.-]+)/i', (string) $el->getAttribute('class'), $m)) {
                $language = strtolower($m[1]);
            }
            foreach (iterator_to_array($el->attributes) as $attr) {
                $name = strtolower($attr->name);
                if (in_array($name, self::STRIP_ATTRIBUTES, true) || str_starts_with($name, 'on')) {
                    $el->removeAttribute($attr->name);
                }
            }
            if ($language !== '') {
                $el->setAttribute('data-language', $language);
            }
            if ($el->tagName === 'a') {
                $href = trim((string) $el->getAttribute('href'));
                if (preg_match('/^\s*(javascript|data|vbscript):/i', $href)) {
                    $el->removeAttribute('href');
                }
            }
        }
    }

    private static function isBlank(DOMNode $node): bool
    {
        return trim(str_replace("\xC2\xA0", ' ', $node->textContent)) === '';
    }

    private static function removeEmptyParagraphs(DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//p', $root)) as $p) {
            if (self::isBlank($p) && $xpath->query('.//img|.//iframe|.//video', $p)->length === 0) {
                $p->parentNode?->removeChild($p);
            }
        }
    }

    /**
     * Headings get stable anchors; an in-body H1 becomes H2 (the page already has the title H1).
     *
     * @return array<int, array{id: string, text: string}>
     */
    private static function headings(DOMDocument $doc, DOMXPath $xpath, DOMElement $root): array
    {
        foreach (iterator_to_array($xpath->query('.//h1', $root)) as $h1) {
            $h2 = $doc->createElement('h2');
            while ($h1->firstChild) {
                $h2->appendChild($h1->firstChild);
            }
            $h1->parentNode?->replaceChild($h2, $h1);
        }

        $toc = [];
        $used = [];
        foreach (iterator_to_array($xpath->query('.//h2|.//h3', $root)) as $heading) {
            $text = trim(preg_replace('/\s+/u', ' ', $heading->textContent) ?? '');
            if ($text === '') {
                $heading->parentNode?->removeChild($heading);
                continue;
            }
            $base = Str::slug(Str::limit($text, 60, '')) ?: 'section';
            $id = $base;
            $n = 2;
            while (isset($used[$id])) {
                $id = $base . '-' . $n++;
            }
            $used[$id] = true;
            $heading->setAttribute('id', $id);
            if ($heading->tagName === 'h2') {
                $toc[] = ['id' => $id, 'text' => Str::limit($text, 90)];
            }
        }

        return $toc;
    }

    private static function figures(DOMDocument $doc, DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//img', $root)) as $img) {
            if (!$img instanceof DOMElement) {
                continue;
            }
            $img->setAttribute('loading', 'lazy');
            $img->setAttribute('decoding', 'async');
            if (!$img->hasAttribute('alt')) {
                $img->setAttribute('alt', '');
            }

            // Already inside a figure: just tag it.
            $figure = $xpath->query('ancestor::figure', $img)->item(0);
            if ($figure instanceof DOMElement) {
                $figure->setAttribute('class', 'blog-figure');
                continue;
            }

            // A paragraph that holds only this image (optionally linked) becomes a figure.
            $holder = $img->parentNode instanceof DOMElement && $img->parentNode->tagName === 'a' ? $img->parentNode : $img;
            $p = $holder->parentNode;
            if (!$p instanceof DOMElement || !in_array($p->tagName, ['p', 'div'], true)) {
                continue;
            }
            $others = 0;
            foreach ($p->childNodes as $child) {
                if ($child !== $holder && !($child->nodeType === XML_TEXT_NODE && self::isBlank($child)) && !($child instanceof DOMElement && $child->tagName === 'br')) {
                    $others++;
                }
            }
            if ($others > 0) {
                continue;
            }

            $figure = $doc->createElement('figure');
            $figure->setAttribute('class', 'blog-figure');
            $p->parentNode?->replaceChild($figure, $p);
            $figure->appendChild($holder);

            // Caption: the next short paragraph if it is all-italic or starts with Source/Image/Figure.
            $next = $figure->nextSibling;
            while ($next && $next->nodeType === XML_TEXT_NODE && self::isBlank($next)) {
                $next = $next->nextSibling;
            }
            if ($next instanceof DOMElement && $next->tagName === 'p') {
                $text = trim($next->textContent);
                $allItalic = $next->childNodes->length === 1
                    && $next->firstChild instanceof DOMElement
                    && in_array($next->firstChild->tagName, ['em', 'i', 'small'], true);
                if ($text !== '' && mb_strlen($text) <= 200
                    && ($allItalic || preg_match('/^(source|image|figure|fig\.|photo|credit)\b/i', $text))) {
                    $caption = $doc->createElement('figcaption');
                    while ($next->firstChild) {
                        $caption->appendChild($next->firstChild);
                    }
                    $next->parentNode?->removeChild($next);
                    $figure->appendChild($caption);
                }
            }
        }
    }

    private static function codeBlocks(DOMDocument $doc, DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//pre', $root)) as $pre) {
            if (!$pre instanceof DOMElement) {
                continue;
            }
            $code = $xpath->query('.//code', $pre)->item(0);
            $language = $pre->getAttribute('data-language')
                ?: ($code instanceof DOMElement ? $code->getAttribute('data-language') : '');

            $wrap = $doc->createElement('div');
            $wrap->setAttribute('class', 'blog-code');
            $bar = $doc->createElement('div');
            $bar->setAttribute('class', 'blog-code-bar');
            $label = $doc->createElement('span', $language !== '' ? strtoupper($language) : 'Code');
            $label->setAttribute('class', 'blog-code-lang');
            $copy = $doc->createElement('button', 'Copy');
            $copy->setAttribute('type', 'button');
            $copy->setAttribute('class', 'blog-code-copy');
            $copy->setAttribute('aria-label', 'Copy code');
            $bar->appendChild($label);
            $bar->appendChild($copy);

            $pre->parentNode?->replaceChild($wrap, $pre);
            $wrap->appendChild($bar);
            $wrap->appendChild($pre);
        }

        foreach (iterator_to_array($xpath->query('.//code[not(ancestor::pre)]', $root)) as $code) {
            if ($code instanceof DOMElement) {
                $code->setAttribute('class', 'blog-inline-code');
            }
        }
    }

    private static function quotes(DOMDocument $doc, DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//blockquote', $root)) as $quote) {
            if (!$quote instanceof DOMElement) {
                continue;
            }
            $quote->setAttribute('class', 'blog-quote');
            // A last line starting with a dash is the attribution.
            $last = null;
            foreach ($quote->childNodes as $child) {
                if ($child instanceof DOMElement || ($child->nodeType === XML_TEXT_NODE && !self::isBlank($child))) {
                    $last = $child;
                }
            }
            if ($last instanceof DOMElement && $last->tagName === 'p'
                && preg_match('/^\s*(—|–|-{1,2})\s*\S/u', $last->textContent)) {
                $last->setAttribute('class', 'blog-quote-cite');
            }
        }
    }

    private static function callouts(DOMDocument $doc, DOMXPath $xpath, DOMElement $root): void
    {
        $pattern = '/^\s*(' . implode('|', array_map('preg_quote', array_keys(self::CALLOUT_TYPES))) . ')\s*:/iu';
        foreach (iterator_to_array($xpath->query('./p', $root)) as $p) {
            if (!$p instanceof DOMElement || !preg_match($pattern, $p->textContent, $m)) {
                continue;
            }
            $type = self::CALLOUT_TYPES[strtolower($m[1])] ?? 'note';
            $box = $doc->createElement('div');
            $box->setAttribute('class', 'blog-callout blog-callout-' . $type);
            $box->setAttribute('role', 'note');
            $p->parentNode?->replaceChild($box, $p);
            $box->appendChild($p);
        }
    }

    private static function lists(DOMDocument $doc, DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//ul|.//ol', $root)) as $list) {
            if (!$list instanceof DOMElement) {
                continue;
            }
            $list->setAttribute('class', 'blog-list ' . ($list->tagName === 'ol' ? 'blog-list-ol' : 'blog-list-ul'));
            foreach (iterator_to_array($list->childNodes) as $child) {
                if ($child->nodeType === XML_TEXT_NODE) {
                    if (self::isBlank($child)) {
                        continue;
                    }
                    $li = $doc->createElement('li');
                    $list->replaceChild($li, $child);
                    $li->appendChild($child);
                    $child = $li;
                } elseif ($child instanceof DOMElement && $child->tagName !== 'li') {
                    $li = $doc->createElement('li');
                    $list->replaceChild($li, $child);
                    $li->appendChild($child);
                    $child = $li;
                }
                if ($child instanceof DOMElement) {
                    $child->setAttribute('class', 'blog-list-item');
                }
            }
        }
    }

    private static function tables(DOMDocument $doc, DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//table', $root)) as $table) {
            if (!$table instanceof DOMElement) {
                continue;
            }
            foreach (iterator_to_array($xpath->query('.//colgroup|.//col', $table)) as $col) {
                $col->parentNode?->removeChild($col);
            }
            $table->setAttribute('class', 'blog-content-table');
            $parent = $table->parentNode;
            if ($parent instanceof DOMElement && str_contains((string) $parent->getAttribute('class'), 'blog-table-wrap')) {
                continue;
            }
            $wrap = $doc->createElement('div');
            $wrap->setAttribute('class', 'blog-table-wrap');
            $wrap->setAttribute('tabindex', '0');
            $wrap->setAttribute('role', 'region');
            $wrap->setAttribute('aria-label', 'Scrollable table');
            $parent?->replaceChild($wrap, $table);
            $wrap->appendChild($table);
        }
    }

    private static function embeds(DOMDocument $doc, DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//iframe|.//video', $root)) as $media) {
            if (!$media instanceof DOMElement) {
                continue;
            }
            $media->setAttribute('class', 'blog-rich-media');
            if ($media->tagName === 'iframe') {
                $media->setAttribute('loading', 'lazy');
                $media->setAttribute('allowfullscreen', 'allowfullscreen');
            }
            $wrap = $doc->createElement('div');
            $wrap->setAttribute('class', 'blog-embed');
            // An iframe alone in a paragraph replaces the paragraph.
            $parent = $media->parentNode;
            $target = ($parent instanceof DOMElement && $parent->tagName === 'p' && trim($parent->textContent) === '') ? $parent : $media;
            $target->parentNode?->replaceChild($wrap, $target);
            $wrap->appendChild($media);
        }
    }

    private static function links(DOMXPath $xpath, DOMElement $root): void
    {
        $siteHost = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'armely.com';
        foreach (iterator_to_array($xpath->query('.//a[@href]', $root)) as $a) {
            if (!$a instanceof DOMElement) {
                continue;
            }
            $host = parse_url((string) $a->getAttribute('href'), PHP_URL_HOST);
            $internal = !$host || $host === $siteHost || str_ends_with((string) $host, 'armely.com');
            if (!$internal) {
                $a->setAttribute('target', '_blank');
                $a->setAttribute('rel', 'noopener noreferrer');
                $a->setAttribute('class', 'blog-external-link');
            }
        }
    }
}
