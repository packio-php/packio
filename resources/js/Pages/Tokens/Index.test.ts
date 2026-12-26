import { fireEvent, render, screen } from "@testing-library/svelte";
import { tick } from "svelte";
import { afterEach, describe, expect, it, vi } from "vitest";
import { page, router } from "@/test/inertia";
import TokensIndex from "./Index.svelte";
import type { RegistryTokenPayload } from "@/types/pages";

vi.mock("@/Layouts/AppShell.svelte", async () => ({
  default: (await import("@/test/TestShell.svelte")).default,
}));

const organization = {
  id: "org-1",
  name: "Acme",
  slug: "acme",
  route_key: "acme",
  anonymous_access: false,
};

const token: RegistryTokenPayload = {
  id: "token-1",
  name: "CI token",
  masked_token: "rt_****1234",
  permissions: ["packages.read.private", "packages.write"],
  created_at: "2024-01-02T03:04:05",
  last_used_at: null,
  plain_token: "rt_plain",
  can_revoke: true,
};

afterEach(() => {
  Object.assign(page, { flash: undefined });
});

describe("Tokens index page", () => {
  it("shows the empty state, header, create button and setup link", () => {
    render(TokensIndex, {
      props: { organization, can_manage_tokens: true },
    });

    expect(screen.getByText("No registry tokens yet")).toBeInTheDocument();
    expect(
      screen.getByRole("heading", { name: "Registry tokens" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Create registry token" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "Composer setup" }),
    ).toHaveAttribute("href", "/organization/acme/registry/setup");
  });

  it("lists tokens with a masked id and no permission chips", () => {
    render(TokensIndex, {
      props: { organization, can_manage_tokens: true, tokens: [token] },
    });

    expect(screen.getByText("rt_****1234")).toBeInTheDocument();
    expect(screen.getByText(/Never used/)).toBeInTheDocument();
    expect(screen.queryByText("Private packages")).not.toBeInTheDocument();
  });

  it("names the issuer when there is one", () => {
    render(TokensIndex, {
      props: {
        organization,
        can_manage_tokens: true,
        tokens: [
          { ...token, issued_by: "Ada Lovelace" },
          { ...token, id: "token-2", issued_by: "" },
        ],
      },
    });

    expect(screen.getAllByText(/Issued by/)).toHaveLength(1);
    expect(screen.getByText("Issued by Ada Lovelace")).toBeInTheDocument();
  });

  it("shows Copy only with plain_token and Revoke only with can_revoke", () => {
    render(TokensIndex, {
      props: {
        organization,
        can_manage_tokens: true,
        tokens: [
          token,
          {
            ...token,
            id: "token-2",
            name: "Other",
            plain_token: null,
            can_revoke: false,
          },
        ],
      },
    });

    expect(screen.getAllByRole("button", { name: "Copy token" })).toHaveLength(
      1,
    );
    expect(screen.getAllByRole("button", { name: "Revoke" })).toHaveLength(1);
  });

  it("hides create and revoke controls without manage rights", () => {
    render(TokensIndex, {
      props: {
        organization,
        tokens: [{ ...token, plain_token: null, can_revoke: false }],
      },
    });

    expect(
      screen.queryByRole("button", { name: "Create registry token" }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Revoke" }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Copy token" }),
    ).not.toBeInTheDocument();
  });

  it("focuses the name on open, posts it, and Cancel returns focus", async () => {
    render(TokensIndex, {
      props: { organization, can_manage_tokens: true },
    });

    await fireEvent.click(
      screen.getByRole("button", { name: "Create registry token" }),
    );
    await tick();
    const input = screen.getByLabelText("Token name");
    expect(input).toHaveFocus();

    await fireEvent.input(input, { target: { value: "Deploy token" } });
    await fireEvent.click(screen.getByRole("button", { name: "Create token" }));
    expect(router.post).toHaveBeenCalledWith(
      "/organization/acme/tokens",
      { name: "Deploy token" },
      expect.objectContaining({ preserveState: "errors" }),
    );

    await fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    await tick();
    expect(
      screen.getByRole("button", { name: "Create registry token" }),
    ).toHaveFocus();
  });

  it("shows the issued token with a note and Done returns focus", async () => {
    Object.assign(page, {
      flash: {
        issued_registry_token: {
          id: "token-9",
          name: "New",
          token: "rt_secret_value",
        },
      },
    });
    render(TokensIndex, {
      props: { organization, can_manage_tokens: true },
    });

    expect(screen.getByText("rt_secret_value")).toBeInTheDocument();
    expect(
      screen.getByRole("group", {
        name: /Token "New" created. You can copy it again from the list./,
      }),
    ).toHaveFocus();

    await fireEvent.click(screen.getByRole("button", { name: "Done" }));
    await tick();
    expect(screen.queryByText("rt_secret_value")).not.toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Create registry token" }),
    ).toHaveFocus();
  });

  it("confirms revoke naming the token", async () => {
    render(TokensIndex, {
      props: { organization, can_manage_tokens: true, tokens: [token] },
    });

    await fireEvent.click(screen.getByRole("button", { name: "Revoke" }));
    expect(
      screen.getByRole("dialog", { name: "Revoke token?" }),
    ).toHaveTextContent("CI token");
    await fireEvent.click(screen.getByRole("button", { name: "Revoke token" }));

    expect(router.post).toHaveBeenCalledWith(
      "/organization/acme/tokens/token-1/revoke",
      {},
      expect.objectContaining({ preserveScroll: true }),
    );

    const options = router.post.mock.calls[0][2] as { onFinish?: () => void };
    options.onFinish?.();
    await tick();

    expect(
      screen.queryByRole("dialog", { name: "Revoke token?" }),
    ).not.toBeInTheDocument();
  });
});
