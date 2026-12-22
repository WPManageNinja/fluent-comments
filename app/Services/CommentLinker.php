<?php

namespace FluentComments\App\Services;

defined('ABSPATH') or die;

/**
 * Links past comments to a user account.
 *
 * Disqus copies every comment into WordPress with no account - its sync
 * never sets user_id, the site owner's own comments included. The Disqus
 * import (DisqusImport) links those by Disqus username, under ELIGIBLE
 * below; linking by address, the rest of this class, is not used by any
 * screen now. There was a Tools tab for it; it went, because the problem
 * starts with Disqus and belongs where Disqus comments come in.
 *
 * A comment written without signing in has user_id 0 and carries only the
 * name and email typed with it. A site coming off Disqus has years of the
 * owner's own comments like that - synced into WordPress with an address and
 * no account - so they show the old address's avatar and never the Author
 * badge, which goes by user_id alone. Never by email: anyone can type one,
 * which is also why this is a tool an owner runs and not something the
 * plugin does by itself.
 *
 * What it will touch is deliberately narrow:
 * - comments with no account (user_id 0) - it never moves one between accounts;
 * - approved ones only: somebody looked at those. A comment still held for
 *   review, or in spam or trash, could be anyone typing the address;
 * - comments only, not pingbacks or trackbacks;
 * - user_id and nothing else. Not wp_update_comment(), which runs the content
 *   through the comment filters again and fires the edit hooks.
 * Every comment it changes is marked with the batch, so Undo puts back
 * exactly those.
 */
class CommentLinker
{
    const META_KEY = '_fluent_comments_linked';

    const HISTORY_OPTION = '_fluent_comments_link_history';

    const HISTORY_SIZE = 20;

    const CHUNK = 500;

    /**
     * Comments that may be linked: no account, approved, a comment rather
     * than a pingback. `''` is a comment from before WordPress 5.5.
     */
    const ELIGIBLE = "user_id = 0 AND comment_approved = '1' AND comment_type IN ('comment', '')";

    /**
     * @param array $emails As typed: any case, spaces around, repeats.
     * @return string[] Valid addresses, lower case, each once.
     */
    public static function normaliseEmails($emails)
    {
        $clean = [];

        foreach ((array) $emails as $email) {
            $email = strtolower(trim((string) $email));

            if ($email !== '' && is_email($email) && !in_array($email, $clean, true)) {
                $clean[] = $email;
            }
        }

        return $clean;
    }

    /**
     * What linking these addresses would touch, one row per address and the
     * name typed with it - so a stranger who once used the owner's address
     * shows up as a row of their own and can be left out.
     *
     * @param string[] $emails
     * @return array[] email, name, count, first, last (comment dates)
     */
    public static function preview($emails)
    {
        global $wpdb;

        $emails = self::normaliseEmails($emails);

        if (!$emails) {
            return [];
        }

        $in = implode(', ', array_fill(0, count($emails), '%s'));

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT comment_author_email AS email, comment_author AS name, COUNT(*) AS n,
                    MIN(comment_date) AS first, MAX(comment_date) AS last
             FROM {$wpdb->comments}
             WHERE " . self::ELIGIBLE . " AND comment_author_email IN ($in)
             GROUP BY comment_author_email, comment_author
             ORDER BY n DESC",
            $emails
        ));

        return array_map(function ($row) {
            return [
                'email' => strtolower($row->email),
                'name'  => (string) $row->name,
                'count' => (int) $row->n,
                'first' => $row->first,
                'last'  => $row->last,
            ];
        }, (array) $rows);
    }

    /**
     * Addresses the account's own name was typed with on comments that have
     * no account: the owner rarely remembers which old address Disqus synced.
     * Only offered, never added - the owner says which are theirs.
     *
     * @param \WP_User $user
     * @param string[] $known Addresses already listed, left out.
     * @return array[] email, count
     */
    public static function suggest($user, $known = [])
    {
        global $wpdb;

        $names = array_values(array_unique(array_filter([
            trim((string) $user->display_name),
            trim(trim((string) $user->first_name) . ' ' . trim((string) $user->last_name)),
            trim((string) $user->nickname),
        ], 'strlen')));

        if (!$names) {
            return [];
        }

        $in = implode(', ', array_fill(0, count($names), '%s'));

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT comment_author_email AS email, COUNT(*) AS n
             FROM {$wpdb->comments}
             WHERE " . self::ELIGIBLE . " AND comment_author IN ($in) AND comment_author_email <> ''
             GROUP BY comment_author_email
             ORDER BY n DESC
             LIMIT 10",
            $names
        ));

        $known = self::normaliseEmails($known);
        $suggestions = [];

        foreach ((array) $rows as $row) {
            $email = strtolower($row->email);

            if (!in_array($email, $known, true)) {
                $suggestions[] = ['email' => $email, 'count' => (int) $row->n];
            }
        }

        return $suggestions;
    }

    /**
     * Link the comments of the chosen rows (address + name, as preview()
     * gave them) to the account.
     *
     * @param int     $userId
     * @param array[] $groups Each with email and name.
     * @return array|\WP_Error The history entry, with its count.
     */
    public static function link($userId, $groups)
    {
        global $wpdb;

        $user = get_userdata((int) $userId);

        if (!$user) {
            return new \WP_Error('no_user', __('That account does not exist.', 'fluent-comments'));
        }

        $ids = [];
        $emails = [];

        foreach ((array) $groups as $group) {
            $email = self::normaliseEmails([isset($group['email']) ? $group['email'] : '']);

            if (!$email || !isset($group['name'])) {
                continue;
            }

            $emails[] = $email[0];

            $ids = array_merge($ids, (array) $wpdb->get_col($wpdb->prepare(
                "SELECT comment_ID FROM {$wpdb->comments}
                 WHERE " . self::ELIGIBLE . " AND comment_author_email = %s AND comment_author = %s",
                $email[0],
                (string) $group['name']
            )));
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));

        if (!$ids) {
            return new \WP_Error('nothing', __('No comments without an account match these addresses.', 'fluent-comments'));
        }

        $batch = substr(md5(uniqid((string) $userId, true)), 0, 12);
        $linked = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $in = implode(',', $chunk);

            // user_id = 0 again: one linked by someone else since the
            // select stays theirs.
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->comments} SET user_id = %d WHERE user_id = 0 AND comment_ID IN ($in)",
                $user->ID
            ));

            $changed = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                "SELECT comment_ID FROM {$wpdb->comments} WHERE user_id = %d AND comment_ID IN ($in)",
                $user->ID
            )));

            if ($changed) {
                $values = [];

                foreach ($changed as $id) {
                    $values[] = $wpdb->prepare('(%d, %s, %s)', $id, self::META_KEY, $batch);
                }

                $wpdb->query("INSERT INTO {$wpdb->commentmeta} (comment_id, meta_key, meta_value) VALUES " . implode(', ', $values));
                $linked = array_merge($linked, $changed);
            }
        }

        clean_comment_cache($linked);

        $entry = [
            'id'      => $batch,
            'user_id' => (int) $user->ID,
            'user'    => $user->display_name,
            'emails'  => array_values(array_unique($emails)),
            'count'   => count($linked),
            'time'    => time(),
        ];

        $history = self::history();
        array_unshift($history, $entry);
        update_option(self::HISTORY_OPTION, array_slice($history, 0, self::HISTORY_SIZE), false);

        return $entry;
    }

    /**
     * Put a batch back: its comments return to no account, unless one has
     * since been moved to another account, which is left where it is.
     *
     * @param string $batch
     * @return int|\WP_Error How many went back.
     */
    public static function undo($batch)
    {
        global $wpdb;

        $entry = null;

        foreach (self::history() as $item) {
            if ($item['id'] === $batch) {
                $entry = $item;
            }
        }

        if (!$entry) {
            return new \WP_Error('no_batch', __('That link has already been undone.', 'fluent-comments'));
        }

        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT comment_id FROM {$wpdb->commentmeta} WHERE meta_key = %s AND meta_value = %s",
            self::META_KEY,
            $batch
        )));

        $restored = 0;

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $restored += (int) $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->comments} SET user_id = 0 WHERE user_id = %d AND comment_ID IN (" . implode(',', $chunk) . ')',
                $entry['user_id']
            ));
        }

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->commentmeta} WHERE meta_key = %s AND meta_value = %s",
            self::META_KEY,
            $batch
        ));

        clean_comment_cache($ids);

        update_option(self::HISTORY_OPTION, array_values(array_filter(self::history(), function ($item) use ($batch) {
            return $item['id'] !== $batch;
        })), false);

        return $restored;
    }

    /**
     * @return array[] Newest first.
     */
    public static function history()
    {
        $history = get_option(self::HISTORY_OPTION, []);

        return is_array($history) ? array_values($history) : [];
    }
}
