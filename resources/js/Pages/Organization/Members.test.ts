import { fireEvent, render, screen, within } from "@testing-library/svelte";
import { tick } from "svelte";
import { afterEach, describe, expect, it, vi } from "vitest";
import { page, router } from "@/test/inertia";
import Members from "./Members.svelte";
import type {
  OrganizationInvitationListItem,
  OrganizationMemberListItem,
} from "@/types/pages";

vi.mock("@/Layouts/AppShell.svelte", async () => ({
  default: (await import("@/test/TestShell.svelte")).default,
}));

const organization = {
  id: "org-1",
  name: "Acme",
  slug: "acme",
  anonymous_access: false,
};

const invitations: OrganizationInvitationListItem[] = [
  {
    accept_url: "https://registry.test/invitations/inv-1",
    created_at: "2026-08-01T00:00:00+00:00",
    expires_at: "2026-09-01T00:00:00+00:00",
    id: "inv-1",
    invited_by: "admin@example.test",
    role: "member",
    status: "pending",
  },
  {
    accept_url: "https://registry.test/invitations/inv-2",
    created_at: "2026-08-01T00:00:00+00:00",
    expires_at: "2026-09-01T00:00:00+00:00",
    id: "inv-2",
    invited_by: "admin@example.test",
    role: "member",
    status: "accepted",
  },
];

const member = (
  id: string,
  extra: Partial<OrganizationMemberListItem> = {},
): OrganizationMemberListItem => ({
  can_demote: false,
  can_promote: false,
  can_remove: true,
  can_update_role: false,
  created_at: "2026-07-01T00:00:00+00:00",
  display_name: `User ${id}`,
  email: `${id}@example.test`,
  id,
  is_current_user: false,
  role: "member",
  ...extra,
});

afterEach(() => {
  Object.assign(page, { flash: undefined });
  Object.assign(page.props, { errors: undefined });
  vi.clearAllMocks();
});

describe("Organization members page", () => {
  it("asks for confirmation before revoking a pending invite", async () => {
    render(Members, {
      props: {
        organization,
        members: [],
        can_manage_members: true,
        invitations,
      },
    });

    await fireEvent.click(screen.getByRole("button", { name: "Revoke" }));
    expect(screen.getByText("Revoke invite?")).toBeInTheDocument();

    await fireEvent.click(
      screen.getByRole("button", { name: "Revoke invite" }),
    );
    expect(router.post).toHaveBeenCalledWith(
      "/organization/acme/invitations/inv-1/revoke",
      {},
      expect.objectContaining({ preserveScroll: true }),
    );
  });

  it("asks for confirmation before deleting a non-pending invite", async () => {
    render(Members, {
      props: {
        organization,
        members: [],
        can_manage_members: true,
        invitations,
      },
    });

    await fireEvent.click(screen.getByRole("button", { name: "Delete" }));
    expect(screen.getByText("Delete invite?")).toBeInTheDocument();

    await fireEvent.click(
      screen.getByRole("button", { name: "Delete invite" }),
    );
    expect(router.post).toHaveBeenCalledWith(
      "/organization/acme/invitations/inv-2/delete",
      {},
      expect.objectContaining({ preserveScroll: true }),
    );
  });

  it("hides invites from members", () => {
    render(Members, {
      props: {
        organization,
        members: [],
        can_manage_members: false,
        invitations: [],
      },
    });

    expect(screen.queryByRole("button", { name: "Create invite" })).toBeNull();
  });

  it("warns about shared registry tokens before removing a member", async () => {
    render(Members, {
      props: {
        organization,
        members: [
          {
            can_demote: false,
            can_promote: false,
            can_remove: true,
            can_update_role: false,
            display_name: "Bob",
            email: "bob@example.test",
            id: "m-1",
            is_current_user: false,
            role: "member",
          },
        ],
        can_manage_members: true,
        invitations: [],
      },
    });

    await fireEvent.click(
      screen.getByRole("button", { name: "Remove member" }),
    );
    expect(
      screen.getByText(/revoke registry tokens the user may have copied/i),
    ).toBeInTheDocument();
  });

  it("lists an invitation without a link when it has no accept_url", () => {
    render(Members, {
      props: {
        organization,
        members: [],
        can_manage_members: true,
        invitations: [
          {
            created_at: "2026-08-01T00:00:00+00:00",
            expires_at: "2026-09-01T00:00:00+00:00",
            id: "inv-3",
            invited_by: "admin@example.test",
            role: "member",
            status: "pending",
          },
        ],
      },
    });

    expect(screen.getByRole("button", { name: "Revoke" })).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Copy invitation link" }),
    ).toBeNull();
  });

  it("renders one column without the old cards and with a count", () => {
    render(Members, {
      props: {
        organization,
        members: [member("a"), member("b")],
        can_manage_members: true,
      },
    });

    expect(screen.getByRole("heading", { name: "Members" })).toHaveAttribute(
      "tabindex",
      "-1",
    );
    expect(screen.getByText("2")).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "Invitations" })).toBeVisible();
    expect(screen.queryByText("Membership rules")).toBeNull();
    expect(screen.queryByText("Next step")).toBeNull();
    expect(screen.queryByText(/Invite flow comes next/)).toBeNull();
    expect(screen.queryByText("No organization members found.")).toBeNull();
  });

  it("shows a plain member only the list", () => {
    render(Members, {
      props: {
        organization,
        members: [member("a", { can_remove: false })],
        can_manage_members: false,
      },
    });

    expect(screen.queryByRole("button", { name: "Create invite" })).toBeNull();
    expect(screen.queryByRole("heading", { name: "Invitations" })).toBeNull();
    expect(screen.queryByRole("button", { name: /Make|Remove/ })).toBeNull();
  });

  it("shows role, You and the join date in a member row", () => {
    render(Members, {
      props: {
        organization,
        members: [
          member("me", {
            is_current_user: true,
            can_remove: false,
            role: "owner",
          }),
        ],
        can_manage_members: true,
      },
    });

    expect(screen.getByText("Owner")).toBeInTheDocument();
    expect(screen.getByText("You")).toBeInTheDocument();
    expect(screen.getByText(/^Joined 2026-0[67]-/)).toBeInTheDocument();
    expect(screen.getByText("me@example.test")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Remove/ })).toBeNull();
    expect(screen.queryByText(/last owner|own membership/)).toBeNull();
  });

  it("confirms member removal once and focuses the neighbour row after success", async () => {
    const members = [member("a"), member("b"), member("c")];
    const view = render(Members, {
      props: { organization, members, can_manage_members: true },
    });

    await fireEvent.click(
      screen.getAllByRole("button", { name: "Remove member" })[1],
    );
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText("User b")).toBeInTheDocument();
    expect(within(dialog).getByText("b@example.test")).toBeInTheDocument();
    expect(
      within(dialog).getByRole("button", { name: "Cancel" }),
    ).toHaveFocus();

    const confirm = within(dialog).getByRole("button", {
      name: "Remove member",
    });
    await fireEvent.click(confirm);
    await fireEvent.click(confirm);
    expect(router.post).toHaveBeenCalledTimes(1);
    const options = vi.mocked(router.post).mock.calls[0][2] as {
      onFinish: () => void;
      onSuccess: () => void;
    };

    await view.rerender({ members: [members[0], members[2]] });
    options.onSuccess();
    options.onFinish();
    await tick();
    await tick();
    expect(
      within(screen.getAllByRole("listitem")[1]).getByRole("button", {
        name: "Remove member",
      }),
    ).toHaveFocus();
  });

  it("focuses the heading when the last row is removed and returns focus on cancel", async () => {
    const view = render(Members, {
      props: {
        organization,
        members: [member("a")],
        can_manage_members: true,
      },
    });

    const trigger = screen.getByRole("button", { name: "Remove member" });
    trigger.focus();
    await fireEvent.click(trigger);
    await fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    await tick();
    expect(trigger).toHaveFocus();

    await fireEvent.click(trigger);
    await fireEvent.click(
      within(screen.getByRole("dialog")).getByRole("button", {
        name: "Remove member",
      }),
    );
    const options = vi.mocked(router.post).mock.calls[0][2] as {
      onFinish: () => void;
      onSuccess: () => void;
    };
    await view.rerender({ members: [] });
    options.onSuccess();
    options.onFinish();
    await tick();
    await tick();
    expect(screen.getByRole("heading", { name: "Members" })).toHaveFocus();
  });

  it("keeps changing roles behind a confirmation", async () => {
    render(Members, {
      props: {
        organization,
        members: [member("a", { can_promote: true, can_update_role: true })],
        can_manage_members: true,
      },
    });

    await fireEvent.click(screen.getByRole("button", { name: "Make owner" }));
    await fireEvent.click(
      within(screen.getByRole("dialog")).getByRole("button", {
        name: "Make owner",
      }),
    );
    expect(router.post).toHaveBeenCalledWith(
      "/organization/acme/members/a/role",
      { role: "owner" },
      expect.objectContaining({ preserveScroll: true }),
    );
  });

  it("opens the invitation form above the member list", async () => {
    render(Members, {
      props: {
        organization,
        members: [
          {
            can_demote: false,
            can_promote: false,
            can_remove: false,
            can_update_role: false,
            display_name: "Bob",
            email: "bob@example.test",
            id: "m-1",
            is_current_user: false,
            role: "member",
          },
        ],
        can_manage_members: true,
        invitations: [],
      },
    });

    await fireEvent.click(
      screen.getByRole("button", { name: "Create invite" }),
    );
    await tick();
    const role = screen.getByRole("combobox", { name: "Role" });
    expect(
      role.compareDocumentPosition(screen.getByText("Bob")) &
        Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
  });

  it("opens the invitation form with focus on Role and an owner hint", async () => {
    render(Members, {
      props: { organization, members: [], can_manage_members: true },
    });

    await fireEvent.click(
      screen.getByRole("button", { name: "Create invite" }),
    );
    await tick();
    const role = screen.getByRole("combobox", { name: "Role" });
    expect(role).toHaveFocus();
    expect(role).toHaveValue("member");
    expect(
      screen.queryByText("Owners can manage members and invitations."),
    ).toBeNull();

    await fireEvent.change(role, { target: { value: "owner" } });
    expect(
      screen.getByText("Owners can manage members and invitations."),
    ).toBeInTheDocument();

    await fireEvent.click(
      screen.getByRole("button", { name: "Create invitation link" }),
    );
    expect(router.post).toHaveBeenCalledWith(
      "/organization/acme/invitations",
      { role: "owner" },
      expect.objectContaining({ preserveState: "errors" }),
    );

    await fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    await tick();
    expect(screen.getByRole("button", { name: "Create invite" })).toHaveFocus();
  });

  it("shows a role error at the field", async () => {
    Object.assign(page.props, { errors: { role: ["Choose a valid role."] } });
    render(Members, {
      props: { organization, members: [], can_manage_members: true },
    });

    await fireEvent.click(
      screen.getByRole("button", { name: "Create invite" }),
    );
    expect(screen.getByText("Choose a valid role.")).toBeInTheDocument();
  });

  it("shows the created invitation link and Done returns focus", async () => {
    Object.assign(page, { flash: { created_invitation: { id: "inv-1" } } });
    render(Members, {
      props: {
        organization,
        members: [],
        can_manage_members: true,
        invitations,
      },
    });

    expect(
      screen.getByRole("group", {
        name: /Invitation link for a member created/,
      }),
    ).toHaveFocus();
    expect(
      screen.getAllByText("https://registry.test/invitations/inv-1").length,
    ).toBeGreaterThan(0);
    expect(
      screen.getAllByRole("button", { name: "Copy invitation link" }).length,
    ).toBeGreaterThan(1);

    await fireEvent.click(screen.getByRole("button", { name: "Done" }));
    await tick();
    expect(screen.queryByRole("group")).toBeNull();
    expect(screen.getByRole("button", { name: "Create invite" })).toHaveFocus();
  });

  it("explains when the created invitation has no link", async () => {
    Object.assign(page, { flash: { created_invitation: { id: "inv-3" } } });
    render(Members, {
      props: {
        organization,
        members: [],
        can_manage_members: true,
        invitations: [
          {
            created_at: "2026-08-01T00:00:00+00:00",
            expires_at: "2026-09-01T00:00:00+00:00",
            id: "inv-3",
            invited_by: "admin@example.test",
            role: "owner",
            status: "pending",
          },
        ],
      },
    });

    expect(
      screen.getByText(/an owner created\. The link cannot be shown\./),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("group", { name: "Invitation created" }),
    ).toHaveFocus();
    await fireEvent.click(screen.getByRole("button", { name: "Done" }));
    await tick();
    expect(screen.getByRole("button", { name: "Create invite" })).toHaveFocus();
  });

  it("shows invitation statuses with created and expiry dates", () => {
    const base = invitations[0];
    render(Members, {
      props: {
        organization,
        members: [],
        can_manage_members: true,
        invitations: (
          ["pending", "accepted", "expired", "revoked"] as const
        ).map((status) => ({ ...base, id: status, status })),
      },
    });

    for (const label of ["Pending", "Accepted", "Expired", "Revoked"]) {
      expect(screen.getByText(label)).toBeInTheDocument();
    }
    expect(
      screen.getAllByText(/Created 2026-0[78]-.* · Expires 2026-0[89]-/),
    ).toHaveLength(4);
    expect(screen.getAllByText("invited by admin@example.test")).toHaveLength(
      4,
    );
    expect(screen.getAllByRole("button", { name: "Revoke" })).toHaveLength(1);
    expect(screen.getAllByRole("button", { name: "Delete" })).toHaveLength(3);
    expect(
      screen.getAllByRole("button", { name: "Copy invitation link" }),
    ).toHaveLength(1);
  });

  it("shows the empty invitation state", () => {
    render(Members, {
      props: { organization, members: [], can_manage_members: true },
    });

    expect(screen.getByText("No invitations yet")).toBeInTheDocument();
  });

  const tokens = [
    { id: "t-1", name: "Deploy", last_used_at: "" },
    { id: "t-2", name: "CI", last_used_at: "2026-07-05T00:00:00+00:00" },
  ];

  it.each([
    {
      trigger: "Remove member",
      confirm: "Remove member",
      cancel: "Cancel",
      url: "/organization/acme/members/a/remove",
      body: {},
    },
    {
      trigger: "Make member",
      confirm: "Make member",
      cancel: "Keep role",
      url: "/organization/acme/members/a/role",
      body: { role: "member" },
    },
  ])(
    "offers to revoke the member's tokens: $trigger",
    async ({ trigger, confirm, cancel, url, body }) => {
      render(Members, {
        props: {
          organization,
          members: [
            member("a", {
              role: "owner",
              can_demote: true,
              can_update_role: true,
              registry_tokens: tokens,
            }),
          ],
          can_manage_members: true,
        },
      });
      const open = () =>
        fireEvent.click(screen.getByRole("button", { name: trigger }));
      const box = () =>
        screen.getByRole("checkbox", { name: "Revoke these tokens" });

      await open();
      const dialog = within(screen.getByRole("dialog"));
      expect(dialog.getByText("Deploy")).toBeInTheDocument();
      expect(dialog.getByText("Never used")).toBeInTheDocument();
      expect(dialog.getByText(/^Last used 2026-07-0/)).toBeInTheDocument();
      expect(dialog.getByText(/will keep working/)).toBeInTheDocument();
      expect(box()).not.toBeChecked();
      await fireEvent.click(box());
      await fireEvent.click(dialog.getByRole("button", { name: cancel }));

      await open();
      expect(box()).not.toBeChecked();
      await fireEvent.click(box());
      await fireEvent.click(
        within(screen.getByRole("dialog")).getByRole("button", {
          name: confirm,
        }),
      );
      expect(router.post).toHaveBeenCalledWith(
        url,
        { ...body, revoke_tokens: true },
        expect.objectContaining({ preserveScroll: true }),
      );
    },
  );

  it("has no token block without tokens or on promotion", async () => {
    render(Members, {
      props: {
        organization,
        members: [
          member("a", {
            can_promote: true,
            can_update_role: true,
            registry_tokens: tokens,
          }),
          member("b", { registry_tokens: [] }),
        ],
        can_manage_members: true,
      },
    });

    await fireEvent.click(screen.getByRole("button", { name: "Make owner" }));
    expect(screen.queryByRole("checkbox")).toBeNull();
    await fireEvent.click(screen.getByRole("button", { name: "Keep role" }));

    await fireEvent.click(
      screen.getAllByRole("button", { name: "Remove member" })[1],
    );
    expect(screen.queryByRole("checkbox")).toBeNull();
    expect(screen.queryByText(/will keep working/)).toBeNull();
  });
});
