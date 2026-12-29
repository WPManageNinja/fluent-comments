<?php
/**
 * Import › Disqus: what is already here, what is added, and how.
 *
 * A site coming off Disqus already holds most of its comments: Disqus's
 * plugin copied them into WordPress for years, some marked with Disqus's id
 * and some not. The import must recognise those, add only the rest, hang
 * every reply from the right comment, and turn Disqus's HTML into what
 * WordPress stores. The matching is SQL, so this runs it: in-memory SQLite
 * tables shaped like wp_comments and wp_commentmeta, text columns
 * case-insensitive as WordPress's are.
 *
 *     php tests/DisqusImportTest.php
 */

namespace {

define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);

class WP_Error
{
    public $code;

    public function __construct($code = '', $message = '')
    {
        $this->code = $code;
    }

    public function get_error_message()
    {
        return $this->code;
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
            comment_post_ID INTEGER DEFAULT 10,
            comment_author TEXT COLLATE NOCASE DEFAULT "",
            comment_author_email TEXT COLLATE NOCASE DEFAULT "",
            comment_author_url TEXT DEFAULT "",
            comment_author_IP TEXT DEFAULT "",
            comment_date TEXT DEFAULT "",
            comment_date_gmt TEXT DEFAULT "",
            comment_content TEXT DEFAULT "",
            comment_approved TEXT DEFAULT "1",
            comment_agent TEXT DEFAULT "",
            comment_type TEXT DEFAULT "comment",
            comment_parent INTEGER DEFAULT 0,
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

    public function get_var($sql)
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    public function query($sql)
    {
        return $this->pdo->exec($sql);
    }

    public function insert($table, array $row)
    {
        $columns = array_keys($row);
        $statement = $this->pdo->prepare('INSERT INTO ' . $table . ' (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')');
        $statement->execute(array_values($row));

        return (int) $this->pdo->lastInsertId();
    }
}

$GLOBALS['options'] = [];
$GLOBALS['filters'] = [];
$GLOBALS['kses'] = [];
$GLOBALS['deferred'] = [];

function __($text, $domain = '')
{
    return $text;
}

function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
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

function add_filter($hook, $callback, $priority = 10, $args = 1)
{
    $GLOBALS['filters'][$hook] = $callback;
}

function remove_filter($hook, $callback, $priority = 10)
{
    unset($GLOBALS['filters'][$hook]);
}

function wp_parse_url($url, $component = -1)
{
    return parse_url($url, $component);
}

function home_url($path = '')
{
    return 'https://site.test' . $path;
}

/*
 * The posts on this site. 10 and 55 were written here and kept their guid.
 * 76's thread id has no space in it. 20 is a copy of another site's post:
 * its number is taken, its guid is the copy's. 12 is an attachment.
 */
function fake_posts()
{
    return [
        10 => (object) ['ID' => 10, 'post_type' => 'post', 'guid' => 'http://site.test/?p=10', 'path' => '/hello'],
        55 => (object) ['ID' => 55, 'post_type' => 'post', 'guid' => 'http://www.site.test/?p=55', 'path' => '/menu'],
        76 => (object) ['ID' => 76, 'post_type' => 'post', 'guid' => 'http://site.test/?p=76', 'path' => '/map'],
        20 => (object) ['ID' => 20, 'post_type' => 'post', 'guid' => 'https://copy.test/?p=20', 'path' => '/copied'],
        31 => (object) ['ID' => 31, 'post_type' => 'post', 'guid' => 'https://site.test/?p=31', 'path' => '/moved-here'],
        12 => (object) ['ID' => 12, 'post_type' => 'attachment', 'guid' => 'https://site.test/?p=12', 'path' => '/photo'],
    ];
}

function get_post($id)
{
    return fake_posts()[(int) $id] ?? null;
}

function url_to_postid($url)
{
    if (strpos($url, 'https://site.test/') !== 0) {
        return 0;
    }

    $path = '/' . trim((string) parse_url($url, PHP_URL_PATH), '/');

    foreach (fake_posts() as $post) {
        if ($post->path === $path) {
            return $post->ID;
        }
    }

    return 0;
}

function get_userdata($id)
{
    return (int) $id === 1 ? (object) ['ID' => 1, 'display_name' => 'Lena Park'] : false;
}

function wp_slash($value)
{
    return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
}

function wp_unslash($value)
{
    return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value);
}

// Records what the comment filter was asked, and whether <pre> was allowed
// at the time; the filtering itself is WordPress's and is not re-tested here.
function wp_kses($content, $context)
{
    $GLOBALS['kses'][] = ['context' => $context, 'pre' => isset($GLOBALS['filters']['wp_kses_allowed_html'])];

    return $content;
}

function wp_filter_comment($data)
{
    $data['filtered'] = true;

    return $data;
}

function wp_insert_comment($data)
{
    global $wpdb;

    $data = wp_unslash($data);
    unset($data['filtered']);

    return $wpdb->insert('wp_comments', $data);
}

function add_comment_meta($id, $key, $value, $unique = false)
{
    global $wpdb;

    return $wpdb->insert('wp_commentmeta', ['comment_id' => $id, 'meta_key' => $key, 'meta_value' => $value]);
}

function get_comment($id)
{
    global $wpdb;

    $rows = $wpdb->get_results('SELECT * FROM wp_comments WHERE comment_ID = ' . (int) $id);

    return $rows ? $rows[0] : null;
}

function wp_delete_comment($id, $force = false)
{
    global $wpdb;

    $wpdb->query('DELETE FROM wp_comments WHERE comment_ID = ' . (int) $id);
    $wpdb->query('DELETE FROM wp_commentmeta WHERE comment_id = ' . (int) $id);

    return true;
}

function clean_comment_cache($ids)
{
    $GLOBALS['cleaned'] = array_merge($GLOBALS['cleaned'] ?? [], (array) $ids);
}

function wp_defer_comment_counting($defer)
{
    $GLOBALS['deferred'][] = $defer;
}

// The site is six hours ahead of GMT.
function get_date_from_gmt($gmt)
{
    return gmdate('Y-m-d H:i:s', strtotime($gmt . ' UTC') + 6 * 3600);
}

require_once __DIR__ . '/../app/Services/CommentFormatting.php';
require_once __DIR__ . '/../app/Services/CommentLinker.php';
require_once __DIR__ . '/../app/Services/DisqusImport.php';

use FluentComments\App\Services\DisqusImport;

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

/* ---------------------------------------------------------------- the words */

echo "Disqus's HTML as WordPress stores a comment\n";

check('paragraphs become blank lines, line breaks new lines',
    DisqusImport::toContent('<p>One<br>two</p><p>Three</p>') === "One\ntwo\n\nThree");

check('the words stay escaped, as stored comments keep them',
    DisqusImport::toContent('<p>a &lt;div&gt; and $a-&gt;b</p>') === 'a &lt;div&gt; and $a-&gt;b');

check('a code block stays a code block, its lines and indentation kept',
    DisqusImport::toContent("<p>Try this:</p><p></p><pre>if (\$a) {<br>    run(\$a-&gt;b);<br>}<br></pre>")
    === "Try this:\n\n<pre><code>if (\$a) {\n    run(\$a-&gt;b);\n}</code></pre>");

check('nothing inside a code block is read as a link or a mention',
    DisqusImport::toContent('<pre>@user:disqus <a href="https://x.test">x</a></pre>', ['user' => 'Somebody'])
    === '<pre><code>@user:disqus x</code></pre>');

check('a mention is the name Disqus showed',
    DisqusImport::toContent('<p><a data-dsq-mention="priyanair_dev:disqus" href="https://disqus.com/by/priyanair_dev/" rel="nofollow noopener" target="_blank" title="https://disqus.com/by/priyanair_dev/">Priya Nair</a>, it is recursive.</p>')
    === '@Priya Nair, it is recursive.');

check('an older comment\'s mention code becomes the name from the export',
    DisqusImport::toContent('<p>Thanks @Lena_Park:disqus and @gone_user:disqus.</p>', ['lena_park' => 'Lena Park'])
    === 'Thanks @Lena Park and @gone_user.');

check('a link through Disqus\'s redirect gets its real address back, from the title',
    DisqusImport::toContent('<p>See <a href="http://disq.us/url?url=http%3A%2F%2Fsite.test%2Fhello%3AOl5LPZh15w_2OzIGcrqZWzx7ghA&amp;cuid=1" rel="nofollow noopener" title="http://site.test/hello">http://site.test/hel...</a>.</p>')
    === 'See http://site.test/hello.');

check('... or from the redirect itself, without Disqus\'s signature',
    DisqusImport::toContent('<p><a href="http://disq.us/url?url=https%3A%2F%2Fexample.test%2Fpage%3AOl5LPZh15w_2OzIGcrqZWzx7ghA&amp;cuid=1">example.test/page</a></p>')
    === 'https://example.test/page');

check('... and when the title is the redirect too, cut short where it shows',
    DisqusImport::toContent('<p>Please open a ticket here: <a href="https://disq.us/url?url=https%3A%2F%2Fexample.test%2Ftickets%2F%3AXq7pLmN2rTs8vWy4zB1cD9eF3_G&amp;cuid=1000001" rel="nofollow noopener" target="_blank" title="https://disq.us/url?url=https%3A%2F%2Fexample.test%2Ftickets%2F%3AXq7pLmN2rTs8vWy4zB1cD9eF3_G&amp;cuid=1000001">https://disq.us/url?url=htt...</a></p>')
    === 'Please open a ticket here: https://example.test/tickets/');

check('a link with no scheme (//imgur.com/...) keeps its link',
    DisqusImport::toContent('<blockquote><a href="//imgur.com/a/Ab3xYz9" rel="nofollow noopener" target="_blank" title="//imgur.com/a/Ab3xYz9">Screenshot of the error</a></blockquote>')
    === '<blockquote><a href="https://imgur.com/a/Ab3xYz9">Screenshot of the error</a></blockquote>');

check('a link with words of its own stays a link',
    DisqusImport::toContent('<p>Read <a href="https://example.test/docs?a=1&amp;b=2" rel="nofollow">the docs</a> first.</p>')
    === 'Read <a href="https://example.test/docs?a=1&amp;b=2">the docs</a> first.');

check('a quote stays a quote, set apart from the words after it',
    DisqusImport::toContent('<blockquote><p>Quoted</p></blockquote><p>Answer</p>') === "<blockquote>Quoted</blockquote>\n\nAnswer");

/* --------------------------------------------------------------- the posts */

echo "\nWhich post a thread belongs to\n";

check('by the number in its id, when that post\'s guid is the address beside it',
    DisqusImport::findPost('55 https://site.test/?p=55', 'https://site.test/somewhere-else') === 55);

check('... with no space between them, as Disqus sometimes writes it',
    DisqusImport::findPost('76http://site.test/?p=76', '') === 76);

check('not by a number that is another post here (a copy of the site): the link decides',
    DisqusImport::findPost('20 https://blog.test/?p=20', 'https://blog.test/hello') === 10);

check('a link on an old domain is read on this one',
    DisqusImport::findPost('', 'http://old-domain.test/moved-here/') === 31);

check('never an attachment',
    DisqusImport::findPost('12 https://site.test/?p=12', 'https://site.test/photo') === 0);

check('nowhere: no post',
    DisqusImport::findPost('999 https://site.test/?p=999', 'https://site.test/gone') === 0);

check('findPosts maps every thread',
    DisqusImport::findPosts([['id' => '7', 'identifier' => '10 http://site.test/?p=10', 'link' => ''], ['id' => '8', 'identifier' => '', 'link' => 'https://site.test/gone']]) === ['7' => 10, '8' => 0]);

/* ---------------------------------------------------- what is here already */

echo "\nWhat is here already\n";

$wpdb = new FakeWpdb();
$GLOBALS['wpdb'] = $wpdb;

$here = function ($row, $meta = null) use ($wpdb) {
    $id = $wpdb->insert('wp_comments', $row + ['comment_post_ID' => 10]);

    if ($meta) {
        $wpdb->insert('wp_commentmeta', ['comment_id' => $id, 'meta_key' => 'dsq_post_id', 'meta_value' => $meta]);
    }

    return $id;
};

// Copies Disqus's plugin made over the years. WordPress kept the minute.
$w1 = $here(['comment_author' => 'Marked', 'comment_date_gmt' => '2014-01-01 08:00:00', 'comment_content' => 'Marked copy'], '1001');
$w2 = $here(['comment_author' => 'Ana', 'comment_date_gmt' => '2015-01-01 10:00:00', 'comment_content' => 'Ana says hello there']);
$w3 = $here(['comment_author' => 'tomasz', 'comment_date_gmt' => '2015-02-01 11:44:00', 'comment_content' => 'Hello Could you please look at this? Hi have a page with a link like this shop.test/catalog/item']);
$w4 = $here(['comment_author' => 'Lena Park', 'comment_date_gmt' => '2015-07-16 19:43:00', 'comment_content' => 'Thanks @jmorel:disqus, that is right and I left it out on purpose.']);
$w5 = $here(['comment_author' => 'Bob', 'comment_date_gmt' => '2016-01-01 09:00:00', 'comment_content' => 'First of two comments by Bob in one minute']);
$w6 = $here(['comment_author' => 'Bob', 'comment_date_gmt' => '2016-01-01 09:00:00', 'comment_content' => 'Second one, with different words altogether']);
$w7 = $here(['comment_author' => 'Cara', 'comment_date_gmt' => '2016-02-01 12:00:00', 'comment_content' => 'Cara posted this once']);
$w8 = $here(['comment_author' => 'Dan', 'comment_date_gmt' => '2016-03-01 12:00:00', 'comment_content' => 'Dan, marked with another id'], '2000');
// The owner's own copies: one to link; one held for review, one that has
// an account, one typed anonymously with their username - none of those.
$w9 = $here(['comment_author' => 'Lena Park', 'comment_date_gmt' => '2016-04-01 10:00:00', 'comment_content' => 'Held for review', 'comment_approved' => '0']);
$w10 = $here(['comment_author' => 'Lena Park', 'comment_date_gmt' => '2016-05-01 10:00:00', 'comment_content' => 'Has an account', 'user_id' => 5]);
$w11 = $here(['comment_author' => 'Lena Park', 'comment_date_gmt' => '2016-06-01 10:00:00', 'comment_content' => 'Typed anonymously']);
$w12 = $here(['comment_author' => 'Lena Park', 'comment_date_gmt' => '2016-07-01 10:00:00', 'comment_content' => 'Moved to another account later']);
$elsewhere = $here(['comment_post_ID' => 55, 'comment_author' => 'Ana', 'comment_date_gmt' => '2017-01-01 10:00:00', 'comment_content' => 'Another post']);

$disqus = function ($id, $at, $name, $message, array $more = []) {
    return $more + ['id' => $id, 'thread' => '7', 'parent' => '', 'createdAt' => $at, 'name' => $name, 'username' => '', 'anonymous' => false, 'message' => $message, 'deleted' => false, 'spam' => false];
};

$comments = [
    $disqus('1001', '2014-01-01T08:00:12Z', 'Renamed Since', '<p>Edited on Disqus later</p>'),
    $disqus('1002', '2015-01-01T10:00:41Z', 'Ana', '<p>Ana says hello there</p>'),
    $disqus('1003', '2015-02-01T11:44:40Z', 'Guest', '<p>HelloCould you please look at this?I have a page with a link like this <a href="http://shop.test/catalog/item" rel="nofollow">shop.test/catalog/item</a></p>'),
    $disqus('1004', '2015-07-16T13:43:58Z', 'Lena Park', '<p>Thanks <a data-dsq-mention="jmorel:disqus" href="https://disqus.com/by/jmorel/">Julien</a>, that is right and I left it out on purpose.</p>', ['username' => 'lena_park']),
    $disqus('1020', '2016-04-01T10:00:10Z', 'Lena Park', '<p>Held for review</p>', ['username' => 'lena_park']),
    $disqus('1021', '2016-05-01T10:00:10Z', 'Lena Park', '<p>Has an account</p>', ['username' => 'lena_park']),
    $disqus('1022', '2016-06-01T10:00:10Z', 'Lena Park', '<p>Typed anonymously</p>', ['username' => 'lena_park', 'anonymous' => true]),
    $disqus('1023', '2016-07-01T10:00:10Z', 'Lena Park', '<p>Moved to another account later</p>', ['username' => 'lena_park']),
    $disqus('1006', '2016-01-01T09:00:59Z', 'Bob', '<p>Second one, with different words altogether</p>'),
    $disqus('1005', '2016-01-01T09:00:02Z', 'Bob', '<p>First of two comments by Bob in one minute</p>'),
    $disqus('1007', '2016-02-01T12:00:01Z', 'Cara', '<p>Cara posted this once</p>', ['deleted' => true]),
    $disqus('1008', '2016-02-01T12:00:30Z', 'Cara', '<p>Cara posted this once</p>'),
    $disqus('1015', '2018-05-05T06:00:00Z', 'Lena Park', '<p>Reply to Eve</p>', ['parent' => '1009', 'username' => 'lena_park']),
    $disqus('1009', '2018-05-05T05:05:05Z', 'Eve', '<p>New, never copied</p>', ['username' => 'eve']),
    $disqus('1010', '2018-05-06T00:00:00Z', 'Spammer', '<p>Buy now</p>', ['spam' => true]),
    $disqus('1011', '2018-05-07T00:00:00Z', 'Gone', '<p>Deleted on Disqus</p>', ['deleted' => true, 'parent' => '1002']),
    $disqus('1012', '2018-05-08T00:00:00Z', 'Lost', '<p>On a page that is gone</p>', ['thread' => '8']),
    $disqus('1013', '2016-03-01T12:00:09Z', 'Dan', '<p>Dan, marked with another id</p>'),
    $disqus('1014', '2018-05-01T00:00:00Z', 'Lena Park', '<p>Reply to Ana</p>', ['parent' => '1002', 'username' => 'lena_park', 'anonymous' => true]),
    $disqus('1016', '2018-05-07T01:00:00Z', 'Fay', '<p>Reply to the deleted one</p>', ['parent' => '1011']),
];
$posts = ['7' => 10, '8' => 0];

$verdicts = DisqusImport::check($comments, $posts);
$is = function ($id, $state, $comment = 0) use ($verdicts) {
    return isset($verdicts[$id]) && $verdicts[$id]['state'] === $state && $verdicts[$id]['comment'] === $comment;
};

check('a copy marked with Disqus\'s id is that comment, whatever it says now', $is('1001', 'here', $w1));
check('an unmarked copy: the same minute and the same name', $is('1002', 'here', $w2));
check('an account renamed since: the same minute and mostly the same words', $is('1003', 'here', $w3));
check('a copy dated in the wrong time zone: the same name and words within a day', $is('1004', 'here', $w4));
check('two by one person in one minute: the words decide which is which', $is('1005', 'here', $w5) && $is('1006', 'here', $w6));
check('a live comment claims its copy before a deleted duplicate can', $is('1008', 'here', $w7) && $is('1007', 'skip'));
check('a copy marked with another Disqus id is never taken by its look', $is('1013', 'new'));
check('a comment WordPress does not have is new', $is('1009', 'new') && $is('1015', 'new') && $is('1014', 'new') && $is('1016', 'new'));
check('spam is left out', $is('1010', 'skip') && $verdicts['1010']['why'] === 'spam');
check('deleted is left out', $is('1011', 'skip') && $verdicts['1011']['why'] === 'deleted');
check('a comment whose page is gone is left out', $is('1012', 'skip') && $verdicts['1012']['why'] === 'no_post');
check('nothing matched a comment on another post', !in_array($elsewhere, array_column($verdicts, 'comment'), true));

/* ---------------------------------------------------------------- the import */

echo "\nAdding what is new\n";

// A comment from an earlier batch of the same thread, already imported.
$earlier = $wpdb->insert('wp_comments', ['comment_post_ID' => 10, 'comment_author' => 'Gil', 'comment_date_gmt' => '2018-06-01 00:00:00', 'comment_content' => 'Earlier batch']);
add_comment_meta($earlier, DisqusImport::META_ID, '1018');
$comments[] = $disqus('1017', '2018-06-02T00:00:00Z', 'Hal', '<p>Reply across batches</p>', ['parent' => '1018']);

$before = (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_comments');
$w4Before = get_comment($w4);
$toName = function ($names) use ($comments, $posts) {
    return is_callable([DisqusImport::class, 'mentionsToName']) ? DisqusImport::mentionsToName(DisqusImport::check($comments, $posts), $names) : -1;
};
check('the check counts copies here whose mention codes the export can name', $toName(['jmorel' => 'Julien']) === 1);
check('... not ones it has no name for', $toName(['someone' => 'Someone']) === 0);

$result = DisqusImport::import($comments, $posts, 'aaaaaaaaaaaa', 1, ['Lena_Park'], ['jmorel' => 'Julien', 'Lena_Park' => 'Lena Park', 'odd' => '<b>Odd</b>']);

$byDisqus = [];
foreach ($wpdb->get_results("SELECT comment_id, meta_value FROM wp_commentmeta WHERE meta_key = '" . DisqusImport::META_ID . "'") as $row) {
    $byDisqus[$row->meta_value] = (int) $row->comment_id;
}
$row = function ($disqusId) use ($byDisqus) {
    return isset($byDisqus[$disqusId]) ? get_comment($byDisqus[$disqusId]) : null;
};

check('reports what it did', $result === ['added' => 6, 'linked' => 2, 'here' => 11, 'skipped' => 4]);
check('six comments added, nothing else', (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_comments') === $before + 6);

$eve = $row('1009');
check('on its post, with its date in GMT and in the site\'s time',
    $eve && (int) $eve->comment_post_ID === 10 && $eve->comment_date_gmt === '2018-05-05 05:05:05' && $eve->comment_date === '2018-05-05 11:05:05');
check('approved, a comment, with no address or IP the export never had',
    $eve && $eve->comment_approved === '1' && $eve->comment_type === 'comment' && $eve->comment_author_email === '' && $eve->comment_author_IP === '' && $eve->comment_author === 'Eve');
check('a reply to a comment already here hangs from that comment', $row('1014') && (int) $row('1014')->comment_parent === $w2);
check('a reply listed before its parent still hangs from it', $row('1015') && (int) $row('1015')->comment_parent === (int) $eve->comment_ID);
check('a reply to a comment deleted on Disqus hangs from the one above it', $row('1016') && (int) $row('1016')->comment_parent === $w2);
check('a reply to a comment from an earlier batch finds it by its mark', $row('1017') && (int) $row('1017')->comment_parent === $earlier);
check('a top-level comment has no parent', $eve && (int) $eve->comment_parent === 0);
check('the owner\'s Disqus account is linked to their account here', $row('1015') && (int) $row('1015')->user_id === 1);
check('never an anonymous comment typed with that username', $row('1014') && (int) $row('1014')->user_id === 0);
check('nobody else\'s', $eve && (int) $eve->user_id === 0 && (int) $row('1016')->user_id === 0);
check('every comment\'s words go through the comment filter, with code blocks allowed',
    count($GLOBALS['kses']) === 6 && !array_filter($GLOBALS['kses'], function ($call) {
        return $call['context'] !== 'pre_comment_content' || !$call['pre'];
    }));
check('and the code-block allowance is gone afterwards', !isset($GLOBALS['filters']['wp_kses_allowed_html']));
check('a copy already here that the owner\'s Disqus account wrote is linked to their account', (int) get_comment($w4)->user_id === 1);
$w4After = get_comment($w4);
$w4After->user_id = $w4Before->user_id;
check('only the account changes on it', $w4After == $w4Before);
check('never a copy held for review', (int) get_comment($w9)->user_id === 0);
check('never one that has an account', (int) get_comment($w10)->user_id === 5);
check('never one written anonymously with the username', (int) get_comment($w11)->user_id === 0);
check('never anybody else\'s copy', (int) get_comment($w2)->user_id === 0 && (int) get_comment($w3)->user_id === 0);
check('comment counts are worked out once, at the end', $GLOBALS['deferred'] === [true, false]);
check('every added comment is marked with its import', count($wpdb->get_col("SELECT comment_id FROM wp_commentmeta WHERE meta_key = '" . DisqusImport::META_RUN . "' AND meta_value = 'aaaaaaaaaaaa'")) === 6);
check('the import is in the history', DisqusImport::history()[0]['id'] === 'aaaaaaaaaaaa' && DisqusImport::history()[0]['count'] === 6 && DisqusImport::history()[0]['linked'] === 2);

echo "\nMention codes in the copies already here\n";

$show = function ($text) {
    return is_callable([DisqusImport::class, 'showMentions']) ? DisqusImport::showMentions($text) : $text;
};

check('and once the import kept those names, there are none left to name', $toName(['jmorel' => 'Julien']) === 0);
check('the import keeps the names from the export', ($GLOBALS['options']['_fluent_comments_disqus_names']['lena_park'] ?? '') === 'Lena Park');
check('a code an old copy carries is shown as the name',
    $show('Thanks @Lena_Park:disqus, and @jmorel:disqus too.') === 'Thanks @Lena Park, and @Julien too.');
check('one the export never named is shown as the username', $show('Ask @gone_user:disqus.') === 'Ask @gone_user.');
check('a name is shown as text, never as markup', $show('Hi @odd:disqus') === 'Hi @&lt;b&gt;Odd&lt;/b&gt;');

// A name is whatever somebody called themselves on Disqus, quotes included.
$quoted = ['quote' => 'x" onmouseover=alert(1) y="'];
$inTitle = '<a href="/x" title="@quote:disqus">x</a>';
check('a code inside a title is left alone: a quote in the name would end it', DisqusImport::mentionNames($inTitle, $quoted) === $inTitle);
check('the same name in the text is shown', DisqusImport::mentionNames('Hi @quote:disqus', $quoted) === 'Hi @' . $quoted['quote']);
check('a comment with no code is left exactly as it is', $show('Mail me@example.test, see you.') === 'Mail me@example.test, see you.');

$again = DisqusImport::import($comments, $posts, 'bbbbbbbbbbbb', 1, ['lena_park']);
check('importing the same file again adds nothing', $again['added'] === 0 && (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_comments') === $before + 6);
check('and puts nothing in the history', count(DisqusImport::history()) === 1);

// A newer export, a day later: one comment more.
$comments[] = $disqus('1019', '2018-07-01T00:00:00Z', 'Ivy', '<p>Written after the first export</p>');
$later = DisqusImport::import($comments, $posts, 'cccccccccccc', 0, [], ['newcomer' => 'New Comer']);
check('a later import adds its names to the ones kept',
    ($GLOBALS['options']['_fluent_comments_disqus_names']['newcomer'] ?? '') === 'New Comer' && ($GLOBALS['options']['_fluent_comments_disqus_names']['jmorel'] ?? '') === 'Julien');
check('a newer export adds only what is new since', $later['added'] === 1 && (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_comments') === $before + 7);
$ivy = (int) $wpdb->get_var("SELECT comment_id FROM wp_commentmeta WHERE meta_key = '" . DisqusImport::META_ID . "' AND meta_value = '1019'");

/* ------------------------------------------------------------------- undo */

echo "\nUndo\n";

// Somebody moved one of the linked copies to another account since.
$wpdb->query('UPDATE wp_comments SET user_id = 7 WHERE comment_ID = ' . (int) $w12);

$removed = DisqusImport::undo('aaaaaaaaaaaa');
check('removes the comments that import added', $removed['removed'] === 6 && (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_comments') === $before + 1);
check('puts the copies it linked back to no account', $removed['unlinked'] === 1 && (int) get_comment($w4)->user_id === 0);
check('but not one moved to another account since', (int) get_comment($w12)->user_id === 7);
check('and leaves no mark behind', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_commentmeta WHERE meta_key = '" . DisqusImport::META_LINKED . "'") === 0);
check('and nothing that was here before it', get_comment($w2) && get_comment($earlier) && get_comment($w1));
check('nor what another import added', $ivy && get_comment($ivy));
check('takes it out of the history', array_column(DisqusImport::history(), 'id') === ['cccccccccccc']);
check('an import not in the history is refused', is_wp_error(DisqusImport::undo('aaaaaaaaaaaa')) && is_wp_error(DisqusImport::undo('')));

echo "\nEvery import can be undone, however many came after it\n";

for ($i = 0; $i < 21; $i++) {
    DisqusImport::import([$disqus('6' . $i, '2019-01-0' . (1 + $i % 9) . 'T0' . ($i % 10) . ':00:00Z', 'Reader ' . $i, '<p>From import number ' . $i . '</p>')], $posts, sprintf('run%09d', $i));
}
$runs = array_values(array_filter(array_column(DisqusImport::history(), 'id'), function ($id) {
    return strpos($id, 'run') === 0;
}));
check('twenty-one imports, all twenty-one in the list', count($runs) === 21);
$first = DisqusImport::undo('run000000000');
check('the first of them can still be undone', !is_wp_error($first) && $first['removed'] === 1);

echo "\nTwo by one person in one minute, and only one of them copied\n";

// Disqus's plugin missed the first; the second is here. Only the words can
// say which of the two it is.
$gus = $here(['comment_author' => 'Gus', 'comment_date_gmt' => '2016-08-01 09:00:00', 'comment_content' => 'The second one, which is the copy']);
$pair = DisqusImport::check([
    $disqus('1030', '2016-08-01T09:00:05Z', 'Gus', '<p>The first one, never copied</p>'),
    $disqus('1031', '2016-08-01T09:00:50Z', 'Gus', '<p>The second one, which is the copy</p>'),
], $posts);
check('the copy is the one with its words', ($pair['1031']['state'] ?? '') === 'here' && ($pair['1031']['comment'] ?? 0) === $gus);
check('and the other is new, not taken for it', ($pair['1030']['state'] ?? '') === 'new');

echo "\nA mention code inside code is code\n";

check('in a code block, shown as it was written', $show("Use this:\n\n<pre><code>\$who = '@Lena_Park:disqus';</code></pre>") === "Use this:\n\n<pre><code>\$who = '@Lena_Park:disqus';</code></pre>");
check('in inline code too', $show('Type <code>@jmorel:disqus</code> to mention @jmorel:disqus.') === 'Type <code>@jmorel:disqus</code> to mention @Julien.');

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
}
