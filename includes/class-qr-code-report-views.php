<?php
/**
 * Saved views of the Reports page: a name for a set of report settings.
 *
 * A view stores settings, never data. Whoever opens one still sees only the
 * teams they have access to, so sharing a view can't reveal another team's
 * numbers.
 *
 * Anyone who can see reports can save views for themselves. Sharing with a
 * team needs membership of that team; sharing with everyone and pinning a
 * view to the top of the menu are for admins. Each user can make one view
 * their default, opened when they visit Reports without settings in the URL.
 */
class QRCodeTracker_Report_Views {

    const ACTION       = 'qr_tracker_report_view';
    const DEFAULT_META = 'qr_tracker_default_report_view';

    const PRIVATE_VIEW  = 'private';
    const TEAM_VIEW     = 'team';
    const EVERYONE_VIEW = 'everyone';

    private $teams;
    private $table;

    public function __construct($teams) {
        global $wpdb;
        $this->teams = $teams;
        $this->table = $wpdb->prefix . 'qr_tracker_report_views';
        add_action('admin_post_' . self::ACTION, [$this, 'handle_action']);
    }

    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'qr_tracker_report_views';
    }

    /**
     * New table, so creating it never touches existing data.
     */
    public static function create_table() {
        global $wpdb;
        $table   = self::table_name();
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            settings LONGTEXT NOT NULL,
            owner_id BIGINT UNSIGNED NOT NULL,
            visibility VARCHAR(10) NOT NULL DEFAULT 'private',
            team_id BIGINT UNSIGNED DEFAULT NULL,
            pinned TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY owner_id (owner_id),
            KEY visibility (visibility)
        ) {$charset};");
    }

    // ------------------------------------------------------------------
    // Who can do what
    // ------------------------------------------------------------------

    public static function can_share_widely() {
        return QRCodeTracker_Permissions::can_manage_all_teams();
    }

    private function user_team_ids() {
        $ids = [];
        foreach ((array) $this->teams->get_user_teams(get_current_user_id()) as $team) {
            $ids[] = (int) $team->id;
        }
        return $ids;
    }

    public function can_see($view) {
        if (!$view) {
            return false;
        }
        if ((int) $view->owner_id === get_current_user_id() || $view->visibility === self::EVERYONE_VIEW) {
            return true;
        }
        return $view->visibility === self::TEAM_VIEW
            && (self::can_share_widely() || in_array((int) $view->team_id, $this->user_team_ids(), true));
    }

    public function can_edit($view) {
        return $view && ((int) $view->owner_id === get_current_user_id() || self::can_share_widely());
    }

    // ------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------

    public function get($id) {
        global $wpdb;
        $view = $id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d", $id)) : null;
        return $this->can_see($view) ? $view : null;
    }

    /**
     * Every view this user may open, grouped for the menu.
     *
     * @return array ['pinned' => [], 'shared' => [], 'mine' => []]
     */
    public function visible_views() {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT * FROM {$this->table} ORDER BY name");
        $out  = ['pinned' => [], 'shared' => [], 'mine' => []];
        foreach ((array) $rows as $view) {
            if (!$this->can_see($view)) {
                continue;
            }
            if ($view->pinned) {
                $out['pinned'][] = $view;
            } elseif ((int) $view->owner_id === get_current_user_id()) {
                $out['mine'][] = $view;
            } else {
                $out['shared'][] = $view;
            }
        }
        return $out;
    }

    public function query_for($view) {
        $settings = json_decode((string) $view->settings, true);
        $query    = QRCodeTracker_Report_Query::from_request(is_array($settings) ? $settings : [], $this->teams);
        $query->view = (int) $view->id;
        return $query;
    }

    /**
     * The user's default view, if it still exists and they can still see it.
     */
    public function default_view() {
        return $this->get((int) get_user_meta(get_current_user_id(), self::DEFAULT_META, true));
    }

    private function audience($view) {
        if ($view->visibility === self::EVERYONE_VIEW) {
            $who = 'Everyone';
        } elseif ($view->visibility === self::TEAM_VIEW) {
            $team = $this->teams->get_team((int) $view->team_id);
            $who  = $team ? $team->name : 'A team';
        } else {
            $who = 'Only me';
        }
        if ((int) $view->owner_id !== get_current_user_id()) {
            $owner = get_userdata((int) $view->owner_id);
            $who  .= ' · shared by ' . ($owner ? $owner->display_name : 'a former user');
        }
        return $who;
    }

    /**
     * A view's settings, for comparing with what is on screen.
     */
    private static function settings_of(QRCodeTracker_Report_Query $query) {
        $args = $query->args();
        unset($args['page'], $args['paged'], $args['view']);
        return $args;
    }

    // ------------------------------------------------------------------
    // Page controls
    // ------------------------------------------------------------------

    /**
     * The "View" menu and "Save view" form at the top of the Reports page.
     */
    public function render_controls(QRCodeTracker_Report_Query $query) {
        $current = $query->view ? $this->get($query->view) : null;
        $edited  = $current && json_decode((string) $current->settings, true) != self::settings_of($query);
        $default = $this->default_view();

        echo '<details class="qr-rp-pop qr-rp-views"><summary class="button">View: <b>'
            . esc_html($current ? $current->name . ($edited ? ' (changed)' : '') : 'Custom') . '</b> ▾</summary><div class="qr-rp-menu">';
        $groups = $this->visible_views();
        foreach (['pinned' => 'Pinned', 'shared' => 'Shared with me', 'mine' => 'My views'] as $key => $label) {
            if (!$groups[$key]) {
                continue;
            }
            echo '<h3>' . esc_html($label) . '</h3><ul>';
            foreach ($groups[$key] as $view) {
                $mark = $default && (int) $default->id === (int) $view->id ? ' · your default' : '';
                echo '<li><a href="' . esc_url($this->query_for($view)->url()) . '">' . esc_html($view->name)
                    . '<small>' . esc_html($this->audience($view) . $mark) . '</small></a></li>';
            }
            echo '</ul>';
        }
        if (!array_filter($groups)) {
            echo '<p class="description">No saved views yet. Set up the filters you want, then use Save view.</p>';
        }
        echo '<h3>Start again</h3><ul><li><a href="' . esc_url((new QRCodeTracker_Report_Query($this->teams))->url()) . '">Clear all filters</a></li></ul>';
        echo '</div></details>';

        $this->render_save_form($query, $current, $edited, $default);
    }

    private function render_save_form(QRCodeTracker_Report_Query $query, $current, $edited, $default) {
        $settings = wp_json_encode(self::settings_of($query));
        $teams    = (array) $this->teams->get_user_teams(get_current_user_id());
        if (self::can_share_widely()) {
            $teams = (array) $this->teams->get_all_teams();
        }

        echo '<details class="qr-rp-pop qr-rp-save"><summary class="button">' . ($current ? 'Saved view ▾' : 'Save view') . '</summary><div class="qr-rp-menu">';

        if ($current && $this->can_edit($current)) {
            echo '<div class="qr-rp-view-actions">';
            if ($edited) {
                echo $this->action_form('update', $current->id, 'Save changes to “' . $current->name . '”', $settings, true);
            }
            $is_default = $default && (int) $default->id === (int) $current->id;
            echo $this->action_form('default', $is_default ? 0 : $current->id, $is_default ? 'Stop opening this by default' : 'Open this view by default');
            if (self::can_share_widely()) {
                echo $this->action_form('pin', $current->id, $current->pinned ? 'Unpin from the menu' : 'Pin to the top of the menu');
            }
            echo $this->action_form('delete', $current->id, 'Delete this view', '', false, 'Delete “' . $current->name . '” for everyone it is shared with?');
            echo '</div><h3>Or save as a new view</h3>';
        } elseif ($current) {
            $is_default = $default && (int) $default->id === (int) $current->id;
            echo '<div class="qr-rp-view-actions">' . $this->action_form('default', $is_default ? 0 : $current->id, $is_default ? 'Stop opening this by default' : 'Open this view by default') . '</div><h3>Save these settings as your own view</h3>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="qr-rp-save-form">';
        echo $this->hidden_fields('save', 0, $settings);
        echo '<label>Name <input type="text" name="name" maxlength="100" required placeholder="e.g. Leeds trees this Advent"></label>';
        echo '<fieldset><legend>Who can use it</legend>';
        echo '<label><input type="radio" name="visibility" value="private" checked> Only me</label>';
        if ($teams) {
            echo '<label><input type="radio" name="visibility" value="team"> My team: <select name="team_id">';
            foreach ($teams as $team) {
                echo '<option value="' . esc_attr($team->id) . '">' . esc_html($team->name) . '</option>';
            }
            echo '</select></label>';
        }
        if (self::can_share_widely()) {
            echo '<label><input type="radio" name="visibility" value="everyone"> Everyone who can see reports</label>';
            echo '<label><input type="checkbox" name="pinned" value="1"> Pin to the top of the menu</label>';
        }
        echo '</fieldset>';
        echo '<p class="description">A view saves these settings, not the numbers. Everyone who opens it sees only their own teams’ QR codes.</p>';
        echo '<button class="button button-primary">Save view</button></form>';
        echo '</div></details>';
    }

    private function hidden_fields($do, $id, $settings = '') {
        return '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="do" value="' . esc_attr($do) . '">'
            . '<input type="hidden" name="view_id" value="' . esc_attr((int) $id) . '">'
            . '<input type="hidden" name="settings" value="' . esc_attr($settings) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false);
    }

    private function action_form($do, $id, $label, $settings = '', $primary = false, $confirm = '') {
        $onsubmit = $confirm ? ' onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ')"' : '';
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . $onsubmit . '>' . $this->hidden_fields($do, $id, $settings)
            . '<button class="button' . ($primary ? ' button-primary' : ($do === 'delete' ? ' qr-rp-danger' : '')) . '">' . esc_html($label) . '</button></form>';
    }

    // ------------------------------------------------------------------
    // Saving
    // ------------------------------------------------------------------

    public function handle_action() {
        if (!QRCodeTracker_Permissions::can_view_reports()) {
            QRCodeTracker_Permissions::die_with_permission_error('qr_tracker_view_reports');
        }
        check_admin_referer(self::ACTION);
        global $wpdb;

        $do   = sanitize_key($_POST['do'] ?? '');
        $id   = absint($_POST['view_id'] ?? 0);
        $view = $id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE id = %d", $id)) : null;
        $now  = current_time('mysql', 1);

        if ($do === 'save') {
            $query = $this->query_from_post();
            $name  = trim(sanitize_text_field(wp_unslash($_POST['name'] ?? '')));
            if ($name === '') {
                wp_safe_redirect($query->url());
                exit;
            }
            list($visibility, $team_id) = $this->allowed_audience(sanitize_key($_POST['visibility'] ?? ''), absint($_POST['team_id'] ?? 0));
            $wpdb->insert($this->table, [
                'name'       => mb_substr($name, 0, 100),
                'settings'   => wp_json_encode(self::settings_of($query)),
                'owner_id'   => get_current_user_id(),
                'visibility' => $visibility,
                'team_id'    => $team_id,
                'pinned'     => self::can_share_widely() && !empty($_POST['pinned']) ? 1 : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $query->view = (int) $wpdb->insert_id;
            wp_safe_redirect($query->url());
            exit;
        }

        if ($do === 'default') {
            if ($id && !$this->can_see($view)) {
                wp_die('That view no longer exists or is not shared with you.');
            }
            $id ? update_user_meta(get_current_user_id(), self::DEFAULT_META, $id) : delete_user_meta(get_current_user_id(), self::DEFAULT_META);
            wp_safe_redirect(wp_get_referer() ?: (new QRCodeTracker_Report_Query($this->teams))->url());
            exit;
        }

        if (!$this->can_edit($view)) {
            wp_die('You can only change views you saved.');
        }

        if ($do === 'update') {
            $query = $this->query_from_post();
            $wpdb->update($this->table, ['settings' => wp_json_encode(self::settings_of($query)), 'updated_at' => $now], ['id' => $id]);
            $query->view = $id;
            wp_safe_redirect($query->url());
            exit;
        }
        if ($do === 'pin' && self::can_share_widely()) {
            $wpdb->update($this->table, ['pinned' => $view->pinned ? 0 : 1, 'updated_at' => $now], ['id' => $id]);
            wp_safe_redirect($this->query_for($view)->url());
            exit;
        }
        if ($do === 'delete') {
            $wpdb->delete($this->table, ['id' => $id]);
            $query = $this->query_for($view);
            $query->view = 0;
            wp_safe_redirect($query->url());
            exit;
        }
        wp_die('Unknown action.');
    }

    private function query_from_post() {
        $settings = json_decode(wp_unslash((string) ($_POST['settings'] ?? '')), true);
        return QRCodeTracker_Report_Query::from_request(is_array($settings) ? wp_slash($settings) : [], $this->teams);
    }

    /**
     * The widest sharing this user may choose, falling back to private.
     */
    private function allowed_audience($visibility, $team_id) {
        if ($visibility === self::EVERYONE_VIEW && self::can_share_widely()) {
            return [self::EVERYONE_VIEW, null];
        }
        if ($visibility === self::TEAM_VIEW && $team_id && (self::can_share_widely() || in_array($team_id, $this->user_team_ids(), true))) {
            return [self::TEAM_VIEW, $team_id];
        }
        return [self::PRIVATE_VIEW, null];
    }
}
