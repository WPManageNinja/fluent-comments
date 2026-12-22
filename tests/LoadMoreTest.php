<?php
/**
 * Comments load about fifty at a time, replies counted, as on Disqus.
 *
 * A page used to be fifty conversations. On a post where most comments have
 * replies that was everything at once - 142 comments on one real post, and
 * no Load more. Now a load is about fifty
 * comments: whole conversations, newest first, until the next one would be
 * the fifty-first, and that one comes too, so no conversation is split
 * across two loads.
 *
 *     php tests/LoadMoreTest.php
 */

namespace {

define('ABSPATH', __DIR__);

$GLOBALS['filters'] = [];
$GLOBALS['top_level'] = [];
$GLOBALS['options'] = ['thread_comments' => 1, 'thread_comments_depth' => 5, 'comments_per_page' => 7];

function apply_filters($tag, $value)
{
    return array_key_exists($tag, $GLOBALS['filters']) ? $GLOBALS['filters'][$tag] : $value;
}

function __($text, $domain = '')
{
    return $text;
}

function wp_parse_args($args, $defaults = [])
{
    return array_merge($defaults, $args);
}

function get_option($name, $default = false)
{
    $formats = ['date_format' => 'F j, Y', 'time_format' => 'g:i a'];

    return $GLOBALS['options'][$name] ?? $formats[$name] ?? $default;
}

function get_avatar_url($comment, $args = [])
{
    return 'https://example.test/avatar.png';
}

function mysql2date($format, $date)
{
    return date($format, strtotime($date));
}

function human_time_diff($from, $to = null)
{
    return '3 days';
}

function get_post($id)
{
    return null;
}

function comments_open($postId)
{
    return true;
}

/**
 * The top level, newest first, honouring number and offset as WordPress
 * does; a count of everything when asked to count.
 */
function get_comments($args = [])
{
    // Nothing on these posts is held, spam or trashed: the lookup for
    // comments not shown finds none.
    if (is_array($args['status'] ?? null)) {
        return [];
    }

    if (!empty($args['count'])) {
        if (isset($args['parent'])) {
            return count($GLOBALS['top_level']);
        }

        $total = 0;
        foreach ($GLOBALS['top_level'] as $comment) {
            $total += $comment->size();
        }

        return $total;
    }

    // The list is held newest first; oldest first is the same list reversed.
    $list = $GLOBALS['top_level'];
    if (($args['orderby']['comment_date_gmt'] ?? 'DESC') === 'ASC') {
        $list = array_reverse($list);
    }

    return array_slice($list, $args['offset'] ?? 0, $args['number'] ?? null);
}

class WP_Comment
{
    public $comment_ID;
    public $comment_post_ID = 1;
    public $comment_parent = 0;
    public $comment_approved = '1';
    public $comment_author = 'Visitor';
    public $comment_content = 'Hello';
    public $comment_date_gmt = '2026-01-01 00:00:00';
    public $comment_date = '2026-01-01 00:00:00';
    public $user_id = 0;

    private $children = [];

    public function __construct($id, array $children = [])
    {
        $this->comment_ID = $id;
        $this->children = $children;
    }

    public function get_children($args = [])
    {
        return $this->children;
    }

    public function size()
    {
        $total = 1;
        foreach ($this->children as $child) {
            $total += $child->size();
        }

        return $total;
    }
}

require_once __DIR__ . '/../app/Helpers/Arr.php';
require_once __DIR__ . '/../app/Services/Helper.php';
require_once __DIR__ . '/../app/Services/CommentsRepository.php';

use FluentComments\App\Services\CommentsRepository;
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

/**
 * $count conversations, each of $size comments: one plus its replies.
 */
function conversations($count, $size, $firstId = 1)
{
    $list = [];

    for ($i = 0; $i < $count; $i++) {
        $id = $firstId + $i;
        $replies = [];
        for ($r = 1; $r < $size; $r++) {
            $replies[] = new WP_Comment($id * 1000 + $r);
        }
        $list[] = new WP_Comment($id, $replies);
    }

    return $list;
}

function nodes(array $comments)
{
    $total = 0;
    foreach ($comments as $node) {
        $total += 1 + nodes($node['children']);
    }

    return $total;
}

function ids(array $comments)
{
    return array_map(function ($node) {
        return $node['ID'];
    }, $comments);
}

echo "\nA load is fifty comments, replies counted\n";

// 30 conversations of 5 comments: 150 comments in all.
$GLOBALS['top_level'] = conversations(30, 5);
$first = CommentsRepository::getPayload(1);

check('fifty comments come in the first load', nodes($first['comments']) === 50);
check('which is ten conversations, not fifty', count($first['comments']) === 10);
check('and it says there are more', $first['has_more'] === true);
check('the count is still the whole post\'s', $first['count'] === 150);

echo "\nThe next load starts where the last one ended\n";

check('the first load says where the next starts', ($first['next_offset'] ?? null) === 10);
$second = CommentsRepository::getPayload(1, $first['next_offset']);
check('the next load starts at the eleventh conversation', ids($second['comments'])[0] === 11);
check('and is fifty comments again', nodes($second['comments']) === 50);
$third = CommentsRepository::getPayload(1, $second['next_offset']);
check('the last load holds what is left', ids($third['comments']) === range(21, 30));
check('and says there is no more', $third['has_more'] === false);

echo "\nA conversation is never split across two loads\n";

// 16 conversations of 3 make 48; the seventeenth takes it past fifty, and
// comes whole rather than leaving its replies for the next load.
$GLOBALS['top_level'] = conversations(20, 3);
$whole = CommentsRepository::getPayload(1);
check('the conversation that crosses fifty comes whole', count($whole['comments']) === 17 && nodes($whole['comments']) === 51);
check('and the next load starts after it', $whole['next_offset'] === 17);

// One conversation bigger than a whole load is still one load.
$GLOBALS['top_level'] = array_merge(conversations(1, 120), conversations(5, 2, 2));
$long = CommentsRepository::getPayload(1);
check('a conversation of 120 comments comes whole, on its own', count($long['comments']) === 1 && nodes($long['comments']) === 120);
check('with the rest after it', $long['has_more'] === true && $long['next_offset'] === 1);

echo "\nFifty is ours, not WordPress's comments-per-page\n";

// WordPress's setting counts conversations ("top level comments per page"),
// and is 7 here. Fifty comments a load is a different number, so it does
// not read that one; a site can change it with the filter.
check('the default is fifty, whatever WordPress\'s setting says', Helper::getPerPage() === 50);
$GLOBALS['filters']['fluent_comments/comments_per_page'] = 20;
check('and a site can change it', Helper::getPerPage() === 20);
$GLOBALS['filters'] = [];

echo "\nNewest first, or oldest first\n";

// 30 conversations of 5, newest (1) to oldest (30).
$GLOBALS['top_level'] = conversations(30, 5);
check('newest first unless asked otherwise', ids(CommentsRepository::getPayload(1)['comments'])[0] === 1 && CommentsRepository::getPayload(1)['order'] === 'newest');
$oldest = CommentsRepository::getPayload(1, 0, null, 'oldest');
check('oldest first starts with the oldest conversation', ids($oldest['comments']) === range(30, 21));
check('and says so', $oldest['order'] === 'oldest');
$oldestNext = CommentsRepository::getPayload(1, $oldest['next_offset'], null, 'oldest');
check('Load more carries on in the same order', ids($oldestNext['comments']) === range(20, 11));
check('anything else asked for is newest first', CommentsRepository::getPayload(1, 0, null, 'best')['order'] === 'newest');

echo "\nThe owner sets how many, whether in batches at all, and the order\n";

$GLOBALS['top_level'] = conversations(30, 5);
$GLOBALS['options']['_fluent_comments_settings'] = ['comments_per_load' => 20];
check('comments per load is the owner\'s number', Helper::getPerPage() === 20 && nodes(CommentsRepository::getPayload(1)['comments']) === 20);
$GLOBALS['options']['_fluent_comments_settings'] = ['comments_per_load' => 5000];
check('no more than 100', Helper::getPerPage() === 100);
$GLOBALS['options']['_fluent_comments_settings'] = ['comments_per_load' => 2];
check('and no fewer than 10', Helper::getPerPage() === 10);
$GLOBALS['options']['_fluent_comments_settings'] = ['comments_per_load' => 'lots'];
check('anything that is not a number is fifty', Helper::getPerPage() === 50);

// Not in batches: every comment at once, up to the ceiling a response is
// held to; a post past that still gets a Load more.
$GLOBALS['options']['_fluent_comments_settings'] = ['paginate_comments' => 'no', 'comments_per_load' => 20];
$all = CommentsRepository::getPayload(1);
check('not in batches, every comment comes at once', nodes($all['comments']) === 150 && $all['has_more'] === false);
check('up to the ceiling a response is held to', Helper::getPerPage() === CommentsRepository::MAX_PAYLOAD_NODES);

$GLOBALS['options']['_fluent_comments_settings'] = ['default_order' => 'oldest'];
check('the owner can start the list oldest first', ids(CommentsRepository::getPayload(1)['comments'])[0] === 30 && CommentsRepository::getPayload(1)['order'] === 'oldest');
check('and a reader can still ask for newest', ids(CommentsRepository::getPayload(1, 0, null, 'newest')['comments'])[0] === 1);
check('anything else asked for is the owner\'s order', CommentsRepository::getPayload(1, 0, null, 'best')['order'] === 'oldest');
$GLOBALS['options']['_fluent_comments_settings'] = ['default_order' => 'sideways'];
check('an order that is not one is newest', CommentsRepository::getPayload(1)['order'] === 'newest');
unset($GLOBALS['options']['_fluent_comments_settings']);

echo "\nA page that loads its comments later carries only the count\n";

$GLOBALS['top_level'] = conversations(30, 5);
$GLOBALS['options']['_fluent_comments_settings'] = ['default_order' => 'oldest'];
$summary = class_exists('FluentComments\\App\\Services\\CommentsRepository') && method_exists(CommentsRepository::class, 'getSummary')
    ? CommentsRepository::getSummary(1)
    : [];
check('no comments', ($summary['comments'] ?? null) === []);
check('the whole post\'s count, for the title', ($summary['count'] ?? null) === 150);
check('marked to load when the reader gets near', ($summary['deferred'] ?? null) === true);
check('starting where a first load would, in the owner\'s order', ($summary['next_offset'] ?? null) === 0 && ($summary['order'] ?? null) === 'oldest');
unset($GLOBALS['options']['_fluent_comments_settings']);

echo "\nA post with only a few comments\n";

$GLOBALS['top_level'] = conversations(3, 2);
$few = CommentsRepository::getPayload(1);
check('loads them all', nodes($few['comments']) === 6);
check('with no Load more', $few['has_more'] === false);

$GLOBALS['top_level'] = [];
$none = CommentsRepository::getPayload(1);
check('and a post with none loads nothing, with no Load more', $none['comments'] === [] && $none['has_more'] === false);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);

}
