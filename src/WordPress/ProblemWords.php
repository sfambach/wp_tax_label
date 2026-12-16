<?php declare(strict_types=1);

namespace TaxmodLabel\WordPress;

use TaxmodLabel\Core\LabelError;
use TaxmodLabel\Core\Problem;

/**
 * The words for what the core says is wrong — the core names a problem, the boundary says it in the user's language (AR-2).
 *
 * @see docs/konzept.md §6
 */
final class ProblemWords
{
    public static function of(Problem $problem): string
    {
        $d    = $problem->details;
        $text = match ($problem->code) {
            Problem::JSON         => sprintf(/* translators: %s: parser message */ __('The JSON cannot be read: %s', 'taxmod-label'), (string) ($d['message'] ?? '')),
            Problem::SHAPE        => __('Expected is a list of elements or {"label": …, "elements": […]}.', 'taxmod-label'),
            Problem::UNKNOWN_TYPE => sprintf(/* translators: %s: element type */ __('Unknown type «%s».', 'taxmod-label'), (string) ($d['type'] ?? '')),
            Problem::NEEDS_FIELD  => __('Needs a field or a fixed text.', 'taxmod-label'),
            Problem::NEEDS_MEDIA  => __('Needs an image from the media library.', 'taxmod-label'),
            Problem::BAD_TURN     => __('Only texts can be rotated: 0, 90, 180 or 270 degrees.', 'taxmod-label'),
            Problem::BAD_CAPTION  => __('Only codes have a caption: bottom, top, left or right.', 'taxmod-label'),
            Problem::NEEDS_BOX    => __('Needs position and size (x, y ≥ 0; width, height > 0).', 'taxmod-label'),
            Problem::OUTSIDE      => sprintf(/* translators: 1: width, 2: height in mm */ __('Sticks out over the label (%1$s × %2$s mm).', 'taxmod-label'), (string) ($d['w'] ?? ''), (string) ($d['h'] ?? '')),
            Problem::GREW_OUTSIDE => __('The text grows beyond the label.', 'taxmod-label'),
            // D-1443: a warning when it is still drawn, a refusal only where not even one dot per module fits.
            Problem::TOO_SMALL    => $problem->error
                ? sprintf(/* translators: 1: mm, 2: dpi */ __('Too small to scan: needs at least %1$s mm at %2$s dpi.', 'taxmod-label'), (string) ($d['needMm'] ?? ''), (string) ($d['dpi'] ?? ''))
                : sprintf(/* translators: 1: mm, 2: dpi */ __('Smaller than recommended (%1$s mm at %2$s dpi), check readability.', 'taxmod-label'), (string) ($d['needMm'] ?? ''), (string) ($d['dpi'] ?? '')),
            Problem::TOO_FLAT     => sprintf(/* translators: %s: mm */ __('The bars are lower than %s mm; a hand scanner hits them badly.', 'taxmod-label'), (string) ($d['minMm'] ?? '')),
            Problem::BAD_VALUE    => sprintf(/* translators: 1: value, 2: what the code takes */ __('«%1$s» does not fit into this code: %2$s', 'taxmod-label'), (string) ($d['value'] ?? ''), self::codeRule((string) ($d['type'] ?? ''))),
            Problem::NO_PICTURE   => sprintf(/* translators: %s: media id */ __('Image %s is missing from the media library or is not a JPEG/PNG.', 'taxmod-label'), (string) ($d['media'] ?? '')),
            Problem::BAD_SIZE     => __('The label needs width and height between 1 and 500 mm.', 'taxmod-label'),
            Problem::CUT          => __('The text does not quite fit and is shortened.', 'taxmod-label'),
            default               => $problem->code,
        };

        return $problem->element > 0 ? sprintf(/* translators: 1: element number, 2: problem */ __('Element %1$d: %2$s', 'taxmod-label'), $problem->element, $text) : $text;
    }

    /**
     * @param list<Problem> $problems
     * @return list<array{element: int, error: bool, text: string}>
     */
    public static function list(array $problems): array
    {
        return array_map(static fn (Problem $p): array => ['element' => $p->element, 'error' => $p->error, 'text' => self::of($p)], $problems);
    }

    public static function ofError(LabelError $error): string
    {
        return match ($error->reason) {
            'not_configured' => sprintf(/* translators: %s: structure key */ __('The label model is not installed yet: %s is missing.', 'taxmod-label'), $error->detail),
            'not_a_label'    => sprintf(/* translators: %s: id */ __('No label: %s.', 'taxmod-label'), $error->detail),
            'not_a_size'     => sprintf(/* translators: %s: given */ __('No size in whole millimetres above 0: %s.', 'taxmod-label'), $error->detail),
            'without_name'   => __('A label needs a name.', 'taxmod-label'),
            'in_use'         => sprintf(/* translators: %s: names */ __('Still used by: %s.', 'taxmod-label'), $error->detail),
            'not_a_roll'     => sprintf(/* translators: %s: id */ __('No roll: %s.', 'taxmod-label'), $error->detail),
            'not_a_medium'   => sprintf(/* translators: %s: printer */ __('%s cannot take this print medium; it is not in its «Print media».', 'taxmod-label'), $error->detail),
            'not_postage'    => sprintf(/* translators: %s: why */ __('This stamp is not saved: %s.', 'taxmod-label'), $error->detail),
            'not_postage_picture'  => sprintf(/* translators: %s: why */ __('This label is not printed: %s.', 'taxmod-label'), $error->detail),
            'no_workplace_printer' => __('No default printer at the workplace: printing goes through the browser.', 'taxmod-label'),
            'not_a_printer'  => sprintf(/* translators: %s: id */ __('No printer: %s.', 'taxmod-label'), $error->detail),
            default          => $error->getMessage(),
        };
    }

    private static function codeRule(string $type): string
    {
        return match ($type) {
            'ean13'  => __('EAN-13 needs 12 or 13 digits with a matching check digit.', 'taxmod-label'),
            'code39' => __('Code 39 takes 0–9, A–Z (capitals), space and - . $ / + %.', 'taxmod-label'),
            'code128' => __('Code 128 takes printable ASCII characters (no umlauts).', 'taxmod-label'),
            default  => __('The text is too long for this code.', 'taxmod-label'),
        };
    }
}
