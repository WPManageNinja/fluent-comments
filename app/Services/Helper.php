<?php

namespace FluentComments\App\Services;

use FluentComments\App\Helpers\Arr;

class Helper
{
    public static function getCommentSettings()
    {
        $defaults = self::getDefaultSettings();

        $settings = get_option('_fluent_comments_settings', []);

        if (!is_array($settings) || empty($settings)) {
            return $defaults;
        }

        return wp_parse_args($settings, $defaults);
    }

    /**
     * @return array
     */
    public static function getDefaultSettings()
    {
        return [
            'post_types'                => ['post'],
            'reject_native_comments'    => 'yes',
            'email_on_comment_approval' => 'no',
            'email_on_reply'            => 'no',
            'email_to_author'           => 'no',
            // Off: the section is as wide as the theme makes it. On: it is
            // brought in to the column the post's text is in.
            'match_post_width'          => 'no',
            'fold_long_comments'        => 'yes',
            // Off: comments load when a reader gets near them. On: the
            // first load is part of the page, for search engines.
            'comments_in_page'          => 'no',
            // On: about comments_per_load at a time, with Load more. Off:
            // all at once, up to CommentsRepository::MAX_PAYLOAD_NODES.
            'paginate_comments'         => 'yes',
            'comments_per_load'         => self::COMMENTS_PER_LOAD,
            // Readers can switch; this is how the list starts.
            'default_order'             => 'newest'
        ];
    }

    /**
     * Whether the site owner has ever saved the settings screen.
     *
     * There is no activation hook, so a fresh install has no option row and
     * getCommentSettings() quietly serves the defaults - which already put
     * FluentComments in charge of `post` with native rejection on. That is a
     * live plugin nobody has looked at yet, so the state of the row is what
     * the setup notice keys on.
     *
     * The test is a key the settings screen writes, not merely a non-empty
     * row, because the Emails list writes this option too - one key at a
     * time, through EmailService::setEnabled(). Materialising the row by
     * flipping an email switch would otherwise retire a notice about post
     * types and native rejection that the owner had never read.
     *
     * The two keys below are the ones setEnabled() can never write, and both
     * 2.0.0 and 2.1.0 write them on every save, so an install that was
     * already configured stays configured across the upgrade.
     *
     * @return bool
     */
    public static function isConfigured()
    {
        $settings = get_option('_fluent_comments_settings', null);

        if (!is_array($settings) || empty($settings)) {
            return false;
        }

        foreach (['post_types', 'reject_native_comments'] as $key) {
            if (array_key_exists($key, $settings)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function getSetting($key, $default = null)
    {
        return Arr::get(self::getCommentSettings(), $key, $default);
    }

    public static function isFluentCommentsPostType($postType)
    {
        return in_array($postType, Arr::get(self::getCommentSettings(), 'post_types', []), true);
    }

    /**
     * Whether the active theme is a block (full site editing) theme.
     *
     * @return bool
     */
    public static function isBlockTheme()
    {
        if (function_exists('wp_is_block_theme')) {
            return (bool)wp_is_block_theme();
        }

        if (function_exists('gutenberg_is_fse_theme')) {
            return (bool)gutenberg_is_fse_theme();
        }

        return false;
    }

    /**
     * Whether the plugin puts its own section on this post by itself.
     *
     * Yes for every enabled post type, whatever the theme: a classic theme
     * has its comments template swapped, a block theme has WordPress's
     * Comments block drawn as our section (CommentsHandler). The filter is
     * the way out for a site that wants to place it by hand. This governs
     * rendering only: whether native submissions are rejected is a separate
     * question, answered by willRejectNativeComments().
     *
     * @param \WP_Post|int|null $post
     * @return bool
     */
    public static function isHandlingComments($post = null)
    {
        $post = get_post($post);

        if (!$post || !self::isFluentCommentsPostType($post->post_type)) {
            return false;
        }

        return (bool)apply_filters('fluent_comments/is_handling_comments', true, $post);
    }

    /**
     * Whether a comment that did not come through our form is rejected.
     *
     * This is the contract the site owner opts into: pick the post types,
     * switch spam protection on, and anything posted to core's endpoint
     * without our fields is turned away. It is deliberately independent of
     * the theme. On a block theme whose template has no Comments block (nor
     * our block or shortcode) those posts take no comments at all - as they
     * would without the plugin - and the settings screen names them.
     *
     * @param \WP_Post|int|null $post
     * @return bool
     */
    public static function willRejectNativeComments($post = null)
    {
        $post = get_post($post);

        if (!$post || !self::isFluentCommentsPostType($post->post_type)) {
            return false;
        }

        $reject = self::getSetting('reject_native_comments', 'yes') === 'yes';

        return (bool)apply_filters('fluent_comments/reject_native_comments', $reject, $post);
    }

    /**
     * Maximum reply depth, honouring the WordPress discussion settings.
     *
     * @return int
     */
    public static function getMaxDepth()
    {
        if (!get_option('thread_comments')) {
            return 1;
        }

        $depth = (int)get_option('thread_comments_depth', 5);

        return $depth > 0 ? $depth : 1;
    }

    /**
     * About how many comments one load shows, replies counted, as on
     * Disqus: whole conversations, newest first, until this many.
     *
     * Not WordPress's comments_per_page, which counts conversations ("top
     * level comments per page"); fifty of those was everything at once on a
     * post where comments have replies.
     */
    const COMMENTS_PER_LOAD = 50;

    /**
     * The owner's choice, 10 to 100 (Settings). Not in batches, everything
     * at once - up to the ceiling one response is held to, so a post past
     * it still gets a Load more.
     *
     * @return int
     */
    public static function getPerPage()
    {
        if (self::getSetting('paginate_comments', 'yes') === 'no') {
            $perLoad = CommentsRepository::MAX_PAYLOAD_NODES;
        } else {
            $perLoad = self::getSetting('comments_per_load', self::COMMENTS_PER_LOAD);
            $perLoad = is_numeric($perLoad) ? min(100, max(10, (int)$perLoad)) : self::COMMENTS_PER_LOAD;
        }

        $perLoad = (int)apply_filters('fluent_comments/comments_per_page', $perLoad);

        return $perLoad > 0 ? $perLoad : self::COMMENTS_PER_LOAD;
    }

    /**
     * How the list starts: 'newest' or 'oldest' first. Readers can switch.
     *
     * @return string
     */
    public static function getDefaultOrder()
    {
        return self::getSetting('default_order', 'newest') === 'oldest' ? 'oldest' : 'newest';
    }

    /**
     * Renders a file from app/Views and hands back the markup.
     *
     * @param string $view
     * @param array $data
     * @return string
     */
    public static function loadView($view, $data = [])
    {
        $file = FLUENT_COMMENTS_PLUGIN_PATH . 'app/Views/' . $view . '.php';

        if (!file_exists($file)) {
            return '';
        }

        extract($data); //phpcs:ignore WordPress.PHP.DontExtract.extract_extract

        ob_start();
        include $file;

        return (string)ob_get_clean();
    }

    /**
     * The gate on every admin AJAX action.
     *
     * Both halves are needed and neither is enough on its own: the
     * capability says this user is allowed to change settings, the nonce
     * says this user meant to. Sends the response and exits on failure, so
     * a caller can treat returning as success.
     *
     * @return void
     */
    public static function verifyAdminAjax()
    {
        if (!current_user_can('manage_options')) {
            wp_send_json(['message' => __('You do not have permission to do this.', 'fluent-comments')], 403);
        }

        $nonce = isset($_REQUEST['__nonce']) ? sanitize_text_field(wp_unslash($_REQUEST['__nonce'])) : '';

        if (!wp_verify_nonce($nonce, 'fluent_comment_admin_nonce')) {
            wp_send_json(['message' => __('Invalid nonce.', 'fluent-comments')], 403);
        }
    }
}
