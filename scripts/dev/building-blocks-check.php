<?php declare(strict_types=1);

/**
 * Stefan 21.12. «same look = same building block»: the label module draws no script, select, table or heading of its own.
 *
 * - The print dialog's scripts live in assets/label-dialog.js (G3), enqueued once, not inline.
 * - The printer choice is SelectMarkup::of (G20); which labels each roll allows travels as one list on it, in the workplace's order.
 * - «What can be printed here» is Table::plain (G24); «Print dialog» a settings row, no own <h2> (G24).
 * - In the browser: choosing a label disables the printers whose roll does not allow it and picks the first allowed one in the
 *   workplace's order (its default first), not the first in the alphabet.
 *
 *     php scripts/dev/building-blocks-check.php
 *
 * Reads the source; the browser part needs node with playwright.
 */

$root   = dirname(__DIR__, 2);
$button = (string) file_get_contents($root . '/src/WordPress/LabelButton.php');
$places = (string) file_get_contents($root . '/src/WordPress/Admin/WorkplacesPage.php');
$print  = (string) file_get_contents($root . '/src/WordPress/Admin/PrintersPage.php');
$red    = 0;

function claim(string $what, bool $holds, string $detail = ''): void
{
    global $red;
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $red += $holds ? 0 : 1;
}

claim('no inline <script> in LabelButton', ! str_contains($button, "'<script>"));
claim('the dialog script is enqueued from assets/label-dialog.js', str_contains($button, "Plugin::url('assets/label-dialog.js')"));
claim('the printer choice is SelectMarkup::of', str_contains($button, "SelectMarkup::of('printer',") && ! str_contains($button, '<select name="printer"'));
claim('«What can be printed here» is Table::plain', str_contains($places, 'Table::plain(') && ! str_contains($places, '<table'));
claim('«Print dialog» has no own heading', ! str_contains($print, "'<h2>'"));

$dir = sys_get_temp_dir() . '/taxmod-label-blocks-' . getmypid();
@mkdir($dir);
copy($root . '/assets/label-dialog.js', $dir . '/label-dialog.js');
file_put_contents($dir . '/page.html', '<!doctype html><html><body><form>'
    . '<select name="choice" data-taxmod-label-choice><option value="1">A</option><option value="2" selected>B</option></select>'
    . '<select name="printer" data-taxmod-label-printer data-taxmod-label-allows=\'[[5,"1"],[7,"1"],[3,"2"]]\'>'
    . '<option value="">none</option><option value="7">Alpha</option><option value="3" selected>Brother</option><option value="5">Zebra</option></select>'
    . '</form><script src="label-dialog.js"></script></body></html>');
file_put_contents($dir . '/measure.js', <<<'JS'
const { chromium } = require('playwright');
(async () => {
  const out = { errors: [] };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    page.on('pageerror', e => out.errors.push(String(e)));
    await page.goto('file://' + process.argv[2] + '/page.html');
    const state = () => page.evaluate(() => { const s = document.querySelector('[name=printer]'); return { value: s.value, off: [...s.options].filter(o => o.disabled).map(o => o.value) }; });
    out.start = await state();
    await page.selectOption('[name=choice]', '1');
    out.after = await state();
  } catch (e) {
    out.error = String(e);
  }
  await browser.close();
  console.log(JSON.stringify(out));
})();
JS);
$raw    = (string) shell_exec('cd ' . escapeshellarg($dir) . ' && node measure.js ' . escapeshellarg($dir) . ' 2>&1');
$answer = json_decode($raw, true);
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);

claim('the browser measured', is_array($answer) && ! isset($answer['error']), is_array($answer) ? (string) ($answer['error'] ?? '') : substr($raw, 0, 300));
if (is_array($answer) && ! isset($answer['error'])) {
    claim('the page throws nothing', $answer['errors'] === [], implode(' | ', $answer['errors']));
    claim('on arrival only rolls without label B are off', $answer['start'] === ['value' => '3', 'off' => ['7', '5']], json_encode($answer['start']));
    claim('label A picks the workplace\'s first allowed printer (Zebra), not the alphabet\'s', $answer['after'] === ['value' => '5', 'off' => ['3']], json_encode($answer['after']));
}

echo $red === 0 ? "building-blocks-check: green\n" : "building-blocks-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
