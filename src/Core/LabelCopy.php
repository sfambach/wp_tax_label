<?php declare(strict_types=1);

namespace TaxmodLabel\Core;

/**
 * Matrix 1.0 no. 10: a label copied without the editor — what the editor saves when a copy opened from the row's «Copy» is
 * saved unchanged: the same category, layout, size and rolls under the new name, no record of its own yet.
 */
final class LabelCopy
{
    /**
     * The save input of the copy, as the editor sends it: a size only where the original has one, the key as the editor
     * fills an empty one («62x29»).
     *
     * @param array<string, mixed> $label a label as the abilities answer it, with its layout
     * @return array<string, mixed>
     */
    public static function input(array $label, string $name): array
    {
        $width  = (int) ($label['width'] ?? 0);
        $height = (int) ($label['height'] ?? 0);
        $key    = trim((string) ($label['key'] ?? ''));
        $input  = [
            'category' => (int) ($label['node'] ?? 0),
            'name'     => $name,
            'key'      => $key === '' && $width > 0 && $height > 0 ? $width . 'x' . $height : $key,
            'layout'   => (string) ($label['layout'] ?? ''),
            'rolls'    => array_values(array_map('intval', (array) ($label['rolls'] ?? []))),
        ];

        foreach (['width' => $width, 'height' => $height, 'roll' => (int) ($label['roll'] ?? 0), 'copies' => (int) ($label['copies'] ?? 0)] as $field => $value) {
            if ($value > 0) {
                $input[$field] = $value;
            }
        }

        return $input;
    }
}
