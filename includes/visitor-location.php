<?php
/**
 * Visitor location: country, region and city of each conversation.
 *
 * Looked up once per conversation, after the visitor got the reply, from the
 * FreeIPAPI service (freeipapi.com). The owner can turn it off under
 * Monitor → Conversations → Visitor location.
 *
 * @package WPiko_Chatbot
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Whether the location of visitors is looked up.
 *
 * @return bool
 */
function wpiko_chatbot_visitor_location_enabled()
{
    return get_option('wpiko_chatbot_visitor_location', '1') === '1';
}

/**
 * Location saved with a conversation's earlier messages.
 *
 * Empty strings mean it was looked up but could not be found, so it is not
 * asked again. Team and system messages (Pro) are always saved without one.
 *
 * @param string $session_id Conversation ID.
 * @return array{country: string, city: string, region: string}|null Null when it was not looked up yet.
 */
function wpiko_chatbot_get_conversation_location($session_id)
{
    global $wpdb;

    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT country, city, region FROM `{$wpdb->prefix}wpiko_chatbot_conversations`
         WHERE session_id = %s AND country IS NOT NULL AND role IN ('user', 'assistant', 'error')
         ORDER BY id ASC LIMIT 1",
        $session_id
    ), ARRAY_A);

    return $row ? array_map('strval', $row) : null;
}

/**
 * Look up the approximate location of an IP address.
 *
 * @param string $ip IP address.
 * @return array{country: string, city: string, region: string}|null Empty strings when the
 *               location is not known, null when the service could not be asked now.
 */
function wpiko_chatbot_lookup_location($ip)
{
    $unknown = array('country' => '', 'city' => '', 'region' => '');

    /**
     * Filter the visitor's location before FreeIPAPI is asked.
     *
     * Return an array with country, city and region to use another source,
     * for example a location database on your own server.
     *
     * @param array|null $location Null to look it up as usual.
     * @param string     $ip       Visitor's IP address.
     */
    $location = apply_filters('wpiko_chatbot_visitor_location', null, $ip);

    if (!is_array($location)) {
        // Local and private addresses have no location.
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return $unknown;
        }

        // The service was busy or unreachable a moment ago.
        if (get_transient('wpiko_chatbot_location_pause')) {
            return null;
        }

        $response = wp_remote_get('https://free.freeipapi.com/api/v1/json/' . $ip, array(
            'timeout' => 3,
            // WordPress would add the site's address to its own user agent.
            'user-agent' => 'WPiko AI Chatbot/' . WPIKO_CHATBOT_VERSION,
            'headers' => array('Accept' => 'application/json'),
        ));
        $status = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $data = $status === 200 ? json_decode(wp_remote_retrieve_body($response), true) : null;
        if (in_array($status, array(400, 404, 422), true)) {
            return $unknown; // Nothing is known about this address.
        }
        if (!is_array($data)) {
            // Too many requests (60 a minute for each server) or not available: leave it
            // alone for a minute, or for as long as it asks.
            $wait = $status === 0 ? 0 : (int) wp_remote_retrieve_header($response, 'retry-after');
            set_transient('wpiko_chatbot_location_pause', '1', max(MINUTE_IN_SECONDS, min(HOUR_IN_SECONDS, $wait)));
            return null;
        }
        $location = array(
            'country' => isset($data['countryName']) ? $data['countryName'] : '',
            // "Aarhus (Aarhus N)": the district is not needed and would split a city in the reports.
            'city' => isset($data['cityName']) && is_string($data['cityName']) ? preg_replace('/\s*\([^()]*\)$/u', '', $data['cityName']) : '',
            'region' => isset($data['regionName']) ? $data['regionName'] : '',
        );
    }

    foreach ($unknown as $key => $empty) {
        $value = isset($location[$key]) && is_string($location[$key]) ? sanitize_text_field($location[$key]) : '';
        // The columns hold 100 characters.
        $unknown[$key] = $value === '-' ? '' : (function_exists('mb_substr') ? mb_substr($value, 0, 100, 'UTF-8') : substr($value, 0, 100));
    }

    return $unknown;
}

/**
 * Look up the location of a conversation when the request ends, so the visitor
 * never waits for it.
 *
 * @param string $session_id Conversation ID.
 * @return void
 */
function wpiko_chatbot_queue_location_lookup($session_id)
{
    static $queued = array();

    if ($session_id === null || $session_id === '' || isset($queued[$session_id])) {
        return;
    }
    $queued[$session_id] = true;

    $ip = wpiko_chatbot_get_client_ip();
    add_action('shutdown', function () use ($session_id, $ip) {
        global $wpdb;

        // Send the response first: the visitor's browser is done here.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }

        $location = wpiko_chatbot_lookup_location($ip);
        if ($location === null) {
            return; // Tried again with the conversation's next message.
        }
        $wpdb->query($wpdb->prepare(
            "UPDATE `{$wpdb->prefix}wpiko_chatbot_conversations`
             SET country = %s, city = %s, region = %s
             WHERE session_id = %s AND country IS NULL",
            $location['country'],
            $location['city'],
            $location['region'],
            $session_id
        ));
    }, 100);
}

/**
 * "Visitor location" card under Monitor → Conversations.
 *
 * @return void
 */
function wpiko_chatbot_visitor_location_settings()
{
    if (isset($_POST['visitor_location_nonce']) && wp_verify_nonce(sanitize_key($_POST['visitor_location_nonce']), 'save_visitor_location') && current_user_can('manage_options')) {
        update_option('wpiko_chatbot_visitor_location', isset($_POST['visitor_location']) ? '1' : '0');
        echo '<div class="notice notice-success"><p>' . esc_html__('Visitor location setting saved.', 'wpiko-chatbot') . '</p></div>';
    }
    ?>
    <div class="visitor-location-section wpiko-chatbot-settings-card">
        <div class="wpiko-settings-card-header">
            <div class="wpiko-settings-card-heading">
                <h2 class="wpiko-chatbot-settings-card-title"><?php esc_html_e('Visitor location', 'wpiko-chatbot'); ?></h2>
            </div>
        </div>
        <form method="post" action="" class="visitor-location-form wpiko-chatbot-settings-form">
            <?php wp_nonce_field('save_visitor_location', 'visitor_location_nonce'); ?>
            <label class="wpiko-chatbot-settings-switch" for="wpiko-visitor-location">
                <input type="checkbox" role="switch" name="visitor_location" id="wpiko-visitor-location" aria-describedby="wpiko-visitor-location-help" <?php checked(wpiko_chatbot_visitor_location_enabled()); ?>>
                <span class="wpiko-chatbot-settings-switch__track" aria-hidden="true"></span>
                <span class="wpiko-chatbot-settings-switch__label"><?php esc_html_e('Find out where visitors are from', 'wpiko-chatbot'); ?></span>
            </label>
            <div class="wpiko-chatbot-settings-field-description" id="wpiko-visitor-location-help">
                <p><?php esc_html_e('Shows the visitor\'s city and country in the conversation details and, for guests, in Recent activity on the Dashboard.', 'wpiko-chatbot'); ?></p>
                <p><?php esc_html_e('The visitor\'s IP address is sent once per conversation to FreeIPAPI, a service in Germany. It is not saved with the conversation. Mention this in your privacy policy, or turn it off.', 'wpiko-chatbot'); ?></p>
            </div>
            <input type="submit" class="button visitor-location-save wpiko-chatbot-settings-save" value="<?php esc_attr_e('Save Settings', 'wpiko-chatbot'); ?>">
        </form>
    </div>
    <?php
}
