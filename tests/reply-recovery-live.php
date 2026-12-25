<?php
// Live check, LOCAL SITE ONLY: open as an admin at
// /wp-content/plugins/wpiko-chatbot/tests/reply-recovery-live.php
// Checks which saved reply the chat gets after a page change or a lost connection,
// the database indexes, and that one conversation is looked up only once.
// Uses its own test conversation and removes it. No OpenAI requests; ?lookup=1 also
// sends one real location request.
// Keep tests out of release ZIPs.
require dirname(__DIR__, 4) . '/wp-load.php';

if (!current_user_can('manage_options') || !preg_match('/\.(local|test|localhost)$/', (string) wp_parse_url(home_url(), PHP_URL_HOST))) {
    status_header(403);
    exit('Admins on a local site only.');
}
header('Content-Type: text/plain; charset=utf-8');

global $wpdb;
$table = $wpdb->prefix . 'wpiko_chatbot_conversations';
$session = 'test_recovery_' . strtolower(wp_generate_password(10, false));
$failures = 0;
$check = function ($ok, $label) use (&$failures) {
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    if (!$ok) {
        $failures++;
    }
};
$add = function ($role, $message, $seconds_ago = 0, $extra = array()) use ($wpdb, $table, $session) {
    $wpdb->insert($table, $extra + array(
        'user_id' => 0,
        'session_id' => $session,
        'role' => $role,
        'message' => $message,
        'timestamp' => gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - $seconds_ago),
    ));
    return $wpdb->insert_id;
};
$status = function ($message, $elapsed, $user_id = 0) use ($session) {
    return wpiko_chatbot_get_saved_reply($session, $message, $elapsed, $user_id)['status'];
};
$takeover = false;
add_filter('wpiko_chatbot_skip_ai_response', function ($skip, $id) use (&$takeover, $session) {
    return $id === $session ? $takeover : $skip;
}, 999, 2);

try {
    $check($status('Hi', 5) === 'none', 'unknown conversation');
    $add('user', 'Hi', 300);
    $add('assistant', 'Old answer', 290, array('openai_response_id' => 'resp_old'));
    $check($status('Hi', 5) === 'none', 'an old answer is not used for the same message sent again');
    $check($status('Hi', 300) === 'done', 'coming back later gets the saved answer');
    $add('user', "Where are you? \u{1F600}", 4);
    $check($status("Where are you? \u{1F600}", 4) === 'waiting', 'still answering');
    $check($status('Something else', 4) === 'none', 'another message');
    $check($status("Where are you? \u{1F600}", 4, 5) === 'none', 'another account');
    $takeover = true;
    $check($status("Where are you? \u{1F600}", 4) === 'done', 'a person is answering: nothing to wait for');
    $takeover = false;
    $reply_id = $add('assistant', '<p>In Nicosia.</p>', 0);
    $check($status("Where are you? \u{1F600}", 5) === 'waiting', 'waits for the ID the next message continues from');
    $wpdb->update($table, array('openai_response_id' => 'resp_new'), array('id' => $reply_id));
    $reply = wpiko_chatbot_get_saved_reply($session, "Where are you? \u{1F600}", 5, 0);
    $check($reply === array('status' => 'done', 'response' => '<p>In Nicosia.</p>', 'conversation_id' => $session, 'response_id' => 'resp_new'), 'the finished answer');
    $data = wpiko_chatbot_prepare_frontend_response_data($reply);
    $check($data['response'] !== '' && $data['thread_id'] === $session && $data['response_id'] === 'resp_new', 'same data as a normal reply');
    $add('user', 'Again', 1);
    $add('error', 'The system is currently busy.', 0);
    $reply = wpiko_chatbot_get_saved_reply($session, 'Again', 2, 0);
    $check($reply === array('status' => 'error', 'message' => 'The system is currently busy.'), 'an error instead of an answer');

    // Location: one lookup per conversation, then copied to the later messages.
    $check(wpiko_chatbot_get_conversation_location($session) === null, 'location not looked up yet');
    $add('admin', 'Team message', 0, array('country' => '', 'city' => '', 'region' => ''));
    $check(wpiko_chatbot_get_conversation_location($session) === null, 'team messages do not count');
    $wpdb->query($wpdb->prepare("UPDATE `$table` SET country = 'Cyprus', city = 'Nicosia', region = 'Nicosia' WHERE session_id = %s AND country IS NULL", $session));
    $check(wpiko_chatbot_get_conversation_location($session) === array('country' => 'Cyprus', 'city' => 'Nicosia', 'region' => 'Nicosia'), 'location of the conversation');
    wpiko_chatbot_save_message(0, $session, 'user', 'One more');
    $check($wpdb->get_var($wpdb->prepare("SELECT city FROM `$table` WHERE session_id = %s ORDER BY id DESC LIMIT 1", $session)) === 'Nicosia', 'later messages get it without a new lookup');

    // Database.
    $check(get_option('wpiko_chatbot_db_version') === WPIKO_CHATBOT_DB_VERSION, 'database version saved: ' . WPIKO_CHATBOT_DB_VERSION);
    $indexes = $wpdb->get_col("SHOW INDEX FROM `$table`", 2);
    $check(array_count_values($indexes) == array('PRIMARY' => 1, 'session_id' => 1, 'timestamp' => 1), 'indexes: ' . implode(', ', $indexes));
    $plan = $wpdb->get_row($wpdb->prepare("EXPLAIN SELECT id FROM `$table` WHERE session_id = %s", $session));
    $check($plan->key === 'session_id', 'conversations are found through the index');
    $before = $wpdb->num_queries;
    wpiko_chatbot_maybe_upgrade_database();
    $check($wpdb->num_queries === $before, 'no database check on later page loads');
} finally {
    $wpdb->delete($table, array('session_id' => $session));
}
$check((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `$table` WHERE session_id = %s", $session)) === 0, 'test conversation removed');

// ?lookup=1: one real request to FreeIPAPI, for the address of a university in Cyprus.
if (isset($_GET['lookup'])) {
    $started = microtime(true);
    $location = wpiko_chatbot_lookup_location('194.42.1.1');
    $check($location['country'] === 'Cyprus', 'FreeIPAPI: ' . implode(', ', $location) . ' in ' . round((microtime(true) - $started) * 1000) . ' ms');
}

echo $failures ? "\n$failures FAILED\n" : "\nALL PASS\n";
