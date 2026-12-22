<?php
/**
 * The number a theme prints beside a post ("153 Comments") is the one the
 * comment section shows. WordPress's count takes in pingbacks, which the
 * section does not show, so on the same page the two disagreed.
 *
 *     php tests/CommentCountTest.php
 */

$GLOBALS['settings'] = ['post_types' => ['post']];
$GLOBALS['handling'] = true;
$GLOBALS['is_admin'] = false;
$GLOBALS['doing_ajax'] = false;
$GLOBALS['queries'] = 0;

function get_option($name, $default = false)
{
    return $name === '_fluent_comments_settings' ? $GLOBALS['settings'] : $default;
}

function wp_parse_args($args, $defaults)
{
    return array_merge($defaults, $args);
}

function apply_filters($tag, $value)
{
    return $tag === 'fluent_comments/is_handling_comments' ? $GLOBALS['handling'] : $value;
}

function is_admin()
{
    return $GLOBALS['is_admin'];
}

function comments_open($post = null)
{
    return true;
}

function wp_doing_ajax()
{
    return $GLOBALS['doing_ajax'];
}

class WP_Post
{
    public $ID;
    public $post_type;

    public function __construct($id, $postType)
    {
        $this->ID = $id;
        $this->post_type = $postType;
    }
}

$GLOBALS['posts'] = [
    1 => new WP_Post(1, 'post'),
    2 => new WP_Post(2, 'page'),
];

function get_post($post = null)
{
    if (is_object($post)) {
        return $post;
    }

    return $GLOBALS['posts'][$post] ?? null;
}

// Post 1: 151 approved comments, 2 approved pingbacks, 3 held for review.
// Post 2: the same, on a post type FluentComments does not handle.
$GLOBALS['comments'] = [];

foreach ([1, 2] as $postId) {
    for ($i = 0; $i < 151; $i++) {
        $GLOBALS['comments'][] = ['post' => $postId, 'type' => 'comment', 'approved' => '1'];
    }

    $GLOBALS['comments'][] = ['post' => $postId, 'type' => 'pingback', 'approved' => '1'];
    $GLOBALS['comments'][] = ['post' => $postId, 'type' => 'trackback', 'approved' => '1'];

    for ($i = 0; $i < 3; $i++) {
        $GLOBALS['comments'][] = ['post' => $postId, 'type' => 'comment', 'approved' => '0'];
    }
}

/** The count form of get_comments(), which is all this needs. */
function get_comments($args)
{
    $GLOBALS['queries']++;

    return count(array_filter($GLOBALS['comments'], function ($comment) use ($args) {
        return $comment['post'] === (int)$args['post_id']
            && $comment['type'] === $args['type']
            && ($args['status'] !== 'approve' || $comment['approved'] === '1');
    }));
}

/** WordPress's own count: approved, of every type. */
function wordpressCount($postId)
{
    return (string)count(array_filter($GLOBALS['comments'], function ($comment) use ($postId) {
        return $comment['post'] === $postId && $comment['approved'] === '1';
    }));
}

require_once __DIR__ . '/../app/Helpers/Arr.php';
require_once __DIR__ . '/../app/Services/Helper.php';
require_once __DIR__ . '/stubs/services.php';
require_once __DIR__ . '/../app/Services/CommentFormatting.php';
require_once __DIR__ . '/../app/Services/CommentsRepository.php';
require_once __DIR__ . '/../app/Hooks/Handlers/CommentsHandler.php';

use FluentComments\App\Hooks\Handlers\CommentsHandler;
use FluentComments\App\Services\CommentsRepository;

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

/** What a theme gets from get_comments_number(). */
function themeCount($postId)
{
    $handler = new CommentsHandler();

    return method_exists($handler, 'countShownComments')
        ? $handler->countShownComments(wordpressCount($postId), $postId)
        : wordpressCount($postId);
}

echo "\nThe theme's count is the section's\n";

check('WordPress counts the pingbacks: 153', wordpressCount(1) === '153');
check('the section shows 151', CommentsRepository::getSummary(1)['count'] === 151);
check('so the theme is given 151 too', (int)themeCount(1) === 151);

echo "\nOnly where FluentComments draws the section\n";

check('a post type it does not handle keeps WordPress\'s count', (int)themeCount(2) === 153);

$GLOBALS['handling'] = false;
check('so does a post the owner took back with fluent_comments/is_handling_comments', (int)themeCount(1) === 153);
$GLOBALS['handling'] = true;

$GLOBALS['is_admin'] = true;
check('wp-admin keeps WordPress\'s: its bubble opens a list with the pingbacks in it', (int)themeCount(1) === 153);

$GLOBALS['doing_ajax'] = true;
check('but a theme loading posts over admin-ajax gets the section\'s', (int)themeCount(1) === 151);
$GLOBALS['is_admin'] = false;
$GLOBALS['doing_ajax'] = false;

echo "\nNo query when there is nothing to count\n";

$GLOBALS['comments'] = [];
$GLOBALS['queries'] = 0;
check('a post with no comments stays 0', (int)themeCount(1) === 0);
check('without asking the database', $GLOBALS['queries'] === 0);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
