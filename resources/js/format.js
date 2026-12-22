/**
 * What each button of the comment toolbar does to the text.
 *
 * Plain marks around the selection - the marks a reader can type by hand,
 * and the ones CommentFormatting::toHtml() turns into HTML when the comment
 * is saved. One button, one meaning: inline code and a code block are two
 * buttons, so nothing is guessed from what happens to be selected. Pressing
 * a button again on text it already marked takes the marks off.
 *
 * applyFormat() only works out the change: replace value[start, end) with
 * text, then select [selStart, selEnd). The form makes it through the
 * browser, so undo still works. null means there is nothing to do.
 */

const isSpace = (ch) => ch === ' ' || ch === '\t' || ch === '\n' || ch === '\r';

// The spaces a double-click picks up stay outside the marks: "**word **"
// is not bold.
function trim(value, start, end) {
    while (start < end && isSpace(value[start])) start++;
    while (end > start && isSpace(value[end - 1])) end--;

    return [start, end];
}

// The whole lines a selection touches. A selection that ends just after a
// newline ends on the line before it.
function lines(value, start, end) {
    if (end > start && value[end - 1] === '\n') {
        end--;
    }

    const from = value.lastIndexOf('\n', start - 1) + 1;
    let to = value.indexOf('\n', end);

    return [from, to === -1 ? value.length : to];
}

const run = (text, ch, fromEnd) => {
    let n = 0;

    if (fromEnd) {
        while (text[text.length - 1 - n] === ch) n++;
    } else {
        while (text[n] === ch) n++;
    }

    return n;
};

function change(start, end, text, selStart, selEnd) {
    return { start, end, text, selStart, selEnd };
}

// Each non-empty line marked on its own: the marks are one line each.
function eachLine(value, start, end, mark) {
    const text = value.slice(start, end).split('\n').map((line) => {
        const [a, b] = trim(line, 0, line.length);

        return a === b ? line : line.slice(0, a) + mark(line.slice(a, b)) + line.slice(b);
    }).join('\n');

    return change(start, end, text, start, start + text.length);
}

function emphasis(value, start, end, size) {
    [start, end] = trim(value, start, end);

    if (value.slice(start, end).includes('\n')) {
        const marks = '*'.repeat(size);

        return eachLine(value, start, end, (line) => marks + line + marks);
    }

    // Stars already around it: ** is bold, * is italic, *** is both.
    const around = Math.min(run(value.slice(0, start), '*', true), run(value.slice(end), '*', false));
    const has = size === 2 ? around >= 2 : around % 2 === 1;

    if (has) {
        const inner = value.slice(start, end);

        return change(start - size, end + size, inner, start - size, end - size);
    }

    const marks = '*'.repeat(size);

    return change(start, end, marks + value.slice(start, end) + marks, start + size, end + size);
}

function inlineCode(value, start, end) {
    [start, end] = trim(value, start, end);
    const code = value.slice(start, end);

    if (code.includes('\n')) {
        return eachLine(value, start, end, (line) => fence(line).open + line + fence(line).close);
    }

    if (code && value[start - 1] === '`' && value[end] === '`' && value[start - 2] !== '`' && value[end + 1] !== '`') {
        return change(start - 1, end + 1, code, start - 1, end - 1);
    }

    const { open, close } = fence(code);

    return change(start, end, open + code + close, start + open.length, end + open.length);
}

// One backtick more than the longest run inside, and a space of padding
// when the code starts or ends with one - as CommonMark reads it.
function fence(code) {
    let longest = 0;

    for (const m of code.matchAll(/`+/g)) {
        longest = Math.max(longest, m[0].length);
    }

    const ticks = '`'.repeat(longest + 1);
    const pad = code.startsWith('`') || code.endsWith('`') ? ' ' : '';

    return { open: ticks + pad, close: pad + ticks };
}

function codeBlock(value, start, end) {
    if (start === end) {
        const before = start === 0 || value[start - 1] === '\n' ? '' : '\n';
        const after = start === value.length || value[start] === '\n' ? '' : '\n';
        const at = start + before.length + 4;

        return change(start, end, `${before}\`\`\`\n\n\`\`\`${after}`, at, at);
    }

    const [from, to] = lines(value, start, end);
    const block = value.slice(from, to);

    // Already fenced: the line above opens a fence, the line below closes it.
    const above = value.lastIndexOf('\n', from - 2) + 1;
    const opening = from > 0 ? value.slice(above, from - 1) : null;
    const belowEnd = value.indexOf('\n', to + 1);
    const closing = to < value.length ? value.slice(to + 1, belowEnd === -1 ? value.length : belowEnd) : null;

    if (opening !== null && closing !== null && /^```[\w#+.-]*\s*$/.test(opening) && /^```\s*$/.test(closing)) {
        const removeTo = belowEnd === -1 ? value.length : belowEnd;

        return change(above, removeTo, block, above, above + block.length);
    }

    return change(from, to, `\`\`\`\n${block}\n\`\`\``, from + 4, from + 4 + block.length);
}

function quote(value, start, end) {
    const [from, to] = lines(value, start, end);
    const block = value.slice(from, to);

    if (block === '') {
        return change(from, to, '> ', from + 2, from + 2);
    }

    const rows = block.split('\n');
    const quoted = rows.every((row) => /^>( |$)/.test(row));
    const text = rows.map((row) => {
        if (quoted) {
            return row.replace(/^> ?/, '');
        }

        return row === '' ? '>' : `> ${row}`;
    }).join('\n');

    return change(from, to, text, from, from + text.length);
}

function link(value, start, end) {
    [start, end] = trim(value, start, end);
    const selected = value.slice(start, end);

    if (selected.includes('\n')) {
        return null;
    }

    if (/^https?:\/\/\S+$/.test(selected)) {
        return change(start, end, `[](${selected})`, start + 1, start + 1);
    }

    if (!selected) {
        return change(start, end, '[](https://)', start + 1, start + 1);
    }

    const at = start + selected.length + 3;

    return change(start, end, `[${selected}](https://)`, at, at + 'https://'.length);
}

/**
 * @param {string} value The comment box's text.
 * @param {number} start Selection start.
 * @param {number} end Selection end.
 * @param {'bold'|'italic'|'code'|'codeblock'|'quote'|'link'} kind
 * @returns {{start: number, end: number, text: string, selStart: number, selEnd: number}|null}
 */
export function applyFormat(value, start, end, kind) {
    switch (kind) {
        case 'bold':
            return emphasis(value, start, end, 2);
        case 'italic':
            return emphasis(value, start, end, 1);
        case 'code':
            return inlineCode(value, start, end);
        case 'codeblock':
            return codeBlock(value, start, end);
        case 'quote':
            return quote(value, start, end);
        case 'link':
            return link(value, start, end);
        default:
            return null;
    }
}
