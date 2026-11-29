<script lang="ts">
  import { onMount } from "svelte";
  import Button from "@/Components/ui/Button.svelte";

  interface Props {
    name?: string;
    token: string;
    note: string;
    title?: string;
    copyLabel?: string;
    ondone: () => void;
  }

  let {
    name = "",
    token,
    note,
    title,
    copyLabel = "Copy token",
    ondone,
  }: Props = $props();

  const titleId = $props.id();
  let status = $state("");
  let container: HTMLDivElement;

  // The submit button is gone after issuing, so move focus to the result.
  onMount(() => container.focus());

  async function copyToken(): Promise<void> {
    try {
      await navigator.clipboard.writeText(token);
      status = "Copied";
    } catch {
      status = "Copy failed. Select the token and copy it manually.";
    }
  }
</script>

<div
  bind:this={container}
  tabindex="-1"
  role="group"
  aria-labelledby={titleId}
  class="mt-6 grid gap-3 first:mt-0 rounded-2xl border px-4 py-4 theme-border"
>
  <p id={titleId} class="text-sm font-medium ui-title">
    {title ?? `Token "${name}" created.`}
    {note}
  </p>
  <code class="break-all rounded-xl px-3 py-2 font-mono text-xs select-all">
    {token}
  </code>
  <div class="flex flex-wrap items-center gap-3">
    <Button type="button" variant="primary" onclick={copyToken}>
      {copyLabel}
    </Button>
    <Button type="button" variant="secondary" onclick={ondone}>Done</Button>
    <span class="text-sm ui-muted" aria-live="polite">{status}</span>
  </div>
</div>
