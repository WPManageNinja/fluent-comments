/**
 * The section keeps the theme's width, full width included, but its
 * content stays --fcom-edge-gap (16px) clear of the window's edges: where
 * the theme leaves less, the section adds the difference, and where it
 * leaves that much or more, nothing. edgePadding() is the arithmetic.
 *
 *     node tests/edge-gap.mjs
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

let edgePadding = () => null;

try {
    ({ edgePadding } = await import('../resources/js/edge-gap.js'));
} catch (e) {
    console.log(`  FAIL resources/js/edge-gap.js does not load: ${e.message}`);
}

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const window390 = 390;

console.log('\nContent against the glass gets room');

check('flush both sides (Twenty Twenty-One): 16 each', same(edgePadding({ left: 0, right: 390 }, window390, 16), { left: 16, right: 16 }));
check('10px from each edge (Twenty Fourteen on a phone): 6 more each', same(edgePadding({ left: 10, right: 380 }, window390, 16), { left: 6, right: 6 }));
check('only one side short: only that side', same(edgePadding({ left: 0, right: 300 }, window390, 16), { left: 16, right: 0 }));
check('past the edge: enough to bring it back to 16', same(edgePadding({ left: -10, right: 390 }, window390, 16), { left: 26, right: 16 }));
check('a fraction short rounds up, so it is never under 16', same(edgePadding({ left: 15.4, right: 374.6 }, window390, 16), { left: 1, right: 1 }));

console.log('\nA theme that leaves room is left alone');

check('16px already: nothing', same(edgePadding({ left: 16, right: 374 }, window390, 16), { left: 0, right: 0 }));
check('a column in the middle of a wide window: nothing', same(edgePadding({ left: 340, right: 940 }, 1280, 16), { left: 0, right: 0 }));

console.log('\nThe gap is a token');

check('a theme can ask for more', same(edgePadding({ left: 0, right: 390 }, window390, 24), { left: 24, right: 24 }));
check('or switch it off with 0', same(edgePadding({ left: 0, right: 390 }, window390, 0), { left: 0, right: 0 }));

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
