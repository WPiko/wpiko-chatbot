<?php
// Live check, LOCAL SITE ONLY: open as an admin at
// /wp-content/plugins/wpiko-chatbot/tests/markdown-links-live.php
// Links in AI replies (2.1.8): addresses in brackets, Markdown links with a
// title, punctuation after an address. Uses the site's real WordPress
// formatting and KSES; changes nothing. Keep tests out of release ZIPs.
require dirname(__DIR__, 4) . '/wp-load.php';

if (!current_user_can('manage_options') || !preg_match('/\.(local|test|localhost)$/', (string) wp_parse_url(home_url(), PHP_URL_HOST))) {
    status_header(403);
    exit('Admins on a local site only.');
}
header('Content-Type: text/plain; charset=utf-8');

$site = home_url('/');
$cases = array(
    // name => array(reply, link address that must be there, text that must follow the link)
    'address in brackets'          => array('See the guide (see https://example.com/docs/) for more.', 'https://example.com/docs/', '</a>) for more.'),
    'brackets then full stop'      => array('Our docs (https://example.com/docs/).', 'https://example.com/docs/', '</a>).'),
    'full stop kept'               => array('Visit https://example.com/docs/.', 'https://example.com/docs/', '</a>.'),
    'comma and exclamation kept'   => array('Docs: https://example.com/docs/, pricing: https://example.com/pricing/!', 'https://example.com/pricing/', '</a>!'),
    'address with own brackets'    => array('Read https://en.wikipedia.org/wiki/Chatbot_(software) now', 'https://en.wikipedia.org/wiki/Chatbot_(software)', '</a> now'),
    'own brackets inside brackets' => array('(see https://en.wikipedia.org/wiki/Chatbot_(software))', 'https://en.wikipedia.org/wiki/Chatbot_(software)', '</a>)'),
    'link with "title"'            => array('See [Pricing](https://example.com/pricing/ "Our plans") today.', 'https://example.com/pricing/', '>Pricing</a> today.'),
    "link with 'title'"            => array("See [Pricing](https://example.com/pricing/ 'Our plans') today.", 'https://example.com/pricing/', '>Pricing</a> today.'),
    'plain Markdown link'          => array('See [Pricing](https://example.com/pricing/) today.', 'https://example.com/pricing/', '>Pricing</a> today.'),
    'address as link text'         => array('See [https://example.com/pricing/](https://example.com/pricing/).', 'https://example.com/pricing/', '</a>.'),
    'Markdown link, own brackets'  => array('[Chatbot](https://en.wikipedia.org/wiki/Chatbot_(software)) is a page.', 'https://en.wikipedia.org/wiki/Chatbot_(software)', '>Chatbot</a> is a page.'),
    'bold Markdown link'           => array('**[Pricing](https://example.com/pricing/)**', 'https://example.com/pricing/', '</a></strong>'),
    'Markdown link in brackets'    => array('Plans ([Pricing](https://example.com/pricing/)) here', 'https://example.com/pricing/', '>Pricing</a>) here'),
    'www address'                  => array('Go to www.example.com.', 'http://www.example.com', '>www.example.com</a>.'),
    'query string'                 => array('Try https://example.com/?a=1&b=2.', 'https://example.com/?a=1&b=2', '</a>.'),
    'punctuation in destination'   => array('[Search](https://example.com/?q=what!)', 'https://example.com/?q=what!', '>Search</a>'),
    'titled destination'           => array('[Who](https://example.com/Who! "Our plans").', 'https://example.com/Who!', '>Who</a>.'),
    'quoted prose after label'     => array('[Docs] https://example.com/docs/ "Keep this sentence." Next.', 'https://example.com/docs/', '>Docs</a> "Keep this sentence." Next.'),
    'loose link in brackets'       => array('([Docs] https://example.com/docs/). Next.', 'https://example.com/docs/', '>Docs</a>). Next.'),
    'complete link inside prose'   => array('(see [https://example.com/docs/](https://example.com/docs/))', 'https://example.com/docs/', '>https://example.com/docs/</a>)'),
    'this site'                    => array('Start at ' . $site . 'docs/.', $site . 'docs/', '</a>.'),
);

$pass = 0;
$fail = 0;
foreach ($cases as $name => $case) {
    $html  = wpiko_chatbot_process_message($case[0]);
    $hrefs = preg_match_all('/href="([^"]+)"/', $html, $found) ? array_map('wp_specialchars_decode', $found[1]) : array();
    $ok    = in_array($case[1], $hrefs, true)
        && false !== strpos(wp_specialchars_decode($html, ENT_QUOTES), $case[2])
        && false === strpos($html, 'Our plans');
    if ($ok) {
        $pass++;
    } else {
        $fail++;
        echo "FAIL: $name\n  reply: {$case[0]}\n  html:  $html\n";
    }
}

echo ($fail ? 'FAIL' : 'PASS') . ": $pass passed, $fail failed (links in replies).\n";
