<?php
/**
 * The PHP half of tests/render-parity.mjs: reads the cases as JSON on stdin,
 * renders each through Frontend::renderCommentList() and prints the results
 * as JSON, along with the strings the Svelte half needs for its i18n.
 *
 * Not meant to be run by hand; the .mjs file defines the cases.
 */

namespace {

define('ABSPATH', __DIR__);

function _n($single, $plural, $number, $domain = '')
{
    return (int)$number === 1 ? $single : $plural;
}

function __($text, $domain = '')
{
    return $text;
}

function esc_html($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
}

function esc_attr($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
}

function esc_url($url)
{
    $url = trim((string)$url);

    if ($url === '' || !preg_match('#^(https?://|/)#i', $url)) {
        return '';
    }

    return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
}

// The body is already through comment_text by the time either renderer sees
// it, and the fixtures carry nothing kses would remove. What is compared is
// the markup around it.
function wp_kses_post($text)
{
    return (string)$text;
}

function apply_filters($tag, $value)
{
    return $value;
}

function number_format_i18n($number)
{
    return number_format((float)$number);
}

require_once __DIR__ . '/../../app/Services/Frontend.php';

$cases = json_decode(file_get_contents('php://stdin'), true);
$out = ['strings' => \FluentComments\App\Services\Frontend::getStrings(), 'cases' => []];

foreach ($cases as $case) {
    if (($case['kind'] ?? 'list') === 'section') {
        $out['cases'][$case['name']] = \FluentComments\App\Services\Frontend::renderSection(
            $case['postId'],
            $case['bootstrap'],
            $case['view']
        );
        continue;
    }

    $out['cases'][$case['name']] = \FluentComments\App\Services\Frontend::renderCommentList(
        $case['comments'],
        $case['maxDepth'],
        $case['commentsOpen'],
        $case['showAvatars']
    );
}

echo json_encode($out);

}
