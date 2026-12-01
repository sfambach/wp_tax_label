<?php declare(strict_types=1);

namespace TaxmodLabel\Core;

/**
 * A workplace (D-1502): a shared record naming the printers one has there, the one a dialog starts with, and (D-1613) its places
 * in the stock, each with the function it serves there. A person chooses theirs; the print dialog offers only its printers.
 *
 * ```mermaid
 * flowchart LR
 *   A["Arbeitsplatz"] -->|"Plätze 0..*"| R["Platz · Funktion"]
 *   R -->|"Funktion leer"| F["erste Funktion des Platzes (Lager)"]
 * ```
 *
 * @see wp-taxonomy-modeler docs/pakete/arbeitsplatz/konzept.md
 */
final class Workplace
{
    /**
     * @param list<int>                                 $printers
     * @param list<array{place: int, function: int}>    $places   function 0: none chosen, the place's first one holds
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly array $printers,
        public readonly int $defaultPrinter = 0,
        public readonly array $places = [],
    ) {
    }

    /**
     * The workplace `$id` as the model keeps it; null where it is no record of «Arbeitsplätze» (deleted, or never one). Until the
     * data job of D-1613 has run, the one «Lagerort» stands as its only row (D-1611: the way back keeps working).
     */
    public static function from(Structure $s, Table $workplaces, int $id, ?Table $rows = null): ?self
    {
        if ($id <= 0 || ! $workplaces->has($id)) {
            return null;
        }
        $one = static fn (string $field): int => $s->hasField($field) ? (int) $workplaces->first($id, $s->field($field)) : 0;

        return new self(
            $id,
            trim((string) $workplaces->first($id, $s->field('label'))),
            $s->hasField('workplace_printers') ? array_values(array_filter(array_map('intval', $workplaces->all($id, $s->field('workplace_printers'))))) : [],
            $one('workplace_default_printer'),
            self::rows($s, $workplaces, $id, $rows) ?? (($place = $one('workplace_location')) > 0 ? [['place' => $place, 'function' => 0]] : []),
        );
    }

    /**
     * The workplace that holds the row `$row`; null where none does.
     */
    public static function holding(Structure $s, Table $workplaces, int $row): ?int
    {
        if (! $s->hasField('workplace_places')) {
            return null;
        }
        foreach ($workplaces->ids() as $id) {
            if (in_array((string) $row, $workplaces->all($id, $s->field('workplace_places')), true)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * D-1613, his words 01.12. 06:54: «den gleichen Platz mit unterschiedlichen Funktionen» is allowed, «den gleichen Platz mit
     * gleicher Funktion» not. A row without a function counts as the place's first one.
     *
     * @param array<int, int> $firstFunction place → its first function, for rows without their own
     * @return list<int> the places standing twice with the same function
     */
    public function placesTwice(array $firstFunction): array
    {
        $seen  = [];
        $twice = [];
        foreach ($this->places as $row) {
            $function = $row['function'] > 0 ? $row['function'] : ($firstFunction[$row['place']] ?? 0);
            $key      = $row['place'] . ':' . $function;
            if ($row['place'] > 0 && isset($seen[$key])) {
                $twice[$row['place']] = true;
            }
            $seen[$key] = true;
        }

        return array_keys($twice);
    }

    /** @return list<array{place: int, function: int}>|null null where the model has no rows yet (before D-1613's data job) */
    private static function rows(Structure $s, Table $workplaces, int $id, ?Table $rows): ?array
    {
        if ($rows === null || ! $s->hasField('workplace_places') || ! $s->hasField('workplace_place_location')) {
            return null;
        }
        $out = [];
        foreach ($workplaces->all($id, $s->field('workplace_places')) as $row) {
            $place = (int) $rows->first((int) $row, $s->field('workplace_place_location'));
            if ($place > 0) {
                $out[] = ['place' => $place, 'function' => $s->hasField('workplace_place_function') ? (int) $rows->first((int) $row, $s->field('workplace_place_function')) : 0];
            }
        }

        return $out;
    }
}
