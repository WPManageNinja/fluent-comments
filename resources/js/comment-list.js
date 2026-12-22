/**
 * What the comment list asks the server for, and what it does with the
 * answers.
 *
 * The state is the object passed in: comments.svelte passes a $state
 * object, so every change made here redraws; tests/comment-list.mjs passes
 * a plain one and a fetch it answers by hand.
 *
 * @param {object} state comments, count, open, hasMore, maxDepth,
 *        nextOffset, order, error, sorting, loadingMore, waiting,
 *        fetchingFirst.
 * @param {(query: {offset: number, order: string}) => Promise<object>} fetchList
 * @param {(error: unknown) => string} describeError
 */
export function createCommentList(state, fetchList, describeError = (error) => String(error?.message || error)) {
    function apply(response, append) {
        state.comments = append ? mergeComments(state.comments, response.comments) : response.comments;
        state.count = parseInt(response.count, 10) || 0;
        state.open = !!response.comments_open;
        state.hasMore = !!response.has_more;
        state.maxDepth = response.max_depth || state.maxDepth;
        state.nextOffset = response.next_offset ?? state.nextOffset;
        state.order = response.order === 'oldest' ? 'oldest' : 'newest';
    }

    function load(offset = 0, append = false) {
        return fetchList({ offset, order: state.order }).then(
            (response) => {
                apply(response, append);
                state.error = '';
            },
            (error) => {
                state.error = describeError(error);
            }
        );
    }

    function loadMore() {
        if (state.loadingMore) return Promise.resolve();

        state.loadingMore = true;

        return load(state.nextOffset, true).finally(() => {
            state.loadingMore = false;
        });
    }

    function sortBy(next) {
        if (next === state.order || state.sorting) return Promise.resolve();

        state.order = next;
        state.sorting = true;

        return load(0, false).finally(() => {
            state.sorting = false;
        });
    }

    function loadFirst() {
        if (!state.waiting || state.fetchingFirst) return Promise.resolve();

        state.fetchingFirst = true;

        return load(0, false).finally(() => {
            state.fetchingFirst = false;
            state.waiting = false;
        });
    }

    function add(comment) {
        state.comments = [comment, ...state.comments];
        state.count++;
    }

    return { load, loadMore, sortBy, loadFirst, add };
}

/**
 * The server paginates by offset. Anything prepended since the first
 * page was drawn - this visitor's own comment, or somebody else's -
 * shifts that window, so the next page can repeat a comment we already
 * hold. Two of the same ID in a keyed {#each} corrupts the list rather
 * than throwing, so merge on ID instead of concatenating.
 */
export function mergeComments(existing, incoming) {
    const seen = new Set(existing.map((comment) => comment.ID));

    return [...existing, ...incoming.filter((comment) => !seen.has(comment.ID))];
}
