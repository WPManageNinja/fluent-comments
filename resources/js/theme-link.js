/**
 * The theme's link colour as the section's accent.
 *
 * --fcom-text-link is the accent: links in comments, the ring and arrow on
 * a linked comment, the Author badge, Load more, focus outlines. It starts
 * as the text colour, which on a theme with blue links left a comment's
 * links looking like its text. CSS cannot name "the colour this theme gives
 * a link", so it is measured: a hidden link is put where the section is -
 * inside the theme's own wrapper, outside ours - and the browser says what
 * colour the theme's rules make it. No theme is named.
 *
 * Only when nobody has set the token: the owner's CSS, the block's colour
 * setting and a theme's own rule all stand. Measured again when the page
 * changes mode (a dark mode switch, the system's preference), since the
 * theme's link colour usually changes with it.
 */

const DEFAULT = 'currentcolor';

/**
 * @param {string} link  The colour the theme gives a link there.
 * @param {string} text  The section's text colour.
 * @param {string} token --fcom-text-link as the section has it now.
 * @returns {string|null} The accent to set, or null to leave it.
 */
export function accentFor(link, text, token) {
    if (String(token).trim().toLowerCase() !== DEFAULT) {
        return null;
    }

    if (!link || link === text || link === 'transparent' || /^rgba\(.*,\s*0\)$/.test(link)) {
        return null;
    }

    return link;
}

function measure(container) {
    container.style.removeProperty('--fcom-text-link');

    const wrap = container.querySelector('.fluent_comments_wrap');
    const host = container.parentElement;

    if (!wrap || !host) {
        return;
    }

    const probe = document.createElement('a');
    probe.href = '#';
    probe.textContent = 'x';
    probe.tabIndex = -1;
    probe.setAttribute('aria-hidden', 'true');
    probe.style.cssText = 'position:absolute;visibility:hidden;pointer-events:none';
    host.appendChild(probe);

    const style = getComputedStyle(wrap);
    const accent = accentFor(getComputedStyle(probe).color, style.color, style.getPropertyValue('--fcom-text-link'));
    probe.remove();

    if (accent) {
        container.style.setProperty('--fcom-text-link', accent);
    }
}

/**
 * @param {HTMLElement[]} containers .fluent_dynamic_comments elements.
 */
export function followThemeLinks(containers) {
    if (!containers.length) {
        return;
    }

    const run = () => containers.forEach(measure);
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

    if (typeof matchMedia === 'function') {
        matchMedia('(prefers-color-scheme: dark)').addEventListener?.('change', later);
    }

    // A theme's own mode switch: a class or data attribute on <html> or
    // <body> (the Fluent theme spec's fluent_theme_dark among them).
    if (typeof MutationObserver !== 'undefined') {
        const observer = new MutationObserver(later);
        const attributeFilter = ['class', 'style', 'data-theme', 'data-mode', 'data-color-scheme'];
        observer.observe(document.documentElement, { attributes: true, attributeFilter });

        if (document.body) {
            observer.observe(document.body, { attributes: true, attributeFilter });
        }
    }
}
