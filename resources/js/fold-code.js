/**
 * Long comments, and long code in a comment, folded behind "Show more".
 *
 * The stylesheet caps every comment's text at --fcom-comment-max-height
 * (when the section says data-fold-long) and every code block at
 * --fcom-code-max-height, in the server's markup and the app's alike, so
 * nothing moves when this runs; before it runs, a long one scrolls inside
 * its box. This then decides, comment by comment: nothing cut off, it is
 * left alone; a few lines cut off, they are shown rather than hidden behind
 * a button; more, it is folded - faded out at the bottom, with a button
 * that opens it and folds it again.
 *
 * One fold per comment: a long comment folds as a whole and the code inside
 * it is left open, so its one Show more opens everything. Two folds stacked
 * would bury the code under a second button.
 */

const i18n = () => window.fluentCommentVars?.i18n || {};

/**
 * @param {number} hidden Pixels below the cap.
 * @param {number} line Its line height in pixels.
 * @returns {'none'|'open'|'fold'}
 */
export function foldFor(hidden, line) {
    const lineHeight = line > 0 ? line : 20;

    if (hidden <= 1) {
        return 'none';
    }

    return hidden < lineHeight * 3 ? 'open' : 'fold';
}

/**
 * What folds in one comment.
 *
 * @param {{hidden: number, line: number}} text The comment's text.
 * @param {Array<{hidden: number, line: number}>} codes Its code blocks.
 * @param {boolean} foldLong Whether long comments fold at all.
 * @returns {{comment: 'none'|'open'|'fold', codes: Array<'none'|'open'|'fold'>}}
 */
export function planFolds(text, codes, foldLong) {
    const comment = foldLong ? foldFor(text.hidden, text.line) : 'none';

    if (comment === 'fold') {
        return { comment, codes: codes.map(() => 'open') };
    }

    return { comment, codes: codes.map((code) => foldFor(code.hidden, code.line)) };
}

/**
 * Where a long comment's fold ends.
 *
 * At its cap, unless that falls just inside a code block: the fade then
 * leaves an empty-looking strip of the box and none of the code. So a
 * block that would add no more than its own cap is shown whole, with the
 * fade falling on what follows it; a longer one, of which too little would
 * show above the fade to read, is left wholly below the fold. And if
 * showing a block whole would put the fade on the top of the next one,
 * the fold ends above that one instead.
 *
 * @param {number} cap The comment's cap, px.
 * @param {Array<{start: number, end: number, line: number, max: number}>} codes Each code block's top and bottom within the comment, its line height and its own cap.
 * @param {number} fade How far up from the fold the text fades, px.
 * @param {number} total The comment's whole height.
 * @returns {number}
 */
export function foldAt(cap, codes, fade, total) {
    const inside = (at) => codes.find((code) => code.start < at && code.end > at);
    const code = inside(cap);

    if (!code) {
        return cap;
    }

    if (code.end - cap <= code.max) {
        const cut = Math.min(total, code.end + fade);
        const next = inside(cut);

        return next ? next.start : cut;
    }

    if (cap - code.start >= fade + 2 * code.line) {
        return cap;
    }

    return code.start;
}

const CHEVRON = '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 9l6 6 6-6"/></svg>';

function label(button, open) {
    const text = open ? i18n().code_show_less : i18n().code_show_more;
    button.innerHTML = `${CHEVRON}<span></span>`;
    button.lastChild.textContent = text || (open ? 'Show less' : 'Show more');
}

const measure = (el) => ({
    hidden: el.scrollHeight - el.clientHeight,
    line: parseFloat(getComputedStyle(el).lineHeight),
});

/**
 * Fold one element: fade it out, and put a row under it - a line, the
 * button, a line - that opens it and folds it again.
 *
 * @param {HTMLElement} el
 * @param {string} folded Class while folded.
 * @param {string} open Class while open.
 * @returns {HTMLElement} The row.
 */
function fold(el, folded, open) {
    el.classList.add(folded);

    const row = document.createElement('div');
    row.className = 'flc_code_more';

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'flc_code_toggle';
    button.setAttribute('aria-expanded', 'false');
    label(button, false);

    button.addEventListener('click', () => {
        const isOpen = el.classList.toggle(open);
        el.classList.toggle(folded, !isOpen);
        button.setAttribute('aria-expanded', String(isOpen));
        row.classList.toggle('flc_code_more_open', isOpen);
        label(button, isOpen);

        // Folding a long one from below it would leave the reader far down
        // the page from where it now ends.
        if (!isOpen && el.getBoundingClientRect().top < 0) {
            el.scrollIntoView({ block: 'start' });
        }
    });

    row.append(button);
    el.after(row);

    return row;
}

/**
 * Svelte action for a comment's content.
 *
 * @param {HTMLElement} node
 */
export function foldCode(node) {
    let rows = [];

    const run = () => {
        rows.forEach((row) => row.remove());
        rows = [];
        node.classList.remove('flc_comment_open', 'flc_comment_folded');
        node.style.removeProperty('--_fold-at');

        const pres = [...node.querySelectorAll('pre')];
        pres.forEach((pre) => pre.classList.remove('flc_code_open', 'flc_code_folded'));

        const foldLong = !!node.closest('[data-fold-long]');
        let text = measure(node);
        const cap = node.clientHeight;
        let cut = cap;

        if (foldLong && text.hidden > 1) {
            // Where it folds, measured as it will be folded: with its code
            // open inside it (one fold per comment).
            const caps = pres.map((pre) => parseFloat(getComputedStyle(pre).maxHeight) || Infinity);
            pres.forEach((pre) => pre.classList.add('flc_code_open'));

            const origin = node.getBoundingClientRect().top - node.scrollTop;
            const codes = pres.map((pre, i) => {
                const rect = pre.getBoundingClientRect();

                return {
                    start: rect.top - origin,
                    end: rect.bottom - origin,
                    line: parseFloat(getComputedStyle(pre).lineHeight) || 20,
                    max: caps[i],
                };
            });

            // The fade: the mask's 7em, in the comment's own size.
            cut = foldAt(cap, codes, 7 * parseFloat(getComputedStyle(node).fontSize), node.scrollHeight);
            text = { hidden: node.scrollHeight - cut, line: text.line };
            pres.forEach((pre) => pre.classList.remove('flc_code_open'));
        }

        const plan = planFolds(text, pres.map(measure), foldLong);

        // Moving the fold down to show a code block whole can leave nothing
        // below it: it was long, and it is open.
        if (plan.comment === 'none' && cut !== cap) {
            plan.comment = 'open';
        }

        if (plan.comment === 'fold' && cut !== cap) {
            node.style.setProperty('--_fold-at', `${cut}px`);
        }

        // Code first: opening a block inside a folded comment changes what
        // there is to fold, not what shows.
        plan.codes.forEach((decision, i) => {
            if (decision === 'open') pres[i].classList.add('flc_code_open');
            if (decision === 'fold') rows.push(fold(pres[i], 'flc_code_folded', 'flc_code_open'));
        });

        if (plan.comment === 'open') node.classList.add('flc_comment_open');
        if (plan.comment === 'fold') rows.push(fold(node, 'flc_comment_folded', 'flc_comment_open'));
    };

    run();

    return {
        update: run,
        destroy: () => rows.forEach((row) => row.remove()),
    };
}
