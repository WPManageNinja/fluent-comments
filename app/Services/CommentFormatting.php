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
     * A whole tag. A ">" inside a quoted attribute does not end it.
     */
    const TAG = '<[a-z/!](?:[^>"\']++|"[^"]*"|\'[^\']*\')*+>';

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

        $tags = [];

        // Code that is already a code block is left exactly as it is.
        $parts = preg_split('#(<pre\b[^>]*>.*?</pre>)#is', str_replace("\x00", '', $html), -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $index => $part) {
            if ($index % 2) {
                continue;
            }

            // An attribute can run over several lines, and those are not
            // lines of the comment. Such a tag is set aside whole.
            $part = preg_replace_callback('#' . self::TAG . '#i', function ($match) use (&$tags) {
                if (strpos($match[0], "\n") === false) {
                    return $match[0];
                }

                $tags[] = $match[0];

                return "\x00" . (count($tags) - 1) . "\x00";
            }, $part);

            if ($part === null) {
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

        $html = preg_replace(
            '#<blockquote>\s*(<pre><code>(?:(?!</pre>).)*</code></pre>)\s*</blockquote>#s',
            '$1',
            $html
        );

        return preg_replace_callback('/\x00(\d+)\x00/', function ($match) use ($tags) {
            return $tags[(int)$match[1]];
        }, $html);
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
     * WordPress's own parser reads the tag, never a pattern: a title is free
     * text, and it can hold words that look like an attribute.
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

        $site = self::bareHost($siteHost);
        $tags = new \WP_HTML_Tag_Processor($html);

        // In capitals: WordPress 6.5 finds <a> and <A> by 'A', only <a> by 'a'.
        while ($tags->next_tag('A')) {
            $url = $tags->get_attribute('href');

            if (!is_string($url)
                || !preg_match('#^(?:https?:)?//([^/?\#:]+)#i', trim($url), $host)
                || self::bareHost($host[1]) === $site
            ) {
                continue;
            }

            $tags->set_attribute('target', '_blank');

            $rel = $tags->get_attribute('rel');
            $tokens = is_string($rel) ? preg_split('/\s+/', $rel, -1, PREG_SPLIT_NO_EMPTY) : [];

            if (!in_array('noopener', array_map('strtolower', $tokens), true)) {
                $tokens[] = 'noopener';
                $tags->set_attribute('rel', implode(' ', $tokens));
            }
        }

        return $tags->get_updated_html();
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
