<?php
/**
 * Readers can post code.
 *
 * WordPress's comment filter allows <code> but strips <pre>, and nothing
 * turned the backticks people actually type into either. A reader who
 * pasted a function got it back as one run-on paragraph with its
 * indentation gone - on a blog whose comments are mostly about code.
 *
 * So a submission through FluentComments turns ``` fences into a code
 * block, `backticks` into inline code and > lines into a quote, escaping
 * what is inside code so it shows as typed, and <pre> is allowed through
 * the comment filter for the length of our insert.
 *
 *     php tests/CommentFormattingTest.php
 */

define('ABSPATH', __DIR__);

require_once __DIR__ . '/../app/Services/CommentFormatting.php';

use FluentComments\App\Services\CommentFormatting;

$passed = 0;
$failed = 0;

function check($label, $condition)
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo "  ok   $label\n";
        return;
    }

    $failed++;
    echo "  FAIL $label\n";
}

function md($text)
{
    return CommentFormatting::toHtml($text);
}

echo "\nA fenced block becomes a code block, exactly as typed\n";

$fenced = md("Try this:\n\n```php\nif (\$x) {\n    run('a', \"b\");\n}\n```\n\nThanks");
check('it is a pre around a code', strpos($fenced, "<pre><code>if (\$x) {\n    run('a', \"b\");\n}</code></pre>") !== false);
check('the indentation is kept', strpos($fenced, "\n    run(") !== false);
check('the text around it is untouched', strpos($fenced, "Try this:\n\n") === 0 && substr($fenced, -8) === "\n\nThanks");
check('the fence lines are gone', strpos($fenced, '```') === false);

$markup = md("```\n<div class=\"x\">&amp; </div>\n```");
check('markup inside is shown, not run', strpos($markup, '<pre><code>&lt;div class="x"&gt;&amp;amp; &lt;/div&gt;</code></pre>') !== false);

$backslashes = md("```\nuse Acme\\Billing\\Invoice;\n```");
check('backslashes survive', strpos($backslashes, 'Acme\\Billing\\Invoice') !== false);

$two = md("```\none\n```\nand\n```\ntwo\n```");
check('two blocks stay two blocks', substr_count($two, '<pre><code>') === 2 && strpos($two, "\nand\n") !== false);

$crlf = md("```\r\nline\r\n```");
check('Windows line endings are fine', strpos($crlf, '<pre><code>line</code></pre>') !== false);

echo "\nBackticks become inline code\n";

check('a word in backticks', md('Call `wp_kses()` first') === 'Call <code>wp_kses()</code> first');
check('escaped inside', md('Use `<br>` here') === 'Use <code>&lt;br&gt;</code> here');
check('two on one line', md('`a` and `b`') === '<code>a</code> and <code>b</code>');
check('double backticks hold a backtick', md('``a ` b``') === '<code>a ` b</code>');
check('not inside a code block', strpos(md("```\nx = `y`\n```"), '<pre><code>x = `y`</code></pre>') !== false);

echo "\nAnything else is left alone\n";

check('plain text', md('Just words, no code.') === 'Just words, no code.');
check('a lone backtick', md("It's a ` stray") === "It's a ` stray");
check('an unclosed fence', md("```\nnever closed") === "```\nnever closed");
check('backticks across lines are not code', md("`one\ntwo`") === "`one\ntwo`");
check('code the reader wrote as HTML', md('<code>a `b` c</code>') === '<code>a `b` c</code>');
check('a pre the reader wrote as HTML', md("<pre>x `y`</pre>") === "<pre>x `y`</pre>");
check('HTML code inside backticks is shown, with nothing left over', md('`<code>x</code>`') === '<code>&lt;code&gt;x&lt;/code&gt;</code>');
check('a stray NUL the reader sent is dropped, not used', strpos(md("a \x000\x00 `b`"), "\x00") === false);

echo "\nLines starting with > become a quote\n";

check('one line', md("> Quoted.\n\nMy answer.") === "<blockquote>Quoted.</blockquote>\n\nMy answer.");
check('several lines, one quote', md("> one\n> two\nreply") === "<blockquote>one\ntwo</blockquote>\nreply");
check('an empty > line keeps a paragraph break inside', md("> one\n>\n> two") === "<blockquote>one\n\ntwo</blockquote>");
check('two quotes apart stay apart', substr_count(md("> a\n\nmiddle\n\n> b"), '<blockquote>') === 2);
check('code inside a quote still works', md('> use `x`') === '<blockquote>use <code>x</code></blockquote>');
check('and so does code the reader wrote as HTML', md('> see <code>x</code> here') === '<blockquote>see <code>x</code> here</blockquote>');
check('a > that is not at the start of a line is not a quote', md('5 > 3') === '5 > 3');
check('nor is >_< without a space', md('>_< oops') === '>_< oops');
check('nor a > inside a code block', strpos(md("```\n> not a quote\n```"), '<pre><code>&gt; not a quote</code></pre>') !== false);

echo "\nBold, italic and links, as the toolbar writes them\n";

// The toolbar above the comment box puts these marks around a selection,
// and a reader can type them as well.
check('**two stars** is bold', md('This is **important** here') === 'This is <strong>important</strong> here');
check('*one star* is italic', md('This is *subtle* here') === 'This is <em>subtle</em> here');
check('both on one line', md('**a** and *b*') === '<strong>a</strong> and <em>b</em>');
check('bold around several words', md('**read the docs first**') === '<strong>read the docs first</strong>');
check('***three stars*** is both, as the toolbar writes it', md('a ***b*** c') === 'a <strong><em>b</em></strong> c');
check('[text](link) is a link', md('See [the docs](https://example.com/docs/5.1) first') === 'See <a href="https://example.com/docs/5.1">the docs</a> first');
check('a link with bold text', md('[**docs**](https://example.com/)') === '<a href="https://example.com/"><strong>docs</strong></a>');
check('marks inside a quote', md('> **yes**') === '<blockquote><strong>yes</strong></blockquote>');
check('an & in a link is written as an entity', md('[q](https://example.com/?a=1&b=2)') === '<a href="https://example.com/?a=1&amp;b=2">q</a>');

// Guards: these read the same before and after.
check('stars in code are code', md('`**not bold**`') === '<code>**not bold**</code>');
check('stars in a code block are code', strpos(md("```
\$a = 2 * 3 * 4;
```"), '<pre><code>$a = 2 * 3 * 4;</code></pre>') !== false);
check('multiplication is not italic', md('2*3*4 = 24') === '2*3*4 = 24');
check('nor stars with spaces around them', md('a * b * c') === 'a * b * c');
check('nor a star inside a word on one side', md('file*.txt and *.log') === 'file*.txt and *.log');
check('underscores are left alone, snake_case_names included', md('use my_var_name here') === 'use my_var_name here');
check('stars inside a tag the reader wrote are left alone', md('<a href="https://x.test/*a*">x</a>') === '<a href="https://x.test/*a*">x</a>');
check('a link to anything but http(s) is not made', md('[x](javascript:alert(1))') === '[x](javascript:alert(1))');
check('brackets that are not a link stay', md('an array [1, 2] (sorted)') === 'an array [1, 2] (sorted)');
check('an unclosed ** stays', md('**oops') === '**oops');

echo "\nIndented code that lost its code block is shown as code\n";

// Disqus's WordPress sync stored comments as plain text: a code block's
// <pre> was dropped but its indentation kept, and the browser collapses
// it. These are shaped like real ones.
function repair($html)
{
    return CommentFormatting::repairIndentedCode($html);
}

$quoted = repair("Put this method in the service class instead.\n<blockquote>\n    // Loads the orders for one customer\n    public function getOrders()\n    {\n    \$orders = \$this-&gt;orders-&gt;whereStatus('open')\n        -&gt;with('items')\n        -&gt;get();\n    }\n</blockquote>\n\nThe view shouldn't know.");
check('a quote holding only code becomes a code block', strpos($quoted, '<blockquote>') === false && strpos($quoted, '<pre><code>') !== false);
check('with the shared indent removed and the rest kept', strpos($quoted, "<pre><code>// Loads the orders for one customer\npublic function getOrders()\n{\n\$orders") !== false && strpos($quoted, "\n    -&gt;with('items')\n") !== false);
check('the prose around it is untouched', strpos($quoted, "Put this method in the service class instead.\n") === 0 && str_ends_with($quoted, "</pre>\n\nThe view shouldn't know."));

$class = repair("For example, try this one:\n\nclass cartHandler {\n\n    protected \$items = null;\n\n    public function getItems()\n    {\n        return \$this-&gt;items;\n    }\n}\n\n\nIt works in my own shop.");
check('a block starts at the unindented line that opens it', strpos($class, "<pre><code>class cartHandler {\n") !== false);
check('and ends at the brace that closes it', strpos($class, "    }\n}</code></pre>") !== false);
check('blank lines inside it stay', strpos($class, "class cartHandler {\n\n    protected") !== false);
check('the sentences either side stay sentences', strpos($class, "For example, try this one:\n\n<pre>") === 0 && strpos($class, "</pre>\n\n\nIt works in") !== false);

$method = repair("In your service:\n\npublic function __construct()\n{\n    \$this-&gt;queue('mail');\n    \$this-&gt;queue('log');\n}\n\nThat is all.");
check('a signature above a lone { comes with it', strpos($method, "<pre><code>public function __construct()\n{\n") !== false);
check('but the sentence above the signature does not', strpos($method, "In your service:\n\n<pre>") === 0);

$indentedBrace = repair("Like so:\npublic function handle(\$request)\n    {\n        return 1;\n    }");
check('a signature straight above an indented body comes with it', strpos($indentedBrace, "Like so:\n<pre><code>public function handle(\$request)\n    {") === 0);
$python = repair("In Python:\ndef greet(name):\n    print(name)\n    return name");
check('so does a Python def', strpos($python, "In Python:\n<pre><code>def greet(name):\n    print(name)") === 0);

$wrapped = repair("For example:\n\n<code>\n    public function __construct()\n    {\n        \$this-&gt;queue('mail');\n    }\n</code>\nHope it helps.");
check('a <code> holding several lines becomes a code block', strpos($wrapped, "For example:\n\n<pre><code>public function __construct()\n{\n    \$this-&gt;queue('mail');\n}</code></pre>\nHope it helps.") === 0);
$oneSpace = repair("The method I wrote, in the model\n public function __construct()\n    {\n        \$this-&gt;queue('mail');\n    }");
check('a signature indented by one space still opens its block', strpos($oneSpace, "The method I wrote, in the model\n<pre><code>public function __construct()\n   {") === 0);

$classLine = repair("class MenuComposer\n{\n    public function compose(\$view)\n    {\n        \$view-&gt;with('links', \$links);\n    }\n}");
check('a class line with no brackets comes with its block', strpos($classLine, "<pre><code>class MenuComposer\n{\n") === 0);

// Shaped like a real one: a line inside the method lost its indent, so the
// run of indented lines stops halfway through the class.
$unclosed = repair("does this still work?\n\nclass OrderController extends BaseController {\n\n    public function __construct(IOrderRepository \$orders, IOrderRepository \$cache)\n    {\n        \$this-&gt;orders = \$orders;\n\$this-&gt;cache = \$cache;\n    }\n\n}\n\nThanks");
check('a block runs on until its brackets close, even past a line that lost its indent', strpos($unclosed, "\$this-&gt;orders = \$orders;\n\$this-&gt;cache = \$cache;\n    }\n\n}</code></pre>\n\nThanks") !== false);
check('and is one block, not two', substr_count($unclosed, '<pre>') === 1);

$property = repair("In the Service:\n\nprivate \$client;\n\npublic function initialize()\n{\n    \$this-&gt;view-&gt;disable();\n    \$this-&gt;client = 1;\n}");
check('a declaration above the block comes with it', strpos($property, "In the Service:\n\n<pre><code>private \$client;\n\npublic function initialize()") === 0);

// Shaped like a real one: the reader forgot a "{", so the count never
// balances.
$typo = repair("class Square extends Shape {\n    public function __construct(Square \$square)\n        parent::__construct();\n        \$this-&gt;square = \$square;\n    }\n}\n\nThanks");
check('a closing brace right after the block is still taken', strpos($typo, "    }\n}</code></pre>\n\nThanks") !== false);

// One listing, with a comment line at the left edge between indented parts
// and a line of only spaces before it, as a real comment had it. It came
// out as four code blocks. Markdown keeps indented code that only blank
// lines separate as one block, and so does this.
$seeders = repair("Mine:\n/* ColorsSeeder */\n        DB::table('colors')-&gt;insert([\n            'id' =&gt; 1,\n        ]);\n        \n/* SizesSeeder */\n\n        DB::table('sizes')-&gt;insert([\n            'id' =&gt; 1,\n        ]);\n        \n/* ColorSizeSeeder */\n        DB::table('color_size')-&gt;insert([\n            'color_id' =&gt; 1,\n        ]);\n\nPut it in your own seeder file");
check('one listing broken only by blank lines and comment lines stays one block', substr_count($seeders, '<pre><code>') === 1);
check(
    'with its parts in order inside it, and the sentence after it outside',
    strpos($seeders, "<pre><code>/* ColorsSeeder */\n        DB::table('colors')") !== false
    && strpos($seeders, "]);\n\n/* SizesSeeder */\n\n        DB::table('sizes')") !== false
    && strpos($seeders, "]);\n\n/* ColorSizeSeeder */\n") !== false
    && strpos($seeders, "</code></pre>\n\nPut it in your own") !== false
);
// A guard, not a test of the fix: it passes before and after.
$apart = repair("First:\n    \$a = 1;\n    \$b = 2;\n\nThen, separately:\n    \$c = 3;\n    \$d = 4;");
check('two listings with a sentence between stay two', substr_count($apart, '<pre><code>') === 2);

// Shaped like a third real one: two samples, each line a paragraph of its
// own, and a line of the first indented with four spaces and then a tab.
$mixed = repair("Hi i want to attach tags and topics from the console so i wrote the following\n\nTag.php\n\n public function attach(Topic \$topic){\n\n    \treturn \$this-&gt;topics()-&gt;save(\$topic);\n\n    }\n\nPost.php\n\n public function attach(\$tag){\n\n        if (is_string(\$tag)) {\n\n           return  \$this-&gt;tags()-&gt;save(\n\n                Tag::whereName(\$tag)-&gt;firstOrFail()\n\n                );\n\n        }\n\n        return \$this-&gt;tags()-&gt;save(\$tag);\n\n    }\n\nBut when i try \n\$newTag=new Tag");
check('code indented with spaces and then a tab is code too', strpos($mixed, "<pre><code>public function attach(Topic \$topic){") !== false);
check('both samples are code blocks, the file name between them is not', substr_count($mixed, '<pre><code>') === 2 && strpos($mixed, "</code></pre>\n\nPost.php\n\n<pre><code>public function attach(\$tag){") !== false);
check('and the question after them is text', str_ends_with($mixed, "</code></pre>\n\nBut when i try \n\$newTag=new Tag"));

echo "\nAnd prose is never mistaken for code\n";

$useWord = repair("I use this one;\n    \$a = 1;\n    \$b = 2;");
check('a sentence starting with a keyword is not a declaration', strpos($useWord, "I use this one;\n<pre><code>") === 0);
$useSentence = repair("use whatever you like.\n    \$a = 1;\n    \$b = 2;");
check('nor a lowercase sentence with a full stop', strpos($useSentence, "use whatever you like.\n<pre><code>") === 0);

$list = "3. When an order ships I want to send a notice, say ORDER_SHIPPED\n    or later on based upon the status of the ORDER, I want\n    to send the NOTICE.\n\nHow should I go about this.";
check('an indented sentence that runs on is left alone', repair($list) === $list);
$semicolon = repair("You can put the above code in AppServiceProvider.php\nor in a provider add e.g. \$this-&gt;bind(Cart::class);\n\n/* some service */\npublic function __construct()\n{\n    \$this-&gt;queue('mail');\n    \$this-&gt;queue('log');\n}");
check('a sentence that ends in code is not pulled into the block', strpos($semicolon, "bind(Cart::class);\n\n<pre><code>/* some service */\npublic function") !== false);

$lowercase = repair("if you want that, try this:\n    \$a = 1;\n    \$b = 2;");
check('a lowercase sentence ending in ":" is not a signature', strpos($lowercase, "if you want that, try this:\n<pre><code>") === 0);

$colon = repair("Methods: (in Cart Model):\n\n    public function isEmpty(\$items = null){\n        return true;\n    }");
check('a sentence ending in "):" is not an opener', strpos($colon, "Methods: (in Cart Model):\n\n<pre><code>") === 0);
$mention = repair("@some_reader:disqus check this:\n    \$a = 1;\n    \$b = 2;");
check('nor a line starting with an @mention', strpos($mention, "@some_reader:disqus check this:\n<pre><code>") === 0);

$single = "Hello,\n    just one indented line here.\nThanks";
check('a single indented line is left alone', repair($single) === $single);
$poem = "Roses are red,\n  violets are blue,\n  sugar is sweet.";
check('nor two lines indented by less than four spaces', repair($poem) === $poem);
$pre = "<pre><code>    already\n    code</code></pre>";
check('a block that is already code is left alone', repair($pre) === $pre);
$plain = "No code here at all.\n\nJust two paragraphs.";
check('a comment with no indentation is left alone', repair($plain) === $plain);

echo "\nA link to another site opens in a new tab\n";

function links($html)
{
    if (!method_exists(CommentFormatting::class, 'openOutgoingLinks')) {
        return 'no such step';
    }

    return CommentFormatting::openOutgoingLinks($html, 'site.test');
}

check(
    'what make_clickable() writes gets target and noopener, and keeps nofollow ugc',
    links('see <a href="https://laravel.com/docs" rel="nofollow ugc">https://laravel.com/docs</a>') === 'see <a href="https://laravel.com/docs" rel="nofollow ugc noopener" target="_blank">https://laravel.com/docs</a>'
);
check(
    'a link with no rel gets one',
    links('<a href="http://example.com/">x</a>') === '<a href="http://example.com/" target="_blank" rel="noopener">x</a>'
);
check(
    'a target the commenter set is replaced',
    links('<a target="_self" href="https://example.com">x</a>') === '<a target="_blank" href="https://example.com" rel="noopener">x</a>'
);
check(
    'single quotes and capitals are read as well',
    links("<A HREF='https://Example.com/a'>x</A>") === "<A HREF='https://Example.com/a' target=\"_blank\" rel=\"noopener\">x</A>"
);
check(
    'a link that starts with // is to another site too',
    links('<a href="//cdn.example.com/x.js">x</a>') === '<a href="//cdn.example.com/x.js" target="_blank" rel="noopener">x</a>'
);
check(
    'every link in the comment, not only the first',
    substr_count(links('<a href="https://a.test">a</a> and <a href="https://b.test">b</a>'), 'target="_blank"') === 2
);

// And only to other sites.
$own = '<a href="https://site.test/some-post/">post</a> <a href="https://www.site.test/x">www</a> <a href="/about">about</a> <a href="#comment-12">above</a> <a href="mailto:a@b.test">mail</a>';
check('links to this site, its pages, a comment, or an email stay in the same tab', links($own) === $own);
check('a comment with no links is left alone', links('<p>No links.</p>') === '<p>No links.</p>');

echo "\nNothing is ever written inside an attribute a commenter filled in\n";

// A stored script: a title is the commenter's to fill in, and quotes written
// into the middle of one end it, so what follows becomes attributes of the
// link - an onmouseover that runs for whoever moderates the comment.
check(
    'a target= inside a title is words, not a target',
    links('<a href="https://e.test" title=" target=x onmouseover=alert(1) ">x</a>') === '<a href="https://e.test" title=" target=x onmouseover=alert(1) " target="_blank" rel="noopener">x</a>'
);
check(
    'nor is a rel= inside one a rel',
    links('<a href="https://e.test" title=" rel=\'x\' onmouseover=alert(1) ">x</a>') === '<a href="https://e.test" title=" rel=\'x\' onmouseover=alert(1) " target="_blank" rel="noopener">x</a>'
);
check(
    'an href= inside a title does not decide where the link goes',
    links('<a title=" href=\'https://e.test\' " href="/about">x</a>') === '<a title=" href=\'https://e.test\' " href="/about">x</a>'
);
check(
    'a > inside a title does not end the tag',
    links('<a href="https://e.test" title="a > b onmouseover=alert(1) ">x</a>') === '<a href="https://e.test" title="a > b onmouseover=alert(1) " target="_blank" rel="noopener">x</a>'
);
check(
    'a double quote in a single-quoted rel cannot end the one written back',
    links("<a href=\"https://e.test\" rel='a\" onmouseover=alert(1) b'>x</a>") === '<a href="https://e.test" rel="a&quot; onmouseover=alert(1) b noopener" target="_blank">x</a>'
);

$inTitle = '<abbr title="see <a href=\'https://e.test\'> onmouseover=alert(1) ">x</abbr>';
check('a link written inside a title is not a link', links($inTitle) === $inTitle);

$broken = '<abbr title="a <a href=\'https://e.test\'>x</a>';
check('markup no browser reads the way it looks is left exactly as it is', links($broken) === $broken);

$run = "f(){\n    a();\n    b();\n}\nhttp://e.test/onmouseover=alert(1)//";
$shown = repair('<a href="/x" title="' . $run . '">x</a>');
check('indented lines inside a title do not become a code block', strpos($shown, '<pre>') === false);
check('and the title still says the same', html_entity_decode($shown, ENT_QUOTES) === '<a href="/x" title="' . $run . '">x</a>');

$both = repair("<a href=\"/x\" title=\"" . $run . "\">x</a>\nclass A {\n    public \$a = 1;\n    public \$b = 2;\n}");
check('code beside such a link is still repaired', strpos($both, "x</a>\n<pre><code>class A {\n    public \$a = 1;\n    public \$b = 2;\n}</code></pre>") !== false && substr_count($both, '<pre>') === 1);

echo "\n<pre> is allowed into a comment, and only into a comment\n";

$commentTags = CommentFormatting::allowCodeBlocks(['code' => [], 'b' => []], 'pre_comment_content');
check('the comment filter now keeps pre', isset($commentTags['pre']));
check('and still keeps what it had', isset($commentTags['code']) && isset($commentTags['b']));
check('any other context is untouched', CommentFormatting::allowCodeBlocks(['b' => []], 'post') === ['b' => []]);
check('a context that is not a string is untouched', CommentFormatting::allowCodeBlocks(['b' => []], ['b' => []]) === ['b' => []]);

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
