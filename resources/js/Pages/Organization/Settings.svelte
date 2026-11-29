<script lang="ts">
  import { router } from "@inertiajs/svelte";
  import FieldErrors from "@/Components/forms/FieldErrors.svelte";
  import AppShell from "@/Layouts/AppShell.svelte";
  import Button from "@/Components/ui/Button.svelte";
  import Card from "@/Components/ui/Card.svelte";
  import ConfirmationModal from "@/Components/ui/ConfirmationModal.svelte";
  import Input from "@/Components/ui/Input.svelte";
  import Link from "@/Components/core/Link.svelte";
  import SourceProviderInstancesSection from "./Partials/SourceProviderInstancesSection.svelte";
  import SectionHeading from "@/Components/ui/SectionHeading.svelte";
  import { hasFieldErrors } from "@/lib/validationErrors";
  import { formatDate } from "@/lib/date";
  import { mergeBranding } from "@/lib/branding";
  import type { AuthPayload } from "@/types/auth";
  import type { Branding } from "@/types/branding";
  import type { OrganizationSummary } from "@/types/organization";
  import type {
    OrganizationSettingsPayload,
    ValidationErrors,
  } from "@/types/pages";

  interface Props {
    auth?: AuthPayload;
    branding?: Partial<Branding>;
    organization?: OrganizationSummary | null;
    settings?: OrganizationSettingsPayload | null;
    errors?: ValidationErrors;
    old?: { name?: string; anonymous_access?: string };
    can_manage?: boolean;
    members_count?: number;
    source_provider_instances_enabled?: boolean;
    self_hosted_source_providers?: { key: string; label: string }[];
  }

  let {
    auth = {},
    branding = {},
    organization = null,
    settings = null,
    errors = {},
    old = {},
    can_manage = false,
    members_count = 0,
    source_provider_instances_enabled = false,
    self_hosted_source_providers = [],
  }: Props = $props();

  let organizationDeleteConfirmOpen = $state(false);
  let organizationDeleting = $state(false);
  let confirmationName = $state("");
  // Server errors are props; hide a stale one until the next delete attempt.
  let confirmationErrorHidden = $state(false);
  let saving = $state(false);
  let resolvedBranding = $derived(mergeBranding(branding ?? {}));
  // svelte-ignore state_referenced_locally
  let organizationName = $state(old?.name ?? settings?.name ?? "");
  // svelte-ignore state_referenced_locally
  let anonymousAccess = $state(
    (old?.anonymous_access ?? (settings?.anonymous_access ? "1" : "")) === "1",
  );
  let dirty = $derived(
    organizationName !== (settings?.name ?? "") ||
      anonymousAccess !== !!settings?.anonymous_access,
  );
  let showInstances = $derived(source_provider_instances_enabled && can_manage);

  function withOrganization(path: string): string {
    if (!organization?.slug) {
      return path;
    }

    return path === "/"
      ? `/organization/${organization.slug}`
      : `/organization/${organization.slug}${path}`;
  }

  function submit(event: Event): void {
    event.preventDefault();
    if (saving || !dirty) {
      return;
    }

    const form = event.currentTarget as HTMLFormElement;

    router.post(form.action, Object.fromEntries(new FormData(form)), {
      preserveScroll: true,
      preserveState: "errors",
      onStart: () => (saving = true),
      onFinish: () => (saving = false),
    });
  }

  function confirmOrganizationDelete(): void {
    if (organizationDeleting) {
      return;
    }

    confirmationErrorHidden = false;
    router.post(
      withOrganization("/settings/delete"),
      { confirmation_name: confirmationName },
      {
        preserveScroll: true,
        preserveState: "errors",
        onStart: () => (organizationDeleting = true),
        onFinish: () => (organizationDeleting = false),
      },
    );
  }
</script>

<svelte:head>
  <title>Organization settings</title>
</svelte:head>

<AppShell title="Organization settings" {auth}>
  <div
    class={showInstances ? "grid gap-6" : "mx-auto grid w-full max-w-3xl gap-6"}
  >
    <h2 class="text-3xl font-semibold" style="color: var(--page-ink);">
      Organization settings
    </h2>

    <section
      class={showInstances
        ? "grid items-start gap-6 lg:grid-cols-2"
        : "grid items-start gap-6"}
    >
      <Card className="rounded-[1.75rem] p-6">
        <SectionHeading title="General" className="mb-4" />

        {#if can_manage}
          <form
            class="grid gap-5"
            method="POST"
            action={withOrganization("/settings")}
            onsubmit={submit}
          >
            <div class="grid gap-2">
              <label
                for="organization-name"
                class="text-sm font-medium ui-title"
              >
                Organization name
              </label>
              <Input
                id="organization-name"
                name="name"
                maxlength={50}
                required
                bind:value={organizationName}
                invalid={hasFieldErrors(errors, "name")}
              />
              <FieldErrors {errors} field="name" />
            </div>

            <div class="grid gap-1">
              <span class="text-sm font-medium ui-title">Route key</span>
              <span class="ui-code w-fit rounded-xl px-3 py-1 text-sm">
                {settings?.route_key || organization?.slug || ""}
              </span>
              <span class="text-xs ui-muted">Used in registry URLs</span>
            </div>

            <label class="flex items-start gap-3">
              <input
                type="checkbox"
                role="switch"
                name="anonymous_access"
                value="1"
                class="mt-1"
                checked={anonymousAccess}
                onchange={(event) =>
                  (anonymousAccess = event.currentTarget.checked)}
              />
              <span class="grid gap-1">
                <span class="text-sm font-medium ui-title">
                  Anonymous access
                </span>
                <span class="text-sm ui-muted">
                  Guests can install public packages without a registry token.
                  When off, all registry endpoints require authentication,
                  including public packages.
                </span>
              </span>
            </label>

            <Button
              className="w-fit rounded-full px-5"
              type="submit"
              variant="primary"
              disabled={!dirty || saving}
            >
              Save settings
            </Button>
          </form>
        {:else}
          <dl class="grid gap-3 text-sm">
            <div>
              <dt class="ui-muted">Organization name</dt>
              <dd class="ui-title">{settings?.name ?? organization?.name}</dd>
            </div>
            <div>
              <dt class="ui-muted">Route key</dt>
              <dd class="ui-title">
                {settings?.route_key || organization?.slug || ""}
              </dd>
            </div>
            <div>
              <dt class="ui-muted">Anonymous access</dt>
              <dd class="ui-title">
                {settings?.anonymous_access ? "Enabled" : "Disabled"}
              </dd>
            </div>
          </dl>
        {/if}

        <p class="mt-5 text-sm ui-muted">
          Created {formatDate(settings?.created_at)} ·
          <Link href={withOrganization("/members")} class="underline">
            Members ({members_count})
          </Link>
        </p>
      </Card>

      {#if showInstances}
        <SourceProviderInstancesSection
          organizationSlug={organization?.slug ?? ""}
          appBaseUrl={resolvedBranding.appBaseUrl}
          providers={self_hosted_source_providers}
        />
      {/if}
    </section>

    {#if can_manage}
      <Card className="rounded-[1.75rem] p-6">
        <div class="flex flex-wrap items-center justify-between gap-4">
          <SectionHeading
            eyebrow="Danger zone"
            title="Delete organization permanently"
            description="Removes the organization and its data without recovery."
            className="max-w-xl"
          />
          <Button
            className="rounded-full px-5"
            variant="danger"
            onclick={() => {
              confirmationName = "";
              confirmationErrorHidden = true;
              organizationDeleteConfirmOpen = true;
            }}
          >
            Delete organization
          </Button>
        </div>
      </Card>

      <ConfirmationModal
        open={organizationDeleteConfirmOpen}
        eyebrow="Organization"
        title="Delete organization?"
        description="This removes the organization and its data without recovery."
        confirmLabel="Delete organization"
        cancelLabel="Keep organization"
        confirming={organizationDeleting}
        confirmDisabled={confirmationName !== settings?.name}
        initialFocus="#confirmation-name"
        onCancel={() => {
          organizationDeleteConfirmOpen = false;
          confirmationErrorHidden = true;
        }}
        onConfirm={confirmOrganizationDelete}
      >
        <div class="grid gap-4">
          <p class="font-medium ui-title">{settings?.name}</p>
          <p class="text-sm ui-muted">
            Permanently removed: members, invitations, registry tokens, sources,
            packages, releases, and webhook history.
          </p>
          <div class="grid gap-2">
            <label for="confirmation-name" class="text-sm font-medium ui-title">
              Confirmation name
            </label>
            <Input
              id="confirmation-name"
              name="confirmation_name"
              autocomplete="off"
              placeholder={settings?.name ?? ""}
              bind:value={confirmationName}
              invalid={!confirmationErrorHidden &&
                hasFieldErrors(errors, "confirmation_name")}
            />
            {#if !confirmationErrorHidden}
              <FieldErrors {errors} field="confirmation_name" />
            {/if}
          </div>
        </div>
      </ConfirmationModal>
    {/if}
  </div>
</AppShell>
