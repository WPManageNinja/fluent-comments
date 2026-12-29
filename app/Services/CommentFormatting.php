<?php

namespace FluentComments\App\Services;

/**
 * Code, quotes, bold, italic and links in comments, written the way people
 * type them - by hand, or with the toolbar above the comment box.
 *
 * WordPress's comment filter allows <code> and strips <pre>, and nothing
 * turned backticks into either, so a pasted function came back as one
 * paragraph with its indentation gone. A submission through FluentComments
 * now turns a ``` fence into <pre><code>, `backticks` into <code> and lines
 * starting with "> " into a <blockquote>, **two stars** into <strong>,
 * *one star* into <em> and [text](https://...) into a link, escaping what
 * is inside code so it reads exactly as typed. Done on the way in, so the stored comment is
 * plain HTML that every theme, feed and email already knows how to show,
 * and old comments are never reinterpreted.
 */
class CommentFormatting
{
    /**
     * A ``` fence on its own line, an optional language, the code, and a
     * closing fence on its own line.
     */
    const FENCE = '/(^|\n)```[ \t]*[\w#+.\-]*[ \t]*\r?\n(.*?)\r?\n```[ \t]*(?=\r?\n|$)/s';

    /**
     * Whichever comes first, reading left to right: a <pre> or <code> the
     * reader wrote as HTML (group 1, left exactly as it is), or a code span
     * - one or more backticks, the code on one line, the same number of
     * backticks again, as CommonMark has it (groups 2 and 3). One pattern,
     * so `<code>` in backticks is shown as text and a written <code> with a
     * backtick inside stays as written.
     */
    const CODE = '#(<pre\b[^>]*>.*?</pre>|<code\b[^>]*>.*?</code>)|(?<!`)(`+)(?!`)([^\n]+?)(?<!`)\2(?!`)#is';

    /**
     * A quote line: "> " and the text, or a bare ">" for a blank line
     * inside the quote. Not ">text", which is as often an emoticon.
     */
    const QUOTE_LINE = '/^>(?: (.*)|)$/';

    /**
     * [text](https://...): the text on one line, and a web address only -
     * no javascript:, no data:.
     */
    const LINK = '#\[([^\]\n]+)\]\((https?://[^\s()<>]+)\)#i';

    /**
     * Bold and italic, as CommonMark has them for stars: the mark touches
     * the text it wraps and not a word outside it, so 2*3*4 and a * b stay
     * arithmetic and file*.txt stays a file name. One line each. Underscores
     * are never emphasis here: they are in too many names. No /u: the marks
     * are ASCII, and /u turns invalid UTF-8 into a null - a lost comment.
     */
    const BOTH = '/(?<![*\w])\*\*\*(?=[^\s*])(.+?)(?<=[^\s*])\*\*\*(?![*\w])/';
    const BOLD = '/(?<![*\w])\*\*(?=[^\s*])(.+?)(?<=[^\s*])\*\*(?![*\w])/';
    const ITALIC = '/(?<![*\w])\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?![*\w])/';

    /**
     * @param string $text The comment as submitted.
     * @return string
     */
    public static function toHtml($text)
    {
        $text = (string)$text;

        if (strpbrk($text, '`>*[') === false) {
            return $text;
        }

        // Code is set aside first - fences, then any <pre> or <code> the
        // reader wrote as HTML - so nothing inside it is read as a span or
        // a quote, and a quote line can hold code without being split.
        $kept = [];

        $keep = function ($html) use (&$kept) {
            $kept[] = $html;

            return "\x00" . (count($kept) - 1) . "\x00";
        };

        $text = preg_replace_callback(self::FENCE, function ($match) use ($keep) {
            $code = str_replace("\r\n", "\n", $match[2]);

            return $match[1] . $keep('<pre><code>' . self::escape($code) . '</code></pre>');
        }, $text);

        $text = preg_replace_callback(self::CODE, function ($match) use ($keep) {
            if ($match[1] !== '') {
                return $keep($match[1]);
            }

            $code = $match[3];

            // CommonMark: one space either side is padding, so a span can
            // start or end with a backtick.
            if (strlen($code) > 2 && $code[0] === ' ' && substr($code, -1) === ' ') {
                $code = substr($code, 1, -1);
            }

            return $keep('<code>' . self::escape($code) . '</code>');
        }, $text);

        // A link's tags are set aside as soon as they are made, and so is
        // every tag the reader wrote, so a star in an address is not read
        // as emphasis.
        $text = preg_replace_callback(self::LINK, function ($match) use ($keep) {
            return $keep('<a href="' . htmlspecialchars($match[2], ENT_QUOTES, 'UTF-8') . '">') . $match[1] . $keep('</a>');
        }, $text);

        $text = preg_replace_callback('#<[a-z/!][^>]*>#i', function ($match) use ($keep) {
            return $keep($match[0]);
        }, $text);

        $text = preg_replace(self::BOTH, '<strong><em>$1</em></strong>', $text);
        $text = preg_replace(self::BOLD, '<strong>$1</strong>', $text);
        $text = preg_replace(self::ITALIC, '<em>$1</em>', $text);

        $text = self::quotes($text);

        // A fence's placeholder can sit inside a span or a written tag.
        for ($pass = 0; $pass < 3 && strpos($text, "\x00") !== false; $pass++) {
            $text = preg_replace_callback('/\x00(\d+)\x00/', function ($match) use ($kept) {
                return isset($kept[(int)$match[1]]) ? $kept[(int)$match[1]] : '';
            }, $text);
        }

        return $text;
    }

    /**
     * Runs of quote lines to one <blockquote> each.
     *
     * The text inside is left as it is: the comment filter that runs after
     * this treats it like the rest of the comment.
     *
     * @param string $text
     * @return string
     */
    private static function quotes($text)
    {
        if (strpos($text, '>') === false) {
            return $text;
        }

        $out = [];
        $quote = null;

        foreach (preg_split('/\r?\n/', $text) as $line) {
            if (preg_match(self::QUOTE_LINE, $line, $match)) {
                $quote[] = isset($match[1]) ? $match[1] : '';
                continue;
            }

            if ($quote !== null) {
                $out[] = '<blockquote>' . implode("\n", $quote) . '</blockquote>';
                $quote = null;
            }

            $out[] = $line;
        }

        if ($quote !== null) {
            $out[] = '<blockquote>' . implode("\n", $quote) . '</blockquote>';
        }

        return implode("\n", $out);
    }

    /**
     * A line of indented code: four spaces or a tab - spaces and then a tab
     * included - then something.
     */
    const INDENTED = '/^(?: {4,}| *\t)[ \t]*\S/';

    /**
     * A line just above indented code that opens it: ends in { ( or [, or
     * starts as code does - a variable, a comment. Never a line ending in
     * ":" or ";", which is how a sentence introduces code ("check this:")
     * or ends with some ("add e.g. $this->call(X::class);").
     */
    const OPENS = '/[\{\(\[]\s*$|^\s*(?:\$|\/\/|\/\*|<\?php)/';

    /**
     * A signature or a statement head: a lowercase keyword, as code has and
     * a sentence does not, and a closing ")" - "public function x()",
     * "if ($a)". Or a class head, which has no bracket ("class X extends
     * Y"), or a Python def/class head, which ends in ":".
     */
    const SIGNATURE = '/^\s*(?:(?:public|private|protected|static|function|class|abstract|final|interface|trait|if|elseif|else|for|foreach|while|switch|try|catch|namespace)\b.*\)\s*$|(?:(?:abstract|final)\s+)?(?:class|interface|trait)\s+\w+(?:\s+(?:extends|implements)\s+[\w\\\\, ]+)?\s*$|(?:def|class)\s+\w+.*:\s*$)/';

    /**
     * A declaration or a statement on its own line: "private $x;", "use
     * App\X;", "return $y;". A keyword, no sentence stop, a ";" at the end.
     */
    const STATEMENT = '/^\s*(?:public|private|protected|var|const|use|return|echo|require|require_once|include|namespace)\s+[^.!?\s][^!?]*;\s*$/';

    /**
     * Something only code has: a line ending in ; { } ( ) [ or , - or a
     * line starting with a closing bracket, a variable, an arrow (stored
     * as -&gt; and =&gt;), ::, a comment, a call, an HTML tag the reader
     * typed as text, a Blade directive, " = ". Half the lines of a run
     * must have one, so an indented sentence that runs on is not code.
     */
    const CODE_SIGNAL = '/[;{}\(\)\[\],]\s*$|^\s*[}\])]|\$\w|-&gt;|=&gt;|::|\/\/|\/\*|^\s*\*|^\s*#\w|^\s*@\w|&lt;\/?[\w!?]|\w\(|\s=\s/';

    /**
     * An unindented line that closes it: brackets and nothing else.
     */
    const CLOSES = '/^[\}\]\)]+[;,\)]*\s*$|^\?>\s*$/';

    /**
     * Code that lost its code block, shown as code again.
     *
     * Disqus's WordPress sync - and plenty of plain comment forms - stored a
     * code block as plain text: the <pre> went, the indentation stayed, and
     * a browser collapses indentation. This finds what is unmistakably
     * code - a run of at least two lines indented by four spaces or a tab,
     * with the unindented line that opens it ("class X {") and the braces
     * that close it - and wraps it in <pre><code>, shared indent removed. A
     * quote holding nothing but such code was a code block, so it becomes
     * one. Prose is not touched: one indented line, or lines indented by
     * less than four spaces, stay as they are.
     *
     * Runs at display, on content WordPress already filtered on the way
     * in, so it changes nothing stored and nothing is escaped twice.
     *
     * @param string $html
     * @return string
     */
    public static function repairIndentedCode($html)
    {
        $html = (string)$html;

        if (!preg_match('/\n(?: {4,}| *\t)[ \t]*\S/', "\n" . $html)) {
            return $html;
        }

        // A title can hold lines of its own, and they are not the comment's.
        $lines = self::tagsOnOneLine($html);

        if ($lines === null) {
            return $html;
        }

        $html = $lines;

        // Code that is already a code block is left exactly as it is.
        $parts = preg_split('#(<pre\b[^>]*>.*?</pre>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $index => $part) {
            if ($index % 2) {
                continue;
            }

            // A <code> holding several lines was a code block.
            $pieces = preg_split('#(<code>(?:(?!</code>).)*\n(?:(?!</code>).)*</code>)#s', $part, -1, PREG_SPLIT_DELIM_CAPTURE);

            foreach ($pieces as $at => $piece) {
                if ($at % 2) {
                    $code = substr($piece, 6, -7);
                    $code = rtrim(preg_replace('/^[ \t]*\r?\n/', '', $code));
                    $lines = explode("\n", str_replace("\r\n", "\n", $code));
                    $pieces[$at] = '<pre><code>' . implode("\n", self::dedent($lines)) . '</code></pre>';
                } else {
                    $pieces[$at] = self::wrapIndentedRuns($piece);
                }
            }

            $parts[$index] = implode('', $pieces);
        }

        $html = implode('', $parts);

        return preg_replace(
            '#<blockquote>\s*(<pre><code>(?:(?!</pre>).)*</code></pre>)\s*</blockquote>#s',
            '$1',
            $html
        );
    }

    /**
     * @param string $text
     * @return string
     */
    private static function wrapIndentedRuns($text)
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        $count = count($lines);
        $out = [];
        $i = 0;
        // The block this pass last wrote: where it sits in $out, and its
        // lines before dedent, so the next one can join it.
        $last = null;

        while ($i < $count) {
            if (!preg_match(self::INDENTED, $lines[$i])) {
                $out[] = $lines[$i];
                $i++;
                continue;
            }

            // The run: indented lines (any indent, once it has started) and
            // the blank lines between them.
            $end = $i;
            $strict = 0;

            for ($j = $i; $j < $count; $j++) {
                $line = $lines[$j];

                if (trim($line) === '') {
                    continue;
                }

                if (!preg_match('/^[ \t]+\S/', $line)) {
                    break;
                }

                $end = $j;

                if (preg_match(self::INDENTED, $line)) {
                    $strict++;
                }
            }

            $signals = 0;
            $filled = 0;

            for ($j = $i; $j <= $end; $j++) {
                if (trim($lines[$j]) !== '') {
                    $filled++;
                    $signals += preg_match(self::CODE_SIGNAL, $lines[$j]);
                }
            }

            if ($strict < 2 || $signals * 2 < $filled) {
                $out[] = $lines[$i];
                $i++;
                continue;
            }

            // The lines that open it, walking up while they are code: a
            // blank between is fine, a sentence or a tag ends it.
            $start = $i;
            $opener = null;

            for ($k = count($out) - 1, $blank = 0; $k >= 0 && $blank <= 1; $k--) {
                $line = $out[$k];

                if (trim($line) === '') {
                    $blank++;
                    continue;
                }

                $isCode = !preg_match('/^\s*</', $line) && (
                    preg_match(self::OPENS, $line)
                    || preg_match(self::SIGNATURE, $line)
                    || preg_match(self::STATEMENT, $line)
                );

                if (!$isCode) {
                    break;
                }

                $opener = $k;
                $blank = 0;
            }

            $block = array_slice($lines, $start, $end - $start + 1);

            if ($opener !== null) {
                $block = array_merge(array_splice($out, $opener), $block);
            }

            // Then the closing braces, and while brackets are still open any
            // line of code that lost its indent. A sentence ends it.
            $next = $end + 1;
            $open = self::openBrackets($block);

            for ($k = $next, $blank = 0; $k < $count && $blank <= 1; $k++) {
                $line = $lines[$k];

                if (trim($line) === '') {
                    $blank++;
                    continue;
                }

                // A closing brace always belongs: readers miscount theirs.
                $belongs = preg_match(self::CLOSES, $line)
                    || ($open > 0 && (preg_match('/^[ \t]+\S/', $line) || preg_match(self::CODE_SIGNAL, $line)));

                if (!$belongs) {
                    break;
                }

                $taken = array_slice($lines, $next, $k - $next + 1);
                $block = array_merge($block, $taken);
                $open += self::openBrackets($taken);
                $next = $k + 1;
                $blank = 0;
            }

            // Only blank lines since the block before it: the same listing,
            // broken by a comment line at the left edge ("/* Seeder */") or a
            // line of spaces. Markdown keeps indented code that only blank
            // lines separate as one block; so does this.
            if ($last !== null) {
                $gap = array_slice($out, $last['at'] + 1);

                if (!array_filter($gap, function ($line) {
                    return trim($line) !== '';
                })) {
                    $block = array_merge($last['lines'], array_fill(0, count($gap), ''), $block);
                    array_splice($out, $last['at']);
                }
            }

            $last = ['at' => count($out), 'lines' => $block];
            $out[] = '<pre><code>' . implode("\n", self::dedent($block)) . '</code></pre>';
            $i = $next;
        }

        return implode("\n", $out);
    }

    /**
     * Links to another site open in a new tab.
     *
     * A reader who follows a link out of a comment keeps their place in the
     * thread. Every link whose host is not this site's gets target="_blank"
     * and rel "noopener" (so the page it opens cannot reach back into this
     * one), beside whatever rel it had - core's "nofollow ugc" stays. Links
     * to this site, a page on it, a comment (#comment-12) or an email
     * address open where they are.
     *
     * Runs at display, so comments already stored, imported ones included,
     * get it too, and nothing stored changes.
     *
     * @param string $html Comment HTML, already through core's filters.
     * @param string $siteHost This site's host, from home_url().
     * @return string
     */
    public static function openOutgoingLinks($html, $siteHost)
    {
        $html = (string)$html;

        if (stripos($html, '<a') === false) {
            return $html;
        }

        $parts = self::splitTags($html);

        if ($parts === null) {
            return $html;
        }

        $site = self::bareHost($siteHost);

        foreach ($parts as $index => $part) {
            if ($index % 2 && preg_match('/^<a[ \t\n\f\r]/i', $part)) {
                $parts[$index] = self::openInNewTab($part, $site);
            }
        }

        return implode('', $parts);
    }

    /**
     * One <a ...> tag from splitTags(), its attributes read one by one: a
     * title that says "target=" or "rel=" is a title, and is not touched.
     *
     * @param string $tag
     * @param string $site This site's host, from bareHost().
     * @return string
     */
    private static function openInNewTab($tag, $site)
    {
        preg_match_all('#' . self::ATTRIBUTE . '#', $tag, $found, PREG_SET_ORDER);

        $attributes = [];

        // The first of a name is the one a browser goes by.
        foreach ($found as $at => $match) {
            $value = $match[3] ?? '';

            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                $value = (string)substr($value, 1, -1);
            }

            $attributes += [strtolower($match[2]) => ['at' => $at, 'space' => $match[1], 'value' => $value]];
        }

        $url = trim(html_entity_decode($attributes['href']['value'] ?? '', ENT_QUOTES));

        if (!preg_match('#^(?:https?:)?//([^/?\#:]+)#i', $url, $host) || self::bareHost($host[1]) === $site) {
            return $tag;
        }

        $rel = preg_split('/\s+/', $attributes['rel']['value'] ?? '', -1, PREG_SPLIT_NO_EMPTY);

        if (!in_array('noopener', array_map('strtolower', $rel), true)) {
            $rel[] = 'noopener';
        }

        $written = array_column($found, 0);

        foreach (['target' => '_blank', 'rel' => implode(' ', $rel)] as $name => $value) {
            $at = $attributes[$name]['at'] ?? count($written);

            // Escaped for the quotes it is written in, whichever it had.
            $written[$at] = ($attributes[$name]['space'] ?? ' ') . $name . '="' . str_replace('"', '&quot;', $value) . '"';
        }

        return substr($tag, 0, 2) . implode('', $written) . '>';
    }

    /**
     * What HTML counts as space inside a tag. Not \s, which has more in it.
     */
    const SPACE = '[ \t\n\f\r]';

    /**
     * One attribute: the space before it (group 1), its name (2) and its
     * value, quotes included (3).
     */
    const ATTRIBUTE = '(' . self::SPACE . '+)([^ \t\n\f\r"\'<>/=]+)(?:' . self::SPACE . '*=' . self::SPACE . '*("[^"]*"|\'[^\']*\'|[^ \t\n\f\r"\'=<>`]+))?';

    /**
     * A whole tag, or a comment, written so there is only one way to read it.
     * Not an element whose insides a browser does not read as HTML.
     */
    const TAG = '#\G<(?:'
        . '/[a-z][a-z0-9:-]*' . self::SPACE . '*'
        . '|(?!(?:script|style|textarea|title|xmp|iframe|noembed|noframes|noscript|plaintext|svg|math)\b)[a-z][a-z0-9:-]*(?:' . self::ATTRIBUTE . ')*+' . self::SPACE . '*/?'
        . '|!--(?:[^<>-]|-(?!-))*+--'
        . ')>#i';

    /**
     * Comment HTML as text and tags in turn: text, tag, text, tag, text.
     *
     * Everything that changes a comment at display goes through this,
     * because that is after WordPress's filter, which made the comment safe.
     * A title or a cite is the commenter's to fill in, and it can hold what
     * looks like a tag, an attribute, a line of code or a mention. Anything
     * written into one can end it early, and the rest of the words become
     * attributes of the tag - a script, run by whoever opens the comment,
     * the moderator first. So: write in the text, or rebuild a tag from its
     * attributes, and never search the HTML as one string.
     *
     * @param string $html
     * @return string[]|null Null when some of it is not plainly text or a
     *                       tag. Leave such a comment as it is.
     */
    public static function splitTags($html)
    {
        $html = (string)$html;
        $parts = [];
        $from = 0;

        // Any other "<" is text to a browser too.
        while (($found = preg_match('#<[a-z/!?]#i', $html, $open, PREG_OFFSET_CAPTURE, $from)) === 1) {
            $at = $open[0][1];

            if (preg_match(self::TAG, $html, $tag, 0, $at) !== 1) {
                return null;
            }

            $parts[] = substr($html, $from, $at - $from);
            $parts[] = $tag[0];
            $from = $at + strlen($tag[0]);
        }

        if ($found === false) {
            return null;
        }

        $parts[] = (string)substr($html, $from);

        return $parts;
    }

    /**
     * The same HTML with every tag on one line and nothing in its values
     * that looks like a tag, so reading it line by line, or looking for
     * <pre>, never lands inside one. A browser reads the values the same.
     *
     * @param string $html
     * @return string|null Null when splitTags() cannot read it.
     */
    private static function tagsOnOneLine($html)
    {
        $parts = self::splitTags($html);

        if ($parts === null) {
            return null;
        }

        foreach ($parts as $index => $part) {
            if ($index % 2 && strpbrk(substr($part, 1, -1), "<>\r\n") !== false) {
                if ($part[1] !== '!') {
                    $part = preg_replace_callback('/"[^"]*"|\'[^\']*\'/', function ($value) {
                        return strtr($value[0], ['<' => '&lt;', '>' => '&gt;', "\r" => '&#13;', "\n" => '&#10;']);
                    }, $part);
                }

                $parts[$index] = strtr($part, "\r\n", '  ');
            }
        }

        return implode('', $parts);
    }

    /**
     * example.com, whether it was written WWW.Example.com or example.com.
     *
     * @param string $host
     * @return string
     */
    private static function bareHost($host)
    {
        $host = rtrim(strtolower(trim((string)$host)), '.');

        return strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
    }

    /**
     * How many brackets these lines leave open: { ( [ less } ) ].
     *
     * @param string[] $lines
     * @return int
     */
    private static function openBrackets(array $lines)
    {
        $text = implode("\n", $lines);

        return preg_match_all('/[\{\(\[]/', $text) - preg_match_all('/[\}\)\]]/', $text);
    }

    /**
     * Remove the indentation every line shares.
     *
     * @param string[] $lines
     * @return string[]
     */
    private static function dedent(array $lines)
    {
        $shared = null;

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $indent = strspn($line, ' ');
            $shared = $shared === null ? $indent : min($shared, $indent);
        }

        return array_map(function ($line) use ($shared) {
            return trim($line) === '' ? '' : (string)substr($line, (int)$shared);
        }, $lines);
    }

    /**
     * Let <pre> through WordPress's comment filter.
     *
     * Hooked to 'wp_kses_allowed_html' only for the length of our own
     * insert (see CommentSubmission::handle()), and only for the
     * 'pre_comment_content' context, which is the comment body. No
     * attributes: a code block needs none.
     *
     * @param array $tags
     * @param mixed $context
     * @return array
     */
    public static function allowCodeBlocks($tags, $context)
    {
        if ($context !== 'pre_comment_content' || !is_array($tags)) {
            return $tags;
        }

        if (!isset($tags['pre'])) {
            $tags['pre'] = [];
        }

        return $tags;
    }

    /**
     * @param string $code
     * @return string
     */
    private static function escape($code)
    {
        return htmlspecialchars($code, ENT_NOQUOTES, 'UTF-8');
    }
}
