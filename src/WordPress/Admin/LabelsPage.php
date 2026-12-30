<?php declare(strict_types=1);

namespace TaxmodLabel\WordPress\Admin;

use Taxmod\WordPress\Draw\SelectMarkup;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Screen;
use TaxmodLabel\WordPress\EditorRoutes;
use TaxmodLabel\WordPress\LabelAbilities;
use TaxmodLabel\WordPress\LabelService;
use TaxmodLabel\WordPress\Plugin;

/**
 * Einstellungen › Druck › Etiketten (D-1292): the labels by category, and one opened, copied or new in the editor — drawing
 * beside the JSON, the size as fields above.
 *
 * ```mermaid
 * flowchart LR
 *   L["list (category, label, size, used by)"] -->|Öffnen| E["editor: drawing · JSON · settings"]
 *   L -->|Kopieren| E
 *   L -->|Neu| E
 *   E -->|REST preview / save| A["LabelAbilities"]
 *   L -->|Löschen: admin-post| R["LabelService::remove"]
 *   L -->|Mehrfach Kopieren / Löschen: admin-post| R
 * ```
 *
 * @see docs/konzept.md §5
 */
final class LabelsPage
{
    public const SLUG = 'taxmod-label-labels';

    public const ACTION = 'taxmod_label_labels';

    /** Matrix 1.0 no. 10: the row's «Copy» and «Delete» as bulk choices; the bar posts to {@see self::ACTION} as «bulk». */
    public const BULK_COPY = 'copy';

    public const BULK_REMOVE = 'remove';

    private const FORM = 'taxmod-label-bulk';

    public static function boot(): void
    {
        add_action('admin_post_' . self::ACTION, self::handle(...));
        add_action('admin_enqueue_scripts', self::enqueue(...));
    }

    public static function url(array $args = []): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => self::SLUG] + $args, admin_url('admin.php'));
    }

    /** The editor's script and style only on its own page; the drawing comes from the server, never from the script. */
    public static function enqueue(): void
    {
        $module = sanitize_key(wp_unslash((string) ($_GET['module'] ?? '')));
        if ($module !== self::SLUG || (! isset($_GET['etikett']) && ! isset($_GET['neu']) && ! isset($_GET['kopie']))) {
            return;
        }
        wp_enqueue_media();
        wp_enqueue_style('taxmod-label-editor', Plugin::url('assets/editor.css'), [], Plugin::VERSION);
        wp_enqueue_script('taxmod-label-editor', Plugin::url('assets/editor.js'), ['wp-i18n'], Plugin::VERSION, true);
        wp_set_script_translations('taxmod-label-editor', 'taxmod-label', Plugin::dir('languages'));
    }

    /** admin-post: capability → nonce → validate → act, every failure a message and the way back (D-1254). */
    public static function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('No permission.', 'taxmod-label'), self::url());
        }
        ListPage::nonce(self::ACTION);
        $bulk = sanitize_key(wp_unslash((string) ($_POST['bulk'] ?? '')));
        if ($bulk !== '') {
            ListPage::act(static function () use ($bulk): string {
                if (! ListPage::mayAct(self::bulkChoices(), $bulk)) {
                    throw new \InvalidArgumentException(__('Unknown action.', 'taxmod-label'));
                }

                return self::bulk($bulk, array_values(array_unique(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))))));
            }, self::url());
        }
        $doing = sanitize_key(wp_unslash((string) ($_POST['do'] ?? '')));
        $id    = absint($_POST['id'] ?? 0);
        ListPage::act(static function () use ($doing, $id): string {
            if ($doing !== 'remove' || $id <= 0) {
                throw new \InvalidArgumentException(__('Unknown action.', 'taxmod-label'));
            }
            $answer = (new LabelAbilities())->remove(['id' => $id]);

            return self::url(['entfernt' => rawurlencode((string) $answer['label']['name'])]);
        }, self::url());
    }

    /**
     * The bar's choices, each with what happens (D-1693 (3)): the bar's own dialog asks before either runs, never the browser.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    private static function bulkChoices(): array
    {
        $right = \Taxmod\WordPress\Rights::CONFIGURE;

        return [
            self::BULK_COPY   => [__('Copy', 'taxmod-label'), $right, __('Each marked label is saved once more as «… (copy)», in the same category, with its layout, size and rolls. Back via «Delete» at the copy.', 'taxmod-label')],
            self::BULK_REMOVE => [__('Delete', 'taxmod-label'), $right, __('The marked labels are deleted and disappear from the rolls that allow them. Labels still used stay and are named with what uses them.', 'taxmod-label')],
        ];
    }

    /**
     * Matrix 1.0 no. 10: the ticked labels, each the way its row does it — a copy as the editor saves it, a delete through the
     * same ability as the row's dialog, which keeps a label still in use. What cannot go is named with its reason.
     *
     * @param list<int> $ids
     */
    private static function bulk(string $bulk, array $ids): string
    {
        if ($ids === []) {
            throw new \InvalidArgumentException(__('Nothing selected.', 'taxmod-label'));
        }
        $abilities = new LabelAbilities();
        $labels    = $abilities->labels(new LabelService(), true);
        $done      = [];
        $refused   = [];
        foreach ($ids as $id) {
            $label = $labels[$id] ?? null;
            $name  = $label === null ? '#' . $id : ((string) $label['name'] ?: '#' . $id);
            try {
                if ($label === null) {
                    throw \TaxmodLabel\Core\LabelError::notALabel('#' . $id);
                }
                if ($bulk === self::BULK_COPY) {
                    $copy   = (string) $label['name'] === '' ? '' : sprintf(/* translators: %s: the name of the original */ __('%s (copy)', 'taxmod-label'), $label['name']);
                    $answer = $abilities->save(\TaxmodLabel\Core\LabelCopy::input($label, $copy));
                    $done[] = (string) $answer['id'];
                } else {
                    $abilities->remove(['id' => $id]);
                    $done[] = $name;
                }
            } catch (\TaxmodLabel\Core\LabelError $error) {
                $refused[] = sprintf('«%s»: %s', $name, \TaxmodLabel\WordPress\ProblemWords::ofError($error));
            } catch (\TaxmodLabel\Core\LabelProblems $problems) {
                $first     = \TaxmodLabel\WordPress\ProblemWords::list($problems->problems)[0]['text'] ?? $problems->getMessage();
                $refused[] = sprintf('«%s»: %s', $name, $first);
            }
        }
        $back = $bulk === self::BULK_COPY ? ['kopiert' => implode(',', $done)] : ['entfernt' => rawurlencode(implode(', ', $done))];

        return self::url(array_filter($back + ['nicht' => rawurlencode(implode(' · ', $refused)), 'was' => $bulk]));
    }

    public function render(): string
    {
        $abilities = new LabelAbilities();
        $service   = new LabelService();
        if (! $service->structure()->hasNode('label_template')) {
            return Screen::list(__('Labels', 'taxmod-label'), [['html' => '<p class="description">' . esc_html__('The model knows no labels yet.', 'taxmod-label') . '</p>']], '', (string) TAXMOD_LABEL_VERSION, __('Logistics', 'taxmod-label'));
        }
        $labels = $abilities->labels($service, true);
        $open   = absint($_GET['etikett'] ?? 0);
        $copy   = absint($_GET['kopie'] ?? 0);
        $new    = isset($_GET['neu']) ? absint($_GET['neu']) : -1;

        if ($open > 0 || $copy > 0 || $new >= 0) {
            $label = $labels[$open ?: $copy] ?? null;
            if (($open > 0 || $copy > 0) && $label === null) {
                return $this->framed(0, '#' . ($open ?: $copy), '<div class="notice notice-error inline"><p>' . esc_html(sprintf(/* translators: %d: id */ __('No label: #%d.', 'taxmod-label'), $open ?: $copy)) . '</p></div>');
            }
            if ($copy > 0) {
                $label = ['id' => 0, 'name' => sprintf(/* translators: %s: the name of the original */ __('%s (copy)', 'taxmod-label'), $label['name'])] + $label;
            }
            $label ??= ['id' => 0, 'name' => '', 'node' => $new ?: $service->records()['root'], 'key' => '', 'width' => 0, 'height' => 0, 'roll' => 0, 'copies' => 1, 'layout' => '', 'rolls' => []];

            return $this->editor($label, $abilities->read([]));
        }

        return $this->list($labels, $service);
    }

    /** @param array<int, array<string, mixed>> $labels */
    private function list(array $labels, LabelService $service): string
    {
        $users = $service->users();
        uasort($labels, static fn (array $a, array $b): int => strnatcasecmp($a['category'] . ' ' . $a['name'], $b['category'] . ' ' . $b['name']));
        $body = '';
        foreach ($labels as $id => $label) {
            $link  = self::url(['etikett' => $id]);
            $used  = $users[$id] ?? [];
            // Matrix 1.0 no. 10: each row's tick joins the bar's bulk form.
            $body .= '<tr><th scope="row" class="check-column"><input type="checkbox" name="selected[]" value="' . esc_attr((string) $id) . '" form="' . esc_attr(self::FORM) . '" aria-label="' . esc_attr__('Select', 'taxmod-label') . '"></th>'
                . '<td>' . esc_html($label['category'] === '' ? '—' : $label['category']) . '</td>'
                . '<td><a href="' . esc_url($link) . '"><strong>' . esc_html($label['name'] ?: '#' . $id) . '</strong></a>'
                . ($label['complete'] ? '' : ' <span class="description">' . esc_html__('(incomplete)', 'taxmod-label') . '</span>') . '</td>'
                . '<td>' . esc_html($label['width'] > 0 ? ListPage::number($label['width']) . ' × ' . ListPage::number($label['height']) . ' mm' . ($label['key'] === '' ? '' : ' · ' . $label['key']) : '—') . '</td>'
                . '<td>' . esc_html(implode(', ', $used) ?: '—') . '</td>'
                . '<td class="taxmod-right taxmod-nowrap">'
                . ListPage::iconLink(ListPage::ICON_COPY, __('Copy', 'taxmod-label'), self::url(['kopie' => $id])) . ' '
                // Nacht-Review 12.12., Nr. 13: a label still in use keeps its bin — grey, with the reason.
                . ($used === [] ? $this->removeDialog($id, (string) $label['name'])
                    : ListPage::iconButton(ListPage::ICON_DELETE, __('Delete', 'taxmod-label'), disabled: sprintf(/* translators: %s: what prints with the label */ __('Cannot delete: the label is still used by %s.', 'taxmod-label'), implode(', ', $used)))) . ' '
                . ListPage::iconButton('visibility', __('Open', 'taxmod-label'), $link) . '</td></tr>';
        }
        if ($body === '') {
            $body = '<tr class="no-items"><td class="colspanchange" colspan="6">' . esc_html__('No labels yet.', 'taxmod-label') . '</td></tr>';
        }
        $categories = $service->records()['categories'];
        $new        = [$service->records()['root'] => __('without category', 'taxmod-label')] + $categories;

        // D-1500: «Neues Etikett» stands in the list's one bar, not in a row of its own above it.
        $create = '<div class="alignleft actions"><form method="get" action="' . esc_url(admin_url('admin.php')) . '">'
            . '<input type="hidden" name="page" value="taxmod-lager-modul"><input type="hidden" name="module" value="' . esc_attr(self::SLUG) . '">'
            . '<label>' . esc_html__('Category', 'taxmod-label') . ' ' . SelectMarkup::of('neu', $new, null, false) . '</label> '
            // Nacht-Review 12.12., D2 (D-1683): no blue button in a bar.
            . ListPage::button(__('New label', 'taxmod-label')) . '</form></div>';

        // Design-Crawl 09.12. (D-1665): the page kind «Liste» — frame, head with count, one bar, one table.
        return Screen::list(__('Labels', 'taxmod-label'), [[
            'notice' => $this->notice($labels),
            'kinds'  => __('Labels', 'taxmod-label'),
            'count'  => count($labels),
            'bar'    => Bar::bulk(self::FORM, self::ACTION, self::bulkChoices(), sprintf(/* translators: %d: number of labels */ _n('%d label', '%d labels', count($labels), 'taxmod-label'), count($labels)), $create, false, route: self::ACTION),
            'table'  => Table::list([[__('Category', 'taxmod-label'), '14em'], [__('Label', 'taxmod-label'), ''], [__('Size', 'taxmod-label'), '14em'], [__('Used by', 'taxmod-label'), '']], $body),
        ]], '', (string) TAXMOD_LABEL_VERSION, __('Logistics', 'taxmod-label'));
    }

    private function removeDialog(int $id, string $name): string
    {
        $body = '<p>' . esc_html(sprintf(/* translators: %s: label name */ __('Delete «%s»? It also disappears from the rolls that allow it.', 'taxmod-label'), $name)) . '</p>';

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="id" value="' . esc_attr((string) $id) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-label-remove-' . $id, __('Delete', 'taxmod-label'), __('Delete label', 'taxmod-label'), $body, 'do', 'remove', __('Delete', 'taxmod-label'), '', ListPage::ICON_DELETE)
            . '</form>';
    }

    /**
     * The editor's frame; editor.js fills it. Everything the script shows in words comes from here or from wp.i18n (AR-2).
     *
     * @param array<string, mixed> $label
     * @param array<string, mixed> $catalog
     */
    private function editor(array $label, array $catalog): string
    {
        $setup = [
            'label'      => $label,
            'categories' => $catalog['categories'],
            'rolls'      => $catalog['rolls'],
            'printers'   => $catalog['printers'],
            'rest'       => esc_url_raw(rest_url(EditorRoutes::NAMESPACE)),
            'nonce'      => wp_create_nonce('wp_rest'),
            'list'       => self::url(),
            'open'       => self::url(['etikett' => '']),
        ];
        $title = (int) $label['id'] > 0 ? (string) $label['name'] : __('New label', 'taxmod-label');

        return $this->framed((int) $label['id'], $title . ((int) $label['id'] > 0 ? ' · #' . $label['id'] : ''), '<div id="taxmod-label-editor" class="taxmod-label-editor" data-setup="' . esc_attr((string) wp_json_encode($setup, JSON_UNESCAPED_UNICODE)) . '">'
            . '<noscript><p>' . esc_html__('The editor needs JavaScript.', 'taxmod-label') . '</p></noscript></div>');
    }

    /**
     * What the last act did: the deleted labels by name, the copies linked, and what a bulk action left standing, each with its
     * reason (no silent refusal).
     *
     * @param array<int, array<string, mixed>> $labels
     */
    private function notice(array $labels): string
    {
        $removed = rawurldecode(sanitize_text_field(wp_unslash((string) ($_GET['entfernt'] ?? ''))));
        $refused = rawurldecode(sanitize_text_field(wp_unslash((string) ($_GET['nicht'] ?? ''))));
        $copies  = array_values(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) ($_GET['kopiert'] ?? '')))))));
        $html    = '';
        if ($removed !== '') {
            $html .= '<div class="notice notice-success"><p>' . esc_html(sprintf(/* translators: %s: label name(s) */ __('«%s» deleted.', 'taxmod-label'), $removed)) . '</p></div>';
        }
        if ($copies !== []) {
            $links = array_map(static fn (int $id): string => '<a href="' . esc_url(self::url(['etikett' => $id])) . '">' . esc_html((string) ($labels[$id]['name'] ?? '#' . $id)) . '</a>', $copies);
            $html .= '<div class="notice notice-success"><p>' . esc_html__('Copied:', 'taxmod-label') . ' ' . implode(', ', $links) . '</p></div>';
        }
        if ($refused !== '') {
            $words = sanitize_key((string) ($_GET['was'] ?? '')) === self::BULK_COPY ? __('Not copied:', 'taxmod-label') : __('Not deleted:', 'taxmod-label');
            $html .= '<div class="notice notice-warning"><p>' . esc_html($words . ' ' . $refused) . '</p></div>';
        }

        return $html;
    }

    /** Design-Crawl 09.12. (D-1665): one label as the page kind «Satz» — the frame, its head and the way back to the list. */
    private function framed(int $label, string $name, string $details): string
    {
        return Screen::record(__('Label', 'taxmod-label'), [
            'kind'      => __('Label', 'taxmod-label'),
            'name'      => $name,
            'back'      => self::url(),
            'backLabel' => __('Labels', 'taxmod-label'),
            // Stefan 2026-12-18: the head every record page has — number, path, the fields `head_fields` names; a new label has none yet.
            'head'      => $label > 0 ? ['record' => $label] : [],
            'details'   => $details,
        ], (string) TAXMOD_LABEL_VERSION, __('Logistics', 'taxmod-label'));
    }
}
