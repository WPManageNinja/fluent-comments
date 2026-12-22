<?php
/**
 * Replies stop indenting at the depth the site allows.
 *
 * The thread depth setting only ever hid the Reply link. Every stored level
 * was still indented, so a thread imported from Disqus - where nothing
 * capped it - came out 13 levels deep, and at level 10 the comment was a
 * column about 70px wide with words broken mid-word.
 *
 * Core's walker handles this by listing anything past max_depth as
 * siblings at the last level, each right after the comment it answers. So
 * does this, and because flattening hides who answered whom, a flattened
 * reply names the comment it is replying to.
 *
 *     php tests/ReplyDepthTest.php
 */

namespace FluentComments\App\Services {
    class Helper
    {
        public static function getPerPage()
        {
            return 20;
        }

        public static function getDefaultOrder()
        {
            return 'newest';
        }

        public static function getMaxDepth()
        {
            return $GLOBALS['max_depth'];
        }
    }
}

namespace {

define('ABSPATH', __DIR__);

$GLOBALS['max_depth'] = 3;
$GLOBALS['top_level'] = [];

function apply_filters($tag, $value)
{
    return $value;
}

function __($text, $domain = '')
{
    return $text;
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

function get_comments($args = [])
{
    $GLOBALS['queries'][] = $args;

    // Nothing on these posts is held, spam or trashed: the lookup for
    // comments not shown finds none.
    if (is_array($args['status'] ?? null)) {
        return [];
    }

    if (!empty($args['count'])) {
        return count($GLOBALS['top_level']);
    }

    return $GLOBALS['top_level'];
}

function comments_open($postId)
{
    return true;
}

function get_option($name, $default = false)
{
    return $default;
}

class WP_Comment
{
    public $comment_ID;
    public $comment_parent = 0;
    public $comment_approved = '1';
    public $comment_author;
    public $comment_content = 'Hello';
    public $comment_date_gmt = '2026-01-01 00:00:00';
    public $comment_date = '2026-01-01 00:00:00';
    public $user_id = 0;

    private $children = [];

    public function __construct($id, array $children = [])
    {
        $this->comment_ID = $id;
        $this->comment_author = 'Author ' . $id;
        $this->children = $children;

        foreach ($children as $child) {
            $child->comment_parent = $id;
        }
    }

    public function get_children($args = [])
    {
        return $this->children;
    }
}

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

function c($id, array $children = [])
{
    return new WP_Comment($id, $children);
}

/** Every node in the tree, depth first, as [ID, depth, reply_to]. */
function walk(array $node, array &$out = [])
{
    $out[] = [$node['ID'], $node['depth'], $node['reply_to'] ?? null];

    foreach ($node['children'] as $child) {
        walk($child, $out);
    }

    return $out;
}

function ids(array $nodes)
{
    return array_map(function ($node) {
        return $node['ID'];
    }, $nodes);
}

echo "\nNothing is indented past the depth the site allows\n";

// 1 -> 2 -> 3 -> 4 -> 5 -> 6, with the site allowing 3 levels.
$chain = CommentsRepository::formatComment(c(1, [c(2, [c(3, [c(4, [c(5, [c(6)])])])])]));
$nodes = walk($chain);

check('every comment in the chain is still there', count($nodes) === 6);
check('none deeper than the setting', max(array_column($nodes, 1)) === 3);
check('the first two levels nest as before', $chain['depth'] === 1 && $chain['children'][0]['depth'] === 2);

$second = $chain['children'][0];
check(
    'everything past level 3 is listed at level 3, in thread order',
    ids($second['children']) === [3, 4, 5, 6]
);
check('and a comment at the last level holds no replies of its own', $second['children'][0]['children'] === []);

echo "\nA flattened reply says who it answers\n";

check('one that sits under its own parent does not need to', $second['children'][0]['reply_to'] === null);
check('one moved up a level names its parent', $second['children'][1]['reply_to'] === 'Author 3');
check('and so does the next one down', $second['children'][3]['reply_to'] === 'Author 5');
check('nested replies inside the limit carry no label', $chain['reply_to'] === null && $second['reply_to'] === null);

echo "\nEach comment's replies follow it, not the end of the list\n";

// 1 -> 2 -> (3 -> 4), (7 -> 8)
$branching = CommentsRepository::formatComment(c(1, [c(2, [c(3, [c(4)]), c(7, [c(8)])])]));
check(
    'a branch keeps its replies together',
    ids($branching['children'][0]['children']) === [3, 4, 7, 8]
);
check('each naming the right parent', $branching['children'][0]['children'][3]['reply_to'] === 'Author 7');

echo "\nThe same holds through a page of comments\n";

$GLOBALS['top_level'] = [c(10, [c(11, [c(12, [c(13)])])])];
$page = CommentsRepository::getPayload(1, 0, 20);
$pageNodes = walk($page['comments'][0]);
check('getPayload() flattens too', max(array_column($pageNodes, 1)) === 3 && count($pageNodes) === 4);

echo "\nWith threading off, replies follow the comment they answer\n";

// Threading off is a depth of 1. The top level keeps its pagination; a
// thread stored while threading was on lists after its first comment.
$GLOBALS['max_depth'] = 1;
$GLOBALS['top_level'] = [c(20, [c(21, [c(22)])]), c(30)];
$flat = CommentsRepository::getPayload(1, 0, 20);
check('nothing is nested', array_sum(array_map(function ($node) {
    return count($node['children']);
}, $flat['comments'])) === 0);
check('the replies come straight after their thread', ids($flat['comments']) === [20, 21, 22, 30]);
check('each at depth 1', array_unique(array_column($flat['comments'], 'depth')) === [1]);
check('and each names who it answers', $flat['comments'][1]['reply_to'] === 'Author 20' && $flat['comments'][2]['reply_to'] === 'Author 21');

echo "\nA deep setting leaves a shallow thread alone\n";

$GLOBALS['max_depth'] = 10;
$shallow = walk(CommentsRepository::formatComment(c(1, [c(2, [c(3)])])));
check('depths are the stored ones', array_column($shallow, 1) === [1, 2, 3]);
check('and nothing is labelled', array_filter(array_column($shallow, 2)) === []);

echo "\nComments are in date order, not database order\n";

// IDs are only in date order for comments typed into this site. Imported
// ones (Disqus, another blog) get IDs in the order the import wrote them,
// and on one real blog three pairs of replies read backwards.
$GLOBALS['max_depth'] = 5;
$late = c(41);
$late->comment_date_gmt = '2020-05-02 10:00:00';
$early = c(42);
$early->comment_date_gmt = '2020-05-01 10:00:00';
$sameTimeA = c(44);
$sameTimeA->comment_date_gmt = '2020-05-03 10:00:00';
$sameTimeB = c(43);
$sameTimeB->comment_date_gmt = '2020-05-03 10:00:00';
$ordered = CommentsRepository::formatComment(c(40, [$late, $early, $sameTimeA, $sameTimeB]));
check('replies read oldest first by date', ids($ordered['children']) === [42, 41, 43, 44]);
check('with the ID breaking a tie', ids($ordered['children'])[2] === 43);

$GLOBALS['top_level'] = [c(50)];
$GLOBALS['queries'] = [];
CommentsRepository::getPayload(1, 0, 20);
// The query that fetches the load: not the two that count, nor the one
// that looks for comments not shown.
$listQuery = array_values(array_filter($GLOBALS['queries'], function ($args) {
    return ($args['hierarchical'] ?? '') === 'threaded';
}))[0] ?? [];
$orderby = $listQuery['orderby'] ?? null;
check(
    'the top level is asked for by date, newest first, then by ID',
    $orderby === ['comment_date_gmt' => 'DESC', 'comment_ID' => 'DESC']
);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);

}
