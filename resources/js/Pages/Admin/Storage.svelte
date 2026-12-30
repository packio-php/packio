<script lang="ts">
  import { router } from "@inertiajs/svelte";
  import { HardDrive, Trash2 } from "@lucide/svelte";
  import Link from "@/Components/core/Link.svelte";
  import AdminShell from "@/Layouts/AdminShell.svelte";
  import Badge from "@/Components/ui/Badge.svelte";
  import Button from "@/Components/ui/Button.svelte";
  import Card from "@/Components/ui/Card.svelte";
  import ConfirmationModal from "@/Components/ui/ConfirmationModal.svelte";
  import Pagination from "@/Components/ui/Pagination.svelte";
  import SectionHeading from "@/Components/ui/SectionHeading.svelte";
  import TableFrame from "@/Components/ui/TableFrame.svelte";
  import { Endpoints } from "@/lib/api";
  import { formatBytes } from "@/lib/bytes";
  import { formatDate } from "@/lib/date";
  import type { AdminStoragePageProps } from "@/types/pages";

  let { auth = {}, storage }: AdminStoragePageProps = $props();
  let starting = $state(false);
  let deleting = $state(false);
  // The report the administrator saw: polling may replace the props meanwhile.
  let confirmation = $state<{
    runId: string | null;
    count: number;
    bytes: number;
  } | null>(null);

  const status = $derived(storage.status);
  const running = $derived(status === "checking" || status === "cleaning");
  const hasReport = $derived(
    storage.checked_at !== null && status !== "checking" && status !== "failed",
  );
  const hasCleanup = $derived(
    status === "cleaning" || status === "cleaned" || status === "interrupted",
  );

  const metrics = $derived([
    ["Orphaned files", formatCount(storage.found.count)],
    ["Size", formatBytes(storage.found.bytes)],
    ["Unrecognized files", formatCount(storage.unrecognized_count)],
    ...(hasCleanup
      ? [
          ["Deleted", formatCount(storage.deleted.count)],
          ["Freed", formatBytes(storage.deleted.bytes)],
          ["Kept", formatCount(storage.kept_count)],
          ["Failed", formatCount(storage.failed_count)],
        ]
      : []),
  ]);

  // Poll while an operation runs; $effect never runs during SSR.
  $effect(() => {
    if (!running) {
      return;
    }

    let reloading = false;
    const timer = setInterval(() => {
      if (reloading) {
        return;
      }

      reloading = true;
      router.reload({
        only: ["storage"],
        onFinish: () => {
          reloading = false;
        },
      });
    }, 5000);

    return () => clearInterval(timer);
  });

  function formatCount(count: number): string {
    return count.toLocaleString("en-US");
  }

  function files(count: number): string {
    return `${formatCount(count)} ${count === 1 ? "file" : "files"}`;
  }

  function checkStorage(): void {
    router.post(
      Endpoints.admin.checkStorage(),
      {},
      {
        onStart: () => {
          starting = true;
        },
        onFinish: () => {
          starting = false;
        },
      },
    );
  }

  function deleteFiles(): void {
    if (!confirmation || deleting) {
      return;
    }

    deleting = true;
    router.post(
      Endpoints.admin.cleanupStorage(),
      { run_id: confirmation.runId },
      {
        onFinish: () => {
          deleting = false;
          confirmation = null;
        },
      },
    );
  }

  function changePage(page: number): void {
    router.get(Endpoints.admin.storage(), { page }, { preserveScroll: true });
  }
</script>

<svelte:head>
  <title>Admin Storage</title>
</svelte:head>

{#snippet jobLink()}
  {#if storage.job_id}
    <Link
      class="font-medium underline"
      href={Endpoints.admin.job(storage.job_id)}
    >
      View job
    </Link>
  {/if}
{/snippet}

<AdminShell title="Admin Storage" {auth}>
  <div
    class="admin-content-inner mx-auto w-full max-w-[80rem] px-4 py-6 sm:px-6 sm:py-8 xl:px-8 xl:py-10"
  >
    <div class="grid min-w-0 gap-6">
      <div class="flex flex-wrap items-start justify-between gap-4">
        <SectionHeading
          eyebrow="Administration"
          title="Storage"
          description="Archive files in storage that no package version uses."
        />
        {#if !running}
          <div class="flex flex-wrap gap-3">
            <Button
              className="gap-2 rounded-full"
              disabled={starting || deleting}
              variant="secondary"
              onclick={checkStorage}
            >
              <HardDrive aria-hidden="true" size={15} />
              Check storage
            </Button>
            {#if status === "ready" && storage.found.count > 0}
              <Button
                className="gap-2 rounded-full"
                disabled={starting || deleting}
                variant="danger"
                onclick={() =>
                  (confirmation = {
                    runId: storage.run_id,
                    ...storage.found,
                  })}
              >
                <Trash2 aria-hidden="true" size={15} />
                Delete orphaned files
              </Button>
            {/if}
          </div>
        {/if}
      </div>

      {#if status === "never"}
        <Card className="rounded-[1.25rem] p-4">
          <p class="text-sm ui-muted">Storage has not been checked yet.</p>
        </Card>
      {:else if running}
        <Card className="rounded-[1.25rem] p-4">
          <p class="text-sm ui-muted" role="status">
            {status === "checking"
              ? "Checking storage."
              : `Deleting orphaned files. ${files(storage.remaining_count)} left.`}
          </p>
          <p class="mt-2 text-sm">{@render jobLink()}</p>
        </Card>
      {:else if status === "failed" || status === "interrupted"}
        <Card className="rounded-[1.25rem] p-4">
          <p class="text-sm ui-title" role="alert">
            {status === "failed"
              ? "The storage check failed. See the job for the reason, then run a new check."
              : "The storage operation was interrupted. Its job stopped before finishing. Run a new check."}
          </p>
          <p class="mt-2 text-sm">{@render jobLink()}</p>
        </Card>
      {:else if status === "expired"}
        <Card className="rounded-[1.25rem] p-4">
          <p class="text-sm ui-title">
            This report is older than 24 hours, so its files can no longer be
            deleted. Run a new check to see the current state.
          </p>
        </Card>
      {/if}

      {#if hasReport}
        <Card className="rounded-[1.25rem] p-4">
          <section aria-labelledby="storage-summary">
            <h2 id="storage-summary" class="text-base font-semibold ui-title">
              Summary
            </h2>
            <p class="mt-1 flex flex-wrap gap-x-4 text-sm ui-muted">
              <span>Checked {formatDate(storage.checked_at)}</span>
              {#if storage.cleaned_at}
                <span>Cleaned {formatDate(storage.cleaned_at)}</span>
              {/if}
            </p>
            <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
              {#each metrics as [label, value] (label)}
                <div class="ui-inset rounded-xl border p-3 theme-border">
                  <dt class="text-xs uppercase tracking-wider ui-muted">
                    {label}
                  </dt>
                  <dd class="mt-1 text-xl font-semibold ui-title">{value}</dd>
                </div>
              {/each}
            </dl>
          </section>
        </Card>

        {#if (status === "ready" || status === "expired") && storage.found.count === 0}
          <Card className="rounded-[1.25rem] p-4">
            <p class="text-sm ui-muted">No orphaned files found.</p>
          </Card>
        {/if}

        {#each storage.organizations as organization (organization.id)}
          <Card as="details" className="rounded-[1.25rem] px-5 py-3">
            <summary class="cursor-pointer text-sm">
              <span class="font-semibold ui-title">{organization.name}</span>
              {#if organization.deleted}
                <span class="ml-2 break-all ui-muted">{organization.id}</span>
                <Badge tone="neutral">Deleted</Badge>
              {/if}
              <span class="ml-2 ui-muted">
                {files(organization.count)}, {formatBytes(organization.bytes)}
              </span>
            </summary>
            <TableFrame
              ariaLabel={organization.deleted
                ? `Orphaned files of ${organization.name} ${organization.id}`
                : `Orphaned files of ${organization.name}`}
              className="mt-3"
            >
              <thead>
                <tr>
                  <th scope="col" class="px-4 py-3">Package</th>
                  <th scope="col" class="px-4 py-3 text-right">Files</th>
                  <th scope="col" class="px-4 py-3 text-right">Size</th>
                </tr>
              </thead>
              <tbody>
                {#each organization.packages as item (item.name)}
                  <tr>
                    <td class="break-all px-4 py-3">{item.name}</td>
                    <td class="px-4 py-3 text-right">
                      {formatCount(item.count)}
                    </td>
                    <td class="whitespace-nowrap px-4 py-3 text-right">
                      {formatBytes(item.bytes)}
                    </td>
                  </tr>
                {/each}
              </tbody>
            </TableFrame>
          </Card>
        {/each}

        {#if storage.pagination.last_page > 1 || storage.pagination.current_page > 1}
          <Pagination
            currentPage={storage.pagination.current_page}
            lastPage={storage.pagination.last_page}
            hasMorePages={storage.pagination.has_more_pages}
            hasPreviousPages={storage.pagination.has_previous_pages}
            from={storage.pagination.from}
            to={storage.pagination.to}
            total={storage.pagination.total}
            perPage={storage.pagination.per_page}
            onPageChange={changePage}
            showPerPageSelector={false}
          />
        {/if}
      {/if}
    </div>
  </div>
</AdminShell>

<ConfirmationModal
  open={confirmation !== null}
  eyebrow="Danger zone"
  title="Delete orphaned files?"
  confirmLabel="Delete orphaned files"
  confirming={deleting}
  onConfirm={deleteFiles}
  onCancel={() => (confirmation = null)}
>
  {#if confirmation}
    <div class="grid gap-3 text-sm leading-6 ui-muted">
      <p>
        Permanently deletes {formatCount(confirmation.count)} archive
        {confirmation.count === 1 ? "file" : "files"} ({formatBytes(
          confirmation.bytes,
        )}) that no package version uses. This cannot be undone.
      </p>
      <p>
        Do not continue if the database was restored from an older backup, or if
        another Packio installation uses the same storage: files that are still
        needed would look orphaned.
      </p>
    </div>
  {/if}
</ConfirmationModal>
