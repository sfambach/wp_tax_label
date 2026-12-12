<?php declare(strict_types=1);

namespace TaxmodLabel\Core;

use Taxmod\Core\Renderer\DecimalText;

/**
 * Nacht-Review 12.12., Nr. 28 (R11): how many copies a person typed in the print dialog. Read like every typed number (D-1501:
 * spaces fall away, «2,0» is 2); what is no whole number from 1 on is no answer — never a guessed 1.
 */
final class Copies
{
    public static function typed(string $text): ?int
    {
        $number = DecimalText::typed($text);

        if ($number === null) {
            return null;
        }

        $value = (float) $number;

        return $value >= 1 && $value <= PHP_INT_MAX && floor($value) === $value ? (int) $value : null;
    }
}
