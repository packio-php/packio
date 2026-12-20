import { fireEvent, render, screen, within } from "@testing-library/svelte";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { resetInertiaMocks, router } from "@/test/inertia";
import { formatDate } from "@/lib/date";
import AdminSettings from "./Settings.svelte";

vi.mock("@/Layouts/AdminShell.svelte", async () => ({
  default: (await import("@/test/TestShell.svelte")).default,
}));

describe("Admin settings page", () => {
  beforeEach(() => {
    resetInertiaMocks();
  });

  it("renders and submits API documentation public override", async () => {
    render(AdminSettings, {
      props: {
        settings: {
          definitions: [
            {
              allowed_values: ["inherit", "on", "off"],
              config_path: "api.docs.public",
              group: "api",
              help_text:
                "Controls whether API documentation is visible without signing in.",
              key: "api.docs.public",
              label: "Public API documentation",
              provider_key: null,
            },
          ],
          values: {
            "api.docs.public": {
              effective: true,
              fallback: true,
              fallback_source: "api.docs.public",
              override: "inherit",
            },
          },
        },
      },
    });

    expect(screen.getByRole("heading", { name: "API" })).toBeInTheDocument();
    expect(screen.getByText("Public API documentation")).toBeInTheDocument();

    const overrideGroup = screen.getByLabelText(
      "Public API documentation override",
    );
    await fireEvent.click(
      within(overrideGroup).getByRole("button", {
        name: "Off",
      }),
    );
    await fireEvent.submit(
      screen.getByRole("button", { name: "Save settings" }),
    );

    expect(router.post).toHaveBeenCalledWith(
      "/admin/settings",
      {
        settings: {
          "api.docs.public": "off",
        },
      },
      {
        preserveScroll: true,
      },
    );
  });

  it("renders and submits HTTP CORS override", async () => {
    render(AdminSettings, {
      props: {
        settings: {
          definitions: [
            {
              allowed_values: ["inherit", "on", "off"],
              config_path: "packio.cors.enabled",
              group: "http",
              help_text:
                "Controls whether Packio sends CORS responses for configured origins.",
              key: "http.cors.enabled",
              label: "CORS",
              provider_key: null,
            },
          ],
          values: {
            "http.cors.enabled": {
              effective: true,
              fallback: true,
              fallback_source: "packio.cors.enabled",
              override: "inherit",
            },
          },
        },
      },
    });

    expect(screen.getByRole("heading", { name: "HTTP" })).toBeInTheDocument();
    expect(screen.getByText("CORS")).toBeInTheDocument();

    const overrideGroup = screen.getByLabelText("CORS override");
    await fireEvent.click(
      within(overrideGroup).getByRole("button", {
        name: "Off",
      }),
    );
    await fireEvent.submit(
      screen.getByRole("button", { name: "Save settings" }),
    );

    expect(router.post).toHaveBeenCalledWith(
      "/admin/settings",
      {
        settings: {
          "http.cors.enabled": "off",
        },
      },
      {
        preserveScroll: true,
      },
    );
  });

  it("side cards do not stretch", () => {
    const { container } = render(AdminSettings, {
      props: { settings: { definitions: [], values: {} } },
    });

    expect(container.querySelector(".content-start")).not.toBeNull();
  });

  describe("Version card", () => {
    const base = {
      checked_at: "2026-12-20T10:00:00+00:00",
      installed: "0.10.3",
      latest: "0.11.0",
    };

    it.each([
      ["up_to_date", "Up to date"],
      ["update_available", "Update available"],
      ["not_checked", "Not checked yet"],
      ["disabled", "Checks disabled"],
      ["unknown", "Version unknown"],
    ] as const)("shows the %s status", (status, label) => {
      render(AdminSettings, {
        props: { app_update: { ...base, status } },
      });

      const card = screen
        .getByRole("heading", { name: "Version" })
        .closest("div")!.parentElement!;
      expect(within(card).getByText("Installed")).toBeInTheDocument();
      expect(within(card).getByText("0.10.3")).toBeInTheDocument();
      expect(within(card).getByText(label)).toBeInTheDocument();
      expect(
        within(card).getByText(formatDate(base.checked_at)),
      ).toBeInTheDocument();
    });

    it("links the latest release in a new tab", () => {
      render(AdminSettings, {
        props: { app_update: { ...base, status: "update_available" } },
      });

      const link = screen.getByRole("link", { name: "0.11.0" });
      expect(link).toHaveAttribute(
        "href",
        "https://github.com/packio-php/packio/releases/tag/v0.11.0",
      );
      expect(link).toHaveAttribute("target", "_blank");
      expect(link).toHaveAttribute("rel", "noopener noreferrer");
    });

    it("shows dashes without a latest release or check time", () => {
      render(AdminSettings, {
        props: {
          app_update: {
            checked_at: null,
            installed: "0.10.3",
            latest: null,
            status: "not_checked",
          },
        },
      });

      const card = screen
        .getByRole("heading", { name: "Version" })
        .closest("div")!.parentElement!;
      expect(within(card).queryAllByRole("link")).toHaveLength(0);
      expect(screen.getAllByText("—")).toHaveLength(2);
    });

    it("is placed first in the right column", () => {
      const { container } = render(AdminSettings, {
        props: { app_update: { ...base, status: "up_to_date" } },
      });

      const first =
        container.querySelector(".content-start")!.firstElementChild!;
      expect(
        within(first as HTMLElement).getByText("Version"),
      ).toBeInTheDocument();
    });

    it("renders without the app_update prop", () => {
      render(AdminSettings, { props: {} });

      expect(screen.queryByRole("heading", { name: "Version" })).toBeNull();
    });
  });

  it("shows and submits the update check toggle in the System group", async () => {
    render(AdminSettings, {
      props: {
        settings: {
          definitions: [
            {
              allowed_values: ["inherit", "on", "off"],
              config_path: "update_check.enabled",
              group: "system",
              help_text:
                "Checks GitHub for a new Packio release in the background. GitHub sees the server IP address; no user or installation data is sent.",
              key: "system.update_check",
              label: "Update check",
              provider_key: null,
            },
          ],
          values: {
            "system.update_check": {
              effective: true,
              fallback: true,
              fallback_source: "update_check.enabled",
              override: "inherit",
            },
          },
        },
      },
    });

    expect(screen.getByRole("heading", { name: "System" })).toBeInTheDocument();
    expect(screen.getByText("Update check")).toBeInTheDocument();
    await fireEvent.click(
      within(screen.getByLabelText("Update check override")).getByRole(
        "button",
        { name: "Off" },
      ),
    );
    await fireEvent.submit(
      screen.getByRole("button", { name: "Save settings" }),
    );

    expect(router.post).toHaveBeenCalledWith(
      "/admin/settings",
      { settings: { "system.update_check": "off" } },
      { preserveScroll: true },
    );
  });
});
