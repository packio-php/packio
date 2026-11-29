import { fireEvent, render, screen, within } from "@testing-library/svelte";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";
import WebhookDeliveriesTable from "./WebhookDeliveriesTable.svelte";
import type { SourceWebhookEventPayload } from "@/types/pages";

const events: SourceWebhookEventPayload[] = [
  {
    created_at: "2026-07-04T10:52:27+00:00",
    delivery_id: "d-1",
    event: "push",
    message: "Bad signature",
    status: "rejected",
  },
  {
    created_at: "2026-07-04T10:40:00+00:00",
    delivery_id: "d-2",
    event: "release",
    message: "Queue is down",
    status: "sync_schedule_failed",
  },
  {
    created_at: "2026-07-04T10:30:00+00:00",
    delivery_id: "d-3",
    event: "push",
    message: "Synced 3 packages",
    status: "processed",
  },
  {
    created_at: "2026-07-04T10:20:00+00:00",
    delivery_id: "d-4",
    event: "tag",
    status: "ignored",
  },
];

function renderTable(
  props: Partial<{
    events: SourceWebhookEventPayload[];
    canReprocess: (event: SourceWebhookEventPayload) => boolean;
  }> = {},
) {
  return render(WebhookDeliveriesTable, {
    props: {
      events,
      canReprocess: (event: SourceWebhookEventPayload) =>
        event.status === "rejected",
      reprocessAction: (event: SourceWebhookEventPayload) =>
        `/reprocess/${event.delivery_id}`,
      submit: vi.fn(),
      ...props,
    },
  });
}

describe("WebhookDeliveriesTable", () => {
  it("renders headers and rows in the given order", () => {
    renderTable();

    const table = screen.getByRole("table", { name: "Webhook deliveries" });
    expect(
      within(table)
        .getAllByRole("columnheader")
        .map((header) => header.textContent),
    ).toEqual(["Event", "Delivery status", "Received"]);
    expect(
      within(table)
        .getAllByRole("button", { name: /^(push|release|tag)$/ })
        .map((button) => button.textContent?.trim()),
    ).toEqual(["push", "release", "push", "tag"]);
    expect(screen.getByText("Rejected")).toBeInTheDocument();
    expect(screen.getByText("Sync schedule failed")).toBeInTheDocument();
    expect(screen.getByText("Processed")).toBeInTheDocument();
    expect(screen.getByText("Ignored")).toBeInTheDocument();
  });

  it("hides the id, message and Reprocess while collapsed", () => {
    renderTable();

    expect(screen.queryByText("d-1")).toBeNull();
    expect(screen.queryByText("Synced 3 packages")).toBeNull();
    expect(screen.queryByRole("button", { name: "Reprocess" })).toBeNull();
    for (const button of screen.getAllByRole("button")) {
      expect(button).toHaveAttribute("aria-expanded", "false");
    }
  });

  it("expands by click, Enter and Space and collapses on repeat", async () => {
    renderTable();
    const [first, second, third] = screen.getAllByRole("button", {
      name: /^(push|release)$/,
    });

    await fireEvent.click(first);
    expect(first).toHaveAttribute("aria-expanded", "true");
    expect(first).toHaveAttribute("aria-controls", "delivery-d-1");
    expect(screen.getByText("d-1")).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Copy delivery ID" }),
    ).toBeInTheDocument();

    await fireEvent.click(first);
    expect(first).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByText("d-1")).toBeNull();

    // Enter and Space activate a native button as a click, which user-event emulates.
    const user = userEvent.setup();
    second.focus();
    await user.keyboard("{Enter}");
    expect(second).toHaveAttribute("aria-expanded", "true");
    third.focus();
    await user.keyboard(" ");
    expect(third).toHaveAttribute("aria-expanded", "true");
  });

  it("shows the reason in the row only for failures", () => {
    renderTable();

    expect(screen.getByText("Bad signature")).toHaveAttribute(
      "title",
      "Bad signature",
    );
    expect(screen.getByText("Queue is down")).toBeInTheDocument();
    expect(screen.queryByText("Synced 3 packages")).toBeNull();
  });

  it("shows the message of a processed delivery only in details", async () => {
    renderTable();
    await fireEvent.click(screen.getAllByRole("button", { name: "push" })[1]);

    expect(screen.getByText("Synced 3 packages")).toBeInTheDocument();
  });

  it("handles a delivery without a message", async () => {
    renderTable();
    await fireEvent.click(screen.getByRole("button", { name: "tag" }));

    expect(screen.getByText("d-4")).toBeInTheDocument();
    expect(screen.queryByText("Message:")).toBeNull();
  });

  it("offers Reprocess only when canReprocess allows it", async () => {
    renderTable();
    await fireEvent.click(screen.getAllByRole("button", { name: "push" })[0]);
    expect(
      screen.getByRole("button", { name: "Reprocess" }),
    ).toBeInTheDocument();

    await fireEvent.click(screen.getByRole("button", { name: "release" }));
    expect(screen.getAllByRole("button", { name: "Reprocess" })).toHaveLength(
      1,
    );
  });

  it("keeps a row open when the same deliveries are re-rendered", async () => {
    const { rerender } = renderTable();
    const first = screen.getAllByRole("button", { name: "push" })[0];
    await fireEvent.click(first);

    await rerender({ events: events.map((event) => ({ ...event })) });

    expect(screen.getAllByRole("button", { name: "push" })[0]).toHaveAttribute(
      "aria-expanded",
      "true",
    );
    expect(screen.getByText("d-1")).toBeInTheDocument();
  });
});
