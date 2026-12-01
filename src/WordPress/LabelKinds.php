<?php declare(strict_types=1);

namespace TaxmodLabel\WordPress;

/**
 * Which letters make a label code (D-1032): the kinds the modules register through `taxmod_label_kinds` (D-1632) — the
 * stock registers place, box, material, copy and lot. The filter is named as text, so the module needs no class of another.
 *
 * @see wp-taxonomy-modeler docs/pakete/etikettenarten/umzug.md
 */
final class LabelKinds
{
    public const FILTER = 'taxmod_label_kinds';

    /** A code as a label carries it: a registered letter, a dash, the id. */
    public static function isCode(string $code): bool
    {
        return preg_match('/^([A-Z])-\d+$/', $code, $match) === 1 && self::has($match[1]);
    }

    public static function has(string $letter): bool
    {
        $kinds = apply_filters(self::FILTER, []);

        return is_array($kinds) && preg_match('/^[A-Z]$/', $letter) === 1 && is_string($kinds[$letter] ?? null);
    }
}
