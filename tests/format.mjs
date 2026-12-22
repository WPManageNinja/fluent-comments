/**
 * The formatting toolbar above the comment box.
 *
 * Each button puts plain marks around what is selected - the same marks a
 * reader can type, and the ones CommentFormatting::toHtml() turns into HTML
 * when the comment is saved. One button, one meaning: inline code and a code
 * block are two buttons, so nothing is guessed from the selection.
 *
 * applyFormat() says what to put where and what to select after; the form
 * does the typing, so the browser's undo still works.
 *
 *     node tests/format.mjs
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

let applyFormat = () => 'missing';

try {
    ({ applyFormat } = await import('../resources/js/format.js'));
} catch (e) {
    console.log(`  (resources/js/format.js did not load: ${e.message.split('\n')[0]})`);
}

// "a [b] c" style helpers: [ ] is the selection.
function run(marked, kind) {
    const start = marked.indexOf('[');
    const end = marked.indexOf(']') - 1;
    const value = marked.replace('[', '').replace(']', '');
    const r = applyFormat(value, start, end, kind);

    if (!r || typeof r !== 'object') {
        return r === null ? null : 'missing';
    }

    const next = value.slice(0, r.start) + r.text + value.slice(r.end);

    return next.slice(0, r.selStart) + '[' + next.slice(r.selStart, r.selEnd) + ']' + next.slice(r.selEnd);
}

const is = (label, got, want) => {
    check(label, got === want);

    if (got !== want) {
        console.log(`         got  ${JSON.stringify(got)}\n         want ${JSON.stringify(want)}`);
    }
};

console.log('\nBold and italic wrap the selection, and unwrap it');
is('bold', run('make [this] bold', 'bold'), 'make **[this]** bold');
is('italic', run('make [this] soft', 'italic'), 'make *[this]* soft');
is('nothing selected: the marks, with the cursor between', run('x []y', 'bold'), 'x **[]**y');
is('the spaces a double-click picks up stay outside', run('a[ word ]b', 'bold'), 'a **[word]** b');
is('bold again takes it off', run('make **[this]** bold', 'bold'), 'make [this] bold');
is('italic again takes it off', run('a *[b]* c', 'italic'), 'a [b] c');
is('italic on bold text makes it both', run('a **[b]** c', 'italic'), 'a ***[b]*** c');
is('and italic again leaves it bold', run('a ***[b]*** c', 'italic'), 'a **[b]** c');
is('several lines: each line, since the marks are one line each', run('[one\ntwo]', 'bold'), '[**one**\n**two**]');

console.log('\nInline code is backticks; a backtick inside takes two');
is('inline code', run('call [foo()] now', 'code'), 'call `[foo()]` now');
is('nothing selected', run('[]', 'code'), '`[]`');
is('a backtick inside', run('[a ` b]', 'code'), '``[a ` b]``');
is('starting with one, padded', run('[`x]', 'code'), '`` [`x] ``');
is('again takes it off', run('a `[b]` c', 'code'), 'a [b] c');

console.log('\nA code block is fenced on lines of its own, indentation kept');
is('the selected lines', run('Try:\n[  if (x) {\n    y();\n  }]\nThanks', 'codeblock'), 'Try:\n```\n[  if (x) {\n    y();\n  }]\n```\nThanks');
is('part of a line takes the whole line', run('Try: f[oo]\nnext', 'codeblock'), '```\n[Try: foo]\n```\nnext');
is('nothing selected on an empty line: a fence to paste into', run('Look:\n[]', 'codeblock'), 'Look:\n```\n[]\n```');
is('nothing selected mid-line: the fence goes on its own lines', run('ab[]cd', 'codeblock'), 'ab\n```\n[]\n```\ncd');
is('selected with its newline: the newline stays outside', run('[x = 1\n]y', 'codeblock'), '```\n[x = 1]\n```\ny');
is('again takes the fences off', run('```\n[x = 1]\n```', 'codeblock'), '[x = 1]');

console.log('\nA quote is "> " in front of each line');
is('one line', run('[Quoted]', 'quote'), '[> Quoted]');
is('part of a line quotes the line', run('So [he] said', 'quote'), '[> So he said]');
is('several lines, an empty one kept as ">"', run('[one\n\ntwo]', 'quote'), '[> one\n>\n> two]');
is('again takes it off', run('[> one\n>\n> two]', 'quote'), '[one\n\ntwo]');
is('nothing selected on an empty line', run('x\n[]', 'quote'), 'x\n> []');

console.log('\nA link: the text, then the address to fill in');
is('selected text: the address is selected, ready to paste over', run('see [the docs] here', 'link'), 'see [the docs]([https://]) here'.replace('[the docs]([https://])', '[the docs]([https://])'));
is('a selected address: the cursor goes where the text is typed', run('[https://laravel.com]', 'link'), '[[]](https://laravel.com)');
is('nothing selected: the same', run('x []', 'link'), 'x [[]](https://)');
is('across lines a link cannot be made, so nothing changes', run('[a\nb]', 'link'), null);

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
