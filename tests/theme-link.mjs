/**
 * The section's accent - links in comments, the ring and arrow on a linked
 * comment, the Author badge, Load more, focus - is the colour the theme
 * gives a link where the section is. accentFor() decides from what the
 * browser measured; theme-link.js does the measuring.
 *
 *     node tests/theme-link.mjs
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

let accentFor = () => undefined;

try {
    ({ accentFor } = await import('../resources/js/theme-link.js'));
} catch (e) {
    console.log(`  FAIL resources/js/theme-link.js does not load: ${e.message}`);
}

const text = 'rgb(17, 17, 17)';
const blue = 'rgb(33, 117, 155)';

console.log('\nA theme with coloured links gives the section its accent');

check('blue links: the accent is blue', accentFor(blue, text, 'currentColor') === blue);
check('however the default is spelled', accentFor(blue, text, ' currentcolor ') === blue);

console.log('\nOtherwise it stays as it is');

check('links the colour of the text (Twenty Twenty-Five): nothing to change', accentFor(text, text, 'currentColor') === null);
check('a link the theme makes invisible is no accent', accentFor('rgba(0, 0, 0, 0)', text, 'currentColor') === null);
check('nothing measured: nothing changed', accentFor('', text, 'currentColor') === null);
check('the owner, the block or the theme set the accent: theirs stands', accentFor(blue, text, '#5eead4') === null);

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
