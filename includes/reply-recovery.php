<?php
/**
 * Replies that finish after the visitor's connection was lost.
 *
 * When a visitor opens another page, or their connection drops, while the
 * chatbot is answering, the server still finishes and saves the reply. The chat
 * script then asks for it here and shows it.
 *
 * @package WPiko_Chatbot
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Saved reply to the visitor's latest message.
 *
 * The message and the time since it was sent must match, so an older reply is
 * never shown as the answer to a message that did not reach the server.
 *
 * @param string $session_id Conversation ID.
 * @param string $message    Message the visitor sent, sanitized like when it was saved.
 * @param int    $elapsed    Seconds since the visitor sent it.
 * @param int    $user_id    Signed-in user, 0 for guests.
 * @return array{status: string, ...} status: none (message not received), waiting, error or done.
 */
function wpiko_chatbot_get_saved_reply($session_id, $message, $elapsed, $user_id)
{
    global $wpdb;

    $now = strtotime(current_time('mysql'));
    $sent = $wpdb->get_row($wpdb->prepare(
        "SELECT id, user_id, message, timestamp FROM `{$wpdb->prefix}wpiko_chatbot_conversations`
         WHERE session_id = %s AND role = 'user' ORDER BY id DESC LIMIT 1",
        $session_id
    ));
    if (!$sent || (int) $sent->user_id !== (int) $user_id || $sent->message !== $message
        || $now - strtotime($sent->timestamp) > $elapsed + 10) {
        return array('status' => 'none');
    }

    $reply = $wpdb->get_row($wpdb->prepare(
        "SELECT role, message, timestamp, openai_response_id FROM `{$wpdb->prefix}wpiko_chatbot_conversations`
         WHERE session_id = %s AND id > %d AND role IN ('assistant', 'error') ORDER BY id ASC LIMIT 1",
        $session_id,
        $sent->id
    ));

    if (!$reply) {
        // A person from the team is answering (Pro live chat): there is no AI reply to wait for.
        if (apply_filters('wpiko_chatbot_skip_ai_response', false, $session_id)) {
            return array('status' => 'done', 'response' => '', 'conversation_id' => $session_id, 'response_id' => null, 'human_takeover' => true);
        }
        return array('status' => 'waiting');
    }

    if ($reply->role === 'error') {
        return array('status' => 'error', 'message' => $reply->message);
    }

    // The ID the next message continues from is saved right after the reply.
    if (empty($reply->openai_response_id) && $now - strtotime($reply->timestamp) < 5) {
        return array('status' => 'waiting');
    }

    return array(
        'status' => 'done',
        'response' => $reply->message,
        'conversation_id' => $session_id,
        'response_id' => $reply->openai_response_id ?: null,
    );
}

/** AJAX: the reply to the visitor's latest message, when it was finished without them. */
function wpiko_chatbot_get_reply_ajax()
{
    check_ajax_referer('wpiko_chatbot_nonce', 'security');

    $session_id = isset($_POST['thread_id']) ? sanitize_text_field(wp_unslash($_POST['thread_id'])) : '';
    $message = isset($_POST['message']) && is_string($_POST['message']) ? sanitize_textarea_field(wp_unslash($_POST['message'])) : '';
    $elapsed = isset($_POST['elapsed']) ? absint($_POST['elapsed']) : 0;

    if ($session_id === '' || $message === '' || !wpiko_chatbot_chat_session_is_bound($session_id)) {
        wp_send_json_success(array('status' => 'none'));
    }

    $reply = wpiko_chatbot_get_saved_reply($session_id, $message, $elapsed, get_current_user_id());
    if ($reply['status'] === 'done') {
        // The same data, through the same filters, as when the reply arrives normally.
        $reply = array_merge(wpiko_chatbot_prepare_frontend_response_data($reply), array('status' => 'done'));
    }

    wp_send_json_success($reply);
}
add_action('wp_ajax_wpiko_chatbot_get_reply', 'wpiko_chatbot_get_reply_ajax');
add_action('wp_ajax_nopriv_wpiko_chatbot_get_reply', 'wpiko_chatbot_get_reply_ajax');
