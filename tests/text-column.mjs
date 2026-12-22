/**
 * The comment section takes the width of the post's text.
 *
 * A theme sizes its own comments with a class of its own, and ours replaces
 * them, so on a theme that sizes nothing else the same way the section ran
 * the full window under a 610px post (Twenty Twenty-One, Twenty Thirteen,
 * Twenty Twenty). The plugin knows no theme by name, so it measures: the
 * post's text column is where most of the page's paragraph text sits, and
 * a section wider than that is brought in to it. Narrower is left alone.
 *
 *     node tests/text-column.mjs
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

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

let fit = {};

try {
    fit = await import('../resources/js/text-column.js');
} catch (e) {
    console.log(`  (resources/js/text-column.js did not load: ${e.message.split('\n')[0]})`);
}

const pickColumn = fit.pickColumn || (() => 'missing');
const inset = fit.inset || (() => 'missing');

console.log('\nThe post\'s text column is where most of its paragraph text sits');

// Twenty Twenty-One at 1280: the post's paragraphs are 610px, centred; the
// tags line and a short caption sit elsewhere.
check('the column most of the text is in', same(pickColumn([
    { left: 335, right: 945, chars: 400 },
    { left: 335, right: 945, chars: 900 },
    { left: 40, right: 1240, chars: 120 },
    { left: 335, right: 945, chars: 60 }
]), { left: 335, right: 945 }));
check('half a pixel apart is the same column', same(pickColumn([
    { left: 335.4, right: 944.6, chars: 300 },
    { left: 334.8, right: 945.2, chars: 300 },
    { left: 0, right: 1280, chars: 500 }
]), { left: 335, right: 945 }));
check('a post with no real paragraphs has no column', pickColumn([
    { left: 335, right: 945, chars: 12 },
    { left: 0, right: 0, chars: 500 }
]) === null);
check('nor does a page with none at all', pickColumn([]) === null);

console.log('\nA section wider than that column is brought in to it');

// Twenty Twenty-One: the section is the whole window.
check('the full window comes in to the post\'s 610px', same(
    inset({ left: 0, right: 1280 }, { left: 335, right: 945 }),
    { left: 335, right: 335 }
));
// Twenty Sixteen: the post text starts right of its meta column.
check('only on the side that is wider', same(
    inset({ left: 246, right: 1034 }, { left: 471, right: 1034 }),
    { left: 225, right: 0 }
));
// Astra: the comments area is 40px wider than the post's text on each side.
check('a little wider is a little in', same(
    inset({ left: 285, right: 995 }, { left: 325, right: 955 }),
    { left: 40, right: 40 }
));
check('a section that already fits is left alone', inset({ left: 504, right: 978 }, { left: 504, right: 978 }) === null);
check('a pixel either way is a fit', inset({ left: 527, right: 1130 }, { left: 527, right: 1129 }) === null);
check('a narrower section is never widened', inset({ left: 29, right: 361 }, { left: 24, right: 366 }) === null);
// A section placed in a sidebar, beside the post, is not in its column.
check('a section beside the column, not under it, is left alone', inset({ left: 980, right: 1240 }, { left: 335, right: 945 }) === null);
check('nor one that only partly overlaps it', inset({ left: 600, right: 1240 }, { left: 335, right: 945 }) === null);

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
