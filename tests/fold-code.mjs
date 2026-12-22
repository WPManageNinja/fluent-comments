/**
 * Long code in a comment is folded, with a button to open it.
 *
 * A pasted class can run to a hundred lines, and a thread of them is a long
 * scroll past code nobody asked to read. The stylesheet caps a code block at
 * --fcom-code-max-height (both renderers, so nothing moves when the script
 * runs); the script then decides, block by block: nothing cut off, leave it;
 * only a few lines cut off, show them rather than hide them behind a button;
 * more than that, fold it with "Show more".
 *
 *     node tests/fold-code.mjs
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

let foldFor = () => 'missing';
let planFolds = () => ({ comment: 'missing', codes: [] });
let foldAt = () => 'missing';

try {
    const mod = await import('../resources/js/fold-code.js');
    ({ foldFor, planFolds } = mod);
    foldAt = mod.foldAt || foldAt;
} catch (e) {
    console.log(`  (resources/js/fold-code.js did not load: ${e.message.split('\n')[0]})`);
}

console.log('\nWhether a code block is folded');

// 20px lines.
check('nothing cut off: left alone', foldFor(0, 20) === 'none');
check('a pixel of rounding is nothing', foldFor(1, 20) === 'none');
check('two lines cut off: shown, not hidden behind a button', foldFor(40, 20) === 'open');
check('just under three lines: still shown', foldFor(59, 20) === 'open');
check('three lines or more: folded', foldFor(60, 20) === 'fold');
check('a long listing: folded', foldFor(1400, 20) === 'fold');
check('no line height to go by: judged on 20px lines', foldFor(80, 0) === 'fold' && foldFor(30, NaN) === 'open');

console.log('\nOne fold per comment');

// A long comment folds as a whole. Code inside it is then left open, so
// the one Show more opens everything; two folds stacked would bury it.
const longText = { hidden: 400, line: 28 };
const shortText = { hidden: 0, line: 28 };
const longCode = { hidden: 300, line: 20 };
const shortCode = { hidden: 0, line: 20 };

let plan = planFolds(longText, [longCode, shortCode], true);
check('a long comment folds', plan.comment === 'fold');
check('and the code inside it does not fold as well', plan.codes.length === 2 && plan.codes.every(c => c === 'open'));

plan = planFolds(shortText, [longCode], true);
check('a short comment with long code: the code folds', plan.comment === 'none' && plan.codes[0] === 'fold');

plan = planFolds({ hidden: 40, line: 28 }, [longCode], true);
check('a comment cut off by a line or two is shown whole, and its code still folds', plan.comment === 'open' && plan.codes[0] === 'fold');

plan = planFolds(longText, [longCode, shortCode], false);
check('with folding long comments switched off, only code folds', plan.comment === 'none' && plan.codes[0] === 'fold' && plan.codes[1] === 'none');

console.log('\nA fold never ends on a sliver of code');

// px within the comment. The comment's cap is 240; its fade 140; lines 20.
// A code block: where it starts and ends, and its own cap.
const code = (start, end, max = 240) => ({ start, end, line: 20, max });

check('no code: the fold ends at the cap', foldAt(240, [], 140, 1000) === 240);
check('code wholly above or below the cap: the same', foldAt(240, [code(20, 200), code(300, 500)], 140, 1000) === 240);
check('the cap lands at the top of a short block: the whole block shows, and the fade falls on what follows', foldAt(240, [code(230, 400)], 140, 1000) === 540);
check('and when little follows it, everything shows', foldAt(240, [code(230, 400)], 140, 450) === 450);
check('the cap lands at the top of a long listing: the fold ends above it, not on a sliver', foldAt(240, [code(230, 1400)], 140, 1500) === 230);
check('a second block just after the first: the fold ends above it, not on its top', foldAt(240, [code(230, 400), code(450, 700)], 140, 1000) === 450);
check('the cap lands well into a long listing: enough of it shows, the cap stands', foldAt(240, [code(20, 1400)], 140, 1500) === 240);

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
