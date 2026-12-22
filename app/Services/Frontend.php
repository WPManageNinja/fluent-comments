<?php

namespace FluentComments\App\Services;

/**
 * Single home for the public facing app: asset loading, the JS config
 * payload and the markup the Svelte app mounts into.
 *
 * The block, the shortcode, the classic template and the block theme's own
 * Comments block all render through here, so they can not drift apart.
 *
 * Everything this class puts into the page is written on the assumption
 * that the page will be served from a full page cache to somebody else.
 * Nothing that varies by visitor goes into the HTML: no nonce, no user
 * identity, no cookie derived values. Those come from getSessionPayload()
 * over admin-ajax, which is never cached.
 */
class Frontend
{
    /**
     * Whether a section on this page already carries #comments and #respond.
     *
     * Ids are once per document, and a post can hold the block twice, or the
     * block and a shortcode. The first section gets them.
     *
     * @var bool
     */
    private static $anchorsUsed = false;

    /**
     * Posts whose section is already on this page.
     *
     * On a block theme the section also goes where WordPress's Comments
     * block is (CommentsHandler::replaceCoreCommentsBlock()), and that one
     * gives way to a section the owner placed themselves, with the block or
     * the shortcode, further up the page.
     *
     * @var bool[] Post id => true.
     */
    private static $renderedPosts = [];

    /**
     * Script handles that Vite builds as ES modules.
     *
     * @var string[]
     */
    const MODULE_HANDLES = [
        'fluent_comments',
        'fluent_comments_admin',
    ];

    /**
     * Vite emits the bundles as ES modules, so the script tags have to say
     * so. Loaded as classic scripts the browser fails to parse them and the
     * app silently never boots.
     *
     * @return void
     */
    public static function register()
    {
        add_filter('script_loader_tag', [self::class, 'addModuleType'], 10, 2);
    }

    /**
     * @param string $tag
     * @param string $handle
     * @return string
     */
    public static function addModuleType($tag, $handle)
    {
        if (!in_array($handle, self::MODULE_HANDLES, true)) {
            return $tag;
        }

        if (strpos($tag, ' type=') !== false) {
            return preg_replace('/ type=([\'"])[^\'"]*\1/', ' type="module"', $tag, 1);
        }

        return str_replace('<script ', '<script type="module" ', $tag);
    }

    /**
     * Render the mount point for the comments app.
     *
     * @param int $postId
     * @param array $attributes Block attributes, when rendered as a block.
     * @return string
     */
    public static function renderApp($postId, $attributes = [])
    {
        $postId = (int)$postId;

        if (!$postId) {
            return '';
        }

        self::$renderedPosts[$postId] = true;

        self::enqueueAssets();

        $attributes = wp_parse_args($attributes, [
            'showTitle'           => true,
            'showAvatars'         => true,
            'titleWithComments'   => '',
            'titleNoComments'     => '',
            'align'               => '',
            'primaryColor'        => '',
            'textColor'           => '',
            'cardBackgroundColor' => '',
        ]);

        $wrapperClass = 'fluent-comments-block';
        if (!empty($attributes['align'])) {
            $wrapperClass .= ' align' . sanitize_html_class($attributes['align']);
        }
        // The owner asked for the comments to line up with the post's text
        // (Settings). The same for every visitor, so cache-safe;
        // resources/js/text-column.js does the measuring.
        if (Helper::getSetting('match_post_width', 'no') === 'yes') {
            $wrapperClass .= ' flc_fit_text';
        }
        if (!empty($attributes['themeContainer'])) {
            $wrapperClass = trim($wrapperClass . ' ' . self::themeContainerClass());
        }
        // Long comments fold behind Show more unless the owner switched it
        // off. The cap is in the stylesheet, so the markup says whether it
        // applies before the script runs; resources/js/fold-code.js folds.
        $foldLong = Helper::getSetting('fold_long_comments', 'yes') === 'yes';

        $cssVars = self::buildCssVariables($attributes);
        $strings = self::getStrings();

        $titleWithComments = $attributes['titleWithComments'] ? $attributes['titleWithComments'] : $strings['title_with_comments'];
        // A title the owner set on the block is used whatever the count.
        $titleOneComment = $attributes['titleWithComments'] ? $attributes['titleWithComments'] : $strings['title_one_comment'];
        $titleNoComments = $attributes['titleNoComments'] ? $attributes['titleNoComments'] : $strings['title_no_comments'];

        // By default no comment is in the page: most readers never scroll to
        // them, and on a busy post they were most of the page's elements and
        // two fifths of its weight. The app loads them as a reader gets near
        // (comments.svelte), which costs one uncached request per reader who
        // does and nothing for the rest; the title still has the count.
        //
        // With "Put comments in the page for search engines" on, the first
        // load is written into the page as HTML, once - the JSON below
        // leaves each comment's words out and app.js reads them back from
        // the HTML. Served from cache they are exactly as fresh as the rest
        // of the page around them.
        $inPage = Helper::getSetting('comments_in_page', 'no') === 'yes';
        $bootstrap = $inPage ? CommentsRepository::getPayload($postId) : CommentsRepository::getSummary($postId);

        // The one visitor-specific thing in this markup, and the reason it is
        // allowed here: on a site that requires login there is no neutral
        // form. Rendering one and swapping it for the notice a moment later
        // is a form somebody starts typing into and then watches disappear,
        // and rendering the notice for everybody is worse. So the guess for
        // whoever this request belongs to goes in - the same call core's
        // comment_form() makes - and the session, which is never cached,
        // stays the authority: CommentForm corrects the branch on first
        // intent if a cache handed this page to somebody else. Not added to
        // getVars(), which stays cache-safe by construction.
        $bootstrap['must_log_in'] = get_option('comment_registration') && !is_user_logged_in();
        $bootstrap['login_message'] = $bootstrap['must_log_in'] ? self::loginMessage($postId) : '';

        // Both renderers have to agree, and the client ANDs the block's
        // attribute with the site option (comments.svelte: avatarsEnabled).
        // Read here as well, or a site with avatars switched off gets them
        // in the server HTML and loses them the moment the script mounts -
        // exactly the reflow the two renderers exist to avoid.
        $showAvatars = !empty($attributes['showAvatars']) && get_option('show_avatars');

        // #comments and #respond are where get_comments_link() and "Leave a
        // comment" point. They lived in the theme's comments.php, which a
        // classic theme hands over to us, so they are ours to provide.
        $anchors = !self::$anchorsUsed;
        self::$anchorsUsed = true;

        $bootstrapId = 'flc_bootstrap_' . $postId;

        $data = $bootstrap;
        if ($inPage) {
            $data['comments'] = self::withoutContent($bootstrap['comments']);
            $data['content_in_page'] = true;
        }

        ob_start();
        ?>
        <div class="<?php echo esc_attr($wrapperClass); ?>"<?php echo $anchors ? ' id="comments"' : ''; ?><?php echo $foldLong ? ' data-fold-long' : ''; ?><?php echo $cssVars ? ' style="' . esc_attr($cssVars) . '"' : ''; ?>>
            <script type="application/json" id="<?php echo esc_attr($bootstrapId); ?>">
                <?php
                // JSON_HEX_TAG keeps a "</script>" inside a comment from
                // closing this element.
                echo wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                ?>
            </script>
            <div
                class="fluent_dynamic_comments"
                data-post_id="<?php echo esc_attr($postId); ?>"
                data-bootstrap="<?php echo esc_attr($bootstrapId); ?>"
                data-show_avatars="<?php echo $showAvatars ? '1' : '0'; ?>"
                data-show_title="<?php echo empty($attributes['showTitle']) ? '0' : '1'; ?>"
                data-title_with_comments="<?php echo esc_attr($titleWithComments); ?>"
                data-title_one_comment="<?php echo esc_attr($titleOneComment); ?>"
                data-title_no_comments="<?php echo esc_attr($titleNoComments); ?>"
                data-anchors="<?php echo $anchors ? '1' : '0'; ?>"
            >
                <?php
                // Real markup, not a spinner. app.js empties this container
                // before mounting, so a browser ends up with the Svelte
                // version either way - but a crawler that never runs the
                // script still gets the comments, and nothing moves under
                // the reader when it does run.
                echo self::renderSection($postId, $bootstrap, [ // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped per field in the renderer.
                    'showTitle'         => !empty($attributes['showTitle']),
                    'titleWithComments' => $titleWithComments,
                    'titleOneComment'   => $titleOneComment,
                    'titleNoComments'   => $titleNoComments,
                    'showAvatars'       => $showAvatars,
                    'anchors'           => $anchors,
                    'honeypot'          => SpamGuard::getHoneypotField(),
                ]);
                ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Comment-shaped placeholders where comments are about to be, up to
     * three: the Svelte half is Placeholder.svelte. Decoration only, so a
     * screen reader hears one line instead.
     *
     * @param int  $count       How many comments are coming, at least.
     * @param bool $showAvatars
     * @return string
     */
    public static function renderPlaceholder($count, $showAvatars)
    {
        $count = min(3, max(0, (int)$count));
        if (!$count) {
            return '';
        }

        $strings = self::getStrings();
        $item = '<div class="flc_placeholder_item">'
            . ($showAvatars ? '<div class="flc_placeholder_avatar"></div>' : '')
            . '<div class="flc_placeholder_text">' . str_repeat('<div class="flc_placeholder_line"></div>', 3) . '</div>'
            . '</div>';

        return '<p class="flc_sr-only">' . esc_html($strings['loading_comments']) . '</p>'
            . '<div class="flc_placeholder" aria-hidden="true">' . str_repeat($item, $count) . '</div>';
    }

    /**
     * The comments with their words left out, for the JSON beside the HTML
     * that already has them (resources/js/page-comments.js puts them back).
     *
     * @param array[] $comments
     * @return array[]
     */
    private static function withoutContent(array $comments)
    {
        foreach ($comments as $i => $comment) {
            $comments[$i]['content'] = '';
            if (!empty($comment['children'])) {
                $comments[$i]['children'] = self::withoutContent($comment['children']);
            }
        }

        return $comments;
    }

    /**
     * Whether renderApp() has already drawn this post's section on the page.
     *
     * @param int $postId
     * @return bool
     */
    public static function hasRendered($postId)
    {
        return isset(self::$renderedPosts[(int)$postId]);
    }

    /**
     * The comment section as comments.svelte draws it on mount: title, the
     * form (or the closed notice), the first page of comments, Load more.
     *
     * All of it, not only the list. The app empties the container and
     * mounts over this, so whatever is missing here appears the moment the
     * script runs and pushes everything under it down - the form alone is a
     * jump of its own height, under a reader who followed a #comments link.
     * tests/render-parity.mjs holds the two to the same markup.
     *
     * The form is drawn in the state the app opens it in, which is the same
     * for every visitor: no name or email (those wait for the session), no
     * photo, and the login notice only where the site requires it.
     *
     * @param int $postId
     * @param array $bootstrap The payload from CommentsRepository::getPayload(),
     *                         with must_log_in and login_message.
     * @param array $view showTitle, titleWithComments, titleOneComment, titleNoComments,
     *                    showAvatars, anchors, honeypot.
     * @return string
     */
    public static function renderSection($postId, $bootstrap, $view)
    {
        $strings = self::getStrings();
        $count = (int)$bootstrap['count'];
        $commentsOpen = !empty($bootstrap['comments_open']);

        $out = '<div class="fluent_comments_wrap comments-area">';

        if (!empty($view['showTitle'])) {
            $withCount = $count === 1 && !empty($view['titleOneComment'])
                ? $view['titleOneComment']
                : $view['titleWithComments'];
            $title = $count
                ? str_replace('{count}', number_format_i18n($count), $withCount)
                : $view['titleNoComments'];

            // The row the title shares with who is signed in, which the
            // app fills in once the session says (comments.svelte).
            $out .= '<div class="flc_head"><h2 class="flc_comments-title">' . esc_html($title) . '</h2></div>';
        }

        if ($commentsOpen) {
            $out .= self::renderForm($postId, $bootstrap, $view);
        } else {
            $out .= '<p class="flc_comments_closed">' . esc_html($strings['comments_closed']) . '</p>';
        }

        // Comments that load as a reader gets near have no list yet, and
        // nothing that goes with one: placeholders stand where it will be.
        if (!empty($bootstrap['deferred'])) {
            return $out . self::renderPlaceholder((int)$bootstrap['count'], !empty($view['showAvatars'])) . '</div>';
        }

        $out .= self::renderSortBar($bootstrap);

        $out .= self::renderCommentList(
            $bootstrap['comments'],
            (int)$bootstrap['max_depth'],
            $commentsOpen,
            !empty($view['showAvatars'])
        );

        if (!empty($bootstrap['has_more'])) {
            $out .= '<div class="flc_load_more"><button class="flc_button">'
                . esc_html($strings['load_more'])
                . '</button></div>';
        }

        return $out . '</div>';
    }

    /**
     * Newest or oldest first, above the list - once there is more than one
     * conversation to put in order. The same for every visitor: the page
     * is drawn newest first, and the app reloads the list when one is
     * pressed. comments.svelte draws the same.
     *
     * @param array $bootstrap
     * @return string
     */
    private static function renderSortBar($bootstrap)
    {
        $conversations = 0;
        foreach ($bootstrap['comments'] as $comment) {
            if (empty($comment['parent_id'])) {
                $conversations++;
            }
        }

        if ($conversations < 2 && empty($bootstrap['has_more'])) {
            return '';
        }

        $strings = self::getStrings();
        $order = isset($bootstrap['order']) && $bootstrap['order'] === 'oldest' ? 'oldest' : 'newest';

        $out = '<div class="flc_sort" role="group" aria-label="' . esc_attr($strings['sort_label']) . '">';
        foreach (['newest', 'oldest'] as $option) {
            $out .= '<button type="button" class="flc_sort_option" aria-pressed="' . ($order === $option ? 'true' : 'false') . '">'
                . esc_html($strings['sort_' . $option])
                . '</button>';
        }

        return $out . '</div>';
    }

    /**
     * The top level comment form, as CommentForm.svelte first draws it.
     *
     * @param int $postId
     * @param array $bootstrap
     * @param array $view
     * @return string
     */
    private static function renderForm($postId, $bootstrap, $view)
    {
        $strings = self::getStrings();
        $formId = 'comment_form_' . (int)$postId . '_0';
        $rootId = !empty($view['anchors']) ? 'respond' : $formId;

        $out = '<div id="' . esc_attr($rootId) . '" class="fluent_comments_form">';

        if (!empty($bootstrap['must_log_in'])) {
            $message = !empty($bootstrap['login_message'])
                ? wp_kses_post($bootstrap['login_message'])
                : esc_html($strings['login_required']);

            return $out . '<div class="flc_login_message"><p>' . $message . '</p></div></div>';
        }

        $out .= '<div class="flc_respond"><div class="flc_comment_wrap">';

        // No photo beside the box: it takes the full width, and who is
        // writing shows beside the title once the session says. (A reply
        // form keeps one - the thread's lines hang from it.)
        $out .= '<div class="flc_comment_form">'
            . '<div class="flc_form_field flc_textarea"><div class="flc_comment">'
            . '<textarea class="flc_content_textarea" name="comment" rows="1"'
            . ' title="' . esc_attr($strings['comment_placeholder']) . '"'
            . ' placeholder="' . esc_attr($strings['comment_placeholder']) . '"></textarea>'
            . '</div></div>'
            . '<div class="flc_hp_field" aria-hidden="true">'
            . '<label for="' . esc_attr($formId) . '_hp">' . esc_html($strings['honeypot_label']) . '</label>'
            . '<input id="' . esc_attr($formId) . '_hp" name="' . esc_attr($view['honeypot']) . '" value=""'
            . ' type="text" tabindex="-1" autocomplete="off" />'
            . '</div>'
            . '</div>';

        return $out . '</div></div></div>';
    }

    /**
     * The first page of comments, as HTML, for the document.
     *
     * The payload has always been in the page - CommentsRepository fills a
     * <script type="application/json"> block so that mounting costs no
     * uncached request. But a script block is data, not content: to anything
     * that does not run JavaScript the post read "Loading...", and the
     * comments were invisible. Google renders JS eventually; the crawlers
     * behind AI answers and link previews largely do not, and comments are
     * exactly the long tail text worth having indexed.
     *
     * So the same payload is also rendered here, and app.js empties the
     * container before mounting over it. The classic template never had this
     * problem - wp_list_comments() writes real markup - so this is the block
     * and shortcode path catching up with it.
     *
     * The markup deliberately matches CommentBlock.svelte element for
     * element. Anything else and the page visibly reflows the moment the
     * script runs. Both are driven by the one array CommentsRepository
     * returns, so there is one source of truth for the data even though
     * there are two renderers for it.
     *
     * @param array $comments Formatted comments from CommentsRepository.
     * @param int $maxDepth
     * @param bool $commentsOpen
     * @param bool $showAvatars
     * @param int $depth
     * @return string
     */
    public static function renderCommentList($comments, $maxDepth, $commentsOpen, $showAvatars, $depth = 1)
    {
        if (!$comments) {
            return '';
        }

        $strings = self::getStrings();
        $classes = $depth > 1 ? 'flc_comment-list flc_child_comments' : 'flc_comment-list';

        $out = '<ul class="' . esc_attr($classes) . '">';

        foreach ($comments as $comment) {
            $id = (int)$comment['ID'];
            $commentDepth = isset($comment['depth']) ? (int)$comment['depth'] : $depth;
            $canReply = $commentsOpen && $commentDepth < $maxDepth;

            // A comment that is not shown, standing in for the approved
            // replies under it: where it was, and nothing about it. An empty
            // avatar keeps the thread line hanging from the same place.
            if (!empty($comment['hidden'])) {
                $out .= '<li class="flc_comment flc_comment_hidden" id="comment_' . $id . '">';
                $out .= '<article class="flc_body">';
                if ($showAvatars) {
                    $out .= '<div class="flc_avatar"><div class="flc_comment_author"></div></div>';
                }
                $out .= '<div class="flc_comment__details" id="comment-' . $id . '">'
                    . '<p class="flc_hidden_note">' . esc_html($strings['comment_not_shown']) . '</p>'
                    . '</div></article>';
                $out .= self::renderCommentList($comment['children'], $maxDepth, $commentsOpen, $showAvatars, $commentDepth + 1);
                $out .= '</li>';
                continue;
            }

            $out .= '<li class="' . (empty($comment['by_post_author']) ? 'flc_comment' : 'flc_comment flc_by_author') . '" id="comment_' . $id . '">';
            $out .= '<article class="flc_body">';

            if ($showAvatars) {
                $out .= '<div class="flc_avatar"><div class="flc_comment_author">';

                // Initials under the photo: a photo covers them, and where
                // there is none they are the picture.
                if (!empty($comment['monogram'])) {
                    $out .= '<span class="flc_monogram" style="--_hue:' . (int)$comment['monogram']['hue'] . '" aria-hidden="true">'
                        . esc_html($comment['monogram']['text']) . '</span>';
                }

                if (!empty($comment['avatar'])) {
                    $out .= '<img alt="" src="' . esc_url($comment['avatar']) . '" loading="lazy" decoding="async" />';
                }

                $out .= '</div></div>';
            }

            // comment-N is core's anchor - what get_comment_link(), wp-admin
            // and our own emails link to. It sits on this comment's own box
            // so a :target style marks the comment and not the replies under
            // it. comment_N was ours alone; it stays on the li for any link
            // already made to it.
            $out .= '<div class="flc_comment__details" id="comment-' . $id . '"><div class="crayons-card">';
            $out .= '<div class="comment__header">';
            // The name is plain text: the form asks for no website, so it
            // has nowhere useful to go. The time is the comment's link.
            $out .= '<b class="fn">' . esc_html($comment['author']) . '</b>';

            if (!empty($comment['by_post_author'])) {
                $out .= '<span class="flc_badge">' . esc_html($strings['author_badge']) . '</span>';
            }

            // Only on a reply listed above the depth it was stored at, where
            // the indent no longer shows who it answers.
            if (!empty($comment['reply_to'])) {
                $out .= '<a class="flc_reply_to" href="#comment-' . (int)$comment['parent_id'] . '">'
                    . '<span class="flc_sr-only">' . esc_html($strings['in_reply_to']) . '</span>'
                    . '<span class="flc_reply_to_arrow" aria-hidden="true">→</span>'
                    . esc_html($comment['reply_to'])
                    . '</a>';
            }

            $out .= '<span class="flc_dot" role="presentation">&bull;</span>';
            $out .= '<a class="flc_permalink" href="#comment-' . $id . '">'
                . '<time datetime="' . esc_attr($comment['date']) . '"'
                . (!empty($comment['full_date']) ? ' title="' . esc_attr($comment['full_date']) . '"' : '')
                . '>' . esc_html($comment['human_date']) . '</time></a>';
            $out .= '</div>';

            // Already through the comment_text filters, which is core's own
            // kses pass - the same content the JSON block carries.
            $out .= '<div class="flc_comment-content">' . wp_kses_post($comment['content']);

            if (!empty($comment['unapproved'])) {
                $out .= '<p class="comment-awaiting-moderation">' . esc_html($strings['awaiting_moderation']) . '</p>';
            }

            $out .= '</div></div>';

            if ($canReply) {
                $out .= '<div class="comment_footer"><a href="#reply">'
                    . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" fill="currentColor" height="24" role="img"'
                    . ' aria-labelledby="reply-icon-' . $id . '" class="crayons-icon reaction-icon not-reacted">'
                    . '<title id="reply-icon-' . $id . '">' . esc_html($strings['reply']) . '</title>'
                    . '<path d="M10.5 5h3a6 6 0 110 12v2.625c-3.75-1.5-9-3.75-9-8.625a6 6 0 016-6zM12 15.5h1.5a4.501'
                    . ' 4.501 0 001.722-8.657A4.5 4.5 0 0013.5 6.5h-3A4.5 4.5 0 006 11c0 2.707 1.846 4.475 6 6.36V15.5z">'
                    . '</path></svg>'
                    . '<span class="reply_text">' . esc_html($strings['reply']) . '</span>'
                    . '</a></div>';
            }

            $out .= '</div></article>';

            if (!empty($comment['children'])) {
                $out .= self::renderCommentList(
                    $comment['children'],
                    $maxDepth,
                    $commentsOpen,
                    $showAvatars,
                    $commentDepth + 1
                );
            }

            $out .= '</li>';
        }

        return $out . '</ul>';
    }

    /**
     * Register and localize the public assets. Safe to call repeatedly.
     *
     * @return void
     */
    public static function enqueueAssets()
    {
        static $loaded = false;

        if ($loaded) {
            return;
        }

        $loaded = true;

        wp_enqueue_style(
            'fluent_comments',
            FLUENT_COMMENTS_PLUGIN_URL . 'dist/css/app.css',
            [],
            FLUENT_COMMENTS_VERSION
        );

        wp_enqueue_script(
            'fluent_comments',
            FLUENT_COMMENTS_PLUGIN_URL . 'dist/js/app.js',
            [],
            FLUENT_COMMENTS_VERSION,
            true
        );

        wp_localize_script('fluent_comments', 'fluentCommentVars', self::getVars());
    }

    /**
     * The config payload handed to the Svelte app.
     *
     * Cache safe by construction: every value here is either a site setting
     * or a translation. See getSessionPayload() for the rest.
     *
     * @return array
     */
    public static function getVars()
    {
        $vars = [
            'slug'          => 'fluent-comments',
            'ajax_url'      => esc_url_raw(admin_url('admin-ajax.php')),
            'default_avatar' => get_avatar_url('', ['default' => get_option('avatar_default', 'mystery')]),
            'show_avatars'   => (bool)get_option('show_avatars'),
            'max_depth'      => Helper::getMaxDepth(),
            'per_page'       => Helper::getPerPage(),
            'token_min_age'  => SpamGuard::getMinAge(),
            'token_max_age'  => SpamGuard::getMaxAge(),
            'honeypot'       => SpamGuard::getHoneypotField(),
            // Whether login is required at all is a site setting. Whether
            // this particular visitor is logged in is not, and arrives with
            // the session payload.
            'require_login'  => (bool)get_option('comment_registration'),
            'i18n'           => self::getStrings(),
        ];

        return apply_filters('fluent_comments/frontend_vars', $vars);
    }

    /**
     * "You must be logged in to post a comment", with the link.
     *
     * One definition, because both front ends show it and the session
     * payload sends it: the classic template renders it inline, the Svelte
     * form gets it with the bootstrap, and getSessionPayload() sends the
     * authoritative copy.
     *
     * @param int $postId
     * @return string
     */
    public static function loginMessage($postId)
    {
        return sprintf(
        /* translators: %1$s: opening link tag, %2$s: closing link tag. */
            __('You must be %1$slogged in%2$s to post a comment.', 'fluent-comments'),
            '<a class="flc_login_link" href="' . esc_url(wp_login_url(get_permalink($postId))) . '">',
            '</a>'
        );
    }

    /**
     * Everything about this visitor that must never touch a cached page.
     *
     * There is no nonce here, and none on any public request. Every one of
     * them goes to admin-ajax, which authenticates by cookie alone, so
     * nothing needs one. CSRF is covered by the submission token and the
     * HttpOnly SameSite=Lax cookie it is bound to. (The admin settings
     * screen is a different matter and does use nonces.)
     *
     * @param int $postId
     * @return array
     */
    public static function getSessionPayload($postId)
    {
        $postId = (int)$postId;

        $payload = [
            'token'      => SpamGuard::issueToken($postId),
            'honeypot'   => SpamGuard::getHoneypotField(),
            'me'         => null,
            // Extra fields travel with the session rather than in the page,
            // so anything per-request in them is fresh even on a page that
            // was served from cache.
            'fields_html' => self::renderFormFields($postId),
        ];

        if (get_current_user_id()) {
            $currentUser = wp_get_current_user();
            $name = trim($currentUser->first_name . ' ' . $currentUser->last_name);

            if (!$name) {
                $name = $currentUser->display_name;
            }

            $payload['me'] = [
                'id'         => $currentUser->ID,
                'full_name'  => $name,
                'avatar'     => get_avatar_url($currentUser->ID),
            ];
        } elseif (get_option('comment_registration')) {
            $payload['login_message'] = self::loginMessage($postId);
        }

        return apply_filters('fluent_comments/session_payload', $payload, $postId);
    }

    /**
     * Markup for any extra fields an extender wants on the comment form.
     *
     * This is the one place to add a field, and it reaches both front
     * ends: the classic template prints it inline, the Svelte form gets it
     * with the session payload and injects it.
     *
     *     add_action('fluent_comments/form_fields', function ($post) {
     *         echo '<div class="my-captcha" data-sitekey="..."></div>';
     *     });
     *
     * Whatever is rendered here must initialise itself: on the Svelte form
     * it is injected after the page has loaded, so anything that runs on
     * DOMContentLoaded will have already missed it. Listen for the
     * 'fluent-comments:fields-rendered' event on document instead. Every
     * input inside is submitted, and read back from the payload passed to
     * 'fluent_comments/validate_submission'.
     *
     * Core's own comment_form hooks are deliberately not fired: their
     * validators are stripped at submission time (see CommentSubmission),
     * so firing them would render fields that are never checked. A site
     * that knows what it is doing can turn them back on.
     *
     * @param int $postId
     * @return string
     */
    public static function renderFormFields($postId)
    {
        $post = get_post($postId);

        if (!$post) {
            return '';
        }

        ob_start();

        do_action('fluent_comments/form_fields', $post);

        if (apply_filters('fluent_comments/render_core_form_hooks', false, $post)) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hooks.
            do_action('comment_form_after_fields');
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hooks.
            do_action('comment_form', $post->ID);
        }

        return ob_get_clean();
    }

    /**
     * Every string the JS app can render.
     *
     * @return array
     */
    public static function getStrings()
    {
        return [
            // Every comment on the post, replies included - not the latest.
            // Two forms, since the app adds one when a comment is posted.
            /* translators: {count} is the number of comments on the post, replies included. */
            'title_with_comments'  => _n('{count} Comment', '{count} Comments', 2, 'fluent-comments'),
            /* translators: {count} is the number of comments on the post, replies included. */
            'title_one_comment'    => _n('{count} Comment', '{count} Comments', 1, 'fluent-comments'),
            'title_no_comments'    => __('Add your first comment to this post', 'fluent-comments'),
            'loading'              => __('Loading…', 'fluent-comments'),
            'loading_comments'     => __('Loading comments…', 'fluent-comments'),
            'comment_placeholder'  => __('Write your comment here…', 'fluent-comments'),
            'name_placeholder'     => __('Your Name', 'fluent-comments'),
            'email_placeholder'    => __('Your Email Address', 'fluent-comments'),
            'submit'               => __('Submit Comment', 'fluent-comments'),
            'submitting'           => __('Submitting', 'fluent-comments'),
            'reply'                => __('Reply', 'fluent-comments'),
            // Read before the name of the comment a reply answers, by
            // screen readers; sighted readers see an arrow.
            'in_reply_to'          => __('In reply to', 'fluent-comments'),
            // The badge on a comment by the post's author.
            'author_badge'         => __('Author', 'fluent-comments'),
            'load_more'            => __('Load more comments', 'fluent-comments'),
            // Under the error, when the first load of comments failed.
            'try_again'            => __('Try again', 'fluent-comments'),
            'comments_closed'      => __('Comments are closed.', 'fluent-comments'),
            'awaiting_moderation'  => __('Your comment is awaiting moderation.', 'fluent-comments'),
            // In place of a comment that is held, spam or trashed, above the
            // approved replies to it.
            'comment_not_shown'    => __('This comment isn\'t shown.', 'fluent-comments'),
            'sort_label'           => __('Sort comments', 'fluent-comments'),
            'sort_newest'          => __('Newest', 'fluent-comments'),
            'sort_oldest'          => __('Oldest', 'fluent-comments'),
            'content_required'     => __('Please write your comment first.', 'fluent-comments'),
            // The server decides this, in CommentSubmission::validateIdentity().
            // These two only save the visitor a round trip.
            'identity_required'    => __('Please enter your name and email address.', 'fluent-comments'),
            'email_invalid'        => __('Please enter a valid email address.', 'fluent-comments'),
            'generic_error'        => __('Something went wrong. Please try again.', 'fluent-comments'),
            'honeypot_label'       => __('Leave this field empty', 'fluent-comments'),
            'login_required'       => __('You must be logged in to post a comment.', 'fluent-comments'),
            // The formatting toolbar under the comment box. Read aloud by
            // screen readers and shown on hover.
            'format_toolbar'       => __('Formatting', 'fluent-comments'),
            'format_bold'          => __('Bold', 'fluent-comments'),
            'format_italic'        => __('Italic', 'fluent-comments'),
            'format_link'          => __('Link', 'fluent-comments'),
            'format_code'          => __('Inline code', 'fluent-comments'),
            'format_code_block'    => __('Code block', 'fluent-comments'),
            'format_quote'         => __('Quote', 'fluent-comments'),
            // Under a long code block in a comment, folded to its first lines.
            'code_show_more'       => __('Show more', 'fluent-comments'),
            'code_show_less'       => __('Show less', 'fluent-comments'),
        ];
    }

    /**
     * A class of the theme's choosing around the section, when it stands in
     * for the theme's comments template.
     *
     * A classic theme's comments.php can wrap its comments in a class that
     * sets their width, and ours replaces that file. The plugin does not
     * guess which class that was for any theme, the default ones included:
     * what it draws is the same on every theme. The section already carries
     * comments-area, the class most themes size their comments by; a theme
     * that uses another names it with the fluent_comments/container_class
     * filter, which is passed the template's slug.
     *
     * @return string
     */
    public static function themeContainerClass()
    {
        $template = get_template();
        $class = (string)apply_filters('fluent_comments/container_class', '', $template);

        $classes = preg_split('/\s+/', trim($class), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_filter(array_map('sanitize_html_class', $classes)));
    }

    /**
     * Turn block colour attributes into scoped CSS custom properties.
     *
     * @param array $attributes
     * @return string
     */
    public static function buildCssVariables($attributes)
    {
        $map = [
            'primaryColor'        => '--fcom-text-link',
            'textColor'           => '--fcom-primary-text',
            'cardBackgroundColor' => '--fcom-secondary-content-bg',
        ];

        $vars = [];

        foreach ($map as $attribute => $property) {
            if (empty($attributes[$attribute])) {
                continue;
            }

            $value = self::sanitizeCssValue($attributes[$attribute]);

            if ($value !== '') {
                $vars[] = $property . ': ' . $value;
            }
        }

        if (isset($attributes['borderRadius'])) {
            $vars[] = '--fcom-radius: ' . intval($attributes['borderRadius']) . 'px';
        }

        return implode('; ', $vars);
    }

    /**
     * Colours come from the block editor, but attributes can be forged in
     * post content, so only keep characters a colour value can contain.
     *
     * @param string $value
     * @return string
     */
    private static function sanitizeCssValue($value)
    {
        if (!is_scalar($value)) {
            return '';
        }

        return trim(preg_replace('/[^a-zA-Z0-9#(),.%\s\-]/', '', (string)$value));
    }
}
