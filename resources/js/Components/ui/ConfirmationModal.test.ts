import { fireEvent, render, screen } from "@testing-library/svelte";
import { createRawSnippet, tick } from "svelte";
import { afterEach, describe, expect, it, vi } from "vitest";
import ConfirmationModal from "./ConfirmationModal.svelte";

const field = createRawSnippet(() => ({
  render: () => '<input id="name-field" aria-label="Name" />',
}));

describe("ConfirmationModal", () => {
  afterEach(() => {
    document.body.querySelectorAll("button").forEach((b) => b.remove());
  });

  it("renders only when open", () => {
    const { rerender } = render(ConfirmationModal, {
      props: {
        open: false,
        title: "Delete token?",
      },
    });

    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();

    rerender({ open: true, title: "Delete token?" });

    expect(screen.getByRole("dialog")).toBeInTheDocument();
    expect(screen.getByText("Delete token?")).toBeInTheDocument();
  });

  it("calls cancel and confirm handlers", async () => {
    const onCancel = vi.fn();
    const onConfirm = vi.fn();
    render(ConfirmationModal, {
      props: {
        open: true,
        title: "Revoke token?",
        confirmLabel: "Revoke token",
        cancelLabel: "Keep token",
        onCancel,
        onConfirm,
      },
    });

    await fireEvent.click(screen.getByRole("button", { name: "Keep token" }));
    await fireEvent.click(screen.getByRole("button", { name: "Revoke token" }));

    expect(onCancel).toHaveBeenCalledOnce();
    expect(onConfirm).toHaveBeenCalledOnce();
  });

  it("blocks cancellation while confirming", async () => {
    const onCancel = vi.fn();
    render(ConfirmationModal, {
      props: {
        open: true,
        confirming: true,
        onCancel,
      },
    });

    expect(screen.getByRole("button", { name: "Working..." })).toBeDisabled();
    expect(
      screen.getByRole("button", { name: "Close confirmation" }),
    ).toBeDisabled();

    await fireEvent.keyDown(window, { key: "Escape" });

    expect(onCancel).not.toHaveBeenCalled();
  });

  it("moves focus to the cancel button when opened", async () => {
    const trigger = document.createElement("button");
    document.body.append(trigger);
    trigger.focus();
    const { rerender } = render(ConfirmationModal, {
      props: { open: false, cancelLabel: "Keep it" },
    });

    await rerender({ open: true, cancelLabel: "Keep it" });
    await tick();

    expect(document.activeElement).toBe(
      screen.getByRole("button", { name: "Keep it" }),
    );
  });

  it("returns focus to the previously focused element when closed", async () => {
    const trigger = document.createElement("button");
    document.body.append(trigger);
    trigger.focus();
    const { rerender } = render(ConfirmationModal, { props: { open: false } });

    await rerender({ open: true });
    await tick();
    expect(document.activeElement).toBe(
      screen.getByRole("button", { name: "Cancel" }),
    );
    await rerender({ open: false });
    await tick();

    expect(document.activeElement).toBe(trigger);
  });

  it("closes without error when the previous element was removed", async () => {
    const trigger = document.createElement("button");
    document.body.append(trigger);
    trigger.focus();
    const { rerender } = render(ConfirmationModal, { props: { open: false } });

    await rerender({ open: true });
    await tick();
    expect(document.activeElement).toBe(
      screen.getByRole("button", { name: "Cancel" }),
    );
    trigger.remove();
    await rerender({ open: false });
    await tick();

    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
  });

  it("keeps Tab inside the dialog", async () => {
    const outside = document.createElement("button");
    document.body.append(outside);
    render(ConfirmationModal, {
      props: { open: true, confirmLabel: "Delete", cancelLabel: "Keep" },
    });
    await tick();

    const close = screen.getByRole("button", { name: "Close confirmation" });
    const confirm = screen.getByRole("button", { name: "Delete" });

    confirm.focus();
    await fireEvent.keyDown(window, { key: "Tab" });
    expect(document.activeElement).toBe(close);

    await fireEvent.keyDown(window, { key: "Tab", shiftKey: true });
    expect(document.activeElement).toBe(confirm);

    outside.focus();
    await fireEvent.keyDown(window, { key: "Tab" });
    expect(document.activeElement).toBe(close);
  });

  it("focuses the element matching initialFocus", async () => {
    const { rerender } = render(ConfirmationModal, {
      props: { open: false, children: field, initialFocus: "#name-field" },
    });

    await rerender({
      open: true,
      children: field,
      initialFocus: "#name-field",
    });
    await tick();

    expect(document.activeElement).toBe(document.getElementById("name-field"));
  });

  it("falls back to Cancel when initialFocus matches nothing", async () => {
    const { rerender } = render(ConfirmationModal, {
      props: { open: false },
    });

    await rerender({ open: true, initialFocus: "#missing" });
    await tick();

    expect(document.activeElement).toBe(
      screen.getByRole("button", { name: "Cancel" }),
    );
  });

  it("renders no body wrapper without children", () => {
    render(ConfirmationModal, { props: { open: true } });

    expect(document.querySelector(".min-h-0.overflow-y-auto")).toBeNull();
  });

  it("keeps the actions outside the scrollable body", () => {
    render(ConfirmationModal, {
      props: { open: true, children: field },
    });

    const body = document.getElementById("name-field")!.parentElement!;
    expect(body).toHaveClass("overflow-y-auto");
    expect(body).not.toContainElement(
      screen.getByRole("button", { name: "Cancel" }),
    );
    expect(body).not.toContainElement(
      screen.getByRole("button", { name: "Close confirmation" }),
    );
  });
});
