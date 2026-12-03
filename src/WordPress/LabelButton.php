<?php declare(strict_types=1);

namespace TaxmodLabel\WordPress;

use Taxmod\WordPress\Draw\SelectMarkup;
use Taxmod\Core\Printing\PrintJobStatus;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Plugin as Modeller;
use Taxmod\WordPress\Printing\PrintService;
use TaxmodLabel\Core\FilledLabel;
use TaxmodLabel\Core\LabelCatalog;
use TaxmodLabel\Core\LabelContent;
use TaxmodLabel\Core\LabelError;
use TaxmodLabel\Core\LabelFormat;
use TaxmodLabel\Core\LabelProblems;
use TaxmodLabel\Core\LabelTemplate;

/**
 * «Etikett drucken» for any module: the filter {@see self::FILTER} returns a button that opens the shared dialog — choose the
 * format, then send it to the print service or open it as PDF. One button for every module, so a place, a box or a material
 * prints the same way (D-1120).
 *
 * The button brings its own form; place it outside any other form.
 *
 * ⚠️ *D-1292: moved here from the modeller. A host page that asks the filter while this module is off shows no button.*
 *
 * D-1292: a host may pass only `label` (the label record it decided on, 0: the first of `category`) and `category` (the node of
 * «Etiketten» it prints from); the dialog then offers that category's labels and the printers whose roll allows them.
 *
 * @see docs/konzept.md §7
 * @see wp-taxonomy-modeler docs/NewConcept/90-decision-log.md D-1120, D-1292, D-1494
 */
final class LabelButton
{
    /**
     * Filter: `(string $html, string $prefix 'O'|'M'|'E'|'K', int $id, string $title, string $subtitle, int $copies = 1, array $template = []): string`.
     *
     * D-1153: `$template` = `['name' => 'Platz', 'format' => ['key', 'w', 'h', 'roll'], 'layout' => JSON, 'values' => [field ⇒ text]]` —
     * the label is then drawn from that layout; `code`, `title` and `subtitle` are among its values.
     * D-1191: `'printer' => ['queue', 'roll', 'turn', 'options', 'turn_options', 'sizes', 'offset', 'line', 'name']` — the printer
     * whose roll the label fits; the job then carries its queue and the CUPS options for this label to the print service.
     * D-1192: `'choices' => [id => template]`, `'chosen' => id`, `'printers' => [id => printer + 'allows' => [template ids]]` —
     * the dialog offers the labels to choose from, the chosen one first, and the printers whose loaded roll allows it.
     * D-1160: with `'record' => id` the modeller reads the fields the layout names from that record itself; what the module
     * passes in `values` only fills what the record has no field for.
     */
    public const FILTER = 'taxmod_label_button';

    public const ACTION = 'taxmod_label_queue';

    public const NONCE = '_taxmod_label_nonce';

    /** D-1221: the dialog asks for the state of the job it sent until the service has printed it. */
    public const STATUS_ACTION = 'taxmod_label_job_status';

    /** The format a label of this kind starts with in the dialog; a kind not named here starts as a material label. */
    private const DEFAULT_FORMAT = ['O' => 'holder62', 'K' => 'roll62', 'M' => 'material62', 'E' => 'material62', 'P' => 'material62'];

    /** D-1207: the option switching the preview in the dialog off; on unless set to '0'. */
    public const PREVIEW_OPTION = 'taxmod_label_preview_in_dialog';

    /** More copies than this in one go is a typo, not a wish. */
    public const MAX_COPIES = 50;

    public static function boot(): void
    {
        add_filter(self::FILTER, static fn (mixed $html, string $prefix = '', int $id = 0, string $title = '', string $subtitle = '', int $copies = 1, array $template = []): string => self::render($prefix, $id, $title, $subtitle, $copies, $template), 20, 7);
    }

    /** Only where admin-post.php and admin-ajax.php answer (D-1187). */
    public static function wireActions(): void
    {
        add_action('admin_post_' . self::ACTION, self::handle(...));
        add_action('wp_ajax_' . self::STATUS_ACTION, self::status(...));
    }

    /** @param array<string, mixed> $template */
    public static function render(string $prefix, int $id, string $title, string $subtitle = '', int $copies = 1, array $template = []): string
    {
        if (! LabelKinds::has($prefix) || $id <= 0 || trim($title) === '' || ! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return '';
        }
        do_action(Modeller::STYLE_ACTION);

        $label    = new LabelContent($prefix . '-' . $id, $title, $subtitle);
        // Prüftor 21.11. (INF-137): a module whose print rules chose nothing says so; the dialog then names that and links to the rules.
        $noRule   = ($template['no_rule'] ?? false) === true;
        $template = self::expanded(array_diff_key($template, ['no_rule' => 1]));
        $chooser = self::chooser($label, $template);
        $filled = $chooser === null ? self::filled($label, $template) : null;
        $default = self::DEFAULT_FORMAT[$prefix] ?? 'material62';
        $options = [];
        foreach (LabelFormat::shipped() as $format) {
            $options[$format->key] = self::size($format);
        }
        $service = self::serviceIsSetUp();
        $switch = 'taxmod-label-' . strtolower($prefix) . '-' . $id;

        // His wish 2026-11-07: «vorschaubild im druckdialog nach rechts zumindest für desktop» — options left, preview right; on a
        // narrow screen the preview stays below (assets/admin.css).
        $body = self::panel(($noRule ? self::noRule() : '') . ($chooser !== null ? $chooser['html'] : ($filled === null
                ? '<label style="display:block;margin-bottom:.5em"><span style="display:block;font-weight:600">' . esc_html__('Format', 'taxmod-label') . '</span>'
                    . SelectMarkup::of('format', $options, $default, false) . '</label>'
                : '<span style="display:block;margin-bottom:.5em"><span style="display:block;font-weight:600">' . esc_html__('Vorlage', 'taxmod-label') . '</span>'
                    . esc_html(trim($filled->templateName . ' · ' . self::size($filled->format) . ($filled->printer === null ? '' : ' · ' . ($filled->printer->name !== '' ? $filled->printer->name : $filled->printer->queue)), ' ·')) . '</span>'))
            // D-1152, his word 2026-11-04: «Bei etikett druck anzahl mit aufnehmen» — the module says how many to start with.
            . '<label style="display:block;margin-bottom:.5em"><span style="display:block;font-weight:600">' . esc_html__('Anzahl', 'taxmod-label') . '</span>'
            . \Taxmod\WordPress\Draw\DialogNumber::input('copies', self::copies($copies), 1, self::MAX_COPIES) . '</label>'
            . '<span style="display:block">' . esc_html($label->code . ' · ' . $label->title . ($label->subtitle === '' ? '' : ' · ' . $label->subtitle)) . '</span>'
            . ($service ? '' : '<span class="description" style="display:block;margin-top:.5em">' . esc_html__('No print service set up: the label opens as PDF to print from the browser.', 'taxmod-label') . '</span>'),
            self::previewBox());

        $foot = ($service ? ListPage::button(__('Print', 'taxmod-label'), '', true, 'how', 'service') : '')
            . ListPage::button(__('Open as PDF', 'taxmod-label'), '', ! $service, 'how', 'pdf', attributes: ['formtarget' => '_blank']);

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . wp_nonce_field(self::ACTION, self::NONCE, true, false)
            . '<input type="hidden" name="code" value="' . esc_attr($label->code) . '">'
            . '<input type="hidden" name="title" value="' . esc_attr($label->title) . '">'
            . '<input type="hidden" name="subtitle" value="' . esc_attr($label->subtitle) . '">'
            . ($filled === null ? '' : '<input type="hidden" name="document" value="' . esc_attr($filled->toJson()) . '">')
            . ($chooser === null ? '' : $chooser['hidden'])
            . \Taxmod\Core\Renderer\DialogMarkup::of(
                $switch,
                // D-1230: the printer instead of the word, in every module that asks for this button.
                ListPage::icon(ListPage::ICON_PRINT, __('Etikett drucken', 'taxmod-label')),
                esc_html__('Print a label', 'taxmod-label'),
                '<span class="taxmod-dialog-body" style="display:block;padding:.75em 1em;white-space:normal;text-align:left">' . $body . '</span>',
                $foot,
                // Live-Check 7 (21.11.2026): the opener is a square like every other row button (D-1511 rule 3), 51 px were 32.
                'button taxmod-square taxmod-dialog-open',
                '',
                __('Cancel', 'taxmod-label')
            )
            . '</form>'
            . self::sendScript();
    }

    /** admin-post: capability, nonce, validate, then queue for the service or hand out the PDF. */
    public static function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            self::fail(esc_html__('You cannot print labels.', 'taxmod-label'), 403, ['taxmod_ajax' => $_POST['taxmod_ajax'] ?? '']);
        }
        // A page open longer than a nonce lives (or one from before a new login) answers in words, not with WordPress's HTML
        // page the dialog cannot read, and hands over a fresh nonce so the dialog sends the same job once more by itself.
        if (! empty($_POST['taxmod_ajax']) && wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST[self::NONCE] ?? ''))), self::ACTION) === false) {
            wp_send_json_error(['message' => __('This page is out of date. Reload it and print again.', 'taxmod-label'), 'nonce' => wp_create_nonce(self::ACTION)], 403);
        }
        check_admin_referer(self::ACTION, self::NONCE);

        $post = wp_unslash($_POST);
        $copies = self::copies((int) ($post['copies'] ?? 1));

        // D-1192: the label and the printer chosen in the dialog; a printer whose roll does not allow the label is refused.
        if (isset($post['choice'])) {
            $choice   = absint($post['choice']);
            $posted   = ((array) ($post['documents'] ?? []))[$choice] ?? null;
            // The dialog of a label from the catalog posts no document: it is filled here, from the catalog it was drawn from.
            $catalog  = $posted === null ? self::catalog() : null;
            $document = $posted === null ? self::documentOf($catalog, $choice, $post) : json_decode((string) $posted, true);
            $printer  = (string) ($post['printer'] ?? '');
            if (! is_array($document)) {
                self::fail(esc_html__('Unknown label.', 'taxmod-label'), 400, $post ?? []);
            }
            if ($printer !== '') {
                $raw = $posted === null ? self::printerOf($catalog, absint($printer), $choice)
                    : json_decode((string) (((array) ($post['printers'] ?? []))[absint($printer)] ?? ''), true);
                if (! is_array($raw) || ! in_array($choice, array_map('intval', (array) ($raw['allows'] ?? [])), true)) {
                    self::fail(esc_html__('This printer has no roll for this label.', 'taxmod-label'), 400, $post ?? []);
                }
                $document['printer'] = $raw;
            }
            // D-1199: the text chosen for the variant field, as the dialog showed it for this label.
            $field = (string) ($post['variant_field'] ?? '');
            $texts = (array) (((array) ($post['variants'] ?? []))[$choice] ?? []);
            if (preg_match('/^[a-z0-9_]{1,32}$/', $field) === 1 && isset($post['variant']) && array_key_exists((string) $post['variant'], $texts)) {
                $document['values'] = (is_array($document['values'] ?? null) ? $document['values'] : []);
                $document['values'][$field] = sanitize_text_field((string) $texts[(string) $post['variant']]);
            }
            // The record's own words for the fields the layout names, read now (see chooser()); they win, as in filled().
            $record = absint($post['record'] ?? 0);
            if ($record > 0) {
                $fields = self::layoutFields((array) ($document['layout'] ?? []));
                $document['values'] = self::recordValues($record, $fields)['values'] + (is_array($document['values'] ?? null) ? $document['values'] : []);
            }
            $post['document'] = (string) json_encode($document);
        }

        // D-1153: a label from a template brings its own size and layout.
        if (is_string($post['document'] ?? null) && $post['document'] !== '') {
            try {
                $filled = FilledLabel::fromJson($post['document']);
            } catch (\InvalidArgumentException $e) {
                self::fail(esc_html($e->getMessage()), 400, $post ?? []);
            }
            $label = LabelPrint::labelFrom($filled->values);
            if ($label === null) {
                self::fail(esc_html__('A label needs a known format, a code like O-123 and a title.', 'taxmod-label'), 400, $post ?? []);
            }
            if (($post['how'] ?? '') === 'service' && self::serviceIsSetUp()) {
                $id = self::queue($filled, $label, $copies, $post);
                self::answerQueued($post, $id);
                wp_safe_redirect(add_query_arg('taxmod_label_job', $id, wp_get_referer() ?: admin_url('admin.php')));
                exit;
            }
            $one = [['label' => $label, 'copies' => $copies, 'filled' => $filled]];
            self::sendPdf(self::drawn(static fn (): string => LabelRender::run($one, LabelRender::TO_PDF, ! empty($post['preview']))['pdf'] ?? '', $post), $label->code);
        }

        $formats = LabelFormat::shipped();
        $format = $formats[sanitize_key((string) ($post['format'] ?? ''))] ?? null;
        $label = LabelPrint::labelFrom($post);
        if ($format === null || $label === null) {
            self::fail(esc_html__('A label needs a known format, a code like O-123 and a title.', 'taxmod-label'), 400, $post ?? []);
        }

        $one = [['label' => $label, 'copies' => $copies, 'format' => $format]];
        if (($post['how'] ?? '') === 'service' && self::serviceIsSetUp()) {
            $id = (int) self::drawn(static fn (): string => (string) (LabelRender::run($one, LabelRender::TO_SERVICE)['jobs'][0] ?? 0), $post);
            self::answerQueued($post, $id);
            wp_safe_redirect(add_query_arg('taxmod_label_job', $id, wp_get_referer() ?: admin_url('admin.php')));
            exit;
        }

        self::sendPdf(self::drawn(static fn (): string => LabelRender::run($one, LabelRender::TO_PDF)['pdf'] ?? '', $post), $label->code);
    }

    /**
     * D-1294: the label drawn here, all copies as pages, and handed to the modeller's print jobs with the printer's queue and
     * options — the print service prints the PDF as it is.
     *
     * @param array<string, mixed>                             $post
     */
    public static function queue(FilledLabel $filled, LabelContent $label, int $copies, array $post = []): int
    {
        // D-1439: through the one render path; the pictures come from the layout there.
        return (int) self::drawn(static fn (): string => (string) (LabelRender::run([['label' => $label, 'copies' => $copies, 'filled' => $filled]], LabelRender::TO_SERVICE)['jobs'][0] ?? 0), $post);
    }

    /**
     * A label that cannot be printed as it stands (a code too small to scan, a value a code cannot take) is refused with every
     * reason, never printed half-right.
     *
     * @param \Closure(): string    $draw
     * @param array<string, mixed> $post
     */
    private static function drawn(\Closure $draw, array $post): string
    {
        try {
            return $draw();
        } catch (LabelProblems $e) {
            self::fail(esc_html(implode(' ', array_map(static fn (array $p): string => $p['text'], ProblemWords::list($e->problems)))), 400, $post);
        }
    }

    /**
     * D-1292: a host that names only the label it decided on (and its category) gets the dialog built here: that category's labels,
     * the chosen one first, and the printers whose loaded roll allows them. A host that passes a whole template keeps it.
     *
     * @param array<string, mixed> $template
     * @return array<string, mixed>
     */
    public static function expanded(array $template): array
    {
        if (! isset($template['label']) && ! isset($template['category'])) {
            return $template;
        }
        try {
            $catalog = (new LabelService())->dialogCatalog();
        } catch (LabelError) {
            return [];
        }
        $category = absint($template['category'] ?? 0);
        $wanted   = absint($template['label'] ?? 0);
        $chosen   = $category > 0 ? $catalog->preferredIn($category, $wanted) : $wanted;
        $more     = array_diff_key($template, ['label' => 1, 'category' => 1, 'contents' => 1]);
        $contents = is_array($template['contents'] ?? null) ? $template['contents'] : [];

        return $chosen > 0 ? $catalog->dialog($chosen, $more, $contents) : [];
    }

    private static function serviceIsSetUp(): bool
    {
        return class_exists(PrintService::class) && PrintService::isSetUp();
    }

    /** «62 × 30 mm» */
    public static function size(LabelFormat $format): string
    {
        $mm = static fn (float $v): string => ListPage::number($v, 1);

        return $mm($format->widthMm) . ' × ' . $mm($format->heightMm) . ' mm';
    }

    /**
     * His word 2026-11-06: «lädt er danach die seite neu nur um eine meldung anzuzeigen … wäre auch gut wenn er deswegen die seite
     * nicht neuladen muss» — a print sent from the dialog's script is answered with the message alone.
     *
     * @param array<string, mixed> $post
     */
    private static function answerQueued(array $post, int $job): void
    {
        if (! empty($post['taxmod_ajax'])) {
            wp_send_json_success(['message' => sprintf(/* translators: %d: job number */ __('Job %d is waiting for the print service.', 'taxmod-label'), $job), 'job' => $job]);
        }
    }

    /**
     * D-1221, his word 2026-11-07: «gedruckt ist es schon» while the page still said the job was waiting — admin-ajax: capability,
     * nonce, then the state of one job and the message to show once it has an end.
     */
    public static function status(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error(['message' => __('You cannot print labels.', 'taxmod-label')], 403);
        }
        check_ajax_referer(self::ACTION, self::NONCE);

        $job   = absint(wp_unslash($_POST['job'] ?? 0));
        $door  = ModelDoor::shared();
        $found = $job > 0 && method_exists($door, 'printStatus') ? $door->printStatus($job) : null;
        if ($found === null) {
            wp_send_json_error(['message' => __('The print job is gone.', 'taxmod-label')], 404);
        }

        [$state, $note] = $found;
        $message = match ($state) {
            PrintJobStatus::Printed   => sprintf(/* translators: %d: job number */ __('Job %d is printed.', 'taxmod-label'), $job),
            PrintJobStatus::Failed    => sprintf(/* translators: 1: job number, 2: what the service said */ __('Job %1$d failed: %2$s', 'taxmod-label'), $job, $note),
            PrintJobStatus::Cancelled => sprintf(/* translators: %d: job number */ __('Job %d was cancelled.', 'taxmod-label'), $job),
            default                   => '',
        };
        // D-1234: while CUPS holds it, what CUPS says — shown, and the dialog keeps watching.
        $waiting = $state === PrintJobStatus::Sent && $note !== '' ? sprintf(/* translators: 1: job number, 2: what CUPS said */ __('Job %1$d at the printer: %2$s', 'taxmod-label'), $job, $note) : '';
        wp_send_json_success(['status' => $state->value, 'done' => $message !== '', 'ok' => $state === PrintJobStatus::Printed, 'message' => $message, 'waiting' => $waiting]);
    }

    /** @param array<string, mixed> $post */
    private static function fail(string $message, int $status, array $post): never
    {
        if (! empty($post['taxmod_ajax'])) {
            wp_send_json_error(['message' => wp_strip_all_tags($message)], $status);
        }
        wp_die($message, '', ['response' => $status]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the caller.
    }

    private static function sendPdf(string $pdf, string $code): never
    {
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . sanitize_file_name('label-' . $code . '.pdf') . '"');
        header('Content-Length: ' . (string) strlen($pdf));
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF, not HTML.
        exit;
    }

    /**
     * D-1153: the module's template filled with this label's values, or null for the fixed layout of the chosen format.
     *
     * @param array<string, mixed> $template
     */
    public static function filled(LabelContent $label, array $template): ?FilledLabel
    {
        if ($template === []) {
            return null;
        }
        $values = LabelTemplate::valuesOf($label);
        $record = (int) ($template['record'] ?? 0);
        if ($record > 0) {
            $layout = json_decode((string) ($template['layout'] ?? ''), true);
            $fields = is_array($layout) ? self::layoutFields($layout) : [];
            $values = self::recordValues($record, $fields)['values'] + $values;
        }
        foreach (is_array($template['values'] ?? null) ? $template['values'] : [] as $field => $value) {
            if (is_scalar($value) && ! isset($values[(string) $field])) {
                $values[(string) $field] = sanitize_text_field((string) $value);
            }
        }
        try {
            return FilledLabel::fromJson((string) json_encode([
                'format'   => $template['format'] ?? [],
                'layout'   => json_decode((string) ($template['layout'] ?? ''), true),
                'values'   => $values,
                'template' => (string) ($template['name'] ?? ''),
                'printer'  => is_array($template['printer'] ?? null) ? $template['printer'] : null,
            ]));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @var array<int, string> label id ⇒ its word in the dialog's choice, '' for one that cannot be filled; per request */
    private static array $words = [];

    private static ?LabelCatalog $catalog = null;

    /** The labels as this person's dialogs offer them (D-1502), read once per request; null while the model has none. */
    private static function catalog(): ?LabelCatalog
    {
        try {
            return self::$catalog ??= (new LabelService())->dialogCatalog();
        } catch (LabelError) {
            return null;
        }
    }

    /**
     * D-1494: whether a dialog offers the catalog's own labels and printers, each label with the same values — then the server can fill
     * the chosen one itself. A host that brings a template of its own (D-1153) keeps posting its documents.
     *
     * @param array<mixed>         $choices
     * @param array<string, mixed> $template
     */
    private static function isOfCatalog(array $choices, array $template): bool
    {
        $catalog = self::catalog();
        if ($catalog === null || ($template['printers'] ?? null) !== $catalog->printerList()) {
            return false;
        }
        $values = $template['values'] ?? [];
        foreach ($choices as $id => $choice) {
            $own = $catalog->get((int) $id);
            if ($own === null || ! is_array($choice) || isset($choice['printer']) || ($choice['values'] ?? []) !== $values
                || ($choice['name'] ?? null) !== $own['name'] || ($choice['format'] ?? null) !== $own['format'] || ($choice['layout'] ?? null) !== $own['layout']) {
                return false;
            }
        }

        return true;
    }

    /**
     * D-1494: the document of a label of the catalog, filled as {@see chooser()} did while it still posted one: the code, title and
     * subtitle the dialog names, then the module's values for what those leave open.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null
     */
    private static function documentOf(?LabelCatalog $catalog, int $choice, array $post): ?array
    {
        $own = $catalog?->get($choice);
        if ($own === null) {
            return null;
        }
        $fields = array_values((array) ($post['value_fields'] ?? []));
        $texts  = array_values((array) ($post['value_texts'] ?? []));
        $values = [];
        foreach ($fields as $at => $field) {
            if (is_scalar($field) && is_scalar($texts[$at] ?? null)) {
                $values[(string) $field] = (string) $texts[$at];
            }
        }
        $text   = static fn (string $key): string => is_scalar($post[$key] ?? null) ? (string) $post[$key] : '';
        $filled = self::filled(new LabelContent($text('code'), $text('title'), $text('subtitle')), LabelCatalog::forButton(array_diff_key($own, ['printer' => 1]), ['values' => $values]));

        return $filled === null ? null : json_decode($filled->toJson(), true);
    }

    /**
     * D-1494: the printer a dialog of catalog labels chose, read from the catalog as this person sees it — so a printer outside
     * their workplace (D-1502) is none, and so is one whose loaded roll does not allow the label (D-1192).
     *
     * @return array<string, mixed>|null
     */
    private static function printerOf(?LabelCatalog $catalog, int $printer, int $choice): ?array
    {
        $own = $catalog?->printerList()[$printer] ?? null;

        return is_array($own) && in_array($choice, array_map('intval', (array) ($own['allows'] ?? [])), true) ? $own : null;
    }

    /**
     * The dialog's two halves — the choices left, the preview right (his wish 2026-11-07), below on a narrow screen.
     *
     * @param string $options escaped HTML
     * @param string $preview escaped HTML, from {@see self::previewBox()}
     */
    private static function panel(string $options, string $preview): string
    {
        return '<span class="taxmod-label-dialog"><span class="taxmod-label-dialog-options">' . $options . '</span>' . $preview . '</span>';
    }

    /**
     * D-1192: the printer of this dialog — the first one whose loaded roll allows the label chosen; «Ohne Drucker» opens the
     * PDF as before. D-1517: without a label (a postage picture fits any roll) every printer is offered, the first chosen —
     * the workplace's default printer stands first (D-1502).
     *
     * @param array<int, array<string, mixed>> $printers id ⇒ printer, with `allows` (label ids) where a label is chosen
     */
    private static function printerField(array $printers, ?int $label = null): string
    {
        $options = '<option value="" data-allows="*">' . esc_html__('Ohne Drucker (wie bisher)', 'taxmod-label') . '</option>';
        $first   = true;
        foreach ($printers as $id => $printer) {
            $allows  = $label === null ? [] : array_map('intval', (array) ($printer['allows'] ?? []));
            $pick    = $first && ($label === null || in_array($label, $allows, true));
            $first   = $first && ! $pick;
            $options .= '<option value="' . (int) $id . '" data-allows="' . esc_attr($label === null ? '*' : implode(' ', $allows)) . '"' . ($pick ? ' selected' : '') . '>'
                . esc_html(trim((string) ($printer['name'] ?? '') . ' · ' . (string) ($printer['roll_name'] ?? ''), ' ·')) . '</option>';
        }

        return '<label style="display:block;margin-bottom:.5em"><span style="display:block;font-weight:600">' . esc_html__('Drucker', 'taxmod-label') . '</span>'
            . '<select name="printer" data-taxmod-label-printer>' . $options . '</select></label>';
    }

    /**
     * D-1517 (Stefan 20.11. 18:28 «eigentlich müsste ja der Druckdialog kommen … der Drucker … mit der Voransicht»): this dialog for
     * a postage label — the printer choice and the preview as for any label; the label is the picture the browser cropped, so
     * there is no template to choose. Drawn open; label62.js puts the picture into the preview and sends on «Drucken».
     *
     * @param array<int, array<string, mixed>> $printers the workplace's printers, its default first (LabelCatalog::at)
     */
    public static function postageDialog(array $printers, string $title = '', string $caption = ''): string
    {
        // Prüftor Check 59: a picture of another module (D-1595, the insert) names itself; without a title it is the postage label.
        $heading = $title !== '' ? sprintf(__('%s drucken', 'taxmod-label'), $title) : __('Porto-Etikett drucken', 'taxmod-label');
        $text    = $title === '' ? __('62-mm-Etikett, 100 mm lang, so groß wie die Marke passt. Ohne Drucker druckt der Browser.', 'taxmod-label')
            : ($caption !== '' ? $caption : __('Das Bild, so groß wie es aufs Etikett passt. Ohne Drucker druckt der Browser.', 'taxmod-label'));
        $options = self::printerField($printers)
            . '<span class="description" style="display:block">' . esc_html($text) . '</span>';
        $foot = ListPage::button(__('Drucken', 'taxmod-label'), primary: true, attributes: ['data-taxmod-label62-send' => ''], action: 'label62-send');

        return \Taxmod\Core\Renderer\DialogMarkup::of(
            'taxmod-label62-dialog',
            '',
            esc_html($heading),
            '<span class="taxmod-dialog-body" style="display:block;padding:.75em 1em;white-space:normal;text-align:left">' . self::panel($options, self::previewBox(true)) . '</span>',
            $foot,
            'hidden',
            '',
            __('Cancel', 'taxmod-label'),
            true
        );
    }

    /**
     * D-1192: the label and printer chosen in the dialog — one select each, the chosen label first, the printers its roll allows.
     * Every label is filled here, so what prints is what the dialog showed; a small script keeps the printer list to the label.
     *
     * @param array<string, mixed> $template
     * @return array{html: string, hidden: string}|null
     */
    private static function chooser(LabelContent $label, array $template): ?array
    {
        $choices = is_array($template['choices'] ?? null) ? $template['choices'] : [];
        if ($choices === []) {
            return null;
        }
        $chosen   = (int) ($template['chosen'] ?? array_key_first($choices));
        $labels   = [];
        // ⚠️ *His wish 2026-11-06 «druck button pro positon»: a list draws one dialog per row, so the record's own words are read
        // when the label is printed, not when the dialog is drawn — no query per row (CD-7).*
        $record   = absint($template['record'] ?? 0);
        $hidden   = $record > 0 ? '<input type="hidden" name="record" value="' . $record . '">' : '';
        // D-1494: a list draws this dialog once per row. Labels that are the catalog's own are filled when one is printed
        // ({@see documentOf()}), so a row carries what is its own — code, title, the module's values — and no document.
        $light = self::isOfCatalog($choices, $template);
        if ($light) {
            foreach (is_array($template['values'] ?? null) ? $template['values'] : [] as $field => $value) {
                if (is_scalar($value)) {
                    $hidden .= '<input type="hidden" name="value_fields[]" value="' . esc_attr((string) $field) . '"><input type="hidden" name="value_texts[]" value="' . esc_attr((string) $value) . '">';
                }
            }
        }
        foreach ($choices as $id => $choice) {
            $word = $light && array_key_exists((int) $id, self::$words) ? self::$words[(int) $id] : null;
            if ($word === null) {
                $filled = is_array($choice) ? self::filled($label, array_merge($choice, ['record' => 0])) : null;
                $word   = $filled === null ? '' : trim($filled->templateName . ' · ' . self::size($filled->format), ' ·');
                if ($light) {
                    self::$words[(int) $id] = $word;
                } elseif ($filled !== null) {
                    $hidden .= '<input type="hidden" name="documents[' . (int) $id . ']" value="' . esc_attr($filled->toJson()) . '">';
                }
            }
            if ($word === '') {
                continue;
            }
            $labels[(int) $id] = $word;
            // D-1199: the texts a label may print in one of its fields, one per choice in the dialog — the module fills them.
            foreach (self::variantsOf($choice) as $key => $variant) {
                $hidden .= '<input type="hidden" name="variants[' . (int) $id . '][' . esc_attr($key) . ']" value="' . esc_attr($variant['text']) . '">';
            }
        }
        if ($labels === []) {
            return null;
        }

        $printers = is_array($template['printers'] ?? null) ? $template['printers'] : [];
        foreach ($light ? [] : $printers as $id => $printer) {
            $hidden .= '<input type="hidden" name="printers[' . (int) $id . ']" value="' . esc_attr((string) json_encode($printer)) . '">';
        }

        $html = self::wrongRoll(is_array($choices[$chosen] ?? null) ? $choices[$chosen] : [], $chosen, $printers)
            . '<label style="display:block;margin-bottom:.5em"><span style="display:block;font-weight:600">' . esc_html__('Etikett', 'taxmod-label') . '</span>'
            . SelectMarkup::of('choice', $labels, (string) $chosen, false, attributes: ['data-taxmod-label-choice' => ''])
            // D-1284: the module says where the preselected label comes from (a Bauform, a group), shown beneath the choice.
            . self::origin($template)
            . '</label>'
            . self::printerField($printers, $chosen)
            . self::variantChooser($template)
            . self::chooserScript();

        return ['html' => $html, 'hidden' => $hidden];
    }

    /**
     * D-1565: no printer here holds a roll for the chosen label — the same notice as «Keine Druckregel greift», naming the roll it
     * needs and those loaded, with the way to «Rolle wechseln». Nothing waits for the roll.
     *
     * @param array<string, mixed>             $choice
     * @param array<int, array<string, mixed>> $printers
     */
    private static function wrongRoll(array $choice, int $chosen, array $printers): string
    {
        $needs = array_values(array_filter(array_map('strval', is_array($choice['rolls'] ?? null) ? $choice['rolls'] : [])));
        if ($printers === [] || $needs === []) {
            return '';
        }
        $loaded = [];
        foreach ($printers as $printer) {
            if (in_array($chosen, array_map('intval', (array) ($printer['allows'] ?? [])), true)) {
                return '';
            }
            $loaded[] = trim((string) ($printer['roll_name'] ?? ''));
        }

        return wp_get_admin_notice(esc_html(sprintf(
            /* translators: 1: label, 2: roll(s) it needs, 3: roll(s) loaded */
            __('«%1$s» braucht Rolle %2$s, eingelegt: %3$s.', 'taxmod-label'),
            (string) ($choice['name'] ?? '#' . $chosen),
            implode(' / ', $needs),
            implode(', ', array_unique(array_filter($loaded))) ?: '—'
        )) . ' ' . self::link(Admin\PrintersPage::url(), __('Rolle wechseln', 'taxmod-label')), ['type' => 'warning', 'additional_classes' => ['inline']]);
    }

    /**
     * D-1680/D-1682: a link into another page of Taxmod opens that menu area's tab (↗), one in the same area stays in the tab —
     * decided by the modeller's link block; without it (an older modeller) the link stays in the tab.
     */
    private static function link(string $url, string $label): string
    {
        return class_exists(\Taxmod\WordPress\Admin\Link::class)
            ? \Taxmod\WordPress\Admin\Link::to($url, $label)
            : '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    /** No print rule holds: WordPress's own notice, with the way to the rules (Prüftor 21.11., INF-137). */
    private static function noRule(): string
    {
        return wp_get_admin_notice(esc_html__('Keine Druckregel greift.', 'taxmod-label') . ' ' . self::link(Admin\PrintRulesSetup::url(), __('Druckregeln', 'taxmod-label')), ['type' => 'warning', 'additional_classes' => ['inline']]);
    }

    /**
     * D-1284, D-1519: where the preselected label comes from, beneath the choice; a print rule links to itself, so «why this label»
     * is one click away.
     *
     * @param array<string, mixed> $template
     */
    private static function origin(array $template): string
    {
        $text = trim((string) ($template['origin'] ?? ''));
        $rule = (int) ($template['rule'] ?? 0);
        if ($text === '') {
            return '';
        }

        return '<span class="description" style="display:block">' . ($rule > 0
            ? self::link(Admin\PrintRulesSetup::url($rule), $text)
            : esc_html($text)) . '</span>';
    }

    /**
     * D-1199: `variants` = {field, label, chosen, options: {key: {name, text}}} — what a module offers to print in one field.
     *
     * @param mixed $template
     * @return array<string, array{name: string, text: string}>
     */
    private static function variantsOf(mixed $template): array
    {
        $options = is_array($template) && is_array($template['variants']['options'] ?? null) ? $template['variants']['options'] : [];
        $out     = [];
        foreach ($options as $key => $option) {
            if (is_array($option) && preg_match('/^[a-z0-9_]{0,32}$/', (string) $key) === 1) {
                $out[(string) $key] = ['name' => (string) ($option['name'] ?? $key), 'text' => (string) ($option['text'] ?? '')];
            }
        }

        return $out;
    }

    /**
     * D-1199, his choice «Auswahl im Druckdialog»: one select for what the label prints in its variant field, preselected as the
     * module says; nothing where no label offers one.
     *
     * @param array<string, mixed> $template
     */
    private static function variantChooser(array $template): string
    {
        $options = self::variantsOf($template);
        $field   = (string) ($template['variants']['field'] ?? '');
        if ($options === [] || preg_match('/^[a-z0-9_]{1,32}$/', $field) !== 1) {
            return '';
        }
        $chosen = (string) ($template['variants']['chosen'] ?? array_key_first($options));
        $words  = array_map(static fn (array $option): string => (string) $option['name'], $options);

        return '<input type="hidden" name="variant_field" value="' . esc_attr($field) . '">'
            . '<label style="display:block;margin-bottom:.5em"><span style="display:block;font-weight:600">' . esc_html((string) ($template['variants']['label'] ?? $field)) . '</span>'
            . SelectMarkup::of('variant', $words, $chosen, false) . '</label>';
    }

    /**
     * Once per page: «Print» sends the form in the background, closes the dialog and hands the answer to the page's message
     * place as the event `taxmod:message` ({text, ok}); a page without one (nobody cancels the event) shows the shared
     * `taxmod-toast`. Without the script the form posts and the page comes back as before.
     */
    private static function sendScript(): string
    {
        static $done = false;
        if ($done) {
            return '';
        }
        $done = true;

        return '<script>(function(){function toast(t,ok){document.querySelectorAll(".taxmod-toast").forEach(function(o){o.parentNode.removeChild(o);});'
            . 'var d=document.createElement("div");d.className="taxmod-toast "+(ok?"taxmod-toast-ok":"taxmod-toast-bad");d.setAttribute("role","status");d.textContent=t;document.body.appendChild(d);}'
            . 'function say(t,ok){var ev=new CustomEvent("taxmod:message",{detail:{text:t,ok:ok},cancelable:true});if(document.dispatchEvent(ev)){toast(t,ok);}}'
            . 'function watch(f,job,n){if(n>=200){return;}setTimeout(function(){var d=new FormData();d.append("action",' . wp_json_encode(self::STATUS_ACTION) . ');d.append("job",job);'
            . 'var nn=f.querySelector("input[name=' . self::NONCE . ']");if(nn){d.append(' . wp_json_encode(self::NONCE) . ',nn.value);}'
            . 'fetch(' . wp_json_encode(admin_url('admin-ajax.php')) . ',{method:"POST",body:d,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(j){'
            . 'if(!j||!j.success){return;}if(j.data.done){say(j.data.message,!!j.data.ok);return;}if(j.data.waiting&&j.data.waiting!==f.dataset.waiting){f.dataset.waiting=j.data.waiting;say(j.data.waiting,false);}watch(f,job,n+1);}).catch(function(){});},3000);}'
            . 'function send(f,b,data,again){var st=0;'
            . 'fetch(f.getAttribute("action"),{method:"POST",body:data,credentials:"same-origin"}).then(function(r){st=r.status;return r.json();}).then(function(j){'
            . 'if(j&&!j.success&&j.data&&j.data.nonce&&again){document.querySelectorAll("input[name=' . self::NONCE . ']").forEach(function(n){n.value=j.data.nonce;});data.set(' . wp_json_encode(self::NONCE) . ',j.data.nonce);send(f,b,data,false);return;}'
            . 'say((j&&j.data&&j.data.message)||' . wp_json_encode(__('The label could not be printed.', 'taxmod-label')) . ',!!(j&&j.success));'
            . 'if(j&&j.success){var sw=f.querySelector(".taxmod-dialog-switch");if(sw){sw.checked=false;}if(j.data.job){watch(f,j.data.job,0);}}b.disabled=false;})'
            . '.catch(function(){say(' . wp_json_encode(__('The label could not be printed.', 'taxmod-label')) . '+(st?" (HTTP "+st+")":""),false);b.disabled=false;});}'
            . 'document.addEventListener("submit",function(e){var f=e.target,b=e.submitter;if(!f||!b||b.name!=="how"||b.value!=="service"){return;}'
            . 'var a=f.querySelector("input[name=action]");if(!a||a.value!==' . wp_json_encode(self::ACTION) . '||!window.fetch||!window.FormData){return;}'
            . 'e.preventDefault();var data=new FormData(f);data.append("how","service");data.append("taxmod_ajax","1");b.disabled=true;send(f,b,data,true);},true);})();</script>';
    }

    public static function previewShown(): bool
    {
        return (string) get_option(self::PREVIEW_OPTION, '1') !== '0';
    }

    /**
     * D-1207, his wish 2026-11-06: «etiketten vorschau im druck dialog, ausschaltbar über config» — the label as it would print,
     * drawn when the dialog opens and again when a choice in it changes. The dialog posts itself as «Open as PDF» with one copy
     * and shows the answer, so the preview is the print path itself (D-1161) and a list of rows renders nothing until one opens.
     */
    private static function previewBox(bool $picture = false): string
    {
        if (! self::previewShown()) {
            return '';
        }
        // D-1517: a postage label's preview is the picture the browser cropped (label62.js fills it), not a PDF from here.
        if ($picture) {
            return '<span class="taxmod-label-dialog-preview"><span style="display:block;font-weight:600">' . esc_html__('Vorschau', 'taxmod-label') . '</span>'
                . '<span data-taxmod-label62-preview style="display:block"></span></span>';
        }

        return '<span class="taxmod-label-dialog-preview" data-taxmod-label-preview><span style="display:block;font-weight:600">' . esc_html__('Vorschau', 'taxmod-label') . '</span>'
            . '<iframe title="' . esc_attr__('Label preview', 'taxmod-label') . '" style="display:block;width:100%;height:320px;border:1px solid #c3c4c7;background:#fff"></iframe>'
            . '<span class="description" data-taxmod-label-preview-note style="display:block"></span></span>'
            . self::previewScript();
    }

    /** Once per page: fetch the dialog's own PDF (one copy) into its preview frame, on opening and on each change. */
    private static function previewScript(): string
    {
        static $done = false;
        if ($done) {
            return '';
        }
        $done = true;

        return '<script>(function(){var timers=new WeakMap();function show(f){var box=f&&f.querySelector("[data-taxmod-label-preview]");if(!box||!window.fetch||!window.FormData){return;}'
            . 'var frame=box.querySelector("iframe"),note=box.querySelector("[data-taxmod-label-preview-note]"),data=new FormData(f);data.set("how","pdf");data.set("copies","1");data.set("preview","1");note.textContent=' . wp_json_encode(__('Wird gezeichnet …', 'taxmod-label')) . ';'
            . 'fetch(f.getAttribute("action"),{method:"POST",body:data,credentials:"same-origin"}).then(function(r){var pdf=(r.headers.get("Content-Type")||"").indexOf("application/pdf")===0;return r.ok&&pdf?r.blob():Promise.reject();})'
            . '.then(function(b){if(frame.dataset.url){URL.revokeObjectURL(frame.dataset.url);}frame.dataset.url=URL.createObjectURL(b);frame.src=frame.dataset.url+"#toolbar=0&navpanes=0&view=Fit";note.textContent="";})'
            . '.catch(function(){note.textContent=' . wp_json_encode(__('Die Vorschau lässt sich nicht zeichnen.', 'taxmod-label')) . ';});}'
            . 'function later(f){clearTimeout(timers.get(f));timers.set(f,setTimeout(function(){show(f);},250));}'
            . 'document.addEventListener("change",function(e){var t=e.target,f=t&&t.form;if(!f||!f.querySelector("[data-taxmod-label-preview]")){return;}'
            . 'if(t.classList.contains("taxmod-dialog-switch")){if(t.checked){later(f);}return;}if(t.name!=="copies"){later(f);}});})();</script>';
    }

    /** Once per page: a printer whose loaded roll does not allow the chosen label cannot be picked. */
    private static function chooserScript(): string
    {
        static $done = false;
        if ($done) {
            return '';
        }
        $done = true;

        return '<script>(function(){function sync(form,pick){var l=form.querySelector("[data-taxmod-label-choice]"),p=form.querySelector("[data-taxmod-label-printer]");if(!l||!p){return;}'
            . 'var keep=null;Array.prototype.forEach.call(p.options,function(o){var a=(o.getAttribute("data-allows")||"").split(" ");o.disabled=a.indexOf("*")<0&&a.indexOf(l.value)<0;if(!o.disabled&&o.value!==""&&keep===null){keep=o;}});'
            . 'if(pick||(p.selectedOptions.length&&p.selectedOptions[0].disabled)){p.value=keep?keep.value:"";}}'
            . 'document.addEventListener("change",function(e){if(e.target.matches&&e.target.matches("[data-taxmod-label-choice]")){sync(e.target.form,true);}});'
            . 'document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll("[data-taxmod-label-choice]").forEach(function(l){sync(l.form,false);});});})();</script>';
    }

    /**
     * D-1160: the record's own words for these fields; nothing where the modeller was booted without its screen.
     *
     * @param list<string> $fields
     * @return array{values: array<string, string>, unknown: list<string>, node: int}
     */
    public static function recordValues(int $record, array $fields): array
    {
        return (new LabelService())->recordValues($record, $fields);
    }

    /** 1 … {@see self::MAX_COPIES}: what a module asked for or a person typed, held to what a printer run can mean. */
    public static function copies(int $wanted): int
    {
        return max(1, min(self::MAX_COPIES, $wanted));
    }

    /**
     * The fields a layout reads; «Widerstandswert|Kapazität» names each of them (D-1217).
     *
     * @param array<mixed> $layout
     * @return list<string>
     */
    private static function layoutFields(array $layout): array
    {
        $fields = [];
        foreach ($layout as $element) {
            $field = is_array($element) ? (string) ($element['field'] ?? $element['feld'] ?? '') : '';
            foreach (explode('|', $field) as $one) {
                if (trim($one) !== '') {
                    $fields[] = trim($one);
                }
            }
        }

        return array_values(array_unique($fields));
    }
}
