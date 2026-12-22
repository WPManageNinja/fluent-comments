<?php
/**
 * A comment by the post's author is marked as such.
 *
 * Disqus marks the site owner's replies; FluentComments had no way to,
 * because the payload carried nothing that said who wrote a comment beyond
 * the name typed with it. The rule is core's own for its bypostauthor
 * class: the comment's user account is the post's author. Never the email
 * or the name - a guest can type either.
 *
 *     php tests/AuthorBadgeTest.php
 */

namespace FluentComments\App\Services {
    class Helper
    {
        public static function getPerPage()
        {
            return 20;
        }

        public static function getMaxDepth()
        {
            return 5;
        }
    }
}

namespace {

define('ABSPATH', __DIR__);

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

function get_option($name, $default = false)
{
    return ['date_format' => 'F j, Y', 'time_format' => 'g:i a'][$name] ?? $default;
}

function human_time_diff($from, $to = null)
{
    return '3 days';
}

function get_post($id)
{
    return $GLOBALS['posts'][$id] ?? null;
}

class WP_Comment
{
    public $comment_ID;
    public $comment_post_ID = 1;
    public $comment_parent = 0;
    public $comment_approved = '1';
    public $comment_author = 'Visitor';
    public $comment_author_email = 'visitor@example.test';
    public $comment_content = 'Hello';
    public $comment_date_gmt = '2026-01-01 00:00:00';
    public $comment_date = '2026-01-01 00:00:00';
    public $user_id = 0;

    public function __construct($id, array $props = [])
    {
        $this->comment_ID = $id;

        foreach ($props as $key => $value) {
            $this->$key = $value;
        }
    }

    public function get_children($args = [])
    {
        return [];
    }
}

$GLOBALS['posts'] = [
    1 => (object)['ID' => 1, 'post_author' => 7],
];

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

function format(array $props)
{
    return CommentsRepository::formatComment(new WP_Comment(1, $props));
}

echo "\nThe post's author is marked by account\n";

check('a comment from the author\'s account is', format(['user_id' => 7])['by_post_author'] === true);
check('one from another member is not', format(['user_id' => 8])['by_post_author'] === false);
check('nor is a guest', format(['user_id' => 0])['by_post_author'] === false);

echo "\nAnd only by account\n";

check(
    'a guest typing the author\'s name and email is not',
    format(['user_id' => 0, 'comment_author' => 'The Author', 'comment_author_email' => 'author@example.test'])['by_post_author'] === false
);
check('a comment on a post that is gone is not', format(['user_id' => 7, 'comment_post_ID' => 99])['by_post_author'] === false);

echo "\nWhen it was written, in full, for the time's hover\n";

// The header says "3 days ago"; the link on it says when exactly. In the
// site's own date and time formats and its own time zone - the same for
// every visitor, so a cached page is still right.
$dated = format(['comment_date' => '2026-03-14 15:09:00', 'comment_date_gmt' => '2026-03-14 09:09:00']);
check('the full date and time are there', ($dated['full_date'] ?? null) === 'March 14, 2026 at 3:09 pm');

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);

}
