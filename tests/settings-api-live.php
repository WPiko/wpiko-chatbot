<?php
// Live check, LOCAL SITE ONLY: open as an admin at
// /wp-content/plugins/wpiko-chatbot/tests/settings-api-live.php
// Checks the settings and knowledge API that WPiko MCP uses (includes/class-settings-api.php and
// includes/class-knowledge-api.php), as on a site without Pro: reading, checking, saving and
// undoing settings, Quick learn, files, and the background jobs with their failures.
// OpenAI is faked, so nothing is sent. The chatbot's settings are put back at the end (after a
// run that was cut off: at the next run). Instead, ?remote=1 reads the real files at OpenAI,
// ?upload=1 uploads, reads and deletes a real PDF, Word and text file, and ?background=add (then
// status, remove, status) teaches one real test page through WP-Cron.
// Keep tests out of release ZIPs.
require dirname(__DIR__, 4) . '/wp-load.php';

if (!current_user_can('manage_options') || !preg_match('/\.(local|test|localhost)$/', (string) wp_parse_url(home_url(), PHP_URL_HOST))) {
    status_header(403);
    exit('Admins on a local site only.');
}
header('Content-Type: text/plain; charset=utf-8');

// ?remote=1: only reads the real files at OpenAI (nothing is changed) and shows how their text comes back.
if (isset($_GET['remote'])) {
    $start = microtime(true);
    $list = WPiko_Chatbot_Knowledge_API::files();
    if (is_wp_error($list)) {
        exit('OpenAI: ' . $list->get_error_message());
    }
    printf("%d files in %.1f s, %d without a name yet\n", count($list['files']), microtime(true) - $start, $list['unnamed']);
    foreach ($list['files'] as $file) {
        $start = microtime(true);
        $text = WPiko_Chatbot_Knowledge_API::file_text($file['id']);
        printf("\n%s (%s, %s): %s\n", $file['name'], $file['source'], $file['status'], is_wp_error($text) ? $text->get_error_message() : sprintf('%d characters in %.1f s, %s: %s…', mb_strlen($text['text']), microtime(true) - $start, $text['complete'] ? 'complete' : 'not complete', mb_substr(preg_replace('/\s+/', ' ', $text['text']), 0, 120)));
    }
    exit;
}

// ?upload=1: uploads a small PDF, a Word file and a long text file to the real OpenAI, the way File
// Management does, reads their text back and deletes them again.
if (isset($_GET['upload'])) {
    set_time_limit(300);
    require_once ABSPATH . 'wp-admin/includes/file.php';
    $report = function ($ok, $label) {
        echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    };
    // Two pages of a minimal PDF.
    $objects = array('<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 >>');
    foreach (array('WPK price list. Olive oil 1 liter costs 12.50 euro.', 'Second page. Delivery to Cyprus takes 4 days.') as $index => $line) {
        $stream = "BT /F1 14 Tf 60 740 Td ($line) Tj ET";
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents ' . (4 + 2 * $index) . ' 0 R /Resources << /Font << /F1 7 0 R >> >> >>';
        $objects[] = '<< /Length ' . strlen($stream) . " >>\nstream\n$stream\nendstream";
    }
    $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
    $pdf = "%PDF-1.4\n";
    $offsets = '';
    foreach ($objects as $index => $object) {
        $offsets .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= ($index + 1) . " 0 obj\n$object\nendobj\n";
    }
    $pdf .= "xref\n0 8\n0000000000 65535 f \n$offsets" . "trailer\n<< /Size 8 /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF";

    $word_path = wp_tempnam('wpk.docx');
    $zip = new ZipArchive();
    $zip->open($word_path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>WPK returns policy: 14 days.</w:t></w:r></w:p><w:p><w:r><w:t>Το κατάστημα είναι ανοιχτό 9 με 5.</w:t></w:r></w:p></w:body></w:document>');
    $zip->close();

    // Long enough for several of OpenAI's overlapping pieces: every line must come back once.
    $lines = array();
    for ($i = 1; $i <= 600; $i++) {
        $lines[] = "Line $i of the WPK handbook says that product number $i is kept on shelf " . ($i * 7) . '.';
    }
    $long = implode("\n", $lines);

    $files = array(
        'wpk-api-price-list.pdf' => array('application/pdf', $pdf, array('12.50 euro', 'Cyprus takes 4 days')),
        'wpk-api-returns.docx' => array('application/vnd.openxmlformats-officedocument.wordprocessingml.document', file_get_contents($word_path), array('returns policy: 14 days', 'Το κατάστημα είναι ανοιχτό')),
        'wpk-api-handbook.txt' => array('text/plain', $long, array('Line 1 of', 'Line 600 of')),
    );
    unlink($word_path);
    foreach ($files as $name => $file) {
        echo "\n$name\n";
        $path = wp_tempnam($name);
        file_put_contents($path, $file[1]);
        $uploaded = wpiko_chatbot_upload_file_to_responses(array('tmp_name' => $path, 'name' => $name, 'type' => $file[0], 'size' => strlen($file[1])));
        unlink($path);
        $report(!empty($uploaded['success']), 'uploaded' . (empty($uploaded['success']) ? ': ' . $uploaded['message'] : ' (' . $uploaded['index_status'] . ')'));
        if (empty($uploaded['file_id'])) {
            continue;
        }
        $id = $uploaded['file_id'];
        try {
            $list = WPiko_Chatbot_Knowledge_API::files();
            $listed = is_wp_error($list) ? array() : current(wp_list_filter($list['files'], array('id' => $id)));
            $report($listed && $listed['name'] === $name && $listed['source'] === 'uploaded', 'listed as an uploaded file' . ($listed ? ': ' . $listed['name'] . ', ' . size_format($listed['bytes']) . ', ' . $listed['source'] : ''));
            $text = WPiko_Chatbot_Knowledge_API::file_text($id);
            if (is_wp_error($text)) {
                $report(false, 'text: ' . $text->get_error_message());
                continue;
            }
            foreach ($file[2] as $part) {
                $report(strpos($text['text'], $part) !== false, 'its text has "' . $part . '"');
            }
            if ($file[1] === $long) {
                preg_match_all('/Line (\d+) of/', $text['text'], $found);
                $report(count($found[1]) === 600 && count(array_unique($found[1])) === 600, 'every line once: ' . count($found[1]) . ' lines, ' . count(array_unique($found[1])) . ' different');
            }
            $report($text['complete'], mb_strlen($text['text']) . ' characters, complete: ' . mb_substr(preg_replace('/\s+/', ' ', $text['text']), 0, 160));
        } finally {
            $deleted = wpiko_chatbot_delete_responses_file($id);
            $report(!empty($deleted['success']), 'deleted again');
        }
    }
    exit;
}

// ?background=add, status, remove: teaches one real test page through WP-Cron and OpenAI, and forgets it.
if (isset($_GET['background'])) {
    $title = 'WPK API background test';
    $found = get_posts(array('post_type' => 'page', 'title' => $title, 'numberposts' => 1));
    if ($_GET['background'] === 'add' && !$found) {
        $id = wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => '<!-- wp:paragraph --><p>Test page: the test number is 4711.</p><!-- /wp:paragraph -->'));
        $result = WPiko_Chatbot_Knowledge_API::set_pages(array($id => 'add'));
        exit(is_wp_error($result) ? $result->get_error_message() : 'Added in the background. Look with ?background=status, then ?background=remove.');
    }
    if (!$found) {
        exit('No test page.');
    }
    $id = $found[0]->ID;
    if ($_GET['background'] === 'remove') {
        $result = WPiko_Chatbot_Knowledge_API::set_pages(array($id => 'remove'));
        exit(is_wp_error($result) ? $result->get_error_message() : 'Forgotten in the background. ?background=status deletes the test page once that is done.');
    }
    $item = current(wp_list_filter(WPiko_Chatbot_Knowledge_API::pages(), array('id' => $id)));
    print_r(array_intersect_key($item, array_flip(array('in_knowledge', 'source', 'job', 'job_error'))));
    if (!$item['in_knowledge'] && $item['job'] === '') {
        wp_delete_post($id, true);
        echo 'The chatbot does not know it (any more): test page deleted.';
    }
    exit;
}

global $wpdb;
$failures = 0;
$check = function ($ok, $label) use (&$failures) {
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    if (!$ok) {
        $failures++;
    }
};
$error = function ($result) {
    return is_wp_error($result) ? $result->get_error_message() : '';
};

// The chatbot's options as they are now, kept in the database until they are put back.
$read_options = function () use ($wpdb) {
    return $wpdb->get_results("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'wpiko\\_chatbot\\_%' ORDER BY option_name", ARRAY_A);
};
$restore = function ($rows) use ($wpdb) {
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'wpiko\\_chatbot\\_%'");
    foreach ($rows as $row) {
        $wpdb->insert($wpdb->options, $row);
    }
    delete_option('wpikotest_chatbot_options');
    wp_cache_flush();
};
$left = get_option('wpikotest_chatbot_options');
if (is_array($left)) {
    $restore($left);
    echo "Put back the settings of a run that was cut off.\n\n";
}
$original = $read_options();
update_option('wpikotest_chatbot_options', $original, false);

// Its own instructions table: only the prefix of the plugin's table names changes for the test.
$real_prefix = $wpdb->prefix;
$wpdb->prefix = 'wpikotest_';
wpiko_chatbot_create_database_tables();

// No Pro.
add_filter('wpiko_chatbot_knowledge_provider', '__return_empty_string', PHP_INT_MAX);
add_filter('wpiko_chatbot_site_knowledge_covered_pages', '__return_empty_array', PHP_INT_MAX);

// OpenAI in memory: files by ID.
$openai = array('files' => array(), 'down' => false, 'requests' => 0, 'next' => 1);
add_filter('pre_http_request', function ($pre, $args, $url) use (&$openai) {
    if (strpos($url, 'https://api.openai.com/') !== 0) {
        return new WP_Error('test', 'Test: no other requests.');
    }
    $openai['requests']++;
    if ($openai['down']) {
        return new WP_Error('test', 'Test: no connection.');
    }
    $path = substr($url, strlen('https://api.openai.com/v1/'));
    $method = isset($args['method']) ? $args['method'] : 'GET';
    $code = 200;
    $body = array('id' => 'vs_test', 'status' => 'completed');
    if ($path === 'files' && $method === 'POST') {
        preg_match('/filename="([^"]+)"/', $args['body'], $name);
        $parts = explode("\r\n\r\n", $args['body']);
        $id = 'file-test' . $openai['next']++;
        $openai['files'][$id] = array('name' => $name[1], 'text' => end($parts), 'in_store' => false);
        $body = array('id' => $id, 'bytes' => strlen(end($parts)));
    } elseif (preg_match('#^vector_stores/[^/]+/files$#', $path) && $method === 'POST') {
        $data = json_decode($args['body'], true);
        $openai['files'][$data['file_id']]['in_store'] = true;
        $body = array('id' => $data['file_id']);
    } elseif (preg_match('#^vector_stores/[^/]+/files\?#', $path)) {
        $body = array('data' => array(), 'has_more' => false);
        foreach ($openai['files'] as $id => $file) {
            if ($file['in_store']) {
                $body['data'][] = array('id' => $id, 'created_at' => 1700000000, 'status' => 'completed');
            }
        }
    } elseif (preg_match('#files/([^/]+)(/content)?$#', $path, $match)) {
        if (!isset($openai['files'][$match[1]])) {
            $code = 404;
            $body = array('error' => array('message' => 'No such file.'));
        } elseif ($method === 'DELETE') {
            if (strpos($path, 'files/') === 0) {
                unset($openai['files'][$match[1]]);
            }
            $body = array('deleted' => true);
        } elseif (isset($match[2])) {
            $body = array('data' => array(array('type' => 'text', 'text' => $openai['files'][$match[1]]['text'])), 'has_more' => false);
        } else {
            $body = array('id' => $match[1], 'filename' => $openai['files'][$match[1]]['name'], 'bytes' => strlen($openai['files'][$match[1]]['text']), 'status' => 'completed');
        }
    }
    return array('headers' => array(), 'body' => wp_json_encode($body), 'response' => array('code' => $code, 'message' => ''), 'cookies' => array(), 'filename' => null);
}, PHP_INT_MAX, 3);

$api = 'WPiko_Chatbot_Settings_API';
$knowledge = 'WPiko_Chatbot_Knowledge_API';
$posts = array();
$page = function ($title, $text, $args = array()) use (&$posts) {
    $id = wp_insert_post(wp_slash($args + array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => "<!-- wp:paragraph --><p>$text</p><!-- /wp:paragraph -->")));
    $posts[] = $id;
    return $id;
};

try {
    echo 'PHP ' . PHP_VERSION . "\n\nSettings\n";
    update_option('wpiko_chatbot_responses_vector_store_id', 'vs_test');
    foreach (array('responses_assistant_type', 'responses_website_specialization', 'assistant_type', 'website_specialization', 'site_knowledge', 'user_limits_site_daily', 'proactive_heading', 'questions') as $name) {
        delete_option('wpiko_chatbot_' . $name);
    }
    $fields = $api::fields();
    $values = $api::values();
    $check(count($fields) > 60 && array_keys($fields) === array_keys($values) && !array_diff(array_unique(wp_list_pluck($fields, 'group')), array_keys($api::groups())), count($fields) . ' settings, each with a value and a known group');
    $dump = wp_json_encode($values) . wp_json_encode(array_keys($fields)) . wp_json_encode($api::status());
    $check(strpos($dump, 'sk-') === false && !preg_grep('/key|secret|license/i', array_keys($fields)) && strpos($dump, (string) get_option('wpiko_chatbot_api_key')) === false, 'no key or license among them');
    $own = array_filter($fields, function ($field) { return $field['writable'] && $field['type'] !== 'action'; });
    $bad = array();
    foreach ($api::values(array_keys($own)) as $key => $value) {
        $clean = $api::clean($key, $value);
        if (is_wp_error($clean) && $key !== 'style_preset') {
            $bad[] = $key . ': ' . $clean->get_error_message();
        }
    }
    $check(!$bad, 'every current value passes its own check ' . implode('; ', $bad));

    $refused = array(
        array('nope', 'x'), array('conversation_memory', '30d'), array('assistant_tone', 'angry'), array('model', 'gpt-1'), array('limit_hourly', 61), array('limit_site_daily', 0),
        array('limit_daily', '10 per day'), array('color_primary_color', 'blue'), array('chatbot_image', 'https://example.com/evil.png'), array('welcome_message', str_repeat('a', 301)),
        array('menu_new_chat', ''), array('excluded_paths', "about us"), array('style_preset', 'custom'), array('greeting_enabled', 'maybe'), array('welcome_message', array('x')),
        array('suggested_questions', str_repeat("Question?\n", 21)),
    );
    foreach ($refused as $case) {
        $result = $api::update(array('welcome_message' => 'Must not be saved', $case[0] => $case[1]));
        $check(is_wp_error($result) && $api::values(array('welcome_message'))['welcome_message'] !== 'Must not be saved', 'refused, nothing saved: ' . $case[0] . ' → ' . $error($result));
    }

    $before = $api::values();
    $new = array(
        'assistant_type' => 'AI sales assistant', 'website_specialization' => 'olive oil & "gifts"', 'assistant_tone' => 'casual', 'topic_focus' => 'any', 'specific_instructions' => "Say \"hello\".\nPath C:\\temp stays.",
        'welcome_message' => 'Γεια σας! It\'s us.', 'suggested_questions' => " Do you ship? \n\nOpening hours?", 'error_server_busy' => 'Busy, it\'s full.', 'limit_enabled' => null,
        'greeting_enabled' => true, 'greeting_heading' => '', 'greeting_delay' => '12', 'greeting_show_input' => false, 'floating_position' => 'top-left', 'exclude_cart' => true, 'excluded_paths' => "/about/\n" . home_url('/contact/'),
        'color_primary_color' => '#AA0000', 'show_user_border' => false, 'limit_site_daily' => 500, 'menu_new_chat' => 'Νέα συνομιλία',
    );
    unset($new['limit_enabled']);
    $check($api::update($new) === true, 'many settings are saved at once');
    $after = $api::values();
    $expected = array_merge($new, array('suggested_questions' => "Do you ship?\nOpening hours?", 'greeting_delay' => 12, 'excluded_paths' => "/about/\n/contact/", 'color_primary_color' => '#aa0000'));
    $wrong = array();
    foreach ($expected as $key => $value) {
        if ($after[$key] !== $value) {
            $wrong[] = $key . '=' . wp_json_encode($after[$key]);
        }
    }
    $check(!$wrong, 'and read back as saved (quotes, backslashes, Greek, trimmed lines) ' . implode(', ', $wrong));
    $check(get_option('wpiko_chatbot_questions') === array('Do you ship?', 'Opening hours?') && get_option('wpiko_chatbot_exclude_cart') === '1' && get_option('wpiko_chatbot_proactive_show_input') === '0', 'stored the way the chatbot\'s own screens store them');
    $told = $api::instructions();
    $check($told['source'] === 'fields' && strpos($told['text'], 'AI sales assistant') !== false && strpos($told['text'], 'olive oil & "gifts"') !== false && strpos($told['text'], 'Path C:\\temp stays.') !== false && strpos($told['text'], 'KNOWLEDGE INSTRUCTIONS') !== false && strpos($told['text'], 'TOPIC:') === false, 'the full instructions have the new role, own rules and built-in rules');

    $check($api::update(array_intersect_key($before, $new), true) === true && $api::values() === $before, 'undo puts every value back');

    $check(get_option('wpiko_chatbot_responses_assistant_type') === '' && $api::instructions()['source'] !== 'fields', 'an empty role uses the built-in introduction again');
    $api::update(array('assistant_type' => 'AI guide'));
    $check(strpos($api::instructions()['text'], 'specializes in .') === false, 'a role without a specialization leaves no half sentence');
    $api::update(array('assistant_type' => ''));

    $prepared = $api::prepare(array('style_preset' => 'midnight', 'color_primary_color' => '#123456'));
    $check(!isset($prepared['style_preset']) && $prepared['color_primary_color'] === '#123456' && $prepared['color_chatbot_background_color'] === '#121a28' && $prepared['show_user_border'] === false, 'a color preset becomes its colors; a color sent with it wins');
    $api::update(array('style_preset' => 'terracotta'));
    $check($api::values(array('style_preset'))['style_preset'] === 'terracotta', 'after saving, the preset is the active one');
    $api::update(array('color_primary_color' => '#010203'));
    $check($api::values(array('style_preset'))['style_preset'] === 'custom', 'and "custom" after one color changes');

    $api::update(array('model' => 'gpt-6-luna', 'reasoning_effort' => 'none'));
    $prepared = $api::prepare(array('model' => 'gpt-6.3-astra'));
    $check($prepared === array('model' => 'gpt-6.3-astra', 'reasoning_effort' => 'medium'), 'a model that can\'t use the current reasoning effort gets its default');
    $check(is_wp_error($api::prepare(array('model' => 'gpt-6.3-astra', 'reasoning_effort' => 'none'))), 'a reasoning effort the model doesn\'t support is refused');
    $effects = implode(' ', $api::effects(array('model' => 'gpt-6.3-astra', 'limit_site_daily' => 5000)));
    $check(strpos($effects, 'cost more') !== false && strpos($effects, '5,000') !== false && strpos($effects, '$8') !== false, 'the owner is told what it costs: ' . $effects);
    $check($api::high_risk(array('model')) && !$api::high_risk(array('welcome_message')), 'the model is high risk, a text is not');
    $options = $api::preview_options(array('floating_enabled' => false, 'welcome_message' => 'Hi', 'suggested_questions' => "A\nB", 'specific_instructions' => 'x'));
    $check($options === array('wpiko_chatbot_enable_floating' => '', 'wpiko_chatbot_welcome_message' => 'Hi', 'wpiko_chatbot_questions' => array('A', 'B')), 'previews get the options as stored');
    ob_start();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $api::update(array('welcome_message' => 'Quiet'));
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $check(ob_get_clean() === '', 'saving prints nothing into the request');

    echo "\nQuick learn\n";
    $a = $page('WPK API page A', 'We ship olive oil to all of Europe within five days.');
    $b = $page('WPK API page B', 'Our shop is open from nine to five, Monday to Friday.');
    $draft = $page('WPK API draft', 'Secret plans.', array('post_status' => 'draft'));
    $locked = $page('WPK API locked', 'Members only.', array('post_password' => 'x'));
    $find = function ($id) use ($knowledge) {
        foreach ($knowledge::pages() as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        return null;
    };
    $check($find($a) && !$find($a)['in_knowledge'] && !$find($draft) && !$find($locked), 'published pages are listed; drafts and pages with a password are not');
    foreach (array($draft, $locked, 999999999) as $id) {
        $check(is_wp_error($knowledge::check_pages(array($id => 'add'))), 'refused: ' . $error($knowledge::check_pages(array($id => 'add'))));
    }
    $check($knowledge::set_pages(array($a => 'add', $b => 'add')) === true && $openai['requests'] === 0, 'adding two pages makes no request while the owner waits');
    $check($knowledge::has_page($a) && $find($a)['job'] === 'add', 'they count as known, and show as waiting');
    $knowledge::run();
    $files = array_values($openai['files']);
    $check(count($files) === 1 && strpos($files[0]['text'], 'olive oil to all of Europe') !== false && strpos($files[0]['text'], 'nine to five') !== false, 'the background run sends both in one file');
    $check(!$knowledge::jobs() && $find($a)['in_knowledge'] && $find($a)['source'] === 'quick_learn' && $find($a)['job'] === '' && !$find($a)['changed'], 'and they are listed as learned');

    $knowledge::set_pages(array($a => 'remove'));
    $check(!$knowledge::has_page($a) && $knowledge::has_page($b), 'removing one counts at once');
    $knowledge::run();
    $files = array_values($openai['files']);
    $check(count($files) === 1 && strpos($files[0]['text'], 'olive oil') === false && strpos($files[0]['text'], 'nine to five') !== false, 'the file is made again without it, and the old file is deleted');
    $knowledge::set_pages(array($b => 'remove'));
    $knowledge::run();
    $check(!$openai['files'] && !$knowledge::has_page($b), 'without pages, no file is left');

    $limit = function () { return 1; };
    add_filter('wpiko_chatbot_site_knowledge_page_limit', $limit);
    $check(is_wp_error($knowledge::check_pages(array($a => 'add', $b => 'add'))), 'over the page limit: ' . $error($knowledge::check_pages(array($a => 'add', $b => 'add'))));
    remove_filter('wpiko_chatbot_site_knowledge_page_limit', $limit);

    echo "\nWhen OpenAI fails\n";
    $openai['down'] = true;
    $knowledge::set_pages(array($a => 'add'));
    $again = function () use ($knowledge) {
        $jobs = $knowledge::jobs();
        foreach ($jobs as $key => $job) {
            $jobs[$key]['due'] = time() - 1;
        }
        update_option($knowledge::JOBS, $jobs, false);
        $knowledge::run();
    };
    $knowledge::run();
    $job = $knowledge::jobs()['page:' . $a];
    $check($job['attempts'] === 1 && !$job['failed'] && $job['due'] > time() + 60 && $knowledge::has_page($a), 'tried again later: ' . $job['error']);
    $check((bool) wp_next_scheduled($knowledge::HOOK), 'the next attempt is scheduled');
    $again();
    $again();
    $item = $find($a);
    $check($item['job'] === 'failed' && $item['job_error'] !== '' && !$knowledge::has_page($a) && !$item['in_knowledge'], 'after three attempts it is listed as failed, with the reason, and not as known');
    $items = $knowledge::dashboard_items(array());
    $check(count($items) === 1 && strpos($items[0]['description'], '1 approved change did not reach OpenAI') === 0, 'the Dashboard tells the owner: ' . $items[0]['description']);
    $openai['down'] = false;
    $knowledge::set_pages(array($a => 'add'));
    $knowledge::run();
    $check(!$knowledge::jobs() && $knowledge::has_page($a) && !$knowledge::dashboard_items(array()), 'trying again works and clears it');

    update_option($knowledge::LOCK, (string) (time() + 100), false);
    $knowledge::set_pages(array($b => 'add'));
    $knowledge::run();
    $check(isset($knowledge::jobs()['page:' . $b]), 'while another request works on the jobs, this one waits');
    update_option($knowledge::LOCK, (string) (time() - 10), false);
    $knowledge::run();
    $check(!$knowledge::jobs() && get_option($knowledge::LOCK) === false, 'a lock left by a stopped request ends by itself');

    echo "\nFiles\n";
    $openai['files']['file-own1'] = array('name' => 'Price list 2026.pdf', 'text' => 'Olive oil 1 liter: 12 euro.', 'in_store' => true);
    $openai['files']['file-orders'] = array('name' => 'woocommerce_orders.json', 'text' => 'jane@example.com', 'in_store' => true);
    $check(is_wp_error($knowledge::file_text('file-orders')), 'customers\' orders are refused before the files were ever listed');
    $list = $knowledge::files();
    $by_id = array_column($list['files'], null, 'id');
    $check($by_id['file-own1']['source'] === 'uploaded' && $by_id['file-own1']['name'] === 'Price list 2026.pdf' && $by_id['file-own1']['bytes'] > 0, 'an uploaded file is listed with its name');
    $check(count(wp_list_filter($by_id, array('source' => 'quick_learn'))) === 1, 'the Quick learn file is recognized');
    $asked = $openai['requests'];
    $knowledge::files();
    $check($openai['requests'] === $asked + 1, 'names are remembered: the next list takes one request');
    $text = $knowledge::file_text('file-own1');
    $check(!is_wp_error($text) && $text['text'] === 'Olive oil 1 liter: 12 euro.' && $text['complete'], 'its text can be read');
    $check(is_wp_error($knowledge::file_text('file-orders')) && is_wp_error($knowledge::file_text('../files')) && is_wp_error($knowledge::file_text('file-missing')), 'customers\' orders, odd IDs and missing files are refused');
    $check(is_wp_error($knowledge::set_qa(array('x' => null))) && !$knowledge::has_qa() && $knowledge::qa() === array(), 'Q&A needs Pro');
} finally {
    remove_action('shutdown', array($knowledge, 'start'));
    wp_clear_scheduled_hook($knowledge::HOOK);
    foreach ($posts as $id) {
        wp_delete_post($id, true);
    }
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wpiko_chatbot_system_instructions");
    $wpdb->prefix = $real_prefix;
    $restore($original);
    echo "\n";
    $check($read_options() === $original, 'the chatbot\'s settings are as before');
}

echo $failures ? "\n$failures FAILED\n" : "\nALL PASS\n";
