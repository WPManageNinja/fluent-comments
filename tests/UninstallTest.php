<?php
/**
 * Deleting the plugin takes its options with it.
 *
 * uninstall.php lists them by name, so one added later is easy to forget:
 * the Disqus import's two were, and one of them holds readers' names. This
 * reads every option name the plugin's classes declare and checks each is
 * deleted.
 *
 *     php tests/UninstallTest.php
 */

define('WP_UNINSTALL_PLUGIN', 'fluent-comments/fluent-comments.php');

$GLOBALS['deleted'] = [];

function delete_option($name)
{
    $GLOBALS['deleted'][] = $name;

    return true;
}

function is_multisite()
{
    return false;
}

$GLOBALS['wpdb'] = new class {
    public $options = 'wp_options';
    public $usermeta = 'wp_usermeta';
    public $commentmeta = 'wp_commentmeta';

    public function query($sql)
    {
        return 0;
    }
};

$passed = 0;
$failed = 0;

function check($label, $condition)
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "  ok   $label\n";
        return;
    }

    $failed++;
    echo "  FAIL $label\n";
}

$declared = ['_fluent_comments_settings'];

foreach (glob(__DIR__ . '/../app/Services/*.php') as $file) {
    preg_match_all("/const (?:\w+_)?OPTION\s*=\s*'([^']+)'/", file_get_contents($file), $found);
    $declared = array_merge($declared, $found[1]);
}

require __DIR__ . '/../uninstall.php';

echo "\nEvery option the plugin stores goes when it is deleted\n";

check('the options are found in the classes', count($declared) >= 5);

foreach ($declared as $option) {
    check($option, in_array($option, $GLOBALS['deleted'], true));
}

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
