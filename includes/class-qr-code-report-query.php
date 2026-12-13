<?php
require_once __DIR__ . '/class-qr-code-seasons.php';

/**
 * Everything the Reports page shows, worked out from its URL.
 *
 * The URL is the whole state of a report (dates, filters, grouping), so a
 * copied link shows the same report to anyone who can open it. Each viewer
 * still only sees the teams they have access to.
 *
 * Filters match a QR code's current city/postcode/tree/team, not the values
 * logged at scan time, so an edited or merged code stays in one row. Dates are
 * whole days in the site's time zone; scanned_at and clicked_at are stored in
 * UTC, so each day's bounds are converted before they reach SQL.
 */
class QRCodeTracker_Report_Query {

    const PAGE_SLUG = 'qr-reports';
    const PER_PAGE  = 50;

    const RANGES = [
        'last7'      => 'Last 7 days',
        'last30'     => 'Last 30 days',
        'last90'     => 'Last 90 days',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'this_year'  => 'This year',
        'all'        => 'All time',
        'custom'     => 'Custom dates',
    ];

    // How each range reads in a sentence: "120 visits in the last 7 days".
    const RANGE_PHRASES = [
        'last7'      => 'in the last 7 days',
        'last30'     => 'in the last 30 days',
        'last90'     => 'in the last 90 days',
        'this_month' => 'this month',
        'last_month' => 'last month',
        'this_year'  => 'this year',
        'all'        => 'in total',
    ];

    const GROUPS = [
        'city'     => 'City',
        'team'     => 'Team',
        'postcode' => 'Postcode',
        'tree'     => 'Tree',
        'rid'      => 'Reporting ID',
        'code'     => 'QR code',
        'lang'     => 'Language',
        'day'      => 'Day',
        'week'     => 'Week',
    ];

    // Filter key => column on the QR code table.
    const FILTERS = [
        'team'     => 't.team_id',
        'city'     => 't.city',
        'postcode' => 't.postcode',
        'tree'     => 't.tree',
        'rid'      => 't.reporting_id',
        'lang'     => 't.language',
        'code'     => 't.id',
    ];

    // Clicking a breakdown row filters to it and groups one level down.
    const DRILL = [
        'team'     => 'city',
        'city'     => 'tree',
        'postcode' => 'tree',
        'tree'     => 'code',
        'rid'      => 'team',
        'lang'     => 'code',
        'code'     => 'day',
    ];

    const NUMERIC_FILTERS = ['team', 'code'];

    public $range   = '';
    public $from    = '';
    public $to      = '';
    public $filters = [];
    public $src     = ['scan', 'social'];
    public $group   = 'city';
    public $compare = false;
    public $paged   = 1;
    public $view    = 0; // saved view the settings came from, if any

    private $teams;
    private $log_table;
    private $main_table;
    private $clicks_table;
    private $engagement_table;
    private $teams_table;

    public function __construct($teams) {
        global $wpdb;
        $this->teams            = $teams;
        $this->log_table        = $wpdb->prefix . 'qr_tracker_logs';
        $this->main_table       = $wpdb->prefix . 'qr_tracker';
        $this->clicks_table     = $wpdb->prefix . 'qr_tracker_clicks';
        $this->engagement_table = $wpdb->prefix . 'qr_tracker_engagement';
        $this->teams_table      = $wpdb->prefix . 'qr_tracker_teams';
        $this->range            = 'advent-' . QRCodeTracker_Seasons::latest_year();
        $this->filters          = array_fill_keys(array_keys(self::FILTERS), []);
    }

    // ------------------------------------------------------------------
    // URL state
    // ------------------------------------------------------------------

    public static function from_request(array $in, $teams) {
        $query = new self($teams);
        $in    = wp_unslash($in);

        $range = isset($in['range']) ? sanitize_key($in['range']) : '';
        if (isset(self::RANGES[$range]) || self::parse_season($range)) {
            $query->range = $range;
        }
        if ($query->range === 'custom') {
            $query->from = self::valid_date($in['from'] ?? '');
            $query->to   = self::valid_date($in['to'] ?? '');
        }

        foreach (array_keys(self::FILTERS) as $key) {
            $values = isset($in[$key]) ? (array) $in[$key] : [];
            $clean  = [];
            foreach ($values as $value) {
                if (!is_scalar($value)) {
                    continue;
                }
                $value = in_array($key, self::NUMERIC_FILTERS, true) ? absint($value) : sanitize_text_field((string) $value);
                if ($value !== '' && $value !== 0) {
                    $clean[] = $value;
                }
            }
            $query->filters[$key] = array_values(array_unique($clean));
        }

        $src = array_intersect(['scan', 'social'], array_map('sanitize_key', (array) ($in['src'] ?? [])));
        $query->src = $src ? array_values($src) : ['scan', 'social'];

        $group = isset($in['group']) ? sanitize_key($in['group']) : '';
        if (isset(self::GROUPS[$group])) {
            $query->group = $group;
        }
        $query->compare = !empty($in['compare']);
        $query->paged   = max(1, (int) ($in['paged'] ?? 1));
        $query->view    = absint($in['view'] ?? 0);
        return $query;
    }

    /**
     * @return array|null ['kind' => string, 'year' => int] for a season range.
     */
    public static function parse_season($range) {
        if (preg_match('/^(advent|advent-epiphany|epiphany)-(\d{4})$/', (string) $range, $m) && $m[2] >= 2000 && $m[2] <= 2100) {
            return ['kind' => $m[1], 'year' => (int) $m[2]];
        }
        return null;
    }

    private static function valid_date($value) {
        $value = sanitize_text_field((string) $value);
        $date  = DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone());
        return ($date && $date->format('Y-m-d') === $value) ? $value : '';
    }

    /**
     * A copy with some settings changed. 'add' and 'remove' take
     * [filter key => value]; any change goes back to the first page of the log.
     */
    public function with(array $changes) {
        $copy = clone $this;
        $copy->paged = 1;
        foreach ($changes as $key => $value) {
            if ($key === 'add') {
                foreach ($value as $filter => $item) {
                    if (!in_array($item, $copy->filters[$filter], false)) {
                        $copy->filters[$filter][] = $item;
                    }
                }
            } elseif ($key === 'remove') {
                foreach ($value as $filter => $item) {
                    $copy->filters[$filter] = array_values(array_filter($copy->filters[$filter], function ($v) use ($item) { return (string) $v !== (string) $item; }));
                }
            } else {
                $copy->$key = $value;
            }
        }
        return $copy;
    }

    public function args() {
        $args = ['page' => self::PAGE_SLUG, 'range' => $this->range];
        if ($this->range === 'custom') {
            $args['from'] = $this->from;
            $args['to']   = $this->to;
        }
        foreach ($this->filters as $key => $values) {
            if ($values) {
                $args[$key] = $values;
            }
        }
        if (count($this->src) === 1) {
            $args['src'] = $this->src;
        }
        $args['group'] = $this->group;
        if ($this->compare) {
            $args['compare'] = 1;
        }
        if ($this->paged > 1) {
            $args['paged'] = $this->paged;
        }
        if ($this->view) {
            $args['view'] = $this->view;
        }
        return $args;
    }

    public function url($base = null) {
        $query = http_build_query($this->args(), '', '&', PHP_QUERY_RFC3986);
        // city[]=Leeds&city[]=York rather than city[0]=Leeds&city[1]=York.
        $query = preg_replace('/%5B\d+%5D=/', '%5B%5D=', $query);
        return ($base ?: admin_url('admin.php')) . '?' . $query;
    }

    public function is_season() {
        return (bool) self::parse_season($this->range);
    }

    // ------------------------------------------------------------------
    // Periods
    // ------------------------------------------------------------------

    /**
     * The days this report covers: start inclusive, end exclusive, both local
     * midnights, with the end never past tonight. Null start = since records began.
     *
     * @return array ['start', 'end', 'label', 'ongoing', 'not_started']
     */
    public function period() {
        $tz       = wp_timezone();
        $today    = new DateTimeImmutable('today', $tz);
        $tomorrow = $today->modify('+1 day');
        $period   = ['start' => null, 'end' => $tomorrow, 'label' => self::RANGES[$this->range] ?? '', 'phrase' => self::RANGE_PHRASES[$this->range] ?? '', 'ongoing' => false, 'not_started' => false];

        $season = self::parse_season($this->range);
        if ($season) {
            list($first, $last) = QRCodeTracker_Seasons::days($season['kind'], $season['year']);
            $period['start']       = $first;
            $period['end']         = min($last->modify('+1 day'), $tomorrow);
            $period['not_started'] = $first > $today;
            $period['ongoing']     = !$period['not_started'] && $last >= $today;
            $period['label']       = QRCodeTracker_Seasons::name($season['kind'], $season['year'])
                . ' (' . wp_date('j M', $first->getTimestamp()) . ' – ' . wp_date('j M', $last->getTimestamp()) . ')';
            $period['phrase']      = 'in ' . $period['label'];
            return $period;
        }

        switch ($this->range) {
            case 'last7':
            case 'last30':
            case 'last90':
                $days = (int) substr($this->range, 4);
                $period['start'] = $today->modify('-' . ($days - 1) . ' days');
                break;
            case 'this_month':
                $period['start'] = $today->modify('first day of this month');
                break;
            case 'last_month':
                $period['start'] = $today->modify('first day of last month');
                $period['end']   = $today->modify('first day of this month');
                break;
            case 'this_year':
                $period['start'] = $today->setDate((int) $today->format('Y'), 1, 1);
                break;
            case 'custom':
                if ($this->from !== '') {
                    $period['start'] = new DateTimeImmutable($this->from, $tz);
                }
                if ($this->to !== '') {
                    $period['end'] = min((new DateTimeImmutable($this->to, $tz))->modify('+1 day'), $tomorrow);
                }
                $period['label'] = ($this->from ? wp_date('j M Y', $period['start']->getTimestamp()) : 'Start')
                    . ' – ' . ($this->to ? wp_date('j M Y', (new DateTimeImmutable($this->to, $tz))->getTimestamp()) : 'today');
                $period['phrase'] = 'from ' . $period['label'];
                break;
        }
        return $period;
    }

    /**
     * What "compare" compares with: for a season, the same number of days
     * from the start of last year's season; otherwise the equally long run of
     * days just before. Null when there is nothing sensible to compare.
     */
    public function previous_period(array $period) {
        if (!$period['start'] || $period['not_started'] || $period['end'] <= $period['start']) {
            return null;
        }
        $days   = (int) $period['start']->diff($period['end'])->days;
        $season = self::parse_season($this->range);
        if ($season) {
            list($first) = QRCodeTracker_Seasons::days($season['kind'], $season['year'] - 1);
            return ['start' => $first, 'end' => $first->modify("+{$days} days"), 'label' => 'the same days of ' . QRCodeTracker_Seasons::name($season['kind'], $season['year'] - 1)];
        }
        return ['start' => $period['start']->modify("-{$days} days"), 'end' => $period['start'], 'label' => 'the previous ' . $days . ' days'];
    }

    private static function utc(DateTimeImmutable $date) {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    // ------------------------------------------------------------------
    // SQL pieces
    // ------------------------------------------------------------------

    private function social_sql() {
        $prefix = QRCodeTracker::get_social_scan_source_prefix();
        return sprintf("(l.scan_source IS NOT NULL AND LEFT(l.scan_source, %d) = '%s')", strlen($prefix), esc_sql($prefix));
    }

    /**
     * Team access, filters and dates as " AND …" conditions.
     *
     * @param string $time_column l.scanned_at or c.clicked_at
     * @param bool   $with_source whether the scans/social choice applies
     */
    private function conditions(array $period, $time_column, $with_source, array &$params) {
        $sql = $this->team_restriction($params);

        foreach (self::FILTERS as $key => $column) {
            $values = $this->filters[$key];
            if (!$values) {
                continue;
            }
            $placeholder = in_array($key, self::NUMERIC_FILTERS, true) ? '%d' : '%s';
            $sql   .= " AND {$column} IN (" . implode(',', array_fill(0, count($values), $placeholder)) . ')';
            $params = array_merge($params, $values);
        }

        if ($with_source && count($this->src) === 1) {
            $sql .= $this->src[0] === 'social' ? ' AND ' . $this->social_sql() : ' AND NOT ' . $this->social_sql();
        }

        if ($period['start']) {
            $sql     .= " AND {$time_column} >= %s";
            $params[] = self::utc($period['start']);
        }
        $sql     .= " AND {$time_column} < %s";
        $params[] = self::utc($period['end']);
        return $sql;
    }

    private function team_restriction(array &$params) {
        if (current_user_can('manage_network') || QRCodeTracker_Permissions::can_manage_all_teams()) {
            return '';
        }
        $ids = [];
        foreach ((array) ($this->teams ? $this->teams->get_accessible_teams() : []) as $team) {
            $ids[] = (int) (is_object($team) ? $team->id : $team['id']);
        }
        if (!$ids) {
            return ' AND 1=0';
        }
        $params = array_merge($params, $ids);
        return ' AND t.team_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')';
    }

    private function prepare($sql, array $params) {
        global $wpdb;
        return $params ? $wpdb->prepare($sql, $params) : $sql;
    }

    private function logs_from() {
        return "FROM {$this->log_table} l JOIN {$this->main_table} t ON t.id = l.tracker_id";
    }

    private function clicks_from() {
        return "FROM {$this->clicks_table} c JOIN {$this->main_table} t ON t.id = c.tracker_id";
    }

    // ------------------------------------------------------------------
    // Results
    // ------------------------------------------------------------------

    /**
     * @return array ['scans', 'shares', 'visitors', 'clicks', 'avg_seconds']
     */
    public function summary(array $period) {
        global $wpdb;
        $params = [];
        $where  = $this->conditions($period, 'l.scanned_at', true, $params);
        $social = $this->social_sql();
        $row    = $wpdb->get_row($this->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM({$social}), 0) AS shares, COUNT(DISTINCT l.visitor_hash) AS visitors, AVG(e.seconds) AS avg_seconds
             {$this->logs_from()} LEFT JOIN {$this->engagement_table} e ON e.log_id = l.id
             WHERE 1=1 {$where}",
            $params
        ));
        $total = (int) ($row->total ?? 0);
        $share = (int) ($row->shares ?? 0);
        return [
            'scans'       => $total - $share,
            'shares'      => $share,
            'visitors'    => (int) ($row->visitors ?? 0),
            'clicks'      => $this->click_count($period),
            'avg_seconds' => $row && $row->avg_seconds !== null ? (int) round($row->avg_seconds) : null,
        ];
    }

    private function click_count(array $period) {
        global $wpdb;
        $params = [];
        $where  = $this->conditions($period, 'c.clicked_at', false, $params);
        return (int) $wpdb->get_var($this->prepare("SELECT COUNT(*) {$this->clicks_from()} WHERE 1=1 {$where}", $params));
    }

    /**
     * Visits per local day, hour of day and weekday. Counted per UTC hour in
     * SQL and moved to local time here, so it stays right across clock changes.
     *
     * @return array ['days' => [Y-m-d => [scan, social]], 'hours' => int[24], 'weekdays' => int[7] (Mon first)]
     */
    public function time_buckets(array $period) {
        global $wpdb;
        $params = [];
        $where  = $this->conditions($period, 'l.scanned_at', true, $params);
        $social = $this->social_sql();
        $rows   = $wpdb->get_results($this->prepare(
            "SELECT LEFT(l.scanned_at, 13) AS h, COUNT(*) AS total, COALESCE(SUM({$social}), 0) AS social
             {$this->logs_from()} WHERE 1=1 {$where} GROUP BY h",
            $params
        ));

        $out = ['days' => [], 'hours' => array_fill(0, 24, 0), 'weekdays' => array_fill(0, 7, 0)];
        foreach ((array) $rows as $row) {
            $local = $this->local_hour($row->h);
            if (!$local) {
                continue;
            }
            $day = $local->format('Y-m-d');
            $out['days'][$day] = $out['days'][$day] ?? [0, 0];
            $out['days'][$day][0] += (int) $row->total - (int) $row->social;
            $out['days'][$day][1] += (int) $row->social;
            $out['hours'][(int) $local->format('G')] += (int) $row->total;
            $out['weekdays'][(int) $local->format('N') - 1] += (int) $row->total;
        }
        ksort($out['days']);
        return $out;
    }

    private function local_hour($utc_hour) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H', (string) $utc_hour, new DateTimeZone('UTC'));
        return $date ? $date->setTimezone(wp_timezone()) : null;
    }

    private function click_days(array $period) {
        global $wpdb;
        $params = [];
        $where  = $this->conditions($period, 'c.clicked_at', false, $params);
        $rows   = $wpdb->get_results($this->prepare("SELECT LEFT(c.clicked_at, 13) AS h, COUNT(*) AS n {$this->clicks_from()} WHERE 1=1 {$where} GROUP BY h", $params));
        $days   = [];
        foreach ((array) $rows as $row) {
            $local = $this->local_hour($row->h);
            if ($local) {
                $day = $local->format('Y-m-d');
                $days[$day] = ($days[$day] ?? 0) + (int) $row->n;
            }
        }
        return $days;
    }

    /**
     * One row per value of the chosen grouping.
     *
     * @return array[] each ['key', 'label', 'scans', 'shares', 'visitors' (null for day/week), 'clicks']
     */
    public function breakdown(array $period, array $buckets = null) {
        if ($this->group === 'day' || $this->group === 'week') {
            return $this->breakdown_by_date($period, $buckets ?: $this->time_buckets($period));
        }

        global $wpdb;
        $column = self::FILTERS[$this->group === 'code' ? 'code' : $this->group];
        $social = $this->social_sql();

        $params = [];
        $where  = $this->conditions($period, 'l.scanned_at', true, $params);
        $rows   = $wpdb->get_results($this->prepare(
            "SELECT {$column} AS k, COUNT(*) AS total, COALESCE(SUM({$social}), 0) AS social, COUNT(DISTINCT l.visitor_hash) AS visitors
             {$this->logs_from()} WHERE 1=1 {$where} GROUP BY k",
            $params
        ));

        $params = [];
        $where  = $this->conditions($period, 'c.clicked_at', false, $params);
        $clicks = [];
        foreach ((array) $wpdb->get_results($this->prepare("SELECT {$column} AS k, COUNT(*) AS n {$this->clicks_from()} WHERE 1=1 {$where} GROUP BY k", $params)) as $row) {
            $clicks[(string) $row->k] = (int) $row->n;
        }

        $labels = $this->labels_for($this->group, array_map(function ($row) { return $row->k; }, (array) $rows));
        $out    = [];
        foreach ((array) $rows as $row) {
            $key   = (string) $row->k;
            $out[] = [
                'key'      => $key,
                'label'    => $labels[$key] ?? ($key === '' ? '(none)' : $key),
                'scans'    => (int) $row->total - (int) $row->social,
                'shares'   => (int) $row->social,
                'visitors' => (int) $row->visitors,
                'clicks'   => $clicks[$key] ?? 0,
            ];
        }
        usort($out, function ($a, $b) {
            return ($b['scans'] + $b['shares']) <=> ($a['scans'] + $a['shares']) ?: strnatcasecmp($a['label'], $b['label']);
        });
        return $out;
    }

    private function breakdown_by_date(array $period, array $buckets) {
        $clicks = $this->click_days($period);
        $rows   = [];
        foreach ($buckets['days'] + array_fill_keys(array_keys($clicks), [0, 0]) as $day => $counts) {
            $date = new DateTimeImmutable($day, wp_timezone());
            if ($this->group === 'week') {
                $date = $date->modify('-' . ((int) $date->format('N') - 1) . ' days');
            }
            $key = $date->format('Y-m-d');
            if (!isset($rows[$key])) {
                $label      = $this->group === 'week' ? 'Week of ' . wp_date('j M Y', $date->getTimestamp()) : wp_date('D j M Y', $date->getTimestamp());
                $rows[$key] = ['key' => $key, 'label' => $label, 'scans' => 0, 'shares' => 0, 'visitors' => null, 'clicks' => 0];
            }
            $rows[$key]['scans']  += $counts[0];
            $rows[$key]['shares'] += $counts[1];
            $rows[$key]['clicks'] += $clicks[$day] ?? 0;
        }
        ksort($rows);
        return array_values($rows);
    }

    /**
     * Display names for grouped values: team names, "Tree (City)" for codes,
     * WPML language names.
     */
    public function labels_for($group, array $keys) {
        global $wpdb;
        $keys = array_values(array_filter(array_map('strval', $keys), 'strlen'));
        if (!$keys) {
            return [];
        }
        $labels = [];
        if ($group === 'team') {
            $ids  = array_map('intval', $keys);
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id, name FROM {$this->teams_table} WHERE id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ')', $ids));
            foreach ((array) $rows as $row) {
                $labels[(string) $row->id] = $row->name;
            }
        } elseif ($group === 'code') {
            $ids  = array_map('intval', $keys);
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id, tree, city, label, short_code FROM {$this->main_table} WHERE id IN (" . implode(',', array_fill(0, count($ids), '%d')) . ')', $ids));
            foreach ((array) $rows as $row) {
                $labels[(string) $row->id] = self::code_label($row);
            }
        } elseif ($group === 'lang') {
            $labels = QRCodeTracker_Language::languages();
        }
        return $labels;
    }

    public static function code_label($row) {
        $name = trim((string) ($row->tree ?: $row->label ?: $row->short_code));
        return $row->city ? "{$name} ({$row->city})" : $name;
    }

    /**
     * One page of individual visits, newest first.
     */
    public function visits(array $period, $limit = self::PER_PAGE, $offset = null) {
        global $wpdb;
        $params   = [];
        $where    = $this->conditions($period, 'l.scanned_at', true, $params);
        $offset   = $offset === null ? ($this->paged - 1) * self::PER_PAGE : $offset;
        $params[] = (int) $limit;
        $params[] = (int) $offset;
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT l.id, l.scanned_at, l.scan_source, t.id AS tracker_id, t.tree, t.city, t.postcode, t.label, t.short_code, t.reporting_id, tm.name AS team_name
             {$this->logs_from()} LEFT JOIN {$this->teams_table} tm ON tm.id = t.team_id
             WHERE 1=1 {$where} ORDER BY l.scanned_at DESC, l.id DESC LIMIT %d OFFSET %d",
            $params
        ));
    }

    /**
     * Visits newer than $after_id, newest first, for the live feed.
     */
    public function visits_since(array $period, $after_id, $limit = 20) {
        global $wpdb;
        $params   = [];
        $where    = $this->conditions($period, 'l.scanned_at', true, $params);
        $params[] = (int) $after_id;
        $params[] = (int) $limit;
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT l.id, l.scanned_at, l.scan_source, t.id AS tracker_id, t.tree, t.city, t.label, t.short_code, t.geo_lat, t.geo_lng
             {$this->logs_from()} WHERE 1=1 {$where} AND l.id > %d ORDER BY l.id DESC LIMIT %d",
            $params
        ));
    }

    /**
     * Where the live feed starts: the newest visit of any kind, so the first
     * check only returns visits that arrive after the page loaded.
     */
    public function latest_visit_id() {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT MAX(id) FROM {$this->log_table}");
    }

    /**
     * Visits per located QR code for the map. Codes at the same point (home
     * trees in one postcode district) share a marker.
     *
     * @return array ['points' => [...], 'unlocated' => int (visits to codes not on the map)]
     */
    public function map_points(array $period) {
        global $wpdb;
        $params = [];
        $where  = $this->conditions($period, 'l.scanned_at', true, $params);
        $social = $this->social_sql();
        $rows   = $wpdb->get_results($this->prepare(
            "SELECT t.id, t.tree, t.city, t.label, t.short_code, t.geo_lat, t.geo_lng, t.geo_key, COUNT(*) AS total, COALESCE(SUM({$social}), 0) AS social
             {$this->logs_from()} WHERE 1=1 {$where} GROUP BY t.id",
            $params
        ));

        $points    = [];
        $unlocated = 0;
        foreach ((array) $rows as $row) {
            if ($row->geo_lat === null) {
                $unlocated += (int) $row->total;
                continue;
            }
            $at = $row->geo_lat . ',' . $row->geo_lng;
            if (!isset($points[$at])) {
                $points[$at] = [
                    'lat'     => (float) $row->geo_lat,
                    'lng'     => (float) $row->geo_lng,
                    'country' => QRCodeTracker_Geocoder::country_of($row->geo_key),
                    'visits'  => 0,
                    'shares'  => 0,
                    'codes'   => [],
                    'ids'     => [],
                ];
            }
            $points[$at]['visits'] += (int) $row->total;
            $points[$at]['shares'] += (int) $row->social;
            $points[$at]['codes'][] = self::code_label($row) . ': ' . number_format_i18n((int) $row->total);
            $points[$at]['ids'][]   = (int) $row->id;
        }
        return ['points' => array_values($points), 'unlocated' => $unlocated];
    }

    public function is_social_source($source) {
        $prefix = QRCodeTracker::get_social_scan_source_prefix();
        return strpos((string) $source, $prefix) === 0;
    }

    // ------------------------------------------------------------------
    // Filter choices
    // ------------------------------------------------------------------

    /**
     * Values each filter can take, limited to the viewer's teams.
     *
     * @return array [filter key => [value => label]]
     */
    public function filter_options() {
        global $wpdb;
        $params = [];
        $teams  = $this->team_restriction($params);
        $base   = "FROM {$this->main_table} t WHERE 1=1 {$teams}";

        $options = [];
        foreach (['city' => 't.city', 'postcode' => 't.postcode', 'tree' => 't.tree', 'rid' => 't.reporting_id', 'lang' => 't.language'] as $key => $column) {
            $values = $wpdb->get_col($this->prepare("SELECT DISTINCT {$column} {$base} AND {$column} IS NOT NULL AND {$column} <> '' ORDER BY {$column}", $params));
            $options[$key] = array_combine($values, $values) ?: [];
        }
        if ($options['lang']) {
            $names = QRCodeTracker_Language::languages();
            foreach ($options['lang'] as $code => $label) {
                $options['lang'][$code] = $names[$code] ?? $label;
            }
        }

        $team_ids        = $wpdb->get_col($this->prepare("SELECT DISTINCT t.team_id {$base} AND t.team_id IS NOT NULL", $params));
        $options['team'] = $this->labels_for('team', $team_ids);
        natcasesort($options['team']);

        $codes = $wpdb->get_results($this->prepare("SELECT t.id, t.tree, t.city, t.label, t.short_code {$base}", $params));
        $options['code'] = [];
        foreach ((array) $codes as $row) {
            $options['code'][(string) $row->id] = self::code_label($row);
        }
        natcasesort($options['code']);
        return $options;
    }

    /**
     * Season years to offer, newest first: from the first logged visit to now.
     */
    public function season_years() {
        global $wpdb;
        $latest = QRCodeTracker_Seasons::latest_year();
        $first  = $wpdb->get_var("SELECT MIN(scanned_at) FROM {$this->log_table}");
        $from   = $first ? (int) substr($first, 0, 4) - 1 : $latest;
        return range($latest, min($latest, max($from, $latest - 10)));
    }
}
