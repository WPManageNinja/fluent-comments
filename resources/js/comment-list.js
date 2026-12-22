/**
 * What the comment list asks the server for, and which answers still count.
 *
 * Three things fetch the list. The first load (when the comments are not
 * in the page) and a sort replace it; Load more - which a link to a later
 * comment repeats - adds to it. Answers come back in any order, so:
 *
 * - An answer counts only if no replacement was asked for after it. A Load
 *   more that set off before Oldest was pressed would otherwise add a batch
 *   of newest-first comments to the end of the oldest-first list, and put
 *   the order back to Newest.
 * - Load more waits while a replacement is on its way: it would ask for the
 *   next batch of the old order.
 * - A sort moves the selection at once and puts it back if it fails, so the
 *   button pressed never claims an order the list is not in.
 * - A first load that fails can be tried again. Nothing else on the page
 *   would fetch the comments: the reader has already scrolled to them.
 * - A replacement keeps what this reader posted while it was on its way. It
 *   was read before their comment was saved, so the comment is not in it.
 *
 * The state is the object passed in: comments.svelte passes a $state
 * object, so every change made here redraws; tests/comment-list.mjs passes
 * a plain one and a fetch it answers by hand.
 *
 * @param {object} state comments, count, open, hasMore, maxDepth,
 *        nextOffset, order, error, sorting, loadingMore, waiting,
 *        fetchingFirst, firstFailed.
 * @param {(query: {offset: number, order: string}) => Promise<object>} fetchList
 * @param {(error: unknown) => string} describeError
 */
export function createCommentList(state, fetchList, describeError = (error) => String(error?.message || error)) {
    // Which replacement the list is on. An answer asked for under an
    // earlier one is out of date.
    let version = 0;

    function apply(response, append) {
        state.comments = append ? mergeComments(state.comments, response.comments) : response.comments;
        state.count = parseInt(response.count, 10) || 0;
        state.open = !!response.comments_open;
        state.hasMore = !!response.has_more;
        state.maxDepth = response.max_depth || state.maxDepth;
        state.nextOffset = response.next_offset ?? state.nextOffset;
        state.order = response.order === 'oldest' ? 'oldest' : 'newest';
    }

    /**
     * @param {number} offset
     * @param {boolean} append Add to the list rather than replace it.
     * @param {string} order
     * @returns {Promise<boolean>} Whether the answer arrived and was used.
     */
    function load(offset = 0, append = false, order = state.order) {
        if (!append) {
            version++;
        }

        const asked = version;
        const heldBefore = new Set(state.comments.map((comment) => comment.ID));

        return fetchList({ offset, order }).then(
            (response) => {
                if (asked !== version) {
                    return false;
                }

                // Posted here while this was on its way, and not in it.
                const answered = new Set((response.comments || []).map((comment) => comment.ID));
                const postedMeanwhile = append
                    ? []
                    : state.comments.filter((comment) => !heldBefore.has(comment.ID) && !answered.has(comment.ID));

                apply(response, append);

                if (postedMeanwhile.length) {
                    state.comments = mergeComments(postedMeanwhile, state.comments);
                    state.count += postedMeanwhile.length;
                }

                state.error = '';

                return true;
            },
            (error) => {
                if (asked === version) {
                    state.error = describeError(error);
                }

                return false;
            }
        );
    }

    function loadMore() {
        if (state.loadingMore || state.sorting || state.fetchingFirst) {
            return Promise.resolve(false);
        }

        state.loadingMore = true;

        return load(state.nextOffset, true).finally(() => {
            state.loadingMore = false;
        });
    }

    function sortBy(next) {
        if (next === state.order || state.sorting) {
            return Promise.resolve(false);
        }

        const previous = state.order;

        state.order = next;
        state.sorting = true;

        return load(0, false, next)
            .then((ok) => {
                if (!ok) {
                    state.order = previous;
                }

                return ok;
            })
            .finally(() => {
                state.sorting = false;
            });
    }

    function loadFirst() {
        if (!state.waiting || state.fetchingFirst) {
            return Promise.resolve(false);
        }

        state.fetchingFirst = true;
        state.firstFailed = false;

        return load(0, false)
            .then((ok) => {
                state.firstFailed = !ok;

                return ok;
            })
            .finally(() => {
                state.fetchingFirst = false;
                state.waiting = false;
            });
    }

    function retryFirst() {
        if (state.fetchingFirst) {
            return Promise.resolve(false);
        }

        state.waiting = true;

        return loadFirst();
    }

    function add(comment) {
        state.comments = [comment, ...state.comments];
        state.count++;
    }

    return { load, loadMore, sortBy, loadFirst, retryFirst, add };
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
