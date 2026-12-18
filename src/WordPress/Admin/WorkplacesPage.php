<?php declare(strict_types=1);

namespace TaxmodLabel\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\RecordPick;
use TaxmodLabel\WordPress\LabelButton;
use TaxmodLabel\WordPress\LabelService;
use TaxmodLabel\WordPress\Plugin;

/**
 * Logistik › Stammdaten › Arbeitsplätze (D-1502; Stufe 3, his word 2026-11-20 «ein Arbeitsplatz ist ein Stammdatum»): the shared
 * workplaces with their printers, each opened in the modeller's record editor beside what it can print, and «Neuer Arbeitsplatz»; the
 * person chooses theirs under Benutzereinstellungen or in the admin bar.
 *
 * @see wp-taxonomy-modeler docs/pakete/arbeitsplatz/konzept.md
 */
final class WorkplacesPage
{
    public const SLUG = 'taxmod-label-workplaces';

    public const ACTION = 'taxmod_label_workplaces';

    public static function boot(): void
    {
        add_action('admin_post_' . self::ACTION, self::handle(...));
    }

    public static function url(array $args = []): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => self::SLUG] + $args, admin_url('admin.php'));
    }

    /** admin-post «Neuer Arbeitsplatz»: capability → nonce → validate → sanitize → act (CD-5, D-1254). */
    public static function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('No permission.', 'taxmod-label'), self::url());
        }
        ListPage::nonce(self::ACTION);
        $name = sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? '')));
        ListPage::act(static function () use ($name): string {
            if ($name === '') {
                throw new \RuntimeException(__('The workplace needs a name.', 'taxmod-label'));
            }

            $place = (new LabelService())->createWorkplace($name);
            // Stefan 20.11. 18:15: whoever creates a workplace works there — it is theirs at once, not after a second visit to the settings.
            $place > 0 && update_user_meta(get_current_user_id(), LabelService::WORKPLACE_META, $place);

            return self::url(['satz' => $place]);
        }, self::url());
    }

    public function render(): string
    {
        $service = new LabelService();
        if ($service->workplaces() === null) {
            return Screen::settings(__('Workplaces', 'taxmod-label'), '', '', '<p>' . esc_html__('The model has no «Workplaces» node yet.', 'taxmod-label') . '</p>', (string) TAXMOD_LABEL_VERSION, __('Logistics', 'taxmod-label'));
        }
        $places   = $service->workplaceNames();
        $printers = $service->names('label_printer');
        $chosen   = absint($_GET['satz'] ?? 0);
        $explain  = __('A workplace names the available printers that stand there, and the one the print dialog starts with (★). Whoever chooses a workplace under user settings sees only its printers in the print dialog.', 'taxmod-label');
        if ($chosen > 0 && isset($places[$chosen])) {
            // Design-Crawl 09.12. (D-1665): the page kind «Satz» — the page frame, its head and the way back.
            return Screen::record(__('Workplace', 'taxmod-label'), [
                'kind'      => __('Workplace', 'taxmod-label'),
                'name'      => $places[$chosen],
                'back'      => self::url(),
                'backLabel' => __('Workplaces', 'taxmod-label'),
                // Stefan 2026-12-18: the modeller's one record head — number and the record's pictures.
                'head'      => ['line' => esc_html(sprintf(/* translators: %d: record id */ __('No. %d', 'taxmod-label'), $chosen)), 'picturesOf' => [$chosen]],
                'hint'      => $explain,
                'details'   => ListPage::beside((string) apply_filters('taxmod_record_editor', '', $chosen, self::url(['satz' => $chosen])), $this->facts($chosen, $service))
                    . $this->preselect($chosen, $service),
            ], (string) TAXMOD_LABEL_VERSION, __('Logistics', 'taxmod-label'));
        }
        $records = array_filter(array_map(static fn (int $id): ?\TaxmodLabel\Core\Workplace => $service->workplaceRecord($id), array_keys($places)));
        // D-1613: every place of every workplace named in one read, the functions from their list (CD-7).
        $sites   = $service->recordNames(array_merge([], ...array_values(array_map(static fn (\TaxmodLabel\Core\Workplace $w): array => array_column($w->places, 'place'), $records))));
        $roles   = $service->placeFunctionNames();
        $body    = '';
        foreach ($records as $place) {
            // Nacht-Review 12.12., Nr. 24 (D-1680): printers and places are links to their records.
            $printer = static fn (int $p): string => LabelButton::link(PrintersPage::url(['satz' => $p]), $printers[$p] ?? '#' . $p);
            $names   = array_map(static fn (int $p): string => ($p === $place->defaultPrinter ? '★ ' : '') . $printer($p), $place->printers);
            $body .= '<tr><th scope="row" class="check-column"></th><td><a href="' . esc_url(self::url(['satz' => $place->id])) . '"><strong>' . esc_html($places[$place->id]) . '</strong></a></td>'
                . '<td>' . (implode(', ', $names) ?: '—') . '</td>'
                // Stefan 20.11. 18:21: «der gewählte Standarddrucker und der Platz … ganz nett zu sehen».
                . '<td>' . ($place->defaultPrinter > 0 ? $printer($place->defaultPrinter) : '—') . '</td>'
                . '<td>' . (implode(', ', array_map(static fn (array $row): string => self::placeLink((int) $row['place'], $sites[$row['place']] ?? '#' . $row['place']) . esc_html($row['function'] > 0 ? ' (' . ($roles[$row['function']] ?? '#' . $row['function']) . ')' : ''), $place->places)) ?: '—') . '</td>'
                . '<td class="taxmod-right">' . ListPage::openButton(self::url(['satz' => $place->id])) . '</td></tr>';
        }
        $create = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-label-new-workplace', __('New workplace', 'taxmod-label'), __('New workplace', 'taxmod-label'),
                '<label class="taxmod-block">' . esc_html__('Name', 'taxmod-label') . '<br>' . ListPage::field(InputKind::Line, 'name', '', ['required' => true]) . '</label>',
                'do', 'create', __('Create', 'taxmod-label'))
            . '</form>';

        // D-1526: one head with the count and the explanation behind its «?», one bar with the button.
        // Design-Crawl 09.12. (D-1665): the page kind «Liste» — frame, head with count, one bar, one table.
        return Screen::list(__('Workplaces', 'taxmod-label'), [[
            'kinds' => __('Workplaces', 'taxmod-label'),
            'count' => count($places),
            'hint'  => $explain,
            'bar'   => Bar::list('', buttons: $create),
            'table' => Table::list([[__('Workplace', 'taxmod-label'), ''], [__('Available printers', 'taxmod-label'), ''], [__('Default printer', 'taxmod-label'), ''], [__('Places', 'taxmod-label'), '']], $body === ''
                ? '<tr class="no-items"><td class="colspanchange" colspan="6">' . esc_html__('Nothing found.', 'taxmod-label') . '</td></tr>' : $body),
        ]], '', (string) TAXMOD_LABEL_VERSION, __('Logistics', 'taxmod-label'));
    }

    /**
     * Stufe 3: what this workplace can print, derived — each printer with its loaded roll and the labels that roll allows, the
     * default printer first (★). Nothing of it is stored at the workplace.
     */
    /**
     * D-1613, his words 01.12. 06:54: «wenn ich einen Platz auswähle, der schon eine Funktion hat, dann ist die Funktion
     * vorgewählt pro Zeile … wenn er 2 Funktionen hat … dann soll die erste einfach genommen werden». Comfort only: a row
     * whose place is chosen and whose function is still empty gets the place's first function shown; a chosen one is never
     * touched. The server counts an empty function the same way, so nothing depends on this script.
     */
    private function preselect(int $workplace, LabelService $service): string
    {
        $s = $service->structure();
        if (! $s->hasField('workplace_places') || ! $s->hasField('workplace_place_location') || ! $s->hasField('workplace_place_function')) {
            return '';
        }
        $first = apply_filters(LabelService::FIRST_FUNCTION_FILTER, null, []);
        if (! is_array($first) || $first === []) {
            return '';
        }
        $data = wp_json_encode([
            'prefix'   => 'taxmod_value[' . $workplace . '][' . $s->field('workplace_places') . '][',
            'place'    => '][' . $s->field('workplace_place_location') . ']',
            'function' => '][' . $s->field('workplace_place_function') . ']',
            'first'    => array_map('intval', $first),
        ]);

        // Nacht-Review 12.12., Nr. 16: no script written into the page — the asset reads what it needs from this attribute.
        wp_enqueue_script('taxmod-label-workplace-preselect', Plugin::url('assets/workplace-preselect.js'), [], Plugin::VERSION, true);

        return '<span hidden data-taxmod-workplace-preselect="' . esc_attr((string) $data) . '"></span>';
    }

    /** The page of a place is the stock's: the address its scan opens (filter `taxmod_scan_links`, nothing is read). Escaped. */
    private static function placeLink(int $place, string $label): string
    {
        $links = (array) apply_filters('taxmod_scan_links', [], 'O', $place);
        $url   = reset($links);

        return is_string($url) && $url !== '' ? LabelButton::link($url, $label) : esc_html($label);
    }

    private function facts(int $place, LabelService $service): string
    {
        $workplace = $service->workplaceRecord($place);
        $catalog   = $service->catalog();
        $printers  = $workplace === null ? [] : $catalog->at($workplace)->printerList();
        $rows      = '';
        foreach ($printers as $id => $printer) {
            $labels = implode(', ', array_unique(array_map(static fn (int $t): string => (string) ($catalog->get($t)['name'] ?? '#' . $t), $printer['allows'] ?? [])));
            $rows  .= '<tr><th scope="row" class="taxmod-width-14em">' . esc_html($id === $workplace?->defaultPrinter ? '★ ' : '') . LabelButton::link(PrintersPage::url(['satz' => $id]), (string) ($printer['name'] ?? '#' . $id)) . '</th>'
                . '<td>' . esc_html((string) ($printer['roll_name'] ?? '') ?: '—') . '<br><span class="description">' . esc_html($labels ?: __('no labels', 'taxmod-label')) . '</span></td></tr>';
        }

        return '<table class="widefat striped"><thead><tr><th colspan="2">' . esc_html__('What can be printed here', 'taxmod-label') . '</th></tr></thead>'
            . ($rows === '' ? '<tr><td colspan="2">' . esc_html__('No active printers assigned.', 'taxmod-label') . '</td></tr>' : $rows) . '</table>';
    }

    /**
     * D-1502: the line «Arbeitsplatz» in the stock's Benutzereinstellungen (filter `taxmod_user_settings`).
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    public static function userSetting(mixed $lines): array
    {
        $lines   = is_array($lines) ? $lines : [];
        $service = new LabelService();
        if ($service->workplaces() === null) {
            return $lines;
        }
        $places  = $service->workplaceNames();
        $current = $service->workplace()?->id;
        $lines[] = [
            'label'   => __('Workplace', 'taxmod-label'),
            // D-1508: a choice of records is the modeller's record chooser.
            'control' => RecordPick::field(LabelService::WORKPLACE_META, [['depth' => 0, 'name' => __('Workplaces', 'taxmod-label'), 'records' => $places]], $current)
                . '<p class="description">' . esc_html__('The print dialog shows only this workplace\'s printers; without a workplace, all of them.', 'taxmod-label') . '</p>',
            // The stock has already checked capability and nonce for its own form (CD-5).
            'save'    => static function () use ($places): void {
                $id = absint($_POST[LabelService::WORKPLACE_META] ?? 0);
                if ($id > 0 && ! isset($places[$id])) {
                    return;
                }
                update_user_meta(get_current_user_id(), LabelService::WORKPLACE_META, $id);
            },
        ];

        return $lines;
    }
}
