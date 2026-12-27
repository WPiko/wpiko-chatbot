<?php
/**
 * The chatbot's settings for other plugins (WPiko MCP).
 *
 * @package WPiko_Chatbot
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Describes, reads and saves the chatbot's settings, so other plugins never repeat its rules.
 * WPiko MCP uses it when the WPIKO_CHATBOT_SETTINGS_API constant is defined.
 *
 * Only some settings are writable. Critical ones are listed for reading only, and the owner
 * changes them in the plugin. The API key, the license and other keys are never listed.
 * WPiko AI Chatbot Pro adds its settings with the wpiko_chatbot_settings_api_fields filter.
 *
 * Keep the public methods and the field keys stable; raise API when they change in a way
 * callers must know about.
 */
final class WPiko_Chatbot_Settings_API
{
    /** Version of the public settings API. */
    const API = 1;

    /** Longest one-line text. */
    const MAX_TEXT = 300;

    /** Longest multi-line text. */
    const MAX_TEXTAREA = 2000;

    /** Longest specific instructions. They are sent with every message, so length costs money. */
    const MAX_INSTRUCTIONS = 10000;

    /** Most suggested questions. */
    const MAX_QUESTIONS = 20;

    /**
     * True while update() saves, so the cache manager prints no notice into the request.
     *
     * @var bool
     */
    public static $writing = false;

    /**
     * All settings: key => label, group, type, default, writable, high_risk, description and,
     * where they apply, choices, min, max and max_length.
     *
     * Types: text, textarea, lines (one entry per line), bool, int, choice, color, image (address
     * of an image in the Media Library), list (some of the choices) and action (true runs it once).
     *
     * How a value is stored: "option" with "store" (bool = '1' or '', flag = '1' or '0',
     * lines = list), or "get" and "set" callbacks.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fields()
    {
        // Built once per request and language: labels, prices and presets don't change in between.
        static $cache = array();
        $locale = determine_locale();
        if (isset($cache[$locale])) {
            return $cache[$locale];
        }

        $fields = array_merge(
            self::instruction_fields(),
            self::model_fields(),
            self::limit_fields(),
            self::text_fields(),
            self::greeting_fields(),
            self::appearance_fields(),
            self::placement_fields(),
            self::read_only_fields()
        );

        /**
         * Filter the settings other plugins (WPiko MCP) can read and change.
         *
         * @param array $fields Key => field, see WPiko_Chatbot_Settings_API::fields().
         */
        $cache[$locale] = (array) apply_filters('wpiko_chatbot_settings_api_fields', $fields);
        return $cache[$locale];
    }

    /**
     * Group labels in display order.
     *
     * @return array<string, string>
     */
    public static function groups()
    {
        /**
         * Filter the setting groups.
         *
         * @param array $groups Group key => label.
         */
        return (array) apply_filters('wpiko_chatbot_settings_api_groups', array(
            'instructions' => __('System instructions', 'wpiko-chatbot'),
            'model' => __('AI model', 'wpiko-chatbot'),
            'limits' => __('Message limits', 'wpiko-chatbot'),
            'texts' => __('Texts visitors see', 'wpiko-chatbot'),
            'greeting' => __('Proactive greeting', 'wpiko-chatbot'),
            'appearance' => __('Colors and image', 'wpiko-chatbot'),
            'placement' => __('Position and pages', 'wpiko-chatbot'),
            'features' => __('Other settings', 'wpiko-chatbot'),
        ));
    }

    /**
     * Current values.
     *
     * @param string[]|null $keys Keys (null = all).
     * @return array<string, mixed>
     */
    public static function values($keys = null)
    {
        $fields = self::fields();
        $values = array();
        foreach ($keys === null ? array_keys($fields) : (array) $keys as $key) {
            if (isset($fields[$key])) {
                $values[$key] = self::value($fields[$key]);
            }
        }
        return $values;
    }

    /**
     * Checks one value for a writable setting.
     *
     * @param string $key   Setting key.
     * @param mixed  $value Value.
     * @return mixed|WP_Error Clean value.
     */
    public static function clean($key, $value)
    {
        $fields = self::fields();
        if (!isset($fields[$key])) {
            /* translators: %s: setting key. */
            return new WP_Error('wpiko_chatbot_unknown_setting', sprintf(__('The chatbot has no setting "%s".', 'wpiko-chatbot'), $key));
        }
        $field = $fields[$key];
        if (empty($field['writable'])) {
            /* translators: %s: setting name. */
            return new WP_Error('wpiko_chatbot_setting_read_only', sprintf(__('"%s" can only be changed by the site owner in WPiko AI Chatbot.', 'wpiko-chatbot'), $field['label']));
        }
        return self::clean_value($field, $value);
    }

    /**
     * Checks the values of one change and completes them: a color preset becomes its colors, and a
     * new model gets a reasoning effort it supports.
     *
     * @param array<string, mixed> $values key => value.
     * @return array<string, mixed>|WP_Error
     */
    public static function prepare(array $values)
    {
        $clean = array();
        foreach ($values as $key => $value) {
            $result = self::clean((string) $key, $value);
            if (is_wp_error($result)) {
                return $result;
            }
            $clean[(string) $key] = $result;
        }

        if (isset($clean['style_preset'])) {
            $preset = wpiko_chatbot_get_style_preset($clean['style_preset']);
            unset($clean['style_preset']);
            $colors = array();
            foreach ($preset ? $preset['colors'] : array() as $color => $value) {
                if (self::has_color($color)) {
                    $colors['color_' . $color] = $value;
                }
            }
            if ($preset) {
                $colors['show_user_border'] = $preset['settings']['show_user_border'] === '1';
            }
            $clean += $colors; // Colors sent next to the preset win.
        }

        if (isset($clean['model']) || isset($clean['reasoning_effort'])) {
            $current = self::values(array('model', 'reasoning_effort'));
            $model = isset($clean['model']) ? $clean['model'] : $current['model'];
            $effort = isset($clean['reasoning_effort']) ? $clean['reasoning_effort'] : $current['reasoning_effort'];
            $config = wpiko_chatbot_get_responses_reasoning_effort_config();
            if (isset($config[$model]) && !in_array($effort, $config[$model]['allowed'], true)) {
                if (isset($clean['reasoning_effort'])) {
                    return new WP_Error('wpiko_chatbot_bad_setting', sprintf(
                        /* translators: 1: model, 2: list of values. */
                        __('%1$s supports these reasoning efforts: %2$s.', 'wpiko-chatbot'),
                        $model,
                        implode(', ', $config[$model]['allowed'])
                    ));
                }
                $clean['reasoning_effort'] = $config[$model]['default'];
            }
        }

        /**
         * Filter the checked values of one change. Return a WP_Error to refuse it.
         *
         * @param array $clean key => clean value.
         */
        return apply_filters('wpiko_chatbot_settings_api_prepare', $clean);
    }

    /**
     * Saves settings. Every value is checked again; nothing is saved when one fails.
     *
     * @param array<string, mixed> $values  key => value.
     * @param bool                 $restore Whether these are earlier values from values() that are put
     *                                      back: they are saved as they were, without today's limits.
     * @return true|WP_Error
     */
    public static function update(array $values, $restore = false)
    {
        if (!$restore) {
            $values = self::prepare($values);
            if (is_wp_error($values)) {
                return $values;
            }
        }
        $fields = self::fields();

        self::$writing = true;
        $error = null;
        foreach ($values as $key => $value) {
            if (!isset($fields[$key]) || empty($fields[$key]['writable'])) {
                continue;
            }
            $saved = self::save($fields[$key], $value);
            if (is_wp_error($saved) && $error === null) {
                $error = $saved;
            }
        }
        self::$writing = false;

        /**
         * Fires after another plugin changed chatbot settings through the settings API.
         *
         * @param array $values Changed settings, key => value.
         */
        do_action('wpiko_chatbot_settings_updated', $values);
        return $error === null ? true : $error;
    }

    /**
     * Option values that show these settings on a page without saving them (for previews).
     * Settings that don't show on a page are left out.
     *
     * @param array<string, mixed> $values key => value.
     * @return array<string, mixed> Option name => value as stored.
     */
    public static function preview_options(array $values)
    {
        $fields = self::fields();
        $options = array();
        foreach ($values as $key => $value) {
            if (!empty($fields[$key]['option']) && empty($fields[$key]['set'])) {
                $options[$fields[$key]['option']] = self::stored($fields[$key], $value);
            }
        }
        return $options;
    }

    /**
     * What the owner should know before saving these settings, in plain sentences.
     *
     * @param array<string, mixed> $values key => new value.
     * @return string[]
     */
    public static function effects(array $values)
    {
        $effects = array();
        $now = self::values(array('model', 'limits_enabled', 'limit_site_daily', 'floating_enabled'));

        if (array_intersect(array('assistant_type', 'website_specialization', 'assistant_tone', 'assistant_style', 'topic_focus', 'specific_instructions'), array_keys($values))) {
            $effects[] = __('Changes what the chatbot is told in every conversation from now on. The preview can\'t show how its answers change: ask it a few questions after you approve.', 'wpiko-chatbot');
            $instructions = self::instructions();
            if ($instructions['source'] === 'own_text' && (!empty($values['assistant_type']) || !empty($values['website_specialization']))) {
                $effects[] = __('The chatbot now uses an older main text that is not in these fields. These fields replace it.', 'wpiko-chatbot');
            }
        }

        if (isset($values['model']) && $values['model'] !== $now['model']) {
            $new = wpiko_chatbot_usage_model_rates($values['model']);
            $old = wpiko_chatbot_usage_model_rates($now['model']);
            if ($new && $old) {
                $effects[] = sprintf(
                    /* translators: 1: new input price, 2: new output price, 3: input price now, 4: output price now. */
                    __('OpenAI prices per million tokens (input / output): %1$s / %2$s, now %3$s / %4$s.', 'wpiko-chatbot'),
                    wpiko_chatbot_format_usage_cost($new['input']),
                    wpiko_chatbot_format_usage_cost($new['output']),
                    wpiko_chatbot_format_usage_cost($old['input']),
                    wpiko_chatbot_format_usage_cost($old['output'])
                ) . ' ' . ($new['output'] > $old['output']
                    ? __('Every reply will cost more.', 'wpiko-chatbot')
                    : ($new['output'] < $old['output'] ? __('Every reply will cost less.', 'wpiko-chatbot') : ''));
            }
        }
        if (isset($values['reasoning_effort']) && !isset($values['model'])) {
            $effects[] = __('A higher reasoning effort makes replies slower and more expensive; a lower one makes them faster and cheaper.', 'wpiko-chatbot');
        }

        if (isset($values['limits_enabled']) && !$values['limits_enabled']) {
            $effects[] = __('Turns your own hourly and daily limits off. The built-in limits stay: 60 requests an hour and 300 a day for each visitor.', 'wpiko-chatbot');
        }
        if (isset($values['limit_site_daily'])) {
            $cost = wpiko_chatbot_usage_average_reply_cost(30);
            $effects[] = $cost === null
                /* translators: %s: number of requests. */
                ? sprintf(__('The whole site can use at most %s chat requests a day.', 'wpiko-chatbot'), number_format_i18n($values['limit_site_daily']))
                : sprintf(
                    /* translators: 1: number of requests, 2: cost, 3: cost now. */
                    __('The whole site can use at most %1$s chat requests a day. That is about %2$s a day at most (now %3$s), based on the average reply of the last 30 days.', 'wpiko-chatbot'),
                    number_format_i18n($values['limit_site_daily']),
                    wpiko_chatbot_format_usage_cost($cost * $values['limit_site_daily']),
                    wpiko_chatbot_format_usage_cost($cost * $now['limit_site_daily'])
                );
        }

        if (isset($values['floating_enabled'])) {
            $effects[] = $values['floating_enabled']
                ? __('Shows the floating chatbot to visitors.', 'wpiko-chatbot')
                : __('Hides the floating chatbot from every page. Pages with the chatbot shortcode still show it.', 'wpiko-chatbot');
        } elseif (!$now['floating_enabled'] && preg_grep('/^greeting_/', array_keys($values))) {
            $effects[] = __('The greeting only shows with the floating chatbot, which is off now.', 'wpiko-chatbot');
        }

        /**
         * Filter what the owner is told before these settings are saved.
         *
         * @param string[] $effects Sentences.
         * @param array    $values  key => new value.
         */
        return array_values(array_filter((array) apply_filters('wpiko_chatbot_settings_api_effects', $effects, $values)));
    }

    /**
     * Whether any of these settings can cost money, hide the chatbot or remove knowledge.
     *
     * @param string[] $keys Setting keys.
     * @return bool
     */
    public static function high_risk(array $keys)
    {
        $fields = self::fields();
        foreach ($keys as $key) {
            if (!empty($fields[$key]['high_risk'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Everything the chatbot is told with each message: the owner's instructions and the rules
     * the plugin adds itself.
     *
     * @return array{source: string, text: string, knowledge_rules: bool}
     *         "source": fields (the settings), own_text (an older main text) or built_in (nothing set).
     */
    public static function instructions()
    {
        $has_files = get_option('wpiko_chatbot_responses_vector_store_id', '') !== '';
        $source = 'built_in';
        if (get_option('wpiko_chatbot_responses_assistant_type', '') !== '' || get_option('wpiko_chatbot_responses_website_specialization', '') !== '') {
            $source = 'fields';
        } else {
            $saved = wpiko_chatbot_get_system_instructions();
            if (trim((string) $saved['main']) !== '') {
                $source = 'own_text';
            }
        }
        return array(
            'source' => $source,
            'text' => wpiko_chatbot_combine_responses_instructions($has_files),
            'knowledge_rules' => $has_files,
        );
    }

    /**
     * What works and what doesn't: versions, connection to OpenAI and where visitors see the chatbot.
     *
     * @return array<string, mixed>
     */
    public static function status()
    {
        $health = wpiko_chatbot_get_openai_health();
        /**
         * Filter the chatbot's status for other plugins. Pro adds its version and license.
         *
         * @param array $status Status.
         */
        return (array) apply_filters('wpiko_chatbot_settings_api_status', array(
            'version' => WPIKO_CHATBOT_VERSION,
            'pro' => null,
            'openai_key_saved' => wpiko_chatbot_is_configured(),
            'openai_problem' => isset($health['message']) ? wp_strip_all_tags((string) $health['message']) : '',
            'floating_chatbot' => (bool) get_option('wpiko_chatbot_enable_floating', false),
        ));
    }

    /**
     * Screen where the owner changes a group.
     *
     * @param string $group Group key.
     * @return string
     */
    public static function admin_url($group)
    {
        /**
         * Filter the admin screens of the setting groups.
         *
         * @param array $tabs Group key => admin tab ID.
         */
        $tabs = (array) apply_filters('wpiko_chatbot_settings_api_tabs', array(
            'instructions' => 'ai_configuration',
            'model' => 'ai_configuration',
            'knowledge' => 'ai_configuration',
            'limits' => 'user_limits',
            'texts' => 'chatbot_style',
            'greeting' => 'proactive_greeting',
            'appearance' => 'chatbot_style',
            'placement' => 'floating_chatbot',
        ));
        $tab = isset($tabs[$group]) ? $tabs[$group] : 'dashboard';
        return add_query_arg(array('page' => 'ai-chatbot', 'tab' => $tab), admin_url('admin.php'));
    }

    /**
     * Builds a field description.
     *
     * @param string               $label       Label.
     * @param string               $group       Group key.
     * @param string               $type        Type.
     * @param string               $description Help text.
     * @param array<string, mixed> $args        option, store, default, writable (default true), high_risk, choices, min, max,
     *                                          max_length, get, set.
     * @return array<string, mixed>
     */
    public static function field($label, $group, $type, $description, array $args = array())
    {
        return array_merge(array(
            'label' => $label,
            'group' => $group,
            'type' => $type,
            'default' => $type === 'bool' || $type === 'action' ? false : ($type === 'int' ? 0 : ($type === 'list' ? array() : '')),
            'writable' => true,
            'high_risk' => false,
            'description' => $description,
        ), $args);
    }

    /**
     * System instructions.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function instruction_fields()
    {
        $group = 'instructions';
        $empty = __('Empty: the chatbot introduces itself with the site\'s name and tagline.', 'wpiko-chatbot');
        return array(
            'assistant_type' => self::field(__('Role', 'wpiko-chatbot'), $group, 'text', __('Completes "You are an … for the website", such as AI assistant or AI sales assistant.', 'wpiko-chatbot') . ' ' . $empty, array(
                'option' => 'wpiko_chatbot_responses_assistant_type',
                'fallback' => 'wpiko_chatbot_assistant_type',
            )),
            'website_specialization' => self::field(__('Website specialization', 'wpiko-chatbot'), $group, 'text', __('Completes "The website specializes in …": what the business does or sells, in a few words.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_responses_website_specialization',
                'fallback' => 'wpiko_chatbot_website_specialization',
                'max_length' => 1000,
            )),
            'assistant_tone' => self::field(__('Assistant tone', 'wpiko-chatbot'), $group, 'choice', '', array(
                'option' => 'wpiko_chatbot_responses_assistant_tone',
                'fallback' => 'wpiko_chatbot_assistant_tone',
                'default' => 'friendly',
                'choices' => array(
                    'friendly' => __('Friendly', 'wpiko-chatbot'),
                    'casual' => __('Casual', 'wpiko-chatbot'),
                    'professional' => __('Professional', 'wpiko-chatbot'),
                    'formal' => __('Formal', 'wpiko-chatbot'),
                    'humorous' => __('Humorous', 'wpiko-chatbot'),
                    'educational' => __('Educational', 'wpiko-chatbot'),
                    'enthusiastic' => __('Enthusiastic', 'wpiko-chatbot'),
                ),
            )),
            'assistant_style' => self::field(__('Assistant style', 'wpiko-chatbot'), $group, 'choice', '', array(
                'option' => 'wpiko_chatbot_responses_assistant_style',
                'fallback' => 'wpiko_chatbot_assistant_style',
                'default' => 'professional',
                'choices' => array(
                    'professional' => __('Professional', 'wpiko-chatbot'),
                    'conversational' => __('Conversational', 'wpiko-chatbot'),
                    'helpful' => __('Helpful', 'wpiko-chatbot'),
                    'concise' => __('Concise', 'wpiko-chatbot'),
                    'detailed' => __('Detailed', 'wpiko-chatbot'),
                ),
            )),
            'topic_focus' => self::field(__('Topic focus', 'wpiko-chatbot'), $group, 'choice', __('"website" keeps visitors from using the chatbot, and the owner\'s OpenAI credit, as a free general assistant.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_topic_focus',
                'default' => 'website',
                'choices' => array(
                    'website' => __('Only questions about this website', 'wpiko-chatbot'),
                    'any' => __('Any question', 'wpiko-chatbot'),
                ),
            )),
            'specific_instructions' => self::field(__('Specific system instructions', 'wpiko-chatbot'), $group, 'textarea', __('The owner\'s own rules for answers, one per line. Sent with every message, so keep them short. Facts about the business belong in pages or Q&A, not here.', 'wpiko-chatbot'), array(
                'max_length' => self::MAX_INSTRUCTIONS,
                'get' => array(__CLASS__, 'get_specific_instructions'),
                'set' => array(__CLASS__, 'set_specific_instructions'),
            )),
        );
    }

    /**
     * AI model.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function model_fields()
    {
        $models = array();
        foreach (wpiko_chatbot_get_responses_api_models() as $id => $label) {
            $rates = wpiko_chatbot_usage_model_rates($id);
            $models[$id] = $rates
                /* translators: 1: model name, 2: input price, 3: output price. */
                ? sprintf(__('%1$s (%2$s / %3$s per million tokens, input / output)', 'wpiko-chatbot'), $label, wpiko_chatbot_format_usage_cost($rates['input']), wpiko_chatbot_format_usage_cost($rates['output']))
                : $label;
        }
        return array(
            'model' => self::field(__('AI model', 'wpiko-chatbot'), 'model', 'choice', __('The OpenAI model that answers visitors. Decides quality, speed and cost.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_responses_model',
                'default' => 'gpt-6-luna',
                'choices' => $models,
                'high_risk' => true,
            )),
            'reasoning_effort' => self::field(__('Reasoning effort', 'wpiko-chatbot'), 'model', 'choice', __('How long the model thinks. Not every model supports every value.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_responses_reasoning_effort',
                'default' => 'medium',
                'choices' => array(
                    'none' => __('None', 'wpiko-chatbot'),
                    'low' => __('Low', 'wpiko-chatbot'),
                    'medium' => __('Medium', 'wpiko-chatbot'),
                    'high' => __('High', 'wpiko-chatbot'),
                    'xhigh' => __('X-High', 'wpiko-chatbot'),
                    'max' => __('Max', 'wpiko-chatbot'),
                ),
                'high_risk' => true,
            )),
            'verbosity' => self::field(__('Verbosity', 'wpiko-chatbot'), 'model', 'choice', __('How long replies are.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_responses_verbosity',
                'default' => 'medium',
                'choices' => array(
                    'low' => __('Low', 'wpiko-chatbot'),
                    'medium' => __('Medium', 'wpiko-chatbot'),
                    'high' => __('High', 'wpiko-chatbot'),
                ),
            )),
        );
    }

    /**
     * Message limits.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function limit_fields()
    {
        return array(
            'limits_enabled' => self::field(__('Custom user limits', 'wpiko-chatbot'), 'limits', 'bool', __('Applies the hourly and daily limits below. Built-in limits always apply.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_user_limits_enabled',
                'store' => 'flag',
                'default' => true,
                'high_risk' => true,
            )),
            'limit_hourly' => self::field(__('Hourly limit for each visitor', 'wpiko-chatbot'), 'limits', 'int', __('Messages an hour. 0 uses the built-in limit of 60, which can\'t be raised.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_user_limits_hourly',
                'default' => 20,
                'min' => 0,
                'max' => 60,
                'high_risk' => true,
            )),
            'limit_daily' => self::field(__('Daily limit for each visitor', 'wpiko-chatbot'), 'limits', 'int', __('Messages a day. 0 uses the built-in limit of 300, which can\'t be raised.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_user_limits_daily',
                'default' => 100,
                'min' => 0,
                'max' => 300,
                'high_risk' => true,
            )),
            'limit_site_daily' => self::field(__('Site-wide daily limit', 'wpiko-chatbot'), 'limits', 'int', __('Chat requests a day for all visitors together. Protects the owner\'s OpenAI budget.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_user_limits_site_daily',
                'default' => 1000,
                'min' => 1,
                'max' => 1000000,
                'high_risk' => true,
            )),
            'limit_message' => self::field(__('Limit reached message', 'wpiko-chatbot'), 'limits', 'textarea', __('Shown to a visitor who reached the limit. Empty: the built-in message.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_user_limits_message',
                'max_length' => 500,
            )),
        );
    }

    /**
     * Texts visitors see in the chat.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function text_fields()
    {
        $texts = array(
            'chatbot_name' => array(__('Chatbot name', 'wpiko-chatbot'), 'wpiko_chatbot_name', 'My Chatbot', ''),
            'subtitle' => array(__('Text below the name', 'wpiko-chatbot'), 'wpiko_chatbot_subtitle_text', 'AI assistant', ''),
            'welcome_message' => array(__('Welcome message', 'wpiko-chatbot'), 'wpiko_chatbot_welcome_message', 'Welcome! Type your message to start chatting.', __('Shown when the chat opens. Empty: no message.', 'wpiko-chatbot')),
            'input_placeholder' => array(__('Message box placeholder', 'wpiko-chatbot'), 'wpiko_chatbot_input_placeholder', 'Type your message...', ''),
            'floating_text' => array(__('Text next to the chat icon', 'wpiko-chatbot'), 'wpiko_chatbot_floating_text', 'Chat with us', __('Empty: only the icon.', 'wpiko-chatbot')),
        );
        $fields = array();
        foreach ($texts as $key => $text) {
            $fields[$key] = self::field($text[0], 'texts', 'text', $text[3], array('option' => $text[1], 'default' => $text[2]));
        }
        $fields['suggested_questions'] = self::field(__('Pre-made questions', 'wpiko-chatbot'), 'texts', 'lines', sprintf(
            /* translators: %d: number of questions. */
            __('Buttons that start a conversation, one question per line, at most %d.', 'wpiko-chatbot'),
            self::MAX_QUESTIONS
        ), array(
            'option' => 'wpiko_chatbot_questions',
            'store' => 'lines',
            'max' => self::MAX_QUESTIONS,
        ));

        $menu = array(
            'menu_new_chat' => array(__('Menu: new chat', 'wpiko-chatbot'), 'wpiko_chatbot_menu_clear_chat', 'Start New Chat'),
            'menu_sound_off' => array(__('Menu: turn sound off', 'wpiko-chatbot'), 'wpiko_chatbot_menu_sound_off', 'Turn Sound Off'),
            'menu_sound_on' => array(__('Menu: turn sound on', 'wpiko-chatbot'), 'wpiko_chatbot_menu_sound_on', 'Turn Sound On'),
            'menu_transcript' => array(__('Menu: download transcript', 'wpiko-chatbot'), 'wpiko_chatbot_menu_download_transcript', 'Download Transcript'),
        );
        foreach ($menu as $key => $text) {
            $fields[$key] = self::field($text[0], 'texts', 'text', '', array('option' => $text[1], 'default' => $text[2], 'required' => true));
        }

        $labels = wpiko_chatbot_get_error_message_labels();
        foreach (wpiko_chatbot_get_default_error_messages() as $id => $default) {
            $fields['error_' . $id] = self::field(
                /* translators: %s: kind of error, such as Server Busy. */
                sprintf(__('Error message: %s', 'wpiko-chatbot'), isset($labels[$id]) ? $labels[$id] : $id),
                'texts',
                'text',
                '',
                array(
                    'default' => $default,
                    'required' => true,
                    'get' => function () use ($id) {
                        $messages = wpiko_chatbot_get_error_messages();
                        return stripslashes((string) $messages[$id]);
                    },
                    'set' => function ($value) use ($id) {
                        $messages = wpiko_chatbot_get_error_messages();
                        $messages[$id] = $value;
                        update_option('wpiko_chatbot_error_messages_grouped', $messages);
                    },
                )
            );
        }
        return $fields;
    }

    /**
     * Proactive greeting.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function greeting_fields()
    {
        $group = 'greeting';
        $fields = array(
            'greeting_enabled' => self::field(__('Proactive greeting', 'wpiko-chatbot'), $group, 'bool', __('A greeting card next to the floating chat icon.', 'wpiko-chatbot'), array('option' => 'wpiko_chatbot_proactive_enabled')),
            'greeting_heading' => self::field(__('Greeting heading', 'wpiko-chatbot'), $group, 'text', __('Empty: no heading.', 'wpiko-chatbot'), array('option' => 'wpiko_chatbot_proactive_heading', 'default' => 'Hi!')),
            'greeting_message' => self::field(__('Greeting message', 'wpiko-chatbot'), $group, 'textarea', '', array('option' => 'wpiko_chatbot_proactive_message', 'default' => "Looking for something specific? We'll help you find it!", 'max_length' => 500)),
            'greeting_trigger' => self::field(__('When the greeting appears', 'wpiko-chatbot'), $group, 'choice', '', array(
                'option' => 'wpiko_chatbot_proactive_trigger',
                'default' => 'delay',
                'choices' => array(
                    'immediate' => __('Immediately on page load', 'wpiko-chatbot'),
                    'delay' => __('After a delay', 'wpiko-chatbot'),
                    'scroll' => __('After scrolling down the page', 'wpiko-chatbot'),
                ),
            )),
            'greeting_delay' => self::field(__('Greeting delay in seconds', 'wpiko-chatbot'), $group, 'int', '', array('option' => 'wpiko_chatbot_proactive_delay', 'default' => 5, 'min' => 0, 'max' => 300)),
            'greeting_scroll_depth' => self::field(__('Greeting scroll depth in percent', 'wpiko-chatbot'), $group, 'int', '', array('option' => 'wpiko_chatbot_proactive_scroll_depth', 'default' => 30, 'min' => 1, 'max' => 100)),
            'greeting_frequency' => self::field(__('How often the greeting shows', 'wpiko-chatbot'), $group, 'choice', '', array(
                'option' => 'wpiko_chatbot_proactive_frequency',
                'default' => 'session',
                'choices' => array(
                    'session' => __('Once per session', 'wpiko-chatbot'),
                    'once' => __('Only once (per visitor)', 'wpiko-chatbot'),
                    'always' => __('Every page visit', 'wpiko-chatbot'),
                ),
            )),
            'greeting_show_input' => self::field(__('Quick message box in the greeting', 'wpiko-chatbot'), $group, 'bool', '', array('option' => 'wpiko_chatbot_proactive_show_input', 'store' => 'flag', 'default' => true)),
            'greeting_placeholder' => self::field(__('Quick message placeholder', 'wpiko-chatbot'), $group, 'text', '', array('option' => 'wpiko_chatbot_proactive_placeholder', 'default' => 'Write a message...')),
        );
        foreach (self::devices() as $device => $label) {
            /* translators: %s: device, such as Mobile. */
            $fields['greeting_hide_' . $device] = self::field(sprintf(__('Hide the greeting on: %s', 'wpiko-chatbot'), $label), $group, 'bool', '', array('option' => 'wpiko_chatbot_proactive_hide_' . $device));
        }
        return $fields;
    }

    /**
     * Colors and image.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function appearance_fields()
    {
        $presets = array();
        foreach (wpiko_chatbot_get_normalized_style_presets() as $id => $preset) {
            $presets[$id] = $preset['label'];
        }
        $fields = array(
            'chatbot_image' => self::field(__('Chatbot image', 'wpiko-chatbot'), 'appearance', 'image', __('Address or ID of an image in the Media Library. Empty: the plugin\'s own icon.', 'wpiko-chatbot'), array(
                'option' => 'wpiko_chatbot_image',
                'default' => WPIKO_CHATBOT_PLUGIN_URL . 'assets/images/chatbot-icon.png',
            )),
            'style_preset' => self::field(__('Color preset', 'wpiko-chatbot'), 'appearance', 'choice', __('Sets every color at once. "custom" means that the colors match no preset; it can\'t be set. Add single colors to the same change to adjust the preset.', 'wpiko-chatbot'), array(
                'choices' => $presets,
                'get' => 'wpiko_chatbot_get_active_style_preset_id',
                'set' => '__return_true', // prepare() turns a preset into its colors.
            )),
        );

        $labels = array(
            'primary_color' => __('Accent: buttons, links and chat icon', 'wpiko-chatbot'),
            'primary_text_color' => __('Text on the accent color', 'wpiko-chatbot'),
            'chatbot_background_color' => __('Chat window background', 'wpiko-chatbot'),
            'chatbot_header_color' => __('Header background', 'wpiko-chatbot'),
            'chatbot_border_color' => __('Borders', 'wpiko-chatbot'),
            'chatbot_name_color' => __('Chatbot name', 'wpiko-chatbot'),
            'user_background_color' => __('Visitor message background', 'wpiko-chatbot'),
            'user_text_color' => __('Visitor message text', 'wpiko-chatbot'),
            'bot_background_color' => __('Chatbot message background', 'wpiko-chatbot'),
            'bot_text_color' => __('Chatbot message text', 'wpiko-chatbot'),
            'admin_message_label_color' => __('Live agent label', 'wpiko-chatbot'),
            'admin_message_background_color' => __('Live agent message background', 'wpiko-chatbot'),
            'admin_message_border_color' => __('Live agent message border', 'wpiko-chatbot'),
            'admin_message_text_color' => __('Live agent message text', 'wpiko-chatbot'),
            'icon_color' => __('Icons', 'wpiko-chatbot'),
            'input_background_color' => __('Message box background', 'wpiko-chatbot'),
            'floating_text_bg_color' => __('Background of the text next to the chat icon', 'wpiko-chatbot'),
        );
        foreach (wpiko_chatbot_get_style_color_fields() as $color => $option) {
            if (!self::has_color($color)) {
                continue;
            }
            /* translators: %s: part of the chat window. */
            $fields['color_' . $color] = self::field(sprintf(__('Color: %s', 'wpiko-chatbot'), isset($labels[$color]) ? $labels[$color] : $color), 'appearance', 'color', '', array(
                'option' => $option,
                'default' => wpiko_chatbot_get_style_color_default($color),
            ));
        }
        $fields['show_user_border'] = self::field(__('Borders around visitor messages', 'wpiko-chatbot'), 'appearance', 'bool', '', array('option' => 'wpiko_chatbot_show_user_border', 'store' => 'flag', 'default' => true));
        return $fields;
    }

    /**
     * Where visitors see the chatbot.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function placement_fields()
    {
        $group = 'placement';
        $fields = array(
            'floating_enabled' => self::field(__('Floating chatbot', 'wpiko-chatbot'), $group, 'bool', __('Shows the chat icon on the site.', 'wpiko-chatbot'), array('option' => 'wpiko_chatbot_enable_floating', 'high_risk' => true)),
            'floating_position' => self::field(__('Chat icon position', 'wpiko-chatbot'), $group, 'choice', '', array(
                'option' => 'wpiko_chatbot_floating_position',
                'default' => 'right',
                'choices' => array(
                    'right' => __('Bottom Right', 'wpiko-chatbot'),
                    'left' => __('Bottom Left', 'wpiko-chatbot'),
                    'top-right' => __('Top Right', 'wpiko-chatbot'),
                    'top-left' => __('Top Left', 'wpiko-chatbot'),
                ),
            )),
            'floating_width' => self::field(__('Chat window width in pixels', 'wpiko-chatbot'), $group, 'int', '', array('option' => 'wpiko_chatbot_floating_width', 'default' => 380, 'min' => 280, 'max' => 800)),
            'floating_height' => self::field(__('Height of the messages in pixels', 'wpiko-chatbot'), $group, 'int', '', array('option' => 'wpiko_chatbot_floating_height', 'default' => 620, 'min' => 200, 'max' => 1000)),
        );
        foreach (self::devices() as $device => $label) {
            /* translators: %s: device, such as Mobile. */
            $fields['hide_on_' . $device] = self::field(sprintf(__('Hide the floating chatbot on: %s', 'wpiko-chatbot'), $label), $group, 'bool', '', array('option' => 'wpiko_chatbot_hide_on_' . $device, 'high_risk' => true));
        }
        $pages = array(
            'home' => __('Home Page', 'wpiko-chatbot'),
            'blog' => __('Posts Page', 'wpiko-chatbot'),
            'articles' => __('Article Pages', 'wpiko-chatbot'),
            'cart' => __('Cart Page', 'wpiko-chatbot'),
            'checkout' => __('Checkout Page', 'wpiko-chatbot'),
        );
        foreach ($pages as $page => $label) {
            /* translators: %s: kind of page, such as Cart Page. */
            $fields['exclude_' . $page] = self::field(sprintf(__('No floating chatbot on: %s', 'wpiko-chatbot'), $label), $group, 'bool', '', array('option' => 'wpiko_chatbot_exclude_' . $page));
        }
        $fields['excluded_paths'] = self::field(__('No floating chatbot on these addresses', 'wpiko-chatbot'), $group, 'textarea', __('One path per line, such as /about-us/.', 'wpiko-chatbot'), array(
            'option' => 'wpiko_chatbot_custom_exclusions',
            'validate' => array(__CLASS__, 'validate_paths'),
        ));
        $fields['shortcode_width'] = self::field(__('Shortcode chatbot width in pixels', 'wpiko-chatbot'), $group, 'int', __('For the chatbot placed in a page with [wpiko_chatbot].', 'wpiko-chatbot'), array('option' => 'wpiko_chatbot_width', 'default' => 1280, 'min' => 280, 'max' => 2000));
        $fields['shortcode_height'] = self::field(__('Shortcode chatbot height in pixels', 'wpiko-chatbot'), $group, 'int', '', array('option' => 'wpiko_chatbot_height', 'default' => 500, 'min' => 200, 'max' => 2000));
        return $fields;
    }

    /**
     * Settings listed for reading only.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function read_only_fields()
    {
        return array(
            'conversation_memory' => self::field(__('Conversation memory', 'wpiko-chatbot'), 'features', 'choice', __('How long a visitor\'s chat is remembered.', 'wpiko-chatbot'), array(
                'writable' => false,
                'choices' => wpiko_chatbot_conversation_memory_choices(),
                'get' => 'wpiko_chatbot_get_conversation_memory',
            )),
            'visitor_location' => self::field(__('Visitor location', 'wpiko-chatbot'), 'features', 'bool', __('Looks up the visitor\'s country and city with FreeIPAPI.', 'wpiko-chatbot'), array(
                'writable' => false,
                'get' => 'wpiko_chatbot_visitor_location_enabled',
            )),
            'sound' => self::field(__('Sounds', 'wpiko-chatbot'), 'features', 'bool', '', array('writable' => false, 'option' => 'wpiko_chatbot_sound_enabled', 'store' => 'flag', 'default' => true)),
            'transcript_download' => self::field(__('Transcript download', 'wpiko-chatbot'), 'features', 'bool', '', array('writable' => false, 'option' => 'wpiko_chatbot_enable_transcript_download', 'store' => 'flag', 'default' => true)),
        );
    }

    /**
     * Devices with their own visibility settings.
     *
     * @return array<string, string>
     */
    private static function devices()
    {
        return array(
            'desktop' => __('Desktop', 'wpiko-chatbot'),
            'tablet' => __('Tablet', 'wpiko-chatbot'),
            'mobile' => __('Mobile', 'wpiko-chatbot'),
        );
    }

    /**
     * Whether a color is in use: the live agent's colors need Pro.
     *
     * @param string $color Color field.
     * @return bool
     */
    private static function has_color($color)
    {
        return defined('WPIKO_CHATBOT_PRO_VERSION') || !in_array($color, wpiko_chatbot_get_pro_style_color_fields(), true);
    }

    /**
     * Current value of a field, in its type.
     *
     * @param array<string, mixed> $field Field.
     * @return mixed
     */
    private static function value(array $field)
    {
        if ($field['type'] === 'action') {
            return false;
        }
        if (isset($field['get'])) {
            $value = call_user_func($field['get']);
        } else {
            $value = get_option($field['option'], null);
            if (($value === null || $value === '') && isset($field['fallback'])) {
                $value = get_option($field['fallback'], null);
            }
            if ($value === null) {
                return $field['default'];
            }
        }
        switch ($field['type']) {
            case 'bool':
                return !empty($value);
            case 'int':
                return (int) $value;
            case 'color':
                $color = sanitize_hex_color((string) $value);
                return $color ? strtolower($color) : $field['default'];
            case 'choice':
                // The active preset can be "custom", which is not a choice.
                return isset($field['get']) || isset($field['choices'][(string) $value]) ? (string) $value : $field['default'];
            case 'lines':
                return implode("\n", array_filter(array_map('strval', (array) $value), 'strlen'));
            case 'list':
                return array_values((array) $value);
        }
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Checks and cleans a value for a field.
     *
     * @param array<string, mixed> $field Field.
     * @param mixed                $value Value.
     * @return mixed|WP_Error
     */
    private static function clean_value(array $field, $value)
    {
        /* translators: %s: setting name. */
        $invalid = new WP_Error('wpiko_chatbot_bad_setting', sprintf(__('The value for "%s" is not valid.', 'wpiko-chatbot'), $field['label'])
            /* translators: %s: list of values. */
            . (isset($field['choices']) ? ' ' . sprintf(__('Use: %s.', 'wpiko-chatbot'), implode(', ', array_keys($field['choices']))) : ''));

        if ($field['type'] === 'list') {
            if (!is_array($value)) {
                return $invalid;
            }
            $value = array_values(array_unique(array_filter($value, 'is_scalar')));
            return array_diff($value, array_map('strval', array_keys($field['choices']))) ? $invalid : $value;
        }
        if (!is_scalar($value)) {
            return $invalid;
        }

        switch ($field['type']) {
            case 'bool':
            case 'action':
                if (is_bool($value)) {
                    return $value;
                }
                return in_array($value, array(0, 1, '0', '1'), true) ? (bool) (int) $value : $invalid;

            case 'int':
                if (!is_numeric($value) || (string) (int) $value !== (string) $value) {
                    return $invalid;
                }
                $value = (int) $value;
                if ($value < $field['min'] || $value > $field['max']) {
                    return new WP_Error('wpiko_chatbot_bad_setting', sprintf(
                        /* translators: 1: setting name, 2: lowest value, 3: highest value. */
                        __('"%1$s" must be from %2$s to %3$s.', 'wpiko-chatbot'),
                        $field['label'],
                        number_format_i18n($field['min']),
                        number_format_i18n($field['max'])
                    ));
                }
                return $value;

            case 'choice':
                return isset($field['choices'][(string) $value]) ? (string) $value : $invalid;

            case 'color':
                $color = sanitize_hex_color((string) $value);
                /* translators: %s: setting name. */
                return $color ? strtolower($color) : new WP_Error('wpiko_chatbot_bad_setting', sprintf(__('Use a hex color such as #0968fe for "%s".', 'wpiko-chatbot'), $field['label']));

            case 'image':
                if ((string) $value === '') {
                    return $field['default'];
                }
                if ($value === $field['default']) {
                    return $value;
                }
                $id = is_numeric($value) ? absint($value) : attachment_url_to_postid((string) $value);
                $url = $id && wp_attachment_is_image($id) ? wp_get_attachment_url($id) : '';
                /* translators: %s: setting name. */
                return $url ? $url : new WP_Error('wpiko_chatbot_bad_setting', sprintf(__('Use the address or ID of an image in the Media Library for "%s".', 'wpiko-chatbot'), $field['label']));

            case 'lines':
                $lines = array_values(array_filter(array_map('sanitize_text_field', preg_split('/[\r\n]+/', (string) $value)), 'strlen'));
                if (count($lines) > $field['max'] || ($lines && max(array_map(array(__CLASS__, 'length'), $lines)) > self::MAX_TEXT)) {
                    return new WP_Error('wpiko_chatbot_bad_setting', sprintf(
                        /* translators: 1: setting name, 2: number of lines, 3: number of characters. */
                        __('"%1$s" takes at most %2$d lines of %3$d characters.', 'wpiko-chatbot'),
                        $field['label'],
                        $field['max'],
                        self::MAX_TEXT
                    ));
                }
                return implode("\n", $lines);
        }

        $multiline = $field['type'] === 'textarea';
        $text = $multiline ? sanitize_textarea_field((string) $value) : sanitize_text_field((string) $value);
        $max = isset($field['max_length']) ? $field['max_length'] : ($multiline ? self::MAX_TEXTAREA : self::MAX_TEXT);
        if (self::length($text) > $max) {
            return new WP_Error('wpiko_chatbot_bad_setting', sprintf(
                /* translators: 1: setting name, 2: number of characters. */
                __('"%1$s" can have at most %2$s characters.', 'wpiko-chatbot'),
                $field['label'],
                number_format_i18n($max)
            ));
        }
        if ($text === '' && !empty($field['required'])) {
            /* translators: %s: setting name. */
            return new WP_Error('wpiko_chatbot_bad_setting', sprintf(__('"%s" can\'t be empty.', 'wpiko-chatbot'), $field['label']));
        }
        return isset($field['validate']) ? call_user_func($field['validate'], $text) : $text;
    }

    /**
     * Saves a clean value.
     *
     * @param array<string, mixed> $field Field.
     * @param mixed                $value Clean value.
     * @return true|WP_Error
     */
    private static function save(array $field, $value)
    {
        if ($field['type'] === 'action' && !$value) {
            return true; // Nothing to run, for example when a change is undone.
        }
        if (isset($field['set'])) {
            $saved = call_user_func($field['set'], $value);
            return is_wp_error($saved) ? $saved : true;
        }
        update_option($field['option'], self::stored($field, $value));
        return true;
    }

    /**
     * A value as its option stores it.
     *
     * @param array<string, mixed> $field Field.
     * @param mixed                $value Clean value.
     * @return mixed
     */
    private static function stored(array $field, $value)
    {
        $store = isset($field['store']) ? $field['store'] : '';
        if ($field['type'] === 'bool') {
            return $value ? '1' : ($store === 'flag' ? '0' : '');
        }
        if ($store === 'lines') {
            return $value === '' ? array() : explode("\n", (string) $value);
        }
        return $value;
    }

    /**
     * Number of characters.
     *
     * @param string $text Text.
     * @return int
     */
    public static function length($text)
    {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    /**
     * The owner's own instructions.
     *
     * @return string
     */
    public static function get_specific_instructions()
    {
        $saved = wpiko_chatbot_get_system_instructions();
        return (string) $saved['specific'];
    }

    /**
     * Saves the owner's own instructions.
     *
     * @param string $text Clean text.
     * @return bool
     */
    public static function set_specific_instructions($text)
    {
        $saved = wpiko_chatbot_get_system_instructions();
        // This function removes one level of slashes, as from a form.
        return wpiko_chatbot_update_system_instructions(wp_slash($saved['main']), wp_slash($text));
    }

    /**
     * Checks a list of paths, one per line. A full address of this site becomes its path.
     *
     * @param string $text Clean text.
     * @return string|WP_Error
     */
    public static function validate_paths($text)
    {
        $paths = array();
        foreach (preg_split('/[\r\n]+/', $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (stripos($line, home_url('/')) === 0) {
                $line = (string) wp_parse_url($line, PHP_URL_PATH);
            }
            if ($line === '' || $line[0] !== '/' || preg_match('/\s/', $line)) {
                /* translators: %s: the line that is not a path. */
                return new WP_Error('wpiko_chatbot_bad_setting', sprintf(__('"%s" is not a path on this site. Use one path per line, such as /about-us/.', 'wpiko-chatbot'), $line));
            }
            $paths[] = $line;
        }
        return implode("\n", $paths);
    }
}
