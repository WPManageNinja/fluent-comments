<?php
/**
 * The first page of comments, rendered as HTML for the document.
 *
 * The payload was always in the page, but inside a
 * <script type="application/json"> block - data, not content. Anything that
 * does not run JavaScript, which includes the crawlers behind AI answers and
 * link previews, saw a post whose comments section read "Loading...". So
 * renderApp() writes the page twice: the JSON the app hydrates from, and the
 * same comments as real markup beside it.
 *
 * Two things are worth pinning. The comment body is the only field allowed
 * markup and everything else is attacker supplied, so the escaping has to
 * hold. And the markup has to match CommentBlock.svelte, because app.js
 * throws this away and mounts over it - if the two disagree, the page moves
 * under the reader the moment the script runs.
 *
 *     php tests/ServerRenderTest.php
 */

namespace FluentComments\App\Services {
    class CommentsRepository
    {
        public static $payload = [];

        /** How many times a load of comments was built. */
        public static $loads = 0;

        public static function getPayload($postId, $page = 1)
        {
            self::$loads++;

            return self::$payload;
        }

        // What getSummary() is: the count and the settings, no comments.
        public static function getSummary($postId)
        {
            return array_merge(self::$payload, ['comments' => [], 'has_more' => false, 'deferred' => true]);
        }
    }

    class Helper
    {
        public static function getMaxDepth()
        {
            return 5;
        }

        public static function getPerPage()
        {
            return 20;
        }

        public static function getSetting($key, $default = null)
        {
            return isset($GLOBALS['test_settings'][$key]) ? $GLOBALS['test_settings'][$key] : $default;
        }
    }

    class SpamGuard
    {
        public static function getMinAge()
        {
            return 2;
        }

        public static function getMaxAge()
        {
            return 3600;
        }

        public static function getHoneypotField()
        {
            return 'flc_hp';
        }
    }
}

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

/** Close enough: strips what core's kses would strip here. */
function wp_kses_post($text)
{
    $text = preg_replace('#<script[^>]*>.*?</script>#is', '', (string)$text);

    return preg_replace('#\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|\S+)#i', '', $text);
}

function apply_filters($tag, $value, ...$args)
{
    return isset($GLOBALS['test_filters'][$tag]) ? $GLOBALS['test_filters'][$tag]($value, ...$args) : $value;
}

function wp_parse_args($args, $defaults = [])
{
    return array_merge($defaults, (array)$args);
}

function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['test_options']) ? $GLOBALS['test_options'][$name] : $default;
}

// Enough of the enqueue surface for renderApp() to run. What it enqueues is
// not what this file is about; that it renders without one is.
function wp_enqueue_style($handle, $src = '', $deps = [], $ver = false)
{
}

function wp_enqueue_script($handle, $src = '', $deps = [], $ver = false, $footer = false)
{
}

function wp_localize_script($handle, $name, $data)
{
}

function wp_json_encode($data, $flags = 0)
{
    return json_encode($data, $flags);
}

function is_user_logged_in()
{
    return !empty($GLOBALS['test_logged_in']);
}

function get_permalink($postId = 0)
{
    return 'https://example.test/hello-world/';
}

function wp_login_url($redirect = '')
{
    return 'https://example.test/wp-login.php';
}

function admin_url($path = '')
{
    return 'https://example.test/wp-admin/' . $path;
}

function esc_url_raw($url)
{
    return $url;
}

function get_avatar_url($id, $args = [])
{
    return 'https://example.test/default-avatar.png';
}

function number_format_i18n($number)
{
    return (string)$number;
}

function get_template()
{
    return isset($GLOBALS['test_template']) ? $GLOBALS['test_template'] : 'some-theme';
}

function sanitize_html_class($class)
{
    return preg_replace('/[^A-Za-z0-9_-]/', '', (string)$class);
}

define('FLUENT_COMMENTS_PLUGIN_URL', 'https://example.test/wp-content/plugins/fluent-comments/');
define('FLUENT_COMMENTS_VERSION', '2.1.0');

$GLOBALS['test_options'] = [];
$GLOBALS['test_logged_in'] = false;

require_once __DIR__ . '/../app/Services/Frontend.php';

use FluentComments\App\Services\Frontend;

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

function comment($id, array $overrides = [])
{
    return array_merge([
        'ID'         => $id,
        'parent_id'  => 0,
        'depth'      => 1,
        'avatar'     => 'https://example.test/avatar.png',
        'human_date' => '3 days ago',
        'author'     => 'Ada Lovelace',
        'content'    => '<p>A perfectly ordinary comment.</p>',
        'date'       => '2026-01-01 00:00:00',
        'full_date'  => 'January 1, 2026 at 12:00 am',
        'unapproved' => false,
        'children'   => [],
    ], $overrides);
}

function render($comments, $maxDepth = 5, $open = true, $avatars = true)
{
    return Frontend::renderCommentList($comments, $maxDepth, $open, $avatars);
}

echo "\nThe comments are in the HTML, which is the whole point\n";

$html = render([comment(1), comment(2, ['author' => 'Grace Hopper'])]);

check('the body text is present as content, not as data', strpos($html, 'A perfectly ordinary comment.') !== false);
check('both authors are named', strpos($html, 'Ada Lovelace') !== false && strpos($html, 'Grace Hopper') !== false);
// Not the word - the avatar carries a legitimate loading="lazy". What must
// be gone is the spinner the container used to hold instead of comments.
check('and the "Loading" placeholder is gone', strpos($html, 'flc_loading_placeholder') === false);
check('an empty thread renders nothing at all', render([]) === '');

echo "\nThe markup matches CommentBlock.svelte, so the mount does not move the page\n";

check('the list is a ul.flc_comment-list', strpos($html, '<ul class="flc_comment-list">') === 0);
check('each comment is an li.flc_comment', substr_count($html, '<li class="flc_comment" id="comment_') === 2);
check('the id form is comment_N, as the component writes it', strpos($html, 'id="comment_1"') !== false);
check('the body is an article.flc_body', strpos($html, '<article class="flc_body">') !== false);
check('the card and header classes are there', strpos($html, '<div class="crayons-card">') !== false && strpos($html, '<div class="comment__header">') !== false);
check(
    'the content class is the one app.scss actually styles',
    strpos($html, '<div class="flc_comment-content">') !== false
);

echo "\nA link to a comment lands on it\n";

// WordPress links to a comment as #comment-N everywhere: get_comment_link(),
// the View link in wp-admin, the Recent Comments widget, our own reply
// emails. The list only had #comment_N, so every one of them landed at the
// top of the post.
check('the comment carries core\'s id, comment-N', strpos($html, 'id="comment-1"') !== false);
check('on its own box, so a :target style marks the comment and not its replies', strpos($html, '<div class="flc_comment__details" id="comment-1">') !== false);
check('the time links to that id', strpos($html, '<a class="flc_permalink" href="#comment-1"><time datetime="2026-01-01 00:00:00"') !== false);
check('with the full date on hover', strpos($html, 'title="January 1, 2026 at 12:00 am">3 days ago</time></a>') !== false);
check('the name is plain text: the form asks for no website, so it has nowhere useful to go', strpos($html, '<b class="fn">Ada Lovelace</b>') !== false);
check('and comment_N stays, for links already made to it', strpos($html, '<li class="flc_comment" id="comment_1">') !== false);

echo "\nReplies under a comment that is not shown hang from a placeholder\n";

// CommentsRepository sends a held, spam or trashed comment with approved
// replies as its ID and nothing else.
$hiddenHtml = render([comment(2, [
    'hidden'     => true,
    'author'     => '',
    'content'    => '',
    'avatar'     => '',
    'date'       => '',
    'human_date' => '',
    'full_date'  => '',
    'children'   => [comment(3, ['parent_id' => 2, 'depth' => 2])],
])]);
$placeholderHtml = substr($hiddenHtml, 0, strpos($hiddenHtml, '<ul class="flc_comment-list flc_child_comments">') ?: 0);

check('it says the comment is not shown', strpos($placeholderHtml, '<p class="flc_hidden_note">This comment isn&#039;t shown.</p>') !== false);
check('it is marked as a placeholder', strpos($placeholderHtml, '<li class="flc_comment flc_comment_hidden" id="comment_2">') !== false);
check('links to the comment still land on it', strpos($placeholderHtml, 'id="comment-2"') !== false);
check('it has an empty avatar, so the thread line still hangs from it', strpos($placeholderHtml, '<div class="flc_avatar"><div class="flc_comment_author"></div></div>') !== false);
check('no name, no time and no Reply', strpos($placeholderHtml, 'class="fn"') === false && strpos($placeholderHtml, '<time') === false && strpos($placeholderHtml, 'comment_footer') === false);
check('and the reply under it is drawn in full', strpos($hiddenHtml, 'id="comment-3"') !== false && strpos($hiddenHtml, 'A perfectly ordinary comment.') !== false);

echo "\nEverything a visitor typed is escaped\n";

$nasty = render([comment(1, [
    'author'  => '<script>alert(1)</script>Eve" onload="x',
    'content' => '<p>hi</p><script>alert(2)</script><img src=x onerror="alert(3)">',
    'avatar'  => 'javascript:alert(4)',
    'date'    => '" onmouseover="alert(5)',
    'full_date' => '" onfocus="alert(6)',
])]);

check('an author name cannot open a tag', strpos($nasty, '<script>alert(1)') === false);
check('an author name cannot break out of the markup', strpos($nasty, 'onload="x') === false);
check('a script in the body is stripped', strpos($nasty, 'alert(2)') === false);
check('an inline handler in the body is stripped', strpos($nasty, 'onerror') === false);
check('the full date cannot break out of its attribute', strpos($nasty, 'onfocus="alert') === false);
check('a javascript: avatar never becomes a src', strpos($nasty, 'javascript:') === false);
// The word survives as inert text inside the attribute value; what matters
// is that the quote is escaped, so it cannot close the attribute and start
// a new one.
check(
    'a datetime attribute cannot be broken out of',
    strpos($nasty, '<time datetime="&quot; onmouseover=&quot;') !== false
        && strpos($nasty, '" onmouseover="') === false
);
check('but the body keeps the markup it is allowed', strpos($nasty, '<p>hi</p>') !== false);

echo "\nReplies nest, and stop where the setting says\n";

$threaded = render([
    comment(1, ['children' => [
        comment(2, ['depth' => 2, 'children' => [
            comment(3, ['depth' => 3]),
        ]]),
    ]]),
]);

check('children render inside the parent li', substr_count($threaded, '<li class="flc_comment"') === 3);
check('nested lists carry the child class', strpos($threaded, '<ul class="flc_comment-list flc_child_comments">') !== false);
check('the deepest comment is still rendered', strpos($threaded, 'id="comment_3"') !== false);

$atMax = render([comment(1, ['depth' => 5])], 5);
check('a comment at max depth offers no reply link', strpos($atMax, 'reply_text') === false);

$belowMax = render([comment(1, ['depth' => 4])], 5);
check('one above it does', strpos($belowMax, 'reply_text') !== false);

$closed = render([comment(1)], 5, false);
check('and a closed thread offers none at any depth', strpos($closed, 'reply_text') === false);

echo "\nA reply listed above its stored depth says who it answers\n";

$flattened = render([comment(1, ['children' => [
    comment(2, ['depth' => 2, 'parent_id' => 1]),
    comment(3, ['depth' => 2, 'parent_id' => 2, 'reply_to' => 'Grace <b>Hopper</b>']),
]])], 2);
check('it names the comment it answers', strpos($flattened, 'class="flc_reply_to"') !== false);
check('and links to it', strpos($flattened, '<a class="flc_reply_to" href="#comment-2">') !== false);
check('saying so to a screen reader', strpos($flattened, '<span class="flc_sr-only">In reply to</span>') !== false);
check('with the name escaped', strpos($flattened, 'Grace &lt;b&gt;Hopper&lt;/b&gt;') !== false);
check('only on that reply', substr_count($flattened, 'class="flc_reply_to"') === 1);

echo "\nThe post's author is marked\n";

$byAuthor = render([comment(1, ['by_post_author' => true]), comment(2)]);
check('with a badge after the name', strpos($byAuthor, '<span class="flc_badge">Author</span>') !== false);
check('and a class a theme can style', strpos($byAuthor, '<li class="flc_comment flc_by_author" id="comment_1">') !== false);
check('on that comment only', substr_count($byAuthor, 'flc_badge') === 1 && strpos($byAuthor, '<li class="flc_comment" id="comment_2">') !== false);

echo "\nAvatars follow the block setting\n";

check('shown when asked for', strpos(render([comment(1)], 5, true, true), 'flc_avatar') !== false);
check('and omitted when not', strpos(render([comment(1)], 5, true, false), 'flc_avatar') === false);

echo "\nA held comment says so\n";

$held = render([comment(1, ['unapproved' => true])]);
check('the awaiting moderation line is rendered', strpos($held, 'comment-awaiting-moderation') !== false);
check('and an approved one has none', strpos($html, 'comment-awaiting-moderation') === false);

// ---------------------------------------------------------------------------
// One entry point, so this is the one that has to hold. A classic theme, the
// block and the shortcode all render through renderApp() - app/Views/comments.php
// is a two line shim over it - and everything the app opens with is decided
// here: the hydration payload, the server HTML beside it, and the login guess.
// ---------------------------------------------------------------------------

use FluentComments\App\Services\CommentsRepository;

function renderApp(array $options = [], $loggedIn = false, array $attributes = [], array $payload = [])
{
    $GLOBALS['test_options'] = $options;
    $GLOBALS['test_logged_in'] = $loggedIn;

    CommentsRepository::$payload = array_merge([
        'comments'      => [comment(1)],
        'count'         => 1,
        'max_depth'     => 5,
        'comments_open' => true,
        'has_more'      => false,
        'page'          => 1,
    ], $payload);

    return Frontend::renderApp(7, array_merge([
        'showTitle'   => true,
        'showAvatars' => true,
    ], $attributes));
}

echo "\nBy default comments are not in the page: they load when a reader gets near\n";

// Most readers never scroll to the comments. On the repository pattern
// post they were 20 of the page's 50 KB and more than half its elements.
$GLOBALS['test_settings'] = [];
CommentsRepository::$loads = 0;
$lazy = renderApp(['show_avatars' => true], false, [], ['count' => 151]);
check('no comment is in the page', strpos($lazy, 'A perfectly ordinary comment.') === false && strpos($lazy, 'flc_comment-list') === false);
check('none was even built', CommentsRepository::$loads === 0);
check('the title still has the count', strpos($lazy, '<h2 class="flc_comments-title">151 Comments</h2>') !== false);
check('and the comment box is there, ready', strpos($lazy, '<textarea class="flc_content_textarea"') !== false);
check('the app is told to load them when the reader gets near', strpos($lazy, '"deferred":true') !== false);
check('no sort bar or Load more before there is a list', strpos($lazy, 'flc_sort') === false && strpos($lazy, 'flc_load_more') === false);

echo "\nWhile they load, placeholder comments stand where the list will be\n";

$placeholderAt = strpos($lazy, '<div class="flc_placeholder" aria-hidden="true">');
check('three of them for a post with many', substr_count($lazy, 'class="flc_placeholder_item"') === 3);
check('under the form, where the list goes', $placeholderAt !== false && $placeholderAt > strpos($lazy, 'flc_content_textarea'));
check('each shaped like a comment: an avatar and three lines', substr_count($lazy, 'class="flc_placeholder_avatar"') === 3 && substr_count($lazy, 'class="flc_placeholder_line"') === 9);
check('a screen reader hears "Loading comments…" instead', strpos($lazy, '<p class="flc_sr-only">Loading comments…</p>') !== false);
check('one comment, one placeholder', substr_count(renderApp([], false, [], ['count' => 1]), 'class="flc_placeholder_item"') === 1);
check('no comments, no placeholder', strpos(renderApp([], false, [], ['count' => 0]), 'flc_placeholder') === false);
$noAvatarsLoading = renderApp(['show_avatars' => false], false, [], ['count' => 9]);
check('no avatar circle when avatars are off', strpos($noAvatarsLoading, 'flc_placeholder_item') !== false && strpos($noAvatarsLoading, 'flc_placeholder_avatar') === false);

echo "\nWith comments put in the page, each one's words are in it once\n";

// The rest of this file renders the section with the comments in the page:
// the owner's "Put comments in the page for search engines".
$GLOBALS['test_settings'] = ['comments_in_page' => 'yes'];

$app = renderApp(['show_avatars' => true]);

check('the container the app mounts to is there', strpos($app, 'class="fluent_dynamic_comments"') !== false);
check('the bootstrap is a JSON script block', strpos($app, '<script type="application/json" id="flc_bootstrap_7">') !== false);
check('the comment is real HTML, for search engines and anything that never runs the script', strpos($app, '<li class="flc_comment" id="comment_1"') !== false);
check('its words are in the page once, not again in the JSON', substr_count($app, 'A perfectly ordinary comment.') === 1);
check('the JSON tells the app to read them from the page', strpos($app, '"content_in_page":true') !== false);
check('the wrapper matches comments.svelte', strpos($app, '<div class="fluent_comments_wrap comments-area">') !== false);
check('and no placeholder, the comments are there', strpos($app, 'flc_placeholder') === false);

echo "\nThe two renderers agree about avatars, including with the site option off\n";

check('shown when the site and the block both allow it', strpos(renderApp(['show_avatars' => true]), 'flc_avatar') !== false);

// The client ANDs the block attribute with vars.show_avatars, so the server
// has to as well. It did not, and a site with avatars off got them in the
// server HTML and lost them the moment the script mounted.
$noAvatars = renderApp(['show_avatars' => false]);
check('gone from the server HTML when the site option is off', strpos($noAvatars, 'flc_avatar') === false);
check('and the container says so too, so the mount does not move the page', strpos($noAvatars, 'data-show_avatars="0"') !== false);

echo "\nThe login branch is rendered, and only when it applies\n";

$open = renderApp(['show_avatars' => true]);
check('an ordinary site tells the app nothing to hide', strpos($open, '"must_log_in":false') !== false);
check('and carries no login message', strpos($open, '"login_message":""') !== false);

$mustLogIn = renderApp(['show_avatars' => true, 'comment_registration' => true], false);
check('login required and signed out: the app opens on the notice', strpos($mustLogIn, '"must_log_in":true') !== false);
check('with the message it should render', strpos($mustLogIn, 'logged in') !== false);

$member = renderApp(['show_avatars' => true, 'comment_registration' => true], true);
check('login required but signed in: the app opens on the form', strpos($member, '"must_log_in":false') !== false);

echo "\nThe whole section is in the HTML, so mounting moves nothing\n";

// The app draws the form, the closed notice and Load more around the list.
// The HTML had only the list, so the moment the script ran everything below
// the title jumped down by the height of the form - straight under a reader
// who had followed a #comments link.
$open = renderApp(['show_avatars' => true]);
check('the comment form is drawn, in the state the app opens it in', strpos($open, '<textarea class="flc_content_textarea"') !== false);
$formAt = strpos($open, 'flc_content_textarea');
check('above the list, where the app puts it', $formAt !== false && $formAt < strpos($open, '<ul class="flc_comment-list">'));
check('with the honeypot the app renders', strpos($open, 'name="flc_hp"') !== false);
check('but no name, email or submit button: those wait for the session', strpos($open, 'flc_person_form_fields') === false && strpos($open, 'flc_submit') === false);

$closedApp = renderApp(['show_avatars' => true], false, [], ['comments_open' => false]);
check('a closed post says so instead', strpos($closedApp, 'class="flc_comments_closed"') !== false && strpos($closedApp, 'flc_content_textarea') === false);

$more = renderApp(['show_avatars' => true], false, [], ['has_more' => true]);
check('Load more is drawn when there is more', strpos($more, 'class="flc_load_more"') !== false);
check('and not when there is not', strpos($open, 'flc_load_more') === false);

$loginApp = renderApp(['show_avatars' => true, 'comment_registration' => true], false);
check('login required and signed out: the notice, not the form', strpos($loginApp, 'flc_login_message') !== false && strpos($loginApp, 'flc_content_textarea') === false);

echo "\nThe links themes and core make to the section land on it\n";

// A new request, as far as the once-per-page anchors go.
function resetAnchors()
{
    if (property_exists(Frontend::class, 'anchorsUsed')) {
        (new ReflectionProperty(Frontend::class, 'anchorsUsed'))->setValue(null, false);
    }
}

// get_comments_link() is #comments and "Leave a comment" is #respond; both
// lived in the theme's comments.php, which a classic theme hands to us.
// Once per page, so a second block or shortcode cannot duplicate an id.
resetAnchors();
$first = renderApp(['show_avatars' => true]);
$second = renderApp(['show_avatars' => true]);
check('the section is #comments', strpos($first, '<div class="fluent-comments-block" id="comments"') !== false);
check('the form is #respond', strpos($first, 'id="respond"') !== false);
check('and the app is told it carries them', strpos($first, 'data-anchors="1"') !== false);
check('a second section on the page carries neither', strpos($second, 'id="comments"') === false && strpos($second, 'id="respond"') === false);

// The block theme takeover draws the section where WordPress's Comments
// block is, unless the owner's own block or shortcode already drew it.
check('it remembers which post it drew', Frontend::hasRendered(7) === true);
check('and only that one', Frontend::hasRendered(8) === false);

resetAnchors();
$closedFirst = renderApp(['show_avatars' => true], false, [], ['comments_open' => false]);
check('a closed post still has #comments', strpos($closedFirst, 'id="comments"') !== false);

echo "\nIn place of a theme's comments template, no theme is special\n";

// The plugin used to know the width class of three default themes (Twenty
// Twenty-One, Twenty Twenty, Twenty Thirteen). It knows none now: what it
// draws is the same on every theme, and a theme that wants its comments in
// a class of its own names it with fluent_comments/container_class.
$bare = [];
foreach (['twentytwentyone', 'twentytwenty', 'twentythirteen', 'some-theme'] as $template) {
    $GLOBALS['test_template'] = $template;
    $bare[$template] = strpos(renderApp([], false, ['themeContainer' => true]), '<div class="fluent-comments-block"') !== false;
}
check('no theme gets a class of the plugin\'s choosing, the default themes included', $bare === array_fill_keys(array_keys($bare), true));

// A guard: the filter was there before and stays.
$GLOBALS['test_template'] = 'some-theme';
$GLOBALS['test_filters']['fluent_comments/container_class'] = function ($class, $template) {
    return $template === 'some-theme' ? 'my-width wide' : $class;
};
check('a theme names its own class with the filter', strpos(renderApp([], false, ['themeContainer' => true]), '<div class="fluent-comments-block my-width wide"') !== false);
check('which the block and the shortcode, in the post content, do not get', strpos(renderApp(), '<div class="fluent-comments-block"') !== false);
unset($GLOBALS['test_filters']['fluent_comments/container_class']);
$GLOBALS['test_template'] = 'some-theme';

echo "\nThe section is as wide as the theme makes it, unless the owner says otherwise\n";

// Lining the comments up with the post's text is the owner's choice, made on
// the settings screen. Until then the section takes the width the theme
// gives it, full width included.
$GLOBALS['test_settings'] = [];
check('by default it carries nothing that narrows it', strpos(renderApp(), 'flc_fit_text') === false);
$GLOBALS['test_settings'] = ['match_post_width' => 'yes'];
check('with the setting on, it is marked to line up with the post text', strpos(renderApp(), '<div class="fluent-comments-block flc_fit_text"') !== false);
$GLOBALS['test_settings'] = ['match_post_width' => 'no'];
check('and with it switched back off, it is not', strpos(renderApp(), 'flc_fit_text') === false);
$GLOBALS['test_settings'] = [];

echo "\nThe title counts every comment: \"150 Comments\", \"1 Comment\"\n";

// The number is the whole post's, replies included, on the first load and
// every one after; "Latest comments (150)" read as if 150 were the newest.
check('the title is "150 Comments"', strpos(renderApp([], false, [], ['count' => 150]), '<h2 class="flc_comments-title">150 Comments</h2>') !== false);
check('and one is "1 Comment"', strpos(renderApp([], false, [], ['count' => 1]), '<h2 class="flc_comments-title">1 Comment</h2>') !== false);
check('a title the owner set on the block is used for one as well', strpos(renderApp([], false, ['titleWithComments' => 'Replies: {count}'], ['count' => 1]), '<h2 class="flc_comments-title">Replies: 1</h2>') !== false);

echo "\nNewest or oldest first, above the list\n";

$GLOBALS['test_settings'] = ['comments_in_page' => 'yes'];

$sortBar = '<div class="flc_sort" role="group" aria-label="Sort comments">'
    . '<button type="button" class="flc_sort_option" aria-pressed="true">Newest</button>'
    . '<button type="button" class="flc_sort_option" aria-pressed="false">Oldest</button>'
    . '</div><ul class="flc_comment-list">';
check('two conversations can be sorted, newest first to start', strpos(renderApp([], false, [], ['comments' => [comment(1), comment(2)], 'count' => 2]), $sortBar) !== false);
check('one conversation cannot', strpos(renderApp([], false, [], ['comments' => [comment(1)], 'count' => 1]), 'flc_sort') === false);
check('unless there are more to load', strpos(renderApp([], false, [], ['comments' => [comment(1)], 'count' => 9, 'has_more' => true]), $sortBar) !== false);

echo "\nLong comments fold, unless the owner switches it off\n";

// The cap is in the markup's own CSS, so the section has to say whether it
// applies before the script runs; nothing moves when it does.
$GLOBALS['test_settings'] = [];
check('by default the section asks for long comments to fold', strpos(renderApp(), ' data-fold-long') !== false);
$GLOBALS['test_settings'] = ['fold_long_comments' => 'no'];
check('switched off, it does not', strpos(renderApp(), 'data-fold-long') === false);
$GLOBALS['test_settings'] = [];

echo "\nThe comment box is one line until someone starts a comment\n";

// A textarea with no rows is two lines tall in every browser. Closed, the
// box only has to say where to write; it grows when it opens.
check('the box asks for one line', strpos(renderApp(), '<textarea class="flc_content_textarea" name="comment" rows="1"') !== false);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);

}
