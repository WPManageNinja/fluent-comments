/**
 * A signed-in member's form opened as the default - grey avatar - until the
 * mouse came near, because the session (who is there) was only asked for on
 * intent. The page already says somebody is signed in: WordPress's
 * `logged-in` body class. pageSaysSignedIn() reads it, and the form asks on
 * mount when it does. Asking early means holding a token longer, so
 * tokenIsStale() decides when one is too old to send.
 *
 *     node tests/member-session.mjs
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

// What session.js and ajax.js read when they load.
globalThis.window = { fluentCommentVars: { ajax_url: 'https://example.test/wp-admin/admin-ajax.php' } };
globalThis.document = { cookie: '' };

// The session endpoint: answers every request with a signed-in member.
let requests = 0;
globalThis.XMLHttpRequest = class {
    open() {}
    send() {
        requests++;
        this.status = 200;
        this.response = { token: 't', me: { full_name: 'Lena Park', avatar: 'https://example.test/avatar.png' } };
        setTimeout(() => this.onload(), 0);
    }
};

let pageSaysSignedIn = () => undefined;
let tokenIsStale = () => undefined;
let getSession = () => Promise.reject(new Error('no getSession'));
let onSession = () => () => {};

try {
    const session = await import('../resources/js/session.js');
    pageSaysSignedIn = session.pageSaysSignedIn || pageSaysSignedIn;
    tokenIsStale = session.tokenIsStale || tokenIsStale;
    getSession = session.getSession || getSession;
    onSession = session.onSession || onSession;
} catch (e) {
    console.log(`  FAIL resources/js/session.js does not load: ${e.message}`);
}

const page = (...classes) => ({ body: { classList: { contains: (name) => classes.includes(name) } } });

console.log('\nWhether the page says somebody is signed in');

check('a page drawn for a member (body.logged-in) says so', pageSaysSignedIn(page('single', 'logged-in')) === true);
check('a page drawn for a reader does not', pageSaysSignedIn(page('single', 'postid-7')) === false);
check('nor does a look-alike class', pageSaysSignedIn(page('not-logged-in', 'logged-in-banner')) === false);
check('nor a document with no body yet', pageSaysSignedIn({ body: null }) === false);

console.log('\nWhen a held token is too old to send');

const minute = 60 * 1000;
const issued = 1_000_000;

check('just issued: send it', tokenIsStale(issued, issued, 3600) === false);
check('50 minutes into an hour: send it', tokenIsStale(issued, issued + 50 * minute, 3600) === false);
check('55 minutes into an hour: ask again', tokenIsStale(issued, issued + 55 * minute, 3600) === true);
check('two hours: ask again', tokenIsStale(issued, issued + 120 * minute, 3600) === true);
check('a shorter age set by filter is kept to', tokenIsStale(issued, issued + 10 * minute, 600) === true);
check('no age given: never second-guessed', tokenIsStale(issued, issued + 120 * minute, 0) === false);

console.log('\nWho is signed in reaches the title row');

// The row beside the title is not a form; it hears the session whichever
// form (or the row itself) asked for it.
const heard = [];
const stop = onSession((postId, session) => heard.push([postId, session.me?.full_name, session.me?.avatar]));

await getSession(7).catch(() => {});
check('a session that answers is heard', heard.length === 1);
check('with the post it is for', heard[0]?.[0] === '7');
check('and who is there, with their photo', heard[0]?.[1] === 'Lena Park' && heard[0]?.[2] === 'https://example.test/avatar.png');

await getSession(7).catch(() => {});
check('asked twice, it is still one request', requests === 1);

stop();
await getSession(8).catch(() => {});
check('nothing is heard once it stops listening', heard.length === 1);

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
