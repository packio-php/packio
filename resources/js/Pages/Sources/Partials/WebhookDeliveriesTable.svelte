<script lang="ts">
  import { SvelteSet } from "svelte/reactivity";
  import Button from "@/Components/ui/Button.svelte";
  import CopyButton from "@/Components/ui/CopyButton.svelte";
  import TableFrame from "@/Components/ui/TableFrame.svelte";
  import { formatDate } from "@/lib/date";
  import type { SourceWebhookEventPayload } from "@/types/pages";
  import { isWebhookFailure, webhookStatusLabel } from "../webhookStatusLabel";

  type SubmitHandler = (
    event: SubmitEvent & { currentTarget: EventTarget & HTMLFormElement },
  ) => void;

  let {
    events,
    canReprocess,
    reprocessAction,
    submit,
  }: {
    events: SourceWebhookEventPayload[];
    canReprocess: (event: SourceWebhookEventPayload) => boolean;
    reprocessAction: (event: SourceWebhookEventPayload) => string;
    submit: SubmitHandler;
  } = $props();

  // Keyed by delivery_id, so a partial reload with the same deliveries keeps rows open.
  const expanded = new SvelteSet<string>();

  function toggle(id: string): void {
    if (!expanded.delete(id)) {
      expanded.add(id);
    }
  }
</script>

<TableFrame ariaLabel="Webhook deliveries" className="max-h-[33rem]">
  <thead>
    <tr>
      <th class="px-4 py-2" scope="col">Event</th>
      <th class="px-4 py-2" scope="col">Delivery status</th>
      <th class="px-4 py-2" scope="col">Received</th>
    </tr>
  </thead>
  <tbody>
    {#each events as event (event.delivery_id)}
      {@const open = expanded.has(event.delivery_id)}
      {@const failed = isWebhookFailure(event.status)}
      <tr>
        <td class="px-4 py-2 align-top">
          <button
            type="button"
            class="cursor-pointer font-medium ui-title hover:underline focus-visible:outline-2 focus-visible:outline-offset-2"
            aria-expanded={open}
            aria-controls={`delivery-${event.delivery_id}`}
            onclick={() => toggle(event.delivery_id)}
          >
            {event.event}
          </button>
        </td>
        <td class="max-w-[16rem] px-4 py-2 align-top">
          <p>{webhookStatusLabel(event.status)}</p>
          {#if failed && event.message}
            <p class="ui-muted truncate text-xs" title={event.message}>
              {event.message}
            </p>
          {/if}
        </td>
        <td class="px-4 py-2 align-top whitespace-nowrap ui-muted">
          {formatDate(event.created_at)}
        </td>
      </tr>
      {#if open}
        <tr id={`delivery-${event.delivery_id}`}>
          <td class="px-4 py-3 text-sm" colspan="3">
            <div class="grid gap-2">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-medium ui-title">Delivery ID</span>
                <span class="ui-muted break-all">{event.delivery_id}</span>
                <CopyButton
                  label="Copy delivery ID"
                  value={event.delivery_id}
                />
              </div>
              {#if event.message}
                <p class="ui-muted break-words">
                  <span class="font-medium ui-title">Message:</span>
                  {event.message}
                </p>
              {/if}
              {#if canReprocess(event)}
                <form
                  method="POST"
                  action={reprocessAction(event)}
                  onsubmit={(submitEvent) => {
                    submitEvent.preventDefault();
                    submit(
                      submitEvent as SubmitEvent & {
                        currentTarget: EventTarget & HTMLFormElement;
                      },
                    );
                  }}
                >
                  <Button
                    className="rounded-full px-3 py-1.5 text-xs"
                    type="submit"
                    variant="secondary"
                  >
                    Reprocess
                  </Button>
                </form>
              {/if}
            </div>
          </td>
        </tr>
      {/if}
    {/each}
  </tbody>
</TableFrame>
