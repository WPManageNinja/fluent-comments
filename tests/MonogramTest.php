<?php
/**
 * A person with no photo shows their initials, in a colour of their own.
 *
 * Disqus drew a coloured letter for everybody without a picture; the section
 * drew WordPress's grey silhouette for all of them alike - and for every
 * imported comment, which has no address to look a photo up by. "Initials"
 * is a choice in Settings › Discussion › Default Avatar, the owner's to make.
 *
 *     php tests/MonogramTest.php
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

    $GLOBALS['options'] = ['date_format' => 'F j, Y', 'time_format' => 'g:i a'];
    $GLOBALS['avatar_calls'] = [];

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
        $GLOBALS['avatar_calls'][] = $args;

        return 'https://example.test/avatar.png' . (isset($args['default']) ? '?d=' . $args['default'] : '');
    }

    function is_email($email)
    {
        return (bool)filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    function mysql2date($format, $date)
    {
        return date($format, strtotime($date));
    }

    function get_option($name, $default = false)
    {
        return $GLOBALS['options'][$name] ?? $default;
    }

    function human_time_diff($from, $to = null)
    {
        return '3 days';
    }

    function get_post($id)
    {
        return (object)['ID' => 1, 'post_author' => 7];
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

    require_once __DIR__ . '/../app/Services/CommentsRepository.php';
    require_once __DIR__ . '/../app/Hooks/Handlers/CommentsHandler.php';

    use FluentComments\App\Hooks\Handlers\CommentsHandler;
    use FluentComments\App\Services\CommentsRepository;

    // This file again, run without mbstring by the last section below.
    if (in_array('--without-mbstring', $argv ?? [], true)) {
        echo json_encode(array_map([CommentsRepository::class, 'monogram'], ['Lena Park', 'élise moreau', 'MAGNUS']));
        exit(0);
    }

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

    $initials = defined(CommentsRepository::class . '::INITIALS_AVATAR') ? CommentsRepository::INITIALS_AVATAR : 'fluent_comments_initials';
    $text = function ($name) {
        return method_exists(CommentsRepository::class, 'monogram') ? CommentsRepository::monogram($name)['text'] : null;
    };
    $hue = function ($name) {
        return method_exists(CommentsRepository::class, 'monogram') ? CommentsRepository::monogram($name)['hue'] : null;
    };

    echo "\nWhose initials\n";

    check('first and last name: LP', $text('Lena Park') === 'LP');
    check('three names: first and last', $text('Joëlle Marie de Vries') === 'JV');
    check('one name: one letter', $text('MAGNUS') === 'M');
    check('lower case is raised', $text('divo') === 'D');
    check('a username splits where it is joined', $text('lena_park') === 'LP');
    check('a name not in Latin letters', $text('অমিত রায়') === 'অর');
    check('a digit counts', $text('2 Tone') === '2T');
    check('nothing to make letters of: none', $text('???') === '');
    check('space round the name is no word', $text('  Ivo Brandt  ') === 'IB');

    echo "\nTheir colour\n";

    check('the same name is the same colour every time', $hue('Mara Lind') === $hue('Mara Lind'));
    check('whatever the case it was typed in', $hue('Mara Lind') === $hue('mara lind'));
    check('two people are told apart', $hue('Mara Lind') !== $hue('Tomo'));
    check('a turn of the colour wheel', is_int($hue('Tomo')) && $hue('Tomo') >= 0 && $hue('Tomo') < 360);

    echo "\nWith WordPress's own default, nothing changes\n";

    $GLOBALS['options']['avatar_default'] = 'mystery';
    $GLOBALS['avatar_calls'] = [];
    $plain = format(['comment_author' => 'Mara Lind']);
    check('no initials', ($plain['monogram'] ?? null) === null);
    check('the photo asked for as before', $plain['avatar'] === 'https://example.test/avatar.png' && $GLOBALS['avatar_calls'] === [[]]);

    echo "\nWith Initials chosen\n";

    $GLOBALS['options']['avatar_default'] = $initials;
    $GLOBALS['avatar_calls'] = [];
    $guest = format(['comment_author' => 'Mara Lind', 'comment_author_email' => 'mara@example.test']);
    check('a comment carries the initials', ($guest['monogram']['text'] ?? null) === 'ML');
    check('and the colour', ($guest['monogram']['hue'] ?? null) === $hue('Mara Lind'));
    check('Gravatar is asked for a transparent image where there is no photo', $guest['avatar'] === 'https://example.test/avatar.png?d=blank');

    $GLOBALS['avatar_calls'] = [];
    $imported = format(['comment_author' => 'Ivo Brandt', 'comment_author_email' => '']);
    check('an imported comment, no address: initials', ($imported['monogram']['text'] ?? null) === 'IB');
    check('and nobody is asked for a photo', $imported['avatar'] === '' && $GLOBALS['avatar_calls'] === []);

    $member = format(['comment_author' => 'Lena Park', 'comment_author_email' => '', 'user_id' => 1]);
    check('a member is looked up by their account, address or not', $member['avatar'] === 'https://example.test/avatar.png?d=blank');

    echo "\nThe choice, in Settings › Discussion\n";

    $handler = new CommentsHandler();
    $list = method_exists($handler, 'addInitialsAvatar') ? $handler->addInitialsAvatar(['mystery' => 'Mystery Person']) : [];
    check('Initials is in the Default Avatar list', isset($list[$initials]));
    check('beside WordPress\'s own', isset($list['mystery']));

    $sample = method_exists($handler, 'previewInitialsAvatar')
        ? $handler->previewInitialsAvatar(null, 'someone@example.test', ['force_default' => true, 'default' => $initials, 'size' => 32])
        : null;
    check('its sample there is drawn, not asked of Gravatar', is_string($sample) && strpos($sample, 'AB') !== false && strpos($sample, 'gravatar') === false);
    check('other samples are left to WordPress', !method_exists($handler, 'previewInitialsAvatar')
        || $handler->previewInitialsAvatar(null, 'someone@example.test', ['force_default' => true, 'default' => 'mystery']) === null);

    $elsewhere = method_exists($handler, 'initialsElsewhere') ? $handler->initialsElsewhere(['default' => $initials], 1) : ['default' => $initials];
    check('outside the section - wp-admin, the admin bar - the silhouette', $elsewhere['default'] === 'mm');
    $other = method_exists($handler, 'initialsElsewhere') ? $handler->initialsElsewhere(['default' => 'identicon'], 1) : [];
    check('another default is untouched', ($other['default'] ?? null) === 'identicon');

    echo "\nOn a server without the mbstring extension\n";

    // WordPress does not require it. Without it, the first comment an
    // Initials site drew stopped with a fatal error.
    $without = json_decode((string)shell_exec(
        escapeshellarg(PHP_BINARY) . ' -d disable_functions=mb_strtoupper,mb_strtolower '
        . escapeshellarg(__FILE__) . ' --without-mbstring 2>&1'
    ), true);
    check('the initials are still drawn', is_array($without) && $without[0]['text'] === 'LP' && $without[2]['text'] === 'M');
    check('in the same colour as with it, for a name in plain letters', is_array($without) && $without[0]['hue'] === $hue('Lena Park'));
    check('a letter beyond A to Z is kept', is_array($without) && strpos($without[1]['text'], 'é') === 0);

    echo "\n$passed passed, $failed failed\n";

    exit($failed ? 1 : 0);
}
