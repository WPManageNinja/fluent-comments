<script>
    import { foldCode } from './fold-code.js';
    import { appear } from './appear.js';
    import CommentList from './CommentList.svelte';
    import CommentForm from './CommentForm.svelte';

    let {
        comment,
        documentId,
        maxDepth = 1,
        commentsOpen = false,
        showAvatar = true,
        oncommentcountchanged
    } = $props();

    const i18n = window.fluentCommentVars.i18n;

    const depth = $derived(comment.depth || 1);
    const canReply = $derived(commentsOpen && depth < maxDepth);

    let showingForm = $state(false);

    function toggleReplyForm(event) {
        event.preventDefault();
        showingForm = !showingForm;
    }

    function handleNewComment(newComment) {
        comment.children = [...(comment.children || []), newComment];
        showingForm = false;
        oncommentcountchanged?.();
    }
</script>

{#if comment.hidden}
<!-- A comment that is not shown, standing in for the approved replies under
     it; see Frontend::renderCommentList(). -->
<li class="flc_comment flc_comment_hidden" id="comment_{comment.ID}" in:appear|global>
    <article class="flc_body">
        {#if showAvatar}
            <div class="flc_avatar"><div class="flc_comment_author"></div></div>
        {/if}
        <div class="flc_comment__details" id="comment-{comment.ID}">
            <p class="flc_hidden_note">{i18n.comment_not_shown}</p>
        </div>
    </article>

    <CommentList
        comments={comment.children}
        depth={depth + 1}
        {documentId}
        {maxDepth}
        {commentsOpen}
        {showAvatar}
        {oncommentcountchanged}
    />
</li>
{:else}
<li class={comment.by_post_author ? 'flc_comment flc_by_author' : 'flc_comment'} id="comment_{comment.ID}" in:appear|global>
    <article class="flc_body">
        {#if showAvatar}
            <div class="flc_avatar">
                <div class="flc_comment_author">
                    {#if comment.monogram}
                        <span class="flc_monogram" style="--_hue:{comment.monogram.hue}" aria-hidden="true">{comment.monogram.text}</span>
                    {/if}
                    {#if comment.avatar}
                        <img alt="" src={comment.avatar} loading="lazy" decoding="async" />
                    {/if}
                </div>
            </div>
        {/if}
        <!-- comment-N is core's anchor; see Frontend::renderCommentList(). -->
        <div class="flc_comment__details" id="comment-{comment.ID}">
            <div class="crayons-card">
                <div class="comment__header">
                    <b class="fn">{comment.author}</b>
                    {#if comment.by_post_author}
                        <span class="flc_badge">{i18n.author_badge}</span>
                    {/if}
                    {#if comment.reply_to}
                        <a class="flc_reply_to" href="#comment-{comment.parent_id}">
                            <span class="flc_sr-only">{i18n.in_reply_to}</span>
                            <span class="flc_reply_to_arrow" aria-hidden="true">→</span>{comment.reply_to}
                        </a>
                    {/if}
                    <span class="flc_dot" role="presentation">•</span>
                    <a class="flc_permalink" href="#comment-{comment.ID}"><time datetime={comment.date} title={comment.full_date || undefined}>{comment.human_date}</time></a>
                </div>
                <div class="flc_comment-content" use:foldCode={comment.content}>
                    <!-- eslint-disable-next-line svelte/no-at-html-tags -- run through the WordPress comment_text filters -->
                    {@html comment.content}
                    {#if comment.unapproved}
                        <p class="comment-awaiting-moderation">{i18n.awaiting_moderation}</p>
                    {/if}
                </div>
            </div>
            {#if canReply}
                <div class="comment_footer">
                    <a onclick={toggleReplyForm} href="#reply">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" fill="currentColor" height="24" role="img" aria-labelledby="reply-icon-{comment.ID}" class="crayons-icon reaction-icon not-reacted">
                            <title id="reply-icon-{comment.ID}">{i18n.reply}</title>
                            <path d="M10.5 5h3a6 6 0 110 12v2.625c-3.75-1.5-9-3.75-9-8.625a6 6 0 016-6zM12 15.5h1.5a4.501 4.501 0 001.722-8.657A4.5 4.5 0 0013.5 6.5h-3A4.5 4.5 0 006 11c0 2.707 1.846 4.475 6 6.36V15.5z"></path>
                        </svg>
                        <span class="reply_text">{i18n.reply}</span>
                    </a>
                </div>
            {/if}
        </div>
    </article>

    <CommentList
        comments={comment.children}
        depth={depth + 1}
        {documentId}
        {maxDepth}
        {commentsOpen}
        {showAvatar}
        {oncommentcountchanged}
    />

    {#if showingForm}
        <div class="flc_child_form">
            <CommentForm
                willScroll={true}
                threadId={comment.ID}
                oncreated={handleNewComment}
                {documentId}
                {showAvatar}
            />
        </div>
    {/if}
</li>
{/if}
