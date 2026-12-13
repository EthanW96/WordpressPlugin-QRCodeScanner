<?php
/**
 * Finds a map point for each QR code from its postcode, for the Reports map.
 *
 * - UK postcodes are looked up on postcodes.io (open data, no key), up to
 *   100 per request.
 * - Home trees (codes in the Default Team or with no team) are placed at
 *   their postcode district (LS6, not LS6 2AB), which covers thousands of
 *   homes rather than about fifteen.
 * - Five-digit US ZIP codes are looked up on zippopotam.us. A ZIP already
 *   covers a whole area, so home trees use it as it is.
 *
 * Lookups run in the background (hourly, and soon after the Reports page
 * notices codes waiting), never while a page loads. Each code remembers which
 * postcode it was located from, so editing a postcode or moving a code into or
 * out of the Default Team locates it again. Postcodes that can't be found are
 * retried weekly.
 */
class QRCodeTracker_Geocoder {

    const CRON_HOOK   = 'qr_tracker_geocode';
    const RETRY_AFTER = WEEK_IN_SECONDS;
    const BATCH       = 300;

    private $main_table;
    private $teams_table;

    public function __construct($register_hooks = true) {
        global $wpdb;
        $this->main_table  = $wpdb->prefix . 'qr_tracker';
        $this->teams_table = $wpdb->prefix . 'qr_tracker_teams';
        if ($register_hooks) {
            add_action(self::CRON_HOOK, [$this, 'run']);
            add_action('init', [$this, 'ensure_schedule']);
        }
    }

    public function ensure_schedule() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'hourly', self::CRON_HOOK);
        }
    }

    public static function clear_schedule() {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /**
     * Ask for a run within the next minute (WordPress ignores repeats).
     */
    public function run_soon() {
        wp_schedule_single_event(time(), self::CRON_HOOK);
    }

    /**
     * What to look up for a postcode: "uk:LS6 2AB", "uk-district:LS6" or
     * "us:78701"; '' when it isn't a UK postcode or a US ZIP.
     */
    public static function lookup_key($postcode, $home_tree) {
        $code = strtoupper(preg_replace('/[\s-]+/', '', (string) $postcode));
        if (preg_match('/^(\d{5})(\d{4})?$/', $code, $m)) {
            return 'us:' . $m[1];
        }
        if (preg_match('/^([A-Z]{1,2}\d[A-Z\d]?)(\d[A-Z]{2})$/', $code, $m)) {
            return $home_tree ? 'uk-district:' . $m[1] : 'uk:' . $m[1] . ' ' . $m[2];
        }
        if (preg_match('/^[A-Z]{1,2}\d[A-Z\d]?$/', $code)) {
            return 'uk-district:' . $code;
        }
        return '';
    }

    public static function country_of($key) {
        return strpos((string) $key, 'us:') === 0 ? 'us' : (strpos((string) $key, 'uk') === 0 ? 'uk' : '');
    }

    private function default_team_id() {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->teams_table} WHERE name = %s", QRCodeTracker_Recipients::DEFAULT_TEAM_NAME));
    }

    /**
     * Codes whose map point is missing or out of date.
     *
     * @return array [id => lookup key] ('' key = clear the point)
     */
    public function pending($limit = 0) {
        global $wpdb;
        $default = $this->default_team_id();
        $retry   = gmdate('Y-m-d H:i:s', time() - self::RETRY_AFTER);
        $rows    = $wpdb->get_results("SELECT id, postcode, team_id, geo_key, geo_lat, geo_checked_at FROM {$this->main_table}");
        $out     = [];
        foreach ((array) $rows as $row) {
            $home = !$row->team_id || ((int) $row->team_id === $default);
            $key  = self::lookup_key($row->postcode, $home);
            $stale = (string) $row->geo_key !== $key || $row->geo_checked_at === null;
            $retry_failed = $key !== '' && $row->geo_lat === null && $row->geo_checked_at !== null && $row->geo_checked_at < $retry;
            if ($stale || $retry_failed) {
                $out[(int) $row->id] = $key;
                if ($limit && count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    public function run() {
        global $wpdb;
        $pending = $this->pending(self::BATCH);
        if (!$pending) {
            return;
        }

        $points = $this->look_up(array_unique(array_filter(array_values($pending))));
        $now    = current_time('mysql', 1);
        foreach ($pending as $id => $key) {
            $point = $points[$key] ?? null;
            if ($key !== '' && $point === false) {
                continue; // the service was unreachable; try again next run
            }
            $wpdb->update($this->main_table, [
                'geo_lat'        => $point ? $point[0] : null,
                'geo_lng'        => $point ? $point[1] : null,
                'geo_key'        => $key === '' ? null : $key,
                'geo_checked_at' => $now,
            ], ['id' => $id]);
        }
    }

    /**
     * @return array [key => [lat, lng] | null (not found) | false (service unreachable)]
     */
    private function look_up(array $keys) {
        $out = [];
        $uk  = [];
        foreach ($keys as $key) {
            list($kind, $value) = explode(':', $key, 2);
            if ($kind === 'uk') {
                $uk[$value] = $key;
            } elseif ($kind === 'uk-district') {
                $out[$key] = $this->get_point('https://api.postcodes.io/outcodes/' . rawurlencode($value), function ($body) {
                    return isset($body['result']['latitude']) ? [$body['result']['latitude'], $body['result']['longitude']] : null;
                });
            } elseif ($kind === 'us') {
                $out[$key] = $this->get_point('https://api.zippopotam.us/us/' . rawurlencode($value), function ($body) {
                    return isset($body['places'][0]['latitude']) ? [$body['places'][0]['latitude'], $body['places'][0]['longitude']] : null;
                });
            }
        }

        foreach (array_chunk(array_keys($uk), 100) as $chunk) {
            $response = wp_remote_post('https://api.postcodes.io/postcodes', [
                'timeout' => 15,
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => wp_json_encode(['postcodes' => $chunk]),
            ]);
            $body = is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200 ? null : json_decode(wp_remote_retrieve_body($response), true);
            foreach ($chunk as $postcode) {
                $out[$uk[$postcode]] = $body === null ? false : null;
            }
            foreach ((array) ($body['result'] ?? []) as $item) {
                $key = $uk[$item['query']] ?? null;
                if ($key && isset($item['result']['latitude'])) {
                    $out[$key] = [(float) $item['result']['latitude'], (float) $item['result']['longitude']];
                }
            }
        }

        // A full postcode that isn't found (often one that has been retired)
        // still shows on the map at its district.
        foreach ($uk as $postcode => $key) {
            if ($out[$key] === null) {
                $district  = 'uk-district:' . strtok($postcode, ' ');
                $out[$key] = $out[$district] ?? $this->look_up([$district])[$district];
            }
        }
        return $out;
    }

    /**
     * One GET lookup: [lat, lng], null when the service says "not found", or
     * false when it couldn't be reached.
     */
    private function get_point($url, callable $parse) {
        $response = wp_remote_get($url, ['timeout' => 10]);
        if (is_wp_error($response)) {
            return false;
        }
        $status = wp_remote_retrieve_response_code($response);
        if ($status === 404) {
            return null;
        }
        if ($status !== 200) {
            return false;
        }
        $point = $parse(json_decode(wp_remote_retrieve_body($response), true));
        return $point ? [(float) $point[0], (float) $point[1]] : null;
    }
}
