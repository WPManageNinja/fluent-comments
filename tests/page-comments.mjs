/**
 * With "Put comments in the page for search engines" on, each comment's
 * words are written into the page once, as HTML. The JSON the app mounts
 * from leaves them out, and app.js reads them back from that HTML before it
 * clears it: fillContent() is that step, given a way to look one up.
 *
 *     node tests/page-comments.mjs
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

let fillContent = () => null;

try {
    ({ fillContent } = await import('../resources/js/page-comments.js'));
} catch (e) {
    console.log(`  FAIL resources/js/page-comments.js does not load: ${e.message}`);
}

const words = {
    1: '<p>First.</p>',
    2: '<p>A reply, with <code>code</code>.</p>',
    3: '<p>A reply to the reply.</p>',
    5: '<p>After a placeholder.</p>'
};
const fromPage = (id) => (id in words ? words[id] : null);

const node = (ID, extra = {}) => ({ ID, content: '', children: [], ...extra });
const comments = [
    node(1, { children: [node(2, { children: [node(3)] })] }),
    node(4, { hidden: true, children: [node(5)] }),
    node(6)
];

console.log('\nEvery comment gets its words back from the page');

const filled = fillContent(structuredClone(comments), fromPage) || [];
const find = (list, id) => {
    for (const c of list) {
        if (c.ID === id) return c;
        const inner = find(c.children || [], id);
        if (inner) return inner;
    }
    return null;
};

check('a top level comment', find(filled, 1)?.content === words[1]);
check('a reply', find(filled, 2)?.content === words[2]);
check('a reply to a reply', find(filled, 3)?.content === words[3]);
check('a reply under a placeholder', find(filled, 5)?.content === words[5]);
check('a placeholder stays empty, it has no words', find(filled, 4)?.content === '');
check('one the page does not have stays as it was, rather than breaking', find(filled, 6)?.content === '');

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
