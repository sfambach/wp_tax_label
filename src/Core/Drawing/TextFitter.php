<?php declare(strict_types=1);

namespace TaxmodLabel\Core\Drawing;

use TaxmodLabel\Core\Pdf\PdfDocument;

/**
 * Sets a text into a box: shrinks it until it fits, or keeps its size and lets the box grow (Stefan 2026-11-10).
 *
 * @see docs/konzept.md §4
 */
final class TextFitter
{
    public const MIN_PT = 7.0;

    /** Line distance as a share of the type size. */
    public const LEADING = 1.15;

    /** Stefan 2026-12-12: a word of at least this many letters may be broken, with at least {@see self::PART_LETTERS} on each side. */
    private const WORD_LETTERS = 12;

    private const PART_LETTERS = 4;

    private const VOWELS = 'aeiouyäöüAEIOUYÄÖÜ';

    /** After these endings an «s» joins two words («Leistungs-induktivität»), so the break stands behind it. */
    private const JOINING_S = '/(ung|heit|keit|schaft|ion|tät|ling|tum)$/u';

    /**
     * Stefan 2026-12-12 «erst umbrechen und lange Wörter trennen, dann verkleinern»: the largest size up to $maxPt at which
     * the text fills at most $maxLines lines, a word wider than the line broken at a syllable. Where even the smallest size
     * does not hold it, it keeps its $maxLines lines there and the last one is cut with an ellipsis — before, it fell back
     * to one cut line, shrunk and cut at once.
     *
     * @return array{0: list<string>, 1: float}
     */
    public static function wrap(string $text, float $widthMm, float $maxPt, bool $bold, int $maxLines): array
    {
        for ($size = $maxPt; $size >= self::MIN_PT; $size -= 0.5) {
            $lines = self::broken($text, $widthMm, $size, $bold, false);
            $fits  = count($lines) <= $maxLines;
            foreach ($lines as $line) {
                $fits = $fits && PdfDocument::textWidthMm($line, $size, $bold) <= $widthMm;
            }
            if ($fits) {
                return [$lines, $size];
            }
        }
        $lines = self::broken($text, $widthMm, self::MIN_PT, $bold, true);
        if (count($lines) <= $maxLines) {
            return [$lines, self::MIN_PT];
        }
        $lines = array_slice($lines, 0, max(1, $maxLines));
        $cut   = rtrim((string) array_pop($lines), '-');
        while (mb_strlen($cut) > 1 && PdfDocument::textWidthMm($cut . '…', self::MIN_PT, $bold) > $widthMm) {
            $cut = mb_substr($cut, 0, -1);
        }
        $lines[] = rtrim($cut) . '…';

        return [$lines, self::MIN_PT];
    }

    /**
     * The words set into lines, a word wider than the whole line broken — at a syllable, behind a hyphen or a slash it
     * carries; with $anywhere, where nothing else fits, at any letter. A word that fits a line of its own is never broken.
     *
     * @return list<string>
     */
    private static function broken(string $text, float $widthMm, float $sizePt, bool $bold, bool $anywhere): array
    {
        $words   = preg_split('/\s+/u', trim($text)) ?: [$text];
        $lines   = [];
        $current = '';
        $fits    = static fn (string $line): bool => PdfDocument::textWidthMm($line, $sizePt, $bold) <= $widthMm;
        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($fits($candidate)) {
                $current = $candidate;
                continue;
            }
            if ($fits($word)) {
                $lines[] = $current;
                $current = $word;
                continue;
            }
            $rest = $word;
            while (true) {
                $lead = $current === '' ? '' : $current . ' ';
                if ($fits($lead . $rest)) {
                    $current = $lead . $rest;
                    break;
                }
                $head = null;
                foreach ($anywhere ? [false, true] : [false] as $any) {
                    foreach (self::breaks($rest, $any) as $at => $hyphen) {
                        $part = mb_substr($rest, 0, $at) . ($hyphen ? '-' : '');
                        if ($fits($lead . $part)) {
                            $head = [$at, $part];
                        }
                    }
                    if ($head !== null) {
                        break;
                    }
                }
                if ($head === null && $current !== '') {
                    // Nothing of it fits behind what stands here: it starts a line of its own.
                    $lines[] = $current;
                    $current = '';
                    continue;
                }
                if ($head === null) {
                    $current = $rest;
                    break;
                }
                $lines[] = $lead . $head[1];
                $current = '';
                $rest    = mb_substr($rest, $head[0]);
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines === [] ? [''] : $lines;
    }

    /**
     * Where a word may be broken: behind a hyphen or slash it carries (no hyphen added), and in a run of at least
     * {@see self::WORD_LETTERS} letters before the consonant that opens a syllable (a hyphen added) — «sch», «ch», «ck» and
     * «ph» stay whole, a joining «s» stays with the word before it. A part number, with its digits, is never broken there.
     * With $anywhere every place but the outer two letters.
     *
     * @return array<int, bool> place in the word → whether a hyphen is added, ascending
     */
    private static function breaks(string $word, bool $anywhere): array
    {
        $chars  = mb_str_split($word);
        $count  = count($chars);
        $letter = static fn (int $i): bool => isset($chars[$i]) && preg_match('/^\p{L}$/u', $chars[$i]) === 1;
        $vowel  = static fn (int $i): bool => isset($chars[$i]) && str_contains(self::VOWELS, $chars[$i]);
        $out    = [];
        if ($anywhere) {
            for ($at = 2; $at <= $count - 2; $at++) {
                $out[$at] = $letter($at - 1) && $letter($at);
            }

            return $out;
        }
        for ($start = 0; $start < $count; $start = $end + 1) {
            for ($end = $start; $letter($end); $end++) {
            }
            if ($end < $count - 2 && $end >= 1 && ($chars[$end] === '-' || $chars[$end] === '/')) {
                $out[$end + 1] = false;
            }
            if ($end - $start < self::WORD_LETTERS) {
                continue;
            }
            for ($i = $start + 1; $i < $end - 1; $i++) {
                if ($vowel($i) || ! $vowel($i + 1)) {
                    continue;
                }
                $at   = $i;
                $pair = mb_strtolower($chars[$i - 1] . $chars[$i]);
                if ($pair === 'ch' || $pair === 'ck' || $pair === 'ph') {
                    $at = $i - 1 - (int) ($pair === 'ch' && $i - 2 >= $start && mb_strtolower($chars[$i - 2]) === 's');
                } elseif (mb_strtolower($chars[$i]) === 's' && preg_match(self::JOINING_S, mb_strtolower(implode('', array_slice($chars, $start, $i - $start)))) === 1) {
                    $at = $i + 1;
                }
                $before = array_slice($chars, $start, $at - $start);
                if ($at - $start >= self::PART_LETTERS && $end - $at >= self::PART_LETTERS && array_filter($before, static fn (string $c): bool => str_contains(self::VOWELS, $c)) !== []) {
                    $out[$at] = true;
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Largest size up to $maxPt at which the text fits one line; below the minimum it is cut with an ellipsis.
     *
     * @return array{0: string, 1: float}
     */
    public static function fit(string $text, float $widthMm, float $maxPt, bool $bold): array
    {
        for ($size = $maxPt; $size >= self::MIN_PT; $size -= 0.5) {
            if (PdfDocument::textWidthMm($text, $size, $bold) <= $widthMm) {
                return [$text, $size];
            }
        }
        $cut = $text;
        while (mb_strlen($cut) > 1 && PdfDocument::textWidthMm($cut . '…', self::MIN_PT, $bold) > $widthMm) {
            $cut = mb_substr($cut, 0, -1);
        }

        return [rtrim($cut) . '…', self::MIN_PT];
    }

    /**
     * The words broken into lines at this size; a word longer than the line stands alone.
     *
     * @return list<string>
     */
    public static function lines(string $text, float $widthMm, float $sizePt, bool $bold): array
    {
        $words   = preg_split('/\s+/u', trim($text)) ?: [$text];
        $lines   = [];
        $current = '';
        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($current !== '' && PdfDocument::textWidthMm($candidate, $sizePt, $bold) > $widthMm) {
                $lines[] = $current;
                $current = $word;
                continue;
            }
            $current = $candidate;
        }
        $lines[] = $current;

        return $lines;
    }

    /** The height of $count lines at this size, from the top of the first to the baseline of the last. */
    public static function heightMm(int $count, float $sizePt): float
    {
        $line = PdfDocument::pointsToMm($sizePt);

        return $line * (1 + ($count - 1) * self::LEADING);
    }
}
