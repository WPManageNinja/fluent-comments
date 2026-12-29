<?php
/**
 * WordPress's own HTML parser, for the tests that need to know what a
 * browser would read. Not a copy: loaded from the WordPress this plugin is
 * installed in, or from WP_CORE_DIR.
 */

$core = getenv('WP_CORE_DIR') ?: dirname(__DIR__, 5);
$includes = rtrim($core, '/') . '/wp-includes/';

if (!is_file($includes . 'html-api/class-wp-html-tag-processor.php')) {
    echo "  FAIL no WordPress at $core - set WP_CORE_DIR to one\n";
    exit(1);
}

if (!function_exists('__')) {
    function __($text)
    {
        return $text;
    }
}

function esc_attr($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8', false);
}

function esc_url($url)
{
    return $url;
}

function wp_kses_uri_attributes()
{
    return ['href', 'src'];
}

function _wp_can_use_pcre_u()
{
    return true;
}

function _doing_it_wrong($function, $message)
{
    trigger_error("$function: $message", E_USER_WARNING);
}

foreach ([
    'compat-utf8.php',
    'utf8.php',
    'class-wp-token-map.php',
    'html-api/html5-named-character-references.php',
    'html-api/class-wp-html-attribute-token.php',
    'html-api/class-wp-html-span.php',
    'html-api/class-wp-html-text-replacement.php',
    'html-api/class-wp-html-decoder.php',
    'html-api/class-wp-html-tag-processor.php',
] as $file) {
    if (is_file($includes . $file)) {
        require_once $includes . $file;
    }
}
