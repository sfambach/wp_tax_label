<?php declare(strict_types=1);

/**
 * A preview drawn with a lazily loaded dialog inside (LabelButton::withPreview) never fails silently (Prüftor 31.12., CD-10): the
 * failure is logged and the dialog says «Preview not available.»; label-dialog.js uses the PDF only while the form holds its fields.
 *
 *     php scripts/dev/preview-inline-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root   = dirname(__DIR__, 2);
$button = (string) file_get_contents($root . '/src/WordPress/LabelButton.php');
$script = (string) file_get_contents($root . '/assets/label-dialog.js');
$start  = strpos($button, 'private static function withPreview(');
$body   = $start === false ? '' : substr($button, $start, (int) strpos($button, 'private static function fieldsOf(', $start) - $start);
$checks = [
    'withPreview exists'                       => $body !== '',
    'a failure is caught and logged'           => preg_match('/catch \(\\\\Throwable \$e\)\s*\{[^}]*error_log\(/s', $body) === 1,
    'no Throwable swallowed without a name'    => ! str_contains($body, 'catch (\Throwable)'),
    'the dialog says the preview is missing'   => str_contains($body, "esc_html__('Preview not available.', 'taxmod-label')"),
    'the script checks the fields drawn from'  => str_contains($script, 'data-taxmod-label-preview-of') && str_contains($script, "want.sort().join( '&' ) !== have.sort().join( '&' )"),
];
$red = array_keys(array_filter($checks, static fn (bool $ok): bool => ! $ok));
foreach ($red as $name) {
    echo "FAIL {$name}\n";
}
echo $red === [] ? "preview-inline-check: green\n" : 'preview-inline-check: ' . count($red) . " red\n";
exit($red === [] ? 0 : 1);
