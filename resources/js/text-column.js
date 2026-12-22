/**
 * Lining the comment section up with the post's text, when the owner asks.
 *
 * By default the section is as wide as the theme makes it, full width
 * included: that is the theme's call. "Line comments up with the post text"
 * (Settings) marks every section with .flc_fit_text, and only those are
 * measured. The plugin knows no theme by name: the post's text column is
 * where most of the page's paragraph text sits, and a section wider than it
 * is brought in to it with margins. A section that already fits, or is
 * narrower, is left as the theme drew it, and so is a block aligned wide or
 * full.
 */

// Paragraphs that are not the post's text: the page's furniture, and our
// own comments.
const NOT_TEXT = 'header, footer, nav, aside, form, [role="banner"], [role="contentinfo"], [role="navigation"], [role="complementary"], .widget, .fluent-comments-block';

/**
 * The column most of the paragraph text is in.
 *
 * @param {{left: number, right: number, chars: number}[]} paragraphs
 * @returns {{left: number, right: number}|null}
 */
export function pickColumn(paragraphs) {
    const columns = new Map();

    for (const p of paragraphs) {
        // A line of text, in a box wide enough to be a column.
        if (p.chars < 40 || p.right - p.left < 120) {
            continue;
        }

        const key = `${Math.round(p.left)}:${Math.round(p.right)}`;
        columns.set(key, (columns.get(key) || 0) + p.chars);
    }

    let best = null;
    let most = 0;

    for (const [key, chars] of columns) {
        if (chars > most) {
            most = chars;
            best = key;
        }
    }

    if (!best) {
        return null;
    }

    const [left, right] = best.split(':').map(Number);

    return { left, right };
}

/**
 * How far in each side of the section comes to sit in the column.
 *
 * @param {{left: number, right: number}} box The section's content box, as the theme drew it.
 * @param {{left: number, right: number}} column
 * @returns {{left: number, right: number}|null} null when it fits already, or is not under the column.
 */
export function inset(box, column) {
    const left = Math.max(box.left, column.left);
    const right = Math.min(box.right, column.right);

    // Within the column, give or take a pixel of rounding: nothing to do.
    if (left - box.left <= 1 && box.right - right <= 1) {
        return null;
    }

    // Not under the column - beside it, or only partly under it - so this
    // column is not the one the section belongs to.
    if (right - left < (column.right - column.left) * 0.9) {
        return null;
    }

    return { left: Math.round(left - box.left), right: Math.round(box.right - right) };
}

const px = (value) => parseFloat(value) || 0;

function measureColumn() {
    const paragraphs = [];

    for (const p of document.querySelectorAll('p')) {
        if (p.closest(NOT_TEXT)) {
            continue;
        }

        const chars = p.textContent.trim().length;

        if (!chars) {
            continue;
        }

        const rect = p.getBoundingClientRect();
        paragraphs.push({ left: rect.left, right: rect.right, chars });
    }

    return pickColumn(paragraphs);
}

function fit(section, column) {
    section.style.removeProperty('margin-left');
    section.style.removeProperty('margin-right');
    section.style.removeProperty('max-width');

    if (!column) {
        return;
    }

    // The content box of what the theme drew: its own padding (Twenty
    // Fifteen's, Twenty Fourteen's) is already the gap it wanted.
    const wrap = section.querySelector('.fluent_comments_wrap') || section;

    // Measured again after each step: a theme that spaces its comments in
    // percentages (Twenty Sixteen) moves them as the section narrows, so
    // the first step can overshoot. A few more settle it.
    for (let step = 0; step < 6; step++) {
        const style = getComputedStyle(wrap);
        const rect = wrap.getBoundingClientRect();
        const cut = inset({
            left: rect.left + px(style.paddingLeft) + px(style.borderLeftWidth),
            right: rect.right - px(style.paddingRight) - px(style.borderRightWidth)
        }, column);

        if (!cut) {
            return;
        }

        const own = getComputedStyle(section);
        const outer = section.getBoundingClientRect();
        section.style.setProperty('margin-left', `${px(own.marginLeft) + cut.left}px`);
        section.style.setProperty('margin-right', `${px(own.marginRight) + cut.right}px`);
        section.style.setProperty('max-width', `${Math.max(0, outer.width - cut.left - cut.right)}px`);
    }
}

/**
 * Fit each section the owner asked to line up to the post's text column,
 * now and whenever the page's width changes.
 *
 * @param {HTMLElement[]} sections .fluent-comments-block elements.
 */
export function followTextColumn(sections) {
    sections = sections.filter((section) => section.matches('.flc_fit_text') && !section.matches('.alignwide, .alignfull'));

    if (!sections.length) {
        return;
    }

    const run = () => {
        // Back to the theme's width first, so the column and the section are
        // both measured as the theme draws them.
        sections.forEach((section) => fit(section, null));
        const column = measureColumn();
        sections.forEach((section) => fit(section, column));
    };

    run();

    if (typeof ResizeObserver === 'undefined') {
        return;
    }

    let queued = false;
    let lastWidth = document.documentElement.clientWidth;
    const observer = new ResizeObserver(() => {
        const width = document.documentElement.clientWidth;

        // Only a change of width moves the column; a page growing taller as
        // images load does not.
        if (queued || width === lastWidth) {
            return;
        }

        lastWidth = width;
        queued = true;
        requestAnimationFrame(() => {
            queued = false;
            run();
        });
    });

    observer.observe(document.documentElement);
}
