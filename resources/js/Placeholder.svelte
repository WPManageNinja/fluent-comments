<script>
    /**
     * Comment-shaped placeholders where comments are about to be, up to
     * three: the Svelte half of Frontend::renderPlaceholder(), held to the
     * same markup by tests/render-parity.mjs. Decoration only, so a screen
     * reader hears the one line instead.
     */
    let { count = 3, showAvatar = true, label = '' } = $props();

    const items = $derived(Array.from({ length: Math.min(3, Math.max(0, parseInt(count, 10) || 0)) }, (_, i) => i));
</script>

{#if items.length}
    <p class="flc_sr-only">{label}</p>
    <div class="flc_placeholder" aria-hidden="true">
        {#each items as item (item)}
            <div class="flc_placeholder_item">
                {#if showAvatar}
                    <div class="flc_placeholder_avatar"></div>
                {/if}
                <div class="flc_placeholder_text">
                    <div class="flc_placeholder_line"></div>
                    <div class="flc_placeholder_line"></div>
                    <div class="flc_placeholder_line"></div>
                </div>
            </div>
        {/each}
    </div>
{/if}
