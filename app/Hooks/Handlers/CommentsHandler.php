<?php

namespace FluentComments\App\Hooks\Handlers;

use FluentComments\App\Services\CommentFormatting;
use FluentComments\App\Services\CommentSubmission;
use FluentComments\App\Services\CommentsRepository;
use FluentComments\App\Services\DisqusImport;
use FluentComments\App\Services\Frontend;
use FluentComments\App\Services\Helper;
use FluentComments\App\Services\SpamGuard;
use FluentComments\App\Services\TemplateScanner;

class CommentsHandler
{
    public function register()
    {
        add_filter('comments_template', [$this, 'maybeSwapCommentsTemplate'], PHP_INT_MAX - 1);
        add_filter('pre_render_block', [$this, 'replaceCoreCommentsBlock'], 10, 3);
        add_filter('comments_template_query_args', [$this, 'onlyApprovedComments']);

        add_action('wp_enqueue_scripts', [$this, 'maybeEnqueueAssets']);

        add_action('wp_ajax_fluent_comment_post', [$this, 'handleAjaxComment']);
        add_action('wp_ajax_nopriv_fluent_comment_post', [$this, 'handleAjaxComment']);

        add_action('wp_ajax_fluent_comment_session', [$this, 'handleAjaxSession']);
        add_action('wp_ajax_nopriv_fluent_comment_session', [$this, 'handleAjaxSession']);

        add_action('wp_ajax_fluent_comment_list', [$this, 'handleAjaxList']);
        add_action('wp_ajax_nopriv_fluent_comment_list', [$this, 'handleAjaxList']);

        add_shortcode('fluent_comments', [$this, 'handleShortcode']);

        add_action('pre_comment_on_post', [$this, 'maybeRejectNativeComment']);

        // Before wptexturize, make_clickable and wpautop (9 to 30), so they
        // see a code block and leave its insides alone.
        add_filter('comment_text', [$this, 'repairIndentedCode'], 5, 2);
        add_filter('comment_text', [$this, 'showDisqusMentions'], 5, 2);

        // After make_clickable (9) has turned bare addresses into links.
        add_filter('comment_text', [$this, 'openOutgoingLinks'], 99, 2);

        add_filter('get_comments_number', [$this, 'countShownComments'], 10, 2);

        add_filter('avatar_defaults', [$this, 'addInitialsAvatar']);
        add_filter('pre_get_avatar', [$this, 'previewInitialsAvatar'], 10, 3);
        add_filter('pre_get_avatar_data', [$this, 'initialsElsewhere'], 10, 2);
    }

    /**
     * Initials as a choice in Settings › Discussion › Default Avatar, beside
     * WordPress's own - the owner's to pick, like the rest of that list.
     *
     * @param array $defaults
     * @return array
     */
    public function addInitialsAvatar($defaults)
    {
        $defaults[CommentsRepository::INITIALS_AVATAR] = __('Initials (FluentComments)', 'fluent-comments');

        return $defaults;
    }

    /**
     * Its sample in that list, which WordPress draws with force_default.
     *
     * @param string|null $html
     * @param mixed $idOrEmail
     * @param array $args
     * @return string|null
     */
    public function previewInitialsAvatar($html, $idOrEmail, $args)
    {
        if (empty($args['force_default']) || ($args['default'] ?? '') !== CommentsRepository::INITIALS_AVATAR) {
            return $html;
        }

        $size = (int)($args['size'] ?? 32);

        return '<span class="avatar avatar-' . $size . '" aria-hidden="true" style="display:inline-flex;align-items:center;'
            . 'justify-content:center;box-sizing:border-box;width:' . $size . 'px;height:' . $size . 'px;border-radius:50%;'
            . 'vertical-align:middle;background:color-mix(in srgb,currentColor 14%,transparent);font-size:'
            . round($size * 0.4) . 'px;font-weight:600;line-height:1">AB</span>';
    }

    /**
     * Initials are drawn by the comment section alone. Everywhere else that
     * asks Gravatar with the site's default - wp-admin's lists, the admin
     * bar, another plugin - gets WordPress's own silhouette rather than a
     * value Gravatar does not know.
     *
     * @param array $args
     * @param mixed $idOrEmail
     * @return array
     */
    public function initialsElsewhere($args, $idOrEmail)
    {
        if (($args['default'] ?? '') === CommentsRepository::INITIALS_AVATAR) {
            $args['default'] = 'mm';
        }

        return $args;
    }

    /**
     * The number a theme prints beside the post ("153 Comments") is the one
     * the section shows. WordPress's count takes in pingbacks and trackbacks,
     * which the section does not show, so the two disagreed on one page.
     * wp-admin keeps WordPress's: its comment bubble opens a list that has
     * the pingbacks in it. A post with none is not asked about again.
     *
     * @param int|string $count
     * @param int $postId
     * @return int|string
     */
    public function countShownComments($count, $postId = 0)
    {
        if (!(int)$count || (is_admin() && !wp_doing_ajax()) || !Helper::isHandlingComments($postId)) {
            return $count;
        }

        return CommentsRepository::countShown($postId);
    }

    /**
     * Links out of a comment open in a new tab, so the reader keeps their
     * place in the thread. Display only; our post types only.
     *
     * @param string $text
     * @param \WP_Comment|null $comment
     * @return string
     */
    public function openOutgoingLinks($text, $comment = null)
    {
        if (!$comment || !isset($comment->comment_post_ID)) {
            return $text;
        }

        $post = get_post($comment->comment_post_ID);

        if (!$post || !Helper::isFluentCommentsPostType($post->post_type)) {
            return $text;
        }

        return CommentFormatting::openOutgoingLinks($text, (string)wp_parse_url(home_url(), PHP_URL_HOST));
    }

    /**
     * "@some_reader:disqus" in a comment Disqus's plugin copied in reads as
     * the name, as it did on Disqus. Display only; our post types only.
     *
     * @param string $text
     * @param \WP_Comment|null $comment
     * @return string
     */
    public function showDisqusMentions($text, $comment = null)
    {
        if (!$comment || !isset($comment->comment_post_ID)) {
            return $text;
        }

        $post = get_post($comment->comment_post_ID);

        if (!$post || !Helper::isFluentCommentsPostType($post->post_type)) {
            return $text;
        }

        return DisqusImport::showMentions($text);
    }

    /**
     * Code that lost its code block - an import, a plain comment form - is
     * shown as code again. Display only; the stored comment is unchanged.
     *
     * @param string $text
     * @param \WP_Comment|null $comment
     * @return string
     */
    public function repairIndentedCode($text, $comment = null)
    {
        if (!$comment || !isset($comment->comment_post_ID)) {
            return $text;
        }

        $post = get_post($comment->comment_post_ID);

        if (!$post || !Helper::isFluentCommentsPostType($post->post_type)) {
            return $text;
        }

        return CommentFormatting::repairIndentedCode($text);
    }

    /**
     * Swap the theme's comments template for ours on classic themes.
     *
     * @param string $file
     * @return string
     */
    public function maybeSwapCommentsTemplate($file)
    {
        $post = get_post();

        if ($post && Helper::isHandlingComments($post)) {
            return FLUENT_COMMENTS_PLUGIN_PATH . 'app/Views/comments.php';
        }

        return $file;
    }

    /**
     * The block theme counterpart of maybeSwapCommentsTemplate(): wherever the
     * post's template has WordPress's Comments block, our section is drawn in
     * its place. So switching FluentComments on is all a block theme needs,
     * as on a classic one, and the FluentComments block and the shortcode are
     * for putting the section somewhere else.
     *
     * pre_render_block, not render_block, so none of core's section runs:
     * not its comment query, not comment_form() - whose hooks other plugins
     * hang fields and scripts on - and not comment-reply.js. Drawn on the
     * server, so the comments are in the HTML and nothing moves on load.
     *
     * Only for the post the page is showing. A Comments block inside a loop
     * of other posts is left to WordPress, as is every post type we do not
     * handle. Where core's block would draw nothing - a password-protected
     * post, comments closed with none to show - this draws nothing too. And
     * if the owner already put our section on the page with the block or the
     * shortcode, this gives way rather than drawing a second copy.
     *
     * @param string|null $pre Null, unless another callback already answered.
     * @param array $parsedBlock
     * @param \WP_Block|null $parentBlock
     * @return string|null Null leaves the block to WordPress.
     */
    public function replaceCoreCommentsBlock($pre, $parsedBlock, $parentBlock = null)
    {
        if ($pre !== null || empty($parsedBlock['blockName'])) {
            return $pre;
        }

        if (!in_array($parsedBlock['blockName'], TemplateScanner::CORE_COMMENT_BLOCKS, true) || !Helper::isBlockTheme()) {
            return $pre;
        }

        // The post the block is for: its context, which a query loop sets
        // per post, or the global post a single template is rendered with.
        $postId = ($parentBlock instanceof \WP_Block && !empty($parentBlock->available_context['postId']))
            ? (int)$parentBlock->available_context['postId']
            : (int)get_the_ID();

        if (!$postId || !is_singular() || $postId !== (int)get_queried_object_id()) {
            return $pre;
        }

        $post = get_post($postId);

        if (!$post || !Helper::isHandlingComments($post)) {
            return $pre;
        }

        if (post_password_required($post) || (!comments_open($post) && !(int)get_comments_number($post))) {
            return '';
        }

        // Already drawn by the owner's block or shortcode - or about to be:
        // a template can put the Comments block above Post Content, and the
        // one the owner placed is where they want it.
        if (Frontend::hasRendered($postId) || TemplateScanner::contentPlacesSection((string)$post->post_content)) {
            return '';
        }

        return $this->inCoreBlockWrapper($parsedBlock, Frontend::renderApp($postId));
    }

    /**
     * Inside the wrapper the Comments block saved, when it saved one.
     *
     * That wrapper holds what the theme gave the block - Twenty Twenty-Five
     * spaces its comments off the post with a margin there - and any colour,
     * alignment or class the owner set on it in the Site Editor. The older
     * Comments block (Twenty Twenty-Two) saves nothing, and is drawn bare.
     *
     * @param array $parsedBlock
     * @param string $section
     * @return string
     */
    private function inCoreBlockWrapper($parsedBlock, $section)
    {
        $content = isset($parsedBlock['innerContent']) && is_array($parsedBlock['innerContent'])
            ? $parsedBlock['innerContent']
            : [];

        if (count($content) < 2 || !is_string($content[0]) || !is_string(end($content))) {
            return $section;
        }

        $open = trim($content[0]);
        $close = trim(end($content));

        if (!preg_match('/^<([a-z][a-z0-9]*)\b[^>]*>$/i', $open, $tag) || strtolower($close) !== '</' . strtolower($tag[1]) . '>') {
            return $section;
        }

        return $open . $section . $close;
    }

    /**
     * The app, on a classic theme.
     *
     * renderApp() enqueues these itself, but it runs while the template is
     * being included - after wp_head - so the stylesheet would land in the
     * footer and the comment section would repaint in front of the reader.
     * Hooking wp_enqueue_scripts as well puts it in the head. enqueueAssets()
     * is idempotent, so the second call from renderApp() is free.
     *
     * Note there is no comments_open() check. The list is rendered by the
     * same script whether or not anybody may add to it; only the form is
     * conditional, and comments.svelte decides that from the payload.
     *
     * @return void
     */
    public function maybeEnqueueAssets()
    {
        if (is_admin() || !is_singular() || Helper::isBlockTheme()) {
            return;
        }

        $post = get_post();

        if (!$post || !Helper::isHandlingComments($post) || !post_type_supports($post->post_type, 'comments')) {
            return;
        }

        // Core's reply script moves core's form around core's markup, none of
        // which is on this page.
        wp_deregister_script('comment-reply');

        Frontend::enqueueAssets();
    }

    /**
     * Drop core's include_unapproved from the query comments_template() runs.
     *
     * Nothing of ours renders from that query any more - the template it
     * ends up including asks CommentsRepository for its own approved-only
     * payload - but comments_template() runs it before the comments_template
     * filter is even reached, and leaves the result in $wp_query->comments
     * for whatever else is on the page.
     *
     * comments_template() adds the current user, or the email address in the
     * visitor's comment cookie, to include_unapproved so that somebody can
     * see their own comment while it waits for moderation. That is the right
     * call for an uncached page and the wrong one here: it makes the query
     * vary by visitor on a page written to be cached and served to other
     * people, and one visitor's held comment is exactly the kind of thing
     * that must not travel that way.
     *
     * Nothing is really lost. A comment posted in this session is still
     * shown immediately - the app renders what the submit returned - so the
     * only case that changes is reloading the page later and finding your
     * own held comment gone from the list.
     *
     * Scoped to the posts we render, so a theme's own comment template on
     * any other post type keeps core's behaviour.
     *
     * @param array $args
     * @return array
     */
    public function onlyApprovedComments($args)
    {
        $post = get_post();

        if (!$post || !Helper::isHandlingComments($post)) {
            return $args;
        }

        unset($args['include_unapproved']);

        return $args;
    }

    /**
     * Block native comment submissions, but only for posts where we have
     * actually rendered a replacement form.
     *
     * @param int $postId
     * @return void
     */
    public function maybeRejectNativeComment($postId)
    {
        // Our own submissions reach core through wp_handle_comment_submission(),
        // which fires this action, so let ours through.
        if (CommentSubmission::isInFlight() || SpamGuard::isTrustedUser()) {
            return;
        }

        $post = get_post($postId);

        if (!$post || !Helper::willRejectNativeComments($post)) {
            return;
        }

        wp_die(
            '<p>' . esc_html__('Direct comments are disabled. Please go back and use the comment form on the post.', 'fluent-comments') . '</p>',
            esc_html__('Comment Submission Failure', 'fluent-comments'),
            [
                'response'  => 403,
                'back_link' => true,
            ]
        );
    }

    /**
     * admin-ajax endpoint used by the native comment form.
     *
     * @return void
     */
    public function handleAjaxComment()
    {
        if (!$this->isPostRequest()) {
            $this->sendError(__('Invalid request method.', 'fluent-comments'), 405);
        }

        // Nonce verification does not apply here: comments are posted by
        // logged out visitors, so there is no session to tie a nonce to.
        // CSRF is covered by the submission token, which is bound to an
        // HttpOnly SameSite=Lax cookie that a cross site post can not send.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $data = wp_unslash($_POST);

        $postId = isset($data['comment_post_ID']) ? absint($data['comment_post_ID']) : 0;

        $comment = CommentSubmission::handle($postId, [
            'comment' => isset($data['comment']) ? $data['comment'] : '',
            'author'  => isset($data['author']) ? $data['author'] : '',
            'email'   => isset($data['email']) ? $data['email'] : '',
            'parent'  => isset($data['comment_parent']) ? $data['comment_parent'] : 0,
            'guard'   => $data,
        ]);

        if (is_wp_error($comment)) {
            $this->sendError($comment->get_error_message(), CommentSubmission::errorStatus($comment));
        }

        $approved = '1' === (string)$comment->comment_approved;

        wp_send_json([
            'comment_id'        => (int)$comment->comment_ID,
            'approved'          => $approved,
            'message'           => $approved
                ? __('Your comment has been added.', 'fluent-comments')
                : __('Your comment is awaiting moderation.', 'fluent-comments'),
            // The structured comment, rendered by CommentBlock.svelte. There
            // used to be a second, pre-rendered HTML copy here for the
            // classic template to inject; both front ends are the same app
            // now, so there is one shape to keep right.
            //
            // The depth has to be the real one. Left at the default of 1, a
            // reply accepted at the bottom of a thread comes back claiming
            // to be top level and renders a Reply link that the server will
            // refuse - an error the visitor can only clear by reloading.
            'formatted_comment' => CommentsRepository::formatComment(
                $comment,
                CommentSubmission::getCommentDepth($comment)
            ),
        ], 200);
    }

    /**
     * Read one load of comments. Used for "load more" only: the first load
     * is rendered into the document, so this is never hit on page load.
     * offset is where the last load ended (its next_offset); order is
     * newest or oldest first.
     *
     * @return void
     */
    public function handleAjaxList()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- public read of approved comments on a public post.
        $postId = isset($_GET['comment_post_ID']) ? absint($_GET['comment_post_ID']) : 0;
        $offset = isset($_GET['offset']) ? absint($_GET['offset']) : 0;
        $perLoad = isset($_GET['per_page']) ? absint($_GET['per_page']) : 0;
        // newest or oldest; anything else is the owner's default.
        $order = isset($_GET['order']) ? sanitize_key(wp_unslash($_GET['order'])) : null;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $access = CommentSubmission::checkPostAccess(get_post($postId));

        if (is_wp_error($access)) {
            $this->sendError($access->get_error_message(), CommentSubmission::errorStatus($access));
        }

        wp_send_json(CommentsRepository::getPayload($postId, $offset, $perLoad, $order), 200);
    }

    /**
     * Hand out a submission token and everything else about the visitor
     * that must not be baked into a cached page.
     *
     * This is on admin-ajax rather than the REST API on purpose: cookie
     * authentication works here without a nonce, so a logged in visitor is
     * recognised even though the page they came from was served from cache.
     *
     * @return void
     */
    public function handleAjaxSession()
    {
        if (!$this->isPostRequest()) {
            $this->sendError(__('Invalid request method.', 'fluent-comments'), 405);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- public endpoint for logged out visitors; rate limited below.
        $postId = isset($_POST['comment_post_ID']) ? absint($_POST['comment_post_ID']) : 0;
        $post = $postId ? get_post($postId) : null;

        if (!$post) {
            $this->sendError(__('Invalid post id.', 'fluent-comments'), 404);
        }

        // The same check the list and submit endpoints make. Without it a
        // draft or private post answers with a token and, through
        // renderFormFields(), whatever an extension echoes for it.
        $access = CommentSubmission::checkPostAccess($post);

        if (is_wp_error($access)) {
            $this->sendError($access->get_error_message(), CommentSubmission::errorStatus($access));
        }

        $rateLimit = SpamGuard::checkTokenRateLimit();

        if (is_wp_error($rateLimit)) {
            $this->sendError($rateLimit->get_error_message(), 429);
        }

        SpamGuard::recordTokenIssued();

        wp_send_json(Frontend::getSessionPayload($postId), 200);
    }

    /**
     * @return string
     */
    public function handleShortcode()
    {
        $post = get_post();

        if (!$post || !post_type_supports($post->post_type, 'comments')) {
            return '';
        }

        if (post_password_required($post)) {
            return '';
        }

        return Frontend::renderApp($post->ID);
    }

    /**
     * Kept for backward compatibility with 2.0.x.
     *
     * @param int $postId
     * @return string
     */
    public function render($postId)
    {
        return Frontend::renderApp($postId);
    }

    /**
     * @return bool
     */
    private function isPostRequest()
    {
        return isset($_SERVER['REQUEST_METHOD']) && strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) === 'POST';
    }

    /**
     * @param string $message
     * @param int $status
     * @return void
     */
    private function sendError($message, $status = 403)
    {
        wp_send_json(['message' => $message], $status);
    }

    /**
     * @deprecated 2.1.0 Use Helper::isBlockTheme().
     *
     * @return bool
     */
    public function isFseTheme()
    {
        return Helper::isBlockTheme();
    }
}
