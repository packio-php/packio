<script lang="ts">
  import { router, usePage } from "@inertiajs/svelte";
  import { tick } from "svelte";
  import AppShell from "@/Layouts/AppShell.svelte";
  import FieldErrors from "@/Components/forms/FieldErrors.svelte";
  import IssuedToken from "@/Components/IssuedToken.svelte";
  import Button from "@/Components/ui/Button.svelte";
  import Card from "@/Components/ui/Card.svelte";
  import ConfirmationModal from "@/Components/ui/ConfirmationModal.svelte";
  import CopyButton from "@/Components/ui/CopyButton.svelte";
  import Input from "@/Components/ui/Input.svelte";
  import InsetCard from "@/Components/ui/InsetCard.svelte";
  import { browserTimeZone, formatDate } from "@/lib/date";
  import { hasFieldErrors } from "@/lib/validationErrors";
  import type { AuthPayload } from "@/types/auth";
  import type { AppPageProps } from "@/types/app";
  import type { PackioFlashPayload } from "@/types/flash";
  import type { OrganizationSummary } from "@/types/organization";
  import type {
    RegistryTokenPayload,
    TokensIndexPageProps,
    ValidationErrors,
  } from "@/types/pages";

  interface Props {
    auth?: AuthPayload;
    tokens?: RegistryTokenPayload[];
    branding?: TokensIndexPageProps["branding"];
    organization?: OrganizationSummary | null;
    can_manage_tokens?: boolean;
  }

  let {
    auth = {},
    tokens = [],
    organization = null,
    can_manage_tokens = false,
  }: Props = $props();

  const page = usePage<AppPageProps>();
  let errors = $derived(
    (page.props?.errors ?? {}) as unknown as ValidationErrors,
  );
  let issued = $derived(
    (page as { flash?: PackioFlashPayload }).flash?.issued_registry_token ??
      null,
  );

  let formOpen = $state(false);
  let tokenName = $state("");
  let submitting = $state(false);
  let dismissedToken = $state("");
  let tokenPendingRevoke: RegistryTokenPayload | null = $state(null);
  let tokenRevoking = $state(false);
  let nameInput = $state<HTMLInputElement | null>(null);

  function withOrganization(path: string): string {
    if (!organization?.slug) {
      return path;
    }

    return path === "/"
      ? `/organization/${organization.slug}`
      : `/organization/${organization.slug}${path}`;
  }

  async function openForm(): Promise<void> {
    formOpen = true;
    await tick();
    nameInput?.focus();
  }

  async function focusCreateButton(): Promise<void> {
    await tick();
    document.getElementById("registry-token-create")?.focus();
  }

  async function closeForm(): Promise<void> {
    resetForm();
    await focusCreateButton();
  }

  async function dismissIssued(token: string): Promise<void> {
    dismissedToken = token;
    await focusCreateButton();
  }

  function resetForm(): void {
    formOpen = false;
    tokenName = "";
  }

  function submit(): void {
    if (submitting) return;

    router.post(
      withOrganization("/tokens"),
      { name: tokenName },
      {
        preserveScroll: true,
        preserveState: "errors",
        onStart: () => (submitting = true),
        onFinish: () => (submitting = false),
        onSuccess: resetForm,
      },
    );
  }

  function confirmTokenRevoke(): void {
    const token = tokenPendingRevoke;
    if (!token || tokenRevoking) {
      return;
    }

    tokenRevoking = true;
    router.post(
      withOrganization(`/tokens/${token.id}/revoke`),
      {},
      {
        preserveScroll: true,
        onFinish: () => {
          tokenRevoking = false;
          tokenPendingRevoke = null;
        },
      },
    );
  }
</script>

<svelte:head>
  <title>Registry tokens</title>
</svelte:head>

<AppShell title="Registry tokens" {auth} width="4xl">
  <div class="grid gap-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div class="min-w-0">
        <h2 class="text-3xl font-semibold" style="color: var(--page-ink);">
          Registry tokens
        </h2>
        <p class="mt-2 text-sm ui-muted">
          Access to this organization's registry for Composer.
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-3">
        {#if can_manage_tokens}
          <Button
            id="registry-token-create"
            type="button"
            variant="primary"
            onclick={openForm}
          >
            Create registry token
          </Button>
        {/if}
        <a
          class="ui-button-secondary inline-flex h-11 items-center rounded-lg px-5 text-sm font-semibold"
          href={withOrganization("/registry/setup")}
        >
          Composer setup
        </a>
      </div>
    </div>

    <Card className="grid w-full gap-6 rounded-[1.75rem] p-6">
      {#if !can_manage_tokens}
        <p class="text-sm ui-muted">
          Owner membership is required to create or revoke registry tokens.
        </p>
      {/if}

      {#if formOpen}
        <form
          class="grid gap-4 rounded-2xl border p-4 theme-border"
          onsubmit={(event) => {
            event.preventDefault();
            submit();
          }}
        >
          <label class="grid gap-2">
            <span class="text-sm font-medium ui-title">Token name</span>
            <Input
              bind:value={tokenName}
              bind:element={nameInput}
              name="name"
              placeholder="CI deploy token"
              invalid={hasFieldErrors(errors, "name")}
            />
            <FieldErrors {errors} field="name" />
          </label>
          <!-- One grid item with the actions: the always-present live region adds no gap while empty. -->
          <div>
            <div role="alert" class="not-empty:mb-4">
              <FieldErrors {errors} field="registry_token" />
            </div>
            <div class="flex flex-wrap gap-3">
              <Button
                className="w-fit rounded-full px-5"
                type="submit"
                variant="primary"
                disabled={submitting}
              >
                Create token
              </Button>
              <Button type="button" variant="secondary" onclick={closeForm}>
                Cancel
              </Button>
            </div>
          </div>
        </form>
      {/if}

      {#if issued && issued.token !== dismissedToken}
        {#key issued.token}
          <IssuedToken
            name={issued.name}
            token={issued.token}
            note="You can copy it again from the list."
            ondone={() => dismissIssued(issued.token)}
          />
        {/key}
      {/if}

      <div class="grid gap-3">
        {#if tokens.length === 0}
          <p class="text-sm ui-muted">No registry tokens yet</p>
        {:else}
          {#each tokens as token (token.id)}
            <InsetCard as="article" className="p-4">
              <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="grid min-w-0 gap-1">
                  <p class="break-words font-semibold ui-title">{token.name}</p>
                  <code class="break-all font-mono text-xs ui-muted">
                    {token.masked_token}
                  </code>
                  <p class="text-xs ui-muted">
                    Created {formatDate(token.created_at)} ·
                    {token.last_used_at
                      ? `Last used ${formatDate(token.last_used_at)}`
                      : "Never used"}
                  </p>
                  {#if token.issued_by}
                    <p class="break-words text-xs ui-muted">
                      Issued by {token.issued_by}
                    </p>
                  {/if}
                </div>
                <div class="flex flex-wrap items-center gap-2">
                  {#if token.plain_token}
                    <CopyButton value={token.plain_token} label="Copy token" />
                  {/if}
                  {#if token.can_revoke}
                    <Button
                      className="w-fit"
                      variant="chipDanger"
                      type="button"
                      onclick={() => (tokenPendingRevoke = token)}
                    >
                      Revoke
                    </Button>
                  {/if}
                </div>
              </div>
            </InsetCard>
          {/each}
          <p class="text-xs ui-muted">Time zone: {browserTimeZone()}</p>
        {/if}
      </div>
    </Card>
  </div>

  <ConfirmationModal
    open={tokenPendingRevoke !== null}
    eyebrow="Registry token"
    title="Revoke token?"
    description="Composer and CI using this token will lose access to the registry immediately."
    confirmLabel="Revoke token"
    cancelLabel="Cancel"
    confirming={tokenRevoking}
    onCancel={() => (tokenPendingRevoke = null)}
    onConfirm={confirmTokenRevoke}
  >
    {#if tokenPendingRevoke}
      <div class="ui-inset grid gap-2 rounded-xl border p-4">
        <p class="font-medium ui-title">{tokenPendingRevoke.name}</p>
        <p class="break-all font-mono text-xs ui-muted">
          {tokenPendingRevoke.masked_token}
        </p>
      </div>
    {/if}
  </ConfirmationModal>
</AppShell>
