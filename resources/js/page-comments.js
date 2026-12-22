/**
 * With "Put comments in the page for search engines" on, the server writes
 * each comment's words into the page once, as HTML, and the JSON the app
 * mounts from leaves them out (Frontend::renderApp()). app.js calls this
 * before it clears that HTML, to put them back.
 *
 * @param {Array} comments The JSON's comments, children included.
 * @param {(id: number) => string|null} contentOf A comment's words as the
 *        page has them, or null when it does not.
 * @returns {Array} The same comments.
 */
export function fillContent(comments, contentOf) {
    for (const comment of comments || []) {
        // A placeholder has no words: it stands in for a comment not shown.
        if (!comment.hidden) {
            const html = contentOf(comment.ID);

            if (typeof html === 'string') {
                comment.content = html;
            }
        }

        fillContent(comment.children, contentOf);
    }

    return comments;
}
