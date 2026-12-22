/**
 * Room at the window's edge.
 *
 * The section is as wide as the theme makes it, full width included - that
 * is the theme's call. But a theme that runs its comment area to the edges
 * of the window (Twenty Twenty-One and Twenty Thirteen everywhere,
 * Newspaperly on a phone) put the avatars and the text against the glass.
 * So the content keeps --fcom-edge-gap (16px) clear of each edge: where the
 * theme leaves less, the section adds the difference as padding, and where
 * it leaves that much or more, nothing. No theme is named; it is measured.
 * --fcom-edge-gap: 0 switches it off.
 *
 * The padding goes on .fluent_dynamic_comments, which the app mounts into
 * and so outlives the swap from the server's markup; the theme's own
 * padding on the section is kept and counted.
 */

/**
 * @param {{left: number, right: number}} content Where the section's content starts and ends, in px from the window's left.
 * @param {number} windowWidth Without the scrollbar.
 * @param {number} gap
 * @returns {{left: number, right: number}} Padding to add on each side.
 */
export function edgePadding(content, windowWidth, gap) {
    return {
        left: Math.max(0, Math.ceil(gap - content.left)),
        right: Math.max(0, Math.ceil(gap - (windowWidth - content.right)))
    };
}

const px = (value) => parseFloat(value) || 0;

function keepClear(container) {
    container.style.removeProperty('padding-left');
    container.style.removeProperty('padding-right');

    const wrap = container.querySelector('.fluent_comments_wrap');

    if (!wrap) {
        return;
    }

    const style = getComputedStyle(wrap);
    const gap = px(style.getPropertyValue('--fcom-edge-gap'));

    if (gap <= 0) {
        return;
    }

    const rect = wrap.getBoundingClientRect();
    const pad = edgePadding({
        left: rect.left + px(style.paddingLeft) + px(style.borderLeftWidth),
        right: rect.right - px(style.paddingRight) - px(style.borderRightWidth)
    }, document.documentElement.clientWidth, gap);

    if (pad.left) {
        container.style.setProperty('padding-left', `${pad.left}px`);
    }

    if (pad.right) {
        container.style.setProperty('padding-right', `${pad.right}px`);
    }
}

/**
 * Keep each section's content clear of the window's edges, now and
 * whenever the window or the section changes width.
 *
 * @param {HTMLElement[]} containers .fluent_dynamic_comments elements.
 */
export function keepOffEdges(containers) {
    if (!containers.length) {
        return;
    }

    const run = () => containers.forEach(keepClear);
    run();

    let queued = false;
    const later = () => {
        if (queued) {
            return;
        }

        queued = true;
        requestAnimationFrame(() => {
            queued = false;
            run();
        });
    };

    window.addEventListener('resize', later);

    // The border box, which our own padding does not change: lining up with
    // the post text (text-column.js) or the theme moving its column does.
    if (typeof ResizeObserver !== 'undefined') {
        const observer = new ResizeObserver(later);
        containers.forEach((container) => observer.observe(container, { box: 'border-box' }));
    }
}
