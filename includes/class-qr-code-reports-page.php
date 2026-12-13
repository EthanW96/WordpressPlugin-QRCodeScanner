<?php
require_once __DIR__ . '/class-qr-code-report-query.php';
require_once __DIR__ . '/class-qr-code-report-views.php';

/**
 * The Reports admin page: one page whose URL holds every setting.
 *
 * Changing a filter reloads the page with the new settings in the URL, so
 * "Copy link" shares exactly what is on screen. Clicking a breakdown row adds
 * it as a filter and groups one level down. The CSV export takes the same URL
 * settings and runs the same query.
 */
class QRCodeTracker_Reports_Page {

    const EXPORT_ACTION = 'qr_tracker_reports_csv';
    const LIVE_ACTION   = 'qr_tracker_reports_live';
    const FEED_SIZE     = 8;
    const BAR_MAX_DAYS  = 120; // longer ranges chart by week

    private $teams;
    private $views;

    public function __construct($teams) {
        $this->teams = $teams;
        $this->views = new QRCodeTracker_Report_Views($teams);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_post_' . self::EXPORT_ACTION, [$this, 'handle_export']);
        add_action('admin_init', [$this, 'redirect_to_canonical_url']);
        add_action('wp_ajax_' . self::LIVE_ACTION, [$this, 'handle_live']);
    }

    /**
     * Sends any Reports URL to its tidy form: the filter form submits empty
     * "Add…" fields and both source boxes, and a link someone shares should
     * read the same as the one they were sent.
     */
    public function redirect_to_canonical_url() {
        if (($_GET['page'] ?? '') !== QRCodeTracker_Report_Query::PAGE_SLUG || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || wp_doing_ajax()) {
            return;
        }
        $ours   = array_merge(['page', 'range', 'from', 'to', 'src', 'group', 'compare', 'paged', 'view'], array_keys(QRCodeTracker_Report_Query::FILTERS));
        $mine   = array_intersect_key(wp_unslash($_GET), array_flip($ours));
        $others = array_diff_key(wp_unslash($_GET), array_flip($ours)); // other plugins' parameters pass through

        // A link with just a view opens that view; no settings at all opens
        // the user's default view.
        $keys  = array_keys($mine);
        $saved = null;
        if ($keys === ['page']) {
            $saved = $this->views->default_view();
        } elseif (array_diff($keys, ['page', 'view']) === []) {
            $saved = $this->views->get(absint($mine['view']));
        }
        if ($saved) {
            $query = $this->views->query_for($saved);
        } else {
            $query = QRCodeTracker_Report_Query::from_request($_GET, $this->teams);
            if ($query->view && !$this->views->get($query->view)) {
                $query->view = 0;
            }
        }
        $canonical = $query->url();
        $current   = preg_replace('/%5B\d+%5D=/', '%5B%5D=', http_build_query($mine, '', '&', PHP_QUERY_RFC3986));
        if ($current !== (string) wp_parse_url($canonical, PHP_URL_QUERY)) {
            wp_safe_redirect($others ? add_query_arg(urlencode_deep($others), $canonical) : $canonical);
            exit;
        }
    }

    public function enqueue_assets($hook) {
        if (substr((string) $hook, -strlen(QRCodeTracker_Report_Query::PAGE_SLUG)) !== QRCodeTracker_Report_Query::PAGE_SLUG) {
            return;
        }
        $base_url  = plugin_dir_url(dirname(__FILE__));
        $base_path = plugin_dir_path(dirname(__FILE__));
        wp_enqueue_style('qr-tracker-leaflet', $base_url . 'assets/vendor/leaflet/leaflet.css', [], '1.9.4');
        wp_enqueue_script('qr-tracker-leaflet', $base_url . 'assets/vendor/leaflet/leaflet.js', [], '1.9.4', true);
        wp_enqueue_style('qr-tracker-reports', $base_url . 'assets/css/qr-tracker-reports.css', ['qr-tracker-leaflet'], filemtime($base_path . 'assets/css/qr-tracker-reports.css') ?: '1.0.0');
        wp_enqueue_script('qr-tracker-reports', $base_url . 'assets/js/qr-tracker-reports.js', ['qr-tracker-leaflet'], filemtime($base_path . 'assets/js/qr-tracker-reports.js') ?: '1.0.0', true);
    }

    public function render() {
        if (!QRCodeTracker_Permissions::can_view_reports()) {
            QRCodeTracker_Permissions::display_permission_denied_notice('qr_tracker_view_reports');
            return;
        }

        $query    = QRCodeTracker_Report_Query::from_request($_GET, $this->teams);
        if ($query->view && !$this->views->get($query->view)) {
            $query->view = 0;
        }
        $period   = $query->period();
        $summary  = $query->summary($period);
        $buckets  = $query->time_buckets($period);
        $previous = $query->compare ? $query->previous_period($period) : null;
        $before   = $previous ? $query->summary($previous) : null;
        $options  = $query->filter_options();

        echo '<div class="wrap qr-rp">';
        $this->render_header($query);
        $this->render_filters($query, $options);

        if ($period['not_started']) {
            echo '<div class="notice notice-info inline"><p>' . esc_html($period['label']) . ' hasn&rsquo;t started yet.</p></div>';
        }

        $this->render_tiles($summary, $before, $previous, $query);
        $this->render_trend($query, $period, $summary, $buckets, $before, $previous);
        $this->render_map_and_live($query, $period);

        echo '<div class="qr-rp-two">';
        $this->render_breakdown($query, $period, $buckets);
        $this->render_time_of_day($buckets);
        echo '</div>';

        $this->render_visits($query, $period, $summary['scans'] + $summary['shares']);
        echo '</div>';
    }

    // ------------------------------------------------------------------
    // Sections
    // ------------------------------------------------------------------

    private function render_header(QRCodeTracker_Report_Query $query) {
        echo '<div class="qr-rp-top"><h1>QR Code Reports</h1>';
        $this->views->render_controls($query);
        echo '<button type="button" class="button" id="qr-rp-copy" data-url="' . esc_attr($query->url()) . '">Copy link</button>';
        if (QRCodeTracker_Permissions::can_export_data()) {
            echo '<a class="button" href="' . esc_url($this->export_url($query, 'breakdown')) . '">Export table (CSV)</a>';
            echo '<a class="button" href="' . esc_url($this->export_url($query, 'visits')) . '">Export visits (CSV)</a>';
        }
        echo '<span class="qr-rp-copied" id="qr-rp-copied" role="status" hidden>Link copied</span>';
        echo '</div>';
    }

    private function render_filters(QRCodeTracker_Report_Query $query, array $options) {
        echo '<form method="get" class="qr-rp-panel qr-rp-filters" id="qr-rp-form">';
        echo '<input type="hidden" name="page" value="' . esc_attr(QRCodeTracker_Report_Query::PAGE_SLUG) . '">';
        echo '<input type="hidden" name="group" value="' . esc_attr($query->group) . '">';
        if ($query->view) {
            echo '<input type="hidden" name="view" value="' . esc_attr($query->view) . '">';
        }

        echo '<div class="qr-rp-row">';
        echo '<label>Dates <select name="range" id="qr-rp-range">';
        echo '<optgroup label="Church seasons">';
        foreach ($query->season_years() as $year) {
            foreach (QRCodeTracker_Seasons::KINDS as $kind => $unused) {
                list($first, $last) = QRCodeTracker_Seasons::days($kind, $year);
                $value = "{$kind}-{$year}";
                $text  = QRCodeTracker_Seasons::name($kind, $year) . ' (' . wp_date('j M', $first->getTimestamp()) . ' – ' . wp_date('j M', $last->getTimestamp()) . ')';
                echo '<option value="' . esc_attr($value) . '"' . selected($query->range, $value, false) . '>' . esc_html($text) . '</option>';
            }
        }
        echo '</optgroup><optgroup label="Other dates">';
        foreach (QRCodeTracker_Report_Query::RANGES as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($query->range, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</optgroup></select></label>';

        $hidden = $query->range === 'custom' ? '' : ' hidden';
        echo '<span class="qr-rp-custom"' . $hidden . '><label>From <input type="date" name="from" value="' . esc_attr($query->from) . '"></label> ';
        echo '<label>To <input type="date" name="to" value="' . esc_attr($query->to) . '"></label></span>';
        echo '</div>';

        echo '<div class="qr-rp-row">';
        $labels = ['team' => 'Team', 'city' => 'City', 'postcode' => 'Postcode', 'tree' => 'Tree', 'rid' => 'Reporting ID', 'code' => 'QR code', 'lang' => 'Language'];
        foreach ($labels as $key => $label) {
            if (empty($options[$key]) && empty($query->filters[$key])) {
                continue;
            }
            echo '<label>' . esc_html($label) . ' <select name="' . esc_attr($key) . '[]" class="qr-rp-add"><option value="">Add…</option>';
            foreach ($options[$key] as $value => $text) {
                if (!in_array((string) $value, array_map('strval', $query->filters[$key]), true)) {
                    echo '<option value="' . esc_attr($value) . '">' . esc_html($text) . '</option>';
                }
            }
            echo '</select></label>';
        }
        echo '</div>';

        echo '<div class="qr-rp-row">';
        foreach (['scan' => 'Scans', 'social' => 'Social shares'] as $value => $label) {
            echo '<label class="qr-rp-check"><input type="checkbox" name="src[]" value="' . esc_attr($value) . '"' . checked(in_array($value, $query->src, true), true, false) . '> ' . esc_html($label) . '</label>';
        }
        $compare_label = $query->is_season() ? 'Compare to the same season last year' : 'Compare to the previous period';
        echo '<label class="qr-rp-check"><input type="checkbox" name="compare" value="1"' . checked($query->compare, true, false) . '> ' . esc_html($compare_label) . '</label>';
        echo '<button class="button qr-rp-apply">Apply</button>';
        echo '</div>';

        // Chosen filters, each removable. Their values ride along as hidden inputs.
        $chips = '';
        foreach ($query->filters as $key => $values) {
            foreach ($values as $value) {
                $text   = $options[$key][(string) $value] ?? (string) $value;
                $chips .= '<input type="hidden" name="' . esc_attr($key) . '[]" value="' . esc_attr($value) . '">';
                $chips .= '<span class="qr-rp-chip">' . esc_html($labels[$key] . ': ' . $text)
                    . ' <a href="' . esc_url($query->with(['remove' => [$key => $value]])->url()) . '" aria-label="' . esc_attr('Remove ' . $labels[$key] . ' ' . $text) . '">×</a></span>';
            }
        }
        echo '<div class="qr-rp-chips">' . ($chips ?: '<span class="description">No filters: showing every QR code you can see.</span>') . '</div>';
        echo '</form>';
    }

    private function render_tiles(array $now, $before, $previous, QRCodeTracker_Report_Query $query) {
        $tiles = [
            ['Scans', 'scans', 'blue'],
            ['Social shares', 'shares', 'green'],
            ['Unique visitors', 'visitors', 'purple'],
            ['Website clicks', 'clicks', 'gold'],
            ['Avg time on page', 'avg_seconds', 'grey'],
        ];
        echo '<div class="qr-rp-tiles">';
        foreach ($tiles as list($label, $key, $colour)) {
            $value = $now[$key];
            $shown = $key === 'avg_seconds' ? self::duration($value) : number_format_i18n((int) $value);
            echo '<div class="qr-rp-tile qr-rp-' . esc_attr($colour) . '"><div class="qr-rp-tile-label">' . esc_html($label) . '</div><div class="qr-rp-tile-value" data-key="' . esc_attr($key) . '" data-value="' . esc_attr((int) $value) . '">' . esc_html($shown) . '</div>';
            if ($query->compare) {
                echo self::change_html($value, $before ? $before[$key] : null, $query->is_season() ? 'vs last year' : 'vs previous');
            }
            echo '</div>';
        }
        echo '</div>';
    }

    private function render_trend(QRCodeTracker_Report_Query $query, array $period, array $summary, array $buckets, $before, $previous) {
        $days  = $buckets['days'];
        $start = $period['start'] ?: ($days ? new DateTimeImmutable(array_key_first($days), wp_timezone()) : null);
        $bars   = [];
        $weekly = false;
        if ($start && $period['end'] > $start) {
            $weekly = (int) $start->diff($period['end'])->days > self::BAR_MAX_DAYS;
            for ($day = $start; $day < $period['end']; $day = $day->modify('+1 day')) {
                $key    = $day->format('Y-m-d');
                $bucket = $weekly ? $day->modify('-' . ((int) $day->format('N') - 1) . ' days')->format('Y-m-d') : $key;
                if (!isset($bars[$bucket])) {
                    $bars[$bucket] = ['label' => wp_date('j M', (new DateTimeImmutable($bucket, wp_timezone()))->getTimestamp()), 'scan' => 0, 'social' => 0];
                }
                $bars[$bucket]['scan']   += $days[$key][0] ?? 0;
                $bars[$bucket]['social'] += $days[$key][1] ?? 0;
            }
        }

        $total = $summary['scans'] + $summary['shares'];
        if ($period['not_started']) {
            $title = $period['label'] . ' hasn’t started yet';
        } elseif (!$total) {
            $title = 'No visits match these filters';
        } else {
            $title = sprintf('%s visits %s%s', number_format_i18n($total), $period['phrase'], $period['ongoing'] ? ', so far' : '');
            if ($before && $previous && ($before['scans'] + $before['shares'])) {
                $was    = $before['scans'] + $before['shares'];
                $title .= sprintf(', %+d%% vs %s', round(($total - $was) / $was * 100), $previous['label']);
            }
        }

        echo '<div class="qr-rp-panel"><h2>' . esc_html($title) . '</h2>';
        echo '<div class="qr-rp-legend"><span><i class="qr-rp-key-scan"></i>Scans</span><span><i class="qr-rp-key-social"></i>Social shares</span>'
            . ($weekly ? '<span>Weekly totals</span>' : '') . '</div>';
        echo '<div class="qr-rp-trend" id="qr-rp-trend" data-bars="' . esc_attr(wp_json_encode(array_values($bars))) . '"></div>';
        echo '</div>';
    }

    /**
     * Whether the report's dates run up to today, so new visits belong in it.
     */
    private static function includes_today(array $period) {
        $tomorrow = new DateTimeImmutable('tomorrow', wp_timezone());
        return !$period['not_started'] && $period['end'] >= $tomorrow;
    }

    private function render_map_and_live(QRCodeTracker_Report_Query $query, array $period) {
        $map    = $query->map_points($period);
        $points = [];
        foreach ($map['points'] as $point) {
            $to = $query->with(['group' => count($point['ids']) > 1 ? 'code' : 'day']);
            $to->filters['code'] = array_values(array_unique(array_merge($to->filters['code'], $point['ids'])));
            $points[] = [
                'lat'     => $point['lat'],
                'lng'     => $point['lng'],
                'country' => $point['country'],
                'visits'  => $point['visits'],
                'title'   => implode("\n", $point['codes']),
                'url'     => $to->url(),
            ];
        }

        $geocoder = new QRCodeTracker_Geocoder(false);
        $waiting  = count($geocoder->pending());
        if ($waiting) {
            $geocoder->run_soon();
        }

        echo '<div class="qr-rp-two qr-rp-maprow">';
        echo '<div class="qr-rp-panel"><div class="qr-rp-head"><h2>Where visits are happening</h2><div class="qr-rp-seg" id="qr-rp-countries"></div></div>';
        echo '<div class="qr-rp-map" id="qr-rp-map" data-points="' . esc_attr(wp_json_encode($points)) . '">';
        if (!$points) {
            echo '<p class="qr-rp-map-empty">No visits to show on the map for these filters.</p>';
        }
        echo '</div><p class="description">Each dot is a tree’s postcode, sized by visits; home trees show at their postcode district. Social shares count at the tree that was shared. Click a dot to filter to it.';
        if ($map['unlocated']) {
            echo ' ' . esc_html(sprintf(_n('%s visit is to a QR code that isn’t on the map (its postcode wasn’t recognised).', '%s visits are to QR codes that aren’t on the map (their postcodes weren’t recognised).', $map['unlocated']), number_format_i18n($map['unlocated'])));
        }
        if ($waiting) {
            echo ' ' . esc_html(sprintf(_n('%s QR code is still being placed on the map.', '%s QR codes are still being placed on the map.', $waiting), number_format_i18n($waiting)));
        }
        echo '</p></div>';

        $live = self::includes_today($period);
        $feed = $query->visits($period, self::FEED_SIZE, 0);
        $data = [
            'enabled' => $live,
            'after'   => $query->latest_visit_id(),
            'url'     => add_query_arg(array_merge(['action' => self::LIVE_ACTION, '_ajax_nonce' => wp_create_nonce(self::LIVE_ACTION)], $query->args()), admin_url('admin-ajax.php')),
        ];
        echo '<div class="qr-rp-panel qr-rp-live" id="qr-rp-live" data-live="' . esc_attr(wp_json_encode($data)) . '">';
        echo '<div class="qr-rp-head"><h2><span class="qr-rp-livedot" aria-hidden="true"></span>Live</h2>';
        echo '<label><input type="checkbox" id="qr-rp-live-on"' . checked($live, true, false) . disabled(!$live, true, false) . '> Auto-update</label></div>';
        echo '<p class="description" id="qr-rp-live-status" aria-live="polite">' . esc_html($live ? 'Checks for new visits every 15 seconds.' : 'Paused: these dates don’t include today.') . '</p>';
        echo '<ol class="qr-rp-feed" id="qr-rp-feed">';
        $today = wp_date('Y-m-d');
        foreach ($feed as $row) {
            $when = get_date_from_gmt($row->scanned_at, 'Y-m-d') === $today ? get_date_from_gmt($row->scanned_at, 'H:i') : get_date_from_gmt($row->scanned_at, 'j M H:i');
            echo '<li><time>' . esc_html($when) . '</time><span>' . esc_html(QRCodeTracker_Report_Query::code_label($row)) . ' · ' . ($query->is_social_source($row->scan_source) ? 'Social share' : 'Scan') . '</span></li>';
        }
        if (!$feed) {
            echo '<li class="qr-rp-feed-empty"><span>No visits yet for these filters.</span></li>';
        }
        echo '</ol></div></div>';
    }

    /**
     * New visits since the page loaded, for the live feed.
     */
    public function handle_live() {
        if (!QRCodeTracker_Permissions::can_view_reports()) {
            wp_send_json_error(null, 403);
        }
        check_ajax_referer(self::LIVE_ACTION);
        $query  = QRCodeTracker_Report_Query::from_request($_GET, $this->teams);
        $period = $query->period();
        if (!self::includes_today($period)) {
            wp_send_json_success(['visits' => [], 'after' => absint($_GET['after'] ?? 0)]);
        }
        $visits = [];
        foreach ($query->visits_since($period, absint($_GET['after'] ?? 0)) as $row) {
            $visits[] = [
                'id'     => (int) $row->id,
                'time'   => get_date_from_gmt($row->scanned_at, 'H:i'),
                'label'  => QRCodeTracker_Report_Query::code_label($row),
                'social' => $query->is_social_source($row->scan_source),
                'lat'    => $row->geo_lat === null ? null : (float) $row->geo_lat,
                'lng'    => $row->geo_lng === null ? null : (float) $row->geo_lng,
            ];
        }
        wp_send_json_success(['visits' => $visits, 'after' => max(absint($_GET['after'] ?? 0), $query->latest_visit_id())]);
    }

    private function render_breakdown(QRCodeTracker_Report_Query $query, array $period, array $buckets) {
        $rows = $query->breakdown($period, $buckets);
        $max  = 1;
        foreach ($rows as $row) {
            $max = max($max, $row['scans'] + $row['shares']);
        }
        $dated = in_array($query->group, ['day', 'week'], true);

        echo '<div class="qr-rp-panel"><div class="qr-rp-head"><h2>Breakdown</h2>';
        echo '<label>Group by <select name="group" form="qr-rp-group-form" class="qr-rp-autosubmit">';
        foreach (QRCodeTracker_Report_Query::GROUPS as $value => $label) {
            echo '<option value="' . esc_attr($value) . '"' . selected($query->group, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label></div>';
        // Group changes go through their own form, carrying every other setting.
        echo '<form method="get" id="qr-rp-group-form">';
        foreach ($query->with([])->args() as $key => $value) {
            if ($key === 'group') {
                continue;
            }
            foreach ((array) $value as $item) {
                echo '<input type="hidden" name="' . esc_attr(is_array($value) ? $key . '[]' : $key) . '" value="' . esc_attr($item) . '">';
            }
        }
        echo '</form>';

        echo '<div class="qr-rp-scroll"><table class="widefat striped qr-rp-table"><thead><tr>';
        echo '<th>' . esc_html($query->group === 'week' ? 'Week' : QRCodeTracker_Report_Query::GROUPS[$query->group]) . '</th><th class="num">Scans</th><th class="num">Shares</th>';
        echo '<th class="num qr-rp-wide">Visitors</th><th class="num qr-rp-wide">Clicks</th><th class="qr-rp-wide qr-rp-barcol"></th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="6">Nothing to show for these filters.</td></tr>';
        }
        foreach ($rows as $row) {
            $link = $this->drill_url($query, $row);
            $name = $link ? '<a href="' . esc_url($link) . '" title="' . esc_attr('Filter to ' . $row['label']) . '">' . esc_html($row['label']) . '</a>' : esc_html($row['label']);
            $sum  = $row['scans'] + $row['shares'];
            echo '<tr><td class="qr-rp-name">' . $name . '</td>';
            echo '<td class="num">' . number_format_i18n($row['scans']) . '</td><td class="num">' . number_format_i18n($row['shares']) . '</td>';
            echo '<td class="num qr-rp-wide">' . ($row['visitors'] === null ? '–' : number_format_i18n($row['visitors'])) . '</td>';
            echo '<td class="num qr-rp-wide">' . number_format_i18n($row['clicks']) . '</td>';
            echo '<td class="qr-rp-wide qr-rp-barcol"><span class="qr-rp-bar" style="width:' . esc_attr(round($sum / $max * 100, 1)) . '%"></span></td></tr>';
        }
        echo '</tbody></table></div>';
        if ($dated) {
            echo '<p class="description">Click a ' . esc_html($query->group) . ' to see just those dates. Visitors are counted per QR code or place, not per ' . esc_html($query->group) . '.</p>';
        }
        echo '</div>';
    }

    private function drill_url(QRCodeTracker_Report_Query $query, array $row) {
        if ($query->group === 'day' || $query->group === 'week') {
            $from = new DateTimeImmutable($row['key'], wp_timezone());
            $to   = $query->group === 'week' ? $from->modify('+6 days') : $from;
            return $query->with(['range' => 'custom', 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'group' => $query->group === 'week' ? 'day' : 'code'])->url();
        }
        if ($row['key'] === '' || in_array($row['key'], array_map('strval', $query->filters[$query->group]), true)) {
            return '';
        }
        $key = in_array($query->group, QRCodeTracker_Report_Query::NUMERIC_FILTERS, true) ? (int) $row['key'] : $row['key'];
        return $query->with(['add' => [$query->group => $key], 'group' => QRCodeTracker_Report_Query::DRILL[$query->group]])->url();
    }

    private function render_time_of_day(array $buckets) {
        echo '<div class="qr-rp-panel"><h2>Hour of day</h2>';
        $hours = $buckets['hours'];
        $max   = max(1, max($hours));
        echo '<div class="qr-rp-cols" role="img" aria-label="Visits by hour of day">';
        foreach ($hours as $hour => $count) {
            echo '<div title="' . esc_attr(sprintf('%02d:00 · %s visits', $hour, number_format_i18n($count))) . '"><i style="height:calc((100% - 16px) * ' . esc_attr(round($count / $max, 3)) . ')"></i><span>' . ($hour % 6 === 0 ? esc_html($hour) : '') . '</span></div>';
        }
        echo '</div>';

        echo '<h2>Day of week</h2><div class="qr-rp-rows">';
        $max = max(1, max($buckets['weekdays']));
        foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $i => $day) {
            $count = $buckets['weekdays'][$i];
            echo '<div><span>' . esc_html($day) . '</span><i style="width:' . esc_attr(round($count / $max * 100, 1)) . '%"></i><span>' . esc_html(number_format_i18n($count)) . '</span></div>';
        }
        echo '</div></div>';
    }

    private function render_visits(QRCodeTracker_Report_Query $query, array $period, $total) {
        $rows  = $query->visits($period);
        $pages = max(1, (int) ceil($total / QRCodeTracker_Report_Query::PER_PAGE));
        echo '<div class="qr-rp-panel"><h2>Visits <span class="description">' . esc_html(number_format_i18n($total)) . ' in total, newest first</span></h2>';
        echo '<div class="qr-rp-scroll"><table class="widefat striped"><thead><tr><th>When</th><th>QR code</th><th class="qr-rp-wide">Team</th><th class="qr-rp-wide">Postcode</th><th>Type</th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="5">No visits for these filters.</td></tr>';
        }
        foreach ($rows as $row) {
            echo '<tr><td>' . esc_html(get_date_from_gmt($row->scanned_at, 'j M Y H:i')) . '</td>';
            echo '<td>' . esc_html(QRCodeTracker_Report_Query::code_label($row)) . '</td>';
            echo '<td class="qr-rp-wide">' . esc_html((string) $row->team_name) . '</td><td class="qr-rp-wide">' . esc_html((string) $row->postcode) . '</td>';
            echo '<td>' . ($query->is_social_source($row->scan_source) ? 'Social share' : 'Scan') . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($pages > 1) {
            echo '<p class="qr-rp-pages">';
            if ($query->paged > 1) {
                echo '<a class="button" href="' . esc_url($query->with(['paged' => $query->paged - 1])->url()) . '">‹ Newer</a> ';
            }
            echo esc_html(sprintf('Page %d of %d', $query->paged, $pages));
            if ($query->paged < $pages) {
                echo ' <a class="button" href="' . esc_url($query->with(['paged' => $query->paged + 1])->url()) . '">Older ›</a>';
            }
            echo '</p>';
        }
        echo '</div>';
    }

    // ------------------------------------------------------------------
    // CSV export
    // ------------------------------------------------------------------

    private function export_url(QRCodeTracker_Report_Query $query, $type) {
        $args = $query->args();
        unset($args['page'], $args['paged']);
        $args['action']   = self::EXPORT_ACTION;
        $args['type']     = $type;
        $args['_wpnonce'] = wp_create_nonce(self::EXPORT_ACTION);
        $url = http_build_query($args, '', '&', PHP_QUERY_RFC3986);
        return admin_url('admin-post.php') . '?' . preg_replace('/%5B\d+%5D=/', '%5B%5D=', $url);
    }

    public function handle_export() {
        if (!QRCodeTracker_Permissions::can_view_reports() || !QRCodeTracker_Permissions::can_export_data()) {
            QRCodeTracker_Permissions::die_with_permission_error('qr_tracker_export_data');
        }
        check_admin_referer(self::EXPORT_ACTION);

        $query  = QRCodeTracker_Report_Query::from_request($_GET, $this->teams);
        $period = $query->period();
        $type   = (isset($_GET['type']) && $_GET['type'] === 'visits') ? 'visits' : 'breakdown';
        $name   = sanitize_file_name(sprintf('qr-%s-%s-%s.csv', $type, $query->range, wp_date('Y-m-d')));

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // so Excel reads UTF-8

        if ($type === 'visits') {
            self::csv_row($out, ['Date and time', 'QR code', 'Short code', 'City', 'Postcode', 'Tree', 'Reporting ID', 'Team', 'Type']);
            $offset = 0;
            do {
                $rows = $query->visits($period, 1000, $offset);
                foreach ($rows as $row) {
                    self::csv_row($out, [
                        get_date_from_gmt($row->scanned_at, 'Y-m-d H:i:s'), QRCodeTracker_Report_Query::code_label($row), $row->short_code,
                        $row->city, $row->postcode, $row->tree, $row->reporting_id, $row->team_name,
                        $query->is_social_source($row->scan_source) ? 'Social share' : 'Scan',
                    ]);
                }
                $offset += 1000;
            } while (count($rows) === 1000);
        } else {
            self::csv_row($out, [QRCodeTracker_Report_Query::GROUPS[$query->group], 'Scans', 'Social shares', 'Unique visitors', 'Website clicks']);
            foreach ($query->breakdown($period) as $row) {
                self::csv_row($out, [$row['label'], $row['scans'], $row['shares'], $row['visitors'] === null ? '' : $row['visitors'], $row['clicks']]);
            }
        }
        fclose($out);
        exit;
    }

    /**
     * Writes a CSV row, defusing cells a spreadsheet would run as a formula.
     */
    private static function csv_row($out, array $cells) {
        foreach ($cells as &$cell) {
            $cell = (string) $cell;
            if ($cell !== '' && strpos('=+-@', $cell[0]) !== false && !is_numeric($cell)) {
                $cell = "'" . $cell;
            }
        }
        fputcsv($out, $cells);
    }

    // ------------------------------------------------------------------
    // Formatting
    // ------------------------------------------------------------------

    private static function duration($seconds) {
        if ($seconds === null) {
            return '–';
        }
        return sprintf('%dm %02ds', intdiv((int) $seconds, 60), (int) $seconds % 60);
    }

    private static function change_html($now, $before, $suffix) {
        if (!$before || $now === null) {
            return '<div class="qr-rp-change">No earlier data</div>';
        }
        $pct = round(($now - $before) / $before * 100);
        return '<div class="qr-rp-change ' . ($pct >= 0 ? 'up' : 'down') . '">' . ($pct >= 0 ? '▲' : '▼') . ' ' . esc_html(abs($pct) . '% ' . $suffix) . '</div>';
    }
}
