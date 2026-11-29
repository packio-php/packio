import {
  fireEvent,
  render,
  screen,
  waitFor,
  within,
} from "@testing-library/svelte";
import { describe, expect, it, vi } from "vitest";
import { apiClient } from "@/lib/api";
import { router } from "@/test/inertia";
import Settings from "./Settings.svelte";

vi.mock("@/Layouts/AppShell.svelte", async () => ({
  default: (await import("@/test/TestShell.svelte")).default,
}));

const organization = {
  id: "org-1",
  name: "Acme",
  slug: "acme",
  anonymous_access: false,
};

const settings = {
  name: "Acme",
  route_key: "acme",
  anonymous_access: false,
  created_at: "2024-01-01T00:00:00",
};

describe("Organization settings page", () => {
  it("posts organization settings form", async () => {
    render(Settings, {
      props: { organization, settings, can_manage: true },
    });

    await fireEvent.input(screen.getByLabelText("Organization name"), {
      target: { value: "Acme Registry" },
    });
    await fireEvent.click(screen.getByRole("switch"));
    await fireEvent.submit(
      screen.getByRole("button", { name: "Save settings" }),
    );

    expect(router.post).toHaveBeenCalledWith(
      expect.stringContaining("/organization/acme/settings"),
      {
        name: "Acme Registry",
        anonymous_access: "1",
      },
      expect.objectContaining({
        preserveScroll: true,
        preserveState: "errors",
      }),
    );
  });

  it("enables Save settings only when values differ from the saved ones", async () => {
    render(Settings, {
      props: { organization, settings, can_manage: true },
    });
    const save = screen.getByRole("button", { name: "Save settings" });
    const name = screen.getByLabelText("Organization name");

    expect(save).toBeDisabled();
    await fireEvent.input(name, { target: { value: "Acme 2" } });
    expect(save).toBeEnabled();
    await fireEvent.input(name, { target: { value: "Acme" } });
    expect(save).toBeDisabled();
    await fireEvent.click(screen.getByRole("switch"));
    expect(save).toBeEnabled();
    await fireEvent.click(screen.getByRole("switch"));
    expect(save).toBeDisabled();
  });

  it("blocks Save settings during the request and keeps values on error", async () => {
    render(Settings, {
      props: {
        organization,
        settings,
        can_manage: true,
        errors: { name: ["Name is taken."] },
      },
    });
    await fireEvent.input(screen.getByLabelText("Organization name"), {
      target: { value: "Taken" },
    });
    await fireEvent.submit(
      screen.getByRole("button", { name: "Save settings" }),
    );

    const options = vi.mocked(router.post).mock.calls.at(-1)?.[2] as {
      onStart: () => void;
      onFinish: () => void;
    };
    options.onStart();
    expect(
      await screen.findByRole("button", { name: "Save settings" }),
    ).toBeDisabled();
    options.onFinish();
    await waitFor(() =>
      expect(
        screen.getByRole("button", { name: "Save settings" }),
      ).toBeEnabled(),
    );
    expect(screen.getByLabelText("Organization name")).toHaveValue("Taken");
    expect(screen.getByText("Name is taken.")).toBeInTheDocument();
  });

  it("lays out one column without instances and has no Status card", () => {
    render(Settings, {
      props: { organization, settings, can_manage: true, members_count: 3 },
    });

    expect(
      screen.getByRole("heading", { level: 2, name: "Organization settings" }),
    ).toBeInTheDocument();
    expect(screen.queryByText("Status")).not.toBeInTheDocument();
    expect(screen.queryByText(/Updated/)).not.toBeInTheDocument();
    expect(screen.getByText(/Created/)).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Members (3)" })).toHaveAttribute(
      "href",
      "/organization/acme/members",
    );
    expect(screen.getByText("Used in registry URLs")).toBeInTheDocument();
  });

  it("keeps one column when instances are shown", () => {
    vi.spyOn(apiClient, "get").mockResolvedValue({
      ok: true,
      status: 200,
      data: { instances: [] },
    });
    const { container } = render(Settings, {
      props: {
        organization,
        settings,
        can_manage: true,
        source_provider_instances_enabled: true,
      },
    });

    expect(container.querySelector("section")).not.toHaveClass(
      "lg:grid-cols-2",
    );
    expect(
      screen.getByRole("heading", { name: "Self-hosted instances" }),
    ).toBeInTheDocument();
  });

  it("hides a stale confirmation error when the dialog is reopened", async () => {
    render(Settings, {
      props: {
        organization,
        settings,
        can_manage: true,
        errors: { confirmation_name: ["The name does not match."] },
      },
    });
    const opener = screen.getByRole("button", { name: "Delete organization" });
    await fireEvent.click(opener);
    expect(
      screen.queryByText("The name does not match."),
    ).not.toBeInTheDocument();
    await fireEvent.input(screen.getByLabelText("Confirmation name"), {
      target: { value: "Acme" },
    });
    await fireEvent.click(
      within(screen.getByRole("dialog")).getByRole("button", {
        name: "Delete organization",
      }),
    );
    expect(screen.getByText("The name does not match.")).toBeInTheDocument();
    await fireEvent.click(
      screen.getByRole("button", { name: "Keep organization" }),
    );
    await fireEvent.click(opener);
    expect(
      screen.queryByText("The name does not match."),
    ).not.toBeInTheDocument();
  });

  it("shows a read-only view to members without instances or danger zone", () => {
    const get = vi.spyOn(apiClient, "get");
    render(Settings, {
      props: {
        organization,
        settings,
        can_manage: false,
        source_provider_instances_enabled: true,
      },
    });

    expect(screen.getByText("Disabled")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Save settings/ })).toBeNull();
    expect(screen.queryByText("Danger zone")).not.toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Delete organization" }),
    ).toBeNull();
    expect(get).not.toHaveBeenCalled();
  });

  it("confirms organization deletion only with the exact name", async () => {
    render(Settings, {
      props: { organization, settings, can_manage: true },
    });
    const opener = screen.getByRole("button", { name: "Delete organization" });
    opener.focus();
    await fireEvent.click(opener);

    const dialog = await screen.findByRole("dialog");
    const input = within(dialog).getByLabelText("Confirmation name");
    const confirm = within(dialog).getByRole("button", {
      name: "Delete organization",
    });
    await waitFor(() => expect(input).toHaveFocus());
    expect(confirm).toBeDisabled();

    await fireEvent.input(input, { target: { value: "acme" } });
    expect(confirm).toBeDisabled();
    await fireEvent.input(input, { target: { value: "Acme" } });
    expect(confirm).toBeEnabled();
    await fireEvent.click(confirm);

    expect(router.post).toHaveBeenCalledWith(
      "/organization/acme/settings/delete",
      { confirmation_name: "Acme" },
      expect.objectContaining({ preserveState: "errors" }),
    );
  });

  it("keeps the deletion dialog open on a confirmation error and refocuses on cancel", async () => {
    render(Settings, {
      props: {
        organization,
        settings,
        can_manage: true,
        errors: { confirmation_name: ["The name does not match."] },
      },
    });
    const opener = screen.getByRole("button", { name: "Delete organization" });
    opener.focus();
    await fireEvent.click(opener);

    const dialog = await screen.findByRole("dialog");
    await fireEvent.input(within(dialog).getByLabelText("Confirmation name"), {
      target: { value: "Acme" },
    });
    await fireEvent.click(
      within(dialog).getByRole("button", { name: "Delete organization" }),
    );
    expect(
      within(dialog).getByText("The name does not match."),
    ).toBeInTheDocument();
    const options = vi.mocked(router.post).mock.calls.at(-1)?.[2] as {
      onFinish: () => void;
    };
    options.onFinish();
    expect(screen.getByRole("dialog")).toBeInTheDocument();

    await fireEvent.click(
      within(screen.getByRole("dialog")).getByRole("button", {
        name: "Keep organization",
      }),
    );
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(opener).toHaveFocus();
  });
});
