/**
 * Disqus export reader, from the hosted FluentComments dashboard
 * (apps/dashboard/src/lib/disqus.js), with the thread's <id> kept: Disqus's
 * WordPress plugin writes the post's ID there ("55 https://example.com/?p=55"),
 * which is how the server finds the post. Runs in the browser, so the export
 * is never uploaded whole, and in Node for the tests (tests/disqus-reader.mjs).
 *
 * The export is one XML file (Disqus emails it as .xml.gz):
 *
 *   <disqus xmlns="http://disqus.com" xmlns:dsq="http://disqus.com/disqus-internals">
 *     <category dsq:id="…">…</category>
 *     <thread dsq:id="…">
 *       <id>55 https://example.com/?p=55</id>
 *       <link>https://example.com/post/</link> <title>…</title>
 *       <createdAt>…</createdAt> <isClosed>…</isClosed> <isDeleted>…</isDeleted>
 *     </thread>
 *     <post dsq:id="…">
 *       <message><![CDATA[<p>html</p>]]></message> <createdAt>…</createdAt>
 *       <isDeleted>…</isDeleted> <isSpam>…</isSpam>
 *       <author><name>…</name> <email>…</email> <isAnonymous>…</isAnonymous> <username>…</username></author>
 *       <thread dsq:id="…"/> <parent dsq:id="…"/>
 *     </post>
 *   </disqus>
 *
 * The reader is a small streaming tokenizer, not a DOM: it keeps only the
 * fields above and never holds the whole document as a tree.
 */

const NAMED = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" };

export function decodeXml(s) {
  if (!s.includes('&')) return s;
  return s.replace(/&(#x[0-9a-fA-F]+|#[0-9]+|[a-zA-Z]+);/g, (m, e) => {
    if (e[0] === '#') {
      const code =
        e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10);
      return code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : m;
    }
    return NAMED[e] ?? m;
  });
}

const ATTR = /([^\s=/>]+)\s*=\s*(?:"([^"]*)"|'([^']*)')/g;

/**
 * A push tokenizer: write() text chunks as they arrive, then end().
 * Calls open(name, attrs), close(name) and text(string) with entities decoded.
 */
export function createTokenizer({ open, close, text }) {
  let buf = '';
  let ended = false;

  function run() {
    let pos = 0;
    for (;;) {
      const lt = buf.indexOf('<', pos);
      if (lt === -1) {
        // Hold back text until its end is known (an entity may be split).
        if (ended && pos < buf.length) text(decodeXml(buf.slice(pos)));
        if (ended) pos = buf.length;
        break;
      }
      if (lt > pos) text(decodeXml(buf.slice(pos, lt)));
      pos = lt;
      if (buf.startsWith('<![CDATA[', lt)) {
        const end = buf.indexOf(']]>', lt + 9);
        if (end === -1) break;
        text(buf.slice(lt + 9, end));
        pos = end + 3;
        continue;
      }
      if (buf.startsWith('<!--', lt)) {
        const end = buf.indexOf('-->', lt + 4);
        if (end === -1) break;
        pos = end + 3;
        continue;
      }
      if (buf.startsWith('<?', lt) || buf.startsWith('<!', lt)) {
        const end = buf.indexOf('>', lt + 2);
        if (end === -1) break;
        pos = end + 1;
        continue;
      }
      // An element tag. Attribute values may hold '>', so skip quoted runs.
      let i = lt + 1;
      let quote = '';
      for (; i < buf.length; i++) {
        const ch = buf[i];
        if (quote) {
          if (ch === quote) quote = '';
        } else if (ch === '"' || ch === "'") quote = ch;
        else if (ch === '>') break;
      }
      if (i >= buf.length) {
        if (ended) pos = buf.length; // a broken last tag
        break;
      }
      const raw = buf.slice(lt + 1, i);
      pos = i + 1;
      if (raw[0] === '/') {
        close(raw.slice(1).trim());
        continue;
      }
      const selfClosing = raw.endsWith('/');
      const body = selfClosing ? raw.slice(0, -1) : raw;
      const m = /^([^\s/>]+)/.exec(body);
      if (!m) continue;
      const attrs = {};
      for (const a of body.slice(m[1].length).matchAll(ATTR))
        attrs[a[1]] = decodeXml(a[2] ?? a[3] ?? '');
      open(m[1], attrs);
      if (selfClosing) close(m[1]);
    }
    buf = buf.slice(pos);
  }

  return {
    write(chunk) {
      buf += chunk;
      run();
    },
    end() {
      ended = true;
      run();
    },
  };
}

/** Local name of an element: drops a namespace prefix. */
const local = name => name.slice(name.indexOf(':') + 1);
/** The dsq:id attribute, whatever prefix the export binds to the namespace. */
function dsqId(attrs) {
  for (const k in attrs) if (k === 'id' || k.endsWith(':id')) return attrs[k];
  return '';
}
const bool = v => String(v).trim().toLowerCase() === 'true';

/**
 * Collects threads and posts from tokenizer events.
 * Returns { tokenizer, result() }.
 */
export function createDisqusReader() {
  const threads = new Map();
  const posts = [];
  const stack = [];
  let cur = null; // the thread or post being read
  let text = '';
  let rootSeen = false;

  const tokenizer = createTokenizer({
    open(name, attrs) {
      const n = local(name);
      stack.push(n);
      text = '';
      if (stack.length === 1) rootSeen = n === 'disqus';
      if (stack.length !== 2 && !cur) return;
      if (stack.length === 2 && n === 'thread') {
        cur = {
          kind: 'thread',
          id: dsqId(attrs),
          identifier: '',
          link: '',
          title: '',
          createdAt: '',
          closed: false,
          deleted: false,
        };
      } else if (stack.length === 2 && n === 'post') {
        cur = {
          kind: 'post',
          id: dsqId(attrs),
          thread: '',
          parent: '',
          message: '',
          createdAt: '',
          deleted: false,
          spam: false,
          name: '',
          email: '',
          username: '',
          anonymous: false,
        };
      } else if (cur?.kind === 'post' && stack.length === 3 && n === 'thread')
        cur.thread = dsqId(attrs);
      else if (cur?.kind === 'post' && stack.length === 3 && n === 'parent')
        cur.parent = dsqId(attrs);
    },
    text(t) {
      if (cur) text += t;
    },
    close(name) {
      const n = local(name);
      const depth = stack.length;
      stack.pop();
      if (!cur) return;
      if (depth === 2) {
        if (cur.kind === 'thread') {
          if (cur.id) threads.set(cur.id, cur);
        } else if (cur.id) posts.push(cur);
        cur = null;
        return;
      }
      const value = text;
      text = '';
      if (depth === 3) {
        if (cur.kind === 'thread') {
          if (n === 'id') cur.identifier = value.trim();
          else if (n === 'link') cur.link = value.trim();
          else if (n === 'title') cur.title = value.trim();
          else if (n === 'createdAt') cur.createdAt = value.trim();
          else if (n === 'isClosed') cur.closed = bool(value);
          else if (n === 'isDeleted') cur.deleted = bool(value);
        } else {
          if (n === 'message') cur.message = value;
          else if (n === 'createdAt') cur.createdAt = value.trim();
          else if (n === 'isDeleted') cur.deleted = bool(value);
          else if (n === 'isSpam') cur.spam = bool(value);
        }
      } else if (depth === 4 && cur.kind === 'post' && stack[2] === 'author') {
        if (n === 'name') cur.name = value.trim();
        else if (n === 'email') cur.email = value.trim();
        else if (n === 'username') cur.username = value.trim();
        else if (n === 'isAnonymous') cur.anonymous = bool(value);
      }
    },
  });

  return {
    tokenizer,
    result() {
      if (!rootSeen)
        throw new Error('This is not a Disqus export: the file has no <disqus> element.');
      for (const t of threads.values()) delete t.kind;
      for (const p of posts) delete p.kind;
      return { threads: [...threads.values()], posts };
    },
  };
}

function concatBytes(parts, length) {
  const out = new Uint8Array(length);
  let at = 0;
  for (const p of parts) {
    out.set(p, at);
    at += p.byteLength;
  }
  return out;
}

/** Read a whole export from a string (tests, small files). */
export function parseDisqusXml(xml) {
  const reader = createDisqusReader();
  reader.tokenizer.write(xml);
  reader.tokenizer.end();
  return reader.result();
}

/**
 * Read an export from a stream of bytes, gzipped or not. `onProgress(bytes)`
 * reports how many input bytes were read so far.
 */
export async function parseDisqusStream(byteStream, onProgress = () => {}) {
  // Read the first bytes for gzip detection with the one reader the parse
  // goes on to use. No tee: an unread tee branch would buffer the whole file.
  const source = byteStream.getReader();
  const head = [];
  let headBytes = 0;
  let ended = false;
  while (headBytes < 2) {
    const { value, done } = await source.read();
    if (done) {
      ended = true;
      break;
    }
    head.push(value);
    headBytes += value.byteLength;
  }
  const first = head.length === 1 ? head[0] : concatBytes(head, headBytes);
  const gz = first.byteLength >= 2 && first[0] === 0x1f && first[1] === 0x8b;
  const body = new ReadableStream({
    start(controller) {
      if (first.byteLength) controller.enqueue(first);
      if (ended) controller.close();
    },
    async pull(controller) {
      const { value, done } = await source.read();
      if (done) controller.close();
      else controller.enqueue(value);
    },
    cancel(reason) {
      return source.cancel(reason);
    },
  });
  let read = 0;
  let stream = body.pipeThrough(
    new TransformStream({
      transform(chunk, controller) {
        read += chunk.byteLength;
        onProgress(read);
        controller.enqueue(chunk);
      },
    }),
  );
  if (gz) stream = stream.pipeThrough(new DecompressionStream('gzip'));
  stream = stream.pipeThrough(new TextDecoderStream('utf-8'));
  const reader = createDisqusReader();
  const r = stream.getReader();
  for (;;) {
    const { value, done } = await r.read();
    if (done) break;
    reader.tokenizer.write(value);
  }
  reader.tokenizer.end();
  return reader.result();
}

/* ------------------------------------------------------------- choosing */

/** A thread link's host, lower case and without www. */
export function hostOf(link) {
  try {
    const url = new URL(link);
    if (url.protocol !== 'http:' && url.protocol !== 'https:') return '';
    return url.host.toLowerCase().replace(/^www\./, '');
  } catch {
    return '';
  }
}

/**
 * What the export holds: totals, the date range, and each host its threads
 * link to with how many comments are on them, busiest first. Only hosts
 * with comments are listed - a Disqus forum collects empty threads from
 * every staging copy that ever loaded the embed.
 */
export function summarize({ threads, posts }) {
  const hostOfThread = new Map(threads.map(t => [t.id, hostOf(t.link)]));
  const hosts = new Map();
  let live = 0;
  let spam = 0;
  let deleted = 0;
  let first = '';
  let last = '';
  for (const p of posts) {
    if (p.deleted) deleted++;
    else if (p.spam) spam++;
    else {
      live++;
      if (p.createdAt && (!first || p.createdAt < first)) first = p.createdAt;
      if (p.createdAt && (!last || p.createdAt > last)) last = p.createdAt;
    }
    const host = hostOfThread.get(p.thread) || '';
    if (!hosts.has(host)) hosts.set(host, { host, comments: 0 });
    if (!p.deleted && !p.spam) hosts.get(host).comments++;
  }
  return {
    threads: threads.length,
    comments: live,
    spam,
    deleted,
    first,
    last,
    hosts: [...hosts.values()].filter(h => h.comments).sort((a, b) => b.comments - a.comments),
  };
}

/** The Disqus usernames in the export, with a name and a count each, most comments first. */
export function usernames({ posts }) {
  const found = new Map();
  for (const p of posts) {
    if (!p.username || p.anonymous || p.deleted || p.spam) continue;
    const key = p.username.toLowerCase();
    if (!found.has(key)) found.set(key, { username: p.username, name: p.name, comments: 0 });
    found.get(key).comments++;
  }
  return [...found.values()].sort((a, b) => b.comments - a.comments);
}

/**
 * The threads on the chosen hosts, in requests of whole threads: the server
 * matches a thread's comments against each other, and hangs a reply from a
 * parent sent with it. A thread bigger than a request goes alone.
 */
export function toBatches({ threads, posts }, hosts, { maxPosts = 300, maxBytes = 1_000_000 } = {}) {
  const allowed = new Set(hosts);
  const chosen = threads.filter(t => allowed.has(hostOf(t.link)));
  const byThread = new Map(chosen.map(t => [t.id, []]));
  for (const p of posts) byThread.get(p.thread)?.push(p);
  const batches = [];
  let current = { threads: [], comments: [] };
  let size = 0;
  for (const t of chosen) {
    const list = byThread.get(t.id);
    if (!list.length) continue;
    const bytes = list.reduce((sum, p) => sum + p.message.length + 300, 300);
    if (current.comments.length && (current.comments.length + list.length > maxPosts || size + bytes > maxBytes)) {
      batches.push(current);
      current = { threads: [], comments: [] };
      size = 0;
    }
    current.threads.push({ id: t.id, identifier: t.identifier, link: t.link, title: t.title });
    for (const p of list)
      current.comments.push({
        id: p.id,
        thread: p.thread,
        parent: p.parent,
        createdAt: p.createdAt,
        name: p.name,
        username: p.username,
        anonymous: p.anonymous,
        message: p.message,
        deleted: p.deleted,
        spam: p.spam,
      });
    size += bytes;
  }
  if (current.comments.length) batches.push(current);
  return batches;
}
