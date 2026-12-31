import { render, screen } from "@testing-library/svelte";
import { describe, expect, it, vi } from "vitest";
import { setPageProps } from "@/test/inertia";
import Landing from "./Landing.svelte";

vi.mock("@/Layouts/AppShell.svelte", async () => ({
  default: (await import("@/test/TestShell.svelte")).default,
}));

describe("Landing", () => {
  it("uses the branding name instead of a hard-coded product name", () => {
    const { container } = render(Landing, {
      product_name: "Acme",
      domain: "acme.test",
    });

    expect(container.textContent).toContain("Acme");
    expect(container.textContent).not.toContain("Packio");
  });

  it("shows API examples for this installation", () => {
    const { container } = render(Landing, {
      app_base_url: "https://acme.test/",
    });

    expect(container.textContent).toContain(
      "https://acme.test/api/v1/organizations/acme/packages",
    );
  });

  it("links to the API documentation only when it is public", () => {
    const { unmount } = render(Landing, { api_docs_public: true });
    expect(
      screen.getByRole("link", { name: "API documentation" }),
    ).toHaveAttribute("href", "/api/doc");
    unmount();

    render(Landing, { api_docs_public: false });
    expect(
      screen.queryByRole("link", { name: "API documentation" }),
    ).toBeNull();
  });

  it("shows the legal notice only with OAuth providers", () => {
    setPageProps({
      legal: { privacy_url: "/privacy", terms_url: "/terms" },
    });
    const oauth_providers = [
      { provider: "github" as const, label: "GitHub", enabled: true },
    ];
    const { unmount } = render(Landing, { props: { oauth_providers } });
    expect(
      screen.getByRole("link", { name: "Terms of Service" }),
    ).toBeInTheDocument();
    unmount();

    render(Landing, { props: { oauth_providers: [] } });
    expect(screen.queryByRole("link", { name: "Terms of Service" })).toBeNull();
  });
});
