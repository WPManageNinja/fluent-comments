/**
 * Links to one comment: #comment-N, as get_comment_link() writes them.
 */

/**
 * @param {string} hash
 * @returns {string|null} The comment's element id, or null for any other hash.
 */
export function commentIdFromHash(hash) {
    const match = /^#comment-(\d+)$/.exec(hash || '');

    return match ? 'comment-' + match[1] : null;
}

/**
 * Hear a link to a comment followed on the page - only the hash changes,
 * so nothing reloads and the first load's search for it never runs again.
 *
 * @param {Window|EventTarget} target Has location.hash.
 * @param {(id: string) => void} onLink
 * @returns {() => void} Stop listening.
 */
export function watchCommentLinks(target, onLink) {
    const heard = () => {
        const id = commentIdFromHash(target.location.hash);

        if (id) onLink(id);
    };

    target.addEventListener('hashchange', heard);

    return () => target.removeEventListener('hashchange', heard);
}
