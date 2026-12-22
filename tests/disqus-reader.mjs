/**
 * Reading a Disqus export in the browser (resources/admin/src/lib/disqus.js).
 *
 * The reader came from the hosted dashboard, which has its own tests for
 * the parsing itself. These are for what the plugin added and relies on:
 * the thread's <id>, where Disqus's WordPress plugin writes the post's ID;
 * which addresses and accounts are offered; and requests of whole threads.
 *
 *     node tests/disqus-reader.mjs
 */

import { gzipSync } from 'node:zlib';
import { parseDisqusXml, parseDisqusStream, summarize, usernames, toBatches, hostOf } from '../resources/admin/src/lib/disqus.js';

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

const post = (id, thread, { parent = '', name = 'Reader', username = '', anonymous = false, deleted = false, spam = false, at = '2015-01-01T10:00:00Z', message = '&lt;p&gt;Hello&lt;/p&gt;' } = {}) => `
<post dsq:id="${id}">
<id />
<message>${message}</message>
<createdAt>${at}</createdAt>
<isDeleted>${deleted}</isDeleted>
<isSpam>${spam}</isSpam>
<author>
<name>${name}</name>
<isAnonymous>${anonymous}</isAnonymous>
${username ? `<username>${username}</username>` : ''}
</author>
<thread dsq:id="${thread}" />
${parent ? `<parent dsq:id="${parent}" />` : ''}
</post>`;

const thread = (id, identifier, link) => `
<thread dsq:id="${id}">
<id>${identifier}</id>
<forum>example</forum>
<category dsq:id="1" />
<link>${link}</link>
<title>Post ${id}</title>
<message />
<createdAt>2011-11-02T16:43:51Z</createdAt>
<author><name>Owner</name><isAnonymous>false</isAnonymous><username>owner</username></author>
<isClosed>false</isClosed>
<isDeleted>false</isDeleted>
</thread>`;

// Shaped like a real export: escaped HTML in <message>, not CDATA; an id
// with no space; empty threads from a staging copy.
const xml = `<?xml version="1.0" encoding="utf-8"?>
<disqus xmlns="http://disqus.com" xmlns:dsq="http://disqus.com/disqus-internals">
<category dsq:id="1"><forum>example</forum><title>General</title><isDefault>true</isDefault></category>
${thread('100', '55 https://site.test/?p=55', 'https://site.test/menu')}
${thread('101', '76http://site.test/?p=76', 'https://www.site.test/map')}
${thread('102', '', 'https://staging.site.test/menu')}
${thread('103', '9 http://old.test/?p=9', 'http://old.test/older')}
${thread('104', '', 'https://spam-only.test/x')}
${post('1', '100', { name: 'Lena Park', username: 'lena_park', message: '&lt;p&gt;a &amp;lt;div&amp;gt; b&lt;/p&gt;' })}
${post('2', '100', { parent: '1', name: 'Ana', username: 'ana' })}
${post('3', '101', { name: 'Lena Park', username: 'lena_park' })}
${post('4', '101', { name: 'Guest' , anonymous: true, username: 'lena_park' })}
${post('5', '101', { name: 'Spammer', username: 'spammer', spam: true })}
${post('6', '101', { name: 'Gone', username: 'gone', deleted: true })}
${post('7', '103', { name: 'Old Reader', username: 'old' })}
${post('8', '104', { name: 'Bot', username: 'bot', spam: true })}
</disqus>`;

const data = parseDisqusXml(xml);

console.log('The export');
check('every thread keeps its id, Disqus\'s plugin\'s "ID guid"', data.threads.map(t => t.identifier).join('|') === '55 https://site.test/?p=55|76http://site.test/?p=76||9 http://old.test/?p=9|');
check('a comment\'s words arrive as the HTML Disqus wrote, its own escaping kept', data.posts[0].message === '<p>a &lt;div&gt; b</p>');
check('a reply knows its parent', data.posts[1].parent === '1' && data.posts[0].parent === '');
check('author, username and whether anonymous', data.posts[3].name === 'Guest' && data.posts[3].anonymous === true && data.posts[0].username === 'lena_park');

const fromGzip = await parseDisqusStream(new Blob([gzipSync(Buffer.from(xml))]).stream());
check('a gzipped file reads the same', JSON.stringify(fromGzip) === JSON.stringify(data));

console.log('\nWhat is offered');
const summary = summarize(data);
check('live comments, deleted and spam counted apart', summary.comments === 5 && summary.deleted === 1 && summary.spam === 2);
check('only addresses with live comments, www and all counted as one', JSON.stringify(summary.hosts) === JSON.stringify([{ host: 'site.test', comments: 4 }, { host: 'old.test', comments: 1 }]));
check('a host without www', hostOf('https://www.Site.test/x') === 'site.test' && hostOf('mailto:a@b.test') === '' && hostOf('not a link') === '');

const accounts = usernames(data);
check('accounts by how many live comments they wrote', accounts[0].username === 'lena_park' && accounts[0].comments === 2 && accounts[0].name === 'Lena Park');
check('never an anonymous comment typed with a username, nor spam or deleted ones', !accounts.some(a => ['spammer', 'gone'].includes(a.username)) && accounts[0].comments === 2);

console.log('\nWhat is sent');
const batches = toBatches(data, ['site.test']);
const sent = batches.flatMap(b => b.comments.map(c => c.id));
check('only threads on the chosen addresses', sent.join(',') === '1,2,3,4,5,6' && !batches.some(b => b.threads.some(t => t.id === '103')));
check('deleted and spam comments go too: a reply under one must find the comment above it', sent.includes('5') && sent.includes('6'));
check('each thread with its id and link, for the server to find the post', batches[0].threads[0].identifier === '55 https://site.test/?p=55' && batches[0].threads[0].link === 'https://site.test/menu');
check('no empty thread is sent', !batches.some(b => b.threads.some(t => t.id === '102')));

const small = toBatches(data, ['site.test', 'old.test'], { maxPosts: 3 });
check('a thread is never split between requests', small.every(b => b.threads.every(t => b.comments.filter(c => c.thread === t.id).length === data.posts.filter(p => p.thread === t.id).length)));
check('requests stay small when threads allow it', small.length === 3 && small.map(b => b.comments.length).join(',') === '2,4,1');

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
