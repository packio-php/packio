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
  import InsetCard from "@/Components/ui/InsetCard.svelte";
  import Select from "@/Components/ui/Select.svelte";
  import { formatDate } from "@/lib/date";
  import type { AuthPayload } from "@/types/auth";
  import type { AppPageProps } from "@/types/app";
  import type { PackioFlashPayload } from "@/types/flash";
  import type { OrganizationSummary } from "@/types/organization";
  import type {
    OrganizationInvitationListItem,
    OrganizationMemberListItem,
    ValidationErrors,
  } from "@/types/pages";

  interface Props {
    auth?: AuthPayload;
    organization?: OrganizationSummary | null;
    members?: OrganizationMemberListItem[];
    can_manage_members?: boolean;
    invitations?: OrganizationInvitationListItem[];
  }

  let {
    auth = {},
    organization = null,
    members = [],
    can_manage_members = false,
    invitations = [],
  }: Props = $props();
  let inviteRole: "member" | "owner" = $state("member");
  let inviteFormOpen = $state(false);
  let inviteSubmitting = $state(false);
  let dismissedInvitationId = $state("");
  let invitePanel: HTMLElement | undefined = $state();
  let heading: HTMLElement | undefined = $state();
  let membersList: HTMLElement | undefined = $state();

  const page = usePage<AppPageProps>();
  let errors = $derived(
    (page.props?.errors ?? {}) as unknown as ValidationErrors,
  );
  let created = $derived(
    (page as { flash?: PackioFlashPayload }).flash?.created_invitation ?? null,
  );
  let createdInvitation = $derived(
    created && created.id !== dismissedInvitationId
      ? (invitations.find((invite) => invite.id === created.id) ?? null)
      : null,
  );
  let memberPendingRemove: OrganizationMemberListItem | null = $state(null);
  let memberRemoving = $state(false);
  let memberPendingRoleChange: OrganizationMemberListItem | null = $state(null);
  let pendingRole: "member" | "owner" | null = $state(null);
  let roleUpdating = $state(false);
  let revokeTokens = $state(false);
  let invitePendingRevoke: OrganizationInvitationListItem | null = $state(null);
  let inviteRevoking = $state(false);
  let invitePendingDelete: OrganizationInvitationListItem | null = $state(null);
  let inviteDeleting = $state(false);

  const statusLabels = {
    accepted: "Accepted",
    expired: "Expired",
    pending: "Pending",
    revoked: "Revoked",
  } as const;

  function withOrganization(path: string): string {
    if (!organization?.slug) {
      return path;
    }

    return path === "/"
      ? `/organization/${organization.slug}`
      : `/organization/${organization.slug}${path}`;
  }

  let fallbackCreated = $state<HTMLElement>();

  // The form closes after creating, so move focus to the result block.
  $effect(() => fallbackCreated?.focus());

  async function openInviteForm(): Promise<void> {
    inviteFormOpen = true;
    await tick();
    invitePanel?.scrollIntoView?.({ block: "nearest" });
    document.getElementById("invite-role")?.focus();
  }

  async function focusCreateInvite(): Promise<void> {
    await tick();
    document.getElementById("invite-create")?.focus();
  }

  async function closeInviteForm(): Promise<void> {
    inviteFormOpen = false;
    inviteRole = "member";
    await focusCreateInvite();
  }

  async function dismissCreated(id: string): Promise<void> {
    dismissedInvitationId = id;
    await focusCreateInvite();
  }

  function createInvite(): void {
    if (inviteSubmitting) {
      return;
    }

    router.post(
      withOrganization("/invitations"),
      { role: inviteRole },
      {
        preserveScroll: true,
        preserveState: "errors",
        onStart: () => (inviteSubmitting = true),
        onFinish: () => (inviteSubmitting = false),
        onSuccess: () => {
          inviteFormOpen = false;
          inviteRole = "member";
        },
      },
    );
  }

  function confirmMemberRemove(): void {
    const member = memberPendingRemove;
    if (!member || memberRemoving) {
      return;
    }

    const index = members.findIndex((item) => item.id === member.id);
    memberRemoving = true;
    router.post(
      withOrganization(`/members/${member.id}/remove`),
      revokeTokens ? { revoke_tokens: true } : {},
      {
        preserveScroll: true,
        onSuccess: () => focusAfterRemoval(index),
        onFinish: () => {
          memberRemoving = false;
          memberPendingRemove = null;
        },
      },
    );
  }

  // The next row moved into the removed one's place; fall back to the previous row, then the heading.
  async function focusAfterRemoval(index: number): Promise<void> {
    await tick();
    const rows = membersList?.querySelectorAll("li") ?? [];
    const row = rows[index] ?? rows[index - 1];
    (row?.querySelector("button") ?? heading)?.focus();
  }

  function openRoleChange(
    member: OrganizationMemberListItem,
    role: "member" | "owner",
  ): void {
    memberPendingRoleChange = member;
    pendingRole = role;
    revokeTokens = false;
  }

  function confirmRoleChange(): void {
    const member = memberPendingRoleChange;
    const role = pendingRole;
    if (!member || !role || roleUpdating) {
      return;
    }

    roleUpdating = true;
    router.post(
      withOrganization(`/members/${member.id}/role`),
      revokeTokens ? { role, revoke_tokens: true } : { role },
      {
        preserveScroll: true,
        onFinish: () => {
          roleUpdating = false;
          memberPendingRoleChange = null;
          pendingRole = null;
        },
      },
    );
  }

  function confirmInviteRevoke(): void {
    const invite = invitePendingRevoke;
    if (!invite || inviteRevoking) {
      return;
    }

    inviteRevoking = true;
    router.post(
      withOrganization(`/invitations/${invite.id}/revoke`),
      {},
      {
        preserveScroll: true,
        onFinish: () => {
          inviteRevoking = false;
          invitePendingRevoke = null;
        },
      },
    );
  }

  function confirmInviteDelete(): void {
    const invite = invitePendingDelete;
    if (!invite || inviteDeleting) {
      return;
    }

    inviteDeleting = true;
    router.post(
      withOrganization(`/invitations/${invite.id}/delete`),
      {},
      {
        preserveScroll: true,
        onFinish: () => {
          inviteDeleting = false;
          invitePendingDelete = null;
        },
      },
    );
  }
</script>

{#snippet tokenRevocation(member: OrganizationMemberListItem)}
  {#if member.registry_tokens?.length}
    <div class="ui-inset grid gap-3 rounded-xl border p-4">
      <p class="text-sm font-medium ui-title">
        Registry tokens issued by this user
      </p>
      <ul class="grid gap-2">
        {#each member.registry_tokens as token (token.id)}
          <li class="flex flex-wrap justify-between gap-x-3">
            <span class="wrap-anywhere text-sm ui-title">{token.name}</span>
            <span class="text-xs ui-muted">
              {token.last_used_at
                ? `Last used ${formatDate(token.last_used_at)}`
                : "Never used"}
            </span>
          </li>
        {/each}
      </ul>
      <p class="text-sm ui-muted">
        These tokens will keep working unless you revoke them.
      </p>
      <label class="flex items-center gap-3 text-sm ui-title">
        <input type="checkbox" bind:checked={revokeTokens} />
        <span>Revoke these tokens</span>
      </label>
    </div>
  {/if}
{/snippet}

<svelte:head>
  <title>Members</title>
</svelte:head>

<AppShell title="Members" {auth} width="4xl">
  <div class="grid gap-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex items-baseline gap-3">
        <h2
          bind:this={heading}
          tabindex="-1"
          class="text-3xl font-semibold outline-none"
          style="color: var(--page-ink);"
        >
          Members
        </h2>
        <span class="text-sm ui-muted">{members.length}</span>
      </div>
      {#if can_manage_members}
        <Button
          id="invite-create"
          type="button"
          variant="primary"
          onclick={openInviteForm}
        >
          Create invite
        </Button>
      {/if}
    </div>

    <Card className="w-full rounded-[1.75rem] p-6">
      {#if inviteFormOpen || createdInvitation}
        <div bind:this={invitePanel} class="mb-6 grid gap-4">
          {#if inviteFormOpen}
            <form
              class="grid gap-4 rounded-2xl border p-4 theme-border"
              onsubmit={(event) => {
                event.preventDefault();
                createInvite();
              }}
            >
              <label class="grid w-fit gap-2">
                <span class="text-sm font-medium ui-title">Role</span>
                <Select bind:value={inviteRole} id="invite-role" name="role">
                  <option value="member">Member</option>
                  <option value="owner">Owner</option>
                </Select>
                <FieldErrors {errors} field="role" />
              </label>
              {#if inviteRole === "owner"}
                <p class="text-sm ui-muted">
                  Owners can manage members and invitations.
                </p>
              {/if}
              <div class="flex flex-wrap gap-3">
                <Button
                  className="w-fit rounded-full px-5"
                  type="submit"
                  variant="primary"
                  disabled={inviteSubmitting}
                >
                  Create invitation link
                </Button>
                <Button
                  type="button"
                  variant="secondary"
                  onclick={closeInviteForm}
                >
                  Cancel
                </Button>
              </div>
            </form>
          {/if}

          {#if createdInvitation}
            {#key createdInvitation.id}
              {#if createdInvitation.accept_url}
                <IssuedToken
                  title={`Invitation link for ${createdInvitation.role === "owner" ? "an owner" : "a member"} created.`}
                  token={createdInvitation.accept_url}
                  note="You can copy it again from the list."
                  copyLabel="Copy invitation link"
                  ondone={() => dismissCreated(createdInvitation.id)}
                />
              {:else}
                <div
                  bind:this={fallbackCreated}
                  tabindex="-1"
                  role="group"
                  aria-label="Invitation created"
                  class="grid gap-3 rounded-2xl border px-4 py-4 theme-border"
                >
                  <p class="text-sm ui-title">
                    Invitation for {createdInvitation.role === "owner"
                      ? "an owner"
                      : "a member"} created. The link cannot be shown. Revoke this
                    invitation and create a new one.
                  </p>
                  <Button
                    className="w-fit"
                    type="button"
                    variant="secondary"
                    onclick={() => dismissCreated(createdInvitation.id)}
                  >
                    Done
                  </Button>
                </div>
              {/if}
            {/key}
          {/if}
        </div>
      {/if}

      {#if members.length === 0}
        <p class="text-sm ui-muted">No organization members found.</p>
      {:else}
        <ul bind:this={membersList} class="grid gap-3">
          {#each members as member (member.id)}
            <li>
              <InsetCard className="p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                  <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                      <p class="ui-title wrap-anywhere font-semibold">
                        {member.display_name}
                      </p>
                      <span
                        class={`rounded-full px-3 py-1 text-xs font-medium ${
                          member.role === "owner"
                            ? "ui-badge-gold"
                            : "ui-badge-muted"
                        }`}
                      >
                        {member.role === "owner" ? "Owner" : "Member"}
                      </span>
                      {#if member.is_current_user}
                        <span
                          class="ui-badge-accent rounded-full px-3 py-1 text-xs font-medium"
                        >
                          You
                        </span>
                      {/if}
                    </div>
                    <p class="ui-muted mt-1 wrap-anywhere text-sm">
                      {member.email}
                    </p>
                    <p class="ui-muted mt-1 text-xs">
                      Joined {formatDate(member.created_at)}
                    </p>
                  </div>

                  <div class="flex flex-wrap gap-2">
                    {#if member.can_promote}
                      <Button
                        className="rounded-full px-3 py-1.5 text-xs"
                        type="button"
                        variant="chip"
                        onclick={() => openRoleChange(member, "owner")}
                      >
                        Make owner
                      </Button>
                    {/if}
                    {#if member.can_demote}
                      <Button
                        className="rounded-full px-3 py-1.5 text-xs"
                        type="button"
                        variant="chip"
                        onclick={() => openRoleChange(member, "member")}
                      >
                        Make member
                      </Button>
                    {/if}
                    {#if member.can_remove}
                      <Button
                        className="rounded-full px-3 py-1.5 text-xs"
                        type="button"
                        variant="chipDanger"
                        onclick={() => {
                          memberPendingRemove = member;
                          revokeTokens = false;
                        }}
                      >
                        Remove member
                      </Button>
                    {/if}
                  </div>
                </div>
              </InsetCard>
            </li>
          {/each}
        </ul>
      {/if}

      {#if can_manage_members}
        <section class="mt-10">
          <h3 class="ui-title text-lg font-semibold">Invitations</h3>

          <div class="mt-4 grid gap-3">
            {#if invitations.length === 0}
              <p class="text-sm ui-muted">No invitations yet</p>
            {:else}
              {#each invitations as invite (invite.id)}
                <InsetCard className="p-4">
                  <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                      <div class="flex flex-wrap items-center gap-2">
                        <span
                          class="ui-code rounded-full px-3 py-1 text-xs font-medium"
                        >
                          {invite.role === "owner" ? "Owner" : "Member"}
                        </span>
                        <span
                          class={`rounded-full px-3 py-1 text-xs font-medium ${
                            invite.status === "pending"
                              ? "ui-badge-accent"
                              : invite.status === "accepted"
                                ? "ui-badge-gold"
                                : "ui-badge-muted"
                          }`}
                        >
                          {statusLabels[invite.status]}
                        </span>
                      </div>
                      <p class="ui-muted mt-2 text-xs">
                        Created {formatDate(invite.created_at)} · Expires {formatDate(
                          invite.expires_at,
                        )}
                      </p>
                      <p class="ui-muted mt-1 wrap-anywhere text-xs">
                        invited by {invite.invited_by}
                      </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                      {#if invite.status === "pending"}
                        {#if invite.accept_url}
                          <CopyButton
                            value={invite.accept_url}
                            label="Copy invitation link"
                          />
                        {/if}
                        <Button
                          className="rounded-full px-3 py-1.5 text-xs"
                          type="button"
                          variant="chip"
                          onclick={() => (invitePendingRevoke = invite)}
                        >
                          Revoke
                        </Button>
                      {:else}
                        <Button
                          className="rounded-full px-3 py-1.5 text-xs"
                          type="button"
                          variant="chip"
                          onclick={() => (invitePendingDelete = invite)}
                        >
                          Delete
                        </Button>
                      {/if}
                    </div>
                  </div>
                </InsetCard>
              {/each}
            {/if}
          </div>
        </section>
      {/if}
    </Card>
  </div>

  <ConfirmationModal
    open={memberPendingRemove !== null}
    eyebrow="Organization member"
    title="Remove member?"
    description="This removes the user from the organization and revokes their organization access. Registry tokens are shared by the organization: revoke registry tokens the user may have copied and create new ones."
    confirmLabel="Remove member"
    confirming={memberRemoving}
    onCancel={() => (memberPendingRemove = null)}
    onConfirm={confirmMemberRemove}
  >
    {#if memberPendingRemove}
      <div class="ui-inset grid gap-2 rounded-xl border p-4">
        <p class="font-medium ui-title">
          {memberPendingRemove.display_name}
        </p>
        <p class="break-all text-xs ui-muted">{memberPendingRemove.email}</p>
        <span
          class="ui-badge-muted w-fit rounded-full px-2.5 py-1 text-[11px] font-medium"
        >
          {memberPendingRemove.role}
        </span>
      </div>
      {@render tokenRevocation(memberPendingRemove)}
    {/if}
  </ConfirmationModal>

  <ConfirmationModal
    open={memberPendingRoleChange !== null}
    eyebrow="Organization member"
    title={pendingRole === "owner" ? "Make owner?" : "Make member?"}
    description={pendingRole === "owner"
      ? "This grants owner permissions for the organization."
      : "This removes owner permissions for the organization."}
    confirmLabel={pendingRole === "owner" ? "Make owner" : "Make member"}
    cancelLabel="Keep role"
    variant="primary"
    confirming={roleUpdating}
    onCancel={() => {
      memberPendingRoleChange = null;
      pendingRole = null;
    }}
    onConfirm={confirmRoleChange}
  >
    {#if memberPendingRoleChange}
      <div class="ui-inset grid gap-2 rounded-xl border p-4">
        <p class="font-medium ui-title">
          {memberPendingRoleChange.display_name}
        </p>
        <p class="break-all text-xs ui-muted">
          {memberPendingRoleChange.email}
        </p>
        <div class="flex flex-wrap gap-2">
          <span
            class="ui-badge-muted w-fit rounded-full px-2.5 py-1 text-[11px] font-medium"
          >
            Current: {memberPendingRoleChange.role}
          </span>
          {#if pendingRole}
            <span
              class="ui-badge-accent w-fit rounded-full px-2.5 py-1 text-[11px] font-medium"
            >
              New: {pendingRole}
            </span>
          {/if}
        </div>
      </div>
      {#if pendingRole === "member"}
        {@render tokenRevocation(memberPendingRoleChange)}
      {/if}
    {/if}
  </ConfirmationModal>

  <ConfirmationModal
    open={invitePendingRevoke !== null}
    eyebrow="Organization invite"
    title="Revoke invite?"
    description="This immediately invalidates the invitation link. The recipient will no longer be able to join the organization."
    confirmLabel="Revoke invite"
    cancelLabel="Keep invite"
    confirming={inviteRevoking}
    onCancel={() => (invitePendingRevoke = null)}
    onConfirm={confirmInviteRevoke}
  >
    {#if invitePendingRevoke}
      <div class="ui-inset grid gap-2 rounded-xl border p-4">
        <div class="flex flex-wrap items-center gap-2">
          <span
            class="ui-badge-accent w-fit rounded-full px-2.5 py-1 text-[11px] font-medium"
          >
            {invitePendingRevoke.role}
          </span>
          <span
            class="ui-badge-muted w-fit rounded-full px-2.5 py-1 text-[11px] font-medium"
          >
            invited by {invitePendingRevoke.invited_by}
          </span>
        </div>
        <p class="text-xs ui-muted">
          expires {formatDate(invitePendingRevoke.expires_at)}
        </p>
      </div>
    {/if}
  </ConfirmationModal>

  <ConfirmationModal
    open={invitePendingDelete !== null}
    eyebrow="Organization invite"
    title="Delete invite?"
    description="This permanently removes the invitation record from the organization."
    confirmLabel="Delete invite"
    cancelLabel="Keep record"
    confirming={inviteDeleting}
    onCancel={() => (invitePendingDelete = null)}
    onConfirm={confirmInviteDelete}
  >
    {#if invitePendingDelete}
      <div class="ui-inset grid gap-2 rounded-xl border p-4">
        <div class="flex flex-wrap items-center gap-2">
          <span
            class="ui-badge-muted w-fit rounded-full px-2.5 py-1 text-[11px] font-medium"
          >
            {invitePendingDelete.role}
          </span>
          <span
            class="ui-badge-muted w-fit rounded-full px-2.5 py-1 text-[11px] font-medium"
          >
            invited by {invitePendingDelete.invited_by}
          </span>
        </div>
        <p class="text-xs ui-muted">
          expires {formatDate(invitePendingDelete.expires_at)}
        </p>
      </div>
    {/if}
  </ConfirmationModal>
</AppShell>
