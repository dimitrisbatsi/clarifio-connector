<?php
/**
 * Plugin Name: Clarif.io Connector
 * Description: Connects WooCommerce to Clarif.io to calculate net profit.
 * Version: 1.18.0
 * Text Domain: clarifio-connector
 * Domain Path: /languages
 * Author: Clarif.io Team
 * Author URI: https://www.clarif.io
 * 
 */

if ( ! defined( 'ABSPATH' ) ) exit; // Ασφάλεια

require 'plugin-update-checker/plugin-update-checker.php';
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

// 1. Δηλώνεις το URL του GitHub Repository σου
$myUpdateChecker = PucFactory::buildUpdateChecker(
    'https://github.com/dimitrisbatsi/clarifio-connector',
    __FILE__,
    'clarifio-connector'
);

// ΣΗΜΑΝΤΙΚΟ: ΔΕΝ βάζουμε πλέον GitHub token εδώ -- οτιδήποτε μπει σε αυτό το αρχείο
// στέλνεται σε κάθε πελάτη που εγκαθιστά το plugin, άρα ΔΕΝ μπορεί ποτέ να μείνει μυστικό.
// Το repo www.github.com/dimitrisbatsi/clarifio-connector πρέπει να είναι PUBLIC για να
// δουλεύουν τα auto-updates χωρίς authentication.

// 2. (Προαιρετικό) Του λες να κοιτάει τα "Releases" στο GitHub και όχι τα απλά commits
// Αυτό προστατεύει τους πελάτες από το να πάρουν ημιτελή κώδικα.
$myUpdateChecker->getVcsApi()->enableReleaseAssets();

define( 'CLARIFIO_VERSION', '1.18.0' );
define( 'CLARIFIO_PLUGIN_FILE', __FILE__ );
// Μπορεί να οριστεί στο wp-config.php για δοκιμές με άλλο API
if ( ! defined( 'CLARIFIO_API_BASE_URL' ) ) define( 'CLARIFIO_API_BASE_URL', 'https://api.clarif.io' );

require __DIR__ . '/includes/admin-page.php';
require __DIR__ . '/includes/stats.php';

// Μεταφράσεις: τα αγγλικά είναι η γλώσσα του κώδικα, τα ελληνικά ζουν στο /languages (clarifio-connector-el.mo).
add_action('init', function () {
    load_plugin_textdomain('clarifio-connector', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

// Σύνδεσμος προς το app με τη γλώσσα του admin (?lang=), ώστε να ανοίγει στην ίδια γλώσσα.
function clarifio_app_url($path = '/') {
    $locale = get_user_locale();
    $lang = strpos($locale, 'el') === 0 ? 'el' : (strpos($locale, 'de') === 0 ? 'de' : 'en');
    $path = '/' . ltrim($path, '/');
    $separator = strpos($path, '?') === false ? '?' : '&';
    return 'https://app.clarif.io' . $path . $separator . 'lang=' . $lang;
}

// Δηλώνουμε συμβατότητα με το HPOS (High-Performance Order Storage) του WooCommerce.
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

// ==========================================
// 0. ΕΛΕΓΧΟΣ ΕΞΑΡΤΗΣΕΩΝ (WOOCOMMERCE)
// ==========================================
add_action('plugins_loaded', 'clarifio_check_dependencies');
function clarifio_check_dependencies() {
    // Αν δεν υπάρχει το WooCommerce, σταματάμε την εκτέλεση του υπόλοιπου κώδικα
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', 'clarifio_missing_wc_notice');
        return; 
    }
    
    // Αν υπάρχει, φορτώνουμε κανονικά το plugin!
    clarifio_init_plugin();
}

function clarifio_missing_wc_notice() {
    echo '<div class="error"><p>' . wp_kses_post(__('<strong>Clarif.io Connector:</strong> The plugin requires <strong>WooCommerce</strong> to be installed and activated.', 'clarifio-connector')) . '</p></div>';
}

// ==========================================
// 1. ΑΡΧΙΚΟΠΟΙΗΣΗ PLUGIN (Τρέχει μόνο αν υπάρχει το WC)
// ==========================================
function clarifio_init_plugin() {
    add_action('admin_menu', 'clarifio_register_settings_page');
    add_action('admin_enqueue_scripts', 'clarifio_enqueue_page_assets');
    clarifio_init_stats();
    add_action('admin_notices', 'clarifio_display_expired_notice');
    // add_action('woocommerce_order_status_completed', 'clarifio_send_order_to_api', 10, 1);
    add_action('woocommerce_order_status_changed', 'clarifio_trigger_order_webhook', 10, 4);
    add_action('woocommerce_order_partially_refunded', 'clarifio_trigger_partial_refund_sync', 10, 1);
    add_action('woocommerce_refund_deleted', 'clarifio_trigger_refund_deleted_sync', 10, 2);
    add_action('woocommerce_product_options_pricing', 'clarifio_add_cost_field');
    add_action('woocommerce_process_product_meta', 'clarifio_save_cost_field');
    add_action('wp_ajax_clarifio_sync_products', 'clarifio_handle_sync');
    add_action('woocommerce_update_product', 'clarifio_sync_single_product_on_save', 10, 1);
    add_action('woocommerce_new_product', 'clarifio_sync_single_product_on_save', 10, 1);
    // Το 'woocommerce_update_product' ΔΕΝ πυροδοτείται όταν αποθηκεύεται μεμονωμένη
    // παραλλαγή (variation) -- χρειάζεται ξεχωριστό hook.
    add_action('woocommerce_save_product_variation', 'clarifio_sync_single_product_on_save', 10, 1);
    add_action('wp_ajax_clarifio_get_orders_for_sync', 'clarifio_ajax_get_orders_for_sync');
    add_action('wp_ajax_clarifio_process_order_chunk', 'clarifio_ajax_process_order_chunk');
    // Background jobs (Action Scheduler) για το live sync παραγγελιών/προϊόντων
    add_action('clarifio_process_order_sync', 'clarifio_run_order_sync', 10, 2);
    add_action('clarifio_process_product_sync', 'clarifio_run_product_sync', 10, 1);
    // Παύση συγχρονισμού: έλεγχος πότε επανέρχεται η πρόσβαση και αποστολή όσων χάθηκαν στο μεταξύ
    add_action('clarifio_check_access', 'clarifio_run_access_check');
    add_action('clarifio_catch_up', 'clarifio_run_catch_up', 10, 1);
}

function clarifio_display_expired_notice() {
    if ( get_option( 'clarifio_subscription_expired' ) === 'yes' ) {
        echo '<div class="notice notice-error"><p><strong>Clarif.io:</strong> ' . esc_html(clarifio_pause_reason()) . ' ' . esc_html__('Orders you miss are sent automatically once syncing resumes.', 'clarifio-connector')
            . ' <a href="' . esc_url(clarifio_app_url('/account/billing')) . '" target="_blank">' . esc_html__('Open billing', 'clarifio-connector') . '</a></p></div>';
    }
}

// ==========================================
// 2. ΔΗΜΙΟΥΡΓΙΑ ΜΕΝΟΥ
// ==========================================
function clarifio_register_settings_page() {
    // Το SVG σου καθαρισμένο από το φόντο
    $icon_base64 = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9Ii0zNy4yMyAwIDk2OS42IDk2OS42Ij48cGF0aCBmaWxsPSJibGFjayIgZD0iTTI5Ny40OSw0ODkuNjhjMCw0Ni4yNS0zNy40OSw4My43My04My43Myw4My43M3MtODMuNzMtMzcuNDktODMuNzMtODMuNzMsMzcuNDktODMuNzMsODMuNzMtODMuNzMsODMuNzMsMzcuNDksODMuNzMsODMuNzNaTTI3My4xNiw1ODcuMDFjLTM3LjU1LDAtNjcuOTksMzEuNC02Ny45OSw3MC4xNHMzMC40NCw3MC4xNCw2Ny45OSw3MC4xNCw2Ny45OS0zMS40LDY3Ljk5LTcwLjE0LTMwLjQ0LTcwLjE0LTY3Ljk5LTcwLjE0Wk0zOTkuMDUsNzA1LjFjLTMyLjM4LDAtNTguNjIsMjcuMDgtNTguNjIsNjAuNDdzMjYuMjUsNjAuNDcsNTguNjIsNjAuNDcsNTguNjItMjcuMDgsNTguNjItNjAuNDctMjYuMjUtNjAuNDctNTguNjItNjAuNDdaTTU0MC4xLDc1My4yYy0yMy43MiwwLTQyLjk0LDE5LjgzLTQyLjk0LDQ0LjNzMTkuMjMsNDQuMyw0Mi45NCw0NC4zLDQyLjk0LTE5LjgzLDQyLjk0LTQ0LjMtMTkuMjMtNDQuMy00Mi45NC00NC4zWk02NjMuNjksNzM5LjQ1Yy0xNi40OCwwLTI5LjgzLDEzLjc4LTI5LjgzLDMwLjc3czEzLjM2LDMwLjc3LDI5LjgzLDMwLjc3LDI5LjgzLTEzLjc4LDI5LjgzLTMwLjc3LTEzLjM2LTMwLjc3LTI5LjgzLTMwLjc3Wk03NDkuODgsNjc4LjYyYy0xMS4xMSwwLTIwLjEyLDkuMjktMjAuMTIsMjAuNzVzOS4wMSwyMC43NSwyMC4xMiwyMC43NSwyMC4xMi05LjI5LDIwLjEyLTIwLjc1LTkuMDEtMjAuNzUtMjAuMTItMjAuNzVaTTg2Ni44MSw3NTEuMjdjLTkuMjksMC0xNi44Miw3Ljc3LTE2LjgyLDE3LjM1czcuNTMsMTcuMzUsMTYuODIsMTcuMzUsMTYuODItNy43NywxNi44Mi0xNy4zNS03LjUzLTE3LjM1LTE2LjgyLTE3LjM1Wk03NjEuMDEsNzYyLjQ4Yy05LjI5LDAtMTYuODIsNy43Ny0xNi44MiwxNy4zNXM3LjUzLDE3LjM1LDE2LjgyLDE3LjM1LDE2LjgyLTcuNzcsMTYuODItMTcuMzUtNy41My0xNy4zNS0xNi44Mi0xNy4zNVpNODQ0LjM5LDY0Ni45MWMtOS4yOSwwLTE2LjgyLDcuNzctMTYuODIsMTcuMzVzNy41MywxNy4zNSwxNi44MiwxNy4zNSwxNi44Mi03Ljc3LDE2LjgyLTE3LjM1LTcuNTMtMTcuMzUtMTYuODItMTcuMzVaTTYxNS44NSw4MjcuMjRjLTExLjUzLDAtMjAuODcsOS40My0yMC44NywyMS4wNnM5LjM1LDIxLjA2LDIwLjg3LDIxLjA2LDIwLjg3LTkuNDMsMjAuODctMjEuMDYtOS4zNS0yMS4wNi0yMC44Ny0yMS4wNlpNNDY1LjU1LDgyOS4xNWMtMTIuMzEsMC0yMi4yOSwxMC4wNy0yMi4yOSwyMi40OXM5Ljk4LDIyLjQ5LDIyLjI5LDIyLjQ5LDIyLjI5LTEwLjA3LDIyLjI5LTIyLjQ5LTkuOTgtMjIuNDktMjIuMjktMjIuNDlaTTI5NC4yNyw3NDUuMTdjLTE0LjE0LDAtMjUuNiwxMS41Ni0yNS42LDI1LjgzczExLjQ2LDI1LjgzLDI1LjYsMjUuODMsMjUuNi0xMS41NiwyNS42LTI1LjgzLTExLjQ2LTI1LjgzLTI1LjYtMjUuODNaTTE3My4zNCw1ODcuNzdjLTExLjM5LDAtMjAuNjEsOS4zMS0yMC42MSwyMC44czkuMjMsMjAuOCwyMC42MSwyMC44LDIwLjYxLTkuMzEsMjAuNjEtMjAuOC05LjIzLTIwLjgtMjAuNjEtMjAuOFpNNzc2LjksODI3LjI0Yy0xMi45OCwwLTIzLjUsMTAuNjEtMjMuNSwyMy43MXMxMC41MiwyMy43MSwyMy41LDIzLjcxLDIzLjUtMTAuNjEsMjMuNS0yMy43MS0xMC41Mi0yMy43MS0yMy41LTIzLjcxWk02NjMuODIsODc4LjI1Yy0xNi45MiwwLTMwLjYzLDEzLjg0LTMwLjYzLDMwLjlzMTMuNzIsMzAuOSwzMC42MywzMC45LDMwLjYzLTEzLjg0LDMwLjYzLTMwLjktMTMuNzItMzAuOS0zMC42My0zMC45Wk01MzUuNDcsODk1LjQ3Yy0yMC4yOSwwLTM2Ljc0LDE2LjU5LTM2Ljc0LDM3LjA3czE2LjQ1LDM3LjA3LDM2Ljc0LDM3LjA3LDM2Ljc0LTE2LjU5LDM2Ljc0LTM3LjA3LTE2LjQ1LTM3LjA3LTM2Ljc0LTM3LjA3Wk00MDAuOTMsODcyLjU2Yy0yMy42OSwwLTQyLjg5LDE5LjM3LTQyLjg5LDQzLjI3czE5LjIsNDMuMjcsNDIuODksNDMuMjcsNDIuODktMTkuMzcsNDIuODktNDMuMjctMTkuMi00My4yNy00Mi44OS00My4yN1pNMjczLjA2LDgxNC41M2MtMjUuMTYsMC00NS41NSwyMC41Ny00NS41NSw0NS45NXMyMC4zOSw0NS45NSw0NS41NSw0NS45NSw0NS41NS0yMC41Nyw0NS41NS00NS45NS0yMC4zOS00NS45NS00NS41NS00NS45NVpNMTY1LjIzLDcxMy45M2MtMjguNTEsMC01MS42MywyMy4zMi01MS42Myw1Mi4wOHMyMy4xMSw1Mi4wOCw1MS42Myw1Mi4wOCw1MS42My0yMy4zMiw1MS42My01Mi4wOC0yMy4xMS01Mi4wOC01MS42My01Mi4wOFpNODkuODQsNTgyLjY1Yy0zMC4xMiwwLTU0LjU0LDI0LjYzLTU0LjU0LDU1LjAyczI0LjQyLDU1LjAyLDU0LjU0LDU1LjAyLDU0LjU0LTI0LjYzLDU0LjU0LTU1LjAyLTI0LjQyLTU1LjAyLTU0LjU0LTU1LjAyWk01NC41NCw0MzMuMzFjLTMwLjEyLDAtNTQuNTQsMjQuNjMtNTQuNTQsNTUuMDJzMjQuNDIsNTUuMDIsNTQuNTQsNTUuMDIsNTQuNTQtMjQuNjMsNTQuNTQtNTUuMDItMjQuNDItNTUuMDItNTQuNTQtNTUuMDJaTTMzNi4wNiwzNDAuNjhjMTIuMTQtMzYuNzMtNi43Ny03Ni4wMS00Mi4yMy04Ny43My0zNS40Ni0xMS43Mi03NC4wNSw4LjU2LTg2LjE5LDQ1LjI5LTEyLjE0LDM2LjczLDYuNzcsNzYuMDEsNDIuMjMsODcuNzMsMzUuNDYsMTEuNzIsNzQuMDUtOC41Niw4Ni4xOS00NS4yOVpNNDUxLjExLDIyOC4wN2MxMC40Ny0zMS42Ny01Ljg0LTY1LjU0LTM2LjQxLTc1LjY0LTMwLjU4LTEwLjExLTYzLjg1LDcuMzgtNzQuMzIsMzkuMDUtMTAuNDcsMzEuNjcsNS44NCw2NS41NCwzNi40MSw3NS42NCwzMC41OCwxMC4xMSw2My44NS03LjM4LDc0LjMyLTM5LjA1Wk01NzguNDQsMTg5LjY5YzcuNjctMjMuMi00LjI3LTQ4LjAxLTI2LjY3LTU1LjQxLTIyLjQtNy40LTQ2Ljc3LDUuNC01NC40NCwyOC42LTcuNjcsMjMuMiw0LjI3LDQ4LjAxLDI2LjY3LDU1LjQxLDIyLjQsNy40LDQ2Ljc3LTUuNCw1NC40NC0yOC42Wk02OTAuNzgsMjE0Ljk4YzUuMzMtMTYuMTItMi45Ny0zMy4zNS0xOC41My0zOC40OS0xNS41Ni01LjE0LTMyLjQ5LDMuNzUtMzcuODIsMTkuODctNS4zMywxNi4xMiwyLjk3LDMzLjM1LDE4LjUzLDM4LjQ5LDE1LjU2LDUuMTQsMzIuNDktMy43NSwzNy44Mi0xOS44N1pNNzY5LjM0LDI4Ni4zNGMzLjU5LTEwLjg3LTItMjIuNDktMTIuNS0yNS45Ni0xMC40OS0zLjQ3LTIxLjkxLDIuNTMtMjUuNTEsMTMuNC0zLjU5LDEwLjg3LDIsMjIuNDksMTIuNSwyNS45NnMyMS45MS0yLjUzLDI1LjUxLTEzLjRaTTg1My4yNywzMTEuOTZjMy05LjA5LTEuNjctMTguOC0xMC40NS0yMS43LTguNzctMi45LTE4LjMyLDIuMTItMjEuMzIsMTEuMi0zLDkuMDksMS42NywxOC44LDEwLjQ1LDIxLjcsOC43NywyLjksMTguMzItMi4xMiwyMS4zMi0xMS4yWk03NjcuODUsMjAwLjk0YzMtOS4wOS0xLjY3LTE4LjgtMTAuNDUtMjEuNy04Ljc3LTIuOS0xOC4zMiwyLjEyLTIxLjMyLDExLjItMyw5LjA5LDEuNjcsMTguOCwxMC40NSwyMS43LDguNzcsMi45LDE4LjMyLTIuMTIsMjEuMzItMTEuMlpNNjM4LjYxLDEzNS43MmMzLjY0LTExLjAzLTIuMjMtMjIuODktMTMuMTEtMjYuNDgtMTAuODktMy42LTIyLjY3LDIuNDMtMjYuMzEsMTMuNDUtMy42NCwxMS4wMywyLjIzLDIyLjg5LDEzLjExLDI2LjQ4LDEwLjg5LDMuNiwyMi42Ny0yLjQzLDI2LjMxLTEzLjQ1Wk00ODcuMiwxMzEuMDRjMy44OS0xMS43OC0yLjM4LTI0LjQ0LTE0LjAxLTI4LjI4LTExLjYzLTMuODQtMjQuMjEsMi41OS0yOC4xLDE0LjM3LTMuODksMTEuNzgsMi4zOCwyNC40NCwxNC4wMSwyOC4yOCwxMS42MywzLjg0LDI0LjIxLTIuNTksMjguMS0xNC4zN1pNMzE3LjMsMjEyLjExYzQuNDctMTMuNTMtMi43My0yOC4wNy0xNi4wOS0zMi40OS0xMy4zNS00LjQxLTI3LjgsMi45OC0zMi4yNywxNi41LTQuNDcsMTMuNTMsMi43MywyOC4wNywxNi4wOSwzMi40OSwxMy4zNSw0LjQxLDI3LjgtMi45OCwzMi4yNy0xNi41Wk0xOTQuNzEsMzcwLjg2YzMuNi0xMC44OS0yLjItMjIuNi0xMi45NS0yNi4xNi0xMC43NS0zLjU1LTIyLjM5LDIuNC0yNS45OSwxMy4yOS0zLjYsMTAuODksMi4yLDIyLjYsMTIuOTUsMjYuMTYsMTAuNzUsMy41NSwyMi4zOS0yLjQsMjUuOTktMTMuMjlaTTg5My45MywyMTguMDNjNC4xLTEyLjQyLTIuNTEtMjUuNzYtMTQuNzYtMjkuODEtMTIuMjYtNC4wNS0yNS41MiwyLjczLTI5LjYyLDE1LjE1LTQuMSwxMi40MiwyLjUxLDI1Ljc2LDE0Ljc2LDI5LjgxLDEyLjI2LDQuMDUsMjUuNTItMi43MywyOS42Mi0xNS4xNVpNODA5LjksMTMyLjUzYzUuMzUtMTYuMTktMy4yNy0zMy41OS0xOS4yNS0zOC44Ny0xNS45OC01LjI4LTMzLjI3LDMuNTYtMzguNjIsMTkuNzUtNS4zNSwxNi4xOSwzLjI3LDMzLjU5LDE5LjI1LDM4Ljg3LDE1Ljk4LDUuMjgsMzMuMjctMy41NiwzOC42Mi0xOS43NVpNNzEyLjUxLDgwLjhjNi40Mi0xOS40MS0zLjkyLTQwLjI4LTIzLjA4LTQ2LjYyLTE5LjE2LTYuMzMtMzkuOSw0LjI3LTQ2LjMxLDIzLjY4LTYuNDIsMTkuNDEsMy45Miw0MC4yOCwyMy4wOCw0Ni42MiwxOS4xNiw2LjMzLDM5LjktNC4yNyw0Ni4zMS0yMy42OFpNNTg2LjAyLDU2LjU2YzcuNDktMjIuNjYtNC41Ny00Ny4wMi0yNi45NC01NC40Mi0yMi4zNy03LjM5LTQ2LjU4LDQuOTgtNTQuMDYsMjcuNjRzNC41Nyw0Ny4wMiwyNi45NCw1NC40MmMyMi4zNyw3LjM5LDQ2LjU4LTQuOTgsNTQuMDYtMjcuNjRaTTQ1MC40Myw2OS45NmM3Ljk1LTI0LjA3LTQuODYtNDkuOTQtMjguNjItNTcuNzktMjMuNzYtNy44NS00OS40Nyw1LjI5LTU3LjQyLDI5LjM2LTcuOTUsMjQuMDcsNC44Niw0OS45NCwyOC42Miw1Ny43OSwyMy43Niw3Ljg1LDQ5LjQ3LTUuMjksNTcuNDItMjkuMzZaTTMyNC43MiwxMjcuNzljOS4wMS0yNy4yOC01LjUxLTU2LjYtMzIuNDQtNjUuNS0yNi45My04LjktNTYuMDcsNi02NS4wOCwzMy4yOC05LjAxLDI3LjI4LDUuNTEsNTYuNiwzMi40NCw2NS41LDI2LjkzLDguOSw1Ni4wNy02LDY1LjA4LTMzLjI4Wk0yMTYuMDYsMjI2Ljg4YzkuNTItMjguODEtNS44Mi01OS43OS0zNC4yNi02OS4yLTI4LjQ1LTkuNC01OS4yMiw2LjM0LTY4Ljc1LDM1LjE1LTkuNTIsMjguODEsNS44Miw1OS43OSwzNC4yNiw2OS4yLDI4LjQ1LDkuNCw1OS4yMi02LjM0LDY4Ljc1LTM1LjE1Wk0xMzUuOTEsMzU3LjQ4YzkuNTItMjguODEtNS44Mi01OS43OS0zNC4yNi02OS4yLTI4LjQ1LTkuNC01OS4yMiw2LjM0LTY4Ljc1LDM1LjE1LTkuNTIsMjguODEsNS44Miw1OS43OSwzNC4yNiw2OS4yczU5LjIyLTYuMzQsNjguNzUtMzUuMTVaIi8+PC9zdmc+';

    add_menu_page(
        'Clarif.io Dashboard', 
        'Clarif.io', 
        'manage_woocommerce', 
        'clarifio-settings', 
        'clarifio_settings_html', 
        $icon_base64, 
        56
    );
}

// ==========================================
// ΥΠΟΛΟΙΠΕΣ ΣΥΝΑΡΤΗΣΕΙΣ (Events, Sync, Log)
// ==========================================

// Κεντρική κλήση προς το Clarif.io API. Είναι ΠΑΝΤΑ blocking, ώστε να καταγράφεται η πραγματική
// απάντηση (κωδικός + body). Το προηγούμενο fire-and-forget έκρυβε κάθε σφάλμα (401/402/403/500)
// και δεν άφηνε κανένα ίχνος στα logs.
function clarifio_api_post($path, $payload, $timeout = 15) {
    $response = wp_remote_post(CLARIFIO_API_BASE_URL . $path, [
        'headers'   => ['Content-Type' => 'application/json', 'X-Clarifio-ApiKey' => get_option('clarifio_api_key'), 'X-Clarifio-Store-Url' => home_url()],
        'body'      => wp_json_encode($payload),
        'timeout'   => $timeout,
        'sslverify' => true
    ]);

    // Το handshake επιτρέπεται και σε παύση, οπότε η επιτυχία του δεν λέει τίποτα για την πρόσβαση
    if ($path !== '/api/v1/Stores/handshake') clarifio_check_api_response_for_expiration($response);

    if (is_wp_error($response)) {
        return ['code' => 0, 'body' => $response->get_error_message(), 'ok' => false];
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $ok = $code >= 200 && $code < 300;
    if ($ok && strpos($path, '/api/v1/webhook/') === 0) clarifio_forget_stats();
    return ['code' => $code, 'body' => wp_remote_retrieve_body($response), 'ok' => $ok];
}

// Αναγνώσιμο μήνυμα σφάλματος από το αποτέλεσμα του clarifio_api_post().
function clarifio_api_error_message($result) {
    $decoded = json_decode($result['body'], true);
    if (is_array($decoded)) {
        // Συμβόλαιο API: { code, message, params }. Ο κωδικός μεταφράζεται στη γλώσσα του admin,
        // το message (αγγλικό) μένει ως fallback για κωδικούς που δεν γνωρίζει αυτή η έκδοση.
        if (!empty($decoded['code']) && is_string($decoded['code'])) {
            $params = isset($decoded['params']) && is_array($decoded['params']) ? $decoded['params'] : [];
            $translated = clarifio_translate_api_code($decoded['code'], $params);
            if ($translated !== null) return $translated;
        }
        foreach (['message', 'Message', 'title'] as $key) {
            if (!empty($decoded[$key]) && is_string($decoded[$key])) return $decoded[$key];
        }
    }

    $body = trim((string) $result['body']);
    if ($body !== '') return mb_substr($body, 0, 300);

    return $result['code'] ? 'HTTP ' . $result['code'] : __('Could not reach Clarif.io', 'clarifio-connector');
}

// Κωδικός σφάλματος του API -> μεταφρασμένο μήνυμα (null αν ο κωδικός δεν είναι γνωστός).
function clarifio_translate_api_code($code, $params = []) {
    switch ($code) {
        case 'ORIGIN_MISMATCH': return __('Origin mismatch: this API key does not belong to this domain.', 'clarifio-connector');
        case 'SUBSCRIPTION_EXPIRED': return __('Your subscription has expired. Please upgrade your plan.', 'clarifio-connector');
        case 'BILLING_HOLD': return __('Syncing is paused because of an unpaid charge. Pay it in Clarif.io to resume.', 'clarifio-connector');
        case 'STORE_INACTIVE': return __('This store is not active on your plan. Activate it in Clarif.io to resume syncing.', 'clarifio-connector');
        case 'ACCOUNT_SUSPENDED': return __('Your Clarif.io account is suspended. Please contact support.', 'clarifio-connector');
        case 'TRIAL_EXPIRED': return __('Your 14-day trial has ended.', 'clarifio-connector');
        case 'TRIAL_ORDER_LIMIT_REACHED': return __('Your trial limit (500 orders) has been reached.', 'clarifio-connector');
        case 'TRIAL_ORDER_LIMIT_WOULD_BE_EXCEEDED': return __('Your trial limit would be exceeded. Please upgrade.', 'clarifio-connector');
        case 'MONTHLY_ORDER_LIMIT_REACHED': return __('You have reached your monthly order limit.', 'clarifio-connector');
        case 'MULTIPLE_CURRENCIES': return __('Some orders of this store are in another currency, so no total can be shown.', 'clarifio-connector');
        case 'STORE_NOT_FOUND': return __('Store not found.', 'clarifio-connector');
        case 'UNEXPECTED_ERROR': return __('An unexpected error occurred. Please try again.', 'clarifio-connector');
        case 'CURRENCY_NOT_SUPPORTED': return __('The currency of this order cannot be converted automatically.', 'clarifio-connector');
        case 'EXCHANGE_RATE_UNAVAILABLE': return __('Exchange rates are temporarily unavailable. Please try again later.', 'clarifio-connector');
        case 'PRODUCT_LIMIT_REACHED': return sprintf(__('You have reached the limit of %d products. Please upgrade your plan.', 'clarifio-connector'), (int) ($params['limit'] ?? 0));
        case 'PRODUCT_SYNC_LIMIT_EXCEEDED': return sprintf(__('Sync failed. You exceed the limit of %d products.', 'clarifio-connector'), (int) ($params['limit'] ?? 0));
    }
    return null;
}

// Handshake: δηλώνει στο Clarif.io το νόμισμα και τη χώρα του WooCommerce. Το νόμισμα του καταστήματος
// ορίζεται μόνο από εδώ (δεν το δηλώνει ο χρήστης). Στέλνεται ξανά μόνο όταν αλλάξουν τα στοιχεία
// (ή κάθε 12 ώρες), ώστε να μη χτυπάμε το API σε κάθε άνοιγμα της οθόνης.
function clarifio_send_handshake($force = false) {
    if (!get_option('clarifio_api_key')) return;

    $currency = get_woocommerce_currency();
    $country  = get_option('woocommerce_default_country', '');
    $signature = md5(get_option('clarifio_api_key') . '|' . $currency . '|' . $country);

    if (!$force && get_transient('clarifio_handshake_' . $signature)) return;

    $result = clarifio_api_post('/api/v1/Stores/handshake', ['currency' => $currency, 'country' => $country], 10);
    clarifio_log_event('Store Handshake (' . $currency . ', ' . ($country ?: '-') . ')', wp_json_encode(['currency' => $currency, 'country' => $country]), $result['code'], $result['body']);

    if ($result['ok']) set_transient('clarifio_handshake_' . $signature, 1, 12 * HOUR_IN_SECONDS);
}

function clarifio_pretty_json($text) {
    $decoded = json_decode((string) $text, true);
    if (is_array($decoded)) {
        return wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return (string) $text;
}

function clarifio_build_order_payload($order) {
    $items = [];
    foreach ($order->get_items() as $item_id => $item) {
        $product = $item->get_product();
        $items[] = [
            'sku' => clarifio_get_valid_sku($product),
            'quantity' => (int) $item->get_quantity(),
            'totalPrice' => (float) $item->get_total(),
            // Μερικές επιστροφές για αυτό το είδος (το WooCommerce δίνει τα τεμάχια ως αρνητικό αριθμό, το ποσό χωρίς ΦΠΑ)
            'refundedQuantity' => (int) abs($order->get_qty_refunded_for_item($item_id)),
            'refundedTotal' => (float) abs($order->get_total_refunded_for_item($item_id))
        ];
    }

    // --- ΕΞΑΓΩΓΗ ΣΤΟΙΧΕΙΩΝ ΠΕΛΑΤΗ ---
    $woo_customer_id = $order->get_customer_id();
    $customer_role = 'guest'; // Προεπιλογή για μη εγγεγραμμένους

    if ($woo_customer_id > 0) {
        $user = get_userdata($woo_customer_id);
        $customer_role = ($user && !empty($user->roles)) ? $user->roles[0] : 'customer'; // π.χ. 'customer', 'wholesale_customer' κτλ.
    }

    $created = $order->get_date_created();

    return [
        'orderId' => (int) $order->get_id(),
        // Στέλνουμε πραγματικό UTC timestamp. Πριν, η ώρα του site (π.χ. Ελλάδα, UTC+2/+3) μαρκαριζόταν
        // λανθασμένα ως UTC και οι παραγγελίες γύρω από τα μεσάνυχτα έπεφταν σε λάθος ημέρα.
        'orderDate' => $created ? gmdate('Y-m-d\TH:i:s\Z', $created->getTimestamp()) : null,
        'total' => (float) $order->get_total(),
        // Συνολικό ΦΠΑ (προϊόντα + μεταφορικά): το Clarif.io το αφαιρεί από τον τζίρο και το κέρδος.
        'totalTax' => (float) $order->get_total_tax(),
        'shipping' => (float) $order->get_shipping_total(),
        'status' => $order->get_status(),
        // Επιστροφές χρημάτων με ΦΠΑ και το ΦΠΑ τους, ώστε το Clarif.io να τις αφαιρεί από τζίρο και κέρδος.
        'refundedTotal' => (float) $order->get_total_refunded(),
        'refundedTax' => (float) $order->get_total_tax_refunded(),
        // Μια ακυρωμένη παραγγελία που δεν πληρώθηκε ποτέ δεν κόστισε μεταφορικά ή προμήθειες.
        'paid' => $order->get_date_paid() !== null,
        'currency' => $order->get_currency(),
        // Βασικό νόμισμα του καταστήματος. Αν ο πελάτης πλήρωσε σε άλλο νόμισμα (multi-currency), το Clarif.io
        // μετατρέπει την παραγγελία στο βασικό πριν υπολογίσει το κέρδος.
        'baseCurrency' => get_woocommerce_currency(),
        // Αν ένα multi-currency plugin αποθηκεύει την ισοτιμία στην παραγγελία, μπορεί να τη δώσει μέσω του φίλτρου
        // (ποσό παραγγελίας * ισοτιμία = ποσό στο βασικό νόμισμα). Αλλιώς χρησιμοποιείται η ισοτιμία της ΕΚΤ της ημέρας.
        'exchangeRate' => apply_filters('clarifio_order_exchange_rate', null, $order),
        'paymentMethod' => $order->get_payment_method(),
        // Ο τίτλος (π.χ. "TWINT") βοηθά το Clarif.io να αναγνωρίσει τη μέθοδο όταν το id της πύλης δεν το δείχνει.
        'paymentMethodTitle' => wp_strip_all_tags($order->get_payment_method_title()),
        'customerEmail' => $order->get_billing_email(),
        'customerFirstName' => $order->get_billing_first_name(),
        'customerLastName' => $order->get_billing_last_name(),
        'customerRole' => $customer_role,
        'wooCustomerId' => $woo_customer_id > 0 ? $woo_customer_id : null,
        'items' => $items
    ];
}

function clarifio_trigger_order_webhook($order_id, $old_status, $new_status, $order) {
    // Στέλνουμε webhook για ΚΑΘΕ αλλαγή status εκτός από τα states όπου η παραγγελία δεν αποτελεί
    // πώληση (δεν έχει οριστικοποιηθεί ή η πληρωμή απέτυχε). Έτσι καλύπτονται αυτόματα και τυχόν
    // custom statuses από πρόσθετα τρίτων (π.χ. shipping/pickup plugins).
    if (!in_array($new_status, clarifio_excluded_order_statuses(), true)) {
        clarifio_queue_order_sync($order_id);
    }
}

// Η μερική επιστροφή δεν αλλάζει status, άρα δεν τη βλέπει το woocommerce_order_status_changed.
// Η πλήρης επιστροφή αλλάζει σε «refunded» και καλύπτεται ήδη από εκεί.
function clarifio_trigger_partial_refund_sync($order_id) {
    clarifio_queue_refunded_order_sync($order_id);
}

// Διαγραφή επιστροφής από τον διαχειριστή: το ποσό ξαναγίνεται έσοδο.
function clarifio_trigger_refund_deleted_sync($refund_id, $order_id) {
    clarifio_queue_refunded_order_sync($order_id);
}

// Παραγγελίες σε κατάσταση που δεν στέλνεται (βλ. clarifio_excluded_order_statuses) μένουν έξω και εδώ.
function clarifio_queue_refunded_order_sync($order_id) {
    $order = wc_get_order($order_id);
    if ($order && !in_array($order->get_status(), clarifio_excluded_order_statuses(), true)) {
        clarifio_queue_order_sync($order_id);
    }
}

function clarifio_excluded_order_statuses() {
    return ['pending', 'checkout-draft', 'failed'];
}

// Το live sync τρέχει στο παρασκήνιο μέσω Action Scheduler (ενσωματωμένο στο WooCommerce): ο πελάτης
// δεν περιμένει την κλήση στο checkout και τα προσωρινά σφάλματα ξαναδοκιμάζονται αυτόματα.
function clarifio_queue_order_sync($order_id, $attempt = 1) {
    if (!get_option('clarifio_api_key')) return;

    if (function_exists('as_enqueue_async_action')) {
        as_enqueue_async_action('clarifio_process_order_sync', [(int) $order_id, (int) $attempt], 'clarifio');
    } else {
        clarifio_run_order_sync($order_id, $attempt);
    }
}

function clarifio_run_order_sync($order_id, $attempt = 1) {
    $order = wc_get_order($order_id);
    if (!($order instanceof WC_Order) || !get_option('clarifio_api_key')) return;

    $payload = clarifio_build_order_payload($order);
    $result = clarifio_api_post('/api/v1/webhook/order-event', $payload);

    clarifio_log_event("Order Webhook (#$order_id, attempt $attempt)", wp_json_encode($payload), $result['code'], $result['body']);

    // Ξαναδοκιμάζουμε μόνο σε σφάλμα δικτύου ή 5xx. Τα 4xx (άκυρο key, λήξη συνδρομής, origin mismatch)
    // δεν θα διορθωθούν μόνα τους, οπότε μένουν στα logs για να τα δει ο χρήστης.
    $retryable = ($result['code'] === 0 || $result['code'] >= 500);
    if ($retryable && $attempt < 4 && function_exists('as_schedule_single_action')) {
        as_schedule_single_action(time() + (60 * pow(2, $attempt)), 'clarifio_process_order_sync', [(int) $order_id, (int) $attempt + 1], 'clarifio');
    }
}

function clarifio_add_cost_field() {
    woocommerce_wp_text_input( array(
        'id'          => '_clarifio_cost',
        'label'       => sprintf(__('Clarif.io Cost (%s)', 'clarifio-connector'), get_woocommerce_currency_symbol()),
        'description' => __('Enter the purchase cost for an accurate profit calculation.', 'clarifio-connector'),
        'desc_tip'    => true,
        'type'        => 'number',
        'custom_attributes' => array( 'step' => '0.01', 'min' => '0' )
    ));
}

function clarifio_save_cost_field( $post_id ) {
    $cost = isset( $_POST['_clarifio_cost'] ) ? sanitize_text_field( $_POST['_clarifio_cost'] ) : '';
    update_post_meta( $post_id, '_clarifio_cost', $cost );
}

// Το κόστος που έγραψε ο έμπορος, ή null όταν θα χρησιμοποιηθεί το προεπιλεγμένο ποσοστό.
function clarifio_get_manual_cost($product) {
    $manual_cost = get_post_meta($product->get_id(), '_clarifio_cost', true);
    return empty($manual_cost) ? null : floatval($manual_cost);
}

function clarifio_get_product_cost($product) {
    $manual_cost = clarifio_get_manual_cost($product);
    if ($manual_cost !== null) return $manual_cost;
    $default_perc = floatval(get_option('clarifio_default_cost_perc', 60)) / 100;
    return clarifio_get_price_ex_tax($product) * $default_perc;
}

// Τιμή χωρίς ΦΠΑ, ανεξάρτητα από το αν το κατάστημα εισάγει τιμές με ή χωρίς ΦΠΑ. Το κόστος αγοράς
// δεν περιέχει ΦΠΑ, οπότε το fallback % πρέπει να εφαρμόζεται στην τιμή προ ΦΠΑ.
function clarifio_get_price_ex_tax($product) {
    if ($product->get_price() === '' || $product->get_price() === null) return 0.0;
    return (float) wc_get_price_excluding_tax($product);
}

function clarifio_get_valid_sku($product) {
    if (!$product) return 'deleted-product';

    $sku = $product->get_sku();

    // Αν το SKU είναι κενό, δημιουργούμε ένα εικονικό βάσει του ID
    if (empty($sku)) {
        return 'WC-' . $product->get_id();
    }

    return $sku;
}

function clarifio_build_product_row($product) {
    return [
        'sku' => clarifio_get_valid_sku($product),
        'name' => $product->get_name(),
        'costPrice' => clarifio_get_product_cost($product),
        'costIsEstimated' => clarifio_get_manual_cost($product) === null,
        'retailPrice' => clarifio_get_price_ex_tax($product)
    ];
}

function clarifio_handle_sync() {
    // 1. Έλεγχος Nonce (CSRF Protection)
    check_ajax_referer('clarifio_ajax_nonce', 'security');

    // 2. Έλεγχος Δικαιωμάτων (Μόνο Admin/Shop Manager)
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(__('Unauthorized access.', 'clarifio-connector'));
    }

    if (!get_option('clarifio_api_key')) wp_send_json_error(__('No API Key has been set.', 'clarifio-connector'));

    $products = wc_get_products(['status' => 'publish', 'limit' => -1, 'return' => 'objects']);
    $payload = [];

    foreach ($products as $product) {
        $payload[] = clarifio_build_product_row($product);

        // Μεταβλητά προϊόντα (π.χ. Μέγεθος/Χρώμα): το wc_get_products() επιστρέφει μόνο το
        // "γονικό" προϊόν, όχι τις παραλλαγές. Χωρίς αυτό, μια παραγγελία για συγκεκριμένη
        // παραλλαγή δεν θα έβρισκε ταίριασμα SKU στον κατάλογο και το κόστος της θα έπεφτε
        // σε 0 -- εμφανίζοντας τεχνητά μεγαλύτερο κέρδος απ' ό,τι πραγματικά υπάρχει.
        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $variation_id) {
                $variation = wc_get_product($variation_id);
                if ($variation) $payload[] = clarifio_build_product_row($variation);
            }
        }
    }

    if (empty($payload)) wp_send_json_error(__('No products found to sync.', 'clarifio-connector'));

    $result = clarifio_api_post('/api/v1/Products/bulk-sync', $payload, 45);

    // Στα logs αποθηκεύουμε σύνοψη (πλήθος + δείγμα) και όχι ολόκληρο τον κατάλογο.
    clarifio_log_event(
        'Product Sync (manual, ' . count($payload) . ' products)',
        wp_json_encode(['count' => count($payload), 'sample' => array_slice($payload, 0, 3)]),
        $result['code'],
        $result['body']
    );

    if ($result['ok']) {
        wp_send_json_success(['message' => sprintf(__('Successfully sent %d products!', 'clarifio-connector'), count($payload))]);
    }

    wp_send_json_error(sprintf(__('The API returned code %1$s: %2$s', 'clarifio-connector'), $result['code'], clarifio_api_error_message($result)));
}

function clarifio_log_event($event_name, $request_body, $response_code, $response_body) {
    $logs = get_option('clarifio_debug_logs', []);
    if (!is_array($logs)) $logs = [];

    $logs[] = [
        'time'     => current_time('mysql'),
        'event'    => $event_name,
        'payload'  => mb_substr((string) $request_body, 0, 6000),
        'code'     => $response_code,
        'response' => mb_substr((string) $response_body, 0, 2000)
    ];

    // autoload=false: τα logs δεν πρέπει να φορτώνονται σε κάθε request του site.
    update_option('clarifio_debug_logs', array_slice($logs, -50), false);
}

// Ενημέρωση προϊόντος: στο παρασκήνιο, με dedupe ώστε πολλαπλά saves του ίδιου προϊόντος
// (π.χ. μεταβολές αποθέματος από παραγγελίες) να μη δημιουργούν δεκάδες κλήσεις.
function clarifio_sync_single_product_on_save($product_id) {
    if (!get_option('clarifio_api_key')) return;

    if (function_exists('as_enqueue_async_action')) {
        $args = [(int) $product_id];
        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action('clarifio_process_product_sync', $args, 'clarifio')) return;
        as_enqueue_async_action('clarifio_process_product_sync', $args, 'clarifio');
    } else {
        clarifio_run_product_sync($product_id);
    }
}

function clarifio_run_product_sync($product_id) {
    $product = wc_get_product($product_id);
    if (!$product || !get_option('clarifio_api_key')) return;

    $row = clarifio_build_product_row($product);
    $result = clarifio_api_post('/api/v1/Products/bulk-sync', [$row]);

    clarifio_log_event("Product Auto-Sync (#$product_id - {$row['sku']})", wp_json_encode([$row]), $result['code'], $result['body']);
}

// ==========================================
// BULK ORDER SYNC LOGIC
// ==========================================

// Βήμα 1: Επιστρέφει μόνο τα IDs για να μην βαρύνει η μνήμη
function clarifio_ajax_get_orders_for_sync() {
    // 1. Έλεγχος Nonce (CSRF Protection)
    check_ajax_referer('clarifio_ajax_nonce', 'security');

    // 2. Έλεγχος Δικαιωμάτων (Μόνο Admin/Shop Manager)
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(__('Unauthorized access.', 'clarifio-connector'));
    }

    // Ίδια λογική με το live sync: όλα τα statuses (και τα custom) εκτός από όσα δεν αποτελούν πώληση.
    $excluded = array_map(function ($s) { return 'wc-' . $s; }, clarifio_excluded_order_statuses());
    $statuses = array_values(array_diff(array_keys(wc_get_order_statuses()), $excluded));

    // Χωρίς ρητό type το WooCommerce επιστρέφει και τις επιστροφές χρημάτων (shop_order_refund) ως ξεχωριστές
    // εγγραφές. Τα ποσά τους στέλνονται ήδη μαζί με την αρχική παραγγελία.
    $orders = wc_get_orders([
        'type'   => 'shop_order',
        'limit'  => -1,
        'status'  => $statuses,
        'return' => 'ids',
        'orderby' => 'date',
        'order' => 'DESC'
    ]);

    wp_send_json_success(['order_ids' => $orders]);
}

// Στέλνει ένα τμήμα παραγγελιών και, αν γίνει δεκτό, τις σημειώνει ως συγχρονισμένες. Ίδιο για το ιστορικό και για την ανάκτηση μετά από παύση.
function clarifio_send_orders($order_ids, $label = 'Bulk Sync Orders') {
    $payload = [];
    foreach ($order_ids as $order_id) {
        $order = wc_get_order($order_id);
        // Μια επιστροφή (WC_Order_Refund) δεν έχει πελάτη ή τρόπο πληρωμής: η ανάγνωσή τους θα ήταν fatal error
        if ($order instanceof WC_Order) $payload[] = clarifio_build_order_payload($order);
    }

    $result = clarifio_api_post('/api/v1/webhook/bulk-sync-orders', $payload, 45);

    $summary = wp_json_encode(['orders' => count($payload), 'first_id' => $order_ids[0], 'last_id' => end($order_ids)]);
    clarifio_log_event($label . ' (' . count($payload) . ' orders)', $summary, $result['code'], $result['body']);

    if (!$result['ok']) return $result;

    // Μαρκάρουμε τις παραγγελίες ως συγχρονισμένες. Μέσω του order object (όχι update_post_meta),
    // ώστε να δουλεύει σωστά και με HPOS.
    foreach ($order_ids as $oid) {
        $o = wc_get_order($oid);
        if ($o) {
            $o->update_meta_data('_clarifio_sync_status', 'yes');
            $o->save_meta_data();
        }
    }

    return $result;
}

// Βήμα 2: Παίρνει 50 IDs, τα κάνει JSON και τα χτυπάει στο .NET
function clarifio_ajax_process_order_chunk() {
    // 1. Έλεγχος Nonce (CSRF Protection)
    check_ajax_referer('clarifio_ajax_nonce', 'security');

    // 2. Έλεγχος Δικαιωμάτων (Μόνο Admin/Shop Manager)
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(__('Unauthorized access.', 'clarifio-connector'));
    }

    if (!get_option('clarifio_api_key')) wp_send_json_error(__('No API Key has been set.', 'clarifio-connector'));

    $order_ids = isset($_POST['order_ids']) ? array_map('intval', (array) $_POST['order_ids']) : [];
    if (empty($order_ids)) wp_send_json_error(__('No orders were provided for processing.', 'clarifio-connector'));

    $result = clarifio_send_orders($order_ids);
    if (!$result['ok']) {
        // π.χ. 402 παύση/λήξη συνδρομής, 403 origin mismatch, 401 άκυρο API key
        wp_send_json_error(sprintf(__('The API returned code %1$s: %2$s', 'clarifio-connector'), $result['code'], clarifio_api_error_message($result)));
    }

    wp_send_json_success('Chunk processed');
}

// ==========================================
// ΠΑΥΣΗ ΚΑΙ ΑΝΑΚΤΗΣΗ
// ==========================================
// Το Clarif.io απαντά 402 όσο ο συγχρονισμός είναι σε παύση (ανεξόφλητη χρέωση, λήξη, ανενεργό κατάστημα). Αυτές οι αποστολές δεν
// ξαναδοκιμάζονται μία μία. Κρατάμε από πότε ξεκίνησε η παύση και, με την πρώτη επιτυχημένη απάντηση, στέλνουμε ό,τι άλλαξε από τότε.
//   clarifio_paused_since   χρόνος έναρξης της παύσης
//   clarifio_pause_code     ο λόγος, για το μήνυμα προς τον διαχειριστή
//   clarifio_catch_up_queue IDs που περιμένουν αποστολή: { products: [], orders: [] }

function clarifio_check_api_response_for_expiration($response) {
    if (is_wp_error($response)) return;

    $status_code = (int) wp_remote_retrieve_response_code($response);
    if ($status_code === 402) {
        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        update_option('clarifio_subscription_expired', 'yes');
        update_option('clarifio_pause_code', is_array($decoded) && isset($decoded['code']) ? sanitize_text_field($decoded['code']) : '');
        // Μία ώρα πίσω: η πρώτη αποστολή που απορρίφθηκε αφορά αλλαγή που έγινε λίγο νωρίτερα. Το add_option δεν αλλάζει υπάρχουσα τιμή.
        add_option('clarifio_paused_since', time() - HOUR_IN_SECONDS, '', false);
        clarifio_schedule_access_check();
    } elseif ($status_code === 200 || $status_code === 201) {
        update_option('clarifio_subscription_expired', 'no');
        $since = (int) get_option('clarifio_paused_since', 0);
        // Το delete_option πετυχαίνει μόνο σε ένα από τα ταυτόχρονα αιτήματα, άρα η ανάκτηση ξεκινά μία φορά
        if ($since && delete_option('clarifio_paused_since')) clarifio_start_catch_up($since);
    }
}

function clarifio_pause_reason() {
    return clarifio_translate_api_code(get_option('clarifio_pause_code', '')) ?? __('Your subscription has expired', 'clarifio-connector');
}

function clarifio_forget_pause() {
    foreach (['clarifio_paused_since', 'clarifio_pause_code', 'clarifio_catch_up_queue', 'clarifio_subscription_expired'] as $option) delete_option($option);
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('clarifio_check_access', [], 'clarifio');
        as_unschedule_all_actions('clarifio_catch_up', null, 'clarifio');
    }
}

// Κάθε ώρα τον πρώτο μήνα και μετά μία φορά την ημέρα, ώστε ένα εγκαταλειμμένο κατάστημα να μη ρωτά ασταμάτητα
function clarifio_schedule_access_check() {
    if (!function_exists('as_schedule_single_action') || as_next_scheduled_action('clarifio_check_access', [], 'clarifio')) return;
    $paused_for = time() - (int) get_option('clarifio_paused_since', time());
    as_schedule_single_action(time() + ($paused_for < 30 * DAY_IN_SECONDS ? HOUR_IN_SECONDS : DAY_IN_SECONDS), 'clarifio_check_access', [], 'clarifio');
}

function clarifio_run_access_check() {
    if (!get_option('clarifio_api_key') || !get_option('clarifio_paused_since')) return;

    $response = wp_remote_get(CLARIFIO_API_BASE_URL . '/api/v1/Stores/plugin-summary', [
        'headers' => ['X-Clarifio-ApiKey' => get_option('clarifio_api_key'), 'X-Clarifio-Store-Url' => home_url()],
        'timeout' => 15, 'sslverify' => true
    ]);
    clarifio_check_api_response_for_expiration($response);

    // Όσο τρέχει αυτή η ενέργεια, το Action Scheduler τη μετρά ως προγραμματισμένη: η επόμενη ορίζεται ρητά εδώ, και μόνο μία
    $since = (int) get_option('clarifio_paused_since', 0);
    if ($since && function_exists('as_schedule_single_action')) {
        as_unschedule_all_actions('clarifio_check_access', [], 'clarifio');
        as_schedule_single_action(time() + (time() - $since < 30 * DAY_IN_SECONDS ? HOUR_IN_SECONDS : DAY_IN_SECONDS), 'clarifio_check_access', [], 'clarifio');
    }
}

// Μαζεύει όσα άλλαξαν στην παύση. Τα προϊόντα πρώτα, ώστε οι παραγγελίες να βρουν το σωστό κόστος.
function clarifio_start_catch_up($since) {
    if (!function_exists('as_enqueue_async_action')) return;

    $statuses = array_values(array_diff(array_keys(wc_get_order_statuses()), array_map(function ($s) { return 'wc-' . $s; }, clarifio_excluded_order_statuses())));
    $orders = wc_get_orders(['type' => 'shop_order', 'limit' => -1, 'status' => $statuses, 'return' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'date_modified' => '>=' . $since]);
    $products = wc_get_products(['type' => array_merge(array_keys(wc_get_product_types()), ['variation']), 'status' => 'publish', 'limit' => -1, 'return' => 'ids', 'date_modified' => '>=' . $since]);

    // Αν μια προηγούμενη ανάκτηση διακόπηκε από νέα παύση, συνεχίζουν και τα δικά της
    $queue = get_option('clarifio_catch_up_queue', []);
    $merge = function ($key, $ids) use ($queue) { return array_values(array_unique(array_merge($queue[$key] ?? [], array_map('intval', $ids)))); };
    $queue = ['products' => $merge('products', $products), 'orders' => $merge('orders', $orders)];
    if (!$queue['products'] && !$queue['orders']) return;

    update_option('clarifio_catch_up_queue', $queue, false);
    clarifio_log_event('Catch-up after pause', wp_json_encode(['since' => gmdate('c', $since), 'products' => count($queue['products']), 'orders' => count($queue['orders'])]), 0, '');
    as_unschedule_all_actions('clarifio_catch_up', null, 'clarifio');
    as_enqueue_async_action('clarifio_catch_up', [1], 'clarifio');
}

// Ένα τμήμα ανά εκτέλεση
function clarifio_run_catch_up($attempt = 1) {
    $queue = get_option('clarifio_catch_up_queue', []);
    $kind = !empty($queue['products']) ? 'products' : 'orders';
    if (empty($queue[$kind]) || !get_option('clarifio_api_key')) {
        delete_option('clarifio_catch_up_queue');
        return;
    }

    $chunk = array_slice($queue[$kind], 0, 50);
    if ($kind === 'orders') {
        $result = clarifio_send_orders($chunk, 'Catch-up Orders');
    } else {
        $rows = array_map('clarifio_build_product_row', array_filter(array_map('wc_get_product', $chunk)));
        $result = $rows ? clarifio_api_post('/api/v1/Products/bulk-sync', array_values($rows), 45) : ['code' => 200, 'body' => '', 'ok' => true];
        clarifio_log_event('Catch-up Products (' . count($rows) . ')', wp_json_encode(['first_id' => $chunk[0], 'last_id' => end($chunk)]), $result['code'], $result['body']);
    }

    // Νέα παύση: η ουρά μένει και συνεχίζει μαζί με την επόμενη ανάκτηση
    if ($result['code'] === 402) return;

    if (!$result['ok'] && $attempt < 6) {
        as_schedule_single_action(time() + (60 * pow(2, $attempt)), 'clarifio_catch_up', [(int) $attempt + 1], 'clarifio');
        return;
    }

    // Επιτυχία, ή τμήμα που απορρίφθηκε 6 φορές (μένει στο αρχείο συμβάντων και δεν κρατά πίσω τα υπόλοιπα)
    $queue[$kind] = array_slice($queue[$kind], count($chunk));
    update_option('clarifio_catch_up_queue', $queue, false);
    as_enqueue_async_action('clarifio_catch_up', [1], 'clarifio');
}
