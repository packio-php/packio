import { render, screen } from "@testing-library/svelte";
import { describe, expect, it } from "vitest";
import { setPageUrl } from "@/test/inertia";
import AdminSidebar from "./AdminSidebar.svelte";

describe("AdminSidebar", () => {
  it("lists Storage between Jobs and Settings", () => {
    render(AdminSidebar);

    const labels = screen
      .getAllByRole("link")
      .map((link) => link.textContent?.trim());
    const storage = labels.indexOf("Storage");

    expect(labels.slice(storage - 1, storage + 2)).toEqual([
      "Jobs",
      "Storage",
      "Settings",
    ]);
    expect(screen.getByRole("link", { name: "Storage" })).toHaveAttribute(
      "href",
      "/admin/storage",
    );
  });

  it("highlights Storage on its page", () => {
    setPageUrl("/admin/storage?page=2");
    render(AdminSidebar);

    expect(
      screen.getByRole("link", { name: "Storage" }).getAttribute("style"),
    ).toContain("--accent-soft");
  });
});
