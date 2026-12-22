<?php
/**
 * Replies to a comment that is not shown still are, under a placeholder.
 *
 * A comment held for moderation, marked spam or trashed took every approved
 * reply under it out of the page with it. On one real blog a single
 * comment still waiting for approval hid eight approved comments, a whole
 * conversation. Now the comment that is not shown stands in as a
 * placeholder - its ID and nothing else, never its author or its words -
 * and the replies hang under it. A comment not shown with no approved
 * replies stays out, as before.
 *
 *     php tests/HiddenParentTest.php
 */

namespace {

define('ABSPATH', __DIR__);

$GLOBALS['filters'] = [];
$GLOBALS['rows'] = [];
$GLOBALS['queries'] = [];
$GLOBALS['options'] = ['thread_comments' => 1, 'thread_comments_depth' => 5];

function apply_filters($tag, $value)
{
    return array_key_exists($tag, $GLOBALS['filters']) ? $GLOBALS['filters'][$tag] : $value;
}

function __($text, $domain = '')
{
    return $text;
}

function get_option($name, $default = false)
{
    $formats = ['date_format' => 'F j, Y', 'time_format' => 'g:i a'];

    return $GLOBALS['options'][$name] ?? $formats[$name] ?? $default;
}

function get_avatar_url($comment, $args = [])
{
    return 'https://example.test/avatar-' . $comment->comment_ID . '.png';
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

function get_comment($id)
{
    return $GLOBALS['rows'][(int)$id] ?? null;
}

/**
 * Enough of WP_Comment_Query over an in-memory table: status (a name or a
 * list), parent, parent__in, comment__not_in, fields, count, number and
 * offset, newest first, and 'threaded', which fills in every descendant
 * the same status allows, as core's fill_descendants() does.
 */
function stub_status_match($comment, $status)
{
    $map = ['approve' => '1', 'hold' => '0'];
    $wanted = array_map(function ($s) use ($map) {
        return $map[$s] ?? $s;
    }, (array)$status);

    return in_array((string)$comment->comment_approved, $wanted, true);
}

function get_comments($args = [])
{
    $GLOBALS['queries'][] = $args;

    $rows = array_filter($GLOBALS['rows'], function ($c) use ($args) {
        if (isset($args['status']) && !stub_status_match($c, $args['status'])) {
            return false;
        }
        if (isset($args['parent']) && $args['parent'] !== '' && (int)$c->comment_parent !== (int)$args['parent']) {
            return false;
        }
        if (!empty($args['parent__in']) && !in_array((int)$c->comment_parent, array_map('intval', $args['parent__in']), true)) {
            return false;
        }
        if (!empty($args['comment__not_in']) && in_array((int)$c->comment_ID, array_map('intval', $args['comment__not_in']), true)) {
            return false;
        }

        return true;
    });

    if (!empty($args['count'])) {
        return count($rows);
    }

    usort($rows, function ($a, $b) {
        return strcmp($b->comment_date_gmt, $a->comment_date_gmt) ?: $b->comment_ID - $a->comment_ID;
    });
    $rows = array_slice($rows, $args['offset'] ?? 0, !empty($args['number']) ? $args['number'] : null);

    if (($args['hierarchical'] ?? '') === 'threaded') {
        foreach ($rows as $row) {
            stub_fill($row, $args['status'] ?? 'approve');
        }
    }

    if (($args['fields'] ?? '') === 'ids') {
        return array_map(function ($c) {
            return $c->comment_ID;
        }, $rows);
    }

    return array_values($rows);
}

function stub_fill($comment, $status)
{
    $children = array_filter($GLOBALS['rows'], function ($c) use ($comment, $status) {
        return (int)$c->comment_parent === (int)$comment->comment_ID && stub_status_match($c, $status);
    });
    foreach ($children as $child) {
        stub_fill($child, $status);
    }
    $comment->populate(array_values($children));
}

class WP_Comment
{
    public $comment_ID;
    public $comment_post_ID = 1;
    public $comment_parent = 0;
    public $comment_approved = '1';
    public $comment_author;
    public $comment_content;
    public $comment_date_gmt;
    public $comment_date;
    public $user_id = 0;

    private $children = null;

    public function __construct($id, $parent, $approved, $date)
    {
        $this->comment_ID = $id;
        $this->comment_parent = $parent;
        $this->comment_approved = $approved;
        $this->comment_author = 'Author ' . $id;
        $this->comment_content = 'Words of ' . $id;
        $this->comment_date_gmt = $date;
        $this->comment_date = $date;
    }

    public function populate(array $children)
    {
        $this->children = $children;
    }

    // As core: once the threaded query filled them in, the status asked
    // for here is not applied again.
    public function get_children($args = [])
    {
        if ($this->children !== null) {
            return $this->children;
        }

        return array_values(array_filter($GLOBALS['rows'], function ($c) use ($args) {
            return (int)$c->comment_parent === (int)$this->comment_ID && stub_status_match($c, $args['status'] ?? 'all');
        }));
    }
}

require_once __DIR__ . '/../app/Helpers/Arr.php';
require_once __DIR__ . '/../app/Services/Helper.php';
require_once __DIR__ . '/../app/Services/CommentsRepository.php';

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

/**
 * The table: [id, parent, status ('1', '0', 'spam', 'trash'), day].
 */
function table(array $rows)
{
    $GLOBALS['rows'] = [];
    foreach ($rows as $row) {
        [$id, $parent, $status, $day] = $row;
        $GLOBALS['rows'][$id] = new WP_Comment($id, $parent, $status, sprintf('2020-01-%02d 10:00:00', $day));
    }
}

function find(array $nodes, $id)
{
    foreach ($nodes as $node) {
        if ($node['ID'] === $id) {
            return $node;
        }
        $found = find($node['children'], $id);
        if ($found) {
            return $found;
        }
    }

    return null;
}

/**
 * The IDs of the replies under comment $id, or null when it is not there.
 */
function kids(array $nodes, $id)
{
    $node = find($nodes, $id);

    return $node ? ids($node['children']) : null;
}

function ids(array $nodes)
{
    return array_map(function ($node) {
        return $node['ID'];
    }, $nodes);
}

echo "\nA conversation under a comment still waiting for approval\n";

// 2 is held; 3 answers it and 4 answers 3. 6 is held with no replies.
table([
    [1, 0, '1', 1],
    [2, 0, '0', 2],
    [3, 2, '1', 3],
    [4, 3, '1', 4],
    [5, 0, '1', 5],
    [6, 0, '0', 6],
]);
$load = CommentsRepository::getPayload(1);
$placeholder = find($load['comments'], 2);

check('the held comment stands in as a placeholder', $placeholder !== null && !empty($placeholder['hidden']));
check('in its place by date, between the comments either side', ids($load['comments']) === [5, 2, 1]);
check('with the conversation under it', $placeholder && ids($placeholder['children']) === [3] && ids($placeholder['children'][0]['children']) === [4]);
check('a held comment with no approved replies stays out', find($load['comments'], 6) === null);
check('the count is approved comments only', $load['count'] === 4);
check('and there is no Load more for the one left out', $load['has_more'] === false);

echo "\nThe placeholder says nothing about the comment\n";

$json = json_encode($placeholder);
check('not who wrote it', strpos($json, 'Author 2') === false);
check('not what it says', strpos($json, 'Words of 2') === false);
check('not their avatar', strpos($json, 'avatar-2') === false);
check('not when', $placeholder && $placeholder['date'] === '' && $placeholder['human_date'] === '' && $placeholder['full_date'] === '');
check('and it is not "awaiting moderation" either', $placeholder && $placeholder['unapproved'] === false);

echo "\nThe same anywhere in a thread\n";

// 11 is a held reply to 10; 12 answers 11. 13 is held with nothing under it.
// 21 is spam and 23 trash, each with an approved reply. 30 is held at the
// top with a held reply 31, which has an approved reply 32.
table([
    [10, 0, '1', 1],
    [11, 10, '0', 2],
    [12, 11, '1', 3],
    [13, 10, '0', 4],
    [20, 0, '1', 5],
    [21, 20, 'spam', 6],
    [22, 21, '1', 7],
    [23, 20, 'trash', 8],
    [24, 23, '1', 9],
    [30, 0, '0', 10],
    [31, 30, '0', 11],
    [32, 31, '1', 12],
]);
$thread = CommentsRepository::getPayload(1);

check('a held reply with replies is a placeholder under its comment', !empty(find($thread['comments'], 11)['hidden'] ?? null) && kids($thread['comments'], 10) === [11]);
check('and its reply is under it', kids($thread['comments'], 11) === [12]);
check('a held reply with nothing under it stays out', find($thread['comments'], 13) === null);
check('spam with an approved reply is a placeholder', !empty(find($thread['comments'], 21)['hidden'] ?? null) && kids($thread['comments'], 21) === [22]);
check('so is trash', !empty(find($thread['comments'], 23)['hidden'] ?? null) && kids($thread['comments'], 23) === [24]);
check('two held in a row both stand in, so the reply under them is reached', !empty(find($thread['comments'], 30)['hidden'] ?? null) && !empty(find($thread['comments'], 31)['hidden'] ?? null) && kids($thread['comments'], 31) === [32]);
check('approved comments are never placeholders', (find($thread['comments'], 12)['author'] ?? null) === 'Author 12' && empty(find($thread['comments'], 12)['hidden']));

echo "\nWith threading off, a reply does not name a comment that is not shown\n";

$GLOBALS['options']['thread_comments'] = 0;
table([
    [40, 0, '0', 1],
    [41, 40, '1', 2],
]);
$flat = CommentsRepository::getPayload(1);
check('the reply follows the placeholder', ids($flat['comments']) === [40, 41]);
check('and names nobody', array_key_exists(1, $flat['comments']) && $flat['comments'][1]['reply_to'] === null);
$GLOBALS['options']['thread_comments'] = 1;

echo "\nNothing changes for a post with nothing held\n";

table([
    [50, 0, '1', 1],
    [51, 50, '1', 2],
]);
$GLOBALS['queries'] = [];
$plain = CommentsRepository::getPayload(1);
$listQuery = array_values(array_filter($GLOBALS['queries'], function ($args) {
    return ($args['hierarchical'] ?? '') === 'threaded';
}))[0] ?? [];
check('the conversation is there as before', ids($plain['comments']) === [50] && kids($plain['comments'], 50) === [51]);
check('and only approved comments are asked for', ($listQuery['status'] ?? null) === 'approve');

echo "\nA new comment's own response is never a placeholder\n";

table([[60, 0, '0', 1]]);
$own = CommentsRepository::formatComment($GLOBALS['rows'][60]);
check('the visitor\'s own held comment comes back whole, marked awaiting moderation', empty($own['hidden']) && $own['author'] === 'Author 60' && $own['unapproved'] === true);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);

}
