<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * HTML supported in chat replies. Never allow scripts, event handlers, arbitrary
 * data attributes, inline styles, forms, SVG, or embedded documents here.
 */
function wpiko_chatbot_get_allowed_message_html() {
    $allowed = array();
    foreach (array('b', 'bdi', 'blockquote', 'br', 'code', 'del', 'div', 'em', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'ins', 'li', 'ol', 'p', 'pre', 's', 'span', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'th', 'thead', 'tr', 'u', 'ul') as $tag) {
        $allowed[$tag] = array('class' => true);
    }
    $allowed['a'] = array(
        'href' => true, 'title' => true, 'target' => true, 'rel' => true,
        'class' => true, 'data-wpiko-prefill' => true,
    );
    $allowed['img'] = array(
        'src' => true, 'alt' => true, 'class' => true,
        'width' => true, 'height' => true, 'loading' => true,
    );
    return $allowed;
}

/**
 * Final HTML boundary for model output and previously stored rich messages.
 * Do not decode entities or run HTML-producing filters after this step.
 */
function wpiko_chatbot_sanitize_message_html($message) {
    return wp_kses((string) $message, wpiko_chatbot_get_allowed_message_html(), array('http', 'https', 'mailto', 'tel'));
}

/**
 * Render historical messages, including rows saved before output was secured.
 * Visitor, admin and error messages are plain text; only assistants use HTML.
 */
function wpiko_chatbot_render_message($message, $role) {
    if ($role === 'assistant') {
        // Browsers render emoji entities directly. Decoding rich HTML here would
        // revive escaped tags and break quoted attributes such as contact JSON.
        // Tables first: nl2br would split their rows into separate text parts.
        return wpiko_chatbot_process_message(nl2br(wpiko_chatbot_markdown_tables((string) $message)));
    }
    $message = wpiko_chatbot_process_emoji((string) $message);
    return nl2br(esc_html($message));
}

/**
 * Transform text only: never rewrite HTML attributes or existing links/code.
 */
function wpiko_chatbot_map_message_text($text, $callback) {
    $parts = wp_html_split($text);
    $protected_depth = 0;
    foreach ($parts as $index => $part) {
        if ($index % 2) {
            if (preg_match('/^<\/(?:a|code|pre)\s*>/i', $part)) {
                $protected_depth = max(0, $protected_depth - 1);
            } elseif (preg_match('/^<(?:a|code|pre)(?:\s|>)/i', $part)) {
                $protected_depth++;
            }
        } elseif (!$protected_depth) {
            $parts[$index] = call_user_func($callback, $part);
        }
    }
    return implode('', $parts);
}

function wpiko_chatbot_replace_message_text($pattern, $callback, $text) {
    return wpiko_chatbot_map_message_text($text, function ($part) use ($pattern, $callback) {
        return preg_replace_callback($pattern, $callback, $part);
    });
}

// Add markdown
function wpiko_chatbot_process_markdown($text) {
    return wpiko_chatbot_map_message_text($text, function ($text) {
        // Tables before inline formatting, so **bold** etc. still work in cells.
        $text = wpiko_chatbot_markdown_tables($text);

        // Convert headers
        $text = preg_replace('/^### (.*?)$/m', '<h3>$1</h3>', $text);
        $text = preg_replace('/^## (.*?)$/m', '<h2>$1</h2>', $text);
        $text = preg_replace('/^# (.*?)$/m', '<h1>$1</h1>', $text);
    
        // Convert bold text
        $text = preg_replace('/\*\*(.*?)\*\*/', '<strong>$1</strong>', $text);
        $text = preg_replace('/__(.*?)__/', '<strong>$1</strong>', $text);
    
        // Convert italic text
        $text = preg_replace('/\*(.*?)\*/', '<em>$1</em>', $text);
        $text = preg_replace('/_(.*?)_/', '<em>$1</em>', $text);
    
        return $text;
    });
}

/**
 * Turn Markdown (GitHub-style) tables into HTML tables.
 *
 * A table is a header row, a separator row such as |---|:---:| and any
 * following rows that contain a "|". The HTML is written on one line, so
 * nl2br() and the browser's "\n to <br>" never add <br> inside the table,
 * and the line break right after the table is dropped (the table is a block).
 * Cell text is left as it is: inline Markdown runs afterwards and the whole
 * reply still goes through wpiko_chatbot_sanitize_message_html().
 *
 * @param string $text Reply text with "\n" line breaks.
 * @return string
 */
function wpiko_chatbot_markdown_tables($text) {
    $text = (string) $text;
    if (strpos($text, '|') === false || strpos($text, '-') === false) {
        return $text;
    }

    $lines = explode("\n", str_replace("\r\n", "\n", $text));
    $count = count($lines);
    $output = array();

    for ($i = 0; $i < $count; $i++) {
        $header = $lines[$i];
        $aligns = ($i + 1 < $count && strpos($header, '|') !== false)
            ? wpiko_chatbot_markdown_table_aligns($lines[$i + 1])
            : null;
        $header_cells = $aligns ? wpiko_chatbot_markdown_table_cells($header) : array();

        if (!$aligns || count($header_cells) !== count($aligns)) {
            $output[] = $header;
            continue;
        }

        $columns = count($aligns);
        $rows = array();
        $j = $i + 2;
        while ($j < $count && trim($lines[$j]) !== '' && strpos($lines[$j], '|') !== false) {
            $rows[] = wpiko_chatbot_markdown_table_cells($lines[$j]);
            $j++;
        }

        $html = '<div class="wpiko-table-wrap"><table class="wpiko-table"><thead><tr>';
        foreach ($header_cells as $index => $cell) {
            $html .= wpiko_chatbot_markdown_table_cell('th', $cell, $aligns[$index]);
        }
        $html .= '</tr></thead>';
        if ($rows) {
            $html .= '<tbody>';
            foreach ($rows as $row) {
                $html .= '<tr>';
                for ($c = 0; $c < $columns; $c++) {
                    $html .= wpiko_chatbot_markdown_table_cell('td', isset($row[$c]) ? $row[$c] : '', $aligns[$c]);
                }
                $html .= '</tr>';
            }
            $html .= '</tbody>';
        }
        $html .= '</table></div>';

        // Join the next line to the table instead of starting it with a break.
        if ($j < $count) {
            $html .= $lines[$j];
            $j++;
        }
        $output[] = $html;
        $i = $j - 1;
    }

    return implode("\n", $output);
}

/**
 * Column alignments of a Markdown table separator row, or null when the line
 * is not one. Values: '', 'left', 'center' or 'right'.
 */
function wpiko_chatbot_markdown_table_aligns($line) {
    $line = trim($line);
    if (strpos($line, '|') === false || !preg_match('/^\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?$/', $line)) {
        return null;
    }
    $aligns = array();
    foreach (wpiko_chatbot_markdown_table_cells($line) as $cell) {
        $left = substr($cell, 0, 1) === ':';
        $right = substr($cell, -1) === ':';
        $aligns[] = ($left && $right) ? 'center' : ($right ? 'right' : ($left ? 'left' : ''));
    }
    return $aligns;
}

/**
 * Split a Markdown table row into trimmed cells. "\|" is a literal pipe.
 */
function wpiko_chatbot_markdown_table_cells($line) {
    $line = trim($line);
    if (substr($line, 0, 1) === '|') {
        $line = substr($line, 1);
    }
    if (substr($line, -1) === '|' && substr($line, -2) !== '\\|') {
        $line = substr($line, 0, -1);
    }
    $cells = preg_split('/(?<!\\\\)\|/', $line);
    return array_map(function ($cell) {
        return trim(str_replace('\\|', '|', $cell));
    }, $cells);
}

function wpiko_chatbot_markdown_table_cell($tag, $content, $align) {
    $class = ($align === 'center' || $align === 'right') ? ' class="align-' . $align . '"' : '';
    return '<' . $tag . $class . '>' . $content . '</' . $tag . '>';
}

/**
 * Process emoji in text for proper display - Conversations History
 *
 * @param string $text Text that may contain emoji characters or HTML entities
 * @return string Decoded plain text; must be escaped before HTML output.
 */
function wpiko_chatbot_process_emoji($text) {
    // First decode HTML entities
    $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    
    // Ensure emoji are properly displayed (convert shortcodes to actual emoji if any)
    if (function_exists('wp_emoji_decode')) {
        $text = wp_emoji_decode($text);
    }
    
    return $text;
}


/**
 * Split the characters that follow a web address in a sentence from the address.
 *
 * Punctuation at the end ("…/docs/." or "…/docs/,") and a closing bracket
 * without its opening one ("(see https://example.com/docs/)") are not part of
 * the address, as in common Markdown tools. Brackets that belong to the
 * address stay: https://en.wikipedia.org/wiki/Example_(disambiguation).
 *
 * @param string $url Address as found in the text.
 * @return array{0: string, 1: string} The address and the characters after it.
 */
function wpiko_chatbot_split_url_suffix($url) {
    $url = (string) $url;
    $end = strlen($url);
    $extra_round = substr_count($url, ')') - substr_count($url, '(');
    $extra_square = substr_count($url, ']') - substr_count($url, '[');
    while ($end > 0) {
        $last = $url[$end - 1];
        if (')' === $last && $extra_round > 0) {
            $extra_round--;
        } elseif (']' === $last && $extra_square > 0) {
            $extra_square--;
        } elseif (false === strpos('.,:;!?*\'"', $last)) {
            break;
        }
        $end--;
    }
    return array(substr($url, 0, $end), substr($url, $end));
}

/**
 * Give Markdown links to this site's own pages their full address, so
 * "[Support](/support/)" becomes "[Support](https://example.com/support/)".
 *
 * Runs before addresses are protected and links are built: from there on they
 * are handled like any other link, and they also work outside the website
 * (transcripts, the mobile app). Only complete links that start with a single
 * "/" are changed; other text in brackets stays as it is.
 *
 * @param string $text Reply text.
 * @return string
 */
function wpiko_chatbot_complete_relative_links($text) {
    if (strpos($text, '](/') === false) {
        return $text;
    }
    $home = wp_parse_url(home_url());
    if (empty($home['scheme']) || empty($home['host'])) {
        return $text;
    }
    $origin = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
    $destination = '/(?!/)(?:[^\s()<>]|\([^\s()<>]*\))*';
    $title = '(?:\s+(?:"[^"]*"|\'[^\']*\'))?';

    return wpiko_chatbot_replace_message_text('~\[[^\[\]<>]+\]\((?=' . $destination . $title . '\s*\))~', function ($matches) use ($origin) {
        return $matches[0] . $origin;
    }, $text);
}

/**
 * Render explicit Markdown links, the legacy "[label] URL" form, and bare URLs.
 * Only an explicit destination can have a title or end in sentence punctuation,
 * and only explicit links can point to an email address or a phone number:
 * "[Email us](mailto:hello@example.com)", "[Call us](tel:+1 555 0100)".
 */
function wpiko_chatbot_format_web_links($text, $use_wp_functions) {
    $site_domain = wp_parse_url(get_site_url(), PHP_URL_HOST);
    $label = '\[([^\[\]<>]+)\]';
    $scheme = '(?:https?://|www\.)';
    $destination = $scheme . '(?:[^\s()<>]|\([^\s()<>]*\))+';
    $title = '(?:\s+(?:"[^"]*"|\'[^\']*\'))?';
    $contact = 'mailto:[^\s()<>@]+@[^\s()<>]+|tel:(?=[^)]*\d)\+?(?:[\d\s.-]|\([\d\s.-]*\))+';
    $explicit = $label . '\s*\(\s*(' . $destination . '|' . $contact . ')' . $title . '\s*\)';
    $bare = '(?:' . $label . '\s*)?(' . $scheme . '[^\s<>"]+)';

    return wpiko_chatbot_replace_message_text('~' . $explicit . '|' . $bare . '~i', function ($matches) use ($site_domain, $use_wp_functions) {
        $suffix = '';
        if (isset($matches[4])) {
            list($url, $suffix) = wpiko_chatbot_split_url_suffix($matches[4]);
            $label = $matches[3] !== '' ? $matches[3] : $url;
        } else {
            list(, $label, $url) = $matches;
        }

        if (preg_match('/^(?:mailto|tel):/i', $url)) {
            if (stripos($url, 'tel:') === 0) {
                // Dialers need the number without spaces, dots, dashes and brackets.
                $url = 'tel:' . preg_replace('/[^\d+]/', '', $url);
            }
            return sprintf('<a href="%s">%s</a>',
                $use_wp_functions ? esc_url($url) : $url,
                $use_wp_functions ? esc_html($label) : $label
            );
        }

        if (stripos($url, 'www.') === 0) {
            $url = 'http://' . $url;
        }
        $target = wp_parse_url($url, PHP_URL_HOST) === $site_domain ? '' : ' target="_blank"';
        $link = sprintf('<a href="%s"%s rel="noopener noreferrer">%s</a>',
            $use_wp_functions ? esc_url($url) : $url,
            $target,
            $use_wp_functions ? esc_html($label) : $label
        );
        // Pro may append a product card after the link and its sentence punctuation.
        return apply_filters('wpiko_chatbot_formatted_web_link', $link . $suffix, $url);
    }, $text);
}

// Make links clickable
function wpiko_chatbot_process_links($text, $use_wp_functions = true) {
    // Ensure $text is a string before processing
    if (!is_string($text)) {
        wpiko_chatbot_log('wpiko_chatbot_process_links received non-string input: ' . gettype($text) . ' - ' . wp_json_encode($text), 'warning');
        $text = is_array($text) ? wp_json_encode($text) : (string) $text;
    }
    
    // Protect structured markers before URLs too, so prefill URLs are not
    // stranded as URL placeholders inside the marker's saved JSON.
    $text = apply_filters('wpiko_chatbot_before_markdown', $text);

    // Links to this site's own pages, such as [Support](/support/).
    $text = wpiko_chatbot_complete_relative_links($text);

    // Store URLs in array and replace with placeholders
    $urls = array();
    
    // First, protect URLs (and email addresses in links) by replacing them with placeholders
    $text = preg_replace_callback('/((?:https?:\/\/|www\.)[^\s<>"]+|(?<=\]\()mailto:[^\s()<>"]+)/i', function($matches) use (&$urls) {
        // Trailing punctuation, markdown characters and an unmatched ")" stay outside.
        list($clean_url, $suffix) = wpiko_chatbot_split_url_suffix($matches[1]);

        $placeholder = '%%URL' . count($urls) . '%%';
        $urls[] = $clean_url;
        return $placeholder . $suffix;
    }, $text);

    // Apply markdown processing
    $text = wpiko_chatbot_process_markdown($text);

    // Restore URLs
    $text = preg_replace_callback('/%%URL(\d+)%%/', function($matches) use ($urls) {
        return isset($urls[(int)$matches[1]]) ? $urls[(int)$matches[1]] : $matches[0];
    }, $text);

    $text = apply_filters('wpiko_chatbot_processed_markdown', $text);
    $text = wpiko_chatbot_format_web_links($text, $use_wp_functions);

    // Handle email addresses
    $emailPattern = '/\b([A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Z|a-z]{2,})\b/';
    $text = wpiko_chatbot_replace_message_text($emailPattern, function($matches) use ($use_wp_functions) {
        $email = $matches[1];
        if ($use_wp_functions) {
            return sprintf('<a href="mailto:%s">%s</a>', esc_attr($email), esc_html($email));
        } else {
            return "<a href=\"mailto:$email\">$email</a>";
        }
    }, $text);

    // Markdown, model HTML and Pro-generated markup all cross the same boundary.
    return wpiko_chatbot_sanitize_message_html($text);
}


// Main link processing function
function wpiko_chatbot_process_message($text) {
    // First protect URLs, then apply markdown, then process links
    return wpiko_chatbot_process_links($text, true);
}
