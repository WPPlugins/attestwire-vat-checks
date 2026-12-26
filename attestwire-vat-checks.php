<?php
/**
 * Plugin Name: Attestwire VAT Checks
 * Description: Review WooCommerce billing details before creating an invoice. Check EU VAT numbers and retry VIES in the background.
 * Version: 1.4.1
 * WC requires at least: 8.2
 * WC tested up to: 11.3
 * Author: Attestwire
 * Text Domain: attestwire-vat-checks
 * Requires at least: 6.5
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * License: GPL-2.0-or-later
 */
namespace Attestwire\VatChecks;
defined('ABSPATH') || exit;
// The former direct download can remain installed. Only one copy should handle orders.
if ( in_array( 'attestwire-vies/attestwire-vies.php', (array) get_option( 'active_plugins', [] ), true )
    || ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins', [] )['attestwire-vies/attestwire-vies.php'] ) )
    || function_exists( 'Attestwire\Vies\settings' ) ) {
    add_action( 'admin_notices', static function () {
        if ( current_user_can( 'activate_plugins' ) ) {
            echo '<div class="notice notice-warning"><p>' . esc_html__( 'The earlier Attestwire plugin is still running. Deactivate it in Plugins to start Attestwire VAT Checks. Then check your saved settings.', 'attestwire-vat-checks' ) . '</p></div>';
        }
    } );
    return;
}
const HOOK = 'attestwire_vies_poll';
const STATE = '_attestwire_vies_job';

add_action('before_woocommerce_init', static function () {
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});
const CONFIG = 'attestwire_vies_settings';
const OPTION = 'attestwire_vies_install';
const BALANCE = 'attestwire_vies_balance';
function settings() {
    return (array) get_option( CONFIG, [] ) + [
        'key' => '', 'field' => '', 'auto' => false, 'private' => true,
    ];
}
function vault_key() {
    return hash_hmac( 'sha256', 'attestwire-vies:' . get_current_blog_id(), wp_salt( 'auth' ), true );
}
function seal_key( $key ) {
    if ( ! function_exists( 'openssl_encrypt' ) ) return '';
    $iv = random_bytes( 12 );
    $cipher = openssl_encrypt( $key, 'aes-256-gcm', vault_key(), OPENSSL_RAW_DATA, $iv, $tag );
    return $cipher ? base64_encode( $iv . $tag . $cipher ) : '';
}
function api_key() {
    if ( defined( 'ATTESTWIRE_API_KEY' ) ) return is_string( ATTESTWIRE_API_KEY ) ? ATTESTWIRE_API_KEY : '';
    $blob = base64_decode( settings()['key'], true );
    if ( ! $blob || strlen( $blob ) < 36 || ! function_exists( 'openssl_decrypt' ) ) return '';
    return (string) openssl_decrypt( substr( $blob, 28 ), 'aes-256-gcm', vault_key(), OPENSSL_RAW_DATA, substr( $blob, 0, 12 ), substr( $blob, 12, 16 ) );
}
function configured() {
    return preg_match( '/^[!-~]{8,200}$/D', api_key() ) && function_exists( 'as_schedule_single_action' );
}
function automatic() {
    return defined( 'ATTESTWIRE_AUTO_VIES' ) ? true === ATTESTWIRE_AUTO_VIES : settings()['auto'];
}
function field_name() {
    return defined( 'ATTESTWIRE_VAT_FIELD' ) ? ATTESTWIRE_VAT_FIELD : settings()['field'];
}
function normalize_vat( $raw ) {
    if ( ! is_string( $raw ) || strlen( $raw ) > 40 ) return '';
    $vat = preg_replace( '/^GR/', 'EL', str_replace( [ ' ', '.', '-' ], '', strtoupper( trim( $raw ) ) ) );
    return preg_match( '/^(AT|BE|BG|CY|CZ|DE|DK|EE|EL|ES|FI|FR|HR|HU|IE|IT|LT|LU|LV|MT|NL|PL|PT|RO|SE|SI|SK|XI)[A-Z0-9]{2,14}$/D', $vat ) ? $vat : '';
}
// Only inspect the dedicated WP Overnight VAT field. Custom and registration fields may store unrelated data.
function vat_fields( $order ) {
    $field = field_name();
    $values = [];
    foreach ( $field ? [ $field ] : [ '_billing_vat_number', 'billing_vat_number', '_vat_number', 'vat_number', '_billing_vat', 'billing_vat', '_billing_eu_vat_number', '_billing_vat_id', '_eu_vat_number', '_wpo_ips_checkout_field_vat_number' ] as $key ) {
        $raw = $order->get_meta( $key );
        if ( '' === $raw || null === $raw ) continue;
        $vat = normalize_vat( $raw );
        if ( ! $vat ) return [ 'review', '' ];
        $values[ $vat ] = true;
    }
    if ( empty( $values ) ) return [ 'absent', '' ];
    return 1 === count( $values ) ? [ 'found', key( $values ) ] : [ 'review', '' ];
}
function number( $order ) {
    return vat_fields( $order )[1];
}
function connect_key( $key, $private ) {
    if ( ! preg_match( '/^[!-~]{8,200}$/D', $key ) ) return false;
    $headers = [ 'Authorization' => 'Bearer ' . $key ];
    if ( $private ) {
        $headers['DNT'] = '1';
    } else {
        $headers['X-Attestwire-Integration'] = 'woocommerce';
        $headers['X-Attestwire-Setup'] = 'connect';
    }
    $res = wp_remote_get( 'https://api.attestwire.com/v1/usage', [
        'headers' => $headers, 'timeout' => 8, 'redirection' => 0,
        'user-agent' => 'VAT-Service/1.2', 'limit_response_size' => 16384,
    ] );
    if ( 200 !== wp_remote_retrieve_response_code( $res ) ) return false;
    $data = json_decode( wp_remote_retrieve_body( $res ), true );
    if ( ! isset( $data['remaining'], $data['limit'], $data['resets_at'] ) || ! is_numeric( $data['remaining'] ) || ! is_numeric( $data['limit'] ) ) return false;
    return [ absint( $data['remaining'] ), absint( $data['limit'] ), strtotime( $data['resets_at'] ), time() ];
}
function save($order,$job) {
    $order->update_meta_data(STATE,$job);
    $month = gmdate( 'Y-m' );
    $done = in_array( $job['status'], [ 'valid', 'invalid' ], true );
    $order->update_meta_data( '_attestwire_checked', $done ? $month : '' );
    $order->update_meta_data( '_attestwire_recovered', $done && ! empty( $job['retries'] ) ? $month : '' );
    $order->update_meta_data( '_attestwire_attention', in_array( $job['status'], [ 'valid', 'pending' ], true ) ? '' : 'yes' );
    $order->update_meta_data( '_attestwire_pending', 'pending' === $job['status'] ? 'yes' : '' );
    $order->save_meta_data();
}
function schedule($order,$job,$delay) {
    $args = [(int)$order->get_id(), $job['id'], $job['round']];
    if (!as_schedule_single_action(time()+$delay,HOOK,$args,'attestwire',true) && !as_has_scheduled_action(HOOK,$args,'attestwire')) {
        $job['status']='scheduler unavailable';
        save($order,$job);
        return false;
    }
    return true;
}
function start($order,$automatic=false) {
    if (!$order || !configured()) return;
    $vat = number($order);
    if (!$vat) return;
    $prev = $order->get_meta(STATE);
    if ($prev && (($automatic && hash_equals($prev['hash'],wp_hash($vat))) || ($prev['status']==='pending' && time() < $prev['until'] && hash_equals($prev['hash'],wp_hash($vat))))) return;
    $job = ['id'=>wp_generate_uuid4(),'hash'=>wp_hash($vat),'status'=>'pending','round'=>0,'sent'=>false,'until'=>time()+23*3600];
    save($order,$job);
    return schedule($order,$job,1);
}
add_filter('woocommerce_order_actions',static function($actions) {
    $actions['attestwire_vies']=__( 'Check VAT with Attestwire', 'attestwire-vat-checks' );
    return $actions;
});
add_action('woocommerce_order_action_attestwire_vies',static function($order) {
    if (current_user_can('edit_shop_order',$order->get_id())) start($order);
});
add_action('woocommerce_payment_complete',static function($id) {
    if (automatic()) start(wc_get_order($id),true);
});
function poll($id,$token,$round) {
    $order=wc_get_order($id);
    if (!$order) return;
    $job=$order->get_meta(STATE);
    if (!$job || $job['id']!==$token || $job['round']!==$round || $job['status']!=='pending') return;
    $vat=number($order);
    if (!configured() || !$vat || !hash_equals($job['hash'],wp_hash($vat)) || time()>=$job['until'] || $round>=40) {
        $job['status']='review required';
        save($order,$job);
        return;
    }
    $body=['id'=>$token];
    if (!$job['sent']) $body['vat_number']=$vat;
    $res=wp_remote_post('https://api.attestwire.com/v1/vat/recovery',[
        'headers'=>request_headers(), 'user-agent'=>'VAT-Service/1.2',
        'body'=>wp_json_encode($body),'timeout'=>15,'redirection'=>0,'limit_response_size'=>65536
    ]);
    // Discard late responses if another action or a VAT edit superseded the job.
    $order = wc_get_order( $id );
    if ( ! $order ) return;
    $latest = $order->get_meta( STATE );
    if ( ( $latest['id'] ?? '' ) !== $token || $latest['round'] !== $round || 'pending' !== $latest['status'] ) return;
    if ( number( $order ) !== $vat ) {
        $job['status'] = 'review required';
        save( $order, $job );
        return;
    }
    $remaining = wp_remote_retrieve_header( $res, 'x-ratelimit-remaining' );
    if ( is_numeric( $remaining ) && is_numeric( wp_remote_retrieve_header( $res, 'x-ratelimit-limit' ) ) ) {
        update_option( BALANCE, [ absint( $remaining ), absint( wp_remote_retrieve_header( $res, 'x-ratelimit-limit' ) ), absint( wp_remote_retrieve_header( $res, 'x-ratelimit-reset' ) ), time() ], false );
    }
    $code=is_wp_error($res)?0:(int)wp_remote_retrieve_response_code($res);
    $data=$code?json_decode(wp_remote_retrieve_body($res),true):null;
    $delay=0;
    if ($code===202 && ($data['id']??'')===$token && ($data['status']??'')==='queued') {
        $job['sent']=true;
        $delay=max(30,min(21600,(int)($data['retry_after']??300)));
    } elseif ($code===200 && ($data['id']??'')===$token && ($data['vat_number']??'')===$vat &&
        in_array($data['status']??'',['valid','invalid','unavailable'],true) && !empty($data['evidence']['receipt']) &&
        ($data['evidence']['receipt']['result']['vat_number']??'')===$vat &&
        ($data['evidence']['receipt']['result']['status']??'')===$data['status']) {
        $job['status']=$data['status'];
        $job['evidence']=$data['evidence'];
        $job['retries']=absint($data['retries']??0);
        $job['completed']=time();
    } elseif (!$code || $code>=500 || $code===429) {
        $delay=min(3600,120*(2**min($round,5)));
    } else {
        $job['status']='review required (HTTP '.$code.')';
    }
    $job['round']++;
    save($order,$job);
    if ($delay) schedule($order,$job,$delay);
}
add_action(HOOK,__NAMESPACE__.'\\poll',10,3);
// Read the saved order only. Do not run an external check, display private values or change the order.
// Local field flags only. Let WooCommerce persist them in the same save as the
// order. Never keep the previous billing values or send these flags to the API.
const FIELD_STATE = '_attestwire_billing_flags';

function billing_flags( $order ) {
    $flags = 0;
    if ( '' === trim( (string) $order->get_billing_company( 'edit' ) ) &&
        '' === trim( $order->get_billing_first_name( 'edit' ) . ' ' . $order->get_billing_last_name( 'edit' ) ) ) $flags |= 1;
    if ( '' === trim( (string) $order->get_billing_address_1( 'edit' ) ) ) $flags |= 2;
    if ( '' === trim( (string) $order->get_billing_city( 'edit' ) ) ) $flags |= 4;
    $country = trim( (string) $order->get_billing_country( 'edit' ) );
    if ( '' === $country ) $flags |= 8;
    if ( 'DE' === $country && '' === trim( (string) $order->get_billing_postcode( 'edit' ) ) ) $flags |= 16;
    return $flags;
}

add_action( 'woocommerce_before_order_object_save', static function ( $order ) {
    if ( 'shop_order' !== $order->get_type() || in_array( $order->get_status(), [ 'auto-draft', 'checkout-draft', 'trash' ], true ) ) return;
    $changes = $order->get_changes();
    if ( ! isset( $changes['billing'] ) && ! isset( $changes['status'] ) ) return;
    $prior = (int) $order->get_meta( FIELD_STATE );
    $current = billing_flags( $order );
    // A non-German address removes the postcode requirement, not a correction.
    if ( 'DE' !== trim( (string) $order->get_billing_country( 'edit' ) ) ) $prior &= 15;
    $seen = ( $prior | $current ) & 31;
    if ( $seen ) {
        $order->update_meta_data( FIELD_STATE, $seen );
    } elseif ( $order->meta_exists( FIELD_STATE ) ) {
        $order->delete_meta_data( FIELD_STATE );
    }
} );

function billing_names( $flags ) {
    $names = [];
    if ( $flags & 1 ) $names[] = __( 'customer or company name', 'attestwire-vat-checks' );
    if ( $flags & 2 ) $names[] = __( 'street address', 'attestwire-vat-checks' );
    if ( $flags & 4 ) $names[] = __( 'city', 'attestwire-vat-checks' );
    if ( $flags & 8 ) $names[] = __( 'country', 'attestwire-vat-checks' );
    if ( $flags & 16 ) $names[] = __( 'postal code', 'attestwire-vat-checks' );
    return $names;
}

function invoice_details( $order ) {
    $flags = billing_flags( $order );
    $missing = billing_names( $flags );
    $filled  = billing_names( (int) $order->get_meta( FIELD_STATE ) & ~ $flags );
    $state = vat_fields( $order )[0];
    echo '<details><summary><strong>' . esc_html__( 'Invoice details', 'attestwire-vat-checks' ) . '</strong></summary>';
    echo '<p>' . esc_html__( 'Review the saved order before creating a PDF or e-invoice. This check stays in your store and uses no allowance.', 'attestwire-vat-checks' ) . '</p>';
    if ( $missing ) {
        /* translators: %s: Names of empty billing fields. */
        echo '<p>' . esc_html( sprintf( __( 'Missing in Billing — %s. Check these details with your customer, save any changes and reopen the order.', 'attestwire-vat-checks' ), implode( ', ', $missing ) ) ) . '</p>';
    } else {
        echo '<p>' . esc_html__( 'A billing name, street address, city and country are present.', 'attestwire-vat-checks' ) . '</p>';
    }
    if ( $filled ) {
        /* translators: %s: Billing fields previously missing from a saved order. */
        echo '<p>' . esc_html( sprintf( __( 'Previously missing, now filled in — %s. Check the values before you send the invoice.', 'attestwire-vat-checks' ), implode( ', ', $filled ) ) ) . '</p>';
    }
    if ( $order->has_status( [ 'processing', 'completed' ] ) && $order->get_date_paid() &&
        (float) $order->get_total() > 0 && (float) $order->get_total_refunded() === 0.0 ) {
        echo '<p>' . esc_html__( 'WooCommerce marks this order as paid. Only a reply from your buyer can confirm they accepted the invoice.', 'attestwire-vat-checks' ) . '</p>';
    }
    if ( 'absent' === $state ) {
        $message = __( 'No VAT number found in the fields checked. If your customer needs one on the invoice, confirm where your checkout saves it.', 'attestwire-vat-checks' );
    } elseif ( 'review' === $state ) {
        $message = __( 'Check the VAT number and country prefix. If fields disagree, open WooCommerce > Attestwire VAT Checks, expand VAT field and enter the correct field name. Select Connect and test.', 'attestwire-vat-checks' );
    } else {
        $message = __( 'VAT number found. This only checks the field. See Attestwire VAT Checks below for the verification status.', 'attestwire-vat-checks' );
    }
    echo '<p>' . esc_html( $message ) . '</p>';
    echo '<p>' . esc_html__( 'We haven’t checked the invoice file. Before sending it, compare the buyer reference with the one your customer requested. Your order number may be different.', 'attestwire-vat-checks' ) . '</p></details>';
}
add_action('woocommerce_admin_order_data_after_billing_address',static function($order){
    if (!current_user_can('edit_shop_order',$order->get_id())) return;
    if ( 'shop_order' === $order->get_type() ) invoice_details( $order );
    $job=$order->get_meta(STATE);
    $status=!configured()?__( 'To verify VAT numbers, connect a free key under WooCommerce > Attestwire VAT Checks.', 'attestwire-vat-checks' ):(!number($order)?__( 'Check the VAT field and country prefix. If fields disagree, enter the correct field name under VAT field in settings.', 'attestwire-vat-checks' ):__( 'Ready in Order actions', 'attestwire-vat-checks' ));
    if ($job) $status=hash_equals($job['hash'],wp_hash(number($order)))?$job['status']:__( 'Number changed. Recheck VAT.', 'attestwire-vat-checks' );
    echo '<p><strong>Attestwire VAT Checks</strong> '.esc_html($status).'</p>';
    if (!empty($job['evidence']) && $status===$job['status']) {
        echo '<a class="button" href="' . esc_url( download_url_for( $order->get_id() ) ) . '">' . esc_html__( 'Download evidence', 'attestwire-vat-checks' ) . '</a>';
        echo '<details><summary>'.esc_html__( 'VIES evidence', 'attestwire-vat-checks' ).'</summary><textarea readonly rows="6" style="width:100%">'.esc_textarea(wp_json_encode($job['evidence'],JSON_PRETTY_PRINT)).'</textarea></details>';
    }
});

function request_headers() {
    $headers = [ 'Authorization' => 'Bearer ' . api_key(), 'Content-Type' => 'application/json' ];
    $install = get_option( OPTION, '' );
    if ( wp_is_uuid( $install, 4 ) ) {
        $headers['X-Attestwire-Integration'] = 'woocommerce';
        $headers['X-Attestwire-Install'] = $install;
    } elseif ( ! settings()['private'] ) {
        $headers['X-Attestwire-Integration'] = 'woocommerce';
    } else {
        $headers['DNT'] = '1';
    }
    return $headers;
}
function reporting( $enable ) {
    $install = get_option( OPTION, '' );
    if ( ! wp_is_uuid( $install, 4 ) ) {
        if ( ! $enable ) {
            return true;
        }
        $install = wp_generate_uuid4();
    }
    if ( ! $enable ) {
        delete_option( OPTION );
    }
    $headers = [ 'Content-Type' => 'application/json' ];
    if ( $enable && configured() ) {
        $headers['Authorization'] = 'Bearer ' . api_key();
    }
    $response = wp_remote_post( 'https://api.attestwire.com/v1/incentives', [
        'headers' => $headers,
        'user-agent' => 'Attestwire-VIES/1.2',
        'body' => wp_json_encode( [
            'action' => $enable ? 'wooInstall' : 'wooForget',
            'install' => $install,
        ] ),
        'timeout' => 8,
        'redirection' => 0,
    ] );
    if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
        return false;
    }
    if ( $enable ) {
        update_option( OPTION, $install, false );
    }
    return true;
}
register_deactivation_hook( __FILE__, static function () {
    reporting( false );
} );
add_action( 'admin_menu', static function () {
    add_submenu_page( 'woocommerce', 'Attestwire VAT Checks', 'Attestwire VAT Checks', 'manage_options', 'attestwire-vat-checks', __NAMESPACE__ . '\\settings_page' );
} );
function setup_url() {
    return admin_url( 'admin.php?page=attestwire-vat-checks' );
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), static function ( $links ) {
    array_unshift( $links, '<a href="' . esc_url( setup_url() ) . '">' . esc_html__( 'Set up VAT checks', 'attestwire-vat-checks' ) . '</a>' );
    return $links;
} );
function download_url_for( $id ) {
    return add_query_arg( [
        'action' => 'attestwire_vies_evidence', 'order_id' => $id,
        '_wpnonce' => wp_create_nonce( 'attestwire_vies_evidence_' . $id ),
    ], admin_url( 'admin-post.php' ) );
}
function accessible_order( $id ) {
    if ( ! $id || ! current_user_can( 'edit_shop_order', $id ) ) return false;
    $order = wc_get_order( $id );
    return $order && 'shop_order' === $order->get_type() ? $order : false;
}
function evidence_rows( $ids ) {
    $rows = [];
    foreach ( $ids as $id ) {
        $order = accessible_order( $id );
        if ( ! $order ) continue;
        $job = $order->get_meta( STATE );
        if ( empty( $job['evidence'] ) || ! hash_equals( $job['hash'], wp_hash( number( $order ) ) ) ) continue;
        $rows[] = [ 'order_id' => $id, 'status' => $job['status'], 'evidence' => $job['evidence'] ];
    }
    return $rows;
}
function download_evidence( $ids ) {
    $rows = evidence_rows( $ids );
    if ( ! $rows ) wp_die( esc_html__( 'No current evidence is available for these orders.', 'attestwire-vat-checks' ) );
    nocache_headers();
    header( 'X-Content-Type-Options: nosniff' );
    header( 'Content-Disposition: attachment; filename="attestwire-vat-checks-' . gmdate( 'Y-m-d' ) . '.json"' );
    header( 'Content-Type: application/json; charset=utf-8' );
    // JSON attachment, never rendered as HTML.
    wp_send_json( [ 'requested' => count( $ids ), 'included' => count( $rows ), 'orders' => $rows ], 200, JSON_PRETTY_PRINT );
}
add_action( 'admin_post_attestwire_vies_evidence', static function () {
    // The nonce below is scoped to this sanitized order ID.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
    check_admin_referer( 'attestwire_vies_evidence_' . $id );
    download_evidence( [ $id ] );
} );
function bulk( $url, $action, $ids ) {
    if ( ! in_array( $action, [ 'attestwire_batch', 'attestwire_export' ], true ) || ! current_user_can( 'manage_woocommerce' ) ) return $url;
    // Both order list screens verify their own bulk action nonce before this hook.
    $ids = array_unique( array_map( 'absint', $ids ) );
    if ( count( $ids ) > 50 ) wp_die( esc_html__( 'Please select up to 50 orders at a time.', 'attestwire-vat-checks' ) );
    if ( 'attestwire_export' === $action ) download_evidence( $ids );
    if ( ! configured() ) return setup_url();
    $queued = 0;
    foreach ( $ids as $id ) {
        $order = accessible_order( $id );
        if ( ! $order ) continue;
        $prev = $order->get_meta( STATE );
        if ( $prev && in_array( $prev['status'], [ 'valid', 'invalid' ], true ) && hash_equals( $prev['hash'], wp_hash( number( $order ) ) ) ) continue;
        if ( start( $order ) ) ++$queued;
    }
    return add_query_arg( [ 'attestwire_notice' => wp_create_nonce( 'attestwire_bulk_notice' ), 'attestwire_queued' => $queued, 'attestwire_skipped' => count( $ids ) - $queued ], $url );
}
foreach ( [ 'edit-shop_order', 'woocommerce_page_wc-orders' ] as $attestwire_vies_screen ) {
    add_filter( 'bulk_actions-' . $attestwire_vies_screen, static function ( $actions ) {
        $actions['attestwire_batch'] = __( 'Check VAT with Attestwire (send VAT numbers to Attestwire and VIES, up to 50 orders, 1 document per valid or invalid result)', 'attestwire-vat-checks' );
        $actions['attestwire_export'] = __( 'Download Attestwire evidence (JSON)', 'attestwire-vat-checks' );
        return $actions;
    } );
    add_filter( 'handle_bulk_actions-' . $attestwire_vies_screen, __NAMESPACE__ . '\\bulk', 10, 3 );
}
add_action( 'admin_notices', static function () {
    if ( ! isset( $_GET['attestwire_notice'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['attestwire_notice'] ) ), 'attestwire_bulk_notice' ) ) return;
    if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_GET['attestwire_queued'], $_GET['attestwire_skipped'] ) ) return;
    /* translators: 1: queued orders, 2: skipped orders. */
    echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( sprintf( __( 'Attestwire queued %1$d checks and skipped %2$d orders. You can leave this page while queued checks run. Refresh each order and look under Billing. Unavailable means no answer. Try again later. An unavailable result uses no allowance. Check skipped orders for an existing result, a pending check or a missing VAT number.', 'attestwire-vat-checks' ), absint( $_GET['attestwire_queued'] ), absint( $_GET['attestwire_skipped'] ) ) ) . '</p></div>';
} );

// Keep the dashboard local. WC uses different query adapters for legacy and HPOS stores.
add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', static function ( $args, $vars ) {
    if ( isset( $vars['attestwire_filter'] ) ) $args['meta_query'][] = $vars['attestwire_filter'];
    return $args;
}, 10, 2 );
function summary_orders( $name, $value, $page = 1 ) {
    $args = [ 'type' => 'shop_order', 'return' => 'ids', 'limit' => 10, 'paginate' => true, 'page' => $page ];
    $filter = [ 'key' => '_attestwire_' . $name, 'value' => $value ];
    if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
        $args['meta_query'] = [ $filter ];
    } else {
        $args['attestwire_filter'] = $filter;
    }
    return wc_get_orders( $args );
}
function dashboard() {
    if ( ! function_exists( 'wc_get_orders' ) || ! current_user_can( 'manage_woocommerce' ) ) return;
    // Read-only page number for a capability-checked local list.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $page = isset( $_GET['attestwire_page'] ) ? max( 1, absint( $_GET['attestwire_page'] ) ) : 1;
    $attention = summary_orders( 'attention', 'yes', $page );
    $month = gmdate( 'Y-m' );
    $counts = [
        __( 'Checked this month', 'attestwire-vat-checks' ) => summary_orders( 'checked', $month )->total,
        __( 'Answered after retries', 'attestwire-vat-checks' ) => summary_orders( 'recovered', $month )->total,
        __( 'Pending', 'attestwire-vat-checks' ) => summary_orders( 'pending', 'yes' )->total,
        __( 'Needs review', 'attestwire-vat-checks' ) => $attention->total,
    ];
    echo '<h2>' . esc_html__( 'Your VAT checks', 'attestwire-vat-checks' ) . '</h2><table class="widefat striped"><tbody>';
    foreach ( $counts as $label => $count ) {
        echo '<tr><th>' . esc_html( $label ) . '</th><td><strong>' . esc_html( number_format_i18n( $count ) ) . '</strong></td></tr>';
    }
    echo '</tbody></table><p class="description">' . esc_html__( 'Latest check per order since version 1.2. Monthly totals use UTC. Pending and review include earlier orders.', 'attestwire-vat-checks' ) . '</p>';
    if ( $attention->orders ) {
        echo '<h3>' . esc_html__( 'Orders to review', 'attestwire-vat-checks' ) . '</h3><ul>';
        foreach ( $attention->orders as $id ) {
            $order = accessible_order( $id );
            if ( ! $order ) continue;
            $job = $order->get_meta( STATE );
            echo '<li><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a> · ' . esc_html( $job['status'] ?? '' ) . '</li>';
        }
        echo '</ul>';
        if ( $page > 1 ) echo '<a class="button" href="' . esc_url( add_query_arg( 'attestwire_page', $page - 1, setup_url() ) ) . '">' . esc_html__( 'Previous orders', 'attestwire-vat-checks' ) . '</a> ';
        if ( $page < $attention->max_num_pages ) echo '<a class="button" href="' . esc_url( add_query_arg( 'attestwire_page', $page + 1, setup_url() ) ) . '">' . esc_html__( 'More orders', 'attestwire-vat-checks' ) . '</a>';
    }
}
function save_form() {
    if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['attestwire_action'] ) ) return '';
    check_admin_referer( 'attestwire_vies_save' );
    $action = sanitize_key( wp_unslash( $_POST['attestwire_action'] ) );
    $config = settings();
    if ( 'disconnect' === $action && ! defined( 'ATTESTWIRE_API_KEY' ) ) {
        $forgot = reporting( false );
        delete_option( CONFIG );
        delete_option( BALANCE );
        return $forgot ? __( 'Disconnected. Existing order evidence stays in your store.', 'attestwire-vat-checks' ) : __( 'Disconnected locally. Reporting deletion could not be confirmed.', 'attestwire-vat-checks' );
    }
    if ( 'dismiss' === $action ) {
        update_option( 'attestwire_vies_dismiss', true, false );
        return __( 'Installation reporting stays off.', 'attestwire-vat-checks' );
    }
    if ( 'share' === $action || 'stop' === $action ) {
        if ( 'share' === $action && $config['private'] ) return __( 'Private mode is on. Turn it off first to share installation data.', 'attestwire-vat-checks' );
        if ( ! reporting( 'share' === $action ) ) return __( 'Reporting change could not be confirmed. If you stopped sharing, it stopped locally.', 'attestwire-vat-checks' );
        return 'share' === $action ? __( 'Thank you. Installation reporting is on.', 'attestwire-vat-checks' ) : __( 'Installation reporting is off.', 'attestwire-vat-checks' );
    }
    if ( 'connect' !== $action ) return '';
    $key = isset( $_POST['attestwire_key'] ) && is_string( $_POST['attestwire_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['attestwire_key'] ) ) ) : '';
    if ( defined( 'ATTESTWIRE_API_KEY' ) || '' === $key ) $key = api_key();
    $config['field'] = isset( $_POST['attestwire_field'] ) ? sanitize_text_field( wp_unslash( $_POST['attestwire_field'] ) ) : '';
    if ( ! preg_match( '/^[a-zA-Z0-9_.:\/-]{0,100}$/D', $config['field'] ) ) return __( 'Check your VAT field name or leave it blank for automatic detection.', 'attestwire-vat-checks' );
    $config['auto'] = isset( $_POST['attestwire_auto'] );
    $config['private'] = isset( $_POST['attestwire_private'] );
    if ( ! defined( 'ATTESTWIRE_API_KEY' ) ) {
        if ( ! $key ) return __( 'Paste your secret API key to get started.', 'attestwire-vat-checks' );
        $config['key'] = seal_key( $key );
        if ( ! $config['key'] ) return __( 'Enable PHP OpenSSL or set ATTESTWIRE_API_KEY in wp-config.php.', 'attestwire-vat-checks' );
    }
    $balance = connect_key( $key, $config['private'] );
    if ( ! $balance ) return __( 'We could not verify your key. Check the key and your server connection. Your previous settings are unchanged.', 'attestwire-vat-checks' );
    $changed = $key !== api_key();
    $forgot = true;
    if ( $config['private'] || $changed ) $forgot = reporting( false );
    update_option( CONFIG, $config, false );
    update_option( BALANCE, $balance, false );
    if ( ! $forgot ) return __( 'Connected. Reporting stopped locally but remote deletion could not be confirmed.', 'attestwire-vat-checks' );
    return __( 'Connected. Your test used no allowance. To check a VAT number, open an order and use the Attestwire order action.', 'attestwire-vat-checks' );
}
function settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    $message = save_form();
    $config = settings();
    $connected = configured();
    $balance = get_option( BALANCE, [] );
    $sharing = (bool) get_option( OPTION, '' );
    $private = get_option( CONFIG, false ) ? $config['private'] : ( defined( 'ATTESTWIRE_API_KEY' ) && ! $sharing );
    $pricing = 'https://attestwire.com/pricing';
    ?>
    <div class="wrap" style="max-width:780px">
    <h1>Attestwire VAT Checks</h1>
    <?php if ( $message ) : ?>
        <div class="notice notice-info inline"><p role="status"><?php echo esc_html( $message ); ?></p></div>
    <?php endif; ?>
    <?php if ( $connected ) : ?>
        <p><a class="button button-primary" href="<?php echo esc_url( admin_url( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order' ) ); ?>"><?php esc_html_e( 'Open orders', 'attestwire-vat-checks' ); ?></a>
        <?php esc_html_e( 'Choose Check VAT with Attestwire under Order actions. Find the result under Billing.', 'attestwire-vat-checks' ); ?></p>
        <?php if ( $balance && $balance[2] > time() ) : ?>
            <p><strong><?php
            /* translators: 1: remaining, 2: allowance, 3: date and time. */
            echo esc_html( sprintf( __( '%1$d of %2$d documents left as of %3$s.', 'attestwire-vat-checks' ), $balance[0], $balance[1], wp_date( 'M j, H:i', $balance[3] ) ) );
            ?></strong>
            <?php if ( $balance[0] * 5 <= $balance[1] ) : ?>
                <a href="<?php echo esc_url( $pricing ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Compare higher allowances', 'attestwire-vat-checks' ); ?></a>
            <?php endif; ?></p>
        <?php else : ?>
            <p><?php esc_html_e( 'Select Connect and test to refresh your allowance.', 'attestwire-vat-checks' ); ?></p>
        <?php endif; ?>
        <?php dashboard(); ?>
    <?php endif; ?>
    <div class="card" style="max-width:none">
    <h2><?php esc_html_e( 'Connect your store', 'attestwire-vat-checks' ); ?></h2>
    <p><?php esc_html_e( 'If VIES is down, we’ll retry in the background. You can move on to the next order and look under Billing later for the result. Checkout and taxes stay as they are.', 'attestwire-vat-checks' ); ?></p>
    <form method="post">
    <?php wp_nonce_field( 'attestwire_vies_save' ); ?>
    <?php if ( ! defined( 'ATTESTWIRE_API_KEY' ) ) : ?>
        <p><label for="attestwire-key"><strong><?php echo $connected ? esc_html__( 'Replace key (leave blank to keep yours)', 'attestwire-vat-checks' ) : esc_html__( 'Secret API key', 'attestwire-vat-checks' ); ?></strong></label><br>
        <input class="regular-text" type="password" id="attestwire-key" name="attestwire_key" autocomplete="new-password" maxlength="200">
        <a target="_blank" rel="noopener noreferrer" href="https://attestwire.com/pricing?setup=woocommerce&amp;via=woocommerce_plugin#keyform"><?php esc_html_e( 'Get a free key', 'attestwire-vat-checks' ); ?></a></p>
    <?php else : ?>
        <p><?php esc_html_e( 'Your key is managed in wp-config.php.', 'attestwire-vat-checks' ); ?></p>
    <?php endif; ?>
    <?php if ( ! defined( 'ATTESTWIRE_AUTO_VIES' ) ) : ?>
        <p><label><input type="checkbox" name="attestwire_auto" <?php checked( automatic() ); ?>> <?php esc_html_e( 'Check VAT automatically after payment', 'attestwire-vat-checks' ); ?></label></p>
    <?php else : ?>
        <p><?php echo automatic() ? esc_html__( 'Automatic checks are on in wp-config.php.', 'attestwire-vat-checks' ) : esc_html__( 'Automatic checks are off in wp-config.php.', 'attestwire-vat-checks' ); ?></p>
    <?php endif; ?>
    <?php if ( ! defined( 'ATTESTWIRE_VAT_FIELD' ) ) : ?>
        <details><summary><?php esc_html_e( 'VAT field (automatic by default)', 'attestwire-vat-checks' ); ?></summary>
        <p><label><?php esc_html_e( 'Custom order field', 'attestwire-vat-checks' ); ?> <input type="text" name="attestwire_field" value="<?php echo esc_attr( field_name() ); ?>" placeholder="_billing_vat_number"></label></p>
        <p><?php esc_html_e( 'Leave blank to detect common fields. Include the country prefix in each VAT number. If multiple fields disagree, choose one here.', 'attestwire-vat-checks' ); ?></p></details>
    <?php endif; ?>
    <p><?php esc_html_e( 'Connecting sends your key to Attestwire to verify access and fetch your allowance. We count connected WooCommerce accounts, completed checks and purchases for 120 days. Checks send the VAT number to Attestwire and EU VIES. Each valid or invalid answer uses one document.', 'attestwire-vat-checks' ); ?>
    <a href="https://attestwire.com/privacy#vat-jobs" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy', 'attestwire-vat-checks' ); ?></a> · <a href="https://attestwire.com/terms" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms', 'attestwire-vat-checks' ); ?></a></p>
    <p><label><input type="checkbox" name="attestwire_private" <?php checked( $private ); ?>> <?php esc_html_e( 'Private mode. Exclude new activity from these reports and stop installation sharing.', 'attestwire-vat-checks' ); ?></label></p>
    <p><button type="submit" class="button button-primary" name="attestwire_action" value="connect"><?php esc_html_e( 'Connect and test', 'attestwire-vat-checks' ); ?></button>
    <?php esc_html_e( 'No allowance used.', 'attestwire-vat-checks' ); ?></p>
    </form></div>
    <?php if ( $sharing || ( $connected && ! $private ) ) : ?>
        <?php if ( ! $sharing && get_option( 'attestwire_vies_dismiss' ) ) : ?>
        <details><summary><?php esc_html_e( 'Optional installation reporting (off)', 'attestwire-vat-checks' ); ?></summary>
        <?php endif; ?>
        <form method="post" class="card"  style="max-width:none">
        <?php wp_nonce_field( 'attestwire_vies_save' ); ?>
        <h2><?php esc_html_e( 'Help us improve WooCommerce setup', 'attestwire-vat-checks' ); ?></h2>
        <p><?php esc_html_e( 'You can check orders with reporting on or off. Optional installation reporting helps us see where setup stops. It sends a random ID with your key and checks. We link its hash to your account for up to 120 days to count connections, first results and purchases by installation. No customer details go into this report. Stop sharing to request deletion.', 'attestwire-vat-checks' ); ?></p>
        <?php if ( $sharing ) : ?>
            <button class="button" name="attestwire_action" value="stop"><?php esc_html_e( 'Stop sharing', 'attestwire-vat-checks' ); ?></button>
        <?php else : ?>
            <button class="button" name="attestwire_action" value="share"><?php esc_html_e( 'Yes, share installation data', 'attestwire-vat-checks' ); ?></button>
            <button class="button" name="attestwire_action" value="dismiss"><?php esc_html_e( 'No thanks', 'attestwire-vat-checks' ); ?></button>
        <?php endif; ?>
        </form>
        <?php if ( ! $sharing && get_option( 'attestwire_vies_dismiss' ) ) : ?></details><?php endif; ?>
    <?php endif; ?>
    <?php if ( ! defined( 'ATTESTWIRE_API_KEY' ) && $config['key'] ) : ?>
        <form method="post"><?php wp_nonce_field( 'attestwire_vies_save' ); ?>
        <p><button class="button-link-delete" name="attestwire_action" value="disconnect"><?php esc_html_e( 'Disconnect and remove saved key', 'attestwire-vat-checks' ); ?></button></p>
        </form>
    <?php endif; ?>
    </div>
    <?php
}
