<?php declare(strict_types=1);

/**
 * Stefan 21.12.: the printer's on/off switch is the modeller's switch (ToggleMarkup::input) in a save-at-once form
 * (data-taxmod-autosave="act"), not a hand-made button around the track.
 *
 *     php scripts/dev/printer-switch-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root  = dirname(__DIR__, 2);
$page  = (string) file_get_contents($root . '/src/WordPress/Admin/PrintersPage.php');
$start = strpos($page, 'private static function activeSwitch(');
$body  = $start === false ? '' : substr($page, $start, (int) strpos($page, "\n    }\n", $start) - $start);

$claims = [
    'activeSwitch exists'                        => $body !== '',
    'its form saves at once as an act'           => str_contains($body, 'data-taxmod-autosave="act"'),
    'the switch is ToggleMarkup::input'          => str_contains($body, "ToggleMarkup::input('on', \$on)"),
    'no hand-made button around the track'       => ! str_contains($body, '<button') && ! str_contains($body, 'ToggleMarkup::track'),
    'the act is still named do=active'           => str_contains($body, 'name="do" value="active"'),
    'the handler still reads on=1'               => str_contains($page, "(string) (\$_POST['on'] ?? '') === '1'"),
    'MIN_MODELLER knows autosave "act"'          => version_compare((string) preg_replace('/.*MIN_MODELLER = \'([0-9.]+)\'.*/s', '$1', (string) file_get_contents($root . '/src/WordPress/Plugin.php')), '0.2.438', '>='),
];

$red = 0;
foreach ($claims as $what => $holds) {
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . "\n";
    $red += $holds ? 0 : 1;
}

echo $red === 0 ? "printer-switch-check: green\n" : "printer-switch-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
