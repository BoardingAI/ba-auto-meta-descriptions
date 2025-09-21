<?php
/*
Plugin Name: BA Auto Yoast Meta Descriptions
Description: Automatically (and safely) generates Yoast meta descriptions on publish using the OpenAI API. Non-destructive (never overwrites hand-written text), race-condition guarded (blocks late empty updates & deletions), with a rolling full-site batch tool (with progress bar), connection self-test, server-side debug logging, and cron verification. During batch runs, it forcefully suppresses pingbacks, outbound “update service” pings, and emails. Never bumps post modified dates.
Version: 2.2.1
Author: BoardingAI
*/

if (!defined('ABSPATH')) {
    exit;
}

/**
 * BA_Auto_Meta_Descriptions
 *
 * 2.2.1 updates:
 * - Fixed a race condition causing multiple API calls on manual publish by replacing the non-atomic transient lock with a robust, atomic post-meta lock. This ensures only one generation process can run per post, even with concurrent requests from Gutenberg.
 *
 * 2.2.0 updates:
 * - Restored all core functions from v1.9.1 while keeping the redesigned UI from v2.1.0.
 * - Re-added legacy AJAX endpoints (count, legacy batch, missing-only pagination) for compatibility.
 * - Preserved strong suppression of pingbacks/emails during batch and non-destructive guards.
 */
class BA_Auto_Meta_Descriptions {

    const OPT_KEY                = 'ba_amd_options';
    const CORE_SETTINGS_PAGE     = 'ba_amd_core_settings';
    const ADVANCED_SETTINGS_PAGE = 'ba_amd_advanced_settings';
    const NONCE                  = 'ba_amd_nonce';
    const LOCK_T                 = 'ba_amd_lock_'; // Legacy transient lock prefix, no longer used for core locking.
    const YOAST_META_KEY         = '_yoast_wpseo_metadesc';
    const ERR_T_PREFIX           = 'ba_amd_last_error_';
    const CRON_GEN_HOOK          = 'ba_amd_cron_generate';
    const CRON_VERIFY_HOOK       = 'ba_amd_cron_verify';
    const CRON_NUDGE_HOOK        = 'ba_amd_cron_nudge';
    const RETRY_META_KEY         = '_ba_amd_retry_count';
    const RETRY_CAP              = 3;

    // --- Atomic Lock Constants ---
    const LOCK_META_KEY          = '_ba_amd_lock_ts';
    const LOCK_TTL               = 180; // seconds, prevents stale locks

    // Temporary notification suppression (batch-safe)
    const OPT_SUPPRESS_NOTIFS    = 'ba_amd_suppress_notifications';
    const OPT_ORIG_PING_OPT      = 'ba_amd_original_pingback_flag';
    const OPT_ORIG_PING_SITES    = 'ba_amd_original_ping_sites';

    public function __construct() {
        // Admin UI
        add_action('admin_menu', [$this, 'add_tools_page']);
        add_action('admin_init', [$this, 'register_settings']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'settings_link']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);   // post editor UI helpers
        add_action('admin_enqueue_scripts', [$this, 'enqueue_tools_assets']);   // tools page
        add_action('admin_notices', [$this, 'maybe_admin_notice']);

        // Primary write path(s)
        add_action('save_post',              [$this, 'maybe_generate_on_save'], 10000, 3);
        add_action('transition_post_status', [$this, 'maybe_generate_on_publish'], 10, 3);
        add_action('publish_post',           [$this, 'maybe_generate_on_publish_simple'], 10, 2);
        add_action('publish_future_post',    [$this, 'maybe_generate_on_publish_simple'], 10, 2);
        add_action('wp_after_insert_post',   [$this, 'maybe_generate_after_insert'], 20, 4);
        add_action('rest_after_insert_post', [$this, 'maybe_generate_after_rest'], 20, 3);

        // Yoast saves its metabox fields on save; run after that too.
        add_action('wpseo_saved_postdata',   [$this, 'maybe_generate_after_yoast'], 9999, 1);

        // Short-circuit guards
        add_filter('update_post_metadata',   [$this, 'guard_yoast_overwrite'], 10000, 5);
        add_filter('delete_post_metadata',   [$this, 'guard_yoast_delete'],    10000, 5);

        // Cron fallback & verify
        add_action(self::CRON_GEN_HOOK,      [$this, 'cron_generate_handler'], 10, 1);
        add_action(self::CRON_VERIFY_HOOK,   [$this, 'cron_verify_handler'],   10, 1);
        add_action(self::CRON_NUDGE_HOOK,    [$this, 'cron_nudge_handler'],    10, 1);

        // AJAX
        add_action('wp_ajax_ba_amd_dry_run_stats',           [$this, 'ajax_dry_run_stats']);
        add_action('wp_ajax_ba_amd_get_all_ids_paginated',   [$this, 'ajax_get_all_ids_paginated']);
        add_action('wp_ajax_ba_amd_get_missing_ids_paginated',[$this, 'ajax_get_missing_ids_paginated']); // restored
        add_action('wp_ajax_ba_amd_process_one',             [$this, 'ajax_process_one']);
        add_action('wp_ajax_ba_amd_selftest',                [$this, 'ajax_selftest']);
        add_action('wp_ajax_ba_amd_disable_notifications',   [$this, 'ajax_disable_notifications']);
        add_action('wp_ajax_ba_amd_enable_notifications',    [$this, 'ajax_enable_notifications']);
        // Legacy/compat AJAX restored
        add_action('wp_ajax_ba_amd_count_missing',           [$this, 'ajax_count_missing']);
        add_action('wp_ajax_ba_amd_process_batch',           [$this, 'ajax_process_batch']);
        add_action('wp_ajax_ba_amd_get_batch_ids',           [$this, 'ajax_get_batch_ids']);
        // Debug AJAX
        add_action('wp_ajax_ba_amd_debug_status',            [$this, 'ajax_debug_status']);
        add_action('wp_ajax_ba_amd_get_meta',                [$this, 'ajax_get_meta']);
        add_action('wp_ajax_ba_amd_force_generate',          [$this, 'ajax_force_generate']);

        // WP-CLI (optional)
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('ba-amd generate', [$this, 'cli_generate_missing']);
        }

        // Lifecycle
        register_activation_hook(__FILE__,   [$this, 'on_activate']);
        register_deactivation_hook(__FILE__, [$this, 'on_deactivate']);

        // Apply suppression if requested (persist across AJAX calls until re-enabled)
        $this->maybe_apply_suppression_filters();

        $this->debug_log('Plugin boot');
    }

    // ---------------------------------------------------------------------
    // Options & Settings
    // ---------------------------------------------------------------------

    public static function defaults() {
        return [
            'api_key'           => '',
            'model'             => 'gpt-4o-mini',
            'temperature'       => 0.4,
            'max_tokens'        => 100,
            'auto_enable'       => 1,
            'batch_size'        => 10,
            'batch_concurrency' => 1,
            'post_types'        => ['post'],
            'context_chars'     => 1200,
            'timeout'           => 45,
            'debug_mode'        => 0,
            'reindex_mode'      => 'schedule',
            'http_transport'    => 'wp_http',
        ];
    }

    public function get_options() {
        return wp_parse_args(get_option(self::OPT_KEY, []), self::defaults());
    }

    public function sanitize_options($opts) {
        $d = self::defaults();
        $o = $this->get_options();

        $o['api_key']           = isset($opts['api_key']) ? trim($opts['api_key']) : $o['api_key'];
        $o['model']             = isset($opts['model']) && in_array($opts['model'], ['gpt-4o-mini', 'gpt-4o'], true) ? sanitize_text_field($opts['model']) : $d['model'];
        $o['temperature']       = isset($opts['temperature']) ? floatval($opts['temperature']) : $o['temperature'];
        $o['max_tokens']        = isset($opts['max_tokens']) ? intval($opts['max_tokens']) : $o['max_tokens'];
        $o['auto_enable']       = !empty($opts['auto_enable']) ? 1 : 0;
        $o['batch_size']        = isset($opts['batch_size']) ? max(1, min(50, intval($opts['batch_size']))) : $o['batch_size'];
        $o['batch_concurrency'] = isset($opts['batch_concurrency']) ? max(1, min(10, intval($opts['batch_concurrency']))) : $o['batch_concurrency'];

        // Validate post types against registered public types
        if (isset($opts['post_types'])) {
            $requested = array_values(array_filter(array_map('sanitize_text_field', (array) $opts['post_types'])));
            $allowed   = array_keys(get_post_types(['public' => true]));
            $o['post_types'] = array_values(array_intersect($requested, $allowed));
            if (empty($o['post_types'])) {
                $o['post_types'] = $d['post_types'];
            }
        }

        $o['context_chars']     = isset($opts['context_chars']) ? max(400, min(15000, intval($opts['context_chars']))) : $o['context_chars'];
        $o['timeout']           = isset($opts['timeout']) ? max(10, min(120, intval($opts['timeout']))) : $o['timeout'];
        $o['debug_mode']        = !empty($opts['debug_mode']) ? 1 : 0;

        $valid_modes            = ['schedule', 'immediate', 'none'];
        $o['reindex_mode']      = isset($opts['reindex_mode']) && in_array($opts['reindex_mode'], $valid_modes, true) ? $opts['reindex_mode'] : $o['reindex_mode'];

        $valid_transports       = ['wp_http', 'curl'];
        $o['http_transport']    = isset($opts['http_transport']) && in_array($opts['http_transport'], $valid_transports, true) ? $opts['http_transport'] : $o['http_transport'];

        return $o + $d;
    }

    public function settings_link($links) {
        $url     = admin_url('tools.php?page=ba-amd-tools');
        $links[] = '<a href="' . esc_url($url) . '">Dashboard & Settings</a>';
        return $links;
    }

    public function add_tools_page() {
        add_management_page('Auto Meta Descriptions', 'Auto Meta Descriptions', 'manage_options', 'ba-amd-tools', [$this, 'render_tools_page']);
    }

    public function register_settings() {
        register_setting(self::OPT_KEY, self::OPT_KEY, [$this, 'sanitize_options']);

        // --- Core Settings Section ---
        add_settings_section('ba_amd_core_section', null, '__return_false', self::CORE_SETTINGS_PAGE);

        add_settings_field('api_key', 'OpenAI API Key', function () {
            $o = $this->get_options();
            echo '<input type="password" name="' . self::OPT_KEY . '[api_key]" value="' . esc_attr($o['api_key']) . '" class="regular-text" placeholder="sk-..." />';
            echo '<p class="description">Required. Get your key from the <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener">OpenAI Platform</a>.</p>';
        }, self::CORE_SETTINGS_PAGE, 'ba_amd_core_section');

        add_settings_field('auto_enable', 'Automatic Generation', function () {
            $o = $this->get_options();
            echo '<label><input type="checkbox" name="' . self::OPT_KEY . '[auto_enable]" value="1" ' . checked(1, (int) $o['auto_enable'], false) . ' /> <strong>Enable auto-generation on publish</strong></label>';
            echo '<p class="description">Only fills Yoast meta when empty (non-destructive).</p>';
        }, self::CORE_SETTINGS_PAGE, 'ba_amd_core_section');

        add_settings_field('post_types', 'Enabled Post Types', function () {
            $o  = $this->get_options();
            $pt = get_post_types(['public' => true], 'objects');
            foreach ($pt as $slug => $obj) {
                echo '<label style="display:inline-block;min-width:180px;margin:4px 10px 4px 0;">';
                echo '<input type="checkbox" name="' . self::OPT_KEY . '[post_types][]" value="' . esc_attr($slug) . '" ' . checked(in_array($slug, (array) $o['post_types'], true), true, false) . ' /> ';
                echo esc_html($obj->labels->singular_name) . '</label>';
            }
            echo '<p class="description">Select which post types the plugin should be active for.</p>';
        }, self::CORE_SETTINGS_PAGE, 'ba_amd_core_section');

        // --- Advanced Settings Section ---
        add_settings_section('ba_amd_advanced_section', null, '__return_false', self::ADVANCED_SETTINGS_PAGE);

        add_settings_field('model', 'AI Model', function () {
            $o = $this->get_options();
            $current_model = esc_attr($o['model']);
            $models = [
                'gpt-4o-mini' => 'GPT-4o Mini (Fast & Economical - Recommended)',
                'gpt-4o'      => 'GPT-4o (Most Powerful)',
            ];
            echo '<select name="' . self::OPT_KEY . '[model]">';
            foreach ($models as $value => $label) {
                echo '<option value="' . $value . '"' . selected($current_model, $value, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '<p class="description">Choose the AI model for generating descriptions. <strong>GPT-4o Mini</strong> is the best choice for most users.</p>';
        }, self::ADVANCED_SETTINGS_PAGE, 'ba_amd_advanced_section');

        add_settings_field('temperature', 'AI Creativity (Temperature)', function () {
            $o = $this->get_options();
            echo '<input type="number" step="0.1" min="0" max="2" name="' . self::OPT_KEY . '[temperature]" value="' . esc_attr($o['temperature']) . '" class="small-text" />';
            echo '<p class="description">Controls randomness. Lower values make output more focused; higher values make it more creative. Default <code>0.4</code>.</p>';
        }, self::ADVANCED_SETTINGS_PAGE, 'ba_amd_advanced_section');

        add_settings_field('max_tokens', 'Generated Length (Max Tokens)', function () {
            $o = $this->get_options();
            echo '<input type="number" min="1" step="1" name="' . self::OPT_KEY . '[max_tokens]" value="' . esc_attr($o['max_tokens']) . '" class="small-text" />';
            echo '<p class="description">No hard cap in UI. Use any positive integer. 60–120 is typically plenty for a single sentence.</p>';
        }, self::ADVANCED_SETTINGS_PAGE, 'ba_amd_advanced_section');

        add_settings_field('context_chars', 'Content Context Limit', function () {
            $o = $this->get_options();
            echo '<input type="number" min="400" max="15000" name="' . self::OPT_KEY . '[context_chars]" value="' . esc_attr($o['context_chars']) . '" class="small-text" />';
            echo '<p class="description">Characters of the post content to send to the AI as context. Default <code>1200</code>.</p>';
        }, self::ADVANCED_SETTINGS_PAGE, 'ba_amd_advanced_section');

        add_settings_field('batch_size', 'Bulk Processing Page Size', function () {
            $o = $this->get_options();
            echo '<input type="number" min="1" max="50" name="' . self::OPT_KEY . '[batch_size]" value="' . esc_attr($o['batch_size']) . '" class="small-text" />';
            echo '<p class="description">How many posts to fetch per page during bulk runs. Default <code>10</code>.</p>';
        }, self::ADVANCED_SETTINGS_PAGE, 'ba_amd_advanced_section');

        add_settings_field('batch_concurrency', 'Bulk Processing Concurrency', function () {
            $o = $this->get_options();
            echo '<input type="number" min="1" max="10" name="' . self::OPT_KEY . '[batch_concurrency]" value="' . esc_attr($o['batch_concurrency']) . '" class="small-text" />';
            echo '<p class="description">Number of posts processed in parallel during bulk runs. Default <code>1</code>.</p>';
        }, self::ADVANCED_SETTINGS_PAGE, 'ba_amd_advanced_section');

        add_settings_field('timeout', 'API Timeout', function () {
            $o = $this->get_options();
            echo '<input type="number" min="10" max="120" name="' . self::OPT_KEY . '[timeout]" value="' . esc_attr($o['timeout']) . '" class="small-text" />';
            echo '<p class="description">Seconds to wait for a response from OpenAI. Default <code>45</code>.</p>';
        }, self::ADVANCED_SETTINGS_PAGE, 'ba_amd_advanced_section');

        add_settings_field('reindex_mode', 'Yoast SEO Re-indexing', function () {
            $o = $this->get_options();
            $m = esc_attr($o['reindex_mode']);
            echo '<select name="' . self::OPT_KEY . '[reindex_mode]">';
            echo '<option value="schedule"' . selected($m, 'schedule', false) . '>Schedule (Recommended)</option>';
            echo '<option value="immediate"' . selected($m, 'immediate', false) . '>Immediate</option>';
            echo '<option value="none"' . selected($m, 'none', false) . '>None</option>';
            echo '</select>';
            echo '<p class="description">How to nudge Yoast after writes. No pingbacks or external pings are ever sent.</p>';
        }, self::ADVANCED_SETTINGS_PAGE, 'ba_amd_advanced_section');

        add_settings_field('http_transport', 'Connection Method', function () {
            $o = $this->get_options();
            $t = esc_attr($o['http_transport']);
            echo '<select name="' . self::OPT_KEY . '[http_transport]">';
            echo '<option value="wp_http"' . selected($t, 'wp_http', false) . '>WordPress HTTP API (Default)</option>';
            echo '<option value="curl"' . selected($t, 'curl', false) . '>Direct cURL</option>';
            echo '</select>';
            echo '<p class="description">Only change if you hit connection issues.</p>';
        }, self::ADVANCED_SETTINGS_PAGE, 'ba_amd_advanced_section');

        add_settings_field('debug_mode', 'Debug Mode', function () {
            $o = $this->get_options();
            echo '<label><input type="checkbox" name="' . self::OPT_KEY . '[debug_mode]" value="1" ' . checked(1, (int) $o['debug_mode'], false) . ' /> Enable server & browser console logging</label>';
            echo '<p class="description">For troubleshooting. Writes to server error_log and browser console.</p>';
        }, self::ADVANCED_SETTINGS_PAGE, 'ba_amd_advanced_section');
    }

    // ---------------------------------------------------------------------
    // Admin UI
    // ---------------------------------------------------------------------

    public function enqueue_tools_assets($hook) {
        if ($hook === 'tools_page_ba-amd-tools') {
            wp_enqueue_script('jquery');
        }
    }

    public function render_tools_page() {
        if (!current_user_can('manage_options')) return;
        $o = $this->get_options();
        ?>
        <div class="wrap ba-amd-wrap">
            <h1><?php esc_html_e('Auto Meta Descriptions', 'ba-amd'); ?></h1>

            <h2 class="nav-tab-wrapper">
                <a href="#dashboard" class="nav-tab nav-tab-active" data-tab="dashboard">Dashboard</a>
                <a href="#settings" class="nav-tab" data-tab="settings">Settings</a>
                <a href="#advanced" class="nav-tab" data-tab="advanced">Advanced Settings</a>
            </h2>

            <div id="dashboard" class="tab-content active-tab">
                <div class="ba-amd-section">
                    <h2>Site Status</h2>
                    <p>Run a quick scan to see your site's current meta description coverage for enabled post types.</p>
                    <div class="ba-amd-stats-grid">
                        <div class="ba-amd-stat-card">
                            <div class="stat-value" id="ba-amd-total-posts">--</div>
                            <div class="stat-label">Total Published Posts</div>
                        </div>
                        <div class="ba-amd-stat-card">
                            <div class="stat-value" id="ba-amd-missing-posts">--</div>
                            <div class="stat-label">Posts Missing Meta</div>
                        </div>
                        <div class="ba-amd-stat-card">
                            <div class="stat-value" id="ba-amd-coverage">--%</div>
                            <div class="stat-label">Meta Coverage</div>
                        </div>
                    </div>
                    <p>
                        <button id="ba-amd-dry-run-btn" class="button button-secondary">
                            <span class="dashicons dashicons-search"></span> Scan Site
                        </button>
                    </p>
                </div>

                <div class="ba-amd-section">
                    <h2>Bulk Generation</h2>
                    <p>Fill missing meta descriptions for all published posts. This process is non-destructive and will skip any post that already has a meta description.</p>
                    <p><strong>Note:</strong> During the bulk run, this tool temporarily and safely disables all outgoing pings and emails to prevent unwanted notifications. They are restored when the process completes.</p>
                    <div class="ba-amd-batch-controls">
                        <button id="ba-amd-batch-run" class="button button-primary">Process Entire Site</button>
                        <label for="ba-amd-concurrency">Concurrency:</label>
                        <input id="ba-amd-concurrency" type="number" min="1" max="10" value="<?php echo intval($o['batch_concurrency']); ?>" class="small-text" />
                        <button id="ba-amd-count" class="button">Count Missing</button>
                        <span id="ba-amd-count-result" class="ba-amd-ajax-result"></span>
                    </div>
                    <p class="description">Page size: <?php echo intval($o['batch_size']); ?> posts per page (configurable in Advanced Settings).</p>

                    <div id="batch-ai-progress-wrapper" style="display:none;">
                        <div id="batch-ai-progress"><span class="animated-gradient"></span></div>
                        <p><strong>DO NOT CLOSE THIS WINDOW.</strong><br>Processing meta descriptions... <span class="progress-text">0</span>% completed.</p>
                    </div>
                </div>

                <div class="ba-amd-section">
                    <h2>Diagnostics</h2>
                    <p>Test the connection to the OpenAI API using your saved key and model settings.</p>
                       <p>
                        <button id="ba-amd-selftest" class="button">Run Connection Test</button>
                        <span id="ba-amd-selftest-result" class="ba-amd-ajax-result"></span>
                    </p>
                </div>
            </div>

            <form method="post" action="options.php">
                <?php settings_fields(self::OPT_KEY); ?>

                <div id="settings" class="tab-content">
                    <div class="ba-amd-section">
                        <h2>Core Settings</h2>
                        <p>These are the essential settings required to get the plugin working.</p>
                        <?php do_settings_sections(self::CORE_SETTINGS_PAGE); ?>
                    </div>
                    <?php submit_button('Save Settings'); ?>
                </div>

                <div id="advanced" class="tab-content">
                    <div class="ba-amd-section">
                        <h2>Advanced Settings</h2>
                        <p>Fine-tune the plugin's behavior, performance, and connection settings.</p>
                        <?php do_settings_sections(self::ADVANCED_SETTINGS_PAGE); ?>
                    </div>
                    <?php submit_button('Save All Settings'); ?>
                </div>
            </form>
        </div>
        <style>
            .ba-amd-wrap .nav-tab-wrapper { margin-bottom: 20px; }
            .ba-amd-wrap .tab-content { display: none; }
            .ba-amd-wrap .tab-content.active-tab { display: block; }
            .ba-amd-wrap .ba-amd-section { background: #fff; border: 1px solid #c3c4c7; padding: 1px 20px 20px; margin-bottom: 20px; }
            .ba-amd-stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin: 20px 0; }
            .ba-amd-stat-card { background-color: #f6f7f7; border: 1px solid #e0e0e0; border-left: 5px solid #2271b1; padding: 15px 20px; text-align: center; }
            .ba-amd-stat-card .stat-value { font-size: 2.5em; font-weight: 600; line-height: 1.1; }
            .ba-amd-stat-card .stat-label { font-size: 0.9em; color: #50575e; }
            .ba-amd-wrap .button .dashicons { vertical-align: middle; margin-right: 5px; }
            #ba-amd-dry-run-btn { display: inline-flex; align-items: center; justify-content: center; }
            .ba-amd-batch-controls { display: flex; align-items: center; gap: 10px; margin: 15px 0; }
            .ba-amd-ajax-result { margin-left:10px; font-style: italic; }
            #batch-ai-progress-wrapper { margin-top: 20px; }
            #batch-ai-progress { width: 100%; height: 40px; position: relative; border: 2px solid #ccc; border-radius: 1rem; overflow: hidden; margin: 1rem 0; }
            #batch-ai-progress span { position: absolute; height: 100%; width: 0; transition: width 0.2s ease-in-out; }
            .animated-gradient { background: repeating-linear-gradient(to right, #2271b1 0%, #5aa4df 50%, #2271b1 100%); width: 100%; background-size: 200% auto; background-position: 0 100%; animation: gradient 2s infinite linear; }
            @keyframes gradient { 100% { background-position: 100% 100%; } }
        </style>
        <script>
        (function($){
            const ajaxUrl = '<?php echo esc_js(admin_url('admin-ajax.php')); ?>';
            const nonce = '<?php echo esc_js(wp_create_nonce(self::NONCE)); ?>';
            const defaultConc = <?php echo intval($o['batch_concurrency']); ?>;
            let processing = false;

            // --- UI ---
            $('.nav-tab-wrapper a').on('click', function(e){
                e.preventDefault();
                const tabId = $(this).data('tab');
                $('.nav-tab').removeClass('nav-tab-active');
                $(this).addClass('nav-tab-active');
                $('.tab-content').removeClass('active-tab');
                $('#' + tabId).addClass('active-tab');
                if (history.pushState) {
                    history.pushState(null, null, '#' + tabId);
                } else {
                    window.location.hash = tabId;
                }
            });

            if (window.location.hash) {
                const hash = window.location.hash.substring(1);
                if ($('.nav-tab[data-tab="' + hash + '"]').length) {
                    $('.nav-tab[data-tab="' + hash + '"]').trigger('click');
                }
            }

            window.onbeforeunload = () => processing ? "Processing is in progress. Are you sure you want to leave?" : undefined;

            function post(action, payload){
                return $.post(ajaxUrl, { _ajax_nonce: nonce, action, ...payload });
            }

            // --- Dry Run Stats ---
            $('#ba-amd-dry-run-btn').on('click', function(e){
                e.preventDefault();
                const btn = $(this);
                btn.prop('disabled', true).find('.dashicons').addClass('dashicons-update-alt spin');
                $('#ba-amd-total-posts, #ba-amd-missing-posts, #ba-amd-coverage').text('...');
                post('ba_amd_dry_run_stats').done(function(j){
                    if (j && j.success) {
                        $('#ba-amd-total-posts').text(j.data.total.toLocaleString());
                        $('#ba-amd-missing-posts').text(j.data.missing.toLocaleString());
                        $('#ba-amd-coverage').text(j.data.coverage + '%');
                    } else {
                        alert('Error scanning site: ' + (j?.data?.message || 'Unknown error'));
                    }
                }).fail(() => alert('An error occurred during the site scan.'))
                .always(() => btn.prop('disabled', false).find('.dashicons').removeClass('dashicons-update-alt spin'));
            });

            // --- Count Missing (compat helper) ---
            $('#ba-amd-count').on('click', function(e){
                e.preventDefault();
                const res = $('#ba-amd-count-result').text('Counting...');
                post('ba_amd_count_missing').done(function(j){
                    if (j && j.success) {
                        res.text('Missing: ' + j.data.count);
                    } else {
                        res.text('Error: ' + (j?.data?.message || 'Unknown error'));
                    }
                }).fail(() => res.text('Request Error.'));
            });

            // --- Self-test ---
            $('#ba-amd-selftest').on('click', function(e){
                e.preventDefault();
                const selfRes = $('#ba-amd-selftest-result').text('Running...');
                post('ba_amd_selftest').done(function(j){
                    if (j && j.success) {
                        selfRes.text('✅ Success! Model ('+ j.data.model +') responded: "' + j.data.sample + '"');
                    } else {
                        selfRes.text('❌ Error: ' + (j?.data?.message || 'Unknown error'));
                    }
                }).fail(() => selfRes.text('❌ Request Error.'));
            });

            // --- Batch Run ---
            const batchBtn = $('#ba-amd-batch-run');
            const concInp  = $('#ba-amd-concurrency');
            const progressWrapper = $('#batch-ai-progress-wrapper');
            const progressBar = $('#batch-ai-progress span.animated-gradient');
            const progressText = $('#batch-ai-progress-wrapper .progress-text');

            batchBtn.on('click', function(e){
                e.preventDefault();
                if (processing || !confirm('This will process your entire site to fill in missing meta descriptions. Are you sure?')) return;
                processing = true;
                batchBtn.prop('disabled', true);
                progressWrapper.show();
                progressBar.css('width', '0%');
                progressText.text('0');
                post('ba_amd_disable_notifications').always(() => processPage(1));
            });

            async function processPage(page){
                const pageResponse = await post('ba_amd_get_all_ids_paginated', { page }).catch(() => null);
                if (!pageResponse || !pageResponse.success) {
                    alert('Could not fetch posts to process. ' + (pageResponse?.data?.message || 'Request error.'));
                    return resetProcessor();
                }
                const { items = [], maxPages = 0 } = pageResponse.data;
                if (maxPages === 0 || items.length === 0) return finishProcessing();

                const concurrency = Math.max(1, Math.min(10, parseInt(concInp.val() || defaultConc)));
                await runPool(items, concurrency, (item) => post('ba_amd_process_one', { post_id: item.id }), (done, total) => {
                    const overall = ((page - 1) + (done / total)) / maxPages * 100;
                    progressBar.css('width', overall + '%');
                    progressText.text(overall.toFixed(1));
                });
                page < maxPages ? processPage(page + 1) : finishProcessing();
            }

            function finishProcessing(){
                post('ba_amd_enable_notifications').always(() => {
                    progressBar.css('width', '100%');
                    progressText.text('100');
                    setTimeout(() => {
                        alert('Finished processing all meta descriptions!');
                        resetProcessor();
                    }, 500);
                });
            }

            function resetProcessor(){
                processing = false;
                batchBtn.prop('disabled', false);
                progressWrapper.hide();
            }

            function runPool(items, limit, worker, onProgress) {
                return new Promise((resolve) => {
                    if (!Array.isArray(items) || items.length === 0) return resolve();

                    let i = 0;
                    let active = 0;
                    let done = 0;

                    const next = () => {
                        if (done === items.length) return resolve();

                        while (active < limit && i < items.length) {
                            active++;
                            const item = items[i++];

                            Promise.resolve(worker(item))
                                .catch(() => null)
                                .then(() => {
                                    active--;
                                    done++;
                                    if (typeof onProgress === 'function') onProgress(done, items.length);
                                    next();
                                });
                        }
                    };

                    next();
                });
            }
        })(jQuery);
        </script>
        <?php
    }

    public function enqueue_admin_assets($hook) {
        if (!in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }

        $post_id = 0;
        if (!empty($_GET['post'])) {
            $post_id = intval($_GET['post']);
        } elseif (!empty($GLOBALS['post']) && $GLOBALS['post'] instanceof \WP_Post) {
            $post_id = intval($GLOBALS['post']->ID);
        }

        $o = $this->get_options();

        wp_register_script('ba-amd-admin', false);
        wp_enqueue_script('ba-amd-admin');

        wp_add_inline_script(
            'ba-amd-admin',
            'window.BA_AMD = ' . wp_json_encode([
                'ajax_url'    => admin_url('admin-ajax.php'),
                'nonce'       => wp_create_nonce(self::NONCE),
                'post_id'     => $post_id,
                'debug_mode'  => (int) $o['debug_mode'],
                'auto_enable' => (int) $o['auto_enable'],
                'post_types'  => array_values((array) $o['post_types']),
                'has_api_key' => !empty($o['api_key']) ? 1 : 0,
                'model'       => $o['model'],
            ]) . ';',
            'before'
        );

        $inline = <<<'JS'
(function(){
    const cfg = window.BA_AMD || {};

    function log(){
        if(!cfg.debug_mode) return;
        var args=[].slice.call(arguments);
        if(console && console.log){
            console.log.apply(console, ['%c[BA-AMD]','color:#673ab7;font-weight:bold;'].concat(args));
        }
    }

    function ajax(action, payload){
        return fetch(cfg.ajax_url, {
            method:'POST',
            headers:{'Content-Type':'application/x-www-form-urlencoded'},
            body:new URLSearchParams(Object.assign({_ajax_nonce:cfg.nonce,action:action},payload||{}))
        }).then(r=>r.json());
    }

    function fetchMeta(phase){
        if(!cfg.post_id) return;
        ajax('ba_amd_get_meta',{post_id:cfg.post_id}).then(j=>{
            if(j&&j.success){
                log('Yoast meta ('+phase+') len:', j.data.meta_len, 'generated_by:', j.data.generated_by);
            } else {
                log('Meta fetch error ('+phase+')', j);
            }
        });
    }

    function probeYoastUI(){
        try{
            const inp=document.querySelector('input#yoast_wpseo_metadesc');
            const yedit=document.querySelector('#yoast-google-preview-description-metabox');
            if (inp)  log('Yoast hidden input length:', (inp.value||'').length);
            if (yedit) log('Yoast preview editable length:', (yedit.textContent||'').length);
        }catch(e){
            log('Yoast UI probe exception', e);
        }
    }

    window.BA_AMD_FORCE_GENERATE = function(){ return ajax('ba_amd_force_generate',{post_id:cfg.post_id}).then(console.log); }
    window.BA_AMD_STATUS = function(){ return ajax('ba_amd_debug_status',{post_id:cfg.post_id}).then(console.log); }
    window.BA_AMD_GETMETA = function(){ return ajax('ba_amd_get_meta',{post_id:cfg.post_id}).then(console.log); }

    const isGutenberg = (typeof wp !== 'undefined' && wp.data && wp.data.select && wp.data.select('core/editor'));
    if (isGutenberg) {
        log('Detected Gutenberg editor');
        const sel = wp.data.select('core/editor');
        let lastSaving=false, lastSuccess=false;
        setTimeout(()=>{ probeYoastUI(); }, 1200);
        wp.data.subscribe(()=>{
            try{
                const isSaving = sel.isSavingPost ? sel.isSavingPost() : false;
                const didSuccess = sel.didPostSaveRequestSucceed ? sel.didPostSaveRequestSucceed() : false;
                if (didSuccess && !lastSuccess) {
                    log('Save/Publish succeeded');
                    setTimeout(()=>{ fetchMeta('post-publish-1s'); }, 1000);
                    setTimeout(()=>{ fetchMeta('post-publish-12s'); }, 12000);
                }
                lastSaving = isSaving; lastSuccess = didSuccess;
            }catch(e){
                log('Subscribe loop error:', e);
            }
        });
    } else {
        log('Detected Classic editor');
        setTimeout(()=>{ probeYoastUI(); }, 1200);
        const btn=document.getElementById('publish');
        if(btn){
            btn.addEventListener('click', function(){
                setTimeout(()=>{ fetchMeta('after-click-1s'); }, 1000);
                setTimeout(()=>{ fetchMeta('after-click-12s'); }, 12000);
            });
        }
    }
    log('Console debug loaded', cfg);
})();
JS;
        wp_add_inline_script('ba-amd-admin', $inline, 'after');
    }

    public function maybe_admin_notice() {
        if (!current_user_can('manage_options')) return;
        $screen = get_current_screen();
        if (!$screen || $screen->id !== 'tools_page_ba-amd-tools') return;

        $o = $this->get_options();
        if (empty($o['api_key'])) {
            echo '<div class="notice notice-warning is-dismissible"><p><strong>Auto Meta Descriptions:</strong> Please <a href="#settings">add your OpenAI API key</a> to start generating descriptions.</p></div>';
        }
    }

    // ---------------------------------------------------------------------
    // Hooks: generation paths
    // ---------------------------------------------------------------------

    public function maybe_generate_on_save($post_id, $post, $update) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!is_a($post, 'WP_Post')) return;

        $o = $this->get_options();
        if (!$o['auto_enable']) return;
        if (!in_array($post->post_type, (array) $o['post_types'], true)) return;

        $status = get_post_status($post_id);
        $this->debug_log('maybe_generate_on_save', ['post_id' => $post_id, 'status' => $status]);

        if ($status !== 'publish') {
            $this->schedule_generation($post_id, 15, 'save_non_publish');
            return;
        }
        $this->generate_if_empty($post_id, 'save_post');
    }

    public function maybe_generate_on_publish($new_status, $old_status, $post) {
        if (!is_a($post, 'WP_Post')) return;
        if ($new_status !== 'publish') return;

        $o = $this->get_options();
        if (!$o['auto_enable']) return;
        if (!in_array($post->post_type, (array) $o['post_types'], true)) return;

        $this->debug_log('maybe_generate_on_publish', ['post_id' => $post->ID, 'from' => $old_status, 'to' => $new_status]);
        $this->generate_if_empty($post->ID, 'transition_post_status');
    }

    public function maybe_generate_on_publish_simple($post_id, $post) {
        if (!is_a($post, 'WP_Post')) return;
        $o = $this->get_options();
        if (!$o['auto_enable']) return;
        if (!in_array($post->post_type, (array) $o['post_types'], true)) return;

        $this->debug_log('maybe_generate_on_publish_simple', ['post_id' => $post_id]);
        $this->generate_if_empty($post_id, current_filter());
    }

    public function maybe_generate_after_yoast($post_id) {
        $post = get_post($post_id);
        if (!$post) return;
        $o = $this->get_options();
        if (!$o['auto_enable']) return;
        if (!in_array($post->post_type, (array) $o['post_types'], true)) return;

        $status = get_post_status($post_id);
        $this->debug_log('maybe_generate_after_yoast', ['post_id' => $post_id, 'status' => $status]);

        if ($status !== 'publish') {
            $this->schedule_generation($post_id, 15, 'yoast_non_publish');
            return;
        }
        $this->generate_if_empty($post_id, 'wpseo_saved_postdata');
    }

    public function maybe_generate_after_insert($post_id, $post, $update, $post_before) {
        if (!is_a($post, 'WP_Post')) return;
        $o = $this->get_options();
        if (!$o['auto_enable']) return;
        if (!in_array($post->post_type, (array) $o['post_types'], true)) return;

        $status = get_post_status($post_id);
        $this->debug_log('maybe_generate_after_insert', ['post_id' => $post_id, 'status' => $status]);

        if ($status === 'publish') {
            $this->generate_if_empty($post_id, 'wp_after_insert_post');
        }
    }

    public function maybe_generate_after_rest($post, $request, $creating) {
        if (!is_a($post, 'WP_Post')) return;
        if (!$creating) return;
        $o = $this->get_options();
        if (!$o['auto_enable']) return;
        if (!in_array($post->post_type, (array) $o['post_types'], true)) return;

        $status = get_post_status($post->ID);
        $this->debug_log('maybe_generate_after_rest', ['post_id' => $post->ID, 'status' => $status]);

        if ($status === 'publish') {
            $this->generate_if_empty($post->ID, 'rest_after_insert_post');
        }
    }

    private function generate_if_empty($post_id, $source) {
        // 1. Try to acquire the lock immediately.
        if (!$this->lock($post_id)) {
            $this->debug_log('locked_skip', ['post_id' => $post_id, 'source' => $source]);
            $this->schedule_generation($post_id, 15, 'locked');
            return false;
        }

        // 2. Now that we have an exclusive lock, check if meta exists.
        $existing = get_post_meta($post_id, self::YOAST_META_KEY, true);
        if (is_string($existing) && trim($existing) !== '') {
            $this->debug_log('skip_non_destructive', ['post_id' => $post_id, 'source' => $source, 'after_lock' => 1]);
            $this->unlock($post_id); // Release the lock before exiting.
            return false;
        }

        // --- The rest of the function remains the same ---
        $this->debug_log('generate_start', ['post_id' => $post_id, 'source' => $source]);
        $text_or_err = $this->generate_for_post($post_id);

        if (!is_wp_error($text_or_err)) {
            $this->write_meta($post_id, $text_or_err, $source);
            $this->reset_retry_count($post_id);
            $this->debug_log('generate_success', ['post_id' => $post_id, 'len' => $this->slen($text_or_err)]);
            $this->schedule_verify($post_id, 25);
        } else {
            $this->set_last_error($post_id, $text_or_err->get_error_message());
            $retry = $this->increment_retry_count($post_id);
            $delay = ($retry <= self::RETRY_CAP) ? max(30, 30 * $retry) : 6 * HOUR_IN_SECONDS;
            $why   = ($retry <= self::RETRY_CAP) ? ('error_retry_' . $retry) : 'error_backoff';
            $this->debug_log('generate_error', ['post_id'=>$post_id,'error'=>$text_or_err->get_error_message(),'retry'=>$retry,'delay'=>$delay,'why'=>$why]);
            if ($retry <= self::RETRY_CAP) {
                $this->schedule_generation($post_id, $delay, $why);
            }
        }

        $this->unlock($post_id); // Release the lock at the end.
        return !is_wp_error($text_or_err);
    }

    public function cron_generate_handler($post_id) {
        $post_id = intval($post_id);
        $post    = get_post($post_id);
        if (!$post) return;

        $o = $this->get_options();
        if (!$o['auto_enable'] || !in_array($post->post_type, (array) $o['post_types'], true) || get_post_status($post_id) !== 'publish') {
            return;
        }

        $existing = get_post_meta($post_id, self::YOAST_META_KEY, true);
        if (is_string($existing) && trim($existing) !== '') return;

        $this->debug_log('cron_generate_handler', ['post_id' => $post_id]);
        $text_or_err = $this->generate_for_post($post_id);

        if (!is_wp_error($text_or_err)) {
            $this->write_meta($post_id, $text_or_err, 'cron_fallback');
            $this->reset_retry_count($post_id);
            $this->schedule_verify($post_id, 20);
        } else {
            $this->set_last_error($post_id, $text_or_err->get_error_message());
            $this->debug_log('cron_generate_error', ['post_id' => $post_id, 'error' => $text_or_err->get_error_message()]);
        }
    }

    public function cron_verify_handler($post_id) {
        $post_id = intval($post_id);
        $post    = get_post($post_id);
        if (!$post || get_post_status($post_id) !== 'publish') return;

        $meta = get_post_meta($post_id, self::YOAST_META_KEY, true);
        $this->debug_log('cron_verify', ['post_id' => $post_id, 'present' => (int) !!trim((string) $meta)]);

        if (!is_string($meta) || trim($meta) === '') {
            $this->debug_log('cron_verify_missing_regenerate', ['post_id' => $post_id]);
            $text_or_err = $this->generate_for_post($post_id);

            if (!is_wp_error($text_or_err)) {
                $this->write_meta($post_id, $text_or_err, 'cron_verify');
                $this->reset_retry_count($post_id);
            } else {
                $this->set_last_error($post_id, $text_or_err->get_error_message());
                $this->debug_log('cron_verify_error', ['post_id' => $post_id, 'error' => $text_or_err->get_error_message()]);
            }
        }
    }

    public function cron_nudge_handler($post_id) {
        $post_id = intval($post_id);
        $this->debug_log('cron_nudge', ['post_id' => $post_id]);
        $this->yoast_reindex_nudge_light($post_id); // non-blocking, intentionally minimal
    }

    private function schedule_generation($post_id, $seconds, $why) {
        if (!wp_next_scheduled(self::CRON_GEN_HOOK, [$post_id])) {
            $this->debug_log('schedule_generation', ['post_id' => $post_id, 'in' => $seconds, 'why' => $why]);
            wp_schedule_single_event(time() + max(5, intval($seconds)), self::CRON_GEN_HOOK, [$post_id]);
        }
    }

    private function schedule_verify($post_id, $seconds) {
        if (!wp_next_scheduled(self::CRON_VERIFY_HOOK, [$post_id])) {
            $this->debug_log('schedule_verify', ['post_id' => $post_id, 'in' => $seconds]);
            wp_schedule_single_event(time() + max(10, intval($seconds)), self::CRON_VERIFY_HOOK, [$post_id]);
        }
    }

    // Guards

    public function guard_yoast_overwrite($check, $object_id, $meta_key, $meta_value, $prev_value) {
        if ($meta_key !== self::YOAST_META_KEY) return $check;

        $incoming_empty = (is_string($meta_value) && trim($meta_value) === '') || (!is_string($meta_value) && empty($meta_value));
        if (!$incoming_empty) return $check;

        $existing = get_post_meta($object_id, self::YOAST_META_KEY, true);
        if (is_string($existing) && trim($existing) !== '') {
            $this->debug_log('guard_overwrite_block', ['post_id' => $object_id]);
            return false; // prevent empty overwrite
        }
        return $check;
    }

    public function guard_yoast_delete($check, $object_id, $meta_key, $meta_value, $delete_all) {
        if ($meta_key !== self::YOAST_META_KEY) return $check;

        // Allow explicit overrides via filter or admins
        $allow = apply_filters('ba_amd_allow_delete_meta', false, $object_id);
        if ($allow || current_user_can('manage_options')) {
            return $check;
        }

        $existing = get_post_meta($object_id, self::YOAST_META_KEY, true);
        if (is_string($existing) && trim($existing) !== '') {
            $this->debug_log('guard_delete_block', ['post_id' => $object_id]);
            return false; // prevent deletion of a non-empty value we just wrote
        }
        return $check;
    }

    // Centralized write + verify with Yoast nudge (never pings, never bumps dates)
    private function write_meta($post_id, $desc, $source, $return_metrics = false) {
        $o = $this->get_options();

        $t_meta0 = microtime(true);
        update_post_meta($post_id, self::YOAST_META_KEY, $desc);
        $after = get_post_meta($post_id, self::YOAST_META_KEY, true);
        $ok    = (is_string($after) && trim($after) !== '');
        $meta_ms = intval((microtime(true) - $t_meta0) * 1000);

        update_post_meta(
            $post_id,
            '_ba_amd_generated',
            [
                'time'   => current_time('mysql'),
                'model'  => $o['model'],
                'source' => $source,
                'len'    => $this->slen($desc),
            ]
        );

        $nudge_mode = $o['reindex_mode'];
        $nudge_scheduled = false;
        $nudge_ms = 0;

        if ($ok) {
            if ($nudge_mode === 'immediate') {
                $t_nudge0 = microtime(true);
                $this->yoast_reindex_nudge_light($post_id); // safe, no pings, no modified-date bump
                $nudge_ms = intval((microtime(true) - $t_nudge0) * 1000);
            } elseif ($nudge_mode === 'schedule') {
                if (!wp_next_scheduled(self::CRON_NUDGE_HOOK, [$post_id])) {
                    wp_schedule_single_event(time() + 30, self::CRON_NUDGE_HOOK, [$post_id]);
                    $nudge_scheduled = true;
                }
            }
        }

        $this->debug_log('write_meta', [
            'post_id' => $post_id, 'ok' => $ok, 'source' => $source,
            'meta_ms' => $meta_ms, 'nudge_mode' => $nudge_mode,
            'nudge_scheduled' => (int) $nudge_scheduled, 'nudge_ms' => $nudge_ms
        ]);

        if ($return_metrics) {
            return [
                'ok'              => $ok,
                'meta_ms'         => $meta_ms,
                'nudge_mode'      => $nudge_mode,
                'nudge_scheduled' => $nudge_scheduled,
                'nudge_ms'        => $nudge_ms,
            ];
        }
    }

    private function yoast_reindex_nudge_light($post_id) {
        // NO pings, NO modified-date changes. Intentionally minimal.
        // Yoast will refresh indexables via its own cron / next view.
        return;
    }

    // ---------------------------------------------------------------------
    // AJAX & Core Logic
    // ---------------------------------------------------------------------

    // Dry run scan for dashboard
    public function ajax_dry_run_stats() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);

        $o = $this->get_options();
        $post_types = (array) $o['post_types'];

        if (empty($post_types)) {
             wp_send_json_success(['total' => 0, 'missing' => 0, 'coverage' => 0]);
             return;
        }

        $total_query = new \WP_Query([
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ]);
        $total_posts = (int) $total_query->found_posts;

        $missing_query = new \WP_Query([
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => [
                'relation' => 'OR',
                ['key' => self::YOAST_META_KEY, 'compare' => 'NOT EXISTS'],
                ['key' => self::YOAST_META_KEY, 'value' => '', 'compare' => '='],
            ],
        ]);
        $missing_posts = (int) $missing_query->found_posts;

        $coverage = ($total_posts > 0) ? round((($total_posts - $missing_posts) / $total_posts) * 100, 1) : 0;
        wp_send_json_success(['total' => $total_posts, 'missing' => $missing_posts, 'coverage' => $coverage]);
    }

    // Count missing (compat)
    public function ajax_count_missing() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);

        wp_send_json_success(['count' => intval($this->count_missing())]);
    }

    // Legacy synchronous batch endpoint (kept for compatibility/testing)
    public function ajax_process_batch() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);

        $o   = $this->get_options();
        $ids = $this->get_missing_ids($o['batch_size']);

        $ok = 0; $failed = 0; $sk_locked = 0; $sk_existing = 0;
        $items = [];
        $batch_start = microtime(true);

        foreach ($ids as $pid) {
            $item_start = microtime(true);
            $title = get_the_title($pid);

            if (!$this->lock($pid)) {
                $sk_locked++;
                $items[] = [
                    'id'        => $pid,
                    'title'     => $title,
                    'status'    => 'locked',
                    'time_ms'   => intval((microtime(true) - $item_start) * 1000),
                    'api_ms'    => 0,
                    'meta_ms'   => 0,
                    'server_ms' => intval((microtime(true) - $item_start) * 1000),
                ];
                continue;
            }

            $existing = get_post_meta($pid, self::YOAST_META_KEY, true);
            if (is_string($existing) && trim($existing) !== '') {
                $sk_existing++;
                $items[] = [
                    'id'        => $pid,
                    'title'     => $title,
                    'status'    => 'skipped_existing',
                    'time_ms'   => intval((microtime(true) - $item_start) * 1000),
                    'api_ms'    => 0,
                    'meta_ms'   => 0,
                    'server_ms' => intval((microtime(true) - $item_start) * 1000),
                ];
                $this->unlock($pid);
                continue;
            }

            $req_start = microtime(true);
            $gm = $this->generate_for_post_metrics($pid);

            if (is_wp_error($gm)) {
                $failed++;
                $err_msg  = $gm->get_error_message();
                $err_code = $gm->get_error_code() ?: 'api_error';
                $this->set_last_error($pid, $err_msg);
                $this->debug_log('batch_error', ['post_id' => $pid, 'error' => $err_msg, 'code' => $err_code]);

                $items[] = [
                    'id'         => $pid,
                    'title'      => $title,
                    'status'     => 'failed',
                    'error'      => $err_msg,
                    'error_code' => $err_code,
                    'time_ms'    => intval((microtime(true) - $item_start) * 1000),
                    'api_ms'     => isset($gm['api_ms']) ? intval($gm['api_ms']) : 0,
                    'meta_ms'    => 0,
                    'server_ms'  => intval((microtime(true) - $req_start) * 1000),
                ];
            } else {
                $metrics = $this->write_meta($pid, $gm['text'], 'batch_tool', true);
                $ok++;
                $items[] = [
                    'id'               => $pid,
                    'title'            => $title,
                    'status'           => 'ok',
                    'len'              => $this->slen($gm['text']),
                    'preview'          => $this->soft_trim($gm['text'], 120),
                    'time_ms'          => intval((microtime(true) - $item_start) * 1000),
                    'api_ms'           => intval($gm['api_ms']),
                    'meta_ms'          => intval($metrics['meta_ms']),
                    'server_ms'        => intval((microtime(true) - $req_start) * 1000),
                    'nudge_mode'       => $metrics['nudge_mode'],
                    'nudge_scheduled'  => (bool)$metrics['nudge_scheduled'],
                ];
            }

            $this->unlock($pid);
        }

        $elapsed_ms = intval((microtime(true) - $batch_start) * 1000);
        $remaining  = $this->count_missing();

        wp_send_json_success([
            'processed'        => count($ids),
            'ok'               => $ok,
            'failed'           => $failed,
            'skipped_locked'   => $sk_locked,
            'skipped_existing' => $sk_existing,
            'items'            => $items,
            'time_ms'          => $elapsed_ms,
            'remaining'        => $remaining,
        ]);
    }

    // Async step 1: fetch IDs + titles (legacy path)
    public function ajax_get_batch_ids() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);

        $o = $this->get_options();
        $remaining_before = $this->count_missing();
        $ids = $this->get_missing_ids($o['batch_size']);

        $items = [];
        foreach ($ids as $pid) {
            $items[] = [
                'id'    => $pid,
                'title' => get_the_title($pid),
            ];
        }

        wp_send_json_success([
            'batch_size'          => intval($o['batch_size']),
            'items'               => $items,
            'remaining_before'    => intval($remaining_before),
            'remaining_est_after' => max(0, intval($remaining_before) - count($items)),
        ]);
    }

    // Async per-post
    public function ajax_process_one() {
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);

        $req_start = microtime(true);

        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if (!$post_id || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        $post  = get_post($post_id);
        $title = $post ? get_the_title($post) : '';
        $item_start = microtime(true);

        if (!$this->lock($post_id)) {
            wp_send_json_success([
                'id'        => $post_id,
                'title'     => $title,
                'status'    => 'locked',
                'time_ms'   => intval((microtime(true) - $item_start) * 1000),
                'api_ms'    => 0,
                'meta_ms'   => 0,
                'server_ms' => intval((microtime(true) - $req_start) * 1000),
            ]);
        }

        $existing = get_post_meta($post_id, self::YOAST_META_KEY, true);
        if (is_string($existing) && trim($existing) !== '') {
            $this->unlock($post_id);
            wp_send_json_success([
                'id'        => $post_id,
                'title'     => $title,
                'status'    => 'skipped_existing',
                'time_ms'   => intval((microtime(true) - $item_start) * 1000),
                'api_ms'    => 0,
                'meta_ms'   => 0,
                'server_ms' => intval((microtime(true) - $req_start) * 1000),
            ]);
        }

        // Only generate for published posts
        if (get_post_status($post_id) !== 'publish') {
            $this->unlock($post_id);
            wp_send_json_success([
                'id'        => $post_id,
                'title'     => $title,
                'status'    => 'skipped_not_publish',
                'time_ms'   => intval((microtime(true) - $item_start) * 1000),
                'api_ms'    => 0,
                'meta_ms'   => 0,
                'server_ms' => intval((microtime(true) - $req_start) * 1000),
            ]);
        }

        $gm = $this->generate_for_post_metrics($post_id);

        if (is_wp_error($gm)) {
            $err_msg  = $gm->get_error_message();
            $err_code = $gm->get_error_code() ?: 'api_error';
            $this->set_last_error($post_id, $err_msg);
            $this->debug_log('batch_one_error', ['post_id' => $post_id, 'error' => $err_msg, 'code' => $err_code]);
            $this->unlock($post_id);

            wp_send_json_success([
                'id'         => $post_id,
                'title'      => $title,
                'status'     => 'failed',
                'error'      => $err_msg,
                'error_code' => $err_code,
                'time_ms'    => intval((microtime(true) - $item_start) * 1000),
                'api_ms'     => isset($gm['api_ms']) ? intval($gm['api_ms']) : 0,
                'meta_ms'    => 0,
                'server_ms'  => intval((microtime(true) - $req_start) * 1000),
            ]);
        }

        $metrics = $this->write_meta($post_id, $gm['text'], 'batch_async', true);
        $this->schedule_verify($post_id, 20);
        $this->unlock($post_id);
        $this->reset_retry_count($post_id);

        wp_send_json_success([
            'id'               => $post_id,
            'title'            => $title,
            'status'           => 'ok',
            'len'              => $this->slen($gm['text']),
            'preview'          => $this->soft_trim($gm['text'], 120),
            'time_ms'          => intval((microtime(true) - $item_start) * 1000),
            'api_ms'           => intval($gm['api_ms']),
            'meta_ms'          => intval($metrics['meta_ms']),
            'server_ms'        => intval((microtime(true) - $req_start) * 1000),
            'nudge_mode'       => $metrics['nudge_mode'],
            'nudge_scheduled'  => (bool)$metrics['nudge_scheduled'],
        ]);
    }

    public function ajax_debug_status() {
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);

        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if ($post_id && !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        $o          = $this->get_options();
        $exists_yoast = defined('WPSEO_VERSION') || class_exists('WPSEO_Frontend') || class_exists('Yoast\\WP\\SEO\\Main');

        $post         = $post_id ? get_post($post_id) : null;
        $post_type    = $post ? $post->post_type : null;
        $post_status  = $post ? $post->post_status : null;
        $allowed_type = $post_type ? in_array($post_type, (array) $o['post_types'], true) : null;

        $meta     = $post ? get_post_meta($post_id, self::YOAST_META_KEY, true) : '';
        $meta_len = is_string($meta) ? $this->slen(trim($meta)) : 0;

        $will_trigger = false;
        $reason       = '';

        if (!$o['auto_enable']) {
            $reason = 'auto_enable is off';
        } elseif (!$post) {
            $reason = 'no post or no post_id yet';
        } elseif (!$allowed_type) {
            $reason = 'post_type not selected in settings';
        } elseif (!empty(trim((string) $meta))) {
            $reason = 'yoast meta already present';
        } else {
            $will_trigger = true;
            $reason       = 'will run if final status is publish';
        }

        $title       = $post ? get_the_title($post) : '';
        $content_len = $post ? $this->slen(wp_strip_all_tags($post->post_content, true)) : 0;
        $lock        = $post ? $this->is_locked($post_id) : null;
        $last_error  = $post ? $this->get_last_error($post_id) : null;
        $masked_key  = $o['api_key'] ? ('••••' . substr($o['api_key'], -4)) : '';

        wp_send_json_success([
            'plugin_active'   => true,
            'yoast_detected'  => (bool) $exists_yoast,
            'auto_enable'     => (int) $o['auto_enable'],
            'api_key_present' => !empty($o['api_key']),
            'api_key_masked'  => $masked_key,
            'model'           => $o['model'],
            'post_id'         => $post_id,
            'post_type'       => $post_type,
            'post_status'     => $post_status,
            'allowed_type'    => $allowed_type,
            'yoast_meta_len'  => $meta_len,
            'will_trigger'    => $will_trigger,
            'reason'          => $reason,
            'lock_present'    => $lock,
            'title_len'       => $this->slen($title),
            'content_len'     => $content_len,
            'last_error'      => $last_error,
            'settings'        => [
                'batch_size'        => (int) $o['batch_size'],
                'batch_concurrency' => (int) $o['batch_concurrency'],
                'context_chars'     => (int) $o['context_chars'],
                'timeout'           => (int) $o['timeout'],
                'reindex_mode'      => $o['reindex_mode'],
                'http_transport'    => $o['http_transport'],
                'post_types'        => array_values((array) $o['post_types']),
                'debug_mode'        => (int) $o['debug_mode'],
            ],
        ]);
    }

    public function ajax_get_meta() {
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);

        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if (!$post_id || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        $meta      = get_post_meta($post_id, self::YOAST_META_KEY, true);
        $generated = get_post_meta($post_id, '_ba_amd_generated', true);

        wp_send_json_success([
            'post_id'      => $post_id,
            'meta'         => (string) $meta,
            'meta_len'     => $this->slen((string) $meta),
            'generated_by' => $generated,
        ]);
    }

    public function ajax_force_generate() {
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);

        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if (!$post_id || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }

        // Restrict to published posts to keep behavior consistent
        if (get_post_status($post_id) !== 'publish') {
            wp_send_json_error(['message' => 'Post must be published'], 400);
        }

        if (!$this->lock($post_id)) {
            wp_send_json_error(['message' => 'Locked, try again shortly'], 429);
        }

        $existing = get_post_meta($post_id, self::YOAST_META_KEY, true);
        if (is_string($existing) && trim($existing) !== '') {
            $this->unlock($post_id);
            wp_send_json_error(['message' => 'Yoast meta already present (non-destructive)'], 409);
        }

        $gm = $this->generate_for_post_metrics($post_id);
        if (is_wp_error($gm)) {
            $this->set_last_error($post_id, $gm->get_error_message());
            $this->unlock($post_id);
            wp_send_json_error(['message' => $gm->get_error_message(), 'code' => $gm->get_error_code()], 500);
        }

        $metrics = $this->write_meta($post_id, $gm['text'], 'force_ajax', true);
        $this->unlock($post_id);
        $this->reset_retry_count($post_id);
        $this->schedule_verify($post_id, 20);

        wp_send_json_success([
            'message'         => 'Generated',
            'meta'            => $gm['text'],
            'len'             => $this->slen($gm['text']),
            'api_ms'          => intval($gm['api_ms']),
            'meta_ms'         => intval($metrics['meta_ms']),
            'nudge_mode'      => $metrics['nudge_mode'],
            'nudge_scheduled' => (bool)$metrics['nudge_scheduled'],
        ]);
    }

    public function ajax_selftest() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);

        $o = $this->get_options();
        if (empty($o['api_key'])) {
            wp_send_json_error(['message' => 'Missing API key in settings'], 400);
        }

        $messages = [
            ['role' => 'system', 'content' => 'Reply with a 6-8 word sentence cheering for SEO.'],
            ['role' => 'user',   'content' => 'Give me a tiny cheer!'],
        ];

        $resp = $this->openai_chat($messages, $o);
        if (is_wp_error($resp)) {
            wp_send_json_error(['message' => $resp->get_error_message(), 'code' => $resp->get_error_code()], 500);
        }

        $sample = $this->soft_trim($this->clean_output($resp), 80);
        if (!$sample) {
            wp_send_json_error(['message' => 'No content returned from API'], 500);
        }

        wp_send_json_success(['model' => $o['model'], 'sample' => $sample]);
    }

    // Paginated fetch: all published posts (full-site paging)
    public function ajax_get_all_ids_paginated() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);
        $o = $this->get_options();
        $page = isset($_POST['page']) ? max(1, intval($_POST['page'])) : 1;
        $q = new \WP_Query([
            'post_type'      => (array) $o['post_types'],
            'post_status'    => 'publish',
            'posts_per_page' => max(1, intval($o['batch_size'])),
            'paged'          => $page,
            'fields'         => 'ids',
            'orderby'        => 'date',
            'order'          => 'DESC',
        ]);
        $items = [];
        foreach ($q->posts as $pid) {
            $items[] = ['id' => $pid, 'title' => get_the_title($pid)];
        }
        wp_send_json_success(['items' => $items, 'maxPages' => intval($q->max_num_pages), 'totalFound' => intval($q->found_posts)]);
    }

    // Paginated fetch: only posts missing Yoast meta (restored)
    public function ajax_get_missing_ids_paginated() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer(self::NONCE);

        $o = $this->get_options();
        $page = isset($_POST['page']) ? intval($_POST['page']) : 1;

        $q = new \WP_Query([
            'post_type'      => (array) $o['post_types'],
            'post_status'    => 'publish',
            'posts_per_page' => max(1, intval($o['batch_size'])),
            'paged'          => $page,
            'fields'         => 'ids',
            'orderby'        => 'date',
            'order'          => 'DESC',
            'meta_query'     => [
                'relation' => 'OR',
                ['key' => self::YOAST_META_KEY, 'compare' => 'NOT EXISTS'],
                ['key' => self::YOAST_META_KEY, 'value' => '', 'compare' => '='],
            ],
        ]);

        $items = [];
        foreach ($q->posts as $pid) {
            $items[] = [
                'id'    => $pid,
                'title' => get_the_title($pid),
            ];
        }

        wp_send_json_success([
            'items'      => $items,
            'maxPages'   => intval($q->max_num_pages),
            'totalFound' => intval($q->found_posts)
        ]);
    }

    // Strong suppression: used for the entire batch window
    private function maybe_apply_suppression_filters() {
        if (get_option(self::OPT_SUPPRESS_NOTIFS, 0)) {
            $this->install_suppression_filters();
        }
    }

    private function install_suppression_filters() {
        // Block emails
        add_filter('pre_wp_mail', [$this, 'suppress_pre_wp_mail'], PHP_INT_MAX);

        // Block pingbacks/trackbacks
        add_filter('pre_ping', [$this, 'suppress_pre_ping'], PHP_INT_MAX, 1);
        add_filter('pingback_url', '__return_empty_string', PHP_INT_MAX);
        add_filter('xmlrpc_enabled', '__return_false', PHP_INT_MAX);

        // Remove "update services" pings
        add_filter('pre_option_ping_sites', '__return_empty_string', PHP_INT_MAX);

        // Block common external ping endpoints while suppression active (OpenAI exempt)
        add_filter('pre_http_request', [$this, 'block_suppressed_http_requests'], PHP_INT_MAX, 3);
    }

    private function remove_suppression_filters() {
        remove_filter('pre_wp_mail', [$this, 'suppress_pre_wp_mail'], PHP_INT_MAX);
        remove_filter('pre_ping', [$this, 'suppress_pre_ping'], PHP_INT_MAX, 1);
        remove_filter('pingback_url', '__return_empty_string', PHP_INT_MAX);
        remove_filter('xmlrpc_enabled', '__return_false', PHP_INT_MAX);
        remove_filter('pre_option_ping_sites', '__return_empty_string', PHP_INT_MAX);
        remove_filter('pre_http_request', [$this, 'block_suppressed_http_requests'], PHP_INT_MAX, 3);
    }

    public function suppress_pre_wp_mail($null) {
        return get_option(self::OPT_SUPPRESS_NOTIFS, 0)
            ? new \WP_Error('ba_amd_suppressed', 'Email sending suppressed by BA Auto Meta Descriptions.')
            : $null;
    }

    public function suppress_pre_ping(&$links) { $links = []; }

    public function block_suppressed_http_requests($pre, $args, $url) {
        if (!get_option(self::OPT_SUPPRESS_NOTIFS, 0)) return $pre;

        // Do NOT block our OpenAI calls
        $host = parse_url($url, PHP_URL_HOST);
        $path = parse_url($url, PHP_URL_PATH);
        if ($host && stripos($host, 'api.openai.com') !== false) return $pre;

        // Common update/ping endpoints and patterns
        $block_hosts = [
            'rpc.pingomatic.com',
            'pingomatic.com',
            'webmention.io',
            'blogsearch.google.com',
            'bing.com',
            'webmaster.yandex',
            'twingly.com',
        ];
        $block_path_patterns = [
            '/xmlrpc.php',
            '/trackback',
            'pingback',
            'webmention',
            '/ping',
            '/notify',
        ];

        foreach ($block_hosts as $bh) {
            if ($host && stripos($host, $bh) !== false) {
                return new \WP_Error('ba_amd_blocked_ping', 'Outbound ping/update service blocked during batch: ' . $url);
            }
        }
        foreach ($block_path_patterns as $p) {
            if ($path && stripos($path, $p) !== false) {
                return new \WP_Error('ba_amd_blocked_ping', 'Outbound ping/update service blocked during batch: ' . $url);
            }
        }
        return $pre;
    }

    public function ajax_disable_notifications() {
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Unauthorized'], 403);
        check_ajax_referer(self::NONCE);

        update_option(self::OPT_SUPPRESS_NOTIFS, 1, false);

        // Preserve and close pingbacks
        $orig_pingback = get_option(self::OPT_ORIG_PING_OPT, null);
        if ($orig_pingback === null) {
            update_option(self::OPT_ORIG_PING_OPT, get_option('default_pingback_flag', 1), false);
        }
        update_option('default_pingback_flag', 0, false); // 0 = closed

        // Preserve and clear update services
        $orig_sites = get_option(self::OPT_ORIG_PING_SITES, null);
        if ($orig_sites === null) {
            update_option(self::OPT_ORIG_PING_SITES, get_option('ping_sites', ''), false);
        }
        update_option('ping_sites', '', false);

        $this->install_suppression_filters();
        wp_send_json_success(['message' => 'Notifications disabled']);
    }

    public function ajax_enable_notifications() {
        if (!current_user_can('manage_options')) wp_send_json_error(['message' => 'Unauthorized'], 403);
        check_ajax_referer(self::NONCE);

        update_option(self::OPT_SUPPRESS_NOTIFS, 0, false);
        $this->remove_suppression_filters();

        // Restore pingbacks setting if we captured it
        $orig = get_option(self::OPT_ORIG_PING_OPT, null);
        if ($orig !== null) {
            update_option('default_pingback_flag', $orig, false);
            delete_option(self::OPT_ORIG_PING_OPT);
        }

        // Restore update services list if we captured it
        $orig_sites = get_option(self::OPT_ORIG_PING_SITES, null);
        if ($orig_sites !== null) {
            update_option('ping_sites', $orig_sites, false);
            delete_option(self::OPT_ORIG_PING_SITES);
        }

        wp_send_json_success(['message' => 'Notifications enabled']);
    }

    // ---------------------------------------------------------------------
    // Queries
    // ---------------------------------------------------------------------

    private function count_missing() {
        $o = $this->get_options();

        $q = new \WP_Query([
            'post_type'      => (array) $o['post_types'],
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => [
                'relation' => 'OR',
                ['key' => self::YOAST_META_KEY, 'compare' => 'NOT EXISTS'],
                ['key' => self::YOAST_META_KEY, 'value' => '', 'compare' => '='],
            ],
        ]);

        return intval($q->found_posts);
    }

    private function get_missing_ids($limit = 10) {
        $o = $this->get_options();

        $q = new \WP_Query([
            'post_type'      => (array) $o['post_types'],
            'post_status'    => 'publish',
            'posts_per_page' => max(1, intval($limit)),
            'fields'         => 'ids',
            'orderby'        => 'date',
            'order'          => 'DESC',
            'no_found_rows'  => true,
            'meta_query'     => [
                'relation' => 'OR',
                ['key' => self::YOAST_META_KEY, 'compare' => 'NOT EXISTS'],
                ['key' => self::YOAST_META_KEY, 'value' => '', 'compare' => '='],
            ],
        ]);

        return $q->posts ?: [];
    }

    // ---------------------------------------------------------------------
    // Generation
    // ---------------------------------------------------------------------

    private function generate_for_post($post_id) {
        $gm = $this->generate_for_post_metrics($post_id);
        if (is_wp_error($gm)) {
            return $gm;
        }
        return $gm['text'];
    }

    private function generate_for_post_metrics($post_id) {
        $o = $this->get_options();

        if (empty($o['api_key'])) {
            return new \WP_Error('no_key', 'OpenAI API key missing');
        }

        $post = get_post($post_id);
        if (!$post) {
            return new \WP_Error('no_post', 'Post not found');
        }

        $title   = get_the_title($post);
        $content = $this->prepare_content($post->post_content, $o['context_chars']);

        if ($this->slen($content) < 30 && has_excerpt($post_id)) {
            $content .= ' ' . $this->prepare_content(get_the_excerpt($post_id), $o['context_chars']);
        }

        $system_prompt = apply_filters(
            'ba_amd_prompt',
            'Write exactly one sentence meta description for this post. Target 100–115 characters. HARD CAP: 118 characters — never exceed it. If longer, remove filler and shorten until under the cap. Use the same language as the post. Be factual, specific, non-promotional; no clickbait, superlatives, emojis, quotes, or markdown. Mention the main topic/benefit from the headline without repeating it verbatim. Return plain text only.',
            $post_id
        );

        $messages = [
            [ 'role' => 'system', 'content' => $system_prompt ],
            [ 'role' => 'user',   'content' => "HEADLINE:\n" . $title . "\n\nCONTENT (truncated):\n" . $content ],
        ];

        $resp = $this->openai_chat_metrics($messages, $o);
        if (is_wp_error($resp)) {
            return $resp;
        }

        $text = $this->clean_output($resp['content']);
        if (!$text) {
            return new \WP_Error('bad_output', 'No content returned');
        }

        if ($this->slen($text) < 70) {
            $this->debug_log('short_meta_generated', ['post_id' => $post_id, 'len' => $this->slen($text), 'text' => $text]);
        }

        return [
            'text'   => $text,
            'api_ms' => intval($resp['api_ms']),
            'usage'  => isset($resp['usage']) ? $resp['usage'] : null,
        ];
    }

    private function openai_chat($messages, $o) {
        $r = $this->openai_chat_metrics($messages, $o);
        if (is_wp_error($r)) {
            return $r;
        }
        return $r['content'];
    }

    private function openai_chat_metrics($messages, $o) {
        $endpoint = 'https://api.openai.com/v1/chat/completions';

        $body = [
            'model'       => $o['model'],
            'messages'    => $messages,
            'temperature' => (float) $o['temperature'],
            'max_tokens'  => (int) $o['max_tokens'],
            'stream'      => false,
        ];

        $headers = [
            'Authorization: Bearer ' . $o['api_key'],
            'Content-Type: application/json',
            'User-Agent: BA-AMD/2.2.1 (+https://boardingarea.com)',
        ];

        $t0 = microtime(true);

        if ($o['http_transport'] === 'curl' && function_exists('curl_init')) {
            $ch = curl_init($endpoint);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, max(1, min(20, (int)$o['timeout'])));
            curl_setopt($ch, CURLOPT_TIMEOUT, (int)$o['timeout']);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            if (defined('CURL_HTTP_VERSION_2_0')) {
                curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2_0);
            }
            $raw = curl_exec($ch);
            $errno = curl_errno($ch);
            $err  = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $api_ms = (microtime(true) - $t0) * 1000;

            if ($errno) {
                $this->debug_log('openai_http_error_curl', ['error' => $err, 'errno' => $errno]);
                return new \WP_Error('http_error', 'cURL error: ' . $err);
            }
            if ($code < 200 || $code >= 300) {
                $this->debug_log('openai_api_error', ['code' => $code, 'body' => $raw]);
                $err_code = ($code === 429) ? 'rate_limited' : 'api_error';
                return new \WP_Error($err_code, 'OpenAI error: ' . $code . ' ' . $raw);
            }

            $j = json_decode($raw, true);
            if (!isset($j['choices'][0]['message']['content'])) {
                $this->debug_log('openai_bad_response', ['body' => $raw]);
                return new \WP_Error('bad_response', 'Unexpected OpenAI response');
            }

            return [
                'content' => $j['choices'][0]['message']['content'],
                'usage'   => isset($j['usage']) ? $j['usage'] : null,
                'api_ms'  => intval($api_ms),
            ];

        } else {
            $args = [
                'headers' => [
                    'Authorization' => 'Bearer ' . $o['api_key'],
                    'Content-Type'  => 'application/json',
                    'User-Agent'    => 'BA-AMD/2.2.1 (+https://boardingarea.com)',
                ],
                'body'    => wp_json_encode($body),
                'timeout' => (int) $o['timeout'],
            ];

            $res = wp_remote_post($endpoint, $args);
            $api_ms = (microtime(true) - $t0) * 1000;

            if (is_wp_error($res)) {
                $this->debug_log('openai_http_error', ['error' => $res->get_error_message()]);
                return $res;
            }

            $code = wp_remote_retrieve_response_code($res);
            $raw  = wp_remote_retrieve_body($res);

            if ($code < 200 || $code >= 300) {
                $this->debug_log('openai_api_error', ['code' => $code, 'body' => $raw]);
                $err_code = ($code === 429) ? 'rate_limited' : 'api_error';
                return new \WP_Error($err_code, 'OpenAI error: ' . $code . ' ' . $raw);
            }

            $j = json_decode($raw, true);
            if (!isset($j['choices'][0]['message']['content'])) {
                $this->debug_log('openai_bad_response', ['body' => $raw]);
                return new \WP_Error('bad_response', 'Unexpected OpenAI response');
            }

            return [
                'content' => $j['choices'][0]['message']['content'],
                'usage'   => isset($j['usage']) ? $j['usage'] : null,
                'api_ms'  => intval($api_ms),
            ];
        }
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function slen($s) { return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s); }
    private function ssub($s, $start, $len) { return function_exists('mb_substr') ? mb_substr($s, $start, $len, 'UTF-8') : substr($s, $start, $len); }

    private function prepare_content($html, $limit) {
        $plain = strip_shortcodes(wp_strip_all_tags($html, true));
        $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = preg_replace('/\s+/', ' ', $plain);
        $plain = trim($plain);

        if ($this->slen($plain) > $limit) {
            $plain = $this->ssub($plain, 0, $limit);
        }

        return $plain;
    }

    private function clean_output($s) {
        $s = trim($s);
        $s = preg_replace('/^```(?:json)?/i', '', $s);
        $s = preg_replace('/```$/', '', $s);
        $s = trim($s);
        $s = preg_replace('/\s+/', ' ', $s);
        $s = preg_replace('/^"(.*)"$/', '$1', $s);
        return trim($s);
    }

    private function soft_trim($s, $max) {
        $s = trim($s);
        if ($this->slen($s) <= $max) return $s;

        $cut = $this->ssub($s, 0, $max);

        // Prefer sentence-ending punctuation near the end
        $puncts = ['.', '!', '?', '…'];
        $best = -1;
        foreach ($puncts as $p) {
            $pos = function_exists('mb_strrpos') ? mb_strrpos($cut, $p, 0, 'UTF-8') : strrpos($cut, $p);
            if ($pos !== false && $pos > $best && $pos >= $max - 20) {
                $best = $pos;
            }
        }
        if ($best >= 0) {
            return rtrim($this->ssub($cut, 0, $best + 1));
        }

        // Else cut at last space near the end
        $space = function_exists('mb_strrpos') ? mb_strrpos($cut, ' ', 0, 'UTF-8') : strrpos($cut, ' ');
        if ($space !== false && $space > ($max - 20)) {
            $cut = $this->ssub($cut, 0, $space);
        }
        $cut = rtrim($cut);

        // Ensure it ends with punctuation if we trimmed mid-sentence
        $lastChar = $this->ssub($cut, $this->slen($cut) - 1, 1);
        if (!in_array($lastChar, $puncts, true)) {
            if ($this->slen($cut) + 1 > $max) {
                $cut = $this->ssub($cut, 0, max(0, $max - 1));
            }
            $cut .= '.';
        }
        return $cut;
    }

    private function is_locked($post_id) {
        $ts = (int) get_post_meta($post_id, self::LOCK_META_KEY, true);
        if (!$ts) return false;
        // Check if the lock has expired (is stale)
        if ((time() - $ts) > self::LOCK_TTL) {
            delete_post_meta($post_id, self::LOCK_META_KEY);
            return false;
        }
        return true;
    }

    private function lock($post_id) {
        $now = time();
        // This is the atomic part. add_post_meta with 'true' for unique fails
        // if the key already exists, preventing a race condition.
        if (@add_post_meta($post_id, self::LOCK_META_KEY, $now, true)) {
            return true;
        }
        // If we couldn't get a lock, check if the existing one is stale.
        $ts = (int) get_post_meta($post_id, self::LOCK_META_KEY, true);
        if ($ts && (time() - $ts) > self::LOCK_TTL) {
            delete_post_meta($post_id, self::LOCK_META_KEY);
            // Try to acquire the lock again after clearing the stale one.
            return @add_post_meta($post_id, self::LOCK_META_KEY, $now, true);
        }
        return false;
    }

    private function unlock($post_id) {
        delete_post_meta($post_id, self::LOCK_META_KEY);
    }

    private function set_last_error($post_id, $message) { set_transient(self::ERR_T_PREFIX . $post_id, $message, 10 * MINUTE_IN_SECONDS); }
    private function get_last_error($post_id) { return get_transient(self::ERR_T_PREFIX . $post_id); }
    private function increment_retry_count($post_id) { $c = intval(get_post_meta($post_id, self::RETRY_META_KEY, true)) + 1; update_post_meta($post_id, self::RETRY_META_KEY, $c); return $c; }
    private function reset_retry_count($post_id) { delete_post_meta($post_id, self::RETRY_META_KEY); }
    private function debug_log($msg, $context = []) { if ($this->get_options()['debug_mode']) error_log('[BA-AMD] ' . $msg . ($context ? ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '')); }

    // ---------------------------------------------------------------------
    // CLI
    // ---------------------------------------------------------------------

    public function cli_generate_missing($args, $assoc_args) {
        if (!defined('WP_CLI') || !WP_CLI) return;

        $o     = $this->get_options();
        $limit = isset($assoc_args['batch']) ? max(1, intval($assoc_args['batch'])) : $o['batch_size'];
        $ids   = $this->get_missing_ids($limit);

        $ok = 0; $fail = 0;

        foreach ($ids as $pid) {
            if (!$this->lock($pid)) {
                \WP_CLI::log("Skip #$pid locked.");
                continue;
            }

            $existing = get_post_meta($pid, self::YOAST_META_KEY, true);
            if (is_string($existing) && trim($existing) !== '') {
                $this->unlock($pid);
                \WP_CLI::log("Skip #$pid already has meta.");
                continue;
            }

            $gm = $this->generate_for_post_metrics($pid);

            if (is_wp_error($gm)) {
                $fail++;
                $this->set_last_error($pid, $gm->get_error_message());
                \WP_CLI::warning("Fail #$pid: " . $gm->get_error_message());
            } else {
                $this->write_meta($pid, $gm['text'], 'wpcli');
                $ok++;
                \WP_CLI::log("OK #$pid");
            }

            $this->unlock($pid);
        }

        \WP_CLI::success("Processed: " . count($ids) . " (ok: $ok, failed: $fail)");
    }

    // ---------------------------------------------------------------------
    // Lifecycle
    // ---------------------------------------------------------------------

    public function on_activate() { add_option(self::OPT_KEY, self::defaults(), '', 'no'); }

    public function on_deactivate() {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::CRON_GEN_HOOK);
            wp_clear_scheduled_hook(self::CRON_VERIFY_HOOK);
            wp_clear_scheduled_hook(self::CRON_NUDGE_HOOK);
        }
        // Ensure any temp suppression is turned off and restored
        $this->remove_suppression_filters();
        delete_option(self::OPT_SUPPRESS_NOTIFS);

        $orig = get_option(self::OPT_ORIG_PING_OPT, null);
        if ($orig !== null) { update_option('default_pingback_flag', $orig, false); delete_option(self::OPT_ORIG_PING_OPT); }
        $orig_sites = get_option(self::OPT_ORIG_PING_SITES, null);
        if ($orig_sites !== null) { update_option('ping_sites', $orig_sites, false); delete_option(self::OPT_ORIG_PING_SITES); }
    }
}

new BA_Auto_Meta_Descriptions();
