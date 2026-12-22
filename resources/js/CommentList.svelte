<script>
    import CommentBlock from './CommentBlock.svelte';

    /**
     * One level of a thread: the Svelte half of Frontend::renderCommentList().
     *
     * Both the top level list in comments.svelte and every nested list in
     * CommentBlock.svelte render through here, the same way the PHP renderer
     * calls itself for children - so the two have the same shape, and
     * tests/render-parity.mjs can hold them to the same output.
     */
    let {
        comments = [],
        depth = 1,
        documentId,
        maxDepth = 1,
        commentsOpen = false,
        showAvatar = true,
        // A re-sort is on its way: the list dims until it arrives.
        busy = false,
        oncommentcountchanged
    } = $props();
</script>

<!-- Nothing at all for an empty list, as renderCommentList() returns ''. -->
{#if comments?.length}
    <ul class={depth > 1 ? 'flc_comment-list flc_child_comments' : 'flc_comment-list'} aria-busy={busy ? 'true' : undefined}>
        {#each comments as comment (comment.ID)}
            <CommentBlock
                {comment}
                {documentId}
                {maxDepth}
                {commentsOpen}
                {showAvatar}
                {oncommentcountchanged}
            />
        {/each}
    </ul>
{/if}
