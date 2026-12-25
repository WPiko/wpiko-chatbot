<?php
// CLI-only checks of the visitor's IP address behind proxies and of the location
// lookup. No WordPress, database or network: php tests/visitor-ip-location.php
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit; }
define('ABSPATH', '/tmp/');
define('WPIKO_CHATBOT_PLUGIN_FILE', dirname(__DIR__) . '/wpiko-chatbot.php');
define('WPIKO_CHATBOT_VERSION', 'test');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
$location_filter = null;
$http = array();
$requests = array();
function add_action(...$args) {}
function register_deactivation_hook(...$args) {}
function get_option($key, $default = false) { return $default; }
function apply_filters($hook, $value, ...$args) { return $hook === 'wpiko_chatbot_visitor_location' ? $GLOBALS['location_filter'] : $value; }
function sanitize_text_field($s) { return trim(strip_tags($s)); }
function wp_unslash($s) { return $s; }
function wp_remote_get($url, $args) { $GLOBALS['requests'][] = array($url, $args); return $GLOBALS['http']; }
function is_wp_error($r) { return $r === 'error'; }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_remote_retrieve_header($r, $name) { return $name === 'retry-after' && isset($r['wait']) ? $r['wait'] : ''; }
$pause = 0;
function get_transient($key) { return $key === 'wpiko_chatbot_location_pause' && $GLOBALS['pause'] ? '1' : false; }
function set_transient($key, $value, $seconds) { $GLOBALS['pause'] = $seconds; }
require dirname(__DIR__) . '/includes/user-limits.php';
require dirname(__DIR__) . '/includes/visitor-location.php';
$count = 0;
function same($actual, $expected, $label) {
    $GLOBALS['count']++;
    if ($actual !== $expected) { throw new RuntimeException('FAIL: ' . $label . ' (got ' . var_export($actual, true) . ')'); }
}
function ip($remote, $forwarded = '', $cloudflare = '') {
    $_SERVER = array('REMOTE_ADDR' => $remote);
    if ($forwarded !== '') { $_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded; }
    if ($cloudflare !== '') { $_SERVER['HTTP_CF_CONNECTING_IP'] = $cloudflare; }
    return wpiko_chatbot_get_client_ip();
}

// Direct connections: headers anyone can send are ignored.
same(ip('203.0.113.5'), '203.0.113.5', 'direct');
same(ip('203.0.113.5', '198.51.100.9', '198.51.100.8'), '203.0.113.5', 'spoofed headers ignored');
same(ip(''), '', 'no address');
same(ip('bad'), '', 'invalid address');

// Cloudflare.
same(ip('173.245.48.10', '', '203.0.113.7'), '203.0.113.7', 'Cloudflare IPv4');
same(ip('104.23.255.255', '', '203.0.113.7'), '203.0.113.7', 'end of 104.16.0.0/13');
same(ip('104.27.255.255', '', '203.0.113.7'), '203.0.113.7', 'end of 104.24.0.0/14');
same(ip('104.28.0.0', '', '203.0.113.7'), '104.28.0.0', 'just after 104.24.0.0/14');
same(ip('104.15.255.255', '', '203.0.113.7'), '104.15.255.255', 'just before 104.16.0.0/13');
same(ip('2606:4700::1111', '', '2001:db8::5'), '2001:db8::5', 'Cloudflare IPv6');
same(ip('2a06:98c7:ffff::1', '', '203.0.113.7'), '203.0.113.7', 'end of 2a06:98c0::/29');
same(ip('2a06:98c8::1', '', '203.0.113.7'), '2a06:98c8::1', 'just after 2a06:98c0::/29');
same(ip('::ffff:173.245.48.10', '', '203.0.113.7'), '203.0.113.7', 'Cloudflare address written as IPv6');
same(ip('173.245.48.10', '', 'nonsense'), '173.245.48.10', 'invalid Cloudflare header');
same(ip('173.245.48.10'), '173.245.48.10', 'Cloudflare without the header');

// A proxy on the server's own network.
same(ip('127.0.0.1', '203.0.113.5'), '203.0.113.5', 'local proxy');
same(ip('10.0.0.4', '198.51.100.66, 203.0.113.5'), '203.0.113.5', 'the address the proxy added wins over the one sent by the visitor');
same(ip('10.0.0.4', '203.0.113.5, 192.168.1.2'), '203.0.113.5', 'two local proxies');
same(ip('172.17.0.1', '203.0.113.5:51234'), '203.0.113.5', 'address with a port');
same(ip('fd00::1', '2001:db8::9'), '2001:db8::9', 'IPv6 proxy');
same(ip('127.0.0.1', '203.0.113.5, unknown'), '127.0.0.1', 'unreadable entry: keep the connection address');
same(ip('127.0.0.1', '127.0.0.1'), '127.0.0.1', 'local development');
same(ip('127.0.0.1', '198.51.100.66, 162.158.10.10', '203.0.113.7'), '203.0.113.7', 'Cloudflare in front of a local proxy');
same(ip('127.0.0.1', '203.0.113.5', '198.51.100.8'), '203.0.113.5', 'Cloudflare header without Cloudflare');

// Location lookup.
$ok = function ($data) { return array('code' => 200, 'body' => json_encode($data)); };
$unknown = array('country' => '', 'city' => '', 'region' => '');
$http = $ok(array('countryName' => 'Denmark', 'regionName' => 'Central Jutland', 'cityName' => 'Aarhus (Aarhus N)'));
same(wpiko_chatbot_lookup_location('8.8.8.8'), array('country' => 'Denmark', 'city' => 'Aarhus', 'region' => 'Central Jutland'), 'location');
same($requests[0][0], 'https://free.freeipapi.com/api/v1/json/8.8.8.8', 'HTTPS address with only the IP');
same($requests[0][1]['user-agent'], 'WPiko AI Chatbot/test', 'the site address is not sent');
$http = $ok(array('countryName' => null, 'regionName' => '-', 'cityName' => array('x')));
same(wpiko_chatbot_lookup_location('8.8.8.8'), $unknown, 'missing values');
$http = array('code' => 404, 'body' => '');
same(wpiko_chatbot_lookup_location('8.8.8.8'), $unknown, 'address the service does not know');
same($pause, 0, 'which is not a problem with the service');
foreach (array(
    array('error', 60, 'unreachable'),
    array(array('code' => 429, 'body' => ''), 60, 'too many requests'),
    array(array('code' => 429, 'body' => '', 'wait' => '300'), 300, 'too many requests, with a waiting time'),
    array(array('code' => 429, 'body' => '', 'wait' => '999999'), 3600, 'waiting time of an hour at most'),
    array(array('code' => 503, 'body' => ''), 60, 'not available'),
    array(array('code' => 200, 'body' => '<html>'), 60, 'not an answer'),
) as $case) {
    $pause = 0;
    $http = $case[0];
    same(wpiko_chatbot_lookup_location('8.8.8.8'), null, $case[2] . ': tried again later');
    same($pause, $case[1], $case[2] . ': pause');
}
$sent = count($requests);
$http = $ok(array('countryName' => 'Cyprus'));
same(wpiko_chatbot_lookup_location('8.8.8.8'), null, 'paused');
same(count($requests), $sent, 'no requests during the pause');
$pause = 0;
same(wpiko_chatbot_lookup_location('8.8.8.8')['country'], 'Cyprus', 'works again after the pause');
$sent = count($requests);
foreach (array('127.0.0.1', '10.1.2.3', '::1', 'fd00::1', '') as $local) {
    same(wpiko_chatbot_lookup_location($local), $unknown, 'local address');
}
same(count($requests), $sent, 'local addresses are never sent');
$location_filter = array('country' => 'Cyprus', 'city' => 'Nicosia');
same(wpiko_chatbot_lookup_location('8.8.8.8'), array('country' => 'Cyprus', 'city' => 'Nicosia', 'region' => ''), 'another source through the filter');
same(count($requests), $sent, 'FreeIPAPI is not asked then');
same(wpiko_chatbot_visitor_location_enabled(), true, 'on by default, as before');
echo "PASS: $count visitor IP and location assertions; no network calls.\n";
