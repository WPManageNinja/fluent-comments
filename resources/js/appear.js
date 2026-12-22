/**
 * A comment that arrives after the page is up - the first load, Load more,
 * a re-sort, one just posted - fades in rather than popping in over the
 * placeholder it replaces. Not on mount (app.js mounts with intro off), so
 * comments put in the page do not flash when the app takes them over.
 * Nothing moves either way: opacity only.
 */
export function appear() {
    const still = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;

    return {
        duration: still ? 0 : 240,
        css: (t) => `opacity: ${t}`
    };
}
