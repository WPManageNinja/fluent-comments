/**
 * The two comment renderers have to agree, element for element.
 *
 * The first page of comments is written into the document twice: as HTML by
 * Frontend::renderCommentList(), for everything that never runs a script, and
 * as JSON that app.js mounts CommentList.svelte from - after emptying the
 * container the HTML was in. Any difference between the two is the page
 * moving under the reader the moment the script runs, and a fix made in one
 * renderer and forgotten in the other ships silently: ServerRenderTest.php
 * only ever sees the PHP half.
 *
 * So this renders the same cases through both and compares the markup as a
 * sequence of tags, attributes and text. Comment markers, attribute order,
 * entity spelling and whitespace between tags are not differences a reader
 * can see, so they are normalised away; everything else counts.
 *
 *     node tests/render-parity.mjs
 */

import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

function comment(id, overrides = {}) {
    return {
        ID: id,
        parent_id: 0,
        depth: 1,
        avatar: 'https://example.test/avatar.png',
        human_date: '3 days ago',
        author: 'Ada Lovelace',
        content: '<p>A perfectly ordinary comment.</p>',
        date: '2026-01-01 00:00:00',
        full_date: 'January 1, 2026 at 12:00 am',
        unapproved: false,
        children: [],
        ...overrides
    };
}

const thread = () => [
    comment(1, {
        children: [
            comment(2, {
                parent_id: 1,
                depth: 2,
                author: 'Grace Hopper',
                children: [comment(3, { parent_id: 2, depth: 3 })]
            })
        ]
    }),
    comment(4)
];

const base = { maxDepth: 5, commentsOpen: true, showAvatars: true };

// A comment that is not shown, standing in for the approved replies under
// it: CommentsRepository sends its ID and nothing else.
const notShown = () => [
    comment(1),
    comment(2, {
        hidden: true,
        author: '',
        content: '',
        avatar: '',
        date: '',
        human_date: '',
        full_date: '',
        children: [comment(3, { parent_id: 2, depth: 2, children: [comment(4, { parent_id: 3, depth: 3 })] })]
    })
];

export const cases = [
    { ...base, name: 'no comments', comments: [] },
    { ...base, name: 'two top level comments', comments: [comment(1), comment(2, { author: 'Grace Hopper' })] },
    { ...base, name: 'a nested thread', comments: thread() },
    { ...base, name: 'a thread at the depth limit', maxDepth: 2, comments: thread() },
    { ...base, name: 'comments closed', commentsOpen: false, comments: thread() },
    { ...base, name: 'avatars off', showAvatars: false, comments: thread() },
    { ...base, name: 'a comment awaiting moderation', comments: [comment(1, { unapproved: true })] },
    { ...base, name: 'a comment by the post author', comments: [comment(1, { by_post_author: true }), comment(2)] },
    {
        ...base,
        name: 'initials: under a photo, and alone where there is no address',
        comments: [
            comment(1, { author: 'Mara Lind', monogram: { text: 'ML', hue: 211 } }),
            comment(2, { author: 'Ivo Brandt', avatar: '', monogram: { text: 'IB', hue: 37 } })
        ]
    },
    {
        ...base,
        name: 'initials: none to make, and ones that need escaping',
        comments: [
            comment(1, { author: '???', avatar: '', monogram: { text: '', hue: 0 } }),
            comment(2, { author: '<B> & co', monogram: { text: '<&', hue: 359 } })
        ]
    },
    { ...base, name: 'initials, avatars off', showAvatars: false, comments: [comment(1, { monogram: { text: 'AL', hue: 5 } })] },
    { ...base, name: 'replies under a comment that is not shown', comments: notShown() },
    { ...base, name: 'replies under a comment that is not shown, avatars off', showAvatars: false, comments: notShown() },
    {
        ...base,
        name: 'replies flattened at the depth limit',
        maxDepth: 2,
        comments: [
            comment(1, {
                children: [
                    comment(2, { parent_id: 1, depth: 2 }),
                    comment(3, { parent_id: 2, depth: 2, reply_to: 'Grace <Hopper> & "Co"' })
                ]
            })
        ]
    },
    {
        ...base,
        name: 'names and dates that need escaping',
        comments: [comment(1, { author: 'O\'Brien & "Sons" <Ltd>', date: '2026-01-01 00:00:00" x="y' })]
    },
    {
        ...base,
        name: 'a body with every kind of markup',
        comments: [
            comment(1, {
                content:
                    '<p>Use <code>wp_kses()</code>:</p>\n<pre><code>if ( $x ) {\n    run();\n}</code></pre>\n' +
                    '<blockquote><p>Quoted.</p></blockquote>\n<ul><li>one</li><li>two</li></ul>\n' +
                    '<p><a href="https://example.test/" rel="nofollow ugc">a link</a></p>'
            })
        ]
    }
];

const strings = {
    title_with_comments: '{count} Comments',
    title_one_comment: '{count} Comment',
    title_no_comments: 'Add your first comment to this post'
};

/**
 * A whole section: Frontend::renderSection() against comments.svelte, which
 * draws the form, the closed notice and Load more around the list.
 */
function section(name, bootstrap = {}, view = {}) {
    return {
        kind: 'section',
        name,
        postId: 7,
        bootstrap: {
            comments: thread(),
            count: 4,
            page: 1,
            has_more: false,
            comments_open: true,
            max_depth: 5,
            must_log_in: false,
            login_message: '',
            ...bootstrap
        },
        view: {
            showTitle: true,
            titleWithComments: strings.title_with_comments,
            titleOneComment: strings.title_one_comment,
            titleNoComments: strings.title_no_comments,
            showAvatars: true,
            anchors: true,
            honeypot: 'flc_hp_test',
            defaultAvatar: 'https://example.test/default-avatar.png',
            ...view
        }
    };
}

cases.push(
    section('section: open, with comments'),
    section('section: open, no comments yet', { comments: [], count: 0 }),
    section('section: one comment', { comments: [comment(1)], count: 1 }),
    section('section: comments load when the reader gets near', { comments: [], count: 151, deferred: true }),
    section('section: one comment, loading', { comments: [], count: 1, deferred: true }),
    section('section: no comments, loading', { comments: [], count: 0, deferred: true }),
    section('section: loading, avatars off', { comments: [], count: 9, deferred: true }, { showAvatars: false }),
    section('section: closed', { comments_open: false }),
    section('section: more to load', { has_more: true }),
    section('section: login required', {
        must_log_in: true,
        login_message: 'You must be <a class="flc_login_link" href="https://example.test/wp-login.php">logged in</a> to post a comment.'
    }),
    section('section: login required, no message', { must_log_in: true }),
    section('section: avatars off', {}, { showAvatars: false }),
    section('section: no title', {}, { showTitle: false }),
    section('section: a second section on the page', {}, { anchors: false }),
    section('section: a four figure count', { count: 1234 })
);

const ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: '\'', bull: '•', nbsp: '\u00a0', hellip: '…' };

function decode(text) {
    return text.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (match, entity) => {
        if (entity[0] === '#') {
            const code = entity[1].toLowerCase() === 'x' ? parseInt(entity.slice(2), 16) : parseInt(entity.slice(1), 10);
            return String.fromCodePoint(code);
        }

        return ENTITIES[entity.toLowerCase()] ?? match;
    });
}

/**
 * Markup as a flat list of what a reader's browser would build from it.
 */
export function tokens(html) {
    const out = [];
    const source = html.replace(/<!--[\s\S]*?-->/g, '');
    const pattern = /<(\/?)([a-zA-Z][\w-]*)((?:\s+[^\s=>/]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+))?)*)\s*\/?>|([^<]+)/g;

    for (const match of source.matchAll(pattern)) {
        if (match[4] !== undefined) {
            const text = decode(match[4]).replace(/\s+/g, ' ').trim();
            if (text) out.push(`text: ${text}`);
            continue;
        }

        if (match[1]) {
            out.push(`</${match[2].toLowerCase()}>`);
            continue;
        }

        const attributes = [...(match[3] || '').matchAll(/([^\s=>/]+)(?:\s*=\s*("[^"]*"|'[^']*'|[^\s>]+))?/g)]
            .map(([, name, value = '""']) => `${name.toLowerCase()}=${JSON.stringify(decode(value.replace(/^["']|["']$/g, '')))}`)
            .sort();

        out.push(`<${match[2].toLowerCase()}${attributes.length ? ' ' + attributes.join(' ') : ''}>`);
    }

    return out;
}

/**
 * Both halves for every case: { name: { php, svelte } }.
 */
export async function renderBoth(list = cases) {
    const php = JSON.parse(
        execFileSync('php', [path.join(root, 'tests/parity/render.php')], { input: JSON.stringify(list) }).toString()
    );

    // What the components and their imports read at render time.
    const sectionView = list.find((testCase) => testCase.kind === 'section')?.view || {};
    globalThis.window = {
        fluentCommentVars: {
            i18n: php.strings,
            show_avatars: true,
            default_avatar: sectionView.defaultAvatar,
            honeypot: sectionView.honeypot,
            max_depth: 5,
            token_min_age: 2
        },
        location: { hash: '' }
    };
    globalThis.document = { cookie: '', documentElement: { lang: 'en-US' } };

    const { createServer } = await import('vite');
    const { svelte } = await import('@sveltejs/vite-plugin-svelte');

    const server = await createServer({
        root,
        configFile: false,
        logLevel: 'error',
        appType: 'custom',
        plugins: [svelte()],
        server: { middlewareMode: true, hmr: false, ws: false }
    });

    try {
        const { render } = await server.ssrLoadModule('svelte/server');
        const CommentList = (await server.ssrLoadModule('/resources/js/CommentList.svelte')).default;
        const Comments = (await server.ssrLoadModule('/resources/js/comments.svelte')).default;
        const session = await server.ssrLoadModule('/resources/js/session.js');
        const results = {};

        for (const testCase of list) {
            if (testCase.kind === 'section') {
                // What app.js does before mounting.
                session.seedRenderedLogin(testCase.postId, {
                    mustLogIn: !!testCase.bootstrap.must_log_in,
                    message: testCase.bootstrap.login_message || ''
                });

                const { body } = render(Comments, {
                    props: {
                        documentId: testCase.postId,
                        showAvatars: testCase.view.showAvatars,
                        showTitle: testCase.view.showTitle,
                        titleWithComments: '',
                        titleNoComments: '',
                        anchors: testCase.view.anchors,
                        bootstrap: structuredClone(testCase.bootstrap)
                    }
                });

                results[testCase.name] = { php: php.cases[testCase.name], svelte: body };
                continue;
            }

            const { body } = render(CommentList, {
                props: {
                    comments: structuredClone(testCase.comments),
                    documentId: 7,
                    maxDepth: testCase.maxDepth,
                    commentsOpen: testCase.commentsOpen,
                    showAvatar: testCase.showAvatars
                }
            });

            results[testCase.name] = { php: php.cases[testCase.name], svelte: body };
        }

        return results;
    } finally {
        await server.close();
    }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    const results = await renderBoth();
    let passed = 0;
    let failed = 0;

    console.log('\nThe PHP and Svelte renderers draw the same markup (lists, then whole sections)\n');

    for (const [name, { php, svelte }] of Object.entries(results)) {
        const a = tokens(php);
        const b = tokens(svelte);
        const at = a.findIndex((token, i) => token !== b[i]);
        const differs = at !== -1 || a.length !== b.length;

        if (!differs) {
            passed++;
            console.log(`  ok   ${name}`);
            continue;
        }

        failed++;
        const i = at === -1 ? Math.min(a.length, b.length) : at;
        console.log(`  FAIL ${name}`);
        console.log(`       first difference at token ${i}:`);
        console.log(`       php:    ${a[i] ?? '(end)'}`);
        console.log(`       svelte: ${b[i] ?? '(end)'}`);
    }

    console.log(`\n${passed} passed, ${failed} failed`);
    process.exit(failed ? 1 : 0);
}
