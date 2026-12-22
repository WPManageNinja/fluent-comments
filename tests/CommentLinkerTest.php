<?php
/**
 * Linking past comments to an account (Tools › Link past comments).
 *
 * A site coming off Disqus has the owner's old comments with no account
 * (user_id 0) - just a name and an address - so they never show the Author
 * badge. The owner lists their addresses and links them. The rules that
 * make that safe are all in the SQL, so this runs it: an in-memory SQLite
 * table shaped like wp_comments, its text columns case-insensitive the way
 * WordPress's utf8mb4_unicode_520_ci ones are.
 *
 *     php tests/CommentLinkerTest.php
 */

namespace {

define('ABSPATH', __DIR__);

class WP_Error
{
    public $code;

    public function __construct($code = '', $message = '')
    {
        $this->code = $code;
    }
}

class FakeWpdb
{
    public $comments = 'wp_comments';
    public $commentmeta = 'wp_commentmeta';
    public $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE wp_comments (
            comment_ID INTEGER PRIMARY KEY,
            comment_post_ID INTEGER DEFAULT 1,
            comment_author TEXT COLLATE NOCASE DEFAULT "",
            comment_author_email TEXT COLLATE NOCASE DEFAULT "",
            comment_date TEXT DEFAULT "2015-06-01 10:00:00",
            comment_content TEXT DEFAULT "",
            comment_approved TEXT DEFAULT "1",
            comment_type TEXT DEFAULT "comment",
            user_id INTEGER DEFAULT 0
        )');
        $this->pdo->exec('CREATE TABLE wp_commentmeta (
            meta_id INTEGER PRIMARY KEY AUTOINCREMENT,
            comment_id INTEGER,
            meta_key TEXT,
            meta_value TEXT
        )');
    }

    // Enough of wpdb::prepare(): %d, %s, %f, in order, from varargs or one array.
    public function prepare($query, ...$args)
    {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }

        return preg_replace_callback('/%([dsf])/', function ($m) use (&$args) {
            $value = array_shift($args);

            return $m[1] === 's' ? $this->pdo->quote((string) $value) : ($m[1] === 'd' ? (string) (int) $value : (string) (float) $value);
        }, $query);
    }

    public function get_results($sql)
    {
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_OBJ);
    }

    public function get_col($sql)
    {
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }

    public function query($sql)
    {
        return $this->pdo->exec($sql);
    }
}

$GLOBALS['options'] = [];
$GLOBALS['cleaned'] = [];

function __($text, $domain = '')
{
    return $text;
}

function is_email($email)
{
    return (bool) preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email);
}

function get_userdata($id)
{
    $users = [
        1 => (object) ['ID' => 1, 'display_name' => 'Lena Park', 'first_name' => 'Lena', 'last_name' => 'Park', 'nickname' => 'lena'],
        3 => (object) ['ID' => 3, 'display_name' => 'Guest Author', 'first_name' => '', 'last_name' => '', 'nickname' => 'guest'],
    ];

    return $users[$id] ?? false;
}

function get_option($name, $default = false)
{
    return $GLOBALS['options'][$name] ?? $default;
}

function update_option($name, $value, $autoload = null)
{
    $GLOBALS['options'][$name] = $value;

    return true;
}

function clean_comment_cache($ids)
{
    $GLOBALS['cleaned'] = array_merge($GLOBALS['cleaned'], (array) $ids);
}

function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}

require_once __DIR__ . '/../app/Services/CommentLinker.php';

use FluentComments\App\Services\CommentLinker;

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

function fresh()
{
    global $wpdb;

    $wpdb = new FakeWpdb();
    $GLOBALS['options'] = [];
    $GLOBALS['cleaned'] = [];

    $rows = [
        // id, author, email, approved, type, user_id
        [1, 'Lena Park', 'me@old.example', '1', 'comment', 0],
        [2, 'Lena Park', 'Me@Old.Example', '1', 'comment', 0],   // typed in another case
        [3, 'Lena Park', 'me@old.example', '0', 'comment', 0],   // held for review: could be anyone
        [4, 'Lena Park', 'me@old.example', '1', '', 0],          // from before WordPress 5.5
        [5, 'Lena Park', 'me@new.example', '1', 'comment', 0],
        [6, 'Somebody Else', 'me@old.example', '1', 'comment', 0],  // a stranger typed their address
        [7, 'Lena Park', 'me@old.example', 'spam', 'comment', 0],
        [8, 'Lena Park', 'me@old.example', 'trash', 'comment', 0],
        [9, 'Lena Park', 'me@old.example', '1', 'pingback', 0],
        [10, 'Lena Park', 'me@old.example', '1', 'comment', 3],  // already another account's
        [11, 'A Reader', 'reader@example.test', '1', 'comment', 0],
    ];

    foreach ($rows as [$id, $author, $email, $approved, $type, $user]) {
        $wpdb->pdo->exec(sprintf(
            "INSERT INTO wp_comments (comment_ID, comment_author, comment_author_email, comment_content, comment_approved, comment_type, user_id) VALUES (%d, %s, %s, %s, %s, %s, %d)",
            $id, $wpdb->pdo->quote($author), $wpdb->pdo->quote($email), $wpdb->pdo->quote("words of $id"), $wpdb->pdo->quote($approved), $wpdb->pdo->quote($type), $user
        ));
    }
}

function users()
{
    global $wpdb;

    return $wpdb->pdo->query('SELECT comment_ID, user_id FROM wp_comments ORDER BY comment_ID')->fetchAll(PDO::FETCH_KEY_PAIR);
}

function everythingButUser()
{
    global $wpdb;

    return $wpdb->pdo->query('SELECT comment_ID, comment_author, comment_author_email, comment_content, comment_date, comment_approved, comment_type FROM wp_comments ORDER BY comment_ID')->fetchAll(PDO::FETCH_ASSOC);
}

function rowFor($preview, $email, $name)
{
    foreach ($preview as $row) {
        if ($row['email'] === $email && $row['name'] === $name) {
            return $row;
        }
    }

    return null;
}

echo "\nAddresses are read the way they were meant\n";

check('case and spaces do not matter, repeats count once', CommentLinker::normaliseEmails([' Me@Old.Example ', 'me@old.example', 'ME@NEW.example']) === ['me@old.example', 'me@new.example']);
check('something that is not an address is dropped', CommentLinker::normaliseEmails(['not an address', '', 'me@old.example']) === ['me@old.example']);

echo "\nThe preview counts only what would be linked\n";

fresh();
$preview = CommentLinker::preview(['me@old.example']);
$mine = rowFor($preview, 'me@old.example', 'Lena Park');

check('their approved comments with no account, either case, pre-5.5 type (3)', $mine && $mine['count'] === 3);
check('a stranger using their address is a row of its own', ($stranger = rowFor($preview, 'me@old.example', 'Somebody Else')) && $stranger['count'] === 1);
check('nothing else: not held for review, spam, trash, a pingback or another account\'s comment', count($preview) === 2);
check('nothing for an address nobody used', CommentLinker::preview(['nobody@example.test']) === []);

echo "\nLinking changes the account and nothing else\n";

fresh();
$before = everythingButUser();
$entry = CommentLinker::link(1, [['email' => 'me@old.example', 'name' => 'Lena Park'], ['email' => 'me@new.example', 'name' => 'Lena Park']]);
$after = users();

check('it reports what it linked (4)', is_array($entry) && $entry['count'] === 4);
check('those four are theirs now', [$after[1], $after[2], $after[4], $after[5]] === [1, 1, 1, 1]);
check('one still held for review is left without an account: nobody has approved it', $after[3] === 0);
check('the stranger\'s comment is left without an account', $after[6] === 0);
check('spam, trash and the pingback are left alone', [$after[7], $after[8], $after[9]] === [0, 0, 0]);
check('a comment that has an account is never moved', $after[10] === 3);
check('a reader\'s comment is untouched', $after[11] === 0);
check('words, names, addresses, dates and statuses are as they were', everythingButUser() === $before);
check('the cache of each changed comment is cleared', array_map('intval', $GLOBALS['cleaned']) === [1, 2, 4, 5]);
check('it is in the history, newest first', CommentLinker::history()[0]['id'] === $entry['id'] && CommentLinker::history()[0]['user_id'] === 1);

echo "\nAnd only what was ticked\n";

fresh();
CommentLinker::link(1, [['email' => 'me@old.example', 'name' => 'Somebody Else']]);
check('ticking only the stranger\'s row links only that comment', array_keys(array_filter(users())) === [6, 10]);

echo "\nNothing happens when it should not\n";

fresh();
check('an account that does not exist is refused', CommentLinker::link(99, [['email' => 'me@old.example', 'name' => 'Lena Park']]) instanceof WP_Error);
check('nothing matching is refused', CommentLinker::link(1, [['email' => 'nobody@example.test', 'name' => 'Lena Park']]) instanceof WP_Error);
check('and neither changed anything or left history', array_keys(array_filter(users())) === [10] && CommentLinker::history() === []);

echo "\nUndo puts back exactly what was linked\n";

fresh();
$first = CommentLinker::link(1, [['email' => 'me@old.example', 'name' => 'Lena Park']]);
$second = CommentLinker::link(1, [['email' => 'me@new.example', 'name' => 'Lena Park']]);
$wpdb->pdo->exec('UPDATE wp_comments SET user_id = 3 WHERE comment_ID = 2');   // moved by hand since
$restored = CommentLinker::undo($first['id']);
$after = users();

check('the first batch goes back to no account (2 of 3)', $restored === 2 && [$after[1], $after[4]] === [0, 0]);
check('one moved to another account since is left there', $after[2] === 3);
check('the other batch is untouched', $after[5] === 1);
check('its marks are gone, the other batch\'s stay', (int) $wpdb->pdo->query("SELECT COUNT(*) FROM wp_commentmeta WHERE meta_value = '{$first['id']}'")->fetchColumn() === 0
    && (int) $wpdb->pdo->query("SELECT COUNT(*) FROM wp_commentmeta WHERE meta_value = '{$second['id']}'")->fetchColumn() === 1);
check('it leaves the history', array_column(CommentLinker::history(), 'id') === [$second['id']]);
check('undoing it twice is refused', CommentLinker::undo($first['id']) instanceof WP_Error);

echo "\nAddresses their name was used with are offered\n";

fresh();
$offered = CommentLinker::suggest(get_userdata(1), ['me@new.example']);
check('their old address, with its count, not the one already listed', $offered === [['email' => 'me@old.example', 'count' => 3]]);
check('by nickname too', CommentLinker::suggest((object) ['display_name' => 'x', 'first_name' => '', 'last_name' => '', 'nickname' => 'A Reader']) === [['email' => 'reader@example.test', 'count' => 1]]);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);

}
