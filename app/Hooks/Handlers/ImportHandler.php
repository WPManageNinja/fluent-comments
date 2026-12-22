<?php

namespace FluentComments\App\Hooks\Handlers;

defined('ABSPATH') or die;

use FluentComments\App\Services\DisqusImport;
use FluentComments\App\Services\Helper;

/**
 * Import › Disqus. The rules live in DisqusImport; this is the admin side.
 * Admin only, like every `fluent-comments-admin-` action: nonce plus
 * manage_options.
 *
 * The browser reads the export and sends it a few whole threads at a time,
 * as one JSON field: a form field per value would pass PHP's
 * max_input_vars (1,000 by default) within a few dozen comments and be cut
 * off without a word.
 */
class ImportHandler
{
    public function register()
    {
        add_action('wp_ajax_fluent-comments-admin-import-start', [$this, 'start']);
        add_action('wp_ajax_fluent-comments-admin-import-check', [$this, 'check']);
        add_action('wp_ajax_fluent-comments-admin-import-run', [$this, 'run']);
        add_action('wp_ajax_fluent-comments-admin-import-undo', [$this, 'undo']);
    }

    public function start()
    {
        Helper::verifyAdminAjax();

        $user = wp_get_current_user();

        wp_send_json([
            'host'    => strtolower(preg_replace('#^www\.#i', '', (string)wp_parse_url(home_url('/'), PHP_URL_HOST))),
            'user'    => ['id' => (int)$user->ID, 'name' => $user->display_name],
            'history' => $this->history(),
        ], 200);
    }

    /**
     * The dry run: nothing is written.
     */
    public function check()
    {
        Helper::verifyAdminAjax();

        $batch = $this->batch();
        $posts = DisqusImport::findPosts($batch['threads']);
        $verdicts = DisqusImport::check($batch['comments'], $posts);
        $threads = [];
        $byId = [];

        foreach ($batch['threads'] as $thread) {
            $threads[(string)$thread['id']] = $thread;
        }

        foreach ($batch['comments'] as $comment) {
            $byId[(string)$comment['id']] = $comment;
        }

        $new = [];
        $lost = [];
        $counts = ['here' => 0, 'new' => 0, 'deleted' => 0, 'spam' => 0, 'no_post' => 0, 'no_date' => 0];

        foreach ($batch['comments'] as $comment) {
            $verdict = $verdicts[(string)$comment['id']] ?? null;

            if (!$verdict) {
                continue;
            }

            $counts[$verdict['state'] === 'skip' ? $verdict['why'] : $verdict['state']]++;

            if ($verdict['state'] === 'new') {
                $postId = (int)$posts[(string)$comment['thread']];
                $new[] = [
                    'id'       => (string)$comment['id'],
                    'post'     => html_entity_decode(get_the_title($postId), ENT_QUOTES, 'UTF-8'),
                    'link'     => get_permalink($postId),
                    'date'     => (string)$comment['createdAt'],
                    'name'     => (string)$comment['name'],
                    'username' => !empty($comment['anonymous']) ? '' : (string)$comment['username'],
                    'reply'    => !empty($comment['parent']),
                    // Plain text for the screen, which prints it as text: the
                    // stored form keeps its entities, and "&amp;" would show.
                    'excerpt'  => html_entity_decode(wp_trim_words(wp_strip_all_tags(DisqusImport::toContent((string)$comment['message'], $batch['names'])), 24, '…'), ENT_QUOTES, 'UTF-8'),
                ];
            } elseif ($verdict['why'] === 'no_post') {
                $thread = $threads[(string)$comment['thread']] ?? [];
                $key = (string)$comment['thread'];

                if (empty($comment['deleted']) && empty($comment['spam'])) {
                    if (!isset($lost[$key])) {
                        $lost[$key] = [
                            'title'    => html_entity_decode((string)($thread['title'] ?? ''), ENT_QUOTES, 'UTF-8'),
                            'link'     => (string)($thread['link'] ?? ''),
                            'comments' => 0,
                        ];
                    }

                    $lost[$key]['comments']++;
                }
            }
        }

        $counts['link'] = count(DisqusImport::copiesToLink($verdicts, $byId, $batch['usernames']));
        $counts['mentions'] = DisqusImport::mentionsToName($verdicts, $batch['names']);

        wp_send_json([
            'counts' => $counts,
            'new'    => $new,
            'lost'   => array_values($lost),
        ], 200);
    }

    public function run()
    {
        Helper::verifyAdminAjax();

        $run = isset($_POST['run']) ? sanitize_key(wp_unslash($_POST['run'])) : '';

        if (!preg_match('/^[a-f0-9]{12}$/', $run)) {
            wp_send_json(['message' => __('This import has no id. Reload the page and try again.', 'fluent-comments')], 422);
        }

        $batch = $this->batch();

        $result = DisqusImport::import(
            $batch['comments'],
            DisqusImport::findPosts($batch['threads']),
            $run,
            get_current_user_id(),
            $batch['usernames'],
            $batch['names']
        );

        $result['history'] = $this->history();

        wp_send_json($result, 200);
    }

    public function undo()
    {
        Helper::verifyAdminAjax();

        $undone = DisqusImport::undo(isset($_POST['run']) ? sanitize_key(wp_unslash($_POST['run'])) : '');

        if (is_wp_error($undone)) {
            wp_send_json(['message' => $undone->get_error_message()], 422);
        }

        /* translators: %s: number of comments */
        $message = sprintf(_n('%s imported comment removed.', '%s imported comments removed.', $undone['removed'], 'fluent-comments'), number_format_i18n($undone['removed']));

        if ($undone['unlinked']) {
            /* translators: %s: number of comments */
            $message .= ' ' . sprintf(_n('%s comment no longer linked to an account.', '%s comments no longer linked to an account.', $undone['unlinked'], 'fluent-comments'), number_format_i18n($undone['unlinked']));
        }

        wp_send_json([
            'message' => $message,
            'history' => $this->history(),
        ], 200);
    }

    /**
     * The batch the browser sent, with only the fields that are used, each
     * the type it should be. The comment's words are kept as sent: they are
     * filtered when they are written, by wp_kses() on the comment rules.
     */
    private function batch()
    {
        $raw = isset($_POST['payload']) ? json_decode(wp_unslash($_POST['payload']), true) : null;

        if (!is_array($raw)) {
            wp_send_json(['message' => __('The comments did not arrive. Try again.', 'fluent-comments')], 422);
        }

        $id = function ($value) {
            $value = (string)$value;

            return preg_match('/^\d{1,20}$/', $value) ? $value : '';
        };

        $threads = [];

        foreach ((array)($raw['threads'] ?? []) as $thread) {
            if (is_array($thread) && $id($thread['id'] ?? '') !== '') {
                $threads[] = [
                    'id'         => $id($thread['id']),
                    'identifier' => sanitize_text_field((string)($thread['identifier'] ?? '')),
                    'link'       => esc_url_raw((string)($thread['link'] ?? '')),
                    'title'      => sanitize_text_field((string)($thread['title'] ?? '')),
                ];
            }
        }

        $comments = [];

        foreach ((array)($raw['comments'] ?? []) as $comment) {
            if (!is_array($comment) || $id($comment['id'] ?? '') === '') {
                continue;
            }

            $comments[] = [
                'id'        => $id($comment['id']),
                'thread'    => $id($comment['thread'] ?? ''),
                'parent'    => $id($comment['parent'] ?? ''),
                'createdAt' => sanitize_text_field((string)($comment['createdAt'] ?? '')),
                'name'      => sanitize_text_field((string)($comment['name'] ?? '')),
                'username'  => sanitize_user((string)($comment['username'] ?? ''), true),
                'anonymous' => !empty($comment['anonymous']),
                'message'   => (string)($comment['message'] ?? ''),
                'deleted'   => !empty($comment['deleted']),
                'spam'      => !empty($comment['spam']),
            ];
        }

        $names = [];

        foreach ((array)($raw['names'] ?? []) as $username => $name) {
            $names[sanitize_user((string)$username, true)] = sanitize_text_field((string)$name);
        }

        return [
            'threads'   => $threads,
            'comments'  => $comments,
            'names'     => $names,
            'usernames' => array_map(function ($username) {
                return sanitize_user((string)$username, true);
            }, array_values((array)($raw['usernames'] ?? []))),
        ];
    }

    private function history()
    {
        return array_map(function ($entry) {
            $entry['date'] = wp_date(get_option('date_format') . ' ' . get_option('time_format'), $entry['time']);

            return $entry;
        }, DisqusImport::history());
    }
}
