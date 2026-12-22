<script>
    import { applyFormat } from './format.js';

    // textarea: the comment box the buttons write into.
    let { textarea } = $props();

    const i18n = window.fluentCommentVars.i18n;

    // Drawn for this toolbar: 24 by 24, stroked in the text colour.
    const tools = [
        { kind: 'bold', label: i18n.format_bold, path: 'M7 5h6a3.5 3.5 0 0 1 0 7H7zM7 12h7a3.5 3.5 0 0 1 0 7H7z' },
        { kind: 'italic', label: i18n.format_italic, path: 'M10 5h8M6 19h8M14 5l-4 14' },
        { kind: 'link', label: i18n.format_link, path: 'M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1' },
        { kind: 'code', label: i18n.format_code, path: 'M9 8l-4 4 4 4M15 8l4 4-4 4' },
        { kind: 'codeblock', label: i18n.format_code_block, path: 'M5 4h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1zM10 9.5L7.5 12l2.5 2.5M14 9.5l2.5 2.5-2.5 2.5' },
        { kind: 'quote', label: i18n.format_quote, path: 'M5 18c2.5-1 4-3 4-6V7H5v5h4M15 18c2.5-1 4-3 4-6V7h-4v5h4' }
    ];

    // One tab stop for the whole toolbar; the arrow keys move along it.
    let active = $state(0);
    let buttons = [];

    function move(event) {
        const step = { ArrowRight: 1, ArrowLeft: -1, Home: -active, End: tools.length - 1 - active }[event.key];

        if (step === undefined) {
            return;
        }

        event.preventDefault();
        active = (active + step + tools.length) % tools.length;
        buttons[active]?.focus();
    }

    function apply(index) {
        active = index;

        if (!textarea) {
            return;
        }

        const r = applyFormat(textarea.value, textarea.selectionStart, textarea.selectionEnd, tools[index].kind);

        textarea.focus();

        if (!r) {
            return;
        }

        // Typed through the browser, so undo takes it back. Where that is
        // not available, set the text and tell the form it changed.
        textarea.setSelectionRange(r.start, r.end);
        const typed = r.text === ''
            ? document.execCommand?.('delete', false)
            : document.execCommand?.('insertText', false, r.text);

        if (!typed || textarea.value.slice(r.start, r.start + r.text.length) !== r.text) {
            textarea.setRangeText(r.text, r.start, r.end, 'end');
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
        }

        textarea.setSelectionRange(r.selStart, r.selEnd);
    }
</script>

<!-- svelte-ignore a11y_interactive_supports_focus -->
<div class="flc_toolbar" role="toolbar" aria-label={i18n.format_toolbar} onkeydown={move}>
    {#each tools as tool, index (tool.kind)}
        <button
            bind:this={buttons[index]}
            type="button"
            class="flc_tool"
            tabindex={index === active ? 0 : -1}
            aria-label={tool.label}
            title={tool.label}
            onmousedown={(event) => event.preventDefault()}
            onclick={() => apply(index)}
        >
            <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d={tool.path} /></svg>
        </button>
    {/each}
</div>
