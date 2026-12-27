<?php
if ( ! defined( 'ABSPATH' ) ) exit;

// ==========================================
// ΒΑΣΙΚΑ ΣΤΑΤΙΣΤΙΚΑ ΜΕΣΑ ΣΤΟ WORDPRESS
// ==========================================
// Ένα widget ανά μέγεθος στον πίνακα ελέγχου του WordPress. Έτσι ο κάθε χρήστης τα ανοίγει, τα κλείνει και τα μετακινεί με τις δικές
// του «Επιλογές οθόνης», χωρίς δικές μας ρυθμίσεις. Οι ίδιες κάρτες εμφανίζονται όλες μαζί στην Επισκόπηση του plugin.
// Οι υπολογισμοί γίνονται μόνο στο Clarif.io, με τους ίδιους κανόνες όπως στο app.

const CLARIFIO_STATS_CACHE_SECONDS = 5 * MINUTE_IN_SECONDS;
const CLARIFIO_DEFAULT_WIDGETS = ['net_profit', 'revenue'];

function clarifio_init_stats() {
    add_action('wp_dashboard_setup', 'clarifio_register_dashboard_widgets');
    add_filter('default_hidden_meta_boxes', 'clarifio_default_hidden_widgets', 10, 2);
    add_action('admin_enqueue_scripts', 'clarifio_enqueue_dashboard_assets');
    add_action('wp_ajax_clarifio_get_stats', 'clarifio_ajax_get_stats');
    add_action('wp_ajax_clarifio_save_stats_period', 'clarifio_ajax_save_stats_period');
}

// Το κέρδος είναι ευαίσθητο: το βλέπουν μόνο όσοι ανοίγουν και τη σελίδα του plugin (διαχειριστές και υπεύθυνοι καταστήματος).
function clarifio_can_view_stats() {
    return current_user_can('manage_woocommerce') && get_option('clarifio_api_key', '') !== '';
}

// key => [τίτλος, επεξήγηση, πεδίο του API, μορφή, χρώμα γραφήματος]
function clarifio_stats_kpis() {
    return [
        'net_profit'       => [__('Net profit', 'clarifio-connector'), __('After product costs, shipping, fees and expenses', 'clarifio-connector'), 'netProfit', 'money', 'profit'],
        'revenue'          => [__('Revenue', 'clarifio-connector'), __('Without VAT, after refunds', 'clarifio-connector'), 'revenue', 'money', 'revenue'],
        'orders'           => [__('Orders', 'clarifio-connector'), __('Without cancelled and failed orders', 'clarifio-connector'), 'orders', 'count', 'neutral'],
        'margin'           => [__('Net margin', 'clarifio-connector'), __('Net profit as a share of revenue', 'clarifio-connector'), 'margin', 'percent', 'margin'],
        'order_value'      => [__('Average order value', 'clarifio-connector'), __('Revenue per order, without VAT', 'clarifio-connector'), 'averageOrderValue', 'money', 'revenue'],
        'profit_per_order' => [__('Profit per order', 'clarifio-connector'), __('Average net profit of each order', 'clarifio-connector'), 'profitPerOrder', 'money', 'profit'],
    ];
}

function clarifio_stats_periods() {
    return [
        'today'      => __('Today', 'clarifio-connector'),
        'last_7'     => __('7 days', 'clarifio-connector'),
        'this_month' => __('This month', 'clarifio-connector'),
    ];
}

function clarifio_stats_user_period() {
    $period = get_user_meta(get_current_user_id(), 'clarifio_stats_period', true);
    return isset(clarifio_stats_periods()[$period]) ? $period : 'this_month';
}

// ---------- Widgets ----------

function clarifio_register_dashboard_widgets() {
    if (!clarifio_can_view_stats()) return;

    clarifio_seed_hidden_widgets();
    $column = 0;
    foreach (clarifio_stats_kpis() as $key => $kpi) {
        wp_add_dashboard_widget('clarifio_' . $key, 'Clarif.io: ' . $kpi[0], 'clarifio_render_dashboard_widget', null, ['kpi' => $key], $column++ % 2 ? 'side' : 'normal', 'high');
    }
}

function clarifio_render_dashboard_widget($unused, $box) {
    clarifio_render_kpi($box['args']['kpi'], true);
}

function clarifio_optional_widget_ids() {
    $optional = array_diff(array_keys(clarifio_stats_kpis()), CLARIFIO_DEFAULT_WIDGETS);
    return array_values(array_map(function ($key) { return 'clarifio_' . $key; }, $optional));
}

// Ισχύει για όσους δεν έχουν αλλάξει ποτέ τις Επιλογές οθόνης
function clarifio_default_hidden_widgets($hidden, $screen) {
    return $screen->id === 'dashboard' ? array_merge($hidden, clarifio_optional_widget_ids()) : $hidden;
}

// Όποιος τις έχει ήδη αλλάξει έχει αποθηκευμένη λίστα κρυφών, και το WordPress θα του άνοιγε όλα τα νέα widgets μαζί.
// Προσθέτουμε τα προαιρετικά στη λίστα του μία φορά το καθένα, ώστε να μην ξανακλείσουμε κάποιο που άνοιξε ο ίδιος.
function clarifio_seed_hidden_widgets() {
    $user_id = get_current_user_id();
    $seeded = get_user_meta($user_id, 'clarifio_seeded_widgets', true);
    $new = array_values(array_diff(clarifio_optional_widget_ids(), is_array($seeded) ? $seeded : []));
    if (!$new) return;

    $hidden = get_user_option('metaboxhidden_dashboard', $user_id);
    if (is_array($hidden)) update_user_meta($user_id, 'metaboxhidden_dashboard', array_values(array_unique(array_merge($hidden, $new))));
    update_user_meta($user_id, 'clarifio_seeded_widgets', clarifio_optional_widget_ids());
}

// ---------- Κάρτα ----------

// Το περιεχόμενο το γεμίζει το assets/stats.js. Σε widget ο τίτλος υπάρχει ήδη στην κεφαλίδα του WordPress.
function clarifio_render_kpi($key, $is_widget) {
    $kpi = clarifio_stats_kpis()[$key];
    ?>
    <div class="clarifio-kpi<?php echo $is_widget ? ' is-widget' : ''; ?>" data-clarifio-kpi="<?php echo esc_attr($key); ?>" data-accent="<?php echo esc_attr($kpi[4]); ?>" aria-busy="true">
        <?php if ($is_widget) clarifio_render_period_switch(); else echo '<h3 class="clarifio-kpi__label">' . esc_html($kpi[0]) . '</h3>'; ?>
        <div class="clarifio-kpi__body" aria-live="polite">
            <div class="clarifio-kpi__row">
                <span class="clarifio-kpi__value">&nbsp;</span>
                <span class="clarifio-kpi__spark" aria-hidden="true"></span>
            </div>
            <p class="clarifio-kpi__compare">&nbsp;</p>
        </div>
        <p class="clarifio-kpi__message" role="status" hidden></p>
        <div class="clarifio-kpi__foot">
            <span><?php echo esc_html($kpi[1]); ?></span>
            <?php if ($is_widget) : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=clarifio-settings')); ?>"><?php esc_html_e('All figures', 'clarifio-connector'); ?></a>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

function clarifio_render_period_switch() {
    $current = clarifio_stats_user_period();
    echo '<div class="clarifio-periods" role="group" aria-label="' . esc_attr__('Period', 'clarifio-connector') . '">';
    foreach (clarifio_stats_periods() as $key => $label) {
        echo '<button type="button" data-clarifio-period="' . esc_attr($key) . '" aria-pressed="' . ($key === $current ? 'true' : 'false') . '">' . esc_html($label) . '</button>';
    }
    echo '</div>';
}

function clarifio_enqueue_dashboard_assets($hook) {
    if ($hook === 'index.php' && clarifio_can_view_stats()) clarifio_enqueue_stats_assets();
}

// $view: έτοιμα δεδομένα, αν η σελίδα τα έχει ήδη. Αλλιώς ζητούνται με AJAX, ώστε ένα αργό API να μην καθυστερεί τον πίνακα ελέγχου.
function clarifio_enqueue_stats_assets($view = null) {
    wp_enqueue_style('clarifio-stats', plugins_url('assets/stats.css', CLARIFIO_PLUGIN_FILE), [], CLARIFIO_VERSION);
    wp_enqueue_script('clarifio-stats', plugins_url('assets/stats.js', CLARIFIO_PLUGIN_FILE), ['jquery'], CLARIFIO_VERSION, true);
    wp_add_inline_script('clarifio-stats', 'window.clarifioStats = ' . wp_json_encode([
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('clarifio_stats'),
        'period'  => clarifio_stats_user_period(),
        'view'    => $view,
        'error'   => __('Could not reach Clarif.io', 'clarifio-connector'),
        'retry'   => __('Try again', 'clarifio-connector'),
    ], JSON_HEX_TAG) . ';', 'before');
}

// ---------- Δεδομένα ----------

function clarifio_stats_cache_key() {
    return 'clarifio_stats_' . md5(get_option('clarifio_api_key', '') . '|' . wp_date('Y-m-d'));
}

// Επιστρέφει ['stats' => ...] ή ['error' => μήνυμα, 'paused' => bool]. Οι αποτυχίες δεν αποθηκεύονται.
function clarifio_fetch_stats($fresh = false) {
    $cache_key = clarifio_stats_cache_key();
    $cached = $fresh ? false : get_transient($cache_key);
    if (is_array($cached)) return ['stats' => $cached];

    $response = wp_remote_get(CLARIFIO_API_BASE_URL . '/api/v1/Stores/plugin-summary?today=' . wp_date('Y-m-d'), [
        'headers' => ['X-Clarifio-ApiKey' => get_option('clarifio_api_key'), 'X-Clarifio-Store-Url' => home_url()],
        'timeout' => 10, 'sslverify' => true
    ]);
    clarifio_check_api_response_for_expiration($response);
    if (is_wp_error($response)) return ['error' => __('Could not reach Clarif.io', 'clarifio-connector'), 'paused' => false];

    $code = (int) wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);
    if ($code === 402) return ['error' => clarifio_pause_reason(), 'paused' => true];
    if ($code === 401) return ['error' => __('The API Key is not valid. Please check the plugin settings.', 'clarifio-connector'), 'paused' => false];
    $stats = json_decode($body, true);
    if ($code !== 200 || !is_array($stats)) {
        return ['error' => clarifio_api_error_message(['code' => $code, 'body' => $body]), 'paused' => false];
    }
    if (!empty($stats['noticeCode'])) {
        return ['error' => clarifio_translate_api_code($stats['noticeCode']) ?? __('No figures available right now.', 'clarifio-connector'), 'paused' => false];
    }
    if (empty($stats['periods'])) return ['error' => __('No figures available right now.', 'clarifio-connector'), 'paused' => false];

    set_transient($cache_key, $stats, CLARIFIO_STATS_CACHE_SECONDS);
    return ['stats' => $stats];
}

// Μετά από αποστολή παραγγελιών τα αποθηκευμένα νούμερα είναι παλιά
function clarifio_forget_stats() {
    delete_transient(clarifio_stats_cache_key());
}

function clarifio_ajax_get_stats() {
    check_ajax_referer('clarifio_stats', 'security');
    if (!clarifio_can_view_stats()) wp_send_json_error(['message' => __('Unauthorized access.', 'clarifio-connector')], 403);

    $result = clarifio_fetch_stats();
    if (isset($result['stats'])) wp_send_json_success(clarifio_stats_view($result['stats']));
    wp_send_json_error([
        'message' => $result['error'],
        'link'    => $result['paused'] ? ['url' => clarifio_app_url('/account/billing'), 'label' => __('Open billing', 'clarifio-connector')] : null
    ]);
}

function clarifio_ajax_save_stats_period() {
    check_ajax_referer('clarifio_stats', 'security');
    $period = isset($_POST['period']) ? sanitize_key(wp_unslash($_POST['period'])) : '';
    if (!clarifio_can_view_stats() || !isset(clarifio_stats_periods()[$period])) wp_send_json_error(null, 400);
    update_user_meta(get_current_user_id(), 'clarifio_stats_period', $period);
    wp_send_json_success();
}

// ---------- Μορφοποίηση ----------

// Έτοιμα κείμενα ανά περίοδο και μέγεθος, με τη μορφή ποσών του WooCommerce: { period: { kpi: { value, tone, change, changeTone, compare, trend } } }
function clarifio_stats_view($stats) {
    $currency = !empty($stats['currency']) ? $stats['currency'] : get_woocommerce_currency();
    $view = [];
    foreach ($stats['periods'] as $period) {
        // Η σημερινή ημέρα δεν έχει τελειώσει, οπότε ένα ποσοστό έναντι ολόκληρης της χθεσινής θα έδειχνε πάντα πτώση
        $with_change = $period['key'] !== 'today';
        $days = array_values(array_filter($stats['daily'] ?? [], function ($day) use ($period) {
            return $period['key'] === 'today' || $day['date'] >= $period['from'];
        }));
        if ($period['key'] === 'today') $days = array_slice($days, -7);

        foreach (clarifio_stats_kpis() as $key => $kpi) {
            $value = clarifio_stat_value($period['totals'], $kpi);
            $previous = clarifio_stat_value($period['previous'], $kpi);
            $change = $with_change ? clarifio_stats_change($value, $previous, $kpi[3]) : null;
            $view[$period['key']][$key] = [
                'value'      => clarifio_format_stat($value, $kpi[3], $currency),
                'tone'       => $value < 0 ? 'loss' : ($key === 'net_profit' && $value > 0 ? 'profit' : ''),
                'change'     => $change === null ? '' : $change[0],
                'changeTone' => $change === null ? '' : $change[1],
                'compare'    => sprintf(clarifio_stats_compare_label($period['key']), clarifio_format_stat($previous, $kpi[3], $currency)),
                'trend'      => array_map(function ($day) use ($key) { return clarifio_stats_day_value($day, $key); }, $days),
            ];
        }
    }
    return $view;
}

function clarifio_stats_compare_label($period) {
    switch ($period) {
        /* translators: %s: amount or number of the earlier period */
        case 'today': return __('Yesterday: %s', 'clarifio-connector');
        /* translators: %s: amount or number of the earlier period */
        case 'last_7': return __('Previous 7 days: %s', 'clarifio-connector');
        /* translators: %s: amount or number of the earlier period */
        default: return __('Same days last month: %s', 'clarifio-connector');
    }
}

// Null όταν το μέγεθος δεν ορίζεται: χωρίς παραγγελίες δεν υπάρχει μέση αξία, χωρίς έσοδα δεν υπάρχει περιθώριο
function clarifio_stat_value($totals, $kpi) {
    $needs = ['margin' => 'revenue', 'averageOrderValue' => 'orders', 'profitPerOrder' => 'orders'][$kpi[2]] ?? null;
    return $needs && !(float) $totals[$needs] ? null : (float) $totals[$kpi[2]];
}

// [κείμενο, τόνος] ή null όταν η σύγκριση δεν έχει νόημα (μηδενική ή ζημιογόνα προηγούμενη περίοδος)
function clarifio_stats_change($value, $previous, $format) {
    if ($value === null || $previous === null || $previous <= 0) return null;
    // Το περιθώριο είναι ήδη ποσοστό: η διαφορά του δίνεται σε μονάδες και όχι σε ποσοστό του ποσοστού
    $change = round($format === 'percent' ? $value - $previous : ($value - $previous) / $previous * 100, 1);
    $number = ($change > 0 ? '+' : ($change < 0 ? '−' : '')) . number_format_i18n(abs($change), 1);
    /* translators: %s: difference in percentage points, e.g. +2.5 */
    $text = $format === 'percent' ? sprintf(__('%s points', 'clarifio-connector'), $number) : $number . '%';
    return [$text, $change > 0 ? 'up' : ($change < 0 ? 'down' : '')];
}

function clarifio_stats_day_value($day, $key) {
    $orders = (int) $day['orders'];
    $revenue = (float) $day['revenue'];
    $profit = (float) $day['netProfit'];
    switch ($key) {
        case 'net_profit': return $profit;
        case 'revenue': return $revenue;
        case 'orders': return $orders;
        case 'margin': return $revenue ? $profit / $revenue * 100 : 0;
        case 'order_value': return $orders ? $revenue / $orders : 0;
        default: return $orders ? $profit / $orders : 0;
    }
}

function clarifio_format_stat($value, $format, $currency) {
    if ($value === null) return '–';
    if ($format === 'count') return number_format_i18n($value);
    if ($format === 'percent') return number_format_i18n($value, 1) . '%';
    return html_entity_decode(wp_strip_all_tags(wc_price($value, ['currency' => $currency])), ENT_QUOTES, 'UTF-8');
}
