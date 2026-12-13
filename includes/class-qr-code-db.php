<?php
// Database install/upgrade logic for QR Code Tracker
class QRCodeTracker_DB {
    private $main_table;
    private $log_table;
    private $teams_table;
    private $user_teams_table;
    private $access_requests_table;
    private $aliases_table;
    private $merges_table;
    private $clicks_table;
    private $recipient_links_table;
    private $engagement_table;

    public function __construct() {
        global $wpdb;
        $this->main_table = $wpdb->prefix . 'qr_tracker';
        $this->log_table = $wpdb->prefix . 'qr_tracker_logs';
        $this->teams_table = $wpdb->prefix . 'qr_tracker_teams';
        $this->user_teams_table = $wpdb->prefix . 'qr_tracker_user_teams';
        $this->access_requests_table = $wpdb->prefix . 'qr_tracker_access_requests';
        $this->aliases_table = $wpdb->prefix . 'qr_tracker_aliases';
        $this->merges_table = $wpdb->prefix . 'qr_tracker_merges';
        $this->clicks_table = $wpdb->prefix . 'qr_tracker_clicks';
        $this->recipient_links_table = $wpdb->prefix . 'qr_tracker_recipient_links';
        $this->engagement_table = $wpdb->prefix . 'qr_tracker_engagement';
    }

    public function install() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        
        // Main QR tracker table
        $sql_main = "CREATE TABLE {$this->main_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            url TEXT NOT NULL,
            short_code VARCHAR(16) DEFAULT NULL,
            edit_token VARCHAR(64) DEFAULT NULL,
            postcode VARCHAR(32),
            city VARCHAR(64),
            tree VARCHAR(64),
            label VARCHAR(100),
            reporting_id VARCHAR(64),
            scan_count BIGINT UNSIGNED DEFAULT 0,
            social_share_count BIGINT UNSIGNED DEFAULT 0,
            last_scanned DATETIME DEFAULT NULL,
            last_social_shared DATETIME DEFAULT NULL,
            message_1 LONGTEXT,
            message_2 LONGTEXT,
            show_popup TINYINT(1) DEFAULT 1,
            shop_link VARCHAR(255),
            shop_logo VARCHAR(255),
            show_shop_link TINYINT(1) DEFAULT 1,
            church_org_website VARCHAR(255),
            language VARCHAR(16) DEFAULT NULL,
            geo_lat DECIMAL(9,6) DEFAULT NULL,
            geo_lng DECIMAL(9,6) DEFAULT NULL,
            geo_key VARCHAR(40) DEFAULT NULL,
            geo_checked_at DATETIME DEFAULT NULL,
            team_id BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY team_id (team_id),
            KEY short_code (short_code),
            KEY edit_token (edit_token),
            KEY postcode (postcode),
            KEY city (city),
            KEY tree (tree)
        ) $charset_collate;";
        
        // Scan logs table
        $sql_log = "CREATE TABLE {$this->log_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            tracker_id BIGINT UNSIGNED NOT NULL,
            postcode VARCHAR(32),
            city VARCHAR(64),
            tree VARCHAR(64),
            scanned_at DATETIME NOT NULL,
            scan_source VARCHAR(32) DEFAULT 'unknown',
            request_uri VARCHAR(255) DEFAULT NULL,
            visitor_hash VARCHAR(64) DEFAULT NULL,
            PRIMARY KEY (id),
            KEY tracker_id (tracker_id),
            KEY scanned_at (scanned_at),
            KEY postcode (postcode),
            KEY tree (tree),
            KEY city (city),
            KEY scan_source (scan_source),
            KEY visitor_hash (visitor_hash),
            KEY postcode_tree (postcode, tree),
            KEY scanned_at_postcode (scanned_at, postcode),
            KEY scanned_at_tree (scanned_at, tree)
        ) $charset_collate;";
        
        // Teams/Areas table
        $sql_teams = "CREATE TABLE {$this->teams_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            description TEXT,
            city VARCHAR(64),
            postcode VARCHAR(32),
            is_private TINYINT(1) DEFAULT 0,
            prefill_message_1 LONGTEXT,
            lock_message_1 TINYINT(1) DEFAULT 0,
            prefill_message_2 LONGTEXT,
            lock_message_2 TINYINT(1) DEFAULT 0,
            prefill_church_org_website VARCHAR(255),
            lock_church_org_website TINYINT(1) DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY city (city),
            KEY postcode (postcode)
        ) $charset_collate;";
        
        // User-Team relationships table
        $sql_user_teams = "CREATE TABLE {$this->user_teams_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            team_id BIGINT UNSIGNED NOT NULL,
            role ENUM('admin', 'member') DEFAULT 'member',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY user_team (user_id, team_id),
            KEY user_id (user_id),
            KEY team_id (team_id)
        ) $charset_collate;";

        $sql_access_requests = "CREATE TABLE {$this->access_requests_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            qr_id BIGINT UNSIGNED NOT NULL,
            team_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            status ENUM('pending', 'approved', 'denied') DEFAULT 'pending',
            requested_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            reviewed_at DATETIME DEFAULT NULL,
            reviewed_by BIGINT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY qr_user (qr_id, user_id),
            KEY team_id (team_id),
            KEY status (status)
        ) $charset_collate;";
        
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql_main);
        dbDelta($sql_log);
        dbDelta($sql_teams);
        dbDelta($sql_user_teams);
        dbDelta($sql_access_requests);
        $this->create_merge_tables();
        $this->create_update_email_tables();
        $this->create_engagement_table();

        // Insert default team if none exists
        $this->insert_default_team();
    }

    public function maybe_upgrade_schema() {
        global $wpdb;

        // Check if teams table exists
        $teams_table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$this->teams_table}'");
        if (!$teams_table_exists) {
            $this->create_teams_tables();
        }

        $access_requests_exists = $wpdb->get_var("SHOW TABLES LIKE '{$this->access_requests_table}'");
        if (!$access_requests_exists) {
            $this->create_access_requests_table();
        }

        $aliases_exists = $wpdb->get_var("SHOW TABLES LIKE '{$this->aliases_table}'");
        $merges_exists  = $wpdb->get_var("SHOW TABLES LIKE '{$this->merges_table}'");
        if (!$aliases_exists || !$merges_exists) {
            $this->create_merge_tables();
        }

        $clicks_exists = $wpdb->get_var("SHOW TABLES LIKE '{$this->clicks_table}'");
        $links_exists  = $wpdb->get_var("SHOW TABLES LIKE '{$this->recipient_links_table}'");
        if (!$clicks_exists || !$links_exists) {
            $this->create_update_email_tables();
        }

        if (!$wpdb->get_var("SHOW TABLES LIKE '{$this->engagement_table}'")) {
            $this->create_engagement_table();
        }

        require_once __DIR__ . '/class-qr-code-report-views.php';
        if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', QRCodeTracker_Report_Views::table_name()))) {
            QRCodeTracker_Report_Views::create_table();
        }
        
        // Check if team_id column exists in main table
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'team_id'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN team_id BIGINT UNSIGNED DEFAULT NULL AFTER show_shop_link");
            $wpdb->query("ALTER TABLE {$this->main_table} ADD INDEX team_id (team_id)");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'short_code'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN short_code VARCHAR(16) DEFAULT NULL AFTER url");
            $wpdb->query("ALTER TABLE {$this->main_table} ADD INDEX short_code (short_code)");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'edit_token'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN edit_token VARCHAR(64) DEFAULT NULL AFTER short_code");
            $wpdb->query("ALTER TABLE {$this->main_table} ADD INDEX edit_token (edit_token)");
        }
        
        // Existing upgrade logic
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'message_1'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN message_1 LONGTEXT AFTER last_scanned");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'message_2'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN message_2 LONGTEXT AFTER message_1");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'show_popup'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN show_popup TINYINT(1) DEFAULT 1 AFTER message_2");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'tree'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN tree VARCHAR(64) AFTER postcode");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'reporting_id'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN reporting_id VARCHAR(64) AFTER label");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'social_share_count'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN social_share_count BIGINT UNSIGNED DEFAULT 0 AFTER scan_count");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'last_social_shared'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN last_social_shared DATETIME DEFAULT NULL AFTER last_scanned");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->log_table} LIKE 'postcode'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->log_table} ADD COLUMN postcode VARCHAR(32) AFTER tracker_id");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->log_table} LIKE 'tree'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->log_table} ADD COLUMN tree VARCHAR(64) AFTER postcode");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->log_table} LIKE 'scan_source'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->log_table} ADD COLUMN scan_source VARCHAR(32) DEFAULT 'unknown' AFTER scanned_at");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->log_table} LIKE 'request_uri'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->log_table} ADD COLUMN request_uri VARCHAR(255) DEFAULT NULL AFTER scan_source");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->log_table} LIKE 'visitor_hash'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->log_table} ADD COLUMN visitor_hash VARCHAR(64) DEFAULT NULL AFTER request_uri");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'city'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN city VARCHAR(64) AFTER postcode");
        }
        
        // Add shop link and logo fields
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'shop_link'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN shop_link VARCHAR(255) AFTER show_popup");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'shop_logo'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN shop_logo VARCHAR(255) AFTER shop_link");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'show_shop_link'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN show_shop_link TINYINT(1) DEFAULT 1 AFTER shop_logo");
        }
        
        // Add church_org_website column to main table
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'church_org_website'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN church_org_website VARCHAR(255) AFTER show_shop_link");
        }

        // Per-QR-code WPML language (blank = site default). New and empty,
        // so adding it never changes how an existing code behaves.
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'language'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN language VARCHAR(16) DEFAULT NULL AFTER church_org_website");
        }

        // Map point for the Reports map, filled in the background from the
        // postcode (see QRCodeTracker_Geocoder). New and empty.
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'geo_lat'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN geo_lat DECIMAL(9,6) DEFAULT NULL, ADD COLUMN geo_lng DECIMAL(9,6) DEFAULT NULL, ADD COLUMN geo_key VARCHAR(40) DEFAULT NULL, ADD COLUMN geo_checked_at DATETIME DEFAULT NULL");
        }

        // Add is_private column to teams table
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->teams_table} LIKE 'is_private'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->teams_table} ADD COLUMN is_private TINYINT(1) DEFAULT 0 AFTER postcode");
        }

        // Add prefill message columns to teams table
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->teams_table} LIKE 'prefill_message_1'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->teams_table} ADD COLUMN prefill_message_1 LONGTEXT AFTER is_private");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->teams_table} LIKE 'prefill_message_2'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->teams_table} ADD COLUMN prefill_message_2 LONGTEXT AFTER prefill_message_1");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->teams_table} LIKE 'lock_message_1'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->teams_table} ADD COLUMN lock_message_1 TINYINT(1) DEFAULT 0 AFTER prefill_message_1");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->teams_table} LIKE 'lock_message_2'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->teams_table} ADD COLUMN lock_message_2 TINYINT(1) DEFAULT 0 AFTER prefill_message_2");
        }

        // Add prefill/lock columns for the Church / Organisation Website Link
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->teams_table} LIKE 'prefill_church_org_website'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->teams_table} ADD COLUMN prefill_church_org_website VARCHAR(255) AFTER lock_message_2");
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->teams_table} LIKE 'lock_church_org_website'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->teams_table} ADD COLUMN lock_church_org_website TINYINT(1) DEFAULT 0 AFTER prefill_church_org_website");
        }

        // Add created_at to main table
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$this->main_table} LIKE 'created_at'");
        if (empty($columns)) {
            $wpdb->query("ALTER TABLE {$this->main_table} ADD COLUMN created_at DATETIME DEFAULT CURRENT_TIMESTAMP AFTER team_id");
            // Backfill with the earliest scan from logs; rows with no log entries keep the ALTER timestamp.
            $wpdb->query("
                UPDATE {$this->main_table} main
                INNER JOIN (
                    SELECT tracker_id, MIN(scanned_at) AS earliest_scan
                    FROM {$this->log_table}
                    GROUP BY tracker_id
                ) earliest ON main.id = earliest.tracker_id
                SET main.created_at = earliest.earliest_scan
            ");
        }

        // Add performance indexes for existing installations
        $this->add_performance_indexes();
        $this->populate_missing_short_codes();
        $this->populate_missing_edit_tokens();
    }
    
    private function create_teams_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        
        // Teams/Areas table
        $sql_teams = "CREATE TABLE {$this->teams_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            description TEXT,
            city VARCHAR(64),
            postcode VARCHAR(32),
            is_private TINYINT(1) DEFAULT 0,
            prefill_message_1 LONGTEXT,
            lock_message_1 TINYINT(1) DEFAULT 0,
            prefill_message_2 LONGTEXT,
            lock_message_2 TINYINT(1) DEFAULT 0,
            prefill_church_org_website VARCHAR(255),
            lock_church_org_website TINYINT(1) DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY city (city),
            KEY postcode (postcode)
        ) $charset_collate;";
        
        // User-Team relationships table
        $sql_user_teams = "CREATE TABLE {$this->user_teams_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            team_id BIGINT UNSIGNED NOT NULL,
            role ENUM('admin', 'member') DEFAULT 'member',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY user_team (user_id, team_id),
            KEY user_id (user_id),
            KEY team_id (team_id)
        ) $charset_collate;";
        
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql_teams);
        dbDelta($sql_user_teams);
        
        // Insert default team if none exists
        $this->insert_default_team();
    }

    private function create_access_requests_table() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $sql_access_requests = "CREATE TABLE {$this->access_requests_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            qr_id BIGINT UNSIGNED NOT NULL,
            team_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            status ENUM('pending', 'approved', 'denied') DEFAULT 'pending',
            requested_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            reviewed_at DATETIME DEFAULT NULL,
            reviewed_by BIGINT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY qr_user (qr_id, user_id),
            KEY team_id (team_id),
            KEY status (status)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql_access_requests);
    }

    /**
     * Tables backing the merge tool. Both are new, so creating them never
     * touches existing data.
     *
     * - aliases: keeps a merged-away QR code's printed short code, URL and
     *   postcode/city/tree resolving to the QR code it was merged into. The
     *   scan path only consults it after every normal lookup has failed.
     * - merges: an audit record per merge, including a full JSON snapshot of
     *   every row the merge removed or changed, so no merge is unrecoverable.
     */
    private function create_merge_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $sql_aliases = "CREATE TABLE {$this->aliases_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            merge_id BIGINT UNSIGNED NOT NULL,
            original_tracker_id BIGINT UNSIGNED NOT NULL,
            target_tracker_id BIGINT UNSIGNED NOT NULL,
            short_code VARCHAR(16) DEFAULT NULL,
            url TEXT,
            postcode VARCHAR(32),
            city VARCHAR(64),
            tree VARCHAR(64),
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY merge_id (merge_id),
            KEY target_tracker_id (target_tracker_id),
            KEY short_code (short_code),
            KEY location (postcode, city, tree),
            KEY url (url(191))
        ) $charset_collate;";

        $sql_merges = "CREATE TABLE {$this->merges_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            merged_by BIGINT UNSIGNED NOT NULL,
            merged_at DATETIME NOT NULL,
            kept_ids TEXT NOT NULL,
            removed_ids TEXT NOT NULL,
            plan LONGTEXT NOT NULL,
            snapshot LONGTEXT NOT NULL,
            PRIMARY KEY (id),
            KEY merged_at (merged_at)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql_aliases);
        dbDelta($sql_merges);
    }

    /**
     * How long each tracked visit kept the tree page visible. New, so
     * creating it never touches existing data. One row per scan-log row; the
     * QR code is found through the log, so engagement follows the visit when
     * a merge moves it.
     */
    private function create_engagement_table() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$this->engagement_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            log_id BIGINT UNSIGNED NOT NULL,
            seconds INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY log_id (log_id)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Tables backing the purchaser update emails. Both are new, so creating
     * them never touches existing data.
     *
     * - clicks: one row per click on a tree's Church / Organisation Website
     *   button. Kept apart from the scan logs so scan counts and every report
     *   are unaffected.
     * - recipient_links: which email receives updates about which QR code.
     *   One row per (email, QR code); is_removed keeps an admin's removal so
     *   automatic linking never re-adds it.
     */
    private function create_update_email_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $sql_clicks = "CREATE TABLE {$this->clicks_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            tracker_id BIGINT UNSIGNED NOT NULL,
            clicked_at DATETIME NOT NULL,
            visitor_hash VARCHAR(64) DEFAULT NULL,
            PRIMARY KEY (id),
            KEY tracker_id (tracker_id),
            KEY clicked_at (clicked_at)
        ) $charset_collate;";

        $sql_links = "CREATE TABLE {$this->recipient_links_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            email VARCHAR(190) NOT NULL,
            name VARCHAR(190) DEFAULT NULL,
            tracker_id BIGINT UNSIGNED NOT NULL,
            order_id BIGINT UNSIGNED DEFAULT NULL,
            source VARCHAR(16) NOT NULL DEFAULT 'manual',
            is_manual TINYINT(1) NOT NULL DEFAULT 0,
            is_removed TINYINT(1) NOT NULL DEFAULT 0,
            updated_by BIGINT UNSIGNED DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY email_tracker (email, tracker_id),
            KEY tracker_id (tracker_id),
            KEY order_id (order_id)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql_clicks);
        dbDelta($sql_links);
    }

    private function insert_default_team() {
        global $wpdb;
        
        // Check if any teams exist
        $team_count = $wpdb->get_var("SELECT COUNT(*) FROM {$this->teams_table}");
        
        if ($team_count == 0) {
            // Insert default team
            $wpdb->insert($this->teams_table, [
                'name' => 'Default Team',
                'description' => 'Default team for existing QR codes',
                'city' => 'Default',
                'postcode' => 'DEFAULT'
            ]);
            
            $default_team_id = $wpdb->insert_id;
            
            // Assign all existing QR codes to default team
            $wpdb->query("UPDATE {$this->main_table} SET team_id = {$default_team_id} WHERE team_id IS NULL");
            
            // Assign current user to default team as admin
            $current_user_id = get_current_user_id();
            if ($current_user_id) {
                $wpdb->insert($this->user_teams_table, [
                    'user_id' => $current_user_id,
                    'team_id' => $default_team_id,
                    'role' => 'admin'
                ]);
            }
        }
    }
    
    private function add_performance_indexes() {
        global $wpdb;
        
        // Check and add indexes for log table
        $indexes = $wpdb->get_results("SHOW INDEX FROM {$this->log_table}");
        $existing_indexes = array_column($indexes, 'Key_name');
        
        $required_indexes = [
            'scanned_at' => 'scanned_at',
            'postcode' => 'postcode', 
            'tree' => 'tree',
            'city' => 'city',
            'scan_source' => 'scan_source',
            'visitor_hash' => 'visitor_hash',
            'postcode_tree' => 'postcode, tree',
            'scanned_at_postcode' => 'scanned_at, postcode',
            'scanned_at_tree' => 'scanned_at, tree'
        ];
        
        foreach ($required_indexes as $index_name => $columns) {
            if (!in_array($index_name, $existing_indexes)) {
                $wpdb->query("ALTER TABLE {$this->log_table} ADD INDEX {$index_name} ({$columns})");
            }
        }
    }

    private function generate_unique_short_code($length = 6) {
        $characters = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $max_index = strlen($characters) - 1;

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = '';
            for ($i = 0; $i < $length; $i++) {
                $code .= $characters[random_int(0, $max_index)];
            }

            if (!QRCodeTracker_Aliases::is_short_code_taken($code)) {
                return $code;
            }
        }

        do {
            $fallback = strtolower(wp_generate_password($length + 2, false, false));
        } while (QRCodeTracker_Aliases::is_short_code_taken($fallback));

        return $fallback;
    }

    private function populate_missing_short_codes() {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT id FROM {$this->main_table} WHERE short_code IS NULL OR short_code = ''");
        if (empty($rows)) {
            return;
        }

        foreach ($rows as $row) {
            $wpdb->update(
                $this->main_table,
                ['short_code' => $this->generate_unique_short_code()],
                ['id' => $row->id]
            );
        }
    }

    private function generate_unique_edit_token($length = 32) {
        global $wpdb;

        do {
            $token = strtolower(wp_generate_password($length, false, false));
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->main_table} WHERE edit_token = %s LIMIT 1",
                $token
            ));
        } while ($exists);

        return $token;
    }

    private function populate_missing_edit_tokens() {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT id FROM {$this->main_table} WHERE edit_token IS NULL OR edit_token = ''");
        if (empty($rows)) {
            return;
        }

        foreach ($rows as $row) {
            $wpdb->update(
                $this->main_table,
                ['edit_token' => $this->generate_unique_edit_token()],
                ['id' => $row->id]
            );
        }
    }

    public static function uninstall() {
        $delete_on_uninstall = get_option('qr_tracker_delete_on_uninstall', 0);

        if ($delete_on_uninstall) {
            global $wpdb;
            $main_table = $wpdb->prefix . 'qr_tracker';
            $log_table = $wpdb->prefix . 'qr_tracker_logs';
            $teams_table = $wpdb->prefix . 'qr_tracker_teams';
            $user_teams_table = $wpdb->prefix . 'qr_tracker_user_teams';
            $access_requests_table = $wpdb->prefix . 'qr_tracker_access_requests';

            $wpdb->query("DROP TABLE IF EXISTS {$main_table}");
            $wpdb->query("DROP TABLE IF EXISTS {$log_table}");
            $wpdb->query("DROP TABLE IF EXISTS {$teams_table}");
            $wpdb->query("DROP TABLE IF EXISTS {$user_teams_table}");
            $wpdb->query("DROP TABLE IF EXISTS {$access_requests_table}");
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}qr_tracker_aliases");
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}qr_tracker_merges");
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}qr_tracker_clicks");
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}qr_tracker_recipient_links");
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}qr_tracker_engagement");
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}qr_tracker_report_views");

            delete_option('qr_tracker_delete_on_uninstall');
            delete_option('qr_tracker_has_aliases');
            delete_option('qr_tracker_tree_product_ids');
            delete_option('qr_tracker_welcome_email_enabled');
            delete_option('qr_tracker_welcome_email_subject');
            delete_option('qr_tracker_welcome_email_body');
            delete_option('qr_tracker_product_emails');
        }
    }
} 
