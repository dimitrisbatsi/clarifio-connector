<?php
if ( ! defined( 'ABSPATH' ) ) exit;

// ==========================================
// Η ΣΕΛΙΔΑ ΤΟΥ PLUGIN (Σύνδεση, Επισκόπηση, Συγχρονισμός, Ρυθμίσεις)
// ==========================================

function clarifio_enqueue_page_assets($hook) {
    if ($hook !== 'toplevel_page_clarifio-settings') return;

    wp_enqueue_style('clarifio-admin', plugins_url('assets/admin.css', CLARIFIO_PLUGIN_FILE), [], CLARIFIO_VERSION);
    // Εδώ και όχι μαζί με τα στατιστικά, ώστε να φορτώνεται πριν εμφανιστούν οι κάρτες
    wp_enqueue_style('clarifio-stats', plugins_url('assets/stats.css', CLARIFIO_PLUGIN_FILE), [], CLARIFIO_VERSION);
    wp_enqueue_script('clarifio-admin', plugins_url('assets/admin.js', CLARIFIO_PLUGIN_FILE), ['jquery'], CLARIFIO_VERSION, true);
    wp_add_inline_script('clarifio-admin', 'window.clarifioAdmin = ' . wp_json_encode([
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('clarifio_ajax_nonce'),
        'i18n'    => [
            'unknownError' => __('Unknown error', 'clarifio-connector'),
            'success' => __('Success:', 'clarifio-connector'),
            'error' => __('Error:', 'clarifio-connector'),
            'requestFailed' => __('Could not reach the server:', 'clarifio-connector'),
            'syncInProgress' => __('Sync in progress...', 'clarifio-connector'),
            'preparing' => __('Preparing data...', 'clarifio-connector'),
            'noOrdersTitle' => __('No orders:', 'clarifio-connector'),
            'noOrdersMsg' => __('No orders found to sync.', 'clarifio-connector'),
            'sendingOrders' => __('Sending orders %1$s–%2$s of %3$s...', 'clarifio-connector'),
            'completed' => __('Completed', 'clarifio-connector'),
            'ordersSynced' => __('%1$s orders were synced to Clarif.io.', 'clarifio-connector'),
            'stoppedAfter' => __('Stopped after %1$s of %2$s orders:', 'clarifio-connector')
        ]
    ], JSON_HEX_TAG) . ';', 'before');
}

function clarifio_page_tabs() {
    return [
        'dashboard'   => __('Overview', 'clarifio-connector'),
        'sync'        => __('Products & Costs', 'clarifio-connector'),
        'sync_orders' => __('Order History', 'clarifio-connector'),
        'settings'    => __('Connection & Settings', 'clarifio-connector'),
        'debug'       => __('System Status', 'clarifio-connector'),
    ];
}

function clarifio_save_settings() {
    check_admin_referer('clarifio_save_settings');
    if (!current_user_can('manage_woocommerce')) wp_die(esc_html__('Unauthorized access.', 'clarifio-connector'), 403);

    $new_api_key = sanitize_text_field(wp_unslash($_POST['clarifio_api_key']));
    // Άλλο κλειδί σημαίνει άλλο κατάστημα: η παύση και η ουρά του προηγούμενου δεν το αφορούν
    if ($new_api_key !== get_option('clarifio_api_key', '')) clarifio_forget_pause();
    update_option('clarifio_api_key', $new_api_key);
    if (isset($_POST['clarifio_default_cost_perc'])) {
        update_option('clarifio_default_cost_perc', min(100, max(0, floatval(wp_unslash($_POST['clarifio_default_cost_perc'])))));
    }
    clarifio_send_handshake(true);
}

function clarifio_settings_html() {
    $saved = isset($_POST['clarifio_api_key']);
    if ($saved) clarifio_save_settings();

    $connected = get_option('clarifio_api_key', '') !== '';
    $tabs = clarifio_page_tabs();
    $active_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'dashboard';
    if (!isset($tabs[$active_tab])) $active_tab = 'dashboard';
    ?>
    <div class="wrap clarifio">
        <?php // Το WordPress μεταφέρει τις ειδοποιήσεις όλων των plugins αμέσως μετά από αυτή τη γραμμή, δηλαδή πάνω από την κεφαλίδα μας ?>
        <hr class="wp-header-end">
        <?php if ($saved) : ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Clarif.io settings were saved successfully.', 'clarifio-connector'); ?></p></div>
        <?php endif; ?>

        <header class="clarifio-header">
            <div>
                <h1><img src="<?php echo esc_url(plugins_url('assets/logo-white.svg', CLARIFIO_PLUGIN_FILE)); ?>" alt="Clarif.io" width="116" height="40"></h1>
                <p><?php esc_html_e('Your daily financial compass for e-commerce.', 'clarifio-connector'); ?></p>
            </div>
            <?php if ($connected) : ?>
                <a class="clarifio-btn is-on-dark" href="<?php echo esc_url(clarifio_app_url('/')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open app', 'clarifio-connector'); ?> <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
            <?php endif; ?>
        </header>

        <?php if ($connected) : ?>
            <nav class="clarifio-tabs" aria-label="Clarif.io">
                <?php foreach ($tabs as $key => $label) : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=clarifio-settings&tab=' . $key)); ?>"<?php if ($key === $active_tab) echo ' aria-current="page"'; ?>><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>

        <main class="clarifio-main">
            <?php
            if (!$connected) clarifio_tab_welcome();
            elseif ($active_tab === 'sync') clarifio_tab_products();
            elseif ($active_tab === 'sync_orders') clarifio_tab_orders();
            elseif ($active_tab === 'settings') clarifio_tab_settings();
            elseif ($active_tab === 'debug') clarifio_tab_log();
            else clarifio_tab_overview();
            ?>
        </main>
    </div>
    <?php
}

// ---------- Σύνδεση ----------

function clarifio_tab_welcome() {
    ?>
    <div class="clarifio-welcome">
        <h2><?php esc_html_e('Financial clarity for your e-shop.', 'clarifio-connector'); ?></h2>
        <p class="clarifio-lead">
            <?php echo wp_kses_post(__('Revenue is vanity, profit is sanity. Clarif.io connects to your WooCommerce store and calculates your <strong>real Net Profit</strong> in real time, automatically subtracting purchase costs (COGS), shipping and payment fees.', 'clarifio-connector')); ?>
        </p>
        <div class="clarifio-columns">
            <form class="clarifio-card" method="post" action="<?php echo esc_url(admin_url('admin.php?page=clarifio-settings')); ?>">
                <?php wp_nonce_field('clarifio_save_settings'); ?>
                <h3><?php esc_html_e('Connect an existing account', 'clarifio-connector'); ?></h3>
                <p><?php esc_html_e('If you have already registered, paste your store\'s unique API Key below. You will find it under "Stores" in the Clarif.io app.', 'clarifio-connector'); ?></p>
                <label for="clarifio_api_key"><?php esc_html_e('Store API Key', 'clarifio-connector'); ?></label>
                <input type="password" id="clarifio_api_key" name="clarifio_api_key" autocomplete="off" placeholder="<?php echo esc_attr__('e.g. cl_live_8f7d6a5...', 'clarifio-connector'); ?>" required>
                <button type="submit" class="clarifio-btn is-primary"><?php esc_html_e('Connect securely', 'clarifio-connector'); ?></button>
            </form>
            <div class="clarifio-card">
                <h3><?php esc_html_e('Start your free trial', 'clarifio-connector'); ?></h3>
                <p><?php esc_html_e('Find out which products leave you real profit and which ones "eat" your budget. No commitment, no credit card.', 'clarifio-connector'); ?></p>
                <a href="<?php echo esc_url(clarifio_app_url('/register')); ?>" target="_blank" rel="noopener" class="clarifio-btn"><?php esc_html_e('Create account', 'clarifio-connector'); ?></a>
            </div>
        </div>
    </div>
    <?php
}

// ---------- Επισκόπηση ----------

function clarifio_tab_overview() {
    clarifio_send_handshake();

    $response = wp_remote_get(CLARIFIO_API_BASE_URL . '/api/v1/Stores/status', [
        'headers' => ['X-Clarifio-ApiKey' => get_option('clarifio_api_key'), 'X-Clarifio-Store-Url' => home_url()],
        'timeout' => 10, 'sslverify' => true
    ]);

    if (is_wp_error($response)) {
        clarifio_callout('error', __('<strong>Network error:</strong> Could not reach the Clarif.io servers. Please check your connection.', 'clarifio-connector'));
        return;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code !== 200) {
        // Μόνο το 401 σημαίνει λάθος κλειδί. Άλλη διεύθυνση καταστήματος ή βλάβη του API έχουν δικό τους μήνυμα.
        clarifio_callout('error', $code === 401
            ? __('<strong>Authentication error:</strong> The API Key appears to be invalid or has been revoked. Please check your settings.', 'clarifio-connector')
            : esc_html(clarifio_api_error_message(['code' => $code, 'body' => wp_remote_retrieve_body($response)])));
        return;
    }

    $result = clarifio_fetch_stats(true);
    if (!empty($result['paused'])) {
        clarifio_callout('error', '<strong>' . esc_html($result['error']) . '</strong><br>' . esc_html__('Orders you miss are sent automatically once syncing resumes.', 'clarifio-connector')
            . ' <a href="' . esc_url(clarifio_app_url('/account/billing')) . '" target="_blank" rel="noopener">' . esc_html__('Open billing', 'clarifio-connector') . '</a>');
        return;
    }

    $store = json_decode(wp_remote_retrieve_body($response), true);
    /* translators: %s: store name */
    clarifio_callout('success', '<strong>' . esc_html__('Secure connection active', 'clarifio-connector') . '</strong><br>' . sprintf(__('The e-shop <strong>%s</strong> is syncing in real time.', 'clarifio-connector'), esc_html($store['storeName'] ?? '')));

    if (isset($result['error'])) {
        clarifio_callout('warning', esc_html($result['error']));
        return;
    }

    clarifio_enqueue_stats_assets(clarifio_stats_view($result['stats']));
    ?>
    <div class="clarifio-heading">
        <h2><?php esc_html_e('Your figures', 'clarifio-connector'); ?></h2>
        <?php clarifio_render_period_switch(); ?>
    </div>
    <div class="clarifio-kpis">
        <?php foreach (array_keys(clarifio_stats_kpis()) as $key) clarifio_render_kpi($key, false); ?>
    </div>
    <p class="clarifio-note">
        <?php echo wp_kses_post(sprintf(
            /* translators: %s: address of the WordPress dashboard */
            __('You can also see these figures on the <a href="%s">WordPress dashboard</a>. Choose which ones under "Screen Options", at the top right of that page.', 'clarifio-connector'),
            esc_url(admin_url('index.php'))
        )); ?>
    </p>
    <div class="clarifio-card is-row">
        <p><?php esc_html_e('For deeper analysis, customer LTV and per-product reports, go to the full app.', 'clarifio-connector'); ?></p>
        <a href="<?php echo esc_url(clarifio_app_url('/')); ?>" target="_blank" rel="noopener" class="clarifio-btn is-primary"><?php esc_html_e('Open app', 'clarifio-connector'); ?></a>
    </div>
    <?php
}

// ---------- Ρυθμίσεις ----------

function clarifio_tab_settings() {
    ?>
    <div class="clarifio-narrow">
        <h2><?php esc_html_e('Connection & Algorithm Settings', 'clarifio-connector'); ?></h2>
        <p class="clarifio-lead"><?php esc_html_e('Manage how your store communicates with the data analytics platform.', 'clarifio-connector'); ?></p>
        <form class="clarifio-card" method="post" action="<?php echo esc_url(admin_url('admin.php?page=clarifio-settings&tab=settings')); ?>">
            <?php wp_nonce_field('clarifio_save_settings'); ?>
            <label for="clarifio_api_key"><?php esc_html_e('Store API Key', 'clarifio-connector'); ?></label>
            <input type="password" id="clarifio_api_key" name="clarifio_api_key" autocomplete="off" value="<?php echo esc_attr(get_option('clarifio_api_key', '')); ?>">
            <p class="clarifio-hint"><?php esc_html_e('The secret key that secures the encrypted transfer of your data.', 'clarifio-connector'); ?></p>

            <label for="clarifio_default_cost_perc"><?php esc_html_e('Default purchase cost (COGS)', 'clarifio-connector'); ?></label>
            <div class="clarifio-inline">
                <input type="number" id="clarifio_default_cost_perc" name="clarifio_default_cost_perc" value="<?php echo esc_attr(get_option('clarifio_default_cost_perc', '60')); ?>" step="0.1" min="0" max="100">
                <span><?php esc_html_e('% of the retail price', 'clarifio-connector'); ?></span>
            </div>
            <p class="clarifio-hint">
                <?php esc_html_e('If a product has no explicitly filled "Cost" field, the Clarif.io algorithm will use this percentage as a safety net.', 'clarifio-connector'); ?><br>
                <?php esc_html_e('Example: if set to 60% and you sell something for 100, the system will assume you bought it for 60.', 'clarifio-connector'); ?>
            </p>
            <button type="submit" class="clarifio-btn is-primary"><?php esc_html_e('Save changes', 'clarifio-connector'); ?></button>
        </form>
    </div>
    <?php
}

// ---------- Προϊόντα ----------

function clarifio_tab_products() {
    ?>
    <div class="clarifio-narrow">
        <h2><?php esc_html_e('Product Database', 'clarifio-connector'); ?></h2>
        <p class="clarifio-lead"><?php esc_html_e('The foundation of accurate financial calculations. This function collects all your active products, SKUs and costs, building the unified catalog in Clarif.io.', 'clarifio-connector'); ?></p>
        <div class="clarifio-card">
            <h3><?php esc_html_e('When should you use this function?', 'clarifio-connector'); ?></h3>
            <ul>
                <li><?php echo wp_kses_post(__('During the plugin\'s <strong>initial installation</strong>.', 'clarifio-connector')); ?></li>
                <li><?php echo wp_kses_post(__('If you made a <strong>bulk change of purchase prices (costs)</strong> in WooCommerce (e.g. via a CSV file or an ERP).', 'clarifio-connector')); ?></li>
            </ul>
            <p class="clarifio-hint"><?php esc_html_e('*Note: You do not need to press this every day. When you edit or create a product, the plugin updates Clarif.io automatically in the background.', 'clarifio-connector'); ?></p>
            <button type="button" id="clarifio-sync-btn" class="clarifio-btn is-primary"><?php esc_html_e('Start catalog sync', 'clarifio-connector'); ?></button>
            <div id="clarifio-sync-result" class="clarifio-result" aria-live="polite"></div>
        </div>
    </div>
    <?php
}

// ---------- Ιστορικό παραγγελιών ----------

function clarifio_tab_orders() {
    ?>
    <div class="clarifio-narrow">
        <h2><?php esc_html_e('Order History Analysis', 'clarifio-connector'); ?></h2>
        <p class="clarifio-lead"><?php echo wp_kses_post(__('Discover the hidden value of your older data. Bulk sync sends your sales history to Clarif.io, allowing the algorithm to build the historical charts and calculate <strong>Customer Lifetime Value (LTV)</strong>.', 'clarifio-connector')); ?></p>
        <div class="clarifio-card">
            <p><?php echo wp_kses_post(__('<strong>Infrastructure note:</strong> The process is designed to be "invisible" to your server. Orders are grouped and sent in batches (of 50), ensuring no slowdown of your e-shop during the sync.', 'clarifio-connector')); ?></p>
            <button type="button" id="clarifio-sync-orders-btn" class="clarifio-btn is-primary"><?php esc_html_e('Start history analysis', 'clarifio-connector'); ?></button>
            <div id="clarifio-progress" class="clarifio-progress" hidden>
                <div><span id="clarifio-progress-text"><?php esc_html_e('Preparing data...', 'clarifio-connector'); ?></span><strong id="clarifio-progress-percent">0%</strong></div>
                <progress id="clarifio-progress-bar" max="100" value="0" aria-labelledby="clarifio-progress-text"></progress>
            </div>
            <div id="clarifio-sync-orders-result" class="clarifio-result" aria-live="polite"></div>
        </div>
    </div>
    <?php
}

// ---------- Αρχείο συμβάντων ----------

function clarifio_tab_log() {
    $logs = get_option('clarifio_debug_logs', []);
    $logs = is_array($logs) ? array_reverse($logs) : [];
    ?>
    <div class="clarifio-heading">
        <h2><?php esc_html_e('Event Log', 'clarifio-connector'); ?></h2>
        <span class="clarifio-hint"><?php esc_html_e('The last 50 entries are kept', 'clarifio-connector'); ?></span>
    </div>
    <p class="clarifio-lead"><?php esc_html_e('Use this screen to troubleshoot, or send a screenshot to Clarif.io support if you run into a problem.', 'clarifio-connector'); ?></p>
    <?php if (!$logs) : ?>
        <div class="clarifio-card"><p><?php esc_html_e('No communication events have been logged yet.', 'clarifio-connector'); ?></p></div>
        <?php return;
    endif; ?>
    <div class="clarifio-card is-table">
        <table class="clarifio-log">
            <thead>
                <tr>
                    <th scope="col"><?php esc_html_e('Time', 'clarifio-connector'); ?></th>
                    <th scope="col"><?php esc_html_e('Event', 'clarifio-connector'); ?></th>
                    <th scope="col"><?php esc_html_e('Status', 'clarifio-connector'); ?></th>
                    <th scope="col"><?php esc_html_e('Details (request / response)', 'clarifio-connector'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($logs as $log) :
                    $code = is_numeric($log['code']) ? (int) $log['code'] : 0;
                    $ok = $log['code'] === 'Async' || ($code >= 200 && $code < 300);
                    $label = $log['code'] === 'Async' || $code > 0 ? $log['code'] : __('No response', 'clarifio-connector');
                    $answer = isset($log['response']) && $log['response'] !== '' ? clarifio_pretty_json($log['response']) : __('(no response)', 'clarifio-connector');
                    ?>
                    <tr>
                        <td><?php echo esc_html($log['time']); ?></td>
                        <td><?php echo esc_html($log['event']); ?></td>
                        <td><span class="clarifio-pill <?php echo $ok ? 'is-good' : 'is-bad'; ?>"><?php echo esc_html($label); ?></span></td>
                        <td>
                            <details>
                                <summary><?php esc_html_e('View', 'clarifio-connector'); ?></summary>
                                <strong><?php esc_html_e('Request', 'clarifio-connector'); ?></strong>
                                <pre><?php echo esc_html(clarifio_pretty_json($log['payload'])); ?></pre>
                                <strong><?php esc_html_e('Response', 'clarifio-connector'); ?></strong>
                                <pre><?php echo esc_html($answer); ?></pre>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

// Μήνυμα μέσα στη σελίδα. Τύποι: success, warning, error. Το κείμενο μπορεί να περιέχει απλό HTML.
function clarifio_callout($type, $html) {
    echo '<div class="clarifio-callout is-' . esc_attr($type) . '"' . ($type === 'error' ? ' role="alert"' : '') . '><p>' . wp_kses_post($html) . '</p></div>';
}
