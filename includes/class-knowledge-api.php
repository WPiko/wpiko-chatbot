<?php
/**
 * What the chatbot has learned, for other plugins (WPiko MCP).
 *
 * @package WPiko_Chatbot
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Lists and changes the chatbot's knowledge: pages, Q&A and files.
 *
 * Pages are taught with Quick learn, or with Scan Website when WPiko AI Chatbot Pro provides it.
 * Pro registers a class with the wpiko_chatbot_knowledge_provider filter; its static methods are
 * described at provider().
 *
 * Teaching or removing something means requests to OpenAI that can take a minute, so changes go
 * into a queue that WP-Cron works through. Until a job is done, lists show it as waiting; after
 * three failed attempts, as failed, with the reason.
 *
 * Files uploaded in File Management are listed and can be read, never added or deleted: the site
 * keeps no copy, so a deleted file could not be brought back.
 */
final class WPiko_Chatbot_Knowledge_API
{
    /** Option with the waiting and failed jobs: key => job. */
    const JOBS = 'wpiko_chatbot_knowledge_jobs';

    /** Option that holds until when a request is working on the jobs. */
    const LOCK = 'wpiko_chatbot_knowledge_jobs_lock';

    /** WP-Cron event that works through the jobs. */
    const HOOK = 'wpiko_chatbot_run_knowledge_jobs';

    /** Option with the names of files, which OpenAI only gives one request at a time. */
    const FILE_NAMES = 'wpiko_chatbot_knowledge_file_names';

    /** What can be done with a page. */
    const ADD = 'add';
    const REMOVE = 'remove';
    const REFRESH = 'refresh';

    /** Attempts before a job counts as failed. */
    const ATTEMPTS = 3;

    /** File names asked from OpenAI in one request of the site. */
    const NAMES_AT_ONCE = 40;

    /**
     * Pro's class, or '' without Pro (or without its license).
     *
     * Its static methods: pages() and page_types() (see pages()), has_page($id), check_page($post),
     * teach_page($id), forget_page($id), qa(), max_qa(), check_qa($question, $answer),
     * save_qa($pairs), sync_qa(), sync_products() and known_files() (file ID => source and title).
     * The ones that do something return true or a WP_Error.
     *
     * @return string
     */
    public static function provider()
    {
        /**
         * Filter the class that manages Pro's knowledge.
         *
         * @param string $class Class name, or ''.
         */
        $class = apply_filters('wpiko_chatbot_knowledge_provider', '');
        return is_string($class) && $class !== '' && class_exists($class) ? $class : '';
    }

    /**
     * Whether the Q&A Builder can be used (Pro).
     *
     * @return bool
     */
    public static function has_qa()
    {
        return self::provider() !== '';
    }

    /**
     * Pages, posts and docs the chatbot can learn, with what it knows now.
     *
     * Each has: id, type, title, url, status, protected, in_knowledge, source (scan_website,
     * quick_learn or ''), learned_at (Unix time), changed (edited since), job ('' or what is
     * waiting), and job_error.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function pages()
    {
        $provider = self::provider();
        $state = wpiko_chatbot_get_site_knowledge_state();
        $quick = $state['file_id'] !== '' ? array_map('intval', $state['page_ids']) : array();
        $items = array();

        if ($provider !== '') {
            $items = $provider::pages();
        } else {
            foreach (wpiko_chatbot_site_knowledge_candidates() as $page) {
                $items[] = array(
                    'id' => (int) $page['id'],
                    'type' => 'page',
                    'title' => (string) $page['title'],
                    'url' => (string) $page['url'],
                    'status' => 'publish',
                    'protected' => false,
                    'in_knowledge' => false,
                    'source' => '',
                    'learned_at' => 0,
                    'changed' => false,
                );
            }
        }

        $jobs = self::jobs();
        foreach ($items as $index => $item) {
            if (empty($item['in_knowledge']) && in_array($item['id'], $quick, true)) {
                $item['in_knowledge'] = true;
                $item['source'] = 'quick_learn';
                $item['learned_at'] = (int) $state['built_at'];
                $item['changed'] = (int) get_post_modified_time('U', true, $item['id']) > (int) $state['built_at'];
            }
            $job = isset($jobs['page:' . $item['id']]) ? $jobs['page:' . $item['id']] : null;
            $item['job'] = $job ? ($job['failed'] ? 'failed' : $job['action']) : '';
            $item['job_error'] = $job ? $job['error'] : '';
            $items[$index] = $item;
        }
        return $items;
    }

    /**
     * Labels of the content types the chatbot can learn.
     *
     * @return array<string, string> Post type => label.
     */
    public static function page_types()
    {
        $provider = self::provider();
        $types = array();
        foreach ($provider !== '' ? $provider::page_types() : array('page') as $type) {
            $object = get_post_type_object($type);
            $types[$type] = $object ? $object->labels->name : $type;
        }
        return $types;
    }

    /**
     * Whether the chatbot knows a page, counting changes that are still waiting.
     *
     * @param int $id Post ID.
     * @return bool
     */
    public static function has_page($id)
    {
        $jobs = self::jobs();
        if (isset($jobs['page:' . (int) $id]) && !$jobs['page:' . (int) $id]['failed']) {
            return $jobs['page:' . (int) $id]['action'] !== self::REMOVE;
        }
        $provider = self::provider();
        return ($provider !== '' && $provider::has_page((int) $id)) || self::in_quick_learn($id);
    }

    /**
     * Checks a change of pages before it is made.
     *
     * Only published pages without a password can be taught: the chatbot tells every visitor
     * what it knows.
     *
     * @param array<int, string> $changes Post ID => ADD, REMOVE or REFRESH.
     * @return true|WP_Error
     */
    public static function check_pages(array $changes)
    {
        if (!wpiko_chatbot_is_configured()) {
            return new WP_Error('wpiko_chatbot_no_key', __('The chatbot has no OpenAI API key yet. The site owner adds it in WPiko AI Chatbot → AI Settings → API Connection.', 'wpiko-chatbot'));
        }
        $provider = self::provider();
        $types = array_keys(self::page_types());
        foreach ($changes as $id => $action) {
            if ($action === self::REMOVE) {
                continue;
            }
            $post = get_post($id);
            if (!$post || !in_array($post->post_type, $types, true)) {
                /* translators: %d: page ID. */
                return new WP_Error('wpiko_chatbot_bad_page', sprintf(__('The chatbot can\'t learn from the item with ID %d.', 'wpiko-chatbot'), $id));
            }
            if ($post->post_status !== 'publish' || $post->post_password !== '') {
                /* translators: %s: page title. */
                return new WP_Error('wpiko_chatbot_page_not_public', sprintf(__('"%s" is not public (a draft, private or with a password). The chatbot tells every visitor what it knows, so it only learns published pages.', 'wpiko-chatbot'), wp_strip_all_tags($post->post_title)));
            }
            $checked = $provider !== '' ? $provider::check_page($post) : self::check_quick_learn_page($post);
            if (is_wp_error($checked)) {
                return $checked;
            }
        }

        if ($provider === '') {
            $limit = wpiko_chatbot_site_knowledge_page_limit();
            if (count(self::quick_learn_after($changes)) > $limit) {
                return new WP_Error('wpiko_chatbot_page_limit', sprintf(
                    /* translators: %d: number of pages. */
                    __('Quick learn takes at most %d pages. Remove some in the same change, or use Scan Website in WPiko AI Chatbot Pro, which has no page limit.', 'wpiko-chatbot'),
                    $limit
                ));
            }
        }
        return true;
    }

    /**
     * Changes what the chatbot knows about pages, in the background.
     *
     * @param array<int, string> $changes Post ID => ADD, REMOVE or REFRESH.
     * @return true|WP_Error
     */
    public static function set_pages(array $changes)
    {
        $checked = self::check_pages($changes);
        if (is_wp_error($checked)) {
            return $checked;
        }
        foreach ($changes as $id => $action) {
            self::queue('page:' . (int) $id, $action);
        }
        return true;
    }

    /**
     * Saved Q&A, oldest first.
     *
     * @return array<string, array{question: string, answer: string}> Key => pair. The key belongs to
     *         the question, so it stays the same when the owner saves the Q&A Builder.
     */
    public static function qa()
    {
        $provider = self::provider();
        $pairs = array();
        foreach ($provider !== '' ? $provider::qa() : array() as $pair) {
            $key = self::qa_key($pair['question']);
            for ($copy = 2; isset($pairs[$key]); $copy++) {
                $key = self::qa_key($pair['question']) . '-' . $copy;
            }
            $pairs[$key] = array('question' => (string) $pair['question'], 'answer' => (string) $pair['answer']);
        }
        return $pairs;
    }

    /**
     * Most Q&A pairs.
     *
     * @return int
     */
    public static function max_qa()
    {
        $provider = self::provider();
        return $provider !== '' ? (int) $provider::max_qa() : 0;
    }

    /**
     * Key of a question.
     *
     * @param string $question Question.
     * @return string
     */
    public static function qa_key($question)
    {
        // The letter keeps PHP from turning a key of only digits into a number.
        return 'q' . substr(md5(trim((string) $question)), 0, 11);
    }

    /**
     * Checks a Q&A pair.
     *
     * @param string $question Question.
     * @param string $answer   Answer.
     * @return array{question: string, answer: string}|WP_Error Clean pair.
     */
    public static function check_qa($question, $answer)
    {
        $provider = self::provider();
        if ($provider === '') {
            return new WP_Error('wpiko_chatbot_needs_pro', __('The Q&A Builder needs WPiko AI Chatbot Pro with an active license.', 'wpiko-chatbot'));
        }
        return $provider::check_qa((string) $question, (string) $answer);
    }

    /**
     * Changes some Q&A pairs. Saved at once; the knowledge file follows in the background.
     *
     * @param array<string, array{question: string, answer: string}|null> $changes Key => pair, or null to remove it.
     *                                                                              A key that isn't saved yet adds the pair.
     * @return true|WP_Error
     */
    public static function set_qa(array $changes)
    {
        $provider = self::provider();
        if ($provider === '') {
            return new WP_Error('wpiko_chatbot_needs_pro', __('The Q&A Builder needs WPiko AI Chatbot Pro with an active license.', 'wpiko-chatbot'));
        }
        $pairs = self::qa();
        foreach ($changes as $key => $pair) {
            if ($pair === null) {
                unset($pairs[$key]);
            } else {
                $pairs[$key] = $pair;
            }
        }
        if (count($pairs) > $provider::max_qa()) {
            /* translators: %d: number of pairs. */
            return new WP_Error('wpiko_chatbot_qa_limit', sprintf(__('The Q&A Builder takes at most %d pairs.', 'wpiko-chatbot'), $provider::max_qa()));
        }
        $saved = $provider::save_qa(array_values($pairs));
        if (is_wp_error($saved)) {
            return $saved;
        }
        self::queue('qa', 'sync');
        return true;
    }

    /**
     * Sends the products to the chatbot again, in the background (Pro).
     *
     * @return void
     */
    public static function sync_products()
    {
        self::queue('products', 'sync');
    }

    /**
     * Every file in the chatbot's knowledge base, from OpenAI.
     *
     * Each has: id, name, source (scan_website, quick_learn, qa, products, old_scan or uploaded:
     * the owner's own files), bytes, added_at (Unix time) and status (completed, in_progress, failed).
     *
     * @return array{files: array<int, array<string, mixed>>, unnamed: int}|WP_Error
     *         "unnamed": files whose name wasn't asked yet; asking again gets more of them.
     */
    public static function files()
    {
        $store = (string) get_option('wpiko_chatbot_responses_vector_store_id', '');
        if (!wpiko_chatbot_is_configured()) {
            return new WP_Error('wpiko_chatbot_no_key', __('The chatbot has no OpenAI API key yet.', 'wpiko-chatbot'));
        }
        if ($store === '') {
            return array('files' => array(), 'unnamed' => 0);
        }

        $entries = array();
        $after = '';
        for ($page = 0; $page < 50; $page++) {
            $list = self::request('vector_stores/' . $store . '/files?limit=100' . ($after !== '' ? '&after=' . rawurlencode($after) : ''));
            if (is_wp_error($list)) {
                return $list;
            }
            $data = isset($list['data']) && is_array($list['data']) ? $list['data'] : array();
            $entries = array_merge($entries, $data);
            $last = end($data);
            if (empty($list['has_more']) || empty($last['id'])) {
                break;
            }
            $after = $last['id'];
        }

        $known = self::known_files();
        $names = get_option(self::FILE_NAMES, array());
        $names = is_array($names) ? array_intersect_key($names, array_flip(wp_list_pluck($entries, 'id'))) : array();
        $files = array();
        $asked = 0;
        $unnamed = 0;
        foreach ($entries as $entry) {
            $id = (string) $entry['id'];
            $file = array(
                'id' => $id,
                'name' => '',
                'source' => '',
                'bytes' => 0,
                'added_at' => isset($entry['created_at']) ? (int) $entry['created_at'] : 0,
                'status' => isset($entry['status']) ? (string) $entry['status'] : '',
            );
            if (isset($known[$id])) {
                $file['name'] = $known[$id]['title'];
                $file['source'] = $known[$id]['source'];
                $files[] = $file;
                continue;
            }
            if (!isset($names[$id])) {
                if ($asked >= self::NAMES_AT_ONCE) {
                    $unnamed++;
                    continue;
                }
                $asked++;
                $details = self::request('files/' . $id);
                if (is_wp_error($details) || empty($details['filename'])) {
                    $unnamed++;
                    continue;
                }
                $names[$id] = array((string) $details['filename'], isset($details['bytes']) ? (int) $details['bytes'] : 0);
            }
            $file['name'] = $names[$id][0];
            $file['bytes'] = $names[$id][1];
            $file['source'] = self::source_of_name($file['name']);
            $files[] = $file;
        }
        update_option(self::FILE_NAMES, $names, false);
        return array('files' => $files, 'unnamed' => $unnamed);
    }

    /**
     * The text OpenAI read from a file, which is what the chatbot searches.
     *
     * @param string $file_id File ID from files().
     * @return array{text: string, complete: bool}|WP_Error
     */
    public static function file_text($file_id)
    {
        $store = (string) get_option('wpiko_chatbot_responses_vector_store_id', '');
        if ($store === '' || !preg_match('/^[A-Za-z0-9_-]{5,100}$/', (string) $file_id)) {
            return new WP_Error('wpiko_chatbot_no_file', __('This file is not in the chatbot\'s knowledge base.', 'wpiko-chatbot'));
        }
        $names = get_option(self::FILE_NAMES, array());
        if (!isset($names[$file_id][0]) && !isset(self::known_files()[$file_id])) {
            // Never listed: its name says whether it can be shown.
            $details = self::request('files/' . $file_id);
            if (is_wp_error($details) || empty($details['filename'])) {
                return is_wp_error($details) ? $details : new WP_Error('wpiko_chatbot_no_file', __('This file is not in the chatbot\'s knowledge base.', 'wpiko-chatbot'));
            }
            $names = array($file_id => array((string) $details['filename']));
        }
        if (isset($names[$file_id][0]) && self::source_of_name($names[$file_id][0]) === 'old_orders') {
            return new WP_Error('wpiko_chatbot_private_file', __('This file holds customers\' orders, so its text is not shown.', 'wpiko-chatbot'));
        }
        $content = self::request('vector_stores/' . $store . '/files/' . $file_id . '/content');
        if (is_wp_error($content)) {
            return $content;
        }
        $text = array();
        foreach (isset($content['data']) && is_array($content['data']) ? $content['data'] : array() as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $text[] = $part['text'];
            }
        }
        return array('text' => implode("\n", $text), 'complete' => empty($content['has_more']));
    }

    /**
     * Jobs that wait or failed.
     *
     * @return array<string, array{action: string, due: int, attempts: int, failed: bool, error: string}>
     */
    public static function jobs()
    {
        $jobs = get_option(self::JOBS, array());
        return is_array($jobs) ? $jobs : array();
    }

    /**
     * Adds a job, replacing an earlier one for the same thing.
     *
     * @param string $key    page:<ID>, qa or products.
     * @param string $action What to do.
     * @return void
     */
    private static function queue($key, $action)
    {
        $jobs = self::fresh_jobs();
        unset($jobs[$key]);
        $jobs[$key] = array('action' => $action, 'due' => time(), 'attempts' => 0, 'failed' => false, 'error' => '');
        update_option(self::JOBS, $jobs, false);
        self::schedule(0);

        // Start right after this request instead of at the next visit.
        if (!has_action('shutdown', array(__CLASS__, 'start'))) {
            add_action('shutdown', array(__CLASS__, 'start'));
        }
    }

    /**
     * Runs WP-Cron now.
     *
     * @return void
     */
    public static function start()
    {
        if (!wp_doing_cron() && (!defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON)) {
            spawn_cron();
        }
    }

    /**
     * Schedules the runner.
     *
     * @param int $delay Seconds from now.
     * @return void
     */
    private static function schedule($delay)
    {
        $next = wp_next_scheduled(self::HOOK);
        if ($next && $next <= time() + $delay) {
            return;
        }
        if ($next) {
            wp_unschedule_event($next, self::HOOK);
        }
        wp_schedule_single_event(time() + $delay, self::HOOK);
    }

    /**
     * The jobs as they are in the database now: another request may have added some.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function fresh_jobs()
    {
        wp_cache_delete(self::JOBS, 'options');
        wp_cache_delete('notoptions', 'options');
        return self::jobs();
    }

    /**
     * WP-Cron: works through the jobs that are due, for about 40 seconds at a time.
     *
     * @return void
     */
    public static function run()
    {
        if (!self::lock()) {
            self::schedule(MINUTE_IN_SECONDS);
            return;
        }
        if (function_exists('set_time_limit')) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Some hosts disable set_time_limit(); the jobs then run within the normal limit.
            @set_time_limit(300);
        }
        $started = time();
        try {
            while (time() - $started < 40) {
                $due = array_filter(self::fresh_jobs(), function ($job) {
                    return !$job['failed'] && $job['due'] <= time();
                });
                if (!$due) {
                    break;
                }
                self::run_next($due);
            }
        } finally {
            delete_option(self::LOCK);
        }

        $waiting = array();
        foreach (self::fresh_jobs() as $job) {
            if (!$job['failed']) {
                $waiting[] = $job['due'];
            }
        }
        if ($waiting) {
            self::schedule(max(0, min($waiting) - time()));
        }
    }

    /**
     * Does one job. Pages for Quick learn go together, because they share one file.
     *
     * @param array<string, array<string, mixed>> $due Jobs that are due.
     * @return void
     */
    private static function run_next(array $due)
    {
        $provider = self::provider();
        $key = (string) key($due);
        $job = $due[$key];
        $done = array($key => $job);

        if (strpos($key, 'page:') === 0 && $provider === '') {
            $changes = array();
            foreach ($due as $other => $entry) {
                if (strpos($other, 'page:') === 0) {
                    $changes[(int) substr($other, 5)] = $entry['action'];
                    $done[$other] = $entry;
                }
            }
            $pages = self::quick_learn_after($changes);
            $result = self::result($pages ? wpiko_chatbot_build_site_knowledge($pages) : wpiko_chatbot_clear_site_knowledge());
        } elseif (strpos($key, 'page:') === 0) {
            $id = (int) substr($key, 5);
            if ($job['action'] === self::REMOVE) {
                $result = $provider::has_page($id) ? $provider::forget_page($id) : true;
                if ($result === true && self::in_quick_learn($id)) {
                    $result = self::result(wpiko_chatbot_site_knowledge_remove_pages(array($id)));
                }
            } else {
                $result = $provider::teach_page($id);
            }
        } elseif ($provider === '') {
            $result = true; // Pro or its license is gone: nothing left to send.
        } elseif ($key === 'qa') {
            $result = $provider::sync_qa();
        } else {
            $result = $provider::sync_products();
        }

        // Read again: a job may have been replaced while this one was running.
        $jobs = self::fresh_jobs();
        foreach ($done as $name => $entry) {
            if (!isset($jobs[$name]) || $jobs[$name] !== $entry) {
                continue;
            }
            if ($result === true) {
                unset($jobs[$name]);
                continue;
            }
            $jobs[$name]['attempts']++;
            $jobs[$name]['error'] = $result->get_error_message();
            $jobs[$name]['due'] = time() + 2 * MINUTE_IN_SECONDS * $jobs[$name]['attempts'];
            $jobs[$name]['failed'] = $jobs[$name]['attempts'] >= self::ATTEMPTS;
            wpiko_chatbot_log('Knowledge change "' . $name . '" failed (attempt ' . $jobs[$name]['attempts'] . '): ' . $jobs[$name]['error'], 'warning');
        }
        update_option(self::JOBS, $jobs, false);
    }

    /**
     * Makes sure only one request works on the jobs.
     *
     * @return bool
     */
    private static function lock()
    {
        global $wpdb;
        $until = time() + 5 * MINUTE_IN_SECONDS;
        // One statement, so two requests can't both get it. A lock left by a stopped request ends by itself.
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", self::LOCK, time()));
        $locked = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, (string) $until));
        wp_cache_delete(self::LOCK, 'options');
        wp_cache_delete('notoptions', 'options');
        return $locked === 1;
    }

    /**
     * Result of a Quick learn function as true or an error.
     *
     * @param array<string, mixed>|null $result Result, or null when there was nothing to do.
     * @return true|WP_Error
     */
    private static function result($result)
    {
        if ($result === null || !empty($result['success'])) {
            return true;
        }
        return new WP_Error('wpiko_chatbot_openai', isset($result['message']) ? wp_strip_all_tags((string) $result['message']) : __('OpenAI could not be reached.', 'wpiko-chatbot'));
    }

    /**
     * Whether a page is in the Quick learn file.
     *
     * @param int $id Page ID.
     * @return bool
     */
    private static function in_quick_learn($id)
    {
        $state = wpiko_chatbot_get_site_knowledge_state();
        return $state['file_id'] !== '' && in_array((int) $id, array_map('intval', $state['page_ids']), true);
    }

    /**
     * Pages of the Quick learn file after some changes, counting those that wait.
     *
     * @param array<int, string> $changes Page ID => action.
     * @return int[]
     */
    private static function quick_learn_after(array $changes)
    {
        $state = wpiko_chatbot_get_site_knowledge_state();
        $pages = $state['file_id'] !== '' ? array_map('intval', $state['page_ids']) : array();
        $waiting = array();
        foreach (self::jobs() as $key => $job) {
            if (strpos($key, 'page:') === 0 && !$job['failed']) {
                $waiting[(int) substr($key, 5)] = $job['action'];
            }
        }
        foreach ($changes + $waiting as $id => $action) {
            $pages = $action === self::REMOVE ? array_diff($pages, array((int) $id)) : array_merge($pages, array((int) $id));
        }
        return array_values(array_unique($pages));
    }

    /**
     * Whether Quick learn can take a page.
     *
     * @param WP_Post $post Page.
     * @return true|WP_Error
     */
    private static function check_quick_learn_page($post)
    {
        foreach (wpiko_chatbot_site_knowledge_candidates() as $page) {
            if ((int) $page['id'] === (int) $post->ID) {
                return true;
            }
        }
        /* translators: %s: page title. */
        return new WP_Error('wpiko_chatbot_bad_page', sprintf(__('"%s" has no text of its own to learn, such as the cart or the checkout.', 'wpiko-chatbot'), wp_strip_all_tags($post->post_title)));
    }

    /**
     * Files whose source the site knows without asking OpenAI.
     *
     * @return array<string, array{source: string, title: string}>
     */
    private static function known_files()
    {
        $provider = self::provider();
        $known = $provider !== '' ? $provider::known_files() : array();
        $state = wpiko_chatbot_get_site_knowledge_state();
        if ($state['file_id'] !== '') {
            $known[$state['file_id']] = array('source' => 'quick_learn', 'title' => __('Quick learn from your pages', 'wpiko-chatbot'));
        }
        return $known;
    }

    /**
     * Source of a file by its name.
     *
     * @param string $name File name.
     * @return string
     */
    private static function source_of_name($name)
    {
        $starts = array(
            'page_' => 'old_scan',
            'qa_data_' => 'qa',
            'woocommerce_orders' => 'old_orders',
            'woocommerce_' => 'products',
            'website-pages-' => 'quick_learn',
        );
        foreach ($starts as $start => $source) {
            if (strpos($name, $start) === 0) {
                return $source;
            }
        }
        return 'uploaded';
    }

    /**
     * Reads something from OpenAI with the site's key.
     *
     * @param string $path Path below /v1/.
     * @return array<string, mixed>|WP_Error
     */
    private static function request($path)
    {
        $response = wp_remote_get('https://api.openai.com/v1/' . $path, array(
            'headers' => array('Authorization' => 'Bearer ' . wpiko_chatbot_get_api_key()),
            'timeout' => 20,
        ));
        if (is_wp_error($response)) {
            /* translators: %s: error. */
            return new WP_Error('wpiko_chatbot_openai', sprintf(__('OpenAI could not be reached: %s', 'wpiko-chatbot'), $response->get_error_message()));
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($body)) {
            /* translators: %s: error. */
            return new WP_Error('wpiko_chatbot_openai', sprintf(__('OpenAI answered with an error: %s', 'wpiko-chatbot'), isset($body['error']['message']) ? wp_strip_all_tags((string) $body['error']['message']) : wp_remote_retrieve_response_code($response)));
        }
        return $body;
    }

    /**
     * Tells the owner on the Dashboard when something could not be taught.
     *
     * @param array $items Dashboard items.
     * @return array
     */
    public static function dashboard_items($items)
    {
        $failed = array_filter(self::jobs(), function ($job) {
            return $job['failed'];
        });
        if ($failed) {
            $first = reset($failed);
            $items[] = array(
                'severity' => 'warning',
                'icon' => 'dashicons-warning',
                'title' => __('The chatbot\'s knowledge could not be updated', 'wpiko-chatbot'),
                /* translators: 1: number of changes, 2: error. */
                'description' => sprintf(_n('%1$d approved change did not reach OpenAI: %2$s', '%1$d approved changes did not reach OpenAI: %2$s', count($failed), 'wpiko-chatbot'), count($failed), $first['error']),
                'url' => wp_nonce_url(add_query_arg(array('action' => 'wpiko_chatbot_retry_knowledge_jobs'), admin_url('admin-post.php')), 'wpiko_chatbot_retry_knowledge_jobs'),
                'action_label' => __('Try again', 'wpiko-chatbot'),
            );
        }
        return $items;
    }

    /**
     * Dashboard: tries the failed changes again.
     *
     * @return void
     */
    public static function retry()
    {
        check_admin_referer('wpiko_chatbot_retry_knowledge_jobs');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to do this.', 'wpiko-chatbot'), '', array('response' => 403));
        }
        foreach (self::jobs() as $key => $job) {
            if ($job['failed']) {
                self::queue($key, $job['action']);
            }
        }
        wp_safe_redirect(add_query_arg(array('page' => 'ai-chatbot'), admin_url('admin.php')));
        exit;
    }

    /**
     * Hooks.
     *
     * @return void
     */
    public static function init()
    {
        add_action(self::HOOK, array(__CLASS__, 'run'));
        add_filter('wpiko_chatbot_dashboard_attention_items', array(__CLASS__, 'dashboard_items'));
        add_action('admin_post_wpiko_chatbot_retry_knowledge_jobs', array(__CLASS__, 'retry'));
        register_deactivation_hook(WPIKO_CHATBOT_PLUGIN_FILE, array(__CLASS__, 'deactivate'));
    }

    /**
     * Leaves no scheduled run behind.
     *
     * @return void
     */
    public static function deactivate()
    {
        wp_clear_scheduled_hook(self::HOOK);
    }
}

WPiko_Chatbot_Knowledge_API::init();
