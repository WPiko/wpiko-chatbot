<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Chat abuse controls. Custom limits default on; mandatory safety limits also
 * protect installations that previously disabled limits or saved zero caps.
 * Database reservations are atomic and independent of the object cache.
 */
function wpiko_chatbot_user_limits_enabled()
{
    return get_option('wpiko_chatbot_user_limits_enabled', '1') === '1';
}

/** Install on upgrades as well as activation, without changing saved preferences. */
function wpiko_chatbot_install_rate_limits()
{
    global $wpdb;
    if (get_option('wpiko_chatbot_rate_limits_schema') !== '1') {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'wpiko_chatbot_rate_limits';
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            bucket_key varchar(64) NOT NULL,
            request_count bigint unsigned NOT NULL DEFAULT 0,
            expires_at bigint unsigned NOT NULL,
            PRIMARY KEY  (bucket_key),
            KEY expires_at (expires_at)
        ) $charset;");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            return; // Requests fail closed if storage could not be installed.
        }
        add_option('wpiko_chatbot_user_limits_enabled', '1');
        add_option('wpiko_chatbot_user_limits_hourly', 20);
        add_option('wpiko_chatbot_user_limits_daily', 100);
        add_option('wpiko_chatbot_user_limits_site_daily', 1000);
        update_option('wpiko_chatbot_rate_limits_schema', '1', false);
    }
    if (!wp_next_scheduled('wpiko_chatbot_cleanup_rate_limits')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'wpiko_chatbot_cleanup_rate_limits');
    }
}
add_action('init', 'wpiko_chatbot_install_rate_limits');

function wpiko_chatbot_cleanup_rate_limits()
{
    global $wpdb;
    $table = $wpdb->prefix . 'wpiko_chatbot_rate_limits';
    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix and a fixed string; values use placeholders.
    $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE expires_at <= %d LIMIT 10000", time()));
    // phpcs:enable
}
add_action('wpiko_chatbot_cleanup_rate_limits', 'wpiko_chatbot_cleanup_rate_limits');

function wpiko_chatbot_deactivate_rate_limits()
{
    wp_clear_scheduled_hook('wpiko_chatbot_cleanup_rate_limits');
}
register_deactivation_hook(WPIKO_CHATBOT_PLUGIN_FILE, 'wpiko_chatbot_deactivate_rate_limits');

/** Reserve one request, or reject it. No read/check/write race or cache dependency. */
function wpiko_chatbot_rate_limit_reserve($scope, $identity, $limit, $window)
{
    global $wpdb;
    $table = $wpdb->prefix . 'wpiko_chatbot_rate_limits';
    $key = hash_hmac('sha256', $scope . ':' . $identity, wp_salt('auth'));
    $now = time();
    $expires = $now + $window;
    $previous = $wpdb->suppress_errors(true);
    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix and a fixed string; values use placeholders.
    $inserted = $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO $table (bucket_key, request_count, expires_at) VALUES (%s, 0, %d)",
        $key, $expires
    ));
    // phpcs:enable
    $reserved = false;
    if ($inserted !== false) {
        // The condition and increment execute under the database's row lock.
        // Assignment order matters: evaluate the old expiry before replacing it.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from $wpdb->prefix and a fixed string; values use placeholders.
        $reserved = $wpdb->query($wpdb->prepare(
            "UPDATE $table
             SET request_count = IF(expires_at <= %d, 1, request_count + 1),
                 expires_at = IF(expires_at <= %d, %d, expires_at)
             WHERE bucket_key = %s AND (expires_at <= %d OR request_count < %d)",
            $now, $now, $expires, $key, $now, $limit
        ));
        // phpcs:enable
    }
    $wpdb->suppress_errors($previous);
    return $reserved === 1;
}

/**
 * Default friendly message shown when a visitor hits the limit.
 *
 * @return string
 */
function wpiko_chatbot_user_limits_default_message()
{
    return __('You have reached the maximum number of messages allowed. Please try again later.', 'wpiko-chatbot');
}

/**
 * Get the configured friendly message (falls back to the default).
 *
 * @return string
 */
function wpiko_chatbot_user_limits_get_message()
{
    $message = trim((string) get_option('wpiko_chatbot_user_limits_message', ''));

    if ($message === '') {
        $message = wpiko_chatbot_user_limits_default_message();
    }

    return $message;
}

/**
 * Cloudflare's addresses, from https://www.cloudflare.com/ips/ (last changed September 2023).
 *
 * @return string[]
 */
function wpiko_chatbot_cloudflare_ranges()
{
    return array(
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    );
}

/**
 * Whether an IP address is in one of the ranges.
 *
 * @param string   $ip     Valid IPv4 or IPv6 address.
 * @param string[] $ranges Ranges in CIDR notation.
 * @return bool
 */
function wpiko_chatbot_ip_in_ranges($ip, $ranges)
{
    $address = inet_pton($ip);
    foreach ($ranges as $range) {
        list($network, $bits) = explode('/', $range);
        $network = inet_pton($network);
        if (strlen($network) !== strlen($address)) {
            continue; // One is IPv4, the other IPv6.
        }
        $bytes = (int) floor($bits / 8);
        if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            continue;
        }
        $rest = $bits % 8;
        if ($rest === 0 || (ord($address[$bytes]) >> (8 - $rest)) === (ord($network[$bytes]) >> (8 - $rest))) {
            return true;
        }
    }
    return false;
}

/**
 * Visitor's address when the connection comes from a proxy that can be trusted.
 *
 * Anyone can send these headers, so they only count when the connection itself
 * comes from the server's own network (a proxy in front of WordPress) or from
 * Cloudflare. In X-Forwarded-For, each proxy adds the address it saw at the
 * end, so the last public one is used; what a visitor sends comes before it.
 *
 * @param string $ip Valid REMOTE_ADDR.
 * @return string
 */
function wpiko_chatbot_resolve_proxied_ip($ip)
{
    $internal = array('10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '::1/128', 'fc00::/7', 'fe80::/10');

    // IPv4 addresses written as IPv6 (::ffff:192.0.2.1).
    $seen = preg_replace('/^::ffff:(?=\d+\.)/i', '', $ip);

    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR']) && wpiko_chatbot_ip_in_ranges($seen, $internal)) {
        $forwarded = array_reverse(explode(',', sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR']))));
        foreach ($forwarded as $candidate) {
            // Some proxies add the port: 192.0.2.1:5678.
            $candidate = preg_replace('/^(\d+\.\d+\.\d+\.\d+):\d+$/', '$1', trim($candidate));
            if (!filter_var($candidate, FILTER_VALIDATE_IP)) {
                break;
            }
            if (!wpiko_chatbot_ip_in_ranges($candidate, $internal)) {
                $ip = $seen = $candidate;
                break;
            }
        }
    }

    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && wpiko_chatbot_ip_in_ranges($seen, wpiko_chatbot_cloudflare_ranges())) {
        $visitor = trim(sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_CONNECTING_IP'])));
        if (filter_var($visitor, FILTER_VALIDATE_IP)) {
            $ip = $visitor;
        }
    }

    return $ip;
}

/**
 * Resolve the visitor's IP address.
 *
 * Uses REMOTE_ADDR, which cannot be spoofed at the TCP level, and the visitor's
 * address behind Cloudflare or a proxy on the server's own network. Sites behind
 * another CDN can set it through the 'wpiko_chatbot_client_ip' filter.
 *
 * @return string Validated IP address, or empty string if none could be determined.
 */
function wpiko_chatbot_get_client_ip()
{
    $ip = isset($_SERVER['REMOTE_ADDR'])
        ? trim(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])))
        : '';

    if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = '';
    }
    if ($ip !== '') {
        $ip = wpiko_chatbot_resolve_proxied_ip($ip);
    }

    /**
     * Filter the detected client IP used for per-IP rate limiting and the visitor's location.
     *
     * @param string $ip Validated IP address (may be empty).
     */
    $ip = apply_filters('wpiko_chatbot_client_ip', $ip);

    if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = '';
    }

    return $ip;
}

/**
 * Determine whether the limit should be bypassed for this conversation.
 *
 * Bypasses custom limits while an admin handles the conversation through Pro.
 * Safety counters still count these requests and can block them.
 *
 * @param string|null $conversation_id Current conversation/session ID.
 * @return bool
 */
function wpiko_chatbot_user_limits_should_bypass($conversation_id)
{
    $bypass = false;

    if (!empty($conversation_id)
        && function_exists('wpiko_chatbot_pro_is_takeover_active')
        && wpiko_chatbot_pro_is_takeover_active($conversation_id)
    ) {
        $bypass = true;
    }

    /**
     * Filter whether the per-IP request limit is bypassed for a conversation.
     *
     * @param bool        $bypass          Whether to bypass the limit.
     * @param string|null $conversation_id Current conversation/session ID.
     */
    return (bool) apply_filters('wpiko_chatbot_user_limit_bypass', $bypass, $conversation_id);
}

/**
 * Reserve capacity before any paid chat request, for guests and signed-in users.
 * Partial reservations are deliberately not refunded: failures and concurrent
 * requests cannot be used to create extra capacity. Missing IP/storage fails closed.
 */
function wpiko_chatbot_user_limits_check_and_record($conversation_id = null)
{
    $blocked = array('allowed' => false, 'message' => wpiko_chatbot_user_limits_get_message());
    $ip = wpiko_chatbot_get_client_ip();
    if ($ip === '') {
        return $blocked;
    }
    // Canonicalize equivalent IPv6 spellings and IPv4-mapped IPv6 addresses.
    $packed = inet_pton($ip);
    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        $packed = substr($packed, 12);
    }
    $identity = bin2hex($packed);
    $hourly = 60;
    $daily = 300;
    if (wpiko_chatbot_user_limits_enabled() && !wpiko_chatbot_user_limits_should_bypass($conversation_id)) {
        $custom_hourly = (int) get_option('wpiko_chatbot_user_limits_hourly', 20);
        $custom_daily = (int) get_option('wpiko_chatbot_user_limits_daily', 100);
        if ($custom_hourly > 0) {
            $hourly = min($hourly, $custom_hourly);
        }
        if ($custom_daily > 0) {
            $daily = min($daily, $custom_daily);
        }
    }
    $site_daily = (int) get_option('wpiko_chatbot_user_limits_site_daily', 1000);
    if ($site_daily <= 0) {
        $site_daily = 1000;
    }
    $windows = array(
        array('minute', $identity, 10, MINUTE_IN_SECONDS),
        array('hour', $identity, $hourly, HOUR_IN_SECONDS),
        array('day', $identity, $daily, DAY_IN_SECONDS),
        array('site_day', 'all', $site_daily, DAY_IN_SECONDS),
    );
    foreach ($windows as $window) {
        if (!wpiko_chatbot_rate_limit_reserve($window[0], $window[1], $window[2], $window[3])) {
            return $blocked;
        }
    }
    return array('allowed' => true);
}
