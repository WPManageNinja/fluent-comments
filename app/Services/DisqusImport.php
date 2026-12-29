<?php

namespace FluentComments\App\Services;

defined('ABSPATH') or die;

/**
 * Bringing comments over from a Disqus export.
 *
 * The browser reads the export - it can be large, and is never uploaded
 * whole - and sends it here a few threads at a time. For each thread this
 * finds the post; for each comment, whether WordPress has it already, and
 * adds the ones it does not, with their date, name and replies.
 *
 * "Already" matters more than it looks. Disqus's own plugin copied comments
 * into WordPress for years, then stopped, and most of those copies carry no
 * mark of where they came from. A copy is known by Disqus's id when it has
 * one, otherwise by its post, the minute it was written and who wrote it
 * (WordPress kept the minute, Disqus the second), then by its words.
 *
 * Added with wp_insert_comment(), not through CommentSubmission, which is
 * the one door for comments written on the site: these were published
 * years ago. That path would date them today, run the spam guard and the
 * flood check, and fire comment_post - which emails the post's author and
 * everybody in the thread about every one of them.
 *
 * Disqus's export carries no email addresses, so an imported comment has
 * none: no Gravatar, and nobody is emailed about replies to it. The owner's
 * own comments are linked to their account instead, by Disqus username -
 * an account Disqus signed in, unlike a name or address anyone can type.
 * That goes for the copies already here too: Disqus's plugin never set an
 * account on any of them, the owner's included, so they show no Author
 * badge. A copy is linked only as CommentLinker::ELIGIBLE allows: approved,
 * a comment, and belonging to no account yet.
 */
class DisqusImport
{
    /** Disqus's id for the comment, on every comment the import added. */
    const META_ID = '_fluent_comments_disqus_id';

    /** The import that added it, so Undo removes exactly those. */
    const META_RUN = '_fluent_comments_import';

    /** The import that linked a copy already here to the owner's account. */
    const META_LINKED = '_fluent_comments_import_linked';

    /** Disqus username => name, from every export imported, for mentions. */
    const NAMES_OPTION = '_fluent_comments_disqus_names';

    /** What Disqus's own plugin marks its copies with, when it did. */
    const SYNC_META = 'dsq_post_id';

    const HISTORY_OPTION = '_fluent_comments_import_history';

    /**
     * The post each thread belongs to.
     *
     * @param array $threads Each ['id' => '1000001', 'identifier' => '55 https://example.com/?p=55', 'link' => 'https://example.com/...'].
     * @return array Thread id => post id, 0 for none.
     */
    public static function findPosts(array $threads)
    {
        $found = [];

        foreach ($threads as $thread) {
            if (!is_array($thread) || !isset($thread['id'])) {
                continue;
            }

            $found[(string)$thread['id']] = self::findPost(
                isset($thread['identifier']) ? (string)$thread['identifier'] : '',
                isset($thread['link']) ? (string)$thread['link'] : ''
            );
        }

        return $found;
    }

    /**
     * Disqus's plugin names a thread "ID guid" - "55 https://example.com/?p=55",
     * sometimes with no space. The number alone is not enough: on a copy of
     * the site, or after a move, the same number is another post. So it is
     * trusted when that post's guid is the address beside it, and otherwise
     * the thread's link decides.
     *
     * @param string $identifier
     * @param string $link
     * @return int
     */
    public static function findPost($identifier, $link)
    {
        if (preg_match('#^(\d+)\s*(https?://\S+)$#i', trim($identifier), $m)) {
            $post = get_post((int)$m[1]);

            if ($post && self::takesComments($post) && self::sameAddress($post->guid, $m[2])) {
                return (int)$post->ID;
            }
        }

        return self::postFromLink($link);
    }

    /**
     * The post at a thread's link, read on this site: only the path and
     * query are used, so a thread from before a change of domain lands on
     * the same post. Which domains count as this site is the owner's
     * choice, made before the threads are sent.
     *
     * @param string $link
     * @return int
     */
    private static function postFromLink($link)
    {
        $parts = wp_parse_url($link);

        if (!is_array($parts) || !isset($parts['scheme']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return 0;
        }

        $home = wp_parse_url(home_url('/'));

        if (!is_array($home) || empty($home['host'])) {
            return 0;
        }

        $local = (isset($home['scheme']) ? $home['scheme'] : 'https') . '://' . $home['host']
            . (isset($home['port']) ? ':' . $home['port'] : '')
            . (isset($parts['path']) ? $parts['path'] : '/')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');

        $postId = (int)url_to_postid($local);

        if (!$postId) {
            return 0;
        }

        $post = get_post($postId);

        return $post && self::takesComments($post) ? $postId : 0;
    }

    private static function takesComments($post)
    {
        return !in_array($post->post_type, ['attachment', 'revision', 'nav_menu_item', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation'], true);
    }

    /**
     * The same address, give or take http/https, www and a trailing slash.
     */
    private static function sameAddress($a, $b)
    {
        $plain = function ($url) {
            $url = strtolower(trim((string)$url));
            $url = preg_replace('#^https?://(www\.)?#', '', $url);

            return rtrim($url, '/');
        };

        return $plain($a) !== '' && $plain($a) === $plain($b);
    }

    /**
     * What becomes of each Disqus comment: here already, new, or left out.
     *
     * @param array $comments Each ['id', 'thread', 'parent', 'createdAt', 'name', 'username', 'message', 'deleted', 'spam'].
     * @param array $posts Thread id => post id, from findPosts().
     * @return array Disqus id => ['state' => 'here'|'new'|'skip', 'comment' => WordPress id or 0, 'why' => string].
     */
    public static function check(array $comments, array $posts)
    {
        global $wpdb;

        $comments = array_values(array_filter($comments, function ($comment) {
            return is_array($comment) && isset($comment['id']) && preg_match('/^\d+$/', (string)$comment['id']);
        }));

        $marked = self::markedCopies(array_map(function ($comment) {
            return (string)$comment['id'];
        }, $comments));

        $verdicts = [];
        $byPost = [];

        foreach ($comments as $comment) {
            $id = (string)$comment['id'];
            $postId = (int)($posts[(string)($comment['thread'] ?? '')] ?? 0);

            if (isset($marked[$id])) {
                $verdicts[$id] = ['state' => 'here', 'comment' => $marked[$id], 'why' => 'marked'];
            } elseif (!$postId) {
                $verdicts[$id] = ['state' => 'skip', 'comment' => 0, 'why' => 'no_post'];
            } else {
                $byPost[$postId][] = $comment;
            }
        }

        foreach ($byPost as $postId => $list) {
            // Copies Disqus's plugin marked are matched by their id above,
            // never by their look.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT c.comment_ID, c.comment_author, c.comment_date_gmt, c.comment_content
                FROM {$wpdb->comments} c
                WHERE c.comment_post_ID = %d AND c.comment_type IN ('comment', '')
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->commentmeta} m WHERE m.comment_id = c.comment_ID AND m.meta_key IN (%s, %s))",
                $postId, self::META_ID, self::SYNC_META
            ));

            $here = [];

            foreach ($rows as $row) {
                $here[] = [
                    'id'     => (int)$row->comment_ID,
                    'name'   => self::nameKey($row->comment_author),
                    'minute' => substr((string)$row->comment_date_gmt, 0, 16),
                    'time'   => strtotime($row->comment_date_gmt . ' UTC'),
                    'text'   => self::textKey(self::plainStored($row->comment_content)),
                ];
            }

            // Live comments claim their copies first, so a deleted duplicate
            // never takes the copy of the one that stayed.
            usort($list, function ($a, $b) {
                return (int)!empty($a['deleted']) + (int)!empty($a['spam']) <=> (int)!empty($b['deleted']) + (int)!empty($b['spam']);
            });

            $claimed = [];
            $pending = [];

            foreach ($list as $comment) {
                $time = strtotime((string)($comment['createdAt'] ?? ''));
                $pending[] = [
                    'comment' => $comment,
                    'name'    => self::nameKey($comment['name'] ?? ''),
                    'minute'  => $time ? gmdate('Y-m-d H:i', $time) : '',
                    'time'    => $time,
                    'text'    => self::textKey(self::plainDisqus((string)($comment['message'] ?? ''))),
                ];
            }

            // Strictest first: the minute and the name; then the minute and
            // mostly the same words (an account renamed since, a comment
            // edited on one side); then the name and the same words within
            // a day (a date stored in the wrong time zone).
            $rules = [
                function ($d, $w) {
                    return $d['minute'] === $w['minute'] && $d['name'] === $w['name'];
                },
                function ($d, $w) {
                    return $d['minute'] === $w['minute'] && self::similarText($d['text'], $w['text']);
                },
                function ($d, $w) {
                    return $d['name'] === $w['name'] && self::sameText($d['text'], $w['text']) && abs($d['time'] - $w['time']) <= DAY_IN_SECONDS;
                },
            ];

            foreach ($rules as $rule) {
                foreach ($pending as $key => $d) {
                    $candidates = array_filter($here, function ($w) use ($d, $rule, $claimed) {
                        return !isset($claimed[$w['id']]) && $rule($d, $w);
                    });

                    if (count($candidates) > 1) {
                        // Two by the same person in one minute: the words decide.
                        $candidates = array_filter($candidates, function ($w) use ($d) {
                            return self::sameText($d['text'], $w['text']);
                        });
                    }

                    if (count($candidates) !== 1) {
                        continue;
                    }

                    $match = reset($candidates);

                    // Two of the export for one copy: by the same person in
                    // one minute, and only one of them copied. The words
                    // decide that too, or the first takes the other's copy.
                    $rivals = array_filter($pending, function ($other, $otherKey) use ($key, $match, $rule) {
                        return $otherKey !== $key && $rule($other, $match);
                    }, ARRAY_FILTER_USE_BOTH);

                    if ($rivals && !self::sameText($d['text'], $match['text'])) {
                        continue;
                    }

                    $claimed[$match['id']] = true;
                    $verdicts[(string)$d['comment']['id']] = ['state' => 'here', 'comment' => $match['id'], 'why' => 'matched'];
                    unset($pending[$key]);
                }
            }

            foreach ($pending as $d) {
                $comment = $d['comment'];

                if (!empty($comment['deleted'])) {
                    $verdict = ['state' => 'skip', 'comment' => 0, 'why' => 'deleted'];
                } elseif (!empty($comment['spam'])) {
                    $verdict = ['state' => 'skip', 'comment' => 0, 'why' => 'spam'];
                } elseif (!$d['time']) {
                    $verdict = ['state' => 'skip', 'comment' => 0, 'why' => 'no_date'];
                } else {
                    $verdict = ['state' => 'new', 'comment' => 0, 'why' => ''];
                }

                $verdicts[(string)$comment['id']] = $verdict;
            }
        }

        return $verdicts;
    }

    /**
     * Comments already marked with one of these Disqus ids - by an earlier
     * import, or by Disqus's plugin.
     *
     * @param string[] $ids
     * @return array Disqus id => comment id.
     */
    private static function markedCopies(array $ids)
    {
        global $wpdb;

        $marked = [];

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '%s'));

            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT m.meta_value AS disqus, m.comment_id AS id
                FROM {$wpdb->commentmeta} m
                INNER JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id
                WHERE m.meta_key IN (%s, %s) AND m.meta_value IN ($in)",
                array_merge([self::META_ID, self::SYNC_META], $chunk)
            ));

            foreach ($rows as $row) {
                $marked[(string)$row->disqus] = (int)$row->id;
            }
        }

        return $marked;
    }

    /**
     * Add the comments check() calls new. Parents go in before their
     * replies; a reply whose parent was deleted on Disqus hangs from the
     * nearest comment above it that is here.
     *
     * @param array $comments As for check(), the whole of each thread.
     * @param array $posts Thread id => post id.
     * @param string $run The import these belong to.
     * @param int $userId The account the owner's comments are linked to.
     * @param string[] $usernames Disqus usernames that are that account's.
     * @param array $names Every Disqus username in the export => its name, for mentions.
     * @return array ['added' => int, 'linked' => int, 'here' => int, 'skipped' => int]
     */
    public static function import(array $comments, array $posts, $run, $userId = 0, array $usernames = [], array $names = [])
    {
        $verdicts = self::check($comments, $posts);

        if ($names) {
            self::rememberNames($names);
        }

        $byId = [];

        foreach ($comments as $comment) {
            if (is_array($comment) && isset($comment['id'], $verdicts[(string)$comment['id']])) {
                $byId[(string)$comment['id']] = $comment;
            }
        }

        $wordpressId = [];

        foreach ($verdicts as $id => $verdict) {
            if ($verdict['state'] === 'here') {
                $wordpressId[$id] = $verdict['comment'];
            }
        }

        $new = array_keys(array_filter($verdicts, function ($verdict) {
            return $verdict['state'] === 'new';
        }));

        $depth = function ($id) use ($byId) {
            $seen = [];
            $level = 0;

            while (isset($byId[$id]) && !empty($byId[$id]['parent']) && !isset($seen[$id])) {
                $seen[$id] = true;
                $id = (string)$byId[$id]['parent'];
                $level++;
            }

            return $level;
        };

        usort($new, function ($a, $b) use ($depth, $byId) {
            return [$depth($a), (string)$byId[$a]['createdAt']] <=> [$depth($b), (string)$byId[$b]['createdAt']];
        });

        $usernames = array_map('strtolower', array_filter(array_map('strval', $usernames)));
        $user = $userId ? get_userdata((int)$userId) : false;
        $added = 0;

        wp_defer_comment_counting(true);
        add_filter('wp_kses_allowed_html', [CommentFormatting::class, 'allowCodeBlocks'], 10, 2);

        try {
            foreach ($new as $id) {
                $comment = $byId[$id];
                $postId = (int)$posts[(string)$comment['thread']];
                $parent = self::parentFor($comment, $postId, $byId, $wordpressId);
                $gmt = gmdate('Y-m-d H:i:s', strtotime((string)$comment['createdAt']));
                $isOwner = $user && self::isOwners($comment, $usernames);

                $data = [
                    'comment_post_ID'      => $postId,
                    'comment_parent'       => $parent,
                    'comment_author'       => (string)($comment['name'] ?? ''),
                    'comment_author_email' => '',
                    'comment_author_url'   => '',
                    'comment_author_IP'    => '',
                    // The comment filter is skipped for anybody allowed raw
                    // HTML - which the owner running this is - so it runs here
                    // for every comment: the words are a stranger's.
                    'comment_content'      => wp_kses(self::toContent((string)($comment['message'] ?? ''), $names), 'pre_comment_content'),
                    'comment_date'         => get_date_from_gmt($gmt),
                    'comment_date_gmt'     => $gmt,
                    'comment_approved'     => 1,
                    'comment_type'         => 'comment',
                    'comment_agent'        => '',
                    'user_id'              => $isOwner ? (int)$user->ID : 0,
                ];

                $newId = (int)wp_insert_comment(wp_filter_comment(wp_slash($data)));

                if (!$newId) {
                    continue;
                }

                add_comment_meta($newId, self::META_ID, $id, true);
                add_comment_meta($newId, self::META_RUN, (string)$run, true);

                $wordpressId[$id] = $newId;
                $added++;
            }
        } finally {
            remove_filter('wp_kses_allowed_html', [CommentFormatting::class, 'allowCodeBlocks'], 10);
            wp_defer_comment_counting(false);
        }

        $linked = $user ? self::linkCopies(self::copiesToLink($verdicts, $byId, $usernames), (int)$user->ID, $run) : 0;

        if ($added || $linked) {
            self::record($run, $added, $linked, $user ? (int)$user->ID : 0);
        }

        $counts = array_count_values(array_column($verdicts, 'state'));

        return [
            'added'   => $added,
            'linked'  => $linked,
            'here'    => (int)($counts['here'] ?? 0),
            'skipped' => (int)($counts['skip'] ?? 0),
        ];
    }

    /**
     * "@some_reader:disqus" as the name Disqus showed: "@Some Reader", or
     * "@some_reader" for a username the names do not have.
     *
     * @param string $html
     * @param array $names Disqus username => name.
     * @return string
     */
    public static function mentionNames($html, array $names)
    {
        $parts = CommentFormatting::splitTags($html);

        if ($parts === null) {
            return (string)$html;
        }

        $lower = array_change_key_case($names, CASE_LOWER);
        $inCode = 0;

        foreach ($parts as $index => $part) {
            // In the text only: a name is whatever somebody called
            // themselves, and a quote in one would end a title. And not
            // inside code: there it is what somebody typed, to be copied.
            if ($index % 2) {
                if (preg_match('#^<(/?)(?:pre|code)\b#i', $part, $tag)) {
                    $inCode = max(0, $inCode + ($tag[1] === '' ? 1 : -1));
                }

                continue;
            }

            if ($inCode) {
                continue;
            }

            $parts[$index] = preg_replace_callback('#@([\w.-]+):disqus#i', function ($m) use ($lower) {
                $name = isset($lower[strtolower($m[1])]) ? trim((string)$lower[strtolower($m[1])]) : '';

                return '@' . ($name !== '' ? htmlspecialchars($name, ENT_NOQUOTES, 'UTF-8') : $m[1]);
            }, $part);
        }

        return implode('', $parts);
    }

    /**
     * Disqus's plugin copied mentions in as codes, which Disqus showed as
     * names: shown here, they would read "@some_reader:disqus" the day
     * Disqus goes. Display only - the stored comment is unchanged - with
     * the names every import kept.
     *
     * @param string $html
     * @return string
     */
    public static function showMentions($html)
    {
        static $names = null;

        if (stripos((string)$html, ':disqus') === false) {
            return $html;
        }

        if ($names === null) {
            $names = get_option(self::NAMES_OPTION, []);
            $names = is_array($names) ? $names : [];
        }

        return self::mentionNames($html, $names);
    }

    /**
     * How many copies already here have a mention code this export names
     * and no import has named yet. Those read as names once it runs.
     *
     * @param array $verdicts From check().
     * @param array $names Disqus username => name.
     * @return int
     */
    public static function mentionsToName(array $verdicts, array $names)
    {
        global $wpdb;

        $ids = [];

        foreach ($verdicts as $verdict) {
            if ($verdict['state'] === 'here') {
                $ids[] = (int)$verdict['comment'];
            }
        }

        if (!$ids || !$names) {
            return 0;
        }

        $kept = get_option(self::NAMES_OPTION, []);
        $kept = is_array($kept) ? $kept : [];
        $lower = array_change_key_case($names, CASE_LOWER);
        $count = 0;

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $contents = $wpdb->get_col(
                "SELECT comment_content FROM {$wpdb->comments} WHERE comment_ID IN (" . implode(',', $chunk) . ") AND comment_content LIKE '%:disqus%'"
            );

            foreach ($contents as $content) {
                preg_match_all('#@([\w.-]+):disqus#i', (string)$content, $m);

                foreach ($m[1] as $username) {
                    $username = strtolower($username);

                    if (isset($lower[$username]) && ($kept[$username] ?? null) !== $lower[$username]) {
                        $count++;
                        break;
                    }
                }
            }
        }

        return $count;
    }

    private static function rememberNames(array $names)
    {
        $kept = get_option(self::NAMES_OPTION, []);
        $kept = is_array($kept) ? $kept : [];
        $merged = array_merge($kept, array_change_key_case(array_filter($names, 'strlen'), CASE_LOWER));

        if ($merged !== $kept) {
            update_option(self::NAMES_OPTION, $merged, false);
        }
    }

    /**
     * Written by one of these Disqus accounts, signed in. Never an
     * anonymous comment: anybody can type a name.
     */
    private static function isOwners(array $comment, array $usernames)
    {
        $username = strtolower((string)($comment['username'] ?? ''));

        return $username !== '' && empty($comment['anonymous']) && in_array($username, array_map('strtolower', $usernames), true);
    }

    /**
     * The copies already here that these Disqus accounts wrote and that
     * may be linked: approved, a comment, no account yet.
     *
     * @param array $verdicts From check().
     * @param array $byId Disqus id => comment.
     * @param string[] $usernames
     * @return int[]
     */
    public static function copiesToLink(array $verdicts, array $byId, array $usernames)
    {
        global $wpdb;

        $ids = [];

        foreach ($verdicts as $id => $verdict) {
            if ($verdict['state'] === 'here' && isset($byId[$id]) && self::isOwners($byId[$id], $usernames)) {
                $ids[] = (int)$verdict['comment'];
            }
        }

        $eligible = [];

        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $eligible = array_merge($eligible, array_map('intval', $wpdb->get_col(
                "SELECT comment_ID FROM {$wpdb->comments} WHERE " . CommentLinker::ELIGIBLE . ' AND comment_ID IN (' . implode(',', $chunk) . ')'
            )));
        }

        return $eligible;
    }

    /**
     * The account and nothing else, as CommentLinker does it - not
     * wp_update_comment(), which runs the words through the comment filters
     * again. The update checks for no account once more.
     */
    private static function linkCopies(array $ids, $userId, $run)
    {
        global $wpdb;

        $linked = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            $wpdb->query($wpdb->prepare("UPDATE {$wpdb->comments} SET user_id = %d WHERE " . CommentLinker::ELIGIBLE . " AND comment_ID IN ($in)", $userId));

            $changed = array_map('intval', $wpdb->get_col($wpdb->prepare(
                "SELECT comment_ID FROM {$wpdb->comments} WHERE user_id = %d AND comment_ID IN ($in)", $userId
            )));

            foreach ($changed as $id) {
                add_comment_meta($id, self::META_LINKED, (string)$run, true);
            }

            $linked = array_merge($linked, $changed);
        }

        if ($linked) {
            clean_comment_cache($linked);
        }

        return count($linked);
    }

    /**
     * The WordPress comment a reply hangs from: its Disqus parent, or the
     * nearest one above that is here. 0 when none is, or when the one
     * found is on another post.
     */
    private static function parentFor(array $comment, $postId, array $byId, array $wordpressId)
    {
        $seen = [];
        $parent = (string)($comment['parent'] ?? '');

        while ($parent !== '' && !isset($seen[$parent])) {
            $seen[$parent] = true;

            if (isset($wordpressId[$parent])) {
                $found = get_comment($wordpressId[$parent]);

                return $found && (int)$found->comment_post_ID === (int)$postId ? (int)$found->comment_ID : 0;
            }

            if (!isset($byId[$parent])) {
                // From an earlier batch of the same thread.
                $marked = self::markedCopies([$parent]);

                if (isset($marked[$parent])) {
                    $found = get_comment($marked[$parent]);

                    return $found && (int)$found->comment_post_ID === (int)$postId ? (int)$found->comment_ID : 0;
                }

                return 0;
            }

            $parent = (string)($byId[$parent]['parent'] ?? '');
        }

        return 0;
    }

    private static function record($run, $added, $linked, $userId)
    {
        $history = self::history();

        foreach ($history as $index => $entry) {
            if ($entry['id'] === $run) {
                $history[$index]['count'] += $added;
                $history[$index]['linked'] = (int)($entry['linked'] ?? 0) + $linked;
                update_option(self::HISTORY_OPTION, $history, false);

                return;
            }
        }

        // Not trimmed: an import that fell off the list could no longer be
        // undone. Only imports that added or linked something and are not
        // undone yet are in it.
        array_unshift($history, ['id' => (string)$run, 'count' => $added, 'linked' => $linked, 'user_id' => (int)$userId, 'time' => time()]);
        update_option(self::HISTORY_OPTION, $history, false);
    }

    /**
     * @return array Each ['id', 'count', 'linked', 'user_id', 'time'], newest first.
     */
    public static function history()
    {
        $history = get_option(self::HISTORY_OPTION, []);

        return is_array($history) ? array_values($history) : [];
    }

    /**
     * Remove the comments one import added, and put the copies it linked
     * back to no account. Only those: a comment is removed when it carries
     * this import's mark, and a copy is unlinked only while it still has
     * the account the import gave it.
     *
     * @param string $run
     * @return array|\WP_Error ['removed' => int, 'unlinked' => int]
     */
    public static function undo($run)
    {
        global $wpdb;

        $run = (string)$run;
        $history = self::history();
        $entries = array_filter($history, function ($entry) use ($run) {
            return $entry['id'] === $run;
        });

        if ($run === '' || !$entries) {
            return new \WP_Error('no_run', __('That import is not in the list any more.', 'fluent-comments'));
        }

        $entry = reset($entries);
        $unlinked = 0;
        $linked = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT comment_id FROM {$wpdb->commentmeta} WHERE meta_key = %s AND meta_value = %s",
            self::META_LINKED, $run
        )));

        foreach (array_chunk($linked, 500) as $chunk) {
            $in = implode(',', $chunk);
            $unlinked += (int)$wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->comments} SET user_id = 0 WHERE user_id = %d AND comment_ID IN ($in)",
                (int)($entry['user_id'] ?? 0)
            ));
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->commentmeta} WHERE meta_key = %s AND meta_value = %s AND comment_id IN ($in)",
                self::META_LINKED, $run
            ));
        }

        if ($linked) {
            clean_comment_cache($linked);
        }

        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT comment_id FROM {$wpdb->commentmeta} WHERE meta_key = %s AND meta_value = %s",
            self::META_RUN, $run
        ));

        $removed = 0;

        wp_defer_comment_counting(true);

        try {
            // Replies first, so each delete leaves nothing to re-parent.
            foreach (array_reverse(array_map('intval', $ids)) as $id) {
                if (wp_delete_comment($id, true)) {
                    $removed++;
                }
            }
        } finally {
            wp_defer_comment_counting(false);
        }

        update_option(self::HISTORY_OPTION, array_values(array_filter($history, function ($entry) use ($run) {
            return $entry['id'] !== $run;
        })), false);

        return ['removed' => $removed, 'unlinked' => $unlinked];
    }

    /**
     * Disqus's HTML as a WordPress comment is stored: paragraphs as blank
     * lines, line breaks as new lines, the words still escaped. What
     * Disqus's plugin stored, with two differences. A code block stays a
     * code block (<pre><code>, as FluentComments stores one; the plugin's
     * copies lost the <pre> to the comment filter and ran the code into the
     * text). A mention is the name Disqus showed, not its "@user:disqus"
     * code: newer comments carry the name, older ones the code, which is
     * looked up in $names - every username in the export, with its name.
     * One that is not there keeps its username.
     *
     * @param string $html
     * @param array $names Disqus username => name.
     * @return string
     */
    public static function toContent($html, array $names = [])
    {
        $html = str_replace(["\r\n", "\r"], "\n", (string)$html);
        $kept = [];

        // Code blocks first, so nothing inside them is read as a paragraph,
        // a link or a mention.
        $html = preg_replace_callback('#<pre\b[^>]*>(.*?)</pre>#is', function ($m) use (&$kept) {
            $code = preg_replace('#<br\s*/?>#i', "\n", $m[1]);
            $code = trim(strip_tags($code), "\n");
            $kept[] = '<pre><code>' . $code . '</code></pre>';

            return "\n\n\x00" . (count($kept) - 1) . "\x00\n\n";
        }, $html);

        $html = preg_replace_callback('#<a\b([^>]*)>(.*?)</a>#is', function ($m) {
            return self::link($m[1], $m[2]);
        }, $html);

        $html = self::mentionNames($html, $names);

        $html = preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = preg_replace('#</?p\b[^>]*>#i', "\n\n", $html);
        $html = preg_replace('#\s*(</?blockquote\b[^>]*>)\s*#i', '$1', $html);
        $html = preg_replace('#(</blockquote>)#i', "$1\n\n", $html);
        $html = preg_replace('#(<blockquote\b[^>]*>)#i', "\n\n$1", $html);
        $html = preg_replace("#[ \t]+\n#", "\n", $html);
        $html = preg_replace("#\n{3,}#", "\n\n", $html);
        $html = trim($html, "\n");

        return preg_replace_callback("#\x00(\d+)\x00#", function ($m) use ($kept) {
            return $kept[(int)$m[1]];
        }, $html);
    }

    /**
     * A link in Disqus's HTML. A mention becomes "@Name". A link Disqus
     * routed through its own redirect gets its real address back - Disqus
     * puts it in the title, and shortens what it shows ("http://example.com/lon...").
     * A link that shows its own address is stored as the address, as
     * typed; one with words of its own stays a link.
     */
    private static function link($attributes, $text)
    {
        $attribute = function ($name) use ($attributes) {
            return preg_match('#\b' . $name . '\s*=\s*"([^"]*)"#i', $attributes, $m)
                ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8')
                : '';
        };

        $shown = trim(html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'));

        if ($attribute('data-dsq-mention') !== '') {
            return '@' . htmlspecialchars($shown, ENT_NOQUOTES, 'UTF-8');
        }

        // The title is usually the real address; sometimes it is Disqus's
        // redirect, like the href.
        $linked = $attribute('title');

        if (!preg_match('#^https?://#i', $linked)) {
            $linked = $attribute('href');
        }

        // "//imgur.com/..." takes the page's scheme; the page is gone.
        if (strpos($linked, '//') === 0) {
            $linked = 'https:' . $linked;
        }

        $url = $linked;

        if (preg_match('#^https?://disq\.us/url\?#i', $url)) {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            // The address, then ":" and Disqus's signature.
            $url = isset($query['url']) ? preg_replace('#:[\w-]{20,}$#', '', (string)$query['url']) : '';
        }

        if (!preg_match('#^https?://#i', $url)) {
            return $text;
        }

        $short = preg_replace('#(\.\.\.|…)$#u', '', $shown);
        $isAddress = function ($address) use ($short) {
            return stripos($address, $short) === 0 || stripos(preg_replace('#^https?://#i', '', $address), $short) === 0;
        };

        // The words shown are only the address, cut short - the real one or
        // the redirect: show the real one whole.
        if ($shown === '' || $short === '' || $isAddress($url) || $isAddress($linked)) {
            return htmlspecialchars($url, ENT_NOQUOTES, 'UTF-8');
        }

        return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . $text . '</a>';
    }

    /**
     * The words of a Disqus comment, for comparing: no mentions, and no web
     * addresses, which Disqus shows cut short ("http://example.com/lon...").
     */
    private static function plainDisqus($html)
    {
        $html = preg_replace('#<a\b[^>]*data-dsq-mention[^>]*>.*?</a>#is', ' ', (string)$html);
        $text = html_entity_decode(strip_tags(preg_replace('#<(br|/p|p)\b[^>]*>#i', ' ', $html)), ENT_QUOTES, 'UTF-8');

        return self::withoutAddresses($text);
    }

    /** The words of a stored comment, for comparing: no mention codes, no web addresses. */
    private static function plainStored($content)
    {
        return self::withoutAddresses(html_entity_decode(strip_tags((string)$content), ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Without web addresses or mention codes ("@some_reader:disqus"), which
     * older comments carry on both sides and newer ones on one.
     */
    private static function withoutAddresses($text)
    {
        return preg_replace('#https?://\S+|\S+(\.\.\.|…)|@[\w.-]+:disqus#iu', ' ', $text);
    }

    private static function textKey($text)
    {
        $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
        $text = (string)preg_replace('/[^\p{L}\p{N}]+/u', '', (string)$text);

        return function_exists('mb_substr') ? mb_substr($text, 0, 60, 'UTF-8') : substr($text, 0, 60);
    }

    /**
     * The same words, or one the start of the other - a comment edited on
     * one side after the copy was made. Too short to tell is not the same.
     */
    private static function sameText($a, $b)
    {
        if ($a === '' || $b === '') {
            return false;
        }

        if ($a === $b) {
            return true;
        }

        $shorter = strlen($a) < strlen($b) ? $a : $b;
        $longer = $shorter === $a ? $b : $a;

        return strlen($shorter) >= 20 && strpos($longer, $shorter) === 0;
    }

    /**
     * Mostly the same words: the same, or four in five of the same letters
     * in the same order. Only ever asked of two comments written in the
     * same minute on the same post.
     */
    private static function similarText($a, $b)
    {
        if (self::sameText($a, $b)) {
            return true;
        }

        if (strlen($a) < 20 || strlen($b) < 20) {
            return false;
        }

        similar_text($a, $b, $percent);

        return $percent >= 80;
    }

    private static function nameKey($name)
    {
        $name = html_entity_decode((string)$name, ENT_QUOTES, 'UTF-8');
        $name = preg_replace('/\s+/u', ' ', trim($name));

        return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    }
}
