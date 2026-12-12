<?php declare(strict_types=1);

namespace TaxmodLabel\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Draw\SelectMarkup;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Draw\ToggleMarkup;
use TaxmodLabel\Core\LabelContent;
use TaxmodLabel\Core\LabelFormat;
use TaxmodLabel\Core\LabelPrinter;
use TaxmodLabel\Core\PrinterMedia;
use TaxmodLabel\WordPress\LabelButton;
use TaxmodLabel\WordPress\LabelRender;
use TaxmodLabel\WordPress\LabelService;

/**
 * Einstellungen › Druck › Drucker (D-1192, moved by D-1292): the printers with their roll and the labels it allows, «Rolle
 * wechseln» in the shared dialog, each printer and roll opened in the modeller's record editor.
 *
 * @see docs/konzept.md §7
 */
final class PrintersPage
{
    public const SLUG = 'taxmod-label-printers';

    /** Stefan 2026-11-18: «sependir doch mal den eitiktten einen eigenen menüpunkt Druckmedium» — the rolls, out of the printers page. */
    public const MEDIA_SLUG = 'taxmod-label-media';

    /** Stefan 2026-11-18: «die einstellung unten Druckdialog würde ich dann in einen menüpunkt druck allgemein packen». */
    public const GENERAL_SLUG = 'taxmod-label-print-general';

    public const ACTION = 'taxmod_label_printers';

    public static function boot(): void
    {
        add_action('admin_post_' . self::ACTION, self::handle(...));
    }

    public static function url(array $args = []): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => self::SLUG] + $args, admin_url('admin.php'));
    }

    public static function mediaUrl(array $args = []): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => self::MEDIA_SLUG] + $args, admin_url('admin.php'));
    }

    public static function generalUrl(array $args = []): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => self::GENERAL_SLUG] + $args, admin_url('admin.php'));
    }

    /** admin-post «Rolle wechseln»: capability → nonce → validate → act (D-1254). */
    public static function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('Keine Berechtigung.', 'taxmod-label'), self::url());
        }
        ListPage::nonce(self::ACTION);
        $doing = sanitize_text_field(wp_unslash((string) ($_POST['do'] ?? 'roll')));
        // D-1439: the test print of the fixed formats and the dialog's preview switch moved here from the modeller.
        if ($doing === 'preview') {
            $shown = (string) ($_POST[LabelButton::PREVIEW_OPTION] ?? '0') === '1';
            ListPage::act(static function () use ($shown): string {
                update_option(LabelButton::PREVIEW_OPTION, $shown ? '1' : '0', false);

                return self::generalUrl(['vorschau' => 1]);
            }, self::generalUrl());
        }
        if (str_starts_with($doing, 'test:')) {
            $key = sanitize_key(substr($doing, 5));
            ListPage::act(static function () use ($key): string {
                $formats = LabelFormat::shipped();
                if (! isset($formats[$key])) {
                    throw new \RuntimeException(__('Unbekanntes Format.', 'taxmod-label'));
                }
                $jobs = LabelRender::run([['label' => LabelContent::sample(), 'copies' => 1, 'format' => $formats[$key]]], LabelRender::TO_SERVICE)['jobs'];

                return self::url(['testdruck' => (int) ($jobs[0] ?? 0)]);
            }, self::url());
        }
        $printer = absint($_POST['printer'] ?? 0);
        if ($doing === 'active') {
            $on = (string) ($_POST['on'] ?? '') === '1';
            ListPage::act(static function () use ($printer, $on): string {
                (new LabelService())->switchPrinter($printer, $on);

                return self::url(['geschaltet' => 1]);
            }, self::url());
        }
        $roll    = absint($_POST['roll'] ?? 0);
        // Nacht-Review 12.12., Nr. 10 (D-1377): «Rolle wechseln» from the printer's own view comes back to that view.
        $view    = $printer > 0 && absint($_POST['satz'] ?? 0) === $printer ? ['satz' => $printer] : [];
        ListPage::act(static function () use ($printer, $roll, $view): string {
            (new LabelService())->changeRoll($printer, $roll);

            return self::url($view + ['gewechselt' => 1]);
        }, self::url($view));
    }

    private static function form(string $doing, string $fields, string $button): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . $fields . ListPage::button($button, '', false, 'do', $doing) . '</form>';
    }

    /** D-1439: the fixed formats with their test print, moved here from the modeller. */
    // Review 12.12.2026: the head had a nameless column of its own for the button AND the column «Aktionen» of Table::list — five
    // heads over four cells, «Testdruck» stood beside «Aktionen», not under it.
    /** @return array{kinds: string, count: int, hint: string, bar: string, table: string} */
    private function testPrints(): array
    {
        $body = '';
        foreach (LabelFormat::shipped() as $format) {
            // Nacht-Review 12.12., Nr. 12: a row's act is an icon button with its word as tooltip, as in every list.
            $body .= '<tr><th scope="row" class="check-column"></th><td>' . esc_html(LabelRender::formatName($format)) . '</td><td>' . esc_html(LabelButton::size($format)) . '</td>'
                . '<td class="taxmod-right"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
                . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
                /* translators: %s: format */
                . ListPage::iconButton(ListPage::ICON_PRINT, sprintf(__('Testdruck: %s', 'taxmod-label'), LabelRender::formatName($format)), '', 'do', 'test:' . $format->key) . '</form></td></tr>';
        }

        return ['kinds' => __('Feste Formate', 'taxmod-label'), 'count' => count(LabelFormat::shipped()), 'hint' => __('Der Testdruck geht mit einem Beispiel an den Druckdienst.', 'taxmod-label'),
            'bar' => Bar::list(''), 'table' => Table::list([[__('Format', 'taxmod-label'), ''], [__('Größe', 'taxmod-label'), '9em']], $body, '', false, '8em')];
    }

    /** Einstellungen › Druck › Allgemein: settings that hold for every printer, starting with the dialog's preview switch. */
    public function general(): string
    {
        $switch = '<input type="hidden" name="' . esc_attr(LabelButton::PREVIEW_OPTION) . '" value="0"><label class="taxmod-space-right">' . ListPage::field(InputKind::Tick, LabelButton::PREVIEW_OPTION, '1', ['checked' => (string) (LabelButton::previewShown()) === '1']) . ' ' . esc_html__('Vorschau des Etiketts im Druckdialog zeigen', 'taxmod-label') . '</label>';

        // Design-Crawl 09.12. (D-1665): the page kind «Einstellungen».
        return Screen::settings(__('Druck – Allgemein', 'taxmod-label'), '', '', (isset($_GET['vorschau']) ? '<div class="notice notice-success inline"><p>' . esc_html__('Gespeichert.', 'taxmod-label') . '</p></div>' : '')
            . '<h2>' . esc_html__('Druckdialog', 'taxmod-label') . '</h2>'
            . '<p>' . self::form('preview', $switch, __('Speichern', 'taxmod-label')) . '</p>', (string) TAXMOD_LABEL_VERSION, __('Logistik', 'taxmod-label'));
    }

    public function render(): string
    {
        $service = new LabelService();
        $s       = $service->structure();
        if (! $s->hasNode('label_printer') || ! $s->hasNode('label_roll')) {
            return Screen::settings(__('Drucker', 'taxmod-label'), '', '', '<p class="description">' . esc_html__('Das Modell kennt noch keine Drucker und Rollen.', 'taxmod-label') . '</p>', (string) TAXMOD_LABEL_VERSION, __('Logistik', 'taxmod-label'));
        }
        $catalog  = $service->catalog();
        $active   = $catalog->printerList();
        $printers = $service->names('label_printer');
        $rolls    = $service->names('label_roll');
        $chosen   = absint($_GET['satz'] ?? 0);
        $allowed  = self::allowedLabels($catalog);

        if ($chosen > 0 && isset($printers[$chosen])) {
            return $this->details($chosen, $printers, $rolls, $active, $allowed, $service);
        }
        $body  = '';
        $state = $s->hasField('printer_active') ? $service->table('label_printer') : null;
        foreach ($printers as $id => $name) {
            $printer = $active[$id] ?? null;
            // D-1231: switched off, a missing queue or roll is no fault.
            $on      = $state === null || LabelPrinter::isOn($state->first($id, $s->field('printer_active')));
            $body   .= '<tr><th scope="row" class="check-column"></th>'
                // Stefan, 2026-11-18: the set-up stands in the printer's own view, not in the list.
                . '<td><a href="' . esc_url(self::url(['satz' => $id])) . '"><strong>' . esc_html($name) . '</strong></a></td>'
                . '<td>' . ($state === null ? '—' : self::activeSwitch($id, $name, $on)) . '</td>'
                . '<td>' . esc_html($printer !== null ? $printer['queue'] : ($on ? __('— (Warteschlange oder Rolle fehlt)', 'taxmod-label') : '—')) . '</td>'
                . '<td>' . esc_html(($printer['dpi'] ?? 0) > 0 ? $printer['dpi'] . ' dpi' : '203 dpi*') . '</td>'
                . '<td>' . self::rollLink($printer, $rolls) . '</td>'
                . '<td>' . $allowed($printer) . '</td>'
                . '<td class="taxmod-right taxmod-nowrap">' . $this->changeRollDialog($id, $name, $rolls, $service) . ' ' . ListPage::openButton(self::url(['satz' => $id])) . '</td></tr>';
        }
        $none = self::none(...);
        $help = '<details class="taxmod-help taxmod-flush taxmod-space-below-1em"><summary><strong>' . esc_html__('Neues Etikett einrichten', 'taxmod-label') . '</strong></summary><ol>'
            . '<li>' . esc_html__('Unter Etiketten das Etikett anlegen: Größe, Rolle, Anzahl, Layout.', 'taxmod-label') . '</li>'
            . '<li>' . esc_html__('Bei der Rolle eintragen, auf der es gedruckt wird.', 'taxmod-label') . '</li>'
            . '<li>' . esc_html__('Kennt der Drucker die Größe nicht nach Millimetern, die Größe am Drucker anlegen und unter «Seitengrößen» als «BreitexHöhe=Name» eintragen — wie, steht in seiner Einrichtung.', 'taxmod-label') . '</li>'
            . '<li>' . esc_html__('Testdruck aus dem Etikett; verschoben oder blass: Versatz, Zeilenlänge oder Layout anpassen.', 'taxmod-label') . '</li>'
            . '</ol></details>';

        // Design-Crawl 09.12. (D-1665): the page kind «Liste» — the printers, then the fixed formats with their test print.
        return Screen::list(__('Drucker', 'taxmod-label'), [[
            'notice' => (isset($_GET['gewechselt']) ? self::rollChanged() : '')
                . (isset($_GET['testdruck']) ? '<div class="notice notice-success inline"><p>' . esc_html(sprintf(/* translators: %d: job number */ __('Testdruck wartet als Auftrag %d auf den Druckdienst.', 'taxmod-label'), absint($_GET['testdruck']))) . '</p></div>' : ''),
            'kinds'  => __('Drucker', 'taxmod-label'),
            'count'  => count($printers),
            'bar'    => $help . Bar::list(''),
            'table'  => Table::list([[__('Drucker', 'taxmod-label'), '14em'], [__('Aktiv', 'taxmod-label'), '5em'], [__('Warteschlange', 'taxmod-label'), '12em'], [__('Auflösung', 'taxmod-label'), '7em'], [__('Eingelegte Rolle', 'taxmod-label'), '14em'], [__('Erlaubte Etiketten', 'taxmod-label'), '']], $body === '' ? $none(6) : $body)
                . '<p class="description">' . esc_html__('* ohne Angabe am Drucker prüft der Editor die Codes für 203 dpi.', 'taxmod-label') . '</p>',
        ], $this->testPrints()], '', (string) TAXMOD_LABEL_VERSION, __('Logistik', 'taxmod-label'));
    }

    /** Einstellungen › Druck › Druckmedium: the rolls, each opened in the record editor. */
    public function media(): string
    {
        $service = new LabelService();
        $s       = $service->structure();
        $rolls   = $s->hasNode('label_roll') ? $service->names('label_roll') : [];
        $chosen  = absint($_GET['satz'] ?? 0);
        if ($chosen > 0 && isset($rolls[$chosen])) {
            $printers = $s->hasNode('label_printer') ? $service->names('label_printer') : [];
            $catalog  = $service->catalog();
            $allowed  = self::allowedLabels($catalog);

            return $this->details($chosen, $printers, $rolls, $catalog->printerList(), $allowed, $service);
        }
        $kinds    = $service->mediumKinds();
        $printers = $service->names('label_printer');
        $media    = $service->media();
        $rollBody = '';
        foreach ($rolls as $id => $name) {
            $rollBody .= '<tr><th scope="row" class="check-column"></th><td><a href="' . esc_url(self::mediaUrl(['satz' => $id])) . '"><strong>' . esc_html($name) . '</strong></a></td>'
                . '<td>' . esc_html($kinds[$id] ?? '—') . '</td><td>' . self::printerNames($media, $id, $printers) . '</td>'
                . '<td class="taxmod-right">' . ListPage::openButton(self::mediaUrl(['satz' => $id])) . '</td></tr>';
        }

        return Screen::list(__('Druckmedien', 'taxmod-label'), [[
            'kinds' => __('Druckmedien', 'taxmod-label'),
            'count' => count($rolls),
            'hint'  => __('Ein Druckmedium nennt seine Art, seine Breite und die Etiketten, die darauf gedruckt werden dürfen. Welcher Drucker es kann, steht am Drucker unter «Druckmedien».', 'taxmod-label'),
            'bar'   => Bar::list(''),
            'table' => Table::list([[__('Druckmedium', 'taxmod-label'), ''], [__('Art', 'taxmod-label'), '12em'], [__('Drucker', 'taxmod-label'), '']], $rollBody === '' ? self::none(3) : $rollBody),
        ]], '', (string) TAXMOD_LABEL_VERSION, __('Logistik', 'taxmod-label'));
    }

    /**
     * D-1441: the printers that can take this medium, derived from their «Druckmedien» — each a link to the printer (Nacht-Review
     * 12.12., Nr. 24), escaped.
     *
     * @param array<int, string> $printers
     */
    private static function printerNames(?PrinterMedia $media, int $medium, array $printers): string
    {
        if ($media === null) {
            return '—';
        }

        return implode(', ', array_map(static fn (int $p): string => LabelButton::link(self::url(['satz' => $p]), $printers[$p] ?? '#' . $p), $media->printersFor($medium))) ?: '—';
    }

    /**
     * Nacht-Review 12.12., Nr. 24 (D-1680): the labels a printer's loaded roll allows, each a link to the label, escaped.
     *
     * @return \Closure(?array<string, mixed>): string
     */
    private static function allowedLabels(\TaxmodLabel\Core\LabelCatalog $catalog): \Closure
    {
        return static fn (?array $printer): string => implode(', ', array_unique(array_map(
            static fn (int $t): string => LabelButton::link(LabelsPage::url(['etikett' => $t]), (string) ($catalog->get($t)['name'] ?? '#' . $t)),
            $printer['allows'] ?? []
        ))) ?: '—';
    }

    /**
     * The roll loaded in a printer as a link to that medium (Nr. 24); the catalog names it, the medium of that name is its record.
     *
     * @param array<string, mixed>|null $printer
     * @param array<int, string>        $rolls
     */
    private static function rollLink(?array $printer, array $rolls): string
    {
        $name = (string) ($printer['roll_name'] ?? '');
        $ids  = array_keys($rolls, $name, true);

        // A name two media share says nothing about which one is loaded: then it stays text.
        return $name === '' ? '—' : (count($ids) === 1 ? LabelButton::link(self::mediaUrl(['satz' => $ids[0]]), $name) : esc_html($name));
    }

    private static function none(int $columns): string
    {
        return '<tr class="no-items"><td class="colspanchange" colspan="' . esc_attr((string) ($columns + 2)) . '">' . esc_html__('Nichts gefunden.', 'taxmod-label') . '</td></tr>';
    }

    /**
     * One printer or roll: its own fields in the record editor, and the facts beside them (D-1220).
     *
     * @param array<int, string>               $printers
     * @param array<int, string>               $rolls
     * @param array<int, array<string, mixed>> $active
     * @param \Closure(?array<string, mixed>): string $allowed
     */
    private function details(int $record, array $printers, array $rolls, array $active, \Closure $allowed, LabelService $service): string
    {
        $s      = $service->structure();
        $isRoll = isset($rolls[$record]);
        $here   = $isRoll ? self::mediaUrl(...) : self::url(...);
        $form   = (string) apply_filters('taxmod_record_editor', '', $record, $here(['satz' => $record]));
        $name   = $isRoll ? $rolls[$record] : $printers[$record];
        if ($isRoll) {
            $holders = array_filter($active, static fn (array $p): bool => ($p['roll_name'] ?? '') === $name);
            $facts   = [
                [esc_html__('Art', 'taxmod-label'), esc_html($service->mediumKinds()[$record] ?? '—')],
                [esc_html__('Drucker, die es können', 'taxmod-label'), self::printerNames($service->media(), $record, $printers)],
                [esc_html__('Eingelegt in', 'taxmod-label'), implode(', ', array_map(static fn (int $id, array $p): string => LabelButton::link(self::url(['satz' => $id]), (string) $p['name']), array_keys($holders), $holders)) ?: '—'],
            ];
            $actions = '';
        } else {
            $printer = $active[$record] ?? null;
            $howto   = $s->hasField('printer_setup') ? trim((string) $service->table('label_printer')->first($record, $s->field('printer_setup'))) : '';
            $facts   = array_merge([
                [esc_html__('Eingelegte Rolle', 'taxmod-label'), self::rollLink($printer, $rolls)],
                [esc_html__('Erlaubte Etiketten', 'taxmod-label'), $allowed($printer)],
            ], $howto === '' ? [] : [[esc_html__('Einrichtung', 'taxmod-label'), esc_html($howto)]]);
            $actions = $this->changeRollDialog($record, $name, $rolls, $service, true);
        }

        // D-1521: the way back stands before the title in the page head; the toolbar keeps the page's buttons.
        // Design-Crawl 09.12. (D-1665): the page kind «Satz».
        $kind = $isRoll ? __('Druckmedium', 'taxmod-label') : __('Drucker', 'taxmod-label');

        return Screen::record($kind, [
            'kind'      => $kind,
            'name'      => $name,
            'back'      => $here(),
            'backLabel' => $isRoll ? __('Druckmedien', 'taxmod-label') : __('Drucker', 'taxmod-label'),
            'bar'       => $actions === '' ? '' : Bar::buttons([$actions]),
            // D-1409: the facts in the shared read-only table.
            'details'   => (isset($_GET['gewechselt']) ? self::rollChanged() : '') . ListPage::beside($form, Table::plain([], $facts)),
        ], (string) TAXMOD_LABEL_VERSION, __('Logistik', 'taxmod-label'));
    }

    /**
     * D-1231: the printer's on/off switch in its row — the modeller's look (ToggleMarkup), sent in the background like every act (D-1408).
     */
    private static function activeSwitch(int $printer, string $name, bool $on): string
    {
        $title = sprintf($on ? /* translators: %s: printer */ __('%s abschalten', 'taxmod-label') : /* translators: %s: printer */ __('%s einschalten', 'taxmod-label'), $name);

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="printer" value="' . esc_attr((string) $printer) . '">'
            . '<input type="hidden" name="on" value="' . ($on ? '0' : '1') . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . '<button type="submit" name="do" value="active" class="button-link" role="switch" aria-checked="' . ($on ? 'true' : 'false') . '" title="' . esc_attr($title) . '" aria-label="' . esc_attr($title) . '">' // G20: Schalter (role=switch), kein Knopf, Etiketten
            . ToggleMarkup::track($on) . '</button></form>';
    }

    /**
     * D-1441, D-1233 alike: «Eingelegte Rolle» changes only through «Rolle wechseln», which keeps it among the printer's media; the
     * record editor shows it read-only with that button (D-1334).
     *
     * @return array<int, array{label: string, url: string}>
     */
    public static function claimedFields(mixed $claims, int $recordId, int $nodeId): array
    {
        $claims = is_array($claims) ? $claims : [];
        try {
            $s = (new LabelService())->structure();
            if ($s->hasNode('label_printer') && $nodeId === $s->node('label_printer') && $s->hasField('printer_loaded_roll')) {
                // Stefan 2026-11-18: «Rolle wechseln» once, in the toolbar top left — the form shows the roll without a second button.
                $claims[$s->field('printer_loaded_roll')] = ['label' => __('Rolle wechseln', 'taxmod-label'), 'url' => ''];
            }
        } catch (\RuntimeException) {
            return $claims;
        }

        return $claims;
    }

    private static function rollChanged(): string
    {
        return '<div class="notice notice-success inline"><p>' . esc_html__('Rolle gewechselt: der Drucker druckt jetzt die Etiketten der neuen Rolle.', 'taxmod-label') . '</p></div>';
    }

    /**
     * @param array<int, string> $rolls
     * @param bool $inRecord drawn in the printer's own view: the act comes back there (Nacht-Review 12.12., Nr. 10)
     */
    private function changeRollDialog(int $printer, string $name, array $rolls, LabelService $service, bool $inRecord = false): string
    {
        $s = $service->structure();
        if ($rolls === [] || ! $s->hasField('printer_loaded_roll')) {
            return '';
        }
        $current = (int) $service->table('label_printer')->first($printer, $s->field('printer_loaded_roll'));
        $media   = $service->media();
        if ($media !== null) {
            // D-1441: only what this printer can take.
            $rolls = array_intersect_key($rolls, array_flip($media->of($printer)));
            if ($rolls === []) {
                return '<span class="description">' . esc_html__('Keine Druckmedien eingetragen', 'taxmod-label') . '</span>';
            }
        }
        $body = '<label class="taxmod-block">' . esc_html__('Welche Rolle ist jetzt eingelegt?', 'taxmod-label') . '<br>' . SelectMarkup::of('roll', $rolls, (string) $current, false, attributes: ['class' => 'taxmod-full-width']) . '</label>'
            . '<p class="description">' . esc_html(sprintf(/* translators: %s: printer */ __('%s druckt danach nur die Etiketten, die diese Rolle erlaubt.', 'taxmod-label'), $name)) . '</p>';

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="printer" value="' . esc_attr((string) $printer) . '">'
            . ($inRecord ? '<input type="hidden" name="satz" value="' . esc_attr((string) $printer) . '">' : '')
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-label-change-roll-' . $printer, __('Rolle wechseln', 'taxmod-label'), __('Rolle wechseln', 'taxmod-label'), $body, 'do', 'roll', __('Übernehmen', 'taxmod-label'))
            . '</form>';
    }
}
