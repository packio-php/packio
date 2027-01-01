<script lang="ts">
  import { X } from "@lucide/svelte";
  import { type Snippet, tick } from "svelte";
  import Button from "@/Components/ui/Button.svelte";
  import Card from "@/Components/ui/Card.svelte";
  import { lockPageScroll } from "@/lib/scrollLock";

  type ConfirmVariant = "danger" | "primary";

  let {
    open = false,
    title = "Confirm action",
    description = "",
    eyebrow = "Confirmation",
    confirmLabel = "Confirm",
    cancelLabel = "Cancel",
    variant = "danger",
    confirming = false,
    confirmDisabled = false,
    initialFocus,
    onConfirm = () => {},
    onCancel = () => {},
    children,
  }: {
    open?: boolean;
    title?: string;
    description?: string;
    eyebrow?: string;
    confirmLabel?: string;
    cancelLabel?: string;
    variant?: ConfirmVariant;
    confirming?: boolean;
    confirmDisabled?: boolean;
    // CSS selector inside the dialog; falls back to the Cancel button.
    initialFocus?: string;
    onConfirm?: () => void | Promise<void>;
    onCancel?: () => void;
    children?: Snippet;
  } = $props();

  const confirmVariant = $derived(variant === "danger" ? "danger" : "primary");

  let actions: HTMLElement | undefined = $state();
  let dialog: HTMLElement | undefined = $state();

  $effect(() => {
    if (!open) {
      return;
    }

    const previous = document.activeElement;
    void tick().then(() => {
      const target =
        (initialFocus && dialog?.querySelector<HTMLElement>(initialFocus)) ||
        actions?.querySelector<HTMLElement>('[data-variant="secondary"]');
      target?.focus();
    });

    return () => {
      if (previous instanceof HTMLElement && previous.isConnected) {
        previous.focus();
      }
    };
  });

  $effect(() => {
    if (open) {
      return lockPageScroll();
    }
  });

  function cancel(): void {
    if (confirming) {
      return;
    }

    onCancel();
  }

  function handleKeydown(event: KeyboardEvent): void {
    if (!open) {
      return;
    }

    if (event.key === "Escape") {
      cancel();
    } else if (event.key === "Tab") {
      trapTab(event);
    }
  }

  // Keeps Tab inside the dialog: the page behind it is not reachable while it is open.
  function trapTab(event: KeyboardEvent): void {
    const focusable = [
      ...(dialog?.querySelectorAll<HTMLElement>(
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
      ) ?? []),
    ];
    const first = focusable[0];
    const last = focusable.at(-1);
    if (!first || !last) {
      return;
    }

    const active = document.activeElement;
    const leaving =
      !dialog?.contains(active) || active === (event.shiftKey ? first : last);
    if (leaving) {
      event.preventDefault();
      (event.shiftKey ? last : first).focus();
    }
  }
</script>

<svelte:window onkeydown={handleKeydown} />

{#if open}
  <div
    class="fixed inset-0 z-50 overflow-y-auto bg-(--page-bg)/75 p-3 backdrop-blur sm:p-4"
    role="presentation"
    onclick={(event) => event.currentTarget === event.target && cancel()}
  >
    <div
      bind:this={dialog}
      class="mx-auto flex min-h-full w-full max-w-lg items-start sm:items-center"
      aria-modal="true"
      aria-labelledby="confirmation-modal-title"
      role="dialog"
    >
      <Card
        padding="p-0"
        className="flex max-h-[calc(100dvh-1.5rem)] w-full flex-col overflow-hidden rounded-[1.4rem] sm:max-h-[calc(100dvh-2rem)]"
      >
        <div class="flex min-h-0 flex-col gap-5 p-5 sm:p-6">
          <div class="flex shrink-0 items-start justify-between gap-4">
            <div class="min-w-0">
              {#if eyebrow}
                <p class="ui-eyebrow">{eyebrow}</p>
              {/if}
              <h2
                id="confirmation-modal-title"
                class="ui-title mt-2 text-lg font-semibold"
              >
                {title}
              </h2>
              {#if description}
                <p class="mt-2 text-sm leading-6 ui-muted">{description}</p>
              {/if}
            </div>

            <Button
              type="button"
              variant="iconSmall"
              aria-label="Close confirmation"
              disabled={confirming}
              onclick={cancel}
            >
              <X aria-hidden="true" class="h-4 w-4" strokeWidth={2} />
            </Button>
          </div>

          {#if children}
            <div
              class="-mx-5 grid min-h-0 gap-5 overflow-y-auto px-5 sm:-mx-6 sm:px-6"
            >
              {@render children()}
            </div>
          {/if}

          <div
            bind:this={actions}
            class="grid shrink-0 gap-3 sm:flex sm:flex-wrap sm:justify-end"
          >
            <Button
              type="button"
              variant="secondary"
              className="w-full rounded-full px-5 sm:w-auto"
              disabled={confirming}
              onclick={cancel}
            >
              {cancelLabel}
            </Button>
            <Button
              type="button"
              variant={confirmVariant}
              className="w-full rounded-full px-5 sm:w-auto"
              disabled={confirming || confirmDisabled}
              onclick={onConfirm}
            >
              {confirming ? "Working..." : confirmLabel}
            </Button>
          </div>
        </div>
      </Card>
    </div>
  </div>
{/if}
