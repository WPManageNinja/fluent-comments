<?php
/**
 * On a block theme, WordPress's own Comments block draws our section.
 *
 * A classic theme hands us its comments template; a block theme has none,
 * only a Comments block somewhere in the post's template. So that block is
 * where the section goes, and switching the plugin on is all a block theme
 * needs, as on a classic one. The FluentComments block and the shortcode are
 * for putting it somewhere else.
 *
 *     php tests/BlockThemeTest.php
 */

namespace FluentComments\App\Services {
    /**
     * renderApp() itself is ServerRenderTest's. Here it only matters which
     * post it was asked to draw, and whether one is already on the page.
     */
    class Frontend
    {
        public static $drawn = [];

        public static function renderApp($postId, $attributes = [])
        {
            self::$drawn[] = (int)$postId;

            return '<section data-post="' . (int)$postId . '"></section>';
        }

        public static function hasRendered($postId)
        {
            return in_array((int)$postId, $GLOBALS['already_drawn'], true);
        }
    }
}

namespace {

$GLOBALS['settings'] = ['post_types' => ['post'], 'reject_native_comments' => 'yes'];
$GLOBALS['is_block_theme'] = true;
$GLOBALS['posts'] = [];
$GLOBALS['singular'] = true;
$GLOBALS['queried'] = 1;
$GLOBALS['global_post'] = 1;
$GLOBALS['already_drawn'] = [];
$GLOBALS['filters'] = [];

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
    return array_key_exists($tag, $GLOBALS['filters']) ? $GLOBALS['filters'][$tag] : $value;
}

function wp_is_block_theme()
{
    return $GLOBALS['is_block_theme'];
}

function is_singular()
{
    return $GLOBALS['singular'];
}

function get_queried_object_id()
{
    return $GLOBALS['queried'];
}

function get_the_ID()
{
    return $GLOBALS['global_post'];
}

function get_post($post = null)
{
    if (is_object($post)) {
        return $post;
    }

    if ($post === null) {
        $post = $GLOBALS['global_post'];
    }

    return isset($GLOBALS['posts'][$post]) ? $GLOBALS['posts'][$post] : null;
}

function post_password_required($post = null)
{
    return !empty(get_post($post)->password);
}

function comments_open($post = null)
{
    return get_post($post)->open;
}

function get_comments_number($post = null)
{
    return get_post($post)->count;
}

class WP_Post
{
    public $ID;
    public $post_type;
    public $open = true;
    public $count = 3;
    public $password = '';
    public $post_content = '';

    public function __construct($id, $postType)
    {
        $this->ID = $id;
        $this->post_type = $postType;
    }
}

/** WordPress's own, as wp-includes/shortcodes.php builds it. */
function get_shortcode_regex($tagnames = null)
{
    $tagregexp = implode('|', array_map('preg_quote', (array)$tagnames));

    return '\\[(\\[?)(' . $tagregexp . ')(?![\\w-])([^\\]\\/]*(?:\\/(?!\\])[^\\]\\/]*)*?)'
        . '(?:(\\/)\\]|\\](?:([^\\[]*+(?:\\[(?!\\/\\2\\])[^\\[]*+)*+)\\[\\/\\2\\])?)(\\]?)';
}

/** Only what pre_render_block hands over: the parent, and its context. */
class WP_Block
{
    public $available_context = [];

    public function __construct($context = [])
    {
        $this->available_context = $context;
    }
}

require_once __DIR__ . '/../app/Helpers/Arr.php';
require_once __DIR__ . '/../app/Services/Helper.php';
require_once __DIR__ . '/../app/Services/TemplateScanner.php';
require_once __DIR__ . '/../app/Hooks/Handlers/CommentsHandler.php';

use FluentComments\App\Hooks\Handlers\CommentsHandler;
use FluentComments\App\Services\Frontend;
use FluentComments\App\Services\Helper;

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

function reset_site()
{
    $GLOBALS['settings'] = ['post_types' => ['post'], 'reject_native_comments' => 'yes'];
    $GLOBALS['is_block_theme'] = true;
    $GLOBALS['posts'] = [
        1 => new WP_Post(1, 'post'),
        2 => new WP_Post(2, 'page'),
        3 => new WP_Post(3, 'post'),
    ];
    $GLOBALS['singular'] = true;
    $GLOBALS['queried'] = 1;
    $GLOBALS['global_post'] = 1;
    $GLOBALS['already_drawn'] = [];
    $GLOBALS['filters'] = [];
    Frontend::$drawn = [];
}

/**
 * What core's block renders as, or null when core is left to render it.
 *
 * @param string $name
 * @param array $block Extra parsed block keys.
 * @param WP_Block|null $parent
 * @param mixed $pre What an earlier pre_render_block callback returned.
 * @return string|null
 */
function renders($name, array $block = [], $parent = null, $pre = null)
{
    $handler = new CommentsHandler();
    $parsed = array_merge([
        'blockName'    => $name,
        'attrs'        => [],
        'innerBlocks'  => [],
        'innerHTML'    => '',
        'innerContent' => [],
    ], $block);

    if (!is_callable([$handler, 'replaceCoreCommentsBlock'])) {
        return 'no takeover';
    }

    return $handler->replaceCoreCommentsBlock($pre, $parsed, $parent);
}

$ours = '<section data-post="1"></section>';

echo "\nWordPress's Comments block draws our section on a block theme\n";

reset_site();
check('core/comments, as Twenty Twenty-Three to Twenty-Five place it', renders('core/comments') === $ours);
check('core/post-comments, the older block Twenty Twenty-Two still uses', renders('core/post-comments') === $ours);
check('a comment form block standing on its own', renders('core/post-comments-form') === $ours);
check('for the post its template is showing', Frontend::$drawn === [1, 1, 1]);

reset_site();
check('any other block is left to WordPress', renders('core/paragraph') === null);
check('a section is a block theme setting things up for itself', Helper::isHandlingComments(1) === true);

echo "\nIt keeps the spot the theme gave the block\n";

// Twenty Twenty-Five's pattern: the block's own spacing is in its wrapper.
reset_site();
$wrapped = renders('core/comments', [
    'innerContent' => [
        "\n<div class=\"wp-block-comments wp-block-comments-query-loop\" style=\"margin-top:var(--wp--preset--spacing--70)\">\n\t",
        null,
        "\n\t",
        null,
        "\n</div>\n",
    ],
]);
check(
    'its wrapper, classes and spacing stay around our section',
    $wrapped === '<div class="wp-block-comments wp-block-comments-query-loop" style="margin-top:var(--wp--preset--spacing--70)">' . $ours . '</div>'
);

reset_site();
$section = renders('core/comments', [
    'attrs'        => ['tagName' => 'section'],
    'innerContent' => ["<section class=\"wp-block-comments\">", null, "</section>"],
]);
check('a wrapper set to another tag closes as that tag', $section === '<section class="wp-block-comments">' . $ours . '</section>');

reset_site();
check('a block with no wrapper of its own (the older block) is drawn bare', renders('core/post-comments') === $ours);

echo "\nOnly for the post being viewed, only on our post types\n";

reset_site();
$GLOBALS['is_block_theme'] = false;
check('a classic theme is left to its comments template', renders('core/comments') === null);

reset_site();
$GLOBALS['queried'] = 2;
$GLOBALS['global_post'] = 2;
check('a post type FluentComments does not handle keeps WordPress comments', renders('core/comments') === null);

reset_site();
$GLOBALS['singular'] = false;
check('an archive or blog page is left alone', renders('core/comments') === null);

reset_site();
check(
    'a Comments block inside a loop of other posts is left alone',
    renders('core/comments', [], new WP_Block(['postId' => 3, 'postType' => 'post'])) === null
);
check(
    'inside the template, the post comes from the block context',
    renders('core/comments', [], new WP_Block(['postId' => 1, 'postType' => 'post'])) === $ours
);

reset_site();
$GLOBALS['filters']['fluent_comments/is_handling_comments'] = false;
check('a site that opts out through the filter keeps the block', renders('core/comments') === null);

reset_site();
check('another plugin that already answered is not overruled', renders('core/comments', [], null, '<p>theirs</p>') === '<p>theirs</p>');

echo "\nNothing, where WordPress's block would draw nothing\n";

reset_site();
$GLOBALS['posts'][1]->password = 'secret';
check('a password-protected post', renders('core/comments') === '');

reset_site();
$GLOBALS['posts'][1]->open = false;
$GLOBALS['posts'][1]->count = 0;
check('comments closed and none to show', renders('core/comments') === '');

reset_site();
$GLOBALS['posts'][1]->open = false;
check('closed, with comments to show, still draws them', renders('core/comments') === $ours);

echo "\nOne section per post, whoever drew it first\n";

reset_site();
$GLOBALS['already_drawn'] = [1];
check(
    'the FluentComments block or shortcode already drew it: no second copy, and not WordPress\'s comments either',
    renders('core/comments') === '' && Frontend::$drawn === []
);

// A template can put the Comments block above Post Content. Drawn first,
// it would be a second section: the owner's block or shortcode in the post
// is drawn after it, and theirs is where they asked for it.
reset_site();
$GLOBALS['posts'][1]->post_content = "<!-- wp:paragraph -->\n<p>Text.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:fluent-comments/comments {\"showTitle\":false} /-->";
check(
    'the post puts the FluentComments block in its text: WordPress\'s block gives way to it, even drawn first',
    renders('core/comments') === '' && Frontend::$drawn === []
);

reset_site();
$GLOBALS['posts'][1]->post_content = "<!-- wp:fluent-comments/comments /-->";
check('the block with no settings too', renders('core/comments') === '');

reset_site();
$GLOBALS['posts'][1]->post_content = "<p>Talk to us below.</p>\n[fluent_comments]";
check('and the shortcode', renders('core/comments') === '');

reset_site();
$GLOBALS['posts'][1]->post_content = "<p>[fluent_comments_count] and fluent-comments/comments in words</p>";
check('something that only looks like them does not', renders('core/comments') === $ours);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);

}
