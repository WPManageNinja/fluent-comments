/**
 * The comment list's requests (resources/js/comment-list.js): which
 * answers still count, and what a failed one leaves behind.
 *
 * A first load and a sort replace the list; Load more adds to it. Answers
 * arrive in any order, and any of them can fail. The server here is
 * answered by hand, in the order each case needs.
 *
 *     node tests/comment-list.mjs
 */

let passed = 0;
let failed = 0;

function check(label, condition) {
    if (condition) {
        passed++;
        console.log(`  ok   ${label}`);
        return;
    }

    failed++;
    console.log(`  FAIL ${label}`);
}

let createCommentList = () => ({});

try {
    ({ createCommentList } = await import('../resources/js/comment-list.js'));
} catch (e) {
    console.log(`  FAIL resources/js/comment-list.js does not load: ${e.message}`);
}

/** A server that answers only when the test says, each request in turn. */
function server() {
    const asked = [];
    const fetchList = (query) => new Promise((resolve, reject) => asked.push({ query, resolve, reject }));

    return { asked, fetchList };
}

const comment = (ID) => ({ ID, parent_id: 0 });
const ids = (state) => state.comments.map((c) => c.ID).join();
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

function answer(comments, extra = {}) {
    return {
        comments,
        count: comments.length,
        comments_open: true,
        has_more: false,
        next_offset: comments.length,
        order: 'newest',
        max_depth: 5,
        ...extra
    };
}

function state(extra = {}) {
    return {
        comments: [],
        count: 0,
        open: true,
        hasMore: false,
        maxDepth: 5,
        nextOffset: 0,
        order: 'newest',
        error: '',
        sorting: false,
        loadingMore: false,
        waiting: false,
        fetchingFirst: false,
        firstFailed: false,
        ...extra
    };
}

function setUp(extra) {
    const s = state(extra);
    const { asked, fetchList } = server();
    const list = createCommentList(s, fetchList, (error) => error.message);

    return { s, asked, list };
}

console.log('\nLoad more and a sort, both on their way');

{
    // Six conversations, 5 to 10, two to a load.
    const { s, asked, list } = setUp({ comments: [comment(10), comment(9)], count: 6, hasMore: true, nextOffset: 2 });

    list.loadMore();
    list.sortBy('oldest');
    check('Oldest asks from the start, oldest first', asked[1]?.query.offset === 0 && asked[1]?.query.order === 'oldest');

    asked[1]?.resolve(answer([comment(5), comment(6)], { count: 6, has_more: true, next_offset: 2, order: 'oldest' }));
    await settle();
    asked[0]?.resolve(answer([comment(8), comment(7)], { count: 6, has_more: true, next_offset: 4 }));
    await settle();

    check('a Load more that set off before the sort is not added to the sorted list', ids(s) === '5,6');
    check('and the next Load more carries on from the sorted list', s.nextOffset === 2);
    check('nor does it put the order back to Newest', s.order === 'oldest');
    check('Load more is free again', s.loadingMore === false);
}

{
    const { asked, list } = setUp({ comments: [comment(10), comment(9)], count: 4, hasMore: true, nextOffset: 2 });

    list.sortBy('oldest');
    list.loadMore();
    check('Load more waits while a sort is on its way (it would ask for a batch of the old order)', asked.length === 1);
}

console.log('\nA sort that fails');

{
    const { s, asked, list } = setUp({ comments: [comment(10), comment(9)], count: 2 });

    list.sortBy('oldest');
    asked[0]?.reject(new Error('The server did not answer.'));
    await settle();

    check('Newest stays selected, which is still what the list shows', s.order === 'newest');
    check('the reader is told', s.error === 'The server did not answer.');

    list.sortBy('oldest');
    check('pressing Oldest again tries again', asked.length === 2);

    asked[1]?.resolve(answer([comment(9), comment(10)], { order: 'oldest' }));
    await settle();
    check('and works', ids(s) === '9,10' && s.order === 'oldest' && s.error === '');
}

console.log('\nA first load that fails');

{
    const { s, asked, list } = setUp({ waiting: true, count: 3 });

    list.loadFirst();
    asked[0]?.reject(new Error('The server did not answer.'));
    await settle();

    check('the reader is told', s.error === 'The server did not answer.');
    check('and offered another go, since nothing else on the page can fetch them now', s.firstFailed === true);

    if (typeof list.retryFirst === 'function') {
        list.retryFirst();
    }
    check('trying again asks again', asked.length === 2);
    check('and shows them loading meanwhile', s.waiting === true);

    asked[1]?.resolve(answer([comment(3), comment(2), comment(1)]));
    await settle();
    check('the comments arrive, and the offer goes', ids(s) === '3,2,1' && s.firstFailed === false && s.error === '');
}

console.log('\nA comment posted while the list is on its way');

{
    const { s, asked, list } = setUp({ waiting: true, count: 2 });

    list.loadFirst();
    list.add(comment(99));
    // Read before the comment was saved, so it is not in it.
    asked[0]?.resolve(answer([comment(5), comment(4)]));
    await settle();

    check('the new comment stays on the page', ids(s) === '99,5,4');
    check('and in the count', s.count === 3);
}

{
    const { s, asked, list } = setUp({ waiting: true, count: 2 });

    list.loadFirst();
    list.add(comment(99));
    // Read after it was saved: it is in it already.
    asked[0]?.resolve(answer([comment(99), comment(5), comment(4)]));
    await settle();

    check('one the answer already has is not doubled, nor counted twice', ids(s) === '99,5,4' && s.count === 3);
}

console.log('\nWhat already worked still does');

{
    const { s, asked, list } = setUp({ comments: [comment(10), comment(9)], count: 4, hasMore: true, nextOffset: 2 });

    list.loadMore();
    check('Load more asks from where the last load ended', asked[0]?.query.offset === 2 && asked[0]?.query.order === 'newest');
    asked[0]?.resolve(answer([comment(8), comment(7)], { count: 4, next_offset: 4 }));
    await settle();
    check('and adds to the list', ids(s) === '10,9,8,7' && s.hasMore === false && s.nextOffset === 4);
}

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
