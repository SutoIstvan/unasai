<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMText;
use DOMXPath;

/**
 * Чистка HTML описаний старого шопа перед отправкой в UNAS (шаблон Oberon).
 *
 * - убирает шрифты/размеры/отступы из inline-стилей (цвет, выравнивание, жирность остаются), Word-мусор, <font>;
 * - h1 → h2 (на странице товара/категории h1 — это название);
 * - картинки и видео не вылезают за экран (max-width:100%, height:auto);
 * - таблицы без фиксированных ширин/высот, с горизонтальной прокруткой на мобильных;
 * - убирает пустые абзацы и пустые inline-теги, цепочки &nbsp; → пробел.
 *
 * Повторный вызов результат не меняет.
 */
class LegacyHtmlNormalizer
{
    /** CSS-свойства, которые убираем (префиксы). */
    private const DROP_STYLES = [
        'font-family', 'font-size', 'font', 'line-height', 'letter-spacing', 'word-spacing', 'text-indent',
        'margin', 'margin-', 'padding', 'padding-', 'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height',
        'mso-', 'tab-stops', 'page-break-', 'text-autospace', 'text-justify', 'white-space', 'box-sizing',
        '-webkit-', 'orphans', 'widows', 'font-variant', 'font-variant-', 'text-decoration-thickness',
        'text-decoration-style', 'text-decoration-color', 'caret-color',
    ];

    /** Минимальный контраст цвета текста к фону (WCAG: 3 — крупный текст; берём чуть мягче, чтобы не трогать фирменный синий). */
    private const MIN_CONTRAST = 2.5;

    private const NAMED_COLORS = [
        'white' => [255, 255, 255], 'black' => [0, 0, 0], 'yellow' => [255, 255, 0], 'aqua' => [0, 255, 255],
        'cyan' => [0, 255, 255], 'lime' => [0, 255, 0], 'silver' => [192, 192, 192], 'gray' => [128, 128, 128],
        'grey' => [128, 128, 128], 'red' => [255, 0, 0], 'blue' => [0, 0, 255], 'green' => [0, 128, 0],
        'orange' => [255, 165, 0], 'navy' => [0, 0, 128], 'maroon' => [128, 0, 0], 'purple' => [128, 0, 128],
        'teal' => [0, 128, 128], 'olive' => [128, 128, 0], 'fuchsia' => [255, 0, 255], 'magenta' => [255, 0, 255],
    ];

    private const INLINE_TAGS = ['span', 'strong', 'b', 'em', 'i', 'u', 'a', 'font', 'small', 'big', 'sup', 'sub'];

    private const KEEP_EMPTY = ['img', 'iframe', 'br', 'hr', 'video', 'embed', 'object', 'input'];

    private const WRAPPER_STYLE = 'overflow-x:auto';

    public static function normalize(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return $html;
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div id="fp-root">'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($dom);
        $root = $xpath->query('//div[@id="fp-root"]')->item(0);

        if (! $root instanceof DOMElement) {
            return $html;
        }

        foreach (iterator_to_array($xpath->query('.//comment()', $root)) as $comment) {
            $comment->parentNode?->removeChild($comment);
        }

        foreach (iterator_to_array($xpath->query('.//style|.//script|.//meta|.//link|.//xml|.//colgroup|.//col', $root)) as $node) {
            $node->parentNode?->removeChild($node);
        }

        foreach (iterator_to_array($xpath->query('.//*', $root)) as $element) {
            if ($element instanceof DOMElement && $element->parentNode !== null) {
                self::element($dom, $element);
            }
        }

        self::removeEmpty($root);
        $root->normalize(); // соседние текстовые узлы (после снятия обёрток) → один, как при повторном разборе

        foreach (iterator_to_array($xpath->query('.//text()', $root)) as $text) {
            if ($text instanceof DOMText) {
                // 2+ неразрывных пробела подряд (вёрстка отступами) → обычный пробел
                $text->data = (string) preg_replace('~[\x{00A0} ]*\x{00A0}[\x{00A0} ]*\x{00A0}[\x{00A0} ]*~u', ' ', $text->data);
            }
        }

        $result = '';

        foreach ($root->childNodes as $child) {
            $result .= $dom->saveHTML($child);
        }

        return trim($result);
    }

    private static function element(DOMDocument $dom, DOMElement $element): void
    {
        $tag = strtolower($element->tagName);

        // Word: <o:p>, <w:…> — оставляем только содержимое
        if (str_contains($tag, ':')) {
            self::unwrap($element);

            return;
        }

        if ($tag === 'font') {
            $color = $element->getAttribute('color');
            $span = self::rename($dom, $element, 'span');
            $span->removeAttribute('face');
            $span->removeAttribute('size');
            $span->removeAttribute('color');

            if ($color !== '') {
                $span->setAttribute('style', 'color:'.$color);
            }

            $element = $span;
            $tag = 'span';
        }

        if ($tag === 'h1') {
            $element = self::rename($dom, $element, 'h2');
            $tag = 'h2';
        }

        foreach (['lang', 'face'] as $attribute) {
            $element->removeAttribute($attribute);
        }

        if (preg_match('~^\s*Mso~i', $element->getAttribute('class'))) {
            $element->removeAttribute('class');
        }

        $styles = self::styles($element->getAttribute('style'));
        $width = $styles['width'] ?? null;

        foreach (array_keys($styles) as $property) {
            foreach (self::DROP_STYLES as $drop) {
                if ($property === $drop || (str_ends_with($drop, '-') && str_starts_with($property, $drop))) {
                    unset($styles[$property]);

                    break;
                }
            }
        }

        // Старый сайт местами был на тёмном фоне: светлый текст на белом фоне Oberon не читается → цвет шаблона
        if (isset($styles['color']) && ! self::readable($styles['color'], self::background($element, $styles))) {
            unset($styles['color']);
        }

        if ($tag === 'img') {
            // Ширина по замыслу автора остаётся (маленькие картинки у текста), но не больше экрана; высота — по пропорции
            $width ??= ctype_digit($element->getAttribute('width')) ? $element->getAttribute('width').'px' : null;

            if ($width !== null && preg_match('~^\d+(?:\.\d+)?(?:px|%)$~', $width)) {
                $styles['width'] = $width;
            }

            $styles['max-width'] = '100%';
            $styles['height'] = 'auto';
            $element->removeAttribute('width');
            $element->removeAttribute('height');
        } elseif ($tag === 'iframe' || $tag === 'video') {
            $styles['max-width'] = '100%';
        } elseif (in_array($tag, ['table', 'tr', 'td', 'th', 'tbody', 'thead'], true)) {
            $element->removeAttribute('width');
            $element->removeAttribute('height');
        }

        if ($styles === []) {
            $element->removeAttribute('style');
        } else {
            $element->setAttribute('style', implode(';', array_map(fn (string $p, string $v): string => "{$p}:{$v}", array_keys($styles), $styles)));
        }

        if ($tag === 'span' && $element->attributes->length === 0) {
            self::unwrap($element);

            return;
        }

        if ($tag === 'table') {
            $parent = $element->parentNode;
            $alreadyWrapped = $parent instanceof DOMElement && $parent->tagName === 'div'
                && str_replace(' ', '', $parent->getAttribute('style')) === self::WRAPPER_STYLE
                && $parent->childNodes->length === 1;

            if (! $alreadyWrapped) {
                $wrapper = $dom->createElement('div');
                $wrapper->setAttribute('style', self::WRAPPER_STYLE);
                $element->parentNode?->replaceChild($wrapper, $element);
                $wrapper->appendChild($element);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function styles(string $style): array
    {
        $result = [];

        foreach (explode(';', html_entity_decode($style, ENT_QUOTES | ENT_HTML5, 'UTF-8')) as $declaration) {
            if (! str_contains($declaration, ':')) {
                continue;
            }

            [$property, $value] = array_map('trim', explode(':', $declaration, 2));
            $property = strtolower($property);

            if ($property !== '' && $value !== '') {
                $result[$property] = $value;
            }
        }

        return $result;
    }

    /**
     * Ближайший фон: собственный или предка (в пределах описания).
     * null — фона нет (белый фон шаблона), false — фон не цветом (картинка и т.п.), контраст не проверяем.
     *
     * @param  array<string, string>  $styles  уже разобранные стили самого элемента
     * @return array{int, int, int}|false|null
     */
    private static function background(DOMElement $element, array $styles): array|false|null
    {
        $node = $element;

        while ($node instanceof DOMElement && $node->getAttribute('id') !== 'fp-root') {
            $own = $node === $element ? $styles : self::styles($node->getAttribute('style'));
            $value = $own['background-color'] ?? $own['background'] ?? ($node->getAttribute('bgcolor') ?: null);

            if ($value !== null && ! preg_match('~^\s*(transparent|none|inherit|initial)\b~i', $value)) {
                return self::rgb($value) ?? (preg_match('~url\(~i', $value) ? false : null);
            }

            $node = $node->parentNode;
        }

        return null;
    }

    /**
     * @param  array{int, int, int}|false|null  $background
     */
    private static function readable(string $color, array|false|null $background): bool
    {
        $color = strtolower(trim(str_replace('!important', '', $color)));

        if ($color === '' || $color === 'null' || $color === 'undefined') {
            return false; // мусор из старого редактора
        }

        $rgb = self::rgb($color);

        if ($rgb === null || $background === false) {
            return true; // inherit, currentColor, var(...) или фон-картинка — не трогаем
        }

        $light = max(self::luminance($rgb), self::luminance($background ?? [255, 255, 255]));
        $dark = min(self::luminance($rgb), self::luminance($background ?? [255, 255, 255]));

        return ($light + 0.05) / ($dark + 0.05) >= self::MIN_CONTRAST;
    }

    /**
     * @return array{int, int, int}|null
     */
    private static function rgb(string $value): ?array
    {
        $value = strtolower(trim(str_replace('!important', '', $value)));

        if (preg_match('~#([0-9a-f]{6})\b~', $value, $match)) {
            return array_map('hexdec', str_split($match[1], 2));
        }

        if (preg_match('~#([0-9a-f]{3})\b~', $value, $match)) {
            return array_map(fn (string $c): int => hexdec($c.$c), str_split($match[1]));
        }

        if (preg_match('~rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)~', $value, $match)) {
            return [(int) $match[1], (int) $match[2], (int) $match[3]];
        }

        foreach (self::NAMED_COLORS as $name => $rgb) {
            if (preg_match('~(^|\s)'.$name.'(\s|$)~', $value)) {
                return $rgb;
            }
        }

        return null;
    }

    /**
     * @param  array{int, int, int}  $rgb
     */
    private static function luminance(array $rgb): float
    {
        $channel = function (int $value): float {
            $c = $value / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($rgb[0]) + 0.7152 * $channel($rgb[1]) + 0.0722 * $channel($rgb[2]);
    }

    /** Пустые абзацы и пустые inline-теги (только пробелы/&nbsp;) — снизу вверх. */
    private static function removeEmpty(DOMElement $root): void
    {
        $elements = iterator_to_array($root->getElementsByTagName('*'));

        foreach (array_reverse($elements) as $element) {
            if (! $element instanceof DOMElement || $element->parentNode === null) {
                continue;
            }

            $tag = strtolower($element->tagName);

            if (! in_array($tag, [...self::INLINE_TAGS, 'p'], true) || self::hasContent($element)) {
                continue;
            }

            if ($tag === 'p') {
                $element->parentNode->removeChild($element);
            } else {
                // <a><strong> </strong></a> → пробел (чтобы не слиплись соседние слова)
                $hasSpace = $element->textContent !== '';
                $element->parentNode->replaceChild($element->ownerDocument->createTextNode($hasSpace ? ' ' : ''), $element);
            }
        }
    }

    private static function hasContent(DOMElement $element): bool
    {
        if (trim(str_replace("\u{00A0}", ' ', $element->textContent)) !== '') {
            return true;
        }

        foreach (self::KEEP_EMPTY as $tag) {
            if ($tag !== 'br' && $element->getElementsByTagName($tag)->length > 0) {
                return true;
            }
        }

        return false;
    }

    private static function unwrap(DOMElement $element): void
    {
        $parent = $element->parentNode;

        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }

    private static function rename(DOMDocument $dom, DOMElement $element, string $tag): DOMElement
    {
        $new = $dom->createElement($tag);

        foreach (iterator_to_array($element->attributes) as $attribute) {
            $new->setAttribute($attribute->nodeName, $attribute->nodeValue);
        }

        while ($element->firstChild !== null) {
            $new->appendChild($element->firstChild);
        }

        $element->parentNode->replaceChild($new, $element);

        return $new;
    }
}
