import { fireEvent, render, screen, within } from "@testing-library/svelte";
import { tick } from "svelte";
import { describe, expect, it, vi } from "vitest";
import { jobTypeLabel } from "@/lib/job";
import { router } from "@/test/inertia";
import type { AdminStoragePayload } from "@/types/pages";
import AdminStorage from "./Storage.svelte";

vi.mock("@/Layouts/AdminShell.svelte", async () => ({
  default: (await import("@/test/TestShell.svelte")).default,
}));

function storage(
  overrides: Partial<AdminStoragePayload> = {},
): AdminStoragePayload {
  return {
    status: "ready",
    run_id: "run-1",
    job_id: "job-1",
    checked_at: "2026-12-29T10:00:00+00:00",
    cleaned_at: null,
    found: { count: 1204, bytes: 3.4 * 1024 ** 3 },
    deleted: { count: 0, bytes: 0 },
    unrecognized_count: 7,
    kept_count: 0,
    failed_count: 0,
    remaining_count: 1204,
    organizations: [
      {
        id: "org-1",
        name: "Acme",
        deleted: false,
        count: 1204,
        bytes: 3.4 * 1024 ** 3,
        packages: [{ name: "acme/tools", count: 1204, bytes: 2048 }],
      },
    ],
    pagination: {
      total: 1,
      current_page: 1,
      per_page: 20,
      last_page: 1,
      has_more_pages: false,
      has_previous_pages: false,
      from: 1,
      to: 1,
    },
    ...overrides,
  };
}

const empty = {
  checked_at: null,
  found: { count: 0, bytes: 0 },
  remaining_count: 0,
  organizations: [],
};

function renderPage(overrides: Partial<AdminStoragePayload> = {}) {
  return render(AdminStorage, { props: { storage: storage(overrides) } });
}

function metric(label: string): string | undefined {
  return screen
    .getByText(label, { selector: "dt" })
    .nextElementSibling?.textContent?.trim();
}

const checkButton = () =>
  screen.queryByRole("button", { name: "Check storage" });
const deleteButton = () =>
  screen.queryByRole("button", { name: "Delete orphaned files" });

describe("Admin storage page", () => {
  it("offers the first check", () => {
    renderPage({ ...empty, status: "never", run_id: null, job_id: null });

    expect(
      screen.getByText("Storage has not been checked yet."),
    ).toBeInTheDocument();
    expect(checkButton()).toBeEnabled();
    expect(screen.queryByText("Orphaned files", { selector: "dt" })).toBeNull();
    expect(screen.queryByText("No orphaned files found.")).toBeNull();
  });

  it("shows the summary and an expandable breakdown of a ready report", () => {
    renderPage();

    expect(metric("Orphaned files")).toBe("1,204");
    expect(metric("Size")).toBe("3.4 GB");
    expect(metric("Unrecognized files")).toBe("7");
    expect(screen.getByText(/^Checked \d{4}-/)).toBeInTheDocument();

    const details = screen.getByText("Acme").closest("details");
    expect(details).not.toBeNull();
    expect(details).not.toHaveAttribute("open");
    const table = within(details as HTMLElement).getByRole("table", {
      name: "Orphaned files of Acme",
    });
    expect(within(table).getByText("acme/tools")).toBeInTheDocument();
    expect(within(table).getByText("2 KB")).toBeInTheDocument();
    expect(screen.queryByRole("navigation", { name: "Pagination" })).toBeNull();
  });

  it.each([
    ["never", {}],
    ["checking", {}],
    ["expired", {}],
    ["cleaning", {}],
    ["cleaned", {}],
    ["failed", {}],
    ["interrupted", {}],
    ["ready", { found: { count: 0, bytes: 0 } }],
  ] as const)("offers no deletion when %s %o", (status, overrides) => {
    renderPage({ status, ...overrides });

    expect(deleteButton()).toBeNull();
  });

  it("confirms the deletion with the number and size of the files", async () => {
    renderPage();

    await fireEvent.click(deleteButton() as HTMLElement);

    const dialog = screen.getByRole("dialog");
    expect(dialog).toHaveTextContent(
      "Permanently deletes 1,204 archive files (3.4 GB) that no package version uses. This cannot be undone.",
    );
    expect(dialog).toHaveTextContent(
      "Do not continue if the database was restored from an older backup, or if another Packio installation uses the same storage: files that are still needed would look orphaned.",
    );
    await fireEvent.click(
      within(dialog).getByRole("button", { name: "Cancel" }),
    );
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(router.post).not.toHaveBeenCalled();
  });

  it("deletes the files of the confirmed report once", async () => {
    let finish = () => {};
    vi.mocked(router.post).mockImplementation((_url, _data, options) => {
      options?.onStart?.({} as never);
      finish = () => options?.onFinish?.({} as never);
    });
    const { rerender } = renderPage();

    await fireEvent.click(deleteButton() as HTMLElement);
    await rerender({
      storage: storage({ run_id: "run-2", found: { count: 1, bytes: 1 } }),
    });
    const dialog = screen.getByRole("dialog");
    expect(dialog).toHaveTextContent("1,204 archive files (3.4 GB)");
    const confirm = within(dialog).getByRole("button", {
      name: "Delete orphaned files",
    });
    // Both clicks land before the button is re-rendered as disabled.
    confirm.click();
    confirm.click();

    expect(router.post).toHaveBeenCalledTimes(1);
    expect(router.post).toHaveBeenCalledWith(
      "/admin/storage/cleanup",
      { run_id: "run-1" },
      expect.anything(),
    );
    finish();
    await tick();
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("tells deleted organizations apart by id", () => {
    const organization = storage().organizations[0];
    renderPage({
      organizations: ["org-2", "org-3"].map((id) => ({
        ...organization,
        id,
        name: "Deleted organization",
        deleted: true,
      })),
    });

    expect(screen.getByText("org-2")).toBeInTheDocument();
    expect(screen.getByText("org-3")).toBeInTheDocument();
    for (const id of ["org-2", "org-3"]) {
      expect(
        screen.getByRole("table", {
          name: `Orphaned files of Deleted organization ${id}`,
          hidden: true,
        }),
      ).toBeInTheDocument();
    }
  });

  it("reports an empty result", () => {
    renderPage({ ...empty, checked_at: "2026-12-29T10:00:00+00:00" });

    expect(screen.getByText("No orphaned files found.")).toBeInTheDocument();
    expect(metric("Orphaned files")).toBe("0");
  });

  it("asks for a new check when the report has expired", () => {
    renderPage({ status: "expired" });

    expect(
      screen.getByText(/This report is older than 24 hours/),
    ).toBeInTheDocument();
    expect(screen.getByText("Acme")).toBeInTheDocument();
    expect(checkButton()).toBeEnabled();
  });

  it("shows a running check", () => {
    renderPage({ ...empty, status: "checking" });

    expect(screen.getByRole("status")).toHaveTextContent("Checking storage");
    expect(screen.getByRole("link", { name: "View job" })).toHaveAttribute(
      "href",
      "/admin/jobs/job-1",
    );
    expect(checkButton()).toBeNull();
  });

  it("shows the progress of a running cleanup", () => {
    renderPage({
      status: "cleaning",
      deleted: { count: 200, bytes: 1024 },
      remaining_count: 1004,
    });

    expect(screen.getByRole("status")).toHaveTextContent(
      "Deleting orphaned files. 1,004 files left.",
    );
    expect(metric("Deleted")).toBe("200");
    expect(metric("Freed")).toBe("1 KB");
    expect(checkButton()).toBeNull();
  });

  it("shows the results of a finished cleanup", () => {
    renderPage({
      status: "cleaned",
      cleaned_at: "2026-12-29T11:00:00+00:00",
      deleted: { count: 1200, bytes: 2 * 1024 ** 3 },
      kept_count: 3,
      failed_count: 1,
      remaining_count: 0,
      organizations: [],
    });

    expect(metric("Deleted")).toBe("1,200");
    expect(metric("Freed")).toBe("2 GB");
    expect(metric("Kept")).toBe("3");
    expect(metric("Failed")).toBe("1");
    expect(screen.getByText(/^Cleaned \d{4}-/)).toBeInTheDocument();
    expect(screen.queryByText("No orphaned files found.")).toBeNull();
    expect(checkButton()).toBeEnabled();
  });

  it.each([
    ["failed", "The storage check failed."],
    ["interrupted", "The storage operation was interrupted."],
  ] as const)("explains a %s operation and links its job", (status, text) => {
    renderPage({ ...empty, status });

    expect(screen.getByRole("alert")).toHaveTextContent(text);
    expect(screen.getByRole("link", { name: "View job" })).toHaveAttribute(
      "href",
      "/admin/jobs/job-1",
    );
    expect(checkButton()).toBeEnabled();
  });

  it("keeps the cleanup results of an interrupted cleanup", () => {
    renderPage({ status: "interrupted", deleted: { count: 5, bytes: 10 } });

    expect(metric("Deleted")).toBe("5");
  });

  it("changes pages", async () => {
    renderPage({
      pagination: {
        ...storage().pagination,
        total: 25,
        last_page: 2,
        has_more_pages: true,
        to: 20,
      },
    });

    await fireEvent.click(screen.getByRole("button", { name: "Next page" }));

    expect(router.get).toHaveBeenCalledWith(
      "/admin/storage",
      { page: 2 },
      { preserveScroll: true },
    );
  });

  it("starts a check once", async () => {
    renderPage();
    vi.mocked(router.post).mockImplementation((_url, _data, options) => {
      options?.onStart?.({} as never);
    });

    const button = screen.getByRole("button", { name: "Check storage" });
    await fireEvent.click(button);

    expect(router.post).toHaveBeenCalledWith(
      "/admin/storage/check",
      {},
      expect.anything(),
    );
    expect(button).toBeDisabled();
  });

  it.each(["checking", "cleaning"] as const)(
    "polls while %s, without overlapping, until done or unmounted",
    async (status) => {
      vi.useFakeTimers();
      let finish = () => {};
      vi.mocked(router.reload).mockImplementation((options) => {
        finish = () => options?.onFinish?.({} as never);
      });
      const { rerender, unmount } = renderPage({ status });

      vi.advanceTimersByTime(15000);
      expect(router.reload).toHaveBeenCalledTimes(1);
      expect(router.reload).toHaveBeenLastCalledWith(
        expect.objectContaining({ only: ["storage"] }),
      );
      finish();
      vi.advanceTimersByTime(5000);
      expect(router.reload).toHaveBeenCalledTimes(2);
      finish();

      await rerender({ storage: storage() });
      vi.advanceTimersByTime(15000);
      expect(router.reload).toHaveBeenCalledTimes(2);

      await rerender({ storage: storage({ status }) });
      unmount();
      vi.advanceTimersByTime(15000);
      expect(router.reload).toHaveBeenCalledTimes(2);
    },
  );

  it("does not poll without a running operation", () => {
    vi.useFakeTimers();
    renderPage();

    vi.advanceTimersByTime(15000);
    expect(router.reload).not.toHaveBeenCalled();
  });

  it("labels the storage jobs", () => {
    expect(jobTypeLabel("storage.archives.check")).toBe(
      "Check Archive Storage",
    );
    expect(jobTypeLabel("storage.archives.cleanup")).toBe(
      "Clean Up Archive Storage",
    );
  });
});
