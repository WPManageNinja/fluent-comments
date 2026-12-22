<?php

namespace FluentComments\App\Services;

/**
 * Reads comment threads into the shape the front end renders.
 *
 * This lives outside the REST controller so the same payload can be
 * rendered straight into the page. On a cached site that matters a lot:
 * fetching the first page over REST turns every single page view into an
 * uncached WordPress boot, because admin-ajax is never page cached.
 */
class CommentsRepository
{
    /**
     * The most comments one response will format, counting replies.
     *
     * Deliberately far above anything a real load reaches - a load is about
     * fifty comments, but takes a conversation whole, so this only binds
     * when one conversation carries a thousand replies. Raise it with
     * 'fluent_comments/max_payload_nodes' if a site genuinely needs to.
     *
     * What it trims is replies. Every top level comment in the load is
     * always returned, even once the budget is spent, so the real ceiling is
     * this plus the conversations in the load. A reply that does not fit
     * reads as a slightly shorter thread; a top level comment that did not
     * fit would read as a comment the site had deleted, which is a much
     * worse thing to do quietly.
     */
    const MAX_PAYLOAD_NODES = 1000;

    /**
     * The statuses of a comment that is not shown.
     */
    const NOT_SHOWN = ['hold', 'spam', 'trash'];

    /**
     * "Initials" in Settings › Discussion › Default Avatar: FluentComments
     * adds it to WordPress's list (CommentsHandler::addInitialsAvatar), and
     * the owner picks it there like any other default.
     */
    const INITIALS_AVATAR = 'fluent_comments_initials';

    /**
     * Comments not shown that stand in as placeholders during one
     * getPayload(): ID => true. Empty outside it, so formatComment() - the
     * visitor's own new comment - is never one.
     *
     * @var array<int, true>
     */
    private static $placeholders = [];

    /**
     * One load of threaded comments plus everything the app needs to render
     * around them.
     *
     * A load is about $perLoad comments, replies counted, as on Disqus:
     * whole conversations, newest first, until there are that many - the
     * one that crosses it comes too, so no conversation is split across two
     * loads. A page used to be fifty conversations, which on a post where
     * comments have replies was everything at once.
     *
     * Loads differ in how many conversations they hold, so the next one is
     * asked for by where this one ended (next_offset, in conversations),
     * not by a page number.
     *
     * @param int $postId
     * @param int $offset Conversations to skip: the last load's next_offset.
     * @param int|null $perLoad Comments, replies counted.
     * @param string|null $order 'newest' or 'oldest' first, by
     *                           conversation; anything else is the owner's
     *                           default. Replies in a conversation always
     *                           read oldest first, as a conversation does.
     * @return array
     */
    public static function getPayload($postId, $offset = 0, $perLoad = null, $order = null)
    {
        $order = in_array($order, ['newest', 'oldest'], true) ? $order : Helper::getDefaultOrder();

        $postId = (int)$postId;

        // A number asked for is held to 1-100; none is the owner's setting,
        // which can be everything at once.
        $perLoad = (int)$perLoad;
        if ($perLoad < 1 || $perLoad > 100) {
            $perLoad = Helper::getPerPage();
        }

        $offset = max(0, (int)$offset);

        $baseArgs = [
            'post_id' => $postId,
            'status'  => 'approve',
            'type'    => 'comment',
        ];

        // A comment that is not shown (held, spam, trash) used to take every
        // approved reply under it out of the page with it. When there are
        // such replies, the comment stands in as a placeholder - its ID and
        // nothing else - so the list asks for those statuses too, and keeps
        // every other comment that is not shown off the top level.
        // Everywhere else approvedChildren() leaves them out.
        self::$placeholders = self::placeholdersFor($postId);

        $listArgs = $baseArgs;
        if (self::$placeholders) {
            $listArgs['status'] = array_merge(['approve'], self::NOT_SHOWN);

            $skip = array_diff(
                array_map('intval', get_comments(array_merge($baseArgs, [
                    'status' => self::NOT_SHOWN,
                    'parent' => 0,
                    'fields' => 'ids',
                ]))),
                array_keys(self::$placeholders)
            );
            if ($skip) {
                $listArgs['comment__not_in'] = array_values($skip);
            }
        }

        try {
            return self::buildPayload($postId, $offset, $perLoad, $order, $baseArgs, $listArgs);
        } finally {
            self::$placeholders = [];
        }
    }

    /**
     * @param int $postId
     * @param int $offset
     * @param int $perLoad
     * @param string $order 'newest' or 'oldest'.
     * @param array $baseArgs Approved comments on the post.
     * @param array $listArgs What the list shows: $baseArgs, plus the
     *                        comments standing in as placeholders.
     * @return array
     */
    private static function buildPayload($postId, $offset, $perLoad, $order, array $baseArgs, array $listArgs)
    {
        $direction = $order === 'oldest' ? 'ASC' : 'DESC';

        $topLevelCount = (int)get_comments(array_merge($listArgs, [
            'parent' => 0,
            'count'  => true,
        ]));

        // 'hierarchical' => 'threaded' paginates the top level comments and
        // pre-populates every descendant in one go, so get_children() below
        // does not hit the database again.
        $comments = get_comments(array_merge($listArgs, [
            'parent'       => 0,
            'hierarchical' => 'threaded',
            // By date: IDs are only in date order for comments typed into
            // this site, not for imported ones. The ID breaks a tie.
            'orderby'      => [
                'comment_date_gmt' => $direction,
                'comment_ID'       => $direction,
            ],
            // Every conversation is at least one comment, so a load never
            // needs more than $perLoad of them.
            'number'       => $perLoad,
            'offset'       => $offset,
        ]));

        // One budget for the whole page, not one per top level comment.
        // 'threaded' above already pulled every descendant out of the
        // database, so this does not save the query - what it bounds is the
        // per node formatting (an avatar URL, the comment_text filters, a
        // human readable date) and the size of the JSON that comes back. A
        // single post with a runaway thread is otherwise an uncached request
        // that formats tens of thousands of nodes.
        //
        // The ceiling is set where no real page of comments reaches it. It
        // is a safety valve, not pagination: nobody legitimate should ever
        // see 'truncated' come back true.
        $budget = (int)apply_filters('fluent_comments/max_payload_nodes', self::MAX_PAYLOAD_NODES);
        $maxDepth = Helper::getMaxDepth();

        $formatted = [];
        $shown = 0;
        $taken = 0;
        foreach ($comments as $comment) {
            if ($shown >= $perLoad) {
                break;
            }

            // A list, not one node: with threading off (a depth of 1) a
            // thread stored while it was on lists its replies after its
            // first comment, at the top level.
            foreach (self::formatThread($comment, 1, $budget, $maxDepth) as $node) {
                $formatted[] = $node;
                $shown += self::countNodes($node);
            }
            $taken++;
        }

        return [
            'comments'      => $formatted,
            'truncated'     => $budget <= 0,
            'count'         => (int)get_comments(array_merge($baseArgs, ['count' => true])),
            'per_page'      => $perLoad,
            'offset'        => $offset,
            'next_offset'   => $offset + $taken,
            'has_more'      => ($offset + $taken) < $topLevelCount,
            'order'         => $order,
            'comments_open' => (bool)comments_open($postId),
            'max_depth'     => $maxDepth,
        ];
    }

    /**
     * How many comments the section says the post has: approved comments,
     * not pingbacks or trackbacks, which it does not show. The theme is
     * given this number too (CommentsHandler::countShownComments()).
     *
     * @param int $postId
     * @return int
     */
    public static function countShown($postId)
    {
        return (int)get_comments([
            'post_id' => (int)$postId,
            'status'  => 'approve',
            'type'    => 'comment',
            'count'   => true,
        ]);
    }

    /**
     * What a page needs when its comments load later, as a reader gets near
     * them (the default): the count for the title and how the first load
     * will be asked for. No comment is read or formatted.
     *
     * @param int $postId
     * @return array
     */
    public static function getSummary($postId)
    {
        $postId = (int)$postId;

        return [
            'comments'      => [],
            'deferred'      => true,
            'truncated'     => false,
            'count'         => self::countShown($postId),
            'per_page'      => Helper::getPerPage(),
            'offset'        => 0,
            'next_offset'   => 0,
            'has_more'      => false,
            'order'         => Helper::getDefaultOrder(),
            'comments_open' => (bool)comments_open($postId),
            'max_depth'     => Helper::getMaxDepth(),
        ];
    }

    /**
     * Comments on the post that are not shown but have an approved reply
     * somewhere under them, so stand in as placeholders. Nearly always
     * none, at the cost of one query: the post's comments that are not
     * shown, by ID.
     *
     * @param int $postId
     * @return array<int, true>
     */
    private static function placeholdersFor($postId)
    {
        $notShown = get_comments([
            'post_id' => $postId,
            'status'  => self::NOT_SHOWN,
            'type'    => 'comment',
            'fields'  => 'ids',
        ]);

        if (!$notShown) {
            return [];
        }

        $replies = get_comments([
            'post_id'    => $postId,
            'status'     => 'approve',
            'type'       => 'comment',
            'parent__in' => $notShown,
        ]);

        $notShown = array_flip(array_map('intval', $notShown));
        $placeholders = [];

        foreach ($replies as $reply) {
            // Up through every comment not shown above the reply, so one
            // held under another still leads to it.
            $id = (int)$reply->comment_parent;
            while ($id && isset($notShown[$id]) && !isset($placeholders[$id])) {
                $placeholders[$id] = true;
                $parent = get_comment($id);
                $id = $parent ? (int)$parent->comment_parent : 0;
            }
        }

        return $placeholders;
    }

    /**
     * @param \WP_Comment $comment
     * @return bool
     */
    private static function isPlaceholder($comment)
    {
        return isset(self::$placeholders[(int)$comment->comment_ID]);
    }

    /**
     * @param array $node
     * @return int The comment and every reply under it.
     */
    private static function countNodes(array $node)
    {
        $total = 1;

        foreach ($node['children'] as $child) {
            $total += self::countNodes($child);
        }

        return $total;
    }

    /**
     * @param \WP_Comment $comment
     * @param int $depth
     * @return array
     */
    /**
     * Whether the owner chose Initials as the Default Avatar.
     *
     * @return bool
     */
    public static function drawsInitials()
    {
        return get_option('avatar_default', 'mystery') === self::INITIALS_AVATAR;
    }

    /**
     * A person's initials, and the turn of the accent colour that is theirs.
     *
     * First and last word's first letter or digit ("Lena Park" LP, a
     * username like lena_park the same, "MAGNUS" M); none at all is an
     * empty circle in their colour. The hue is the name's, so one person is
     * one colour wherever they comment; the stylesheet turns the accent by
     * it, which keeps every colour in the theme's family, light or dark.
     *
     * @param string $name
     * @return array{text: string, hue: int}
     */
    public static function monogram($name)
    {
        $name = trim((string)$name);
        $words = preg_split('/[\s._\-]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = [];

        foreach ($words as $word) {
            if (preg_match('/[\p{L}\p{N}]/u', $word, $match)) {
                $letters[] = $match[0];
            }
        }

        $text = $letters ? $letters[0] . (count($letters) > 1 ? end($letters) : '') : '';

        // WordPress runs without mbstring. Without it a letter beyond A to Z
        // stays as typed, and one person is still one colour.
        $hasMbstring = function_exists('mb_strtoupper') && function_exists('mb_strtolower');

        return [
            'text' => $hasMbstring ? mb_strtoupper($text, 'UTF-8') : strtoupper($text),
            'hue'  => crc32($hasMbstring ? mb_strtolower($name, 'UTF-8') : strtolower($name)) % 360,
        ];
    }

    /**
     * The photo for a comment. With Initials chosen, Gravatar is asked for a
     * transparent image where there is no photo (d=blank), so the initials
     * under it show; and a comment with no account and no address - an
     * imported one - asks nobody, since there is nothing to look up.
     *
     * @param \WP_Comment $comment
     * @return string
     */
    private static function avatarFor($comment)
    {
        if (!self::drawsInitials()) {
            return get_avatar_url($comment);
        }

        if (!(int)$comment->user_id && !is_email($comment->comment_author_email)) {
            return '';
        }

        return get_avatar_url($comment, ['default' => 'blank']);
    }

    public static function formatComment($comment, $depth = 1)
    {
        $budget = (int)apply_filters('fluent_comments/max_payload_nodes', self::MAX_PAYLOAD_NODES);

        $nodes = self::formatThread($comment, $depth, $budget, Helper::getMaxDepth());

        return $nodes[0];
    }

    /**
     * A comment and its replies, indented no deeper than $maxDepth.
     *
     * The thread depth setting used to hide the Reply link and nothing
     * else: every stored level was still indented, so a thread imported
     * from somewhere that never capped it (Disqus) came out a dozen levels
     * deep and unreadably narrow. Like core's walker, a comment at the last
     * level holds no replies of its own; they follow it as siblings, in
     * thread order, and each one that moved up names the comment it
     * answers in reply_to - otherwise flattening hides who said what to
     * whom.
     *
     * @param \WP_Comment $comment
     * @param int $depth
     * @param int $budget How many more nodes may be formatted, shared by
     *                    reference across the whole page.
     * @param int $maxDepth
     * @return array[] This comment first, then anything flattened after it.
     */
    private static function formatThread($comment, $depth, &$budget, $maxDepth)
    {
        $node = self::formatNode($comment, $depth, $budget);

        if ($depth < $maxDepth) {
            foreach (self::approvedChildren($comment) as $child) {
                if ($budget <= 0) {
                    break;
                }

                foreach (self::formatThread($child, $depth + 1, $budget, $maxDepth) as $childNode) {
                    $node['children'][] = $childNode;
                }
            }

            return [$node];
        }

        $nodes = [$node];
        self::flattenReplies($comment, $depth, $budget, $nodes);

        return $nodes;
    }

    /**
     * Every reply under $comment, depth first, as siblings at $depth.
     *
     * @param \WP_Comment $comment
     * @param int $depth
     * @param int $budget
     * @param array[] $nodes Appended to.
     * @return void
     */
    private static function flattenReplies($comment, $depth, &$budget, array &$nodes)
    {
        foreach (self::approvedChildren($comment) as $child) {
            if ($budget <= 0) {
                return;
            }

            $childNode = self::formatNode($child, $depth, $budget);
            // Never the name of a comment that is not shown.
            $childNode['reply_to'] = self::isPlaceholder($comment) ? null : $comment->comment_author;
            $nodes[] = $childNode;

            self::flattenReplies($child, $depth, $budget, $nodes);
        }
    }

    /**
     * @param \WP_Comment $comment
     * @return \WP_Comment[]
     */
    private static function approvedChildren($comment)
    {
        $children = $comment->get_children([
            'status' => 'approve',
        ]);

        if (!$children) {
            return [];
        }

        // Filled in by the threaded query, which asks for comments not shown
        // as well when a placeholder is needed. Keep those that are one.
        $children = array_filter($children, function ($child) {
            return '1' === (string)$child->comment_approved || self::isPlaceholder($child);
        });

        // Oldest first, by date rather than ID, for the same reason as the
        // top level: an import writes IDs in its own order.
        usort($children, function ($a, $b) {
            $byDate = strcmp((string)$a->comment_date_gmt, (string)$b->comment_date_gmt);

            return $byDate ?: (int)$a->comment_ID - (int)$b->comment_ID;
        });

        return $children;
    }

    /**
     * Core's rule for its bypostauthor class: the comment's user account is
     * the post's author. Never the name or the email, which a guest types.
     *
     * @param \WP_Comment $comment
     * @return bool
     */
    private static function isByPostAuthor($comment)
    {
        $userId = (int)$comment->user_id;

        if (!$userId) {
            return false;
        }

        $post = get_post($comment->comment_post_ID);

        return $post && (int)$post->post_author === $userId;
    }

    /**
     * One comment, without its replies.
     *
     * @param \WP_Comment $comment
     * @param int $depth
     * @param int $budget
     * @return array
     */
    private static function formatNode($comment, $depth, &$budget)
    {
        $budget--;

        // A comment that is not shown, standing in for the replies under
        // it: where it was, and nothing about it - not who wrote it, what it
        // said, their avatar or when.
        if (self::isPlaceholder($comment)) {
            return [
                'ID'             => (int)$comment->comment_ID,
                'parent_id'      => (int)$comment->comment_parent,
                'depth'          => $depth,
                'hidden'         => true,
                'avatar'         => '',
                'human_date'     => '',
                'author'         => '',
                'content'        => '',
                'date'           => '',
                'full_date'      => '',
                'unapproved'     => false,
                'reply_to'       => null,
                'by_post_author' => false,
                'monogram'       => null,
                'children'       => [],
            ];
        }

        return [
            'ID'         => (int)$comment->comment_ID,
            'parent_id'  => (int)$comment->comment_parent,
            'depth'      => $depth,
            'avatar'     => self::avatarFor($comment),
            'monogram'   => self::drawsInitials() ? self::monogram($comment->comment_author) : null,
            'human_date' => sprintf(
            /* translators: %s: human readable time difference, e.g. "3 days". */
                __('%s ago', 'fluent-comments'),
                human_time_diff(strtotime($comment->comment_date_gmt))
            ),
            'author'     => $comment->comment_author,
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
            'content'    => apply_filters('comment_text', $comment->comment_content, $comment),
            'date'       => $comment->comment_date_gmt,
            // On hover over the time, which is the comment's link. The
            // site's own formats and time zone: the same for every visitor.
            'full_date'  => sprintf(
            /* translators: 1: a date, 2: a time, each in the site's own format. */
                __('%1$s at %2$s', 'fluent-comments'),
                mysql2date(get_option('date_format'), $comment->comment_date),
                mysql2date(get_option('time_format'), $comment->comment_date)
            ),
            'unapproved' => '1' !== (string)$comment->comment_approved,
            // Set only on a reply listed above the depth it was stored at.
            'reply_to'   => null,
            'by_post_author' => self::isByPostAuthor($comment),
            'children'   => [],
        ];
    }
}
