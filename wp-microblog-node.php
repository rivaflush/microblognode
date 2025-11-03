<?php
/**
 * Plugin Name: Microblog Federation Suite
 * Description: Provides private microblog nodes and a trunk aggregator with voting, threading, moderation, and REST federation between WordPress sites.
 * Version: 0.1.0
 * Author: GPT-5 Codex
 * License: GPL2
 */

if (!defined('ABSPATH')) {
    exit;
}

define('MB_MICROBLOG_VERSION', '0.1.0');
define('MB_MICROBLOG_DB_VERSION', '2024110201');
define('MB_MICROBLOG_EVENT_HOOK', 'mb_microblog_process_events');

/**
 * Activation / Deactivation
 */
register_activation_hook(__FILE__, ['MB_Microblog_Installer', 'activate']);
register_deactivation_hook(__FILE__, ['MB_Microblog_Installer', 'deactivate']);

final class MB_Microblog_Installer
{
    public static function activate(): void
    {
        self::create_tables();
        self::schedule_events();
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(MB_MICROBLOG_EVENT_HOOK);
    }

    private static function schedule_events(): void
    {
        if (!wp_next_scheduled(MB_MICROBLOG_EVENT_HOOK)) {
            wp_schedule_event(time() + 60, 'minute', MB_MICROBLOG_EVENT_HOOK);
        }
    }

    private static function create_tables(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $prefix = $wpdb->prefix;

        $tables = [];

        $tables[] = "CREATE TABLE {$prefix}mb_posts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            uuid CHAR(36) NOT NULL,
            origin_site VARCHAR(191) NOT NULL,
            origin_post_uuid CHAR(36) DEFAULT NULL,
            author_wp_user BIGINT UNSIGNED DEFAULT NULL,
            author_external_id VARCHAR(191) NOT NULL DEFAULT '',
            author_display VARCHAR(191) DEFAULT NULL,
            author_profile_url VARCHAR(255) DEFAULT NULL,
            visibility VARCHAR(20) NOT NULL DEFAULT 'public',
            content LONGTEXT NOT NULL,
            media LONGTEXT DEFAULT NULL,
            metadata LONGTEXT DEFAULT NULL,
            source_url VARCHAR(255) DEFAULT NULL,
            published_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            status VARCHAR(20) NOT NULL DEFAULT 'published',
            cached_upvotes INT NOT NULL DEFAULT 0,
            cached_downvotes INT NOT NULL DEFAULT 0,
            cached_comment_count INT NOT NULL DEFAULT 0,
            score DOUBLE NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY uuid (uuid),
            KEY origin_site (origin_site),
            KEY published_at (published_at),
            KEY visibility (visibility),
            KEY status (status)
        ) $charset_collate;";

        $tables[] = "CREATE TABLE {$prefix}mb_comments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            uuid CHAR(36) NOT NULL,
            post_uuid CHAR(36) NOT NULL,
            origin_site VARCHAR(191) NOT NULL,
            parent_uuid CHAR(36) DEFAULT NULL,
            path VARCHAR(255) DEFAULT NULL,
            depth TINYINT NOT NULL DEFAULT 0,
            author_wp_user BIGINT UNSIGNED DEFAULT NULL,
            author_external_id VARCHAR(191) NOT NULL DEFAULT '',
            author_display VARCHAR(191) DEFAULT NULL,
            content LONGTEXT NOT NULL,
            visibility VARCHAR(20) NOT NULL DEFAULT 'public',
            published_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            status VARCHAR(20) NOT NULL DEFAULT 'published',
            cached_upvotes INT NOT NULL DEFAULT 0,
            cached_downvotes INT NOT NULL DEFAULT 0,
            score DOUBLE NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uuid (uuid),
            KEY post_uuid (post_uuid),
            KEY origin_site (origin_site),
            KEY status (status)
        ) $charset_collate;";

        $tables[] = "CREATE TABLE {$prefix}mb_votes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            uuid CHAR(36) NOT NULL,
            resource_type VARCHAR(20) NOT NULL,
            resource_uuid CHAR(36) NOT NULL,
            origin_site VARCHAR(191) NOT NULL,
            voter_wp_user BIGINT UNSIGNED DEFAULT NULL,
            voter_external_id VARCHAR(191) NOT NULL DEFAULT '',
            vote_value TINYINT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            UNIQUE KEY uuid (uuid),
            UNIQUE KEY unique_vote (resource_type, resource_uuid, voter_external_id, origin_site),
            KEY created_at (created_at)
        ) $charset_collate;";

        $tables[] = "CREATE TABLE {$prefix}mb_follows (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            uuid CHAR(36) NOT NULL,
            follower_external_id VARCHAR(191) NOT NULL DEFAULT '',
            follower_wp_user BIGINT UNSIGNED DEFAULT NULL,
            followee_external_id VARCHAR(191) NOT NULL DEFAULT '',
            followee_origin_site VARCHAR(191) NOT NULL DEFAULT '',
            followee_profile_url VARCHAR(255) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            UNIQUE KEY follow_pair (follower_external_id, followee_external_id, followee_origin_site)
        ) $charset_collate;";

        $tables[] = "CREATE TABLE {$prefix}mb_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_uuid CHAR(36) NOT NULL,
            direction VARCHAR(20) NOT NULL,
            target_site VARCHAR(191) DEFAULT '',
            event_type VARCHAR(50) NOT NULL,
            payload LONGTEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            attempts INT NOT NULL DEFAULT 0,
            last_error TEXT,
            scheduled_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            UNIQUE KEY event_uuid (event_uuid),
            KEY status (status),
            KEY scheduled_at (scheduled_at)
        ) $charset_collate;";

        $tables[] = "CREATE TABLE {$prefix}mb_notifications (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            notification_type VARCHAR(50) NOT NULL,
            payload LONGTEXT,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            KEY user_id (user_id),
            KEY is_read (is_read)
        ) $charset_collate;";

        $tables[] = "CREATE TABLE {$prefix}mb_nodes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            slug VARCHAR(191) NOT NULL,
            name VARCHAR(191) DEFAULT NULL,
            base_url VARCHAR(255) NOT NULL,
            shared_secret VARCHAR(191) NOT NULL,
            application_user VARCHAR(191) DEFAULT NULL,
            application_password TEXT DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            last_seen DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            UNIQUE KEY slug (slug),
            UNIQUE KEY base_url (base_url)
        ) $charset_collate;";

        $tables[] = "CREATE TABLE {$prefix}mb_reports (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            report_uuid CHAR(36) NOT NULL,
            resource_type VARCHAR(20) NOT NULL,
            resource_uuid CHAR(36) NOT NULL,
            reporter_user_id BIGINT UNSIGNED DEFAULT NULL,
            reporter_external_id VARCHAR(191) NOT NULL DEFAULT '',
            reason VARCHAR(191) DEFAULT NULL,
            notes TEXT,
            status VARCHAR(20) NOT NULL DEFAULT 'open',
            resolution VARCHAR(191) DEFAULT NULL,
            resolved_by BIGINT UNSIGNED DEFAULT NULL,
            resolved_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            UNIQUE KEY report_uuid (report_uuid),
            KEY status (status)
        ) $charset_collate;";

        $tables[] = "CREATE TABLE {$prefix}mb_moderation_actions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            action_uuid CHAR(36) NOT NULL,
            actor_user_id BIGINT UNSIGNED DEFAULT NULL,
            actor_external_id VARCHAR(191) NOT NULL DEFAULT '',
            resource_type VARCHAR(20) NOT NULL,
            resource_uuid CHAR(36) NOT NULL,
            action VARCHAR(50) NOT NULL,
            notes TEXT,
            created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            UNIQUE KEY action_uuid (action_uuid),
            KEY resource (resource_type, resource_uuid)
        ) $charset_collate;";

        foreach ($tables as $sql) {
            dbDelta($sql);
        }

        update_option('mb_microblog_db_version', MB_MICROBLOG_DB_VERSION);
    }
}

/**
 * Utility helpers
 */
final class MB_Microblog_Helper
{
    public static function generate_uuid(): string
    {
        if (function_exists('wp_generate_uuid4')) {
            return wp_generate_uuid4();
        }

        // Fallback UUID v4
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff)
        );
    }

    public static function now_gmt(): string
    {
        return current_time('mysql', true);
    }

    public static function iso_from_mysql(string $datetime): string
    {
        if (empty($datetime) || '0000-00-00 00:00:00' === $datetime) {
            return gmdate('c');
        }

        $time = strtotime($datetime . ' UTC');
        return gmdate('c', $time ?: time());
    }

    public static function mysql_from_iso(?string $iso): string
    {
        if (empty($iso)) {
            return self::now_gmt();
        }

        $time = strtotime($iso);
        if (!$time) {
            return self::now_gmt();
        }

        return gmdate('Y-m-d H:i:s', $time);
    }

    public static function sanitize_visibility(string $visibility): string
    {
        $allowed = ['public', 'followers', 'private'];
        return in_array($visibility, $allowed, true) ? $visibility : 'public';
    }

    public static function render_notice(string $message, string $class = 'updated'): void
    {
        printf(
            '<div class="%1$s"><p>%2$s</p></div>',
            esc_attr($class),
            wp_kses_post($message)
        );
    }

    public static function decode_json(?string $json): array
    {
        if (!$json) {
            return [];
        }

        $data = json_decode($json, true);
        return is_array($data) ? $data : [];
    }

    public static function encode_json($data): string
    {
        return wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function get_site_slug(): string
    {
        $settings = MB_Microblog_Settings::get_identity_settings();
        if (!empty($settings['site_slug'])) {
            return sanitize_title($settings['site_slug']);
        }

        return sanitize_title(get_bloginfo('name')) ?: 'site';
    }

    public static function get_site_name(): string
    {
        $settings = MB_Microblog_Settings::get_identity_settings();
        if (!empty($settings['site_name'])) {
            return sanitize_text_field($settings['site_name']);
        }

        return get_bloginfo('name');
    }

    public static function get_user_external_id(int $user_id): string
    {
        $external = get_user_meta($user_id, 'microblog_external_id', true);
        if ($external) {
            return sanitize_text_field($external);
        }

        $user = get_userdata($user_id);
        if ($user && $user->user_email) {
            return strtolower($user->user_email);
        }

        return 'user-' . $user_id;
    }

    public static function current_user_external_id(): string
    {
        $user_id = get_current_user_id();
        if (!$user_id) {
            return '';
        }

        return self::get_user_external_id($user_id);
    }

    public static function verify_nonce(string $nonce_action, string $nonce_field): bool
    {
        $nonce = isset($_POST[$nonce_field]) ? sanitize_text_field(wp_unslash($_POST[$nonce_field])) : '';
        return (bool) wp_verify_nonce($nonce, $nonce_action);
    }
}

/**
 * Settings management
 */
final class MB_Microblog_Settings
{
    private const OPTION_MODE = 'mb_microblog_mode';
    private const OPTION_NODE = 'mb_microblog_node_settings';
    private const OPTION_TRUNK = 'mb_microblog_trunk_settings';
    private const OPTION_IDENTITY = 'mb_microblog_identity';

    public static function get_mode(): string
    {
        $mode = get_option(self::OPTION_MODE, 'node');
        return in_array($mode, ['node', 'trunk'], true) ? $mode : 'node';
    }

    public static function set_mode(string $mode): void
    {
        update_option(self::OPTION_MODE, in_array($mode, ['node', 'trunk'], true) ? $mode : 'node');
    }

    public static function get_identity_settings(): array
    {
        $defaults = [
            'site_slug' => '',
            'site_name' => '',
            'shared_secret' => wp_generate_password(32, false),
        ];

        $settings = get_option(self::OPTION_IDENTITY, []);
        if (!is_array($settings)) {
            $settings = [];
        }

        return array_merge($defaults, $settings);
    }

    public static function save_identity_settings(array $input): void
    {
        $settings = self::get_identity_settings();

        if (isset($input['site_slug'])) {
            $settings['site_slug'] = sanitize_title($input['site_slug']);
        }

        if (isset($input['site_name'])) {
            $settings['site_name'] = sanitize_text_field($input['site_name']);
        }

        if (!empty($input['shared_secret'])) {
            $settings['shared_secret'] = sanitize_text_field($input['shared_secret']);
        }

        update_option(self::OPTION_IDENTITY, $settings);
    }

    public static function get_node_settings(): array
    {
        $defaults = [
            'trunk_base_url' => '',
            'trunk_application_user' => '',
            'trunk_application_password' => '',
            'shared_secret' => '',
        ];

        $settings = get_option(self::OPTION_NODE, []);
        if (!is_array($settings)) {
            $settings = [];
        }

        return array_merge($defaults, $settings);
    }

    public static function save_node_settings(array $input): void
    {
        $settings = self::get_node_settings();

        foreach ($settings as $key => $default) {
            if (!isset($input[$key])) {
                continue;
            }

            switch ($key) {
                case 'trunk_base_url':
                    $settings[$key] = esc_url_raw($input[$key]);
                    break;
                default:
                    $settings[$key] = sanitize_text_field($input[$key]);
                    break;
            }
        }

        update_option(self::OPTION_NODE, $settings);
    }

    public static function get_trunk_settings(): array
    {
        $defaults = [
            'allow_auto_register' => false,
            'default_shared_secret' => '',
        ];

        $settings = get_option(self::OPTION_TRUNK, []);
        if (!is_array($settings)) {
            $settings = [];
        }

        return array_merge($defaults, $settings);
    }

    public static function save_trunk_settings(array $input): void
    {
        $settings = self::get_trunk_settings();

        $settings['allow_auto_register'] = !empty($input['allow_auto_register']);

        if (!empty($input['default_shared_secret'])) {
            $settings['default_shared_secret'] = sanitize_text_field($input['default_shared_secret']);
        }

        update_option(self::OPTION_TRUNK, $settings);
    }
}

/**
 * Event queue manager
 */
final class MB_Microblog_Event_Queue
{
    public static function queue_event(string $direction, string $event_type, array $payload, string $target_site = ''): string
    {
        global $wpdb;

        $table = $wpdb->prefix . 'mb_events';
        $event_uuid = MB_Microblog_Helper::generate_uuid();
        $now = MB_Microblog_Helper::now_gmt();

        $wpdb->insert(
            $table,
            [
                'event_uuid'   => $event_uuid,
                'direction'    => $direction,
                'target_site'  => $target_site,
                'event_type'   => $event_type,
                'payload'      => MB_Microblog_Helper::encode_json($payload),
                'status'       => 'pending',
                'attempts'     => 0,
                'scheduled_at' => $now,
                'created_at'   => $now,
                'updated_at'   => $now,
            ],
            [
                '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s',
            ]
        );

        return $event_uuid;
    }

    public static function get_pending_events(int $limit = 10): array
    {
        global $wpdb;

        $table = $wpdb->prefix . 'mb_events';
        $now = MB_Microblog_Helper::now_gmt();

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE status = %s AND scheduled_at <= %s ORDER BY scheduled_at ASC, id ASC LIMIT %d",
                'pending',
                $now,
                $limit
            ),
            ARRAY_A
        );
    }

    public static function mark_processing(int $id): void
    {
        global $wpdb;

        $table = $wpdb->prefix . 'mb_events';
        $wpdb->update(
            $table,
            [
                'status'     => 'processing',
                'updated_at' => MB_Microblog_Helper::now_gmt(),
            ],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );
    }

    public static function mark_complete(int $id): void
    {
        global $wpdb;

        $table = $wpdb->prefix . 'mb_events';
        $wpdb->update(
            $table,
            [
                'status'     => 'completed',
                'updated_at' => MB_Microblog_Helper::now_gmt(),
            ],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );
    }

    public static function mark_failed(int $id, string $error, int $attempts): void
    {
        global $wpdb;

        $table = $wpdb->prefix . 'mb_events';
        $retry_delay = min(pow(2, $attempts), 60) * 60; // exponential backoff up to 60 min
        $next_time = time() + $retry_delay;

        $wpdb->update(
            $table,
            [
                'status'       => 'pending',
                'attempts'     => $attempts,
                'last_error'   => $error,
                'scheduled_at' => gmdate('Y-m-d H:i:s', $next_time),
                'updated_at'   => MB_Microblog_Helper::now_gmt(),
            ],
            ['id' => $id],
            ['%s', '%d', '%s', '%s', '%s'],
            ['%d']
        );
    }
}

/**
 * REST controller for federation
 */
final class MB_Microblog_Rest
{
    public function register_routes(): void
    {
        register_rest_route(
            'microblog/v1',
            '/events',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'receive_event'],
                'permission_callback' => [$this, 'check_signature'],
                'args'                => [
                    'event_uuid'     => [
                        'type'     => 'string',
                        'required' => true,
                    ],
                    'event_type'     => [
                        'type'     => 'string',
                        'required' => true,
                    ],
                    'schema_version' => [
                        'type'     => 'string',
                        'required' => true,
                    ],
                    'occurred_at'    => [
                        'type'     => 'string',
                        'required' => true,
                    ],
                    'payload'        => [
                        'required' => true,
                    ],
                ],
            ]
        );

        register_rest_route(
            'microblog/v1',
            '/sync/posts',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'sync_posts'],
                'permission_callback' => [$this, 'check_signature'],
                'args'                => [
                    'since' => [
                        'type'     => 'string',
                        'required' => false,
                    ],
                    'limit' => [
                        'type'     => 'integer',
                        'required' => false,
                        'default'  => 100,
                    ],
                ],
            ]
        );

        register_rest_route(
            'microblog/v1',
            '/nodes/register',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'register_node'],
                'permission_callback' => [$this, 'check_signature_optional'],
            ]
        );
    }

    public function check_signature(WP_REST_Request $request): bool
    {
        return $this->validate_signature($request, true);
    }

    public function check_signature_optional(WP_REST_Request $request): bool
    {
        return $this->validate_signature($request, false);
    }

    private function validate_signature(WP_REST_Request $request, bool $require_valid): bool
    {
        $headers = $request->get_headers();
        $node_slug = $headers['x-mb-node'][0] ?? '';
        $signature = $headers['x-mb-signature'][0] ?? '';

        if (empty($node_slug) || empty($signature)) {
            return !$require_valid && MB_Microblog_Settings::get_trunk_settings()['allow_auto_register'];
        }

        $secret = $this->lookup_shared_secret($node_slug);
        if (!$secret) {
            return false;
        }

        $body = $request->get_body();
        $expected = 'sha256=' . hash_hmac('sha256', $body, $secret);

        return hash_equals($expected, $signature);
    }

    private function lookup_shared_secret(string $node_slug): ?string
    {
        global $wpdb;

        $identity = MB_Microblog_Settings::get_identity_settings();
        $this_site_slug = MB_Microblog_Helper::get_site_slug();

        if ($node_slug === $this_site_slug) {
            return $identity['shared_secret'] ?? null;
        }

        $node = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}mb_nodes WHERE slug = %s",
                $node_slug
            )
        );

        if ($node && !empty($node->shared_secret)) {
            return $node->shared_secret;
        }

        if ('node' === MB_Microblog_Settings::get_mode()) {
            $node_settings = MB_Microblog_Settings::get_node_settings();
            if (!empty($node_settings['shared_secret'])) {
                return $node_settings['shared_secret'];
            }
        }

        $trunk = MB_Microblog_Settings::get_trunk_settings();
        if (!empty($trunk['default_shared_secret'])) {
            return $trunk['default_shared_secret'];
        }

        return null;
    }

    public function receive_event(WP_REST_Request $request)
    {
        $event_type = sanitize_text_field($request->get_param('event_type'));
        $payload = $request->get_param('payload');

        if (!is_array($payload)) {
            $payload = json_decode(wp_json_encode($payload), true);
        }

        if (!is_array($payload)) {
            return new WP_Error('invalid_payload', 'Payload must be an object', ['status' => 400]);
        }

        try {
            MB_Microblog_Sync::process_inbound_event($event_type, $payload, $request);
        } catch (Exception $e) {
            return new WP_Error('processing_error', $e->getMessage(), ['status' => 500]);
        }

        return new WP_REST_Response(['status' => 'ok']);
    }

    public function sync_posts(WP_REST_Request $request)
    {
        $since = $request->get_param('since');
        $limit = (int) $request->get_param('limit');
        $limit = max(1, min($limit, 200));

        $records = MB_Microblog_Sync::export_posts_since($since, $limit);

        return new WP_REST_Response([
            'posts' => $records,
            'generated_at' => gmdate('c'),
        ]);
    }

    public function register_node(WP_REST_Request $request)
    {
        $trunk_settings = MB_Microblog_Settings::get_trunk_settings();
        if (empty($trunk_settings['allow_auto_register'])) {
            return new WP_Error('auto_register_disabled', 'Auto registration disabled', ['status' => 403]);
        }

        $params = $request->get_json_params();
        $slug = sanitize_title($params['slug'] ?? '');
        $base_url = esc_url_raw($params['base_url'] ?? '');
        $shared_secret = sanitize_text_field($params['shared_secret'] ?? '');

        if (!$slug || !$base_url || !$shared_secret) {
            return new WP_Error('invalid_params', 'Missing required parameters', ['status' => 400]);
        }

        global $wpdb;

        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}mb_nodes WHERE slug = %s",
                $slug
            )
        );

        $now = MB_Microblog_Helper::now_gmt();

        if ($existing) {
            $wpdb->update(
                $wpdb->prefix . 'mb_nodes',
                [
                    'base_url'      => $base_url,
                    'shared_secret' => $shared_secret,
                    'updated_at'    => $now,
                    'last_seen'     => $now,
                ],
                ['id' => $existing],
                ['%s', '%s', '%s', '%s'],
                ['%d']
            );
        } else {
            $wpdb->insert(
                $wpdb->prefix . 'mb_nodes',
                [
                    'slug'           => $slug,
                    'base_url'       => $base_url,
                    'shared_secret'  => $shared_secret,
                    'status'         => 'active',
                    'created_at'     => $now,
                    'updated_at'     => $now,
                    'last_seen'      => $now,
                ],
                ['%s', '%s', '%s', '%s', '%s', '%s', '%s']
            );
        }

        return new WP_REST_Response(['registered' => true]);
    }
}

/**
 * Synchronisation helpers (inbound & export)
 */
final class MB_Microblog_Sync
{
    public static function process_inbound_event(string $event_type, array $payload, WP_REST_Request $request = null): void
    {
        switch ($event_type) {
            case 'post.created':
            case 'post.updated':
                self::upsert_post($payload);
                break;
            case 'post.deleted':
                self::delete_post($payload);
                break;
            case 'comment.created':
            case 'comment.updated':
                self::upsert_comment($payload);
                break;
            case 'comment.deleted':
                self::delete_comment($payload);
                break;
            case 'vote.cast':
            case 'vote.retracted':
                self::sync_vote($payload);
                break;
            case 'follow.created':
            case 'follow.deleted':
                self::sync_follow($payload);
                break;
            case 'moderation.action':
                self::record_moderation_action($payload);
                break;
            default:
                throw new RuntimeException('Unknown event type: ' . $event_type);
        }
    }

    public static function export_posts_since(?string $since, int $limit): array
    {
        global $wpdb;

        $table = $wpdb->prefix . 'mb_posts';
        $since_dt = $since ? MB_Microblog_Helper::mysql_from_iso($since) : '0000-00-00 00:00:00';

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE updated_at >= %s ORDER BY updated_at ASC LIMIT %d",
                $since_dt,
                $limit
            ),
            ARRAY_A
        );

        return array_map([self::class, 'format_post_for_export'], $rows);
    }

    public static function format_post_for_export(array $row): array
    {
        return [
            'post_uuid'    => $row['uuid'],
            'origin_site'  => $row['origin_site'],
            'content'      => $row['content'],
            'visibility'   => $row['visibility'],
            'published_at' => MB_Microblog_Helper::iso_from_mysql($row['published_at']),
            'updated_at'   => MB_Microblog_Helper::iso_from_mysql($row['updated_at']),
            'status'       => $row['status'],
            'metadata'     => MB_Microblog_Helper::decode_json($row['metadata']),
            'media'        => MB_Microblog_Helper::decode_json($row['media']),
            'source_url'   => $row['source_url'],
            'author'       => [
                'external_id'    => $row['author_external_id'],
                'display_name'   => $row['author_display'],
                'profile_url'    => $row['author_profile_url'],
            ],
            'aggregates'   => [
                'upvotes'       => (int) $row['cached_upvotes'],
                'downvotes'     => (int) $row['cached_downvotes'],
                'comment_count' => (int) $row['cached_comment_count'],
                'score'         => (float) $row['score'],
            ],
        ];
    }

    private static function upsert_post(array $payload): void
    {
        global $wpdb;

        $uuid = sanitize_text_field($payload['post_uuid'] ?? '');
        if (!$uuid) {
            throw new RuntimeException('Missing post_uuid');
        }

        $table = $wpdb->prefix . 'mb_posts';
        $existing = $wpdb->get_row(
            $wpdb->prepare("SELECT id FROM {$table} WHERE uuid = %s", $uuid)
        );

        $now = MB_Microblog_Helper::now_gmt();

        $data = [
            'uuid'                => $uuid,
            'origin_site'         => sanitize_text_field($payload['origin_site'] ?? MB_Microblog_Helper::get_site_slug()),
            'content'             => wp_kses_post($payload['content'] ?? ''),
            'visibility'          => MB_Microblog_Helper::sanitize_visibility($payload['visibility'] ?? 'public'),
            'published_at'        => MB_Microblog_Helper::mysql_from_iso($payload['published_at'] ?? $now),
            'updated_at'          => MB_Microblog_Helper::mysql_from_iso($payload['updated_at'] ?? $now),
            'status'              => sanitize_text_field($payload['status'] ?? 'published'),
            'metadata'            => MB_Microblog_Helper::encode_json($payload['metadata'] ?? []),
            'media'               => MB_Microblog_Helper::encode_json($payload['media'] ?? []),
            'source_url'          => isset($payload['source_url']) ? esc_url_raw($payload['source_url']) : null,
            'author_external_id'  => sanitize_text_field($payload['author']['external_id'] ?? ''),
            'author_display'      => sanitize_text_field($payload['author']['display_name'] ?? ''),
            'author_profile_url'  => isset($payload['author']['profile_url']) ? esc_url_raw($payload['author']['profile_url']) : null,
            'cached_upvotes'      => isset($payload['aggregates']['upvotes']) ? (int) $payload['aggregates']['upvotes'] : 0,
            'cached_downvotes'    => isset($payload['aggregates']['downvotes']) ? (int) $payload['aggregates']['downvotes'] : 0,
            'cached_comment_count'=> isset($payload['aggregates']['comment_count']) ? (int) $payload['aggregates']['comment_count'] : 0,
            'score'               => isset($payload['aggregates']['score']) ? (float) $payload['aggregates']['score'] : 0,
        ];

        if ($existing) {
            $wpdb->update(
                $table,
                $data,
                ['id' => (int) $existing->id]
            );
        } else {
            $wpdb->insert($table, $data);
        }
    }

    private static function delete_post(array $payload): void
    {
        global $wpdb;

        if (empty($payload['post_uuid'])) {
            return;
        }

        $wpdb->update(
            $wpdb->prefix . 'mb_posts',
            [
                'status'     => 'deleted',
                'updated_at' => MB_Microblog_Helper::now_gmt(),
            ],
            ['uuid' => sanitize_text_field($payload['post_uuid'])],
            ['%s', '%s'],
            ['%s']
        );
    }

    private static function upsert_comment(array $payload): void
    {
        global $wpdb;

        $uuid = sanitize_text_field($payload['comment_uuid'] ?? '');
        if (!$uuid) {
            throw new RuntimeException('Missing comment_uuid');
        }

        $table = $wpdb->prefix . 'mb_comments';
        $existing = $wpdb->get_row(
            $wpdb->prepare("SELECT id FROM {$table} WHERE uuid = %s", $uuid)
        );

        $parent_uuid = isset($payload['parent_uuid']) ? sanitize_text_field($payload['parent_uuid']) : null;
        $path = $parent_uuid ? $parent_uuid . '/' . $uuid : $uuid;
        $depth = isset($payload['depth']) ? (int) $payload['depth'] : substr_count($path, '/') + 1;
        $now = MB_Microblog_Helper::now_gmt();

        $data = [
            'uuid'               => $uuid,
            'post_uuid'          => sanitize_text_field($payload['post_uuid'] ?? ''),
            'origin_site'        => sanitize_text_field($payload['origin_site'] ?? MB_Microblog_Helper::get_site_slug()),
            'parent_uuid'        => $parent_uuid,
            'path'               => $path,
            'depth'              => $depth,
            'author_external_id' => sanitize_text_field($payload['author']['external_id'] ?? ''),
            'author_display'     => sanitize_text_field($payload['author']['display_name'] ?? ''),
            'content'            => wp_kses_post($payload['content'] ?? ''),
            'visibility'         => MB_Microblog_Helper::sanitize_visibility($payload['visibility'] ?? 'public'),
            'published_at'       => MB_Microblog_Helper::mysql_from_iso($payload['published_at'] ?? $now),
            'updated_at'         => MB_Microblog_Helper::mysql_from_iso($payload['updated_at'] ?? $now),
            'status'             => sanitize_text_field($payload['status'] ?? 'published'),
            'cached_upvotes'     => isset($payload['aggregates']['upvotes']) ? (int) $payload['aggregates']['upvotes'] : 0,
            'cached_downvotes'   => isset($payload['aggregates']['downvotes']) ? (int) $payload['aggregates']['downvotes'] : 0,
            'score'              => isset($payload['aggregates']['score']) ? (float) $payload['aggregates']['score'] : 0,
        ];

        if ($existing) {
            $wpdb->update($table, $data, ['id' => (int) $existing->id]);
        } else {
            $wpdb->insert($table, $data);
        }
    }

    private static function delete_comment(array $payload): void
    {
        global $wpdb;

        if (empty($payload['comment_uuid'])) {
            return;
        }

        $wpdb->update(
            $wpdb->prefix . 'mb_comments',
            [
                'status'     => 'deleted',
                'updated_at' => MB_Microblog_Helper::now_gmt(),
            ],
            ['uuid' => sanitize_text_field($payload['comment_uuid'])],
            ['%s', '%s'],
            ['%s']
        );
    }

    private static function sync_vote(array $payload): void
    {
        global $wpdb;

        $uuid = sanitize_text_field($payload['vote_uuid'] ?? '');
        if (!$uuid) {
            throw new RuntimeException('Missing vote_uuid');
        }

        $table = $wpdb->prefix . 'mb_votes';
        $now = MB_Microblog_Helper::now_gmt();

        $data = [
            'uuid'              => $uuid,
            'resource_type'     => sanitize_text_field($payload['resource_type'] ?? 'post'),
            'resource_uuid'     => sanitize_text_field($payload['resource_uuid'] ?? ''),
            'origin_site'       => sanitize_text_field($payload['origin_site'] ?? MB_Microblog_Helper::get_site_slug()),
            'voter_external_id' => sanitize_text_field($payload['voter']['external_id'] ?? ''),
            'vote_value'        => (int) ($payload['vote_value'] ?? 0),
            'status'            => sanitize_text_field($payload['status'] ?? 'active'),
            'created_at'        => MB_Microblog_Helper::mysql_from_iso($payload['created_at'] ?? $now),
            'updated_at'        => MB_Microblog_Helper::mysql_from_iso($payload['updated_at'] ?? $now),
        ];

        $existing = $wpdb->get_row(
            $wpdb->prepare("SELECT id FROM {$table} WHERE uuid = %s", $uuid)
        );

        if ($existing) {
            $wpdb->update($table, $data, ['id' => (int) $existing->id]);
        } else {
            $wpdb->insert($table, $data);
        }

        self::recalculate_vote_totals($data['resource_type'], $data['resource_uuid']);
    }

    private static function sync_follow(array $payload): void
    {
        global $wpdb;

        $uuid = sanitize_text_field($payload['follow_uuid'] ?? '');
        if (!$uuid) {
            throw new RuntimeException('Missing follow_uuid');
        }

        $table = $wpdb->prefix . 'mb_follows';
        $now = MB_Microblog_Helper::now_gmt();

        $data = [
            'uuid'                 => $uuid,
            'follower_external_id' => sanitize_text_field($payload['follower']['external_id'] ?? ''),
            'followee_external_id' => sanitize_text_field($payload['followee']['external_id'] ?? ''),
            'followee_origin_site' => sanitize_text_field($payload['followee']['origin_site'] ?? ''),
            'followee_profile_url' => isset($payload['followee']['profile_url']) ? esc_url_raw($payload['followee']['profile_url']) : null,
            'status'               => sanitize_text_field($payload['status'] ?? 'active'),
            'created_at'           => MB_Microblog_Helper::mysql_from_iso($payload['created_at'] ?? $now),
            'updated_at'           => MB_Microblog_Helper::mysql_from_iso($payload['updated_at'] ?? $now),
        ];

        $existing = $wpdb->get_row(
            $wpdb->prepare("SELECT id FROM {$table} WHERE uuid = %s", $uuid)
        );

        if ($existing) {
            $wpdb->update($table, $data, ['id' => (int) $existing->id]);
        } else {
            $wpdb->insert($table, $data);
        }
    }

    public static function record_moderation_action(array $payload): void
    {
        global $wpdb;

        $table = $wpdb->prefix . 'mb_moderation_actions';
        $uuid = sanitize_text_field($payload['action_uuid'] ?? MB_Microblog_Helper::generate_uuid());

        $wpdb->insert(
            $table,
            [
                'action_uuid'     => $uuid,
                'actor_external_id'=> sanitize_text_field($payload['actor']['external_id'] ?? ''),
                'resource_type'   => sanitize_text_field($payload['resource_type'] ?? ''),
                'resource_uuid'   => sanitize_text_field($payload['resource_uuid'] ?? ''),
                'action'          => sanitize_text_field($payload['action'] ?? ''),
                'notes'           => sanitize_textarea_field($payload['notes'] ?? ''),
                'created_at'      => MB_Microblog_Helper::mysql_from_iso($payload['created_at'] ?? MB_Microblog_Helper::now_gmt()),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        if (!empty($payload['resource_type']) && !empty($payload['resource_uuid'])) {
            self::apply_moderation_effect($payload['resource_type'], $payload['resource_uuid'], $payload['action'] ?? '');
        }
    }

    private static function apply_moderation_effect(string $resource_type, string $resource_uuid, string $action): void
    {
        global $wpdb;

        $status_map = [
            'delete'      => 'deleted',
            'shadowban'   => 'shadowbanned',
            'restore'     => 'published',
            'suspend'     => 'suspended',
        ];

        $status = $status_map[$action] ?? null;
        if (!$status) {
            return;
        }

        $table = $resource_type === 'comment' ? $wpdb->prefix . 'mb_comments' : $wpdb->prefix . 'mb_posts';

        $wpdb->update(
            $table,
            [
                'status'     => $status,
                'updated_at' => MB_Microblog_Helper::now_gmt(),
            ],
            ['uuid' => $resource_uuid],
            ['%s', '%s'],
            ['%s']
        );
    }

    private static function recalculate_vote_totals(string $resource_type, string $resource_uuid): void
    {
        global $wpdb;

        $vote_table = $wpdb->prefix . 'mb_votes';
        $totals = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT
                    SUM(CASE WHEN vote_value > 0 AND status = 'active' THEN 1 ELSE 0 END) AS upvotes,
                    SUM(CASE WHEN vote_value < 0 AND status = 'active' THEN 1 ELSE 0 END) AS downvotes
                 FROM {$vote_table}
                 WHERE resource_type = %s AND resource_uuid = %s",
                $resource_type,
                $resource_uuid
            ),
            ARRAY_A
        );

        $upvotes = isset($totals['upvotes']) ? (int) $totals['upvotes'] : 0;
        $downvotes = isset($totals['downvotes']) ? (int) $totals['downvotes'] : 0;

        $score = self::calculate_score($resource_uuid, $resource_type, $upvotes, $downvotes);

        $table = $resource_type === 'comment' ? $wpdb->prefix . 'mb_comments' : $wpdb->prefix . 'mb_posts';

        $wpdb->update(
            $table,
            [
                'cached_upvotes'   => $upvotes,
                'cached_downvotes' => $downvotes,
                'score'            => $score,
                'updated_at'       => MB_Microblog_Helper::now_gmt(),
            ],
            ['uuid' => $resource_uuid],
            ['%d', '%d', '%f', '%s'],
            ['%s']
        );
    }

    private static function calculate_score(string $resource_uuid, string $resource_type, int $upvotes, int $downvotes): float
    {
        global $wpdb;

        $table = $resource_type === 'comment' ? $wpdb->prefix . 'mb_comments' : $wpdb->prefix . 'mb_posts';
        $dates = $wpdb->get_row(
            $wpdb->prepare("SELECT published_at FROM {$table} WHERE uuid = %s", $resource_uuid),
            ARRAY_A
        );

        $published_at = $dates['published_at'] ?? '0000-00-00 00:00:00';
        $hours = max(1, (time() - strtotime($published_at . ' UTC')) / 3600);

        $score = ($upvotes - $downvotes) / pow($hours + 2, 1.5);

        return round($score, 6);
    }
}

/**
 * Moderation admin UI
 */
final class MB_Microblog_Moderation
{
    public function register_menu(): void
    {
        add_submenu_page(
            'mb-microblog',
            __('Moderation Center', 'microblog'),
            __('Moderation', 'microblog'),
            'manage_options',
            'mb-microblog-moderation',
            [$this, 'render_moderation_page']
        );
    }

    public function render_moderation_page(): void
    {
        if (!current_user_can('moderate_comments')) {
            wp_die(__('You do not have permission to access this page.', 'microblog'));
        }

        global $wpdb;

        $reports = $wpdb->get_results(
            "SELECT r.*, p.content AS post_content
             FROM {$wpdb->prefix}mb_reports r
             LEFT JOIN {$wpdb->prefix}mb_posts p ON (p.uuid = r.resource_uuid)
             WHERE r.status = 'open'
             ORDER BY r.created_at DESC LIMIT 50",
            ARRAY_A
        );

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('Moderation Center', 'microblog') . '</h1>';

        if (empty($reports)) {
            echo '<p>' . esc_html__('No open reports.', 'microblog') . '</p>';
        } else {
            echo '<table class="widefat striped">';
            echo '<thead><tr>';
            echo '<th>' . esc_html__('Reported Item', 'microblog') . '</th>';
            echo '<th>' . esc_html__('Reason', 'microblog') . '</th>';
            echo '<th>' . esc_html__('Status', 'microblog') . '</th>';
            echo '<th>' . esc_html__('Actions', 'microblog') . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($reports as $report) {
                echo '<tr>';
                echo '<td><strong>' . esc_html($report['resource_type']) . '</strong><br>' . esc_html(wp_trim_words($report['post_content'], 20)) . '</td>';
                echo '<td>' . esc_html($report['reason']) . '</td>';
                echo '<td>' . esc_html($report['status']) . '</td>';
                echo '<td>' . $this->render_actions_form($report) . '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        echo '</div>';
    }

    private function render_actions_form(array $report): string
    {
        $report_uuid = esc_attr($report['report_uuid']);
        $resource_uuid = esc_attr($report['resource_uuid']);
        $resource_type = esc_attr($report['resource_type']);

        ob_start();
        ?>
        <form method="post">
            <?php wp_nonce_field('mb_moderation_action', '_mbnonce'); ?>
            <input type="hidden" name="mb_action" value="resolve_report">
            <input type="hidden" name="report_uuid" value="<?php echo $report_uuid; ?>">
            <input type="hidden" name="resource_uuid" value="<?php echo $resource_uuid; ?>">
            <input type="hidden" name="resource_type" value="<?php echo $resource_type; ?>">
            <select name="resolution">
                <option value="dismiss"><?php esc_html_e('Dismiss', 'microblog'); ?></option>
                <option value="delete"><?php esc_html_e('Delete', 'microblog'); ?></option>
                <option value="shadowban"><?php esc_html_e('Shadowban', 'microblog'); ?></option>
            </select>
            <button type="submit" class="button button-primary"><?php esc_html_e('Apply', 'microblog'); ?></button>
        </form>
        <?php
        return ob_get_clean();
    }

    public function handle_actions(): void
    {
        if (empty($_POST['mb_action']) || !MB_Microblog_Helper::verify_nonce('mb_moderation_action', '_mbnonce')) {
            return;
        }

        if (!current_user_can('moderate_comments')) {
            return;
        }

        $action = sanitize_text_field(wp_unslash($_POST['mb_action']));

        if ('resolve_report' !== $action) {
            return;
        }

        global $wpdb;

        $report_uuid = sanitize_text_field(wp_unslash($_POST['report_uuid'] ?? ''));
        $resource_uuid = sanitize_text_field(wp_unslash($_POST['resource_uuid'] ?? ''));
        $resource_type = sanitize_text_field(wp_unslash($_POST['resource_type'] ?? 'post'));
        $resolution = sanitize_text_field(wp_unslash($_POST['resolution'] ?? 'dismiss'));

        $status_map = [
            'dismiss'   => 'closed',
            'delete'    => 'removed',
            'shadowban' => 'shadowbanned',
        ];

        $new_status = $status_map[$resolution] ?? 'closed';
        $now = MB_Microblog_Helper::now_gmt();

        $wpdb->update(
            $wpdb->prefix . 'mb_reports',
            [
                'status'       => $new_status,
                'resolution'   => $resolution,
                'resolved_by'  => get_current_user_id(),
                'resolved_at'  => $now,
                'updated_at'   => $now,
            ],
            ['report_uuid' => $report_uuid],
            ['%s', '%s', '%d', '%s', '%s'],
            ['%s']
        );

        MB_Microblog_Sync::record_moderation_action([
            'resource_type' => $resource_type,
            'resource_uuid' => $resource_uuid,
            'action'        => $resolution,
            'actor'         => ['external_id' => MB_Microblog_Helper::current_user_external_id()],
            'notes'         => 'Resolved via moderation center',
            'created_at'    => $now,
        ]);

        MB_Microblog_Helper::render_notice(__('Report resolved.', 'microblog'));
    }
}

/**
 * Notifications shortcodes and helpers
 */
final class MB_Microblog_Notifications
{
    public static function add(int $user_id, string $type, array $payload): void
    {
        global $wpdb;

        $wpdb->insert(
            $wpdb->prefix . 'mb_notifications',
            [
                'user_id'           => $user_id,
                'notification_type' => $type,
                'payload'           => MB_Microblog_Helper::encode_json($payload),
                'is_read'           => 0,
                'created_at'        => MB_Microblog_Helper::now_gmt(),
            ],
            ['%d', '%s', '%s', '%d', '%s']
        );
    }

    public static function render_shortcode(): string
    {
        if (!is_user_logged_in()) {
            return '<p>' . esc_html__('Please sign in to view notifications.', 'microblog') . '</p>';
        }

        global $wpdb;

        $user_id = get_current_user_id();
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}mb_notifications WHERE user_id = %d ORDER BY created_at DESC LIMIT 50",
                $user_id
            ),
            ARRAY_A
        );

        if (empty($rows)) {
            return '<p>' . esc_html__('No notifications yet.', 'microblog') . '</p>';
        }

        $output = '<ul class="microblog-notifications">';
        foreach ($rows as $row) {
            $payload = MB_Microblog_Helper::decode_json($row['payload']);
            $message = esc_html($payload['message'] ?? $row['notification_type']);
            $timestamp = esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($row['created_at'] . ' UTC')));
            $output .= '<li><strong>' . $message . '</strong><br><span class="time">' . $timestamp . '</span></li>';
        }
        $output .= '</ul>';

        return $output;
    }
}

/**
 * Feed and front-end rendering
 */
final class MB_Microblog_Frontend
{
    public function register_shortcodes(): void
    {
        add_shortcode('microblog_feed', [$this, 'feed_shortcode']);
        add_shortcode('microblog_notifications', ['MB_Microblog_Notifications', 'render_shortcode']);
    }

    public function feed_shortcode(array $atts): string
    {
        $atts = shortcode_atts(
            [
                'order' => 'latest',
                'view'  => 'home',
            ],
            $atts
        );

        ob_start();
        $this->handle_forms();
        $this->render_post_form();
        $this->render_feed($atts);
        return ob_get_clean();
    }

    private function handle_forms(): void
    {
        if (!is_user_logged_in()) {
            return;
        }

        if (!empty($_POST['mb_action'])) {
            $action = sanitize_text_field(wp_unslash($_POST['mb_action']));

            switch ($action) {
                case 'create_post':
                    $this->create_post();
                    break;
                case 'create_comment':
                    $this->create_comment();
                    break;
                case 'cast_vote':
                    $this->cast_vote();
                    break;
                case 'follow_user':
                case 'unfollow_user':
                    $this->toggle_follow('follow_user' === $action);
                    break;
                case 'report_content':
                    $this->report_content();
                    break;
            }
        }
    }

    private function create_post(): void
    {
        if (!MB_Microblog_Helper::verify_nonce('mb_create_post', '_mbnonce')) {
            return;
        }

        $content = isset($_POST['mb_content']) ? wp_kses_post(wp_unslash($_POST['mb_content'])) : '';
        $visibility = isset($_POST['mb_visibility']) ? MB_Microblog_Helper::sanitize_visibility(wp_unslash($_POST['mb_visibility'])) : 'public';

        if (!$content) {
            return;
        }

        global $wpdb;

        $uuid = MB_Microblog_Helper::generate_uuid();
        $now = MB_Microblog_Helper::now_gmt();

        $wpdb->insert(
            $wpdb->prefix . 'mb_posts',
            [
                'uuid'               => $uuid,
                'origin_site'        => MB_Microblog_Helper::get_site_slug(),
                'author_wp_user'     => get_current_user_id(),
                'author_external_id' => MB_Microblog_Helper::current_user_external_id(),
                'author_display'     => wp_get_current_user()->display_name,
                'author_profile_url' => get_author_posts_url(get_current_user_id()),
                'content'            => $content,
                'visibility'         => $visibility,
                'published_at'       => $now,
                'updated_at'         => $now,
                'status'             => 'published',
                'metadata'           => MB_Microblog_Helper::encode_json([]),
                'media'              => MB_Microblog_Helper::encode_json([]),
                'source_url'         => '',
            ],
            ['%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        MB_Microblog_Event_Queue::queue_event(
            'outbound',
            'post.created',
            MB_Microblog_Sync::format_post_for_export([
                'uuid'               => $uuid,
                'origin_site'        => MB_Microblog_Helper::get_site_slug(),
                'content'            => $content,
                'visibility'         => $visibility,
                'published_at'       => $now,
                'updated_at'         => $now,
                'status'             => 'published',
                'metadata'           => MB_Microblog_Helper::encode_json([]),
                'media'              => MB_Microblog_Helper::encode_json([]),
                'source_url'         => '',
                'author_external_id' => MB_Microblog_Helper::current_user_external_id(),
                'author_display'     => wp_get_current_user()->display_name,
                'author_profile_url' => get_author_posts_url(get_current_user_id()),
                'cached_upvotes'     => 0,
                'cached_downvotes'   => 0,
                'cached_comment_count'=> 0,
                'score'              => 0,
            ]),
            'trunk'
        );
    }

    private function create_comment(): void
    {
        if (!MB_Microblog_Helper::verify_nonce('mb_create_comment', '_mbnonce')) {
            return;
        }

        $post_uuid = isset($_POST['post_uuid']) ? sanitize_text_field(wp_unslash($_POST['post_uuid'])) : '';
        if (!$post_uuid) {
            return;
        }

        $content = isset($_POST['mb_comment']) ? wp_kses_post(wp_unslash($_POST['mb_comment'])) : '';
        if (!$content) {
            return;
        }

        $parent_uuid = isset($_POST['parent_uuid']) ? sanitize_text_field(wp_unslash($_POST['parent_uuid'])) : null;

        global $wpdb;

        $uuid = MB_Microblog_Helper::generate_uuid();
        $now = MB_Microblog_Helper::now_gmt();

        $path = $parent_uuid ? $parent_uuid . '/' . $uuid : $uuid;
        $depth = $parent_uuid ? substr_count($path, '/') : 0;

        $wpdb->insert(
            $wpdb->prefix . 'mb_comments',
            [
                'uuid'               => $uuid,
                'post_uuid'          => $post_uuid,
                'origin_site'        => MB_Microblog_Helper::get_site_slug(),
                'parent_uuid'        => $parent_uuid,
                'path'               => $path,
                'depth'              => $depth,
                'author_wp_user'     => get_current_user_id(),
                'author_external_id' => MB_Microblog_Helper::current_user_external_id(),
                'author_display'     => wp_get_current_user()->display_name,
                'content'            => $content,
                'visibility'         => 'public',
                'published_at'       => $now,
                'updated_at'         => $now,
                'status'             => 'published',
            ]
        );

        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->prefix}mb_posts SET cached_comment_count = cached_comment_count + 1, updated_at = %s WHERE uuid = %s",
                $now,
                $post_uuid
            )
        );

        MB_Microblog_Event_Queue::queue_event(
            'outbound',
            'comment.created',
            [
                'comment_uuid' => $uuid,
                'post_uuid'    => $post_uuid,
                'origin_site'  => MB_Microblog_Helper::get_site_slug(),
                'parent_uuid'  => $parent_uuid,
                'content'      => $content,
                'visibility'   => 'public',
                'published_at' => $now,
                'updated_at'   => $now,
                'status'       => 'published',
                'author'       => [
                    'external_id'  => MB_Microblog_Helper::current_user_external_id(),
                    'display_name' => wp_get_current_user()->display_name,
                ],
                'aggregates'   => [
                    'upvotes'   => 0,
                    'downvotes' => 0,
                    'score'     => 0,
                ],
            ],
            'trunk'
        );

        $author_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT author_wp_user FROM {$wpdb->prefix}mb_posts WHERE uuid = %s",
                $post_uuid
            )
        );

        if ($author_id && (int) $author_id !== get_current_user_id()) {
            MB_Microblog_Notifications::add(
                (int) $author_id,
                'comment.created',
                [
                    'message' => sprintf(
                        __('%s replied to your post.', 'microblog'),
                        wp_get_current_user()->display_name
                    ),
                ]
            );
        }
    }

    private function cast_vote(): void
    {
        if (!MB_Microblog_Helper::verify_nonce('mb_cast_vote', '_mbnonce')) {
            return;
        }

        $resource_uuid = isset($_POST['resource_uuid']) ? sanitize_text_field(wp_unslash($_POST['resource_uuid'])) : '';
        $resource_type = isset($_POST['resource_type']) ? sanitize_text_field(wp_unslash($_POST['resource_type'])) : 'post';
        $vote_value = isset($_POST['vote_value']) && (int) $_POST['vote_value'] < 0 ? -1 : 1;

        if (!$resource_uuid) {
            return;
        }

        global $wpdb;

        $table = $wpdb->prefix . 'mb_votes';
        $existing = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE resource_type = %s AND resource_uuid = %s AND voter_wp_user = %d",
                $resource_type,
                $resource_uuid,
                get_current_user_id()
            )
        );

        $now = MB_Microblog_Helper::now_gmt();

        $status_value = 'active';

        if ($existing) {
            if ((int) $existing->vote_value === $vote_value && 'active' === $existing->status) {
                $wpdb->update(
                    $table,
                    [
                        'status'     => 'retracted',
                        'updated_at' => $now,
                    ],
                    ['id' => (int) $existing->id]
                );
                $vote_status = 'vote.retracted';
                $status_value = 'retracted';
            } else {
                $wpdb->update(
                    $table,
                    [
                        'vote_value' => $vote_value,
                        'status'     => 'active',
                        'updated_at' => $now,
                    ],
                    ['id' => (int) $existing->id]
                );
                $vote_status = 'vote.cast';
                $status_value = 'active';
            }

            $vote_uuid = $existing->uuid;
        } else {
            $vote_uuid = MB_Microblog_Helper::generate_uuid();
            $wpdb->insert(
                $table,
                [
                    'uuid'              => $vote_uuid,
                    'resource_type'     => $resource_type,
                    'resource_uuid'     => $resource_uuid,
                    'origin_site'       => MB_Microblog_Helper::get_site_slug(),
                    'voter_wp_user'     => get_current_user_id(),
                    'voter_external_id' => MB_Microblog_Helper::current_user_external_id(),
                    'vote_value'        => $vote_value,
                    'status'            => 'active',
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ]
            );
            $vote_status = 'vote.cast';
            $status_value = 'active';
        }

        MB_Microblog_Sync::process_inbound_event(
            $vote_status,
            [
                'vote_uuid'      => $vote_uuid,
                'resource_type'  => $resource_type,
                'resource_uuid'  => $resource_uuid,
                'origin_site'    => MB_Microblog_Helper::get_site_slug(),
                'voter'          => ['external_id' => MB_Microblog_Helper::current_user_external_id()],
                'vote_value'     => 'retracted' === $status_value ? 0 : $vote_value,
                'status'         => $status_value,
                'created_at'     => $now,
                'updated_at'     => $now,
            ],
            null
        );

        MB_Microblog_Event_Queue::queue_event(
            'outbound',
            $vote_status,
            [
                'vote_uuid'     => $vote_uuid,
                'resource_type' => $resource_type,
                'resource_uuid' => $resource_uuid,
                'origin_site'   => MB_Microblog_Helper::get_site_slug(),
                'voter'         => ['external_id' => MB_Microblog_Helper::current_user_external_id()],
                'vote_value'    => 'retracted' === $status_value ? 0 : $vote_value,
                'status'        => $status_value,
                'created_at'    => $now,
                'updated_at'    => $now,
            ],
            'trunk'
        );
    }

    private function toggle_follow(bool $follow): void
    {
        if (!MB_Microblog_Helper::verify_nonce('mb_toggle_follow', '_mbnonce')) {
            return;
        }

        $target_external_id = isset($_POST['target_external_id']) ? sanitize_text_field(wp_unslash($_POST['target_external_id'])) : '';
        $target_origin_site = isset($_POST['target_origin_site']) ? sanitize_text_field(wp_unslash($_POST['target_origin_site'])) : MB_Microblog_Helper::get_site_slug();

        if (!$target_external_id) {
            return;
        }

        global $wpdb;

        $table = $wpdb->prefix . 'mb_follows';
        $existing = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE follower_wp_user = %d AND followee_external_id = %s AND followee_origin_site = %s",
                get_current_user_id(),
                $target_external_id,
                $target_origin_site
            )
        );

        $now = MB_Microblog_Helper::now_gmt();

        if ($follow) {
            $uuid = $existing->uuid ?? MB_Microblog_Helper::generate_uuid();
            if ($existing) {
                $wpdb->update(
                    $table,
                    [
                        'status'     => 'active',
                        'updated_at' => $now,
                    ],
                    ['id' => (int) $existing->id]
                );
            } else {
                $wpdb->insert(
                    $table,
                    [
                        'uuid'                 => $uuid,
                        'follower_external_id' => MB_Microblog_Helper::current_user_external_id(),
                        'follower_wp_user'     => get_current_user_id(),
                        'followee_external_id' => $target_external_id,
                        'followee_origin_site' => $target_origin_site,
                        'status'               => 'active',
                        'created_at'           => $now,
                        'updated_at'           => $now,
                    ]
                );
            }

            MB_Microblog_Event_Queue::queue_event(
                'outbound',
                'follow.created',
                [
                    'follow_uuid' => $uuid,
                    'follower'    => [
                        'external_id' => MB_Microblog_Helper::current_user_external_id(),
                    ],
                    'followee'    => [
                        'external_id' => $target_external_id,
                        'origin_site' => $target_origin_site,
                    ],
                    'status'      => 'active',
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ],
                'trunk'
            );
        } elseif ($existing) {
            $wpdb->update(
                $table,
                [
                    'status'     => 'inactive',
                    'updated_at' => $now,
                ],
                ['id' => (int) $existing->id]
            );

            MB_Microblog_Event_Queue::queue_event(
                'outbound',
                'follow.deleted',
                [
                    'follow_uuid' => $existing->uuid,
                    'follower'    => [
                        'external_id' => MB_Microblog_Helper::current_user_external_id(),
                    ],
                    'followee'    => [
                        'external_id' => $target_external_id,
                        'origin_site' => $target_origin_site,
                    ],
                    'status'      => 'inactive',
                    'updated_at'  => $now,
                ],
                'trunk'
            );
        }
    }

    private function report_content(): void
    {
        if (!MB_Microblog_Helper::verify_nonce('mb_report_content', '_mbnonce')) {
            return;
        }

        $resource_uuid = isset($_POST['resource_uuid']) ? sanitize_text_field(wp_unslash($_POST['resource_uuid'])) : '';
        $resource_type = isset($_POST['resource_type']) ? sanitize_text_field(wp_unslash($_POST['resource_type'])) : 'post';
        $reason = isset($_POST['reason']) ? sanitize_text_field(wp_unslash($_POST['reason'])) : '';

        if (!$resource_uuid) {
            return;
        }

        global $wpdb;

        $wpdb->insert(
            $wpdb->prefix . 'mb_reports',
            [
                'report_uuid'        => MB_Microblog_Helper::generate_uuid(),
                'resource_type'      => $resource_type,
                'resource_uuid'      => $resource_uuid,
                'reporter_user_id'   => get_current_user_id(),
                'reporter_external_id'=> MB_Microblog_Helper::current_user_external_id(),
                'reason'             => $reason,
                'status'             => 'open',
                'created_at'         => MB_Microblog_Helper::now_gmt(),
                'updated_at'         => MB_Microblog_Helper::now_gmt(),
            ]
        );

        MB_Microblog_Helper::render_notice(__('Report submitted.', 'microblog'));
    }

    private function render_post_form(): void
    {
        if (!is_user_logged_in()) {
            echo '<p>' . esc_html__('Sign in to post updates.', 'microblog') . '</p>';
            return;
        }

        ?>
        <form method="post" class="microblog-post-form">
            <?php wp_nonce_field('mb_create_post', '_mbnonce'); ?>
            <input type="hidden" name="mb_action" value="create_post">
            <textarea name="mb_content" rows="3" placeholder="<?php echo esc_attr__('What\'s happening?', 'microblog'); ?>" required></textarea>
            <select name="mb_visibility">
                <option value="public"><?php esc_html_e('Public', 'microblog'); ?></option>
                <option value="followers"><?php esc_html_e('Followers only', 'microblog'); ?></option>
                <option value="private"><?php esc_html_e('Private', 'microblog'); ?></option>
            </select>
            <button type="submit" class="button button-primary"><?php esc_html_e('Post', 'microblog'); ?></button>
        </form>
        <?php
    }

    private function render_feed(array $atts): void
    {
        $posts = $this->query_posts($atts);

        if (empty($posts)) {
            echo '<p>' . esc_html__('No posts yet.', 'microblog') . '</p>';
            return;
        }

        echo '<div class="microblog-feed">';
        foreach ($posts as $post) {
            $this->render_post_card($post);
        }
        echo '</div>';
    }

    private function query_posts(array $atts): array
    {
        global $wpdb;

        $order = 'latest' === $atts['order'] ? 'published_at' : 'score';
        $direction = 'score' === $order ? 'DESC' : 'DESC';

        $where = "status = 'published' AND visibility = 'public'";

        $sql = "SELECT * FROM {$wpdb->prefix}mb_posts WHERE {$where} ORDER BY {$order} {$direction} LIMIT 50";

        return $wpdb->get_results($sql, ARRAY_A);
    }

    private function render_post_card(array $post): void
    {
        $timestamp = esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($post['published_at'] . ' UTC')));
        $content = wpautop(esc_html($post['content']));

        echo '<article class="microblog-post">';
        echo '<header>';
        echo '<strong>' . esc_html($post['author_display'] ?: __('Anonymous', 'microblog')) . '</strong> ? ' . $timestamp;
        echo '</header>';
        echo '<div class="microblog-post__body">' . $content . '</div>';
        echo '<footer class="microblog-post__meta">';
        echo '<span class="votes">? ' . intval($post['cached_upvotes']) . ' ? ' . intval($post['cached_downvotes']) . '</span>';
        echo '<span class="comments">?? ' . intval($post['cached_comment_count']) . '</span>';
        echo $this->render_vote_form($post['uuid']);
        echo $this->render_comment_toggle($post['uuid']);
        echo $this->render_report_button($post['uuid']);
        echo '</footer>';
        echo $this->render_comments($post['uuid']);
        echo '</article>';
    }

    private function render_vote_form(string $post_uuid): string
    {
        if (!is_user_logged_in()) {
            return '';
        }

        ob_start();
        ?>
        <form method="post" class="microblog-vote">
            <?php wp_nonce_field('mb_cast_vote', '_mbnonce'); ?>
            <input type="hidden" name="mb_action" value="cast_vote">
            <input type="hidden" name="resource_uuid" value="<?php echo esc_attr($post_uuid); ?>">
            <input type="hidden" name="resource_type" value="post">
            <button type="submit" name="vote_value" value="1">?</button>
            <button type="submit" name="vote_value" value="-1">?</button>
        </form>
        <?php
        return ob_get_clean();
    }

    private function render_comment_toggle(string $post_uuid): string
    {
        if (!is_user_logged_in()) {
            return '';
        }

        ob_start();
        ?>
        <details class="microblog-comments">
            <summary><?php esc_html_e('Comments', 'microblog'); ?></summary>
            <div class="microblog-comment-form">
                <form method="post">
                    <?php wp_nonce_field('mb_create_comment', '_mbnonce'); ?>
                    <input type="hidden" name="mb_action" value="create_comment">
                    <input type="hidden" name="post_uuid" value="<?php echo esc_attr($post_uuid); ?>">
                    <textarea name="mb_comment" rows="2" required></textarea>
                    <button type="submit" class="button">Submit</button>
                </form>
            </div>
        <?php
        return ob_get_clean();
    }

    private function render_report_button(string $resource_uuid): string
    {
        if (!is_user_logged_in()) {
            return '';
        }

        ob_start();
        ?>
        <form method="post" class="microblog-report">
            <?php wp_nonce_field('mb_report_content', '_mbnonce'); ?>
            <input type="hidden" name="mb_action" value="report_content">
            <input type="hidden" name="resource_uuid" value="<?php echo esc_attr($resource_uuid); ?>">
            <input type="hidden" name="resource_type" value="post">
            <input type="text" name="reason" placeholder="<?php esc_attr_e('Reason', 'microblog'); ?>" required>
            <button type="submit" class="button-link">?</button>
        </form>
        <?php
        return ob_get_clean();
    }

    private function render_comments(string $post_uuid): string
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}mb_comments WHERE post_uuid = %s AND status = 'published' ORDER BY path ASC",
                $post_uuid
            ),
            ARRAY_A
        );

        if (empty($rows)) {
            return '</details>';
        }

        $output = '<ul class="microblog-comment-list">';
        foreach ($rows as $comment) {
            $padding = intval($comment['depth']) * 12;
            $output .= '<li style="margin-left:' . $padding . 'px">';
            $output .= '<strong>' . esc_html($comment['author_display']) . '</strong> ';
            $output .= wp_kses_post(wpautop(esc_html($comment['content'])));
            $output .= '</li>';
        }
        $output .= '</ul></details>';

        return $output;
    }
}

/**
 * Main plugin orchestrator
 */
final class MB_Microblog
{
    private static $instance = null;
    private $frontend;
    private $rest;
    private $moderation;

    public static function instance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        $this->frontend = new MB_Microblog_Frontend();
        $this->rest = new MB_Microblog_Rest();
        $this->moderation = new MB_Microblog_Moderation();

        add_action('init', [$this, 'bootstrap']);
        add_action('rest_api_init', [$this->rest, 'register_routes']);
        add_action('init', [$this, 'schedule_events']);
        add_action(MB_MICROBLOG_EVENT_HOOK, [$this, 'process_event_queue']);
        add_action('admin_menu', [$this, 'register_admin_menu']);
        add_action('admin_init', [$this->moderation, 'handle_actions']);
        add_action('show_user_profile', [$this, 'render_user_identity_field']);
        add_action('edit_user_profile', [$this, 'render_user_identity_field']);
        add_action('personal_options_update', [$this, 'save_user_identity_field']);
        add_action('edit_user_profile_update', [$this, 'save_user_identity_field']);
        add_action('admin_post_mb_microblog_save_settings', [$this, 'handle_settings_save']);
        add_filter('cron_schedules', [$this, 'add_cron_schedules']);
    }

    public function add_cron_schedules($schedules)
    {
        if (!isset($schedules['minute'])) {
            $schedules['minute'] = [
                'interval' => 60,
                'display'  => __('Every Minute', 'microblog'),
            ];
        }

        return $schedules;
    }

    public function bootstrap(): void
    {
        $this->frontend->register_shortcodes();
    }

    public function schedule_events(): void
    {
        if (!wp_next_scheduled(MB_MICROBLOG_EVENT_HOOK)) {
            wp_schedule_event(time() + 60, 'minute', MB_MICROBLOG_EVENT_HOOK);
        }
    }

    public function process_event_queue(): void
    {
        $events = MB_Microblog_Event_Queue::get_pending_events();
        foreach ($events as $event) {
            MB_Microblog_Event_Queue::mark_processing((int) $event['id']);
            $success = $this->dispatch_event($event);
            if ($success) {
                MB_Microblog_Event_Queue::mark_complete((int) $event['id']);
            } else {
                $attempts = (int) $event['attempts'] + 1;
                MB_Microblog_Event_Queue::mark_failed((int) $event['id'], 'Dispatch failed', $attempts);
            }
        }
    }

    private function dispatch_event(array $event): bool
    {
        $direction = $event['direction'];
        $payload = $event['payload'];
        $target = $event['target_site'];

        if ('outbound' !== $direction) {
            return true;
        }

        $body = $payload;
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return false;
        }

        $request_body = wp_json_encode(
            array_merge(
                [
                    'event_uuid'     => $event['event_uuid'],
                    'event_type'     => $event['event_type'],
                    'schema_version' => '1.0',
                    'occurred_at'    => gmdate('c'),
                ],
                ['payload' => $decoded]
            )
        );

        $headers = $this->build_outbound_headers($target, $request_body);
        $endpoint = $this->resolve_target_endpoint($target);

        if (!$endpoint) {
            return false;
        }

        $response = wp_remote_post(
            $endpoint,
            [
                'headers' => $headers,
                'body'    => $request_body,
                'timeout' => 15,
            ]
        );

        if (is_wp_error($response)) {
            return false;
        }

        $code = wp_remote_retrieve_response_code($response);
        return $code >= 200 && $code < 300;
    }

    private function resolve_target_endpoint(string $target_site): ?string
    {
        $mode = MB_Microblog_Settings::get_mode();

        if ('node' === $mode) {
            $node_settings = MB_Microblog_Settings::get_node_settings();
            if (empty($node_settings['trunk_base_url'])) {
                return null;
            }
            return rtrim($node_settings['trunk_base_url'], '/') . '/wp-json/microblog/v1/events';
        }

        // trunk ? node
        global $wpdb;
        $node = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT base_url FROM {$wpdb->prefix}mb_nodes WHERE slug = %s",
                $target_site
            )
        );

        if (!$node || empty($node->base_url)) {
            return null;
        }

        return rtrim($node->base_url, '/') . '/wp-json/microblog/v1/events';
    }

    private function build_outbound_headers(string $target_site, string $body): array
    {
        $identity = MB_Microblog_Settings::get_identity_settings();
        $slug = MB_Microblog_Helper::get_site_slug();
        $mode = MB_Microblog_Settings::get_mode();
        $secret = $identity['shared_secret'] ?? '';
        $auth_header = null;

        if ('node' === $mode) {
            $node_settings = MB_Microblog_Settings::get_node_settings();
            if (!empty($node_settings['shared_secret'])) {
                $secret = $node_settings['shared_secret'];
            }

            if (!empty($node_settings['trunk_application_user']) && !empty($node_settings['trunk_application_password'])) {
                $auth_header = 'Basic ' . base64_encode($node_settings['trunk_application_user'] . ':' . $node_settings['trunk_application_password']);
            }
        } else {
            global $wpdb;
            $node = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT application_user, application_password, shared_secret FROM {$wpdb->prefix}mb_nodes WHERE slug = %s",
                    $target_site
                )
            );
            if ($node) {
                if (!empty($node->shared_secret)) {
                    $secret = $node->shared_secret;
                }
                if (!empty($node->application_user) && !empty($node->application_password)) {
                    $auth_header = 'Basic ' . base64_encode($node->application_user . ':' . $node->application_password);
                }
            }
        }

        $signature = 'sha256=' . hash_hmac('sha256', $body, $secret);

        $headers = [
            'Content-Type'   => 'application/json',
            'X-MB-Node'      => $slug,
            'X-MB-Signature' => $signature,
        ];

        if ($auth_header) {
            $headers['Authorization'] = $auth_header;
        }

        return $headers;
    }

    public function register_admin_menu(): void
    {
        add_menu_page(
            __('Microblog', 'microblog'),
            __('Microblog', 'microblog'),
            'manage_options',
            'mb-microblog',
            [$this, 'render_settings_page'],
            'dashicons-format-status'
        );

        $this->moderation->register_menu();

        add_submenu_page(
            'mb-microblog',
            __('Event Queue', 'microblog'),
            __('Event Queue', 'microblog'),
            'manage_options',
            'mb-microblog-queue',
            [$this, 'render_queue_page']
        );
    }

    public function render_settings_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(__('You do not have permission.', 'microblog'));
        }

        $mode = MB_Microblog_Settings::get_mode();
        $identity = MB_Microblog_Settings::get_identity_settings();
        $node_settings = MB_Microblog_Settings::get_node_settings();
        $trunk_settings = MB_Microblog_Settings::get_trunk_settings();

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('Microblog Settings', 'microblog') . '</h1>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('mb_microblog_save_settings', '_mbnonce');
        echo '<input type="hidden" name="action" value="mb_microblog_save_settings">';

        echo '<h2>' . esc_html__('Mode', 'microblog') . '</h2>';
        echo '<select name="mode">';
        printf('<option value="node" %s>%s</option>', selected($mode, 'node', false), esc_html__('Node (private instance)', 'microblog'));
        printf('<option value="trunk" %s>%s</option>', selected($mode, 'trunk', false), esc_html__('Trunk (aggregator)', 'microblog'));
        echo '</select>';

        echo '<h2>' . esc_html__('Site Identity', 'microblog') . '</h2>';
        echo '<table class="form-table">';
        echo '<tr><th>' . esc_html__('Site Slug', 'microblog') . '</th><td><input type="text" name="identity[site_slug]" value="' . esc_attr($identity['site_slug']) . '"></td></tr>';
        echo '<tr><th>' . esc_html__('Site Name', 'microblog') . '</th><td><input type="text" name="identity[site_name]" value="' . esc_attr($identity['site_name']) . '"></td></tr>';
        echo '<tr><th>' . esc_html__('Shared Secret', 'microblog') . '</th><td><input type="text" name="identity[shared_secret]" value="' . esc_attr($identity['shared_secret']) . '" size="40"></td></tr>';
        echo '</table>';

        echo '<h2>' . esc_html__('Node Settings', 'microblog') . '</h2>';
        echo '<table class="form-table">';
        echo '<tr><th>' . esc_html__('Trunk Base URL', 'microblog') . '</th><td><input type="url" name="node[trunk_base_url]" value="' . esc_attr($node_settings['trunk_base_url']) . '" size="40"></td></tr>';
        echo '<tr><th>' . esc_html__('Trunk Application User', 'microblog') . '</th><td><input type="text" name="node[trunk_application_user]" value="' . esc_attr($node_settings['trunk_application_user']) . '"></td></tr>';
        echo '<tr><th>' . esc_html__('Trunk Application Password', 'microblog') . '</th><td><input type="password" name="node[trunk_application_password]" value="' . esc_attr($node_settings['trunk_application_password']) . '"></td></tr>';
        echo '<tr><th>' . esc_html__('Node Shared Secret', 'microblog') . '</th><td><input type="text" name="node[shared_secret]" value="' . esc_attr($node_settings['shared_secret']) . '" size="40"></td></tr>';
        echo '</table>';

        echo '<h2>' . esc_html__('Trunk Settings', 'microblog') . '</h2>';
        echo '<table class="form-table">';
        echo '<tr><th>' . esc_html__('Allow Auto Register Nodes', 'microblog') . '</th><td><input type="checkbox" name="trunk[allow_auto_register]" value="1" ' . checked($trunk_settings['allow_auto_register'], true, false) . '></td></tr>';
        echo '<tr><th>' . esc_html__('Default Shared Secret', 'microblog') . '</th><td><input type="text" name="trunk[default_shared_secret]" value="' . esc_attr($trunk_settings['default_shared_secret']) . '" size="40"></td></tr>';
        echo '</table>';

        submit_button(__('Save Changes', 'microblog'));
        echo '</form>';
        echo '</div>';
    }

    public function render_queue_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(__('You do not have permission.', 'microblog'));
        }

        global $wpdb;

        $events = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}mb_events ORDER BY created_at DESC LIMIT 50",
            ARRAY_A
        );

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('Event Queue', 'microblog') . '</h1>';
        if (empty($events)) {
            echo '<p>' . esc_html__('No events queued.', 'microblog') . '</p>';
        } else {
            echo '<table class="widefat striped">';
            echo '<thead><tr><th>' . esc_html__('UUID', 'microblog') . '</th><th>' . esc_html__('Type', 'microblog') . '</th><th>' . esc_html__('Direction', 'microblog') . '</th><th>' . esc_html__('Status', 'microblog') . '</th><th>' . esc_html__('Attempts', 'microblog') . '</th><th>' . esc_html__('Scheduled', 'microblog') . '</th></tr></thead><tbody>';
            foreach ($events as $event) {
                echo '<tr>';
                echo '<td>' . esc_html($event['event_uuid']) . '</td>';
                echo '<td>' . esc_html($event['event_type']) . '</td>';
                echo '<td>' . esc_html($event['direction']) . '</td>';
                echo '<td>' . esc_html($event['status']) . '</td>';
                echo '<td>' . intval($event['attempts']) . '</td>';
                echo '<td>' . esc_html($event['scheduled_at']) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }

    public function handle_settings_save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(__('You do not have permission.', 'microblog'));
        }

        if (!MB_Microblog_Helper::verify_nonce('mb_microblog_save_settings', '_mbnonce')) {
            wp_die(__('Invalid nonce.', 'microblog'));
        }

        $mode = isset($_POST['mode']) ? sanitize_text_field(wp_unslash($_POST['mode'])) : 'node';
        MB_Microblog_Settings::set_mode($mode);

        if (!empty($_POST['identity']) && is_array($_POST['identity'])) {
            MB_Microblog_Settings::save_identity_settings(wp_unslash($_POST['identity']));
        }

        if (!empty($_POST['node']) && is_array($_POST['node'])) {
            MB_Microblog_Settings::save_node_settings(wp_unslash($_POST['node']));
        }

        if (!empty($_POST['trunk']) && is_array($_POST['trunk'])) {
            MB_Microblog_Settings::save_trunk_settings(wp_unslash($_POST['trunk']));
        }

        wp_safe_redirect(add_query_arg('updated', 'true', wp_get_referer() ?: admin_url('admin.php?page=mb-microblog')));
        exit;
    }

    public function render_user_identity_field(\WP_User $user): void
    {
        $value = get_user_meta($user->ID, 'microblog_external_id', true);
        ?>
        <h2><?php esc_html_e('Microblog Identity', 'microblog'); ?></h2>
        <table class="form-table">
            <tr>
                <th><label for="microblog_external_id"><?php esc_html_e('External Identity (Google sub or unique ID)', 'microblog'); ?></label></th>
                <td>
                    <input type="text" name="microblog_external_id" id="microblog_external_id" value="<?php echo esc_attr($value); ?>" class="regular-text">
                </td>
            </tr>
        </table>
        <?php
    }

    public function save_user_identity_field(int $user_id): void
    {
        if (!current_user_can('edit_user', $user_id)) {
            return;
        }

        if (!isset($_POST['microblog_external_id'])) {
            return;
        }

        $value = sanitize_text_field(wp_unslash($_POST['microblog_external_id']));
        update_user_meta($user_id, 'microblog_external_id', $value);
    }
}

MB_Microblog::instance();
