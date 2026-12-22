<script>
    import { onMount, tick, untrack } from 'svelte';
    import { ajax, errorMessage } from './ajax.js';
    import { commentIdFromHash, watchCommentLinks } from './comment-links.js';
    import { getSession, onSession, pageSaysSignedIn } from './session.js';
    import CommentForm from './CommentForm.svelte';
    import CommentList from './CommentList.svelte';
    import Placeholder from './Placeholder.svelte';

    let {
        documentId,
        showAvatars = true,
        showTitle = true,
        titleWithComments = '',
        titleOneComment = '',
        titleNoComments = '',
        anchors = false,
        bootstrap = null
    } = $props();

    const vars = window.fluentCommentVars;
    const i18n = vars.i18n;

    // $derived rather than a const: showAvatars is a prop, and reading one
    // into plain module state captures its first value and never updates.
    // Fixed at mount() today, but the warning is the compiler pointing at a
    // real trap for whoever makes this component reactive later.
    const avatarsEnabled = $derived(showAvatars && vars.show_avatars !== false);

    // The first page is in the document, and the first render is drawn
    // straight from it rather than from an effect after mount: that render
    // has to match what Frontend::renderSection() already put on the page,
    // element for element, or the page moves when it replaces it. Only a
    // page that arrived without one (an older cached copy, say) shows the
    // loading state and fetches.
    const first = untrack(() => bootstrap);

    let comments = $state(first?.comments || []);
    let commentsCount = $state(parseInt(first?.count, 10) || 0);
    let commentsOpen = $state(!!first?.comments_open);
    let maxDepth = $state(first?.max_depth || vars.max_depth || 1);
    let loading = $state(!first);
    // Comments not in the page load as the reader gets near them.
    let waiting = $state(!!first?.deferred);
    let fetchingFirst = $state(false);
    let rootEl = $state(null);
    let loadingMore = $state(false);
    let hasMore = $state(!!first?.has_more);
    // Where the next load starts, in conversations. Loads differ in how many
    // conversations they hold (about fifty comments each, replies counted),
    // so this is the server's word, not a page number. A page cached before
    // loads worked this way says page and per_page instead.
    let nextOffset = $state(first?.next_offset ?? (first ? (first.page || 1) * (first.per_page || 0) : 0));
    let loadError = $state('');
    // Newest or oldest first. The page is drawn newest first for everybody.
    let order = $state(first?.order === 'oldest' ? 'oldest' : 'newest');
    let sorting = $state(false);
    // Once there is more than one conversation to put in order; the same
    // test as Frontend::renderSortBar().
    // Who is signed in, beside the title: only once the session says, since
    // the page is cached for everybody. Asked for at once when the page says
    // somebody is signed in (the form asks too; it is one request); for
    // anybody else whenever the form asks, which answers here as well.
    let me = $state(null);

    onMount(() => {
        const stop = onSession((postId, session) => {
            if (postId === String(documentId)) {
                me = session.me || null;
            }
        });

        if (pageSaysSignedIn()) {
            getSession(documentId).catch(() => {});
        }

        return stop;
    });

    const canSort = $derived(hasMore || comments.filter((comment) => !comment.parent_id).length > 1);

    // number_format_i18n() on the server; the page's own language here.
    function formatCount(count) {
        const lang = typeof document !== 'undefined' ? document.documentElement.lang : '';

        try {
            return count.toLocaleString(lang || undefined);
        } catch (e) {
            return String(count);
        }
    }

    const title = $derived(
        commentsCount
            ? (commentsCount === 1 && (titleOneComment || !titleWithComments)
                ? titleOneComment || i18n.title_one_comment
                : titleWithComments || i18n.title_with_comments
            ).replace('{count}', formatCount(commentsCount))
            : (titleNoComments || i18n.title_no_comments)
    );

    /**
     * The server paginates by offset. Anything prepended since the first
     * page was drawn - this visitor's own comment, or somebody else's -
     * shifts that window, so the next page can repeat a comment we already
     * hold. Two of the same ID in a keyed {#each} corrupts the list rather
     * than throwing, so merge on ID instead of concatenating.
     */
    function mergeComments(existing, incoming) {
        const seen = new Set(existing.map((comment) => comment.ID));

        return [...existing, ...incoming.filter((comment) => !seen.has(comment.ID))];
    }

    function applyResponse(response, append) {
        comments = append ? mergeComments(comments, response.comments) : response.comments;
        commentsCount = parseInt(response.count, 10) || 0;
        commentsOpen = !!response.comments_open;
        hasMore = !!response.has_more;
        maxDepth = response.max_depth || maxDepth;
        nextOffset = response.next_offset ?? nextOffset;
        order = response.order === 'oldest' ? 'oldest' : 'newest';
    }

    function loadComments(offset = 0, append = false) {
        return ajax(
            'fluent_comment_list',
            { comment_post_ID: documentId, offset, order },
            { method: 'GET' }
        )
            .then((response) => {
                applyResponse(response, append);
                loadError = '';
            })
            .catch((error) => {
                loadError = errorMessage(error, i18n.generic_error);
            });
    }

    function loadMore() {
        if (loadingMore) return;

        loadingMore = true;
        loadComments(nextOffset, true).finally(() => {
            loadingMore = false;
        });
    }

    function sortBy(next) {
        if (next === order || sorting) return;

        order = next;
        sorting = true;
        loadComments(0, false).finally(() => {
            sorting = false;
        });
    }

    function handleNewComment(newComment) {
        comments = [newComment, ...comments];
        commentsCount++;
    }

    function increaseCount() {
        commentsCount++;
    }

    /**
     * A link to one comment - get_comment_link(), a reply email, the View
     * link in wp-admin - is #comment-N on the post. On the first page the
     * browser resolves it by itself. Anywhere later the comment is not in
     * the document yet, so load more until it is, then go to it.
     *
     * Capped, so a link to a comment that is gone (deleted, spam, still
     * held) costs a few requests rather than the whole thread.
     */
    const MAX_LOADS_FOR_LINK = 10;

    /**
     * @param {boolean} justLoaded The first load has just arrived, after the
     *        browser looked for the link and found nothing to go to.
     */
    async function revealLinkedComment(justLoaded = false) {
        const id = commentIdFromHash(window.location.hash);

        if (!id) return;

        let fetched = 0;

        await tick();

        while (!document.getElementById(id) && hasMore && !loadError && fetched < MAX_LOADS_FOR_LINK) {
            fetched++;
            await loadComments(nextOffset, true);
            await tick();
        }

        const el = document.getElementById(id);

        if (!el || (!fetched && !justLoaded)) return;

        // Loaded after the browser gave up on the link, so :target never
        // matched it. The class is the same highlight - on one comment only.
        document.querySelectorAll('.flc_targeted').forEach((other) => other.classList.remove('flc_targeted'));
        el.classList.add('flc_targeted');
        el.scrollIntoView({ block: 'start' });
    }

    function loadFirst() {
        if (!waiting || fetchingFirst) return;

        fetchingFirst = true;
        loadComments(0, false).finally(() => {
            fetchingFirst = false;
            waiting = false;
            revealLinkedComment(true);
        });
    }

    /**
     * The page carries no comments by default; load them once the reader is
     * within a screen of the section, either way, so they are usually there
     * by the time the reader is. A link into the comments loads them at once.
     * A browser without IntersectionObserver loads them straight away.
     */
    function loadOnApproach() {
        if (/^#(comment-\d+|comments|respond)$/.test(window.location.hash || '') || typeof IntersectionObserver === 'undefined' || !rootEl) {
            loadFirst();
            return () => {};
        }

        const observer = new IntersectionObserver(
            (entries) => {
                if (entries.some((entry) => entry.isIntersecting)) {
                    observer.disconnect();
                    loadFirst();
                }
            },
            { rootMargin: '100% 0px 100% 0px' }
        );
        observer.observe(rootEl);

        return () => observer.disconnect();
    }

    /**
     * A link to a comment followed on the page: before the first load, that
     * load (which then goes to it); after, the batches up to it. One already
     * on the page the browser goes to by itself; an earlier highlight goes.
     */
    function followLink() {
        document.querySelectorAll('.flc_targeted').forEach((el) => el.classList.remove('flc_targeted'));

        if (waiting) {
            loadFirst();
            return;
        }

        revealLinkedComment();
    }

    $effect(() => {
        const stopWatching = watchCommentLinks(window, followLink);

        const stopLoading = untrack(() => {
            if (first?.deferred) {
                return loadOnApproach();
            }

            if (first) {
                revealLinkedComment();
                return;
            }

            loadComments().finally(() => {
                loading = false;
                revealLinkedComment();
            });
        });

        return () => {
            stopWatching();
            stopLoading?.();
        };
    });
</script>

<div class="fluent_comments_wrap comments-area" bind:this={rootEl}>
    {#if showTitle || me}
        <div class="flc_head">
            {#if showTitle}
                <h2 class="flc_comments-title">{loading ? i18n.loading : title}</h2>
            {/if}
            {#if me}
                <p class="flc_account">
                    {#if avatarsEnabled && me.avatar}
                        <img class="flc_account_avatar" alt="" src={me.avatar} />
                    {/if}
                    <span class="flc_account_name">{me.full_name}</span>
                </p>
            {/if}
        </div>
    {/if}

    {#if !loading}
        {#if loadError}
            <p class="flc_error">{loadError}</p>
        {/if}

        {#if commentsOpen}
            <!-- Full width, no photo: who is writing shows beside the title. -->
            <CommentForm
                oncreated={handleNewComment}
                {documentId}
                anchorId={anchors ? 'respond' : ''}
                showAvatar={false}
            />
        {:else}
            <p class="flc_comments_closed">{i18n.comments_closed}</p>
        {/if}

        {#if canSort}
            <div class="flc_sort" role="group" aria-label={i18n.sort_label}>
                <button type="button" class="flc_sort_option" aria-pressed={order === 'newest' ? 'true' : 'false'} onclick={() => sortBy('newest')}>{i18n.sort_newest}</button>
                <button type="button" class="flc_sort_option" aria-pressed={order === 'oldest' ? 'true' : 'false'} onclick={() => sortBy('oldest')}>{i18n.sort_oldest}</button>
            </div>
        {/if}

        <CommentList
            {comments}
            {documentId}
            {maxDepth}
            {commentsOpen}
            showAvatar={avatarsEnabled}
            busy={sorting}
            oncommentcountchanged={increaseCount}
        />

        {#if waiting}
            <Placeholder count={commentsCount} showAvatar={avatarsEnabled} label={i18n.loading_comments} />
        {:else if loadingMore}
            <Placeholder count={3} showAvatar={avatarsEnabled} label={i18n.loading_comments} />
        {/if}

        {#if hasMore}
            <div class="flc_load_more">
                <button class="flc_button" disabled={loadingMore} onclick={loadMore}>
                    {loadingMore ? i18n.loading : i18n.load_more}
                </button>
            </div>
        {/if}
    {/if}
</div>
