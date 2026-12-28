<?php declare(strict_types=1);

namespace TaxmodLabel\Core\Drawing;

use TaxmodLabel\Core\Code\Bars;
use TaxmodLabel\Core\Code\Code128;
use TaxmodLabel\Core\Code\Code39;
use TaxmodLabel\Core\Code\DataMatrix;
use TaxmodLabel\Core\Code\Ean13;
// The QR code and the matrix shape live in the Modeller since #1015 (one encoder for labels and the record head).
use Taxmod\Core\Code\Matrix;
use Taxmod\Core\Code\QrCode;
use TaxmodLabel\Core\LabelElement;
use TaxmodLabel\Core\LabelLayout;
use TaxmodLabel\Core\Pdf\PdfDocument;
use TaxmodLabel\Core\Problem;

/**
 * Draws the elements of a layout, filled with one record's values, onto a canvas — and says what it could not draw well.
 *
 * ```mermaid
 * flowchart TB
 *   E["element"] --> T{"type"}
 *   T -- text --> F["TextFitter: shrink / grow"]
 *   T -- "qr · datamatrix" --> M["Matrix → modules at whole dots"]
 *   T -- "code128 · ean13 · code39" --> B["Bars → bars at whole dots, text below"]
 *   T -- image --> P["Picture, aspect kept"]
 *   T -- "line · rect" --> R["rectangles"]
 *   F & M & B & P & R --> C["Canvas (PDF or SVG)"]
 * ```
 *
 * @see docs/konzept.md §4, §5
 */
final class LabelDrawing
{
    /** Bars lower than this are hard to hit with a hand scanner (assumed, docs/konzept.md §10). */
    public const MIN_BAR_HEIGHT_MM = 4.0;

    /**
     * @param array<string, string> $values  field ⇒ text
     * @param array<int, Picture>   $pictures media id ⇒ picture
     * @return list<Problem>
     */
    public static function draw(Canvas $canvas, LabelLayout $layout, array $values, float $widthMm, float $heightMm, Resolution $resolution, array $pictures = []): array
    {
        $problems = [];
        foreach ($layout->elements as $i => $element) {
            $number = $i + 1;
            $found  = match (true) {
                $element->type === LabelElement::LINE => self::line($canvas, $element),
                $element->type === LabelElement::RECT => self::frame($canvas, $element),
                $element->type === LabelElement::IMAGE => self::picture($canvas, $element, $pictures, $number),
                $element->isText() => self::text($canvas, $element, $element->valueFrom($values), $widthMm, $heightMm, $number),
                $element->caption !== '' => self::captioned($canvas, $element, $element->valueFrom($values), $resolution, $number),
                default => self::code($canvas, $element, $element->valueFrom($values), $resolution, $number),
            };
            $problems = [...$problems, ...$found];
        }

        return $problems;
    }

    /** @return list<Problem> */
    private static function line(Canvas $canvas, LabelElement $e): array
    {
        $canvas->rectangles([[$e->xMm, $e->yMm, $e->widthMm, $e->heightMm]]);

        return [];
    }

    /** @return list<Problem> */
    private static function frame(Canvas $canvas, LabelElement $e): array
    {
        $s = min($e->strokeMm, $e->widthMm / 2, $e->heightMm / 2);
        $canvas->rectangles([
            [$e->xMm, $e->yMm, $e->widthMm, $s],
            [$e->xMm, $e->yMm + $e->heightMm - $s, $e->widthMm, $s],
            [$e->xMm, $e->yMm + $s, $s, $e->heightMm - 2 * $s],
            [$e->xMm + $e->widthMm - $s, $e->yMm + $s, $s, $e->heightMm - 2 * $s],
        ]);

        return [];
    }

    /**
     * @param array<int, Picture> $pictures
     * @return list<Problem>
     */
    private static function picture(Canvas $canvas, LabelElement $e, array $pictures, int $number): array
    {
        $picture = $pictures[$e->media] ?? null;
        if ($picture === null) {
            return [new Problem(Problem::NO_PICTURE, $number, ['media' => $e->media])];
        }
        $scale = min($e->widthMm / $picture->widthPx, $e->heightMm / $picture->heightPx);
        $w     = $picture->widthPx * $scale;
        $h     = $picture->heightPx * $scale;
        $canvas->picture($e->xMm + ($e->widthMm - $w) / 2, $e->yMm + ($e->heightMm - $h) / 2, $w, $h, $picture);

        return [];
    }

    /** @return list<Problem> */
    private static function text(Canvas $canvas, LabelElement $box, string $text, float $labelW, float $labelH, int $number): array
    {
        if ($text === '') {
            return [];
        }
        $problems = [];
        // D-1687: a turned text is laid out in its box as the text sees it, then each line is put back onto the label.
        $across   = $box->turn === 90 || $box->turn === 270;
        $width    = $across ? $box->heightMm : $box->widthMm;
        $height   = $across ? $box->widthMm : $box->heightMm;

        if ($box->fit === LabelElement::FIT_DOWN) {
            $size   = $box->maxPt;
            $lines  = TextFitter::lines($text, $width, $size, $box->bold);
            $height = max($height, TextFitter::heightMm(count($lines), $size) + PdfDocument::pointsToMm($size) * 0.25);
        } elseif ($box->fit === LabelElement::FIT_RIGHT) {
            $size  = $box->maxPt;
            $lines = [$text];
            $width = max($width, PdfDocument::textWidthMm($text, $size, $box->bold));
        } else {
            // Two lines at the smallest size may still be higher than the box: then one line less, down to the one cut line.
            $allowed = $box->lines;
            do {
                $maxPt = $box->maxPt;
                do {
                    [$lines, $size] = $allowed > 1 ? TextFitter::wrap($text, $width, $maxPt, $box->bold, $allowed) : (static function () use ($text, $width, $maxPt, $box): array {
                        [$line, $size] = TextFitter::fit($text, $width, $maxPt, $box->bold);

                        return [[$line], $size];
                    })();
                    $maxPt = $size - 0.5;
                } while (TextFitter::heightMm(count($lines), $size) > $height && $maxPt >= TextFitter::MIN_PT);
            } while (TextFitter::heightMm(count($lines), $size) > $height && --$allowed >= 1);
            if (str_ends_with(end($lines) ?: '', '…') && ! str_ends_with($text, '…')) {
                $problems[] = Problem::warning(Problem::CUT, $number);
            }
        }

        if ($box->xMm + ($across ? $height : $width) > $labelW + 0.01 || $box->yMm + ($across ? $width : $height) > $labelH + 0.01) {
            $problems[] = new Problem(Problem::GREW_OUTSIDE, $number);
        }

        $lineMm = PdfDocument::pointsToMm($size);
        $first  = $box->atBottom ? $height - (count($lines) - 1) * $lineMm * TextFitter::LEADING : $lineMm;
        foreach ($lines as $i => $line) {
            $room = max(0.0, $width - PdfDocument::textWidthMm($line, $size, $box->bold));
            $u    = $box->flushRight ? $room : ($box->centred ? $room / 2 : 0.0);
            $v    = $first + $i * $lineMm * TextFitter::LEADING;
            [$x, $y] = match ($box->turn) {
                90      => [$box->xMm + $box->widthMm - $v, $box->yMm + $u],
                180     => [$box->xMm + $box->widthMm - $u, $box->yMm + $box->heightMm - $v],
                270     => [$box->xMm + $v, $box->yMm + $box->heightMm - $u],
                default => [$box->xMm + $u, $box->yMm + $v],
            };
            $canvas->text($x, $y, $line, $size, $box->bold, $box->turn);
        }

        return $problems;
    }

    /**
     * D-1686: the code's value on one side of its box, the code in what is left. A matrix code stays square, centred across
     * the box, and its caption stands just off the printed symbol — inside the quiet zone the code keeps around itself, as a
     * text set by hand beside it would.
     *
     * @return list<Problem>
     */
    private static function captioned(Canvas $canvas, LabelElement $e, string $value, Resolution $resolution, int $number): array
    {
        if ($value === '') {
            return [];
        }
        $gap    = 0.8;
        $across = in_array($e->caption, ['left', 'right'], true);
        [$line, $size] = TextFitter::fit($value, $across ? $e->widthMm / 2 : $e->widthMm, $e->maxPt, $e->bold);
        $sizeMm = PdfDocument::pointsToMm($size);
        $textW  = PdfDocument::textWidthMm($line, $size, $e->bold);
        // The share of a matrix code's side that is quiet zone; a bar code's caption sits right at its bars.
        $quiet  = 0.0;
        try {
            $symbol = match ($e->type) {
                LabelElement::QR         => QrCode::encode($value),
                LabelElement::DATAMATRIX => DataMatrix::candidates($value, $e->anyShape)[0],
                default                  => null,
            };
            $quiet = $symbol === null ? 0.0 : $symbol->quietModules() / ($symbol->width() + 2 * $symbol->quietModules());
        } catch (\InvalidArgumentException) {
            return self::code($canvas, $e, $value, $resolution, $number);
        }
        $square = $symbol !== null;

        if ($across) {
            $room  = $e->widthMm - $textW - $gap;
            $side  = $square ? min($room / (1 - 2 * $quiet), $e->heightMm) : $room;
            $codeH = $square ? $side : $e->heightMm;
            $inset = $side * $quiet;
            $start = $e->xMm + ($e->widthMm - ($side - 2 * $inset + $gap + $textW)) / 2;
            $codeX = $e->caption === 'right' ? $start - $inset : $start + $textW + $gap - $inset;
            $textX = $e->caption === 'right' ? $start + $side - 2 * $inset + $gap : $start;
            $code  = $e->inBox($codeX, $e->yMm + ($e->heightMm - $codeH) / 2, $side, $codeH);
            $base  = $e->yMm + $e->heightMm / 2 + $sizeMm * 0.35;
        } else {
            $room  = $e->heightMm - $sizeMm - $gap;
            $side  = $square ? min($e->widthMm, $room / (1 - $quiet)) : $e->widthMm;
            $codeH = $square ? $side : $room;
            $inset = $square ? $side * $quiet : 0.0;
            $codeY = $e->caption === 'top' ? $e->yMm + $e->heightMm - $codeH : $e->yMm;
            $code  = $e->inBox($e->xMm + ($e->widthMm - $side) / 2, $codeY, $side, $codeH);
            $textX = $e->xMm + ($e->widthMm - $textW) / 2;
            $base  = $e->caption === 'top' ? $codeY + $inset - $gap - $sizeMm * 0.2 : $codeY + $codeH - $inset + $gap + $sizeMm * 0.75;
        }
        $problems = self::code($canvas, $code, $value, $resolution, $number);
        if (! Problem::hasError($problems)) {
            $canvas->text($textX, $base, $line, $size, $e->bold);
        }

        return $problems;
    }

    /** @return list<Problem> */
    private static function code(Canvas $canvas, LabelElement $e, string $value, Resolution $resolution, int $number): array
    {
        if ($value === '') {
            return [];
        }
        try {
            return match ($e->type) {
                LabelElement::QR         => self::matrix($canvas, $e, [QrCode::encode($value)], $resolution, $number),
                LabelElement::DATAMATRIX => self::matrix($canvas, $e, DataMatrix::candidates($value, $e->anyShape), $resolution, $number),
                LabelElement::CODE128    => self::bars($canvas, $e, Code128::encode($value), $resolution, $number),
                LabelElement::EAN13      => self::bars($canvas, $e, Ean13::encode($value), $resolution, $number),
                default                  => self::bars($canvas, $e, Code39::encode($value), $resolution, $number),
            };
        } catch (\InvalidArgumentException $ex) {
            return [new Problem(Problem::BAD_VALUE, $number, ['type' => $e->type, 'value' => $value, 'message' => $ex->getMessage()])];
        }
    }

    /**
     * The symbol of the candidates whose modules come out largest in the box, drawn at whole dots.
     *
     * @param list<Matrix> $candidates
     * @return list<Problem>
     */
    private static function matrix(Canvas $canvas, LabelElement $e, array $candidates, Resolution $resolution, int $number): array
    {
        $best   = null;
        $module = 0.0;
        foreach ($candidates as $candidate) {
            $q      = $candidate->quietModules();
            $wanted = min($e->widthMm / ($candidate->width() + 2 * $q), $e->heightMm / ($candidate->height() + 2 * $q));
            $snapped = $resolution->module($wanted, Resolution::MATRIX_MIN_DOTS, Resolution::MATRIX_MIN_MM);
            if ($best === null || $snapped > $module) {
                [$best, $module] = [$candidate, $snapped];
            }
        }
        $warnings = [];
        if ($module <= 0.0) {
            $q   = $best->quietModules();
            $min = $resolution->minimumMm(Resolution::MATRIX_MIN_DOTS, Resolution::MATRIX_MIN_MM);
            // D-1443: under the recommended size it is drawn anyway, at the whole dots that fit — a warning, not a refusal.
            $module = $resolution->module(min($e->widthMm / ($best->width() + 2 * $q), $e->heightMm / ($best->height() + 2 * $q)), 1, 0.0);
            $tooSmall = ['needMm' => round(max($best->width(), $best->height()) * $min + 2 * $q * $min, 1), 'dpi' => $resolution->dpi];
            if ($module <= 0.0) {
                return [new Problem(Problem::TOO_SMALL, $number, $tooSmall)];
            }
            $warnings[] = Problem::warning(Problem::TOO_SMALL, $number, $tooSmall);
        }

        $left       = $resolution->snap($e->xMm + $best->quietModules() * $module);
        $top        = $resolution->snap($e->yMm + $best->quietModules() * $module);
        $inset      = $resolution->insetMm();
        $rectangles = [];
        for ($y = 0; $y < $best->height(); $y++) {
            $run = 0;
            for ($x = 0; $x <= $best->width(); $x++) {
                if ($x < $best->width() && $best->isDark($x, $y)) {
                    $run++;
                    continue;
                }
                if ($run > 0) {
                    $rectangles[] = [$left + ($x - $run) * $module + $inset, $top + $y * $module + $inset, $run * $module - 2 * $inset, $module - 2 * $inset];
                }
                $run = 0;
            }
        }
        $canvas->rectangles($rectangles);

        return $warnings;
    }

    /** @return list<Problem> */
    private static function bars(Canvas $canvas, LabelElement $e, Bars $code, Resolution $resolution, int $number): array
    {
        $widths = $code->widths();
        $total  = array_sum($widths) + 2 * $code->quietModules();
        $module = $resolution->module($e->widthMm / $total, Resolution::BAR_MIN_DOTS, Resolution::BAR_MIN_MM);
        $warnings = [];
        if ($module <= 0.0) {
            // D-1443: as for the matrix codes — drawn at the whole dots that fit, with a warning.
            $tooSmall = ['needMm' => round($total * $resolution->minimumMm(Resolution::BAR_MIN_DOTS, Resolution::BAR_MIN_MM), 1), 'dpi' => $resolution->dpi];
            $module   = $resolution->module($e->widthMm / $total, 1, 0.0);
            if ($module <= 0.0) {
                return [new Problem(Problem::TOO_SMALL, $number, $tooSmall)];
            }
            $warnings[] = Problem::warning(Problem::TOO_SMALL, $number, $tooSmall);
        }

        $textMm   = $e->human ? max(3.0, min($e->heightMm * 0.3, 4.0)) : 0.0;
        $barsMm   = $e->heightMm - $textMm;
        $problems = [...$warnings, ...($barsMm < self::MIN_BAR_HEIGHT_MM ? [Problem::warning(Problem::TOO_FLAT, $number, ['minMm' => self::MIN_BAR_HEIGHT_MM])] : [])];
        $left     = $resolution->snap($e->xMm + ($e->widthMm - ($total * $module)) / 2 + $code->quietModules() * $module);

        $rectangles = [];
        $x          = $left;
        $inset      = $resolution->insetMm();
        foreach ($widths as $i => $w) {
            if ($i % 2 === 0) {
                $rectangles[] = [$x + $inset, $e->yMm, $w * $module - 2 * $inset, $barsMm];
            }
            $x += $w * $module;
        }
        $canvas->rectangles($rectangles);

        if ($e->human) {
            $pt = max(TextFitter::MIN_PT, $textMm / PdfDocument::pointsToMm(1.0) * 0.85);
            [$line, $pt] = TextFitter::fit($code->humanText(), $e->widthMm, $pt, false);
            $canvas->text($e->xMm + ($e->widthMm - PdfDocument::textWidthMm($line, $pt)) / 2, $e->yMm + $e->heightMm - $textMm * 0.15, $line, $pt);
        }

        return $problems;
    }
}
