/**
 * A link to a comment that is not loaded yet - one in a later batch -
 * loads batches until it arrives. The first page load did that; following
 * such a link on the page (only the #hash changes, nothing reloads) did
 * nothing. watchCommentLinks() is what hears it.
 *
 *     node tests/comment-links.mjs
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

let commentIdFromHash = () => undefined;
let watchCommentLinks = () => () => {};

try {
    ({ commentIdFromHash, watchCommentLinks } = await import('../resources/js/comment-links.js'));
} catch (e) {
    console.log(`  FAIL resources/js/comment-links.js does not load: ${e.message}`);
}

console.log('\nWhich comment a link names');

check('#comment-851 names comment 851', commentIdFromHash('#comment-851') === 'comment-851');
check('#comments is the section, not a comment', commentIdFromHash('#comments') === null);
check('#respond neither', commentIdFromHash('#respond') === null);
check('nor an empty hash', commentIdFromHash('') === null);
check('nor something that only starts like one', commentIdFromHash('#comment-851x') === null);

console.log('\nFollowing a link on the page');

const fakeWindow = Object.assign(new EventTarget(), { location: { hash: '' } });
const heard = [];
const stop = watchCommentLinks(fakeWindow, (id) => heard.push(id));

fakeWindow.location.hash = '#comment-851';
fakeWindow.dispatchEvent(new Event('hashchange'));
check('a link to a comment is heard, with its id', heard.join() === 'comment-851');

fakeWindow.location.hash = '#respond';
fakeWindow.dispatchEvent(new Event('hashchange'));
check('a link to the form is not', heard.join() === 'comment-851');

stop();
fakeWindow.location.hash = '#comment-9';
fakeWindow.dispatchEvent(new Event('hashchange'));
check('nothing is heard once the section is gone', heard.join() === 'comment-851');

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
