<?php declare(strict_types=1);

/**
 * Stefan 22.12.: «2. Position manuell drucken … geht nur nach Refresh der Seite». The print dialog sends «Drucken» in the
 * background; the modeller's live.js puts the form's one-time mark (D-1434) into it, and the server takes that mark with the
 * first print. A second print from the same page carried the used mark: the server answered with the first one's page, no job,
 * no message — until the page was loaded again.
 *
 * In a real browser against the test system: two print dialogs on one page, printed one after the other without reloading —
 * the first, the first again, then the second — each must queue its own job, and the preview must still be drawn after a print.
 * Nothing is printed: for the run the print service is a stand-in no agent knows (its jobs are cancelled, the settings put back).
 *
 *     php scripts/dev/print-twice-check.php [path/to/wordpress]     (WP_URL: the test system's address, default http://127.0.0.1:8080)
 *
 * Needs node with playwright and the test system answering at WP_URL (as the boundary run has it); without them nothing is checked (exit 3).
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

use Taxmod\WordPress\Printing\LabelKinds;
use Taxmod\WordPress\Printing\PrintJobs;
use Taxmod\WordPress\Printing\PrintService;
use TaxmodLabel\WordPress\LabelButton;

$url = rtrim((string) (getenv('WP_URL') ?: 'http://127.0.0.1:8080'), '/');
$up  = @file_get_contents($url . '/wp-login.php');

if ($up === false) {
    echo "  --   the test system does not answer at {$url}: nothing checked\n";
    exit(3);
}

$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

// A session of its own for user 1: the nonces drawn here hold for the browser that carries its cookies.
$expires = time() + HOUR_IN_SECONDS;
$token   = WP_Session_Tokens::get_instance(1)->create($expires);
$auth    = wp_generate_auth_cookie(1, $expires, 'auth', $token);
$logged  = wp_generate_auth_cookie(1, $expires, 'logged_in', $token);
$_COOKIE[LOGGED_IN_COOKIE] = $logged;
wp_set_current_user(1);

// The print service for the run only: a stand-in no agent knows, so whatever is queued is never printed.
$before = get_option(PrintService::OPTION, null);
update_option(PrintService::OPTION, [], false);
PrintService::addService('print-twice-check');
$jobs  = new PrintJobs();
$first = (int) (($jobs->latest(1)[0]['id'] ?? 0));

// The lot's letter comes from the stock module; without it active the check names it itself.
add_filter(LabelKinds::FILTER, static fn (array $kinds): array => $kinds + ['P' => 'Posten'], 99);
$forms = LabelButton::render('P', 900001, 'Prüfstück eins', 'zweimal drucken') . LabelButton::render('P', 900002, 'Prüfstück zwei');
$cfg   = (string) wp_scripts()->get_data('taxmod-label-dialog', 'data');
$live  = plugins_url('assets/live.js', WP_PLUGIN_DIR . '/wp-taxonomy-modeler/wp-taxonomy-modeler.php');
// The modeller's styles the dialog asked for (they open and close it); the browser loads them from the test system.
$styles = '';
foreach (wp_styles()->queue as $handle) {
    $src = (string) (wp_styles()->registered[$handle]->src ?? '');
    $styles .= $src === '' ? '' : '<link rel="stylesheet" href="' . esc_url($src) . '">';
}
$page  = '<!doctype html><html><head><meta charset="utf-8"><title>print twice</title>' . $styles . '</head><body class="wp-admin"><div id="wpbody-content"><div class="wrap">'
    . $forms . '</div></div><script>' . $cfg . '</script><script src="' . esc_url($live) . '"></script><script src="' . esc_url(\TaxmodLabel\WordPress\Plugin::url('assets/label-dialog.js')) . '"></script></body></html>';

$dir = sys_get_temp_dir() . '/taxmod-print-twice-' . getmypid();
@mkdir($dir);
file_put_contents($dir . '/page.html', $page);
file_put_contents($dir . '/run.js', <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
const [dir, base, auth, authName, logged, loggedName] = process.argv.slice(2);
(async () => {
  const out = { errors: [], prints: [], previews: [], left: false };
  const browser = await chromium.launch();
  try {
    const context = await browser.newContext();
    const host = new URL(base).hostname;
    await context.addCookies([
      { name: authName, value: auth, domain: host, path: '/wp-admin' },
      { name: authName, value: auth, domain: host, path: '/wp-content/plugins' },
      { name: loggedName, value: logged, domain: host, path: '/' },
    ]);
    const page = await context.newPage();
    page.on('pageerror', e => out.errors.push(String(e)));
    page.on('framenavigated', f => { if (f === page.mainFrame() && !f.url().endsWith('/print-twice.html')) { out.left = f.url(); } });
    page.on('response', async r => {
      const body = r.request().postData() || '';
      if (r.request().method() !== 'POST' || !/name="how"\r\n\r\nservice/.test(body)) { return; }
      let text = '';
      try { text = await r.text(); } catch (e) { text = 'redirect ' + r.status(); }
      out.prints.push(text.slice(0, 200));
    });
    await page.route(base + '/print-twice.html', route => route.fulfill({ contentType: 'text/html', body: fs.readFileSync(dir + '/page.html') }));
    await page.goto(base + '/print-twice.html');
    const forms = page.locator('form:has(input[name=action][value=taxmod_label_queue])');
    out.forms = await forms.count();
    for (const i of [0, 0, 1]) {
      const form = forms.nth(i);
      await form.locator('label.taxmod-dialog-open').click();
      await page.waitForTimeout(1500);
      out.previews.push(await form.locator('[data-taxmod-label-preview-note]').textContent());
      const asked = out.prints.length;
      await form.locator('button[name=how][value=service]').click();
      for (let n = 0; n < 40 && out.prints.length === asked; n++) { await page.waitForTimeout(100); }
      await page.waitForTimeout(300);
    }
  } catch (e) {
    out.fatal = String(e);
  }
  await browser.close();
  console.log(JSON.stringify(out));
})();
JS);

$out = shell_exec('cd ' . escapeshellarg($dir) . ' && NODE_PATH=' . escapeshellarg((string) getenv('NODE_PATH')) . ' node run.js ' . implode(' ', array_map('escapeshellarg', [$dir, $url, $auth, AUTH_COOKIE, $logged, LOGGED_IN_COOKIE])) . ' 2>&1');
$got = is_string($out) ? json_decode(trim((string) strrchr("\n" . trim($out), "\n")), true) : null;

// Put everything back: the stand-in's jobs cancelled, the print service as it was, the session gone.
$made = array_values(array_filter(array_map(static fn (array $j): int => (int) $j['id'], $jobs->latest(20)), static fn (int $id): bool => $id > $first));
$made === [] || $jobs->cancel($made);
$before === null ? delete_option(PrintService::OPTION) : update_option(PrintService::OPTION, $before, false);
WP_Session_Tokens::get_instance(1)->destroy($token);
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);

if (! is_array($got) || (isset($got['fatal']) && str_contains((string) $got['fatal'], 'Executable doesn'))) {
    echo '  --   no headless browser here: nothing checked', is_array($got) ? ' (' . $got['fatal'] . ')' : ' (' . trim((string) $out) . ')', "\n";
    exit(3);
}

$prints = $got['prints'] ?? [];
$queued = array_map(static fn (string $answer): bool => (json_decode($answer, true)['success'] ?? false) === true && (int) (json_decode($answer, true)['data']['job'] ?? 0) > 0, $prints);
$check(! isset($got['fatal']), 'the browser ran through', (string) ($got['fatal'] ?? ''));
$check($got['errors'] === [], 'the page runs without a script error', implode('; ', $got['errors']));
$check(($got['forms'] ?? 0) === 2, 'two print dialogs on the page');
$check(count($prints) === 3, 'three prints sent, one after the other, without reloading', json_encode($prints));
$check(($queued[0] ?? false) === true, 'the first print queues a job', (string) ($prints[0] ?? ''));
$check(($queued[1] ?? false) === true, 'the same dialog printed again queues a job of its own (the used mark is not sent again)', (string) ($prints[1] ?? ''));
$check(($queued[2] ?? false) === true, 'the second dialog prints after the first, without reloading', (string) ($prints[2] ?? ''));
$check(count($made) === 3, 'three jobs queued (cancelled again, nothing printed)', (string) count($made));
$check(($got['left'] ?? false) === false, 'the page stays — no print went the usual way to another page', (string) ($got['left'] ?? ''));
$noPreview = __('The preview cannot be drawn.', 'taxmod-label');
$check(! in_array($noPreview, $got['previews'] ?? [], true), 'the preview is drawn each time, also after a print', json_encode($got['previews'] ?? []));

echo $bad === 0 ? "print-twice-check: all green\n" : "print-twice-check: {$bad} FAILED\n";
exit($bad === 0 ? 0 : 1);
