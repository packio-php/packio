import { fireEvent, render, screen } from "@testing-library/svelte";
import { afterEach, describe, expect, it, vi } from "vitest";
import IssuedToken from "./IssuedToken.svelte";

const base = {
  name: "ci",
  token: "pk_secret",
  note: "Copy it now.",
  ondone: () => {},
};

function mockClipboard(writeText: () => Promise<void>): void {
  Object.defineProperty(navigator, "clipboard", {
    value: { writeText },
    configurable: true,
  });
}

describe("IssuedToken", () => {
  afterEach(() => vi.restoreAllMocks());

  it("shows the default text", () => {
    render(IssuedToken, { props: base });

    expect(
      screen.getByText(/Token "ci" created\. Copy it now\./),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Copy token" }),
    ).toBeInTheDocument();
  });

  it("shows a custom title and copy label", () => {
    render(IssuedToken, {
      props: { ...base, title: "Invitation created.", copyLabel: "Copy link" },
    });

    expect(
      screen.getByText(/Invitation created\. Copy it now\./),
    ).toBeInTheDocument();
    expect(screen.queryByText(/Token "ci"/)).not.toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Copy link" }),
    ).toBeInTheDocument();
  });

  it("reports a successful copy", async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    mockClipboard(writeText);
    render(IssuedToken, { props: base });

    await fireEvent.click(screen.getByRole("button", { name: "Copy token" }));

    expect(writeText).toHaveBeenCalledWith("pk_secret");
    expect(await screen.findByText("Copied")).toBeInTheDocument();
  });

  it("asks to copy manually when the clipboard refuses", async () => {
    mockClipboard(vi.fn().mockRejectedValue(new Error("denied")));
    render(IssuedToken, { props: base });

    await fireEvent.click(screen.getByRole("button", { name: "Copy token" }));

    expect(await screen.findByText(/copy it manually/)).toBeInTheDocument();
  });

  it("calls ondone", async () => {
    const ondone = vi.fn();
    render(IssuedToken, { props: { ...base, ondone } });

    await fireEvent.click(screen.getByRole("button", { name: "Done" }));

    expect(ondone).toHaveBeenCalledOnce();
  });

  it("focuses the block on mount", () => {
    render(IssuedToken, { props: base });

    expect(document.activeElement).toBe(screen.getByRole("group"));
  });
});
