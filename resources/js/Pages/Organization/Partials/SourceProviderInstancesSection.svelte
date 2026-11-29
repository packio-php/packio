<script lang="ts">
  import { tick } from "svelte";
  import { Ellipsis } from "@lucide/svelte";
  import { apiClient, Endpoints } from "@/lib/api";
  import Button from "@/Components/ui/Button.svelte";
  import Card from "@/Components/ui/Card.svelte";
  import ConfirmationModal from "@/Components/ui/ConfirmationModal.svelte";
  import SectionHeading from "@/Components/ui/SectionHeading.svelte";
  import SourceProviderInstanceDialog, {
    authModeLabels,
    typeLabel,
    typeNoun,
  } from "./SourceProviderInstanceDialog.svelte";
  import { toast } from "@/lib/toast";
  import type {
    SourceProviderInstanceDependenciesPayload,
    SourceProviderInstancePayload,
  } from "@/types/pages";

  interface Props {
    organizationSlug: string;
    appBaseUrl: string;
    providers?: { key: string; label: string }[];
  }

  let { organizationSlug, appBaseUrl, providers = [] }: Props = $props();

  const types = $derived(
    providers.length > 0
      ? providers
      : [{ key: "gitlab_self_hosted", label: "GitLab Self-Hosted" }],
  );

  type ProviderInstanceResponse = {
    instance: SourceProviderInstancePayload;
  };

  type ProviderInstancesResponse = {
    instances: SourceProviderInstancePayload[];
  };

  type ProviderInstanceDependenciesResponse =
    SourceProviderInstanceDependenciesPayload;

  type ProviderInstanceCleanupResponse = {
    deleted: true;
    deleted_inactive_authorizations_count: number;
    deleted_source_oauth_accounts_count: number;
  };

  let providerInstances: SourceProviderInstancePayload[] = $state([]);
  let providerInstancesLoading = $state(true);
  let loadError = $state("");
  // undefined: closed; null: adding; an instance: editing it.
  let dialogInstance = $state<SourceProviderInstancePayload | null | undefined>(
    undefined,
  );
  let menuFor = $state("");
  let actionError = $state<{ id: string; message: string } | null>(null);
  let pendingDisable = $state<SourceProviderInstancePayload | null>(null);
  let disabling = $state(false);
  let disableError = $state("");
  let providerInstanceDeleting = $state(false);
  let deleteError = $state("");
  let providerInstancePendingDelete =
    $state<SourceProviderInstancePayload | null>(null);
  let providerInstanceDependencies =
    $state<SourceProviderInstanceDependenciesPayload | null>(null);

  function statusLabel(
    status: SourceProviderInstancePayload["status"],
  ): string {
    return status === "active" ? "Active" : "Disabled";
  }

  function host(baseUrl: string): string {
    try {
      return new URL(baseUrl).host;
    } catch {
      return baseUrl;
    }
  }

  async function loadProviderInstances(): Promise<void> {
    const org = organizationSlug;
    if (!org) {
      providerInstancesLoading = false;
      return;
    }

    providerInstancesLoading = true;
    loadError = "";
    const result = await apiClient.get<ProviderInstancesResponse>(
      Endpoints.sources.providerInstances(org),
    );
    providerInstancesLoading = false;

    if (result.ok) {
      providerInstances = result.data.instances;
      return;
    }

    loadError = result.error;
  }

  function instanceSaved(saved: SourceProviderInstancePayload): void {
    providerInstances = providerInstances.some((item) => item.id === saved.id)
      ? providerInstances.map((item) => (item.id === saved.id ? saved : item))
      : [...providerInstances, saved];
    dialogInstance = undefined;
  }

  function menuTrigger(id: string): HTMLElement | null {
    return document.querySelector<HTMLElement>(
      `[data-instance-menu="${id}"] > button[aria-haspopup]`,
    );
  }

  async function openMenu(id: string): Promise<void> {
    menuFor = id;
    await tick();
    menuItems()[0]?.focus();
  }

  function menuItems(): HTMLElement[] {
    return [
      ...document.querySelectorAll<HTMLElement>(
        `[data-instance-menu="${menuFor}"] [role="menuitem"]`,
      ),
    ];
  }

  // Closes the menu and puts focus back on its button, so dialogs opened from it return there.
  function closeMenu(): void {
    const trigger = menuTrigger(menuFor);
    menuFor = "";
    trigger?.focus();
  }

  function handleMenuKeydown(event: KeyboardEvent): void {
    const items = menuItems();
    const index = items.indexOf(document.activeElement as HTMLElement);
    const next = {
      ArrowDown: items[(index + 1) % items.length],
      ArrowUp: items[(index - 1 + items.length) % items.length],
      Home: items[0],
      End: items.at(-1),
    }[event.key];
    if (next) {
      event.preventDefault();
      next.focus();
    } else if (event.key === "Escape") {
      // The page has no other Escape handler while a menu is open.
      event.preventDefault();
      closeMenu();
    } else if (event.key === "Tab") {
      menuFor = "";
    }
  }

  function chooseAction(
    instance: SourceProviderInstancePayload,
    action: "toggle" | "delete",
  ): void {
    closeMenu();
    actionError = null;
    if (action === "delete") {
      void deleteProviderInstance(instance);
    } else if (instance.status === "active") {
      disableError = "";
      pendingDisable = instance;
    } else {
      void setProviderInstanceStatus(instance, true);
    }
  }

  async function setProviderInstanceStatus(
    instance: SourceProviderInstancePayload,
    active: boolean,
  ): Promise<boolean> {
    const org = organizationSlug;
    if (!org) {
      return false;
    }

    const result = await apiClient.post<ProviderInstanceResponse>(
      active
        ? Endpoints.sources.providerInstanceEnable(org, instance.id)
        : Endpoints.sources.providerInstanceDisable(org, instance.id),
    );

    if (result.ok) {
      providerInstances = providerInstances.map((item) =>
        item.id === instance.id ? result.data.instance : item,
      );
      return true;
    }

    if (active) {
      actionError = { id: instance.id, message: result.error };
    } else {
      disableError = result.error;
    }
    return false;
  }

  async function confirmDisable(): Promise<void> {
    if (!pendingDisable || disabling) {
      return;
    }

    disabling = true;
    const done = await setProviderInstanceStatus(pendingDisable, false);
    disabling = false;
    if (done) {
      pendingDisable = null;
    }
  }

  async function deleteProviderInstance(
    instance: SourceProviderInstancePayload,
  ): Promise<void> {
    const org = organizationSlug;
    if (!org || providerInstanceDeleting) {
      return;
    }

    const result = await apiClient.get<ProviderInstanceDependenciesResponse>(
      Endpoints.sources.providerInstanceDependencies(org, instance.id),
    );

    if (!result.ok) {
      actionError = { id: instance.id, message: result.error };
      return;
    }

    deleteError = "";
    providerInstancePendingDelete = instance;
    providerInstanceDependencies = result.data;
  }

  const pendingNoun = $derived(
    typeNoun(types, providerInstancePendingDelete?.provider_type ?? ""),
  );

  function canDeleteProviderInstanceNormally(): boolean {
    return (
      providerInstanceDependencies?.source_count === 0 &&
      providerInstanceDependencies.authorization_count === 0
    );
  }

  function canDeleteProviderInstanceWithInactiveAuthorizations(): boolean {
    return (
      providerInstanceDependencies?.source_count === 0 &&
      providerInstanceDependencies.active_authorization_count === 0 &&
      (providerInstanceDependencies?.inactive_authorization_count ?? 0) > 0
    );
  }

  function dependencyConflict(
    data: unknown,
  ): SourceProviderInstanceDependenciesPayload | null {
    if (!data || typeof data !== "object") {
      return null;
    }

    const dependencies = (data as { dependencies?: unknown }).dependencies;
    if (
      !dependencies ||
      typeof dependencies !== "object" ||
      !Array.isArray((dependencies as { sources?: unknown }).sources) ||
      !Array.isArray(
        (dependencies as { authorizations?: unknown }).authorizations,
      )
    ) {
      return null;
    }

    return dependencies as SourceProviderInstanceDependenciesPayload;
  }

  async function confirmDeleteProviderInstance(): Promise<void> {
    const instance = providerInstancePendingDelete;
    const org = organizationSlug;
    if (!org || !instance || providerInstanceDeleting) {
      return;
    }

    providerInstanceDeleting = true;
    deleteError = "";
    const result = canDeleteProviderInstanceNormally()
      ? await apiClient.delete<{ deleted: boolean }>(
          Endpoints.sources.providerInstance(org, instance.id),
        )
      : canDeleteProviderInstanceWithInactiveAuthorizations()
        ? await apiClient.post<ProviderInstanceCleanupResponse>(
            Endpoints.sources.providerInstanceDeleteInactiveAuthorizations(
              org,
              instance.id,
            ),
          )
        : null;
    providerInstanceDeleting = false;

    if (result?.ok) {
      providerInstances = providerInstances.filter(
        (item) => item.id !== instance.id,
      );
      providerInstancePendingDelete = null;
      providerInstanceDependencies = null;
      if ("deleted_inactive_authorizations_count" in result.data) {
        const cleanupResult = result.data as ProviderInstanceCleanupResponse;
        toast.success(
          `Deleted ${cleanupResult.deleted_inactive_authorizations_count} inactive authorization(s), ${cleanupResult.deleted_source_oauth_accounts_count} OAuth account(s), and the ${typeNoun(types, instance.provider_type)} instance.`,
        );
      } else {
        toast.success(
          `${typeNoun(types, instance.provider_type)} instance deleted.`,
        );
      }
      return;
    }

    if (result) {
      const dependencies =
        result.status === 409 ? dependencyConflict(result.data) : null;
      if (dependencies) {
        providerInstanceDependencies = dependencies;
      }
      deleteError = result.error;
    }
  }
  $effect(() => {
    void loadProviderInstances();
  });
</script>

<svelte:document
  onclick={(event) => {
    if (
      menuFor &&
      !(event.target as Element | null)?.closest(
        `[data-instance-menu="${menuFor}"]`,
      )
    ) {
      menuFor = "";
    }
  }}
/>

<div class="grid gap-6">
  <Card className="rounded-[1.75rem] p-6">
    <div class="flex items-start justify-between gap-4">
      <SectionHeading title="Self-hosted instances" className="min-w-0" />
      <Button
        className="shrink-0 rounded-full px-5"
        type="button"
        variant="primary"
        onclick={() => (dialogInstance = null)}
      >
        Add instance
      </Button>
    </div>

    <div class="mt-4">
      {#if providerInstancesLoading}
        <p class="text-sm ui-muted">Loading instances...</p>
      {:else if loadError}
        <div class="flex flex-wrap items-center gap-3" role="alert">
          <p class="text-sm" style="color: var(--flash-error-text);">
            {loadError}
          </p>
          <Button
            className="rounded-full px-4 py-2 text-sm"
            type="button"
            variant="secondary"
            onclick={loadProviderInstances}
          >
            Retry
          </Button>
        </div>
      {:else if providerInstances.length === 0}
        <p class="text-sm ui-muted">No self-hosted instances yet</p>
      {:else}
        <ul
          class="ui-inset divide-y divide-(--panel-border) rounded-2xl border theme-border"
        >
          {#each providerInstances as instance (instance.id)}
            <li class="grid gap-2 px-4 py-3">
              <div class="flex flex-wrap items-center justify-between gap-3">
                <!-- basis 14rem: below that the action buttons wrap to their own line -->
                <div class="min-w-0 flex-[1_1_14rem]">
                  <div class="flex flex-wrap items-center gap-2">
                    <p class="wrap-anywhere font-medium ui-title">
                      {instance.label}
                    </p>
                    <span
                      class={`rounded-full px-3 py-1 text-xs font-medium ${
                        instance.status === "active"
                          ? "ui-badge-accent"
                          : "ui-badge-muted"
                      }`}
                    >
                      {statusLabel(instance.status)}
                    </span>
                  </div>
                  <p class="mt-1 flex flex-wrap gap-x-2 text-xs ui-muted">
                    <span class="break-all">{host(instance.base_url)}</span>
                    <span aria-hidden="true">·</span>
                    <span>{typeLabel(types, instance.provider_type)}</span>
                    <span aria-hidden="true">·</span>
                    <span>{authModeLabels[instance.auth_mode]}</span>
                  </p>
                </div>
                <div class="ml-auto flex shrink-0 items-center gap-2">
                  <Button
                    className="rounded-full px-4 py-2 text-sm"
                    type="button"
                    variant="secondary"
                    onclick={() => (dialogInstance = instance)}
                  >
                    Edit
                  </Button>
                  <div class="relative" data-instance-menu={instance.id}>
                    <Button
                      type="button"
                      variant="iconSmall"
                      aria-label={`Actions for ${instance.label}`}
                      aria-haspopup="menu"
                      aria-expanded={menuFor === instance.id}
                      onclick={() =>
                        menuFor === instance.id
                          ? (menuFor = "")
                          : openMenu(instance.id)}
                    >
                      <Ellipsis
                        aria-hidden="true"
                        class="h-4 w-4"
                        strokeWidth={2}
                      />
                    </Button>
                    {#if menuFor === instance.id}
                      <div
                        class="absolute right-0 top-[calc(100%+0.4rem)] z-20 min-w-36 overflow-hidden rounded-2xl border shadow-xl"
                        style="border-color: var(--panel-border); background-color: var(--surface);"
                        role="menu"
                        tabindex="-1"
                        aria-label={`Actions for ${instance.label}`}
                        onkeydown={handleMenuKeydown}
                      >
                        <button
                          class="block w-full cursor-pointer px-4 py-2.5 text-left text-sm"
                          type="button"
                          role="menuitem"
                          tabindex="-1"
                          onclick={() => chooseAction(instance, "toggle")}
                        >
                          {instance.status === "active" ? "Disable" : "Enable"}
                        </button>
                        <button
                          class="block w-full cursor-pointer px-4 py-2.5 text-left text-sm"
                          style="color: var(--flash-error-text);"
                          type="button"
                          role="menuitem"
                          tabindex="-1"
                          onclick={() => chooseAction(instance, "delete")}
                        >
                          Delete
                        </button>
                      </div>
                    {/if}
                  </div>
                </div>
              </div>
              {#if actionError?.id === instance.id}
                <p
                  class="text-sm"
                  role="alert"
                  style="color: var(--flash-error-text);"
                >
                  {actionError.message}
                </p>
              {/if}
            </li>
          {/each}
        </ul>
      {/if}
    </div>
  </Card>

  {#if dialogInstance !== undefined}
    <SourceProviderInstanceDialog
      {organizationSlug}
      {appBaseUrl}
      {types}
      instance={dialogInstance}
      onsaved={instanceSaved}
      onclose={() => (dialogInstance = undefined)}
    />
  {/if}

  <ConfirmationModal
    open={pendingDisable !== null}
    eyebrow="Self-hosted instance"
    title="Disable instance?"
    description="New sources and OAuth connections through this instance stop working. Existing OAuth access stops at its next token refresh and then needs reauthorization after the instance is enabled again. Sources and their settings are kept."
    confirmLabel="Disable instance"
    confirming={disabling}
    onCancel={() => (pendingDisable = null)}
    onConfirm={confirmDisable}
  >
    {#if pendingDisable}
      {#if disableError}
        <p class="text-sm" role="alert" style="color: var(--flash-error-text);">
          {disableError}
        </p>
      {/if}
      <div class="ui-inset grid gap-1 rounded-xl border p-4">
        <p class="font-medium ui-title">{pendingDisable.label}</p>
        <p class="break-all text-xs ui-muted">{pendingDisable.base_url}</p>
      </div>
    {/if}
  </ConfirmationModal>

  <ConfirmationModal
    open={providerInstancePendingDelete !== null}
    eyebrow="Self-hosted instance"
    title={canDeleteProviderInstanceNormally()
      ? `Delete ${pendingNoun} instance?`
      : canDeleteProviderInstanceWithInactiveAuthorizations()
        ? `Delete inactive authorizations and ${pendingNoun} instance?`
        : `${pendingNoun} instance has dependencies`}
    description={canDeleteProviderInstanceNormally()
      ? `This removes the organization-level ${pendingNoun} self-hosted provider instance. Orphan OAuth accounts for this instance are removed with it.`
      : canDeleteProviderInstanceWithInactiveAuthorizations()
        ? `This permanently removes the listed inactive authorizations, orphan OAuth accounts for this instance, and then the ${pendingNoun} instance.`
        : "Sources and active authorizations cannot be removed by this action. Resolve or reassign them first."}
    confirmLabel={canDeleteProviderInstanceWithInactiveAuthorizations()
      ? `Delete ${providerInstanceDependencies?.inactive_authorization_count ?? 0} inactive authorization(s) and instance`
      : "Delete instance"}
    cancelLabel="Keep instance"
    confirming={providerInstanceDeleting}
    confirmDisabled={!canDeleteProviderInstanceNormally() &&
      !canDeleteProviderInstanceWithInactiveAuthorizations()}
    onCancel={() => {
      providerInstancePendingDelete = null;
      providerInstanceDependencies = null;
      deleteError = "";
    }}
    onConfirm={confirmDeleteProviderInstance}
  >
    {#if deleteError}
      <p class="text-sm" role="alert" style="color: var(--flash-error-text);">
        {deleteError}
      </p>
    {/if}
    {#if providerInstancePendingDelete}
      <div class="ui-inset grid gap-2 rounded-xl border p-4">
        <p class="font-medium ui-title">
          {providerInstancePendingDelete.label}
        </p>
        <p class="break-all text-xs ui-muted">
          {providerInstancePendingDelete.base_url}
        </p>
        <div class="flex flex-wrap gap-2 pt-1">
          <span
            class="ui-badge-muted rounded-full px-2.5 py-1 text-[11px] font-medium"
          >
            {statusLabel(providerInstancePendingDelete.status)}
          </span>
          <span
            class="ui-badge-muted rounded-full px-2.5 py-1 text-[11px] font-medium"
          >
            {authModeLabels[providerInstancePendingDelete.auth_mode]}
          </span>
        </div>
      </div>

      {#if providerInstanceDependencies}
        {#if providerInstanceDependencies.sources.length > 0}
          <div class="grid gap-2">
            <p class="text-sm font-medium ui-title">
              Sources ({providerInstanceDependencies.source_count})
            </p>
            {#each providerInstanceDependencies.sources as source (source.id)}
              <div class="ui-inset grid gap-1 rounded-xl border p-3 text-sm">
                <p class="font-medium ui-title">{source.name}</p>
                <p class="break-all text-xs ui-muted">{source.url}</p>
                <p class="text-xs ui-muted">
                  {source.id} · {source.provider} · {source.status}
                </p>
              </div>
            {/each}
          </div>
        {/if}

        {#if providerInstanceDependencies.authorizations.some((authorization) => authorization.status === "active")}
          <div class="grid gap-2">
            <p class="text-sm font-medium ui-title">
              Active authorizations ({providerInstanceDependencies.active_authorization_count})
            </p>
            {#each providerInstanceDependencies.authorizations.filter((authorization) => authorization.status === "active") as authorization (authorization.id)}
              <div class="ui-inset grid gap-1 rounded-xl border p-3 text-sm">
                <p class="font-medium ui-title">
                  {authorization.account_name || authorization.auth_strategy}
                </p>
                <p class="text-xs ui-muted">
                  {authorization.id} · {authorization.provider} ·
                  {authorization.auth_strategy} · {authorization.status}
                </p>
              </div>
            {/each}
          </div>
        {/if}

        {#if providerInstanceDependencies.authorizations.some((authorization) => authorization.status === "inactive")}
          <div class="grid gap-2">
            <p class="text-sm font-medium ui-title">
              Inactive authorizations ({providerInstanceDependencies.inactive_authorization_count})
            </p>
            {#each providerInstanceDependencies.authorizations.filter((authorization) => authorization.status === "inactive") as authorization (authorization.id)}
              <div class="ui-inset grid gap-1 rounded-xl border p-3 text-sm">
                <p class="font-medium ui-title">
                  {authorization.account_name || authorization.auth_strategy}
                </p>
                <p class="text-xs ui-muted">
                  {authorization.id} · {authorization.provider} ·
                  {authorization.auth_strategy} · Reauthorization required
                </p>
              </div>
            {/each}
          </div>
        {/if}
      {/if}
    {/if}
  </ConfirmationModal>
</div>
