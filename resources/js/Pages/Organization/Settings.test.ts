import {
  fireEvent,
  render,
  screen,
  waitFor,
  within,
} from "@testing-library/svelte";
import { describe, expect, it, vi } from "vitest";
import { apiClient } from "@/lib/api";
import { router } from "@/test/inertia";
import Settings from "./Settings.svelte";
import type {
  SourceProviderInstanceDependenciesPayload,
  SourceProviderInstancePayload,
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

const settings = {
  name: "Acme",
  route_key: "acme",
  anonymous_access: false,
  created_at: "2024-01-01T00:00:00",
};

const gitlabInstance: SourceProviderInstancePayload = {
  id: "instance-1",
  provider_type: "gitlab_self_hosted",
  label: "Company GitLab",
  base_url: "https://gitlab.example.com",
  client_id: "client-id",
  has_client_secret: true,
  auth_mode: "oauth2_and_token",
  status: "active",
};

const noDependencies: SourceProviderInstanceDependenciesPayload = {
  instance: {
    id: gitlabInstance.id,
    label: gitlabInstance.label,
    base_url: gitlabInstance.base_url,
    provider_type: gitlabInstance.provider_type,
  },
  source_count: 0,
  authorization_count: 0,
  active_authorization_count: 0,
  inactive_authorization_count: 0,
  sources: [],
  authorizations: [],
};

describe("Organization settings page", () => {
  it("posts organization settings form", async () => {
    render(Settings, {
      props: { organization, settings, can_manage: true },
    });

    await fireEvent.input(screen.getByLabelText("Organization name"), {
      target: { value: "Acme Registry" },
    });
    await fireEvent.click(screen.getByRole("switch"));
    await fireEvent.submit(
      screen.getByRole("button", { name: "Save settings" }),
    );

    expect(router.post).toHaveBeenCalledWith(
      expect.stringContaining("/organization/acme/settings"),
      {
        name: "Acme Registry",
        anonymous_access: "1",
      },
      expect.objectContaining({
        preserveScroll: true,
        preserveState: "errors",
      }),
    );
  });

  it("enables Save settings only when values differ from the saved ones", async () => {
    render(Settings, {
      props: { organization, settings, can_manage: true },
    });
    const save = screen.getByRole("button", { name: "Save settings" });
    const name = screen.getByLabelText("Organization name");

    expect(save).toBeDisabled();
    await fireEvent.input(name, { target: { value: "Acme 2" } });
    expect(save).toBeEnabled();
    await fireEvent.input(name, { target: { value: "Acme" } });
    expect(save).toBeDisabled();
    await fireEvent.click(screen.getByRole("switch"));
    expect(save).toBeEnabled();
    await fireEvent.click(screen.getByRole("switch"));
    expect(save).toBeDisabled();
  });

  it("blocks Save settings during the request and keeps values on error", async () => {
    render(Settings, {
      props: {
        organization,
        settings,
        can_manage: true,
        errors: { name: ["Name is taken."] },
      },
    });
    await fireEvent.input(screen.getByLabelText("Organization name"), {
      target: { value: "Taken" },
    });
    await fireEvent.submit(
      screen.getByRole("button", { name: "Save settings" }),
    );

    const options = vi.mocked(router.post).mock.calls.at(-1)?.[2] as {
      onStart: () => void;
      onFinish: () => void;
    };
    options.onStart();
    expect(
      await screen.findByRole("button", { name: "Save settings" }),
    ).toBeDisabled();
    options.onFinish();
    await waitFor(() =>
      expect(
        screen.getByRole("button", { name: "Save settings" }),
      ).toBeEnabled(),
    );
    expect(screen.getByLabelText("Organization name")).toHaveValue("Taken");
    expect(screen.getByText("Name is taken.")).toBeInTheDocument();
  });

  it("lays out one column without instances and has no Status card", () => {
    render(Settings, {
      props: { organization, settings, can_manage: true, members_count: 3 },
    });

    expect(
      screen.getByRole("heading", { level: 2, name: "Organization settings" }),
    ).toBeInTheDocument();
    expect(screen.queryByText("Status")).not.toBeInTheDocument();
    expect(screen.queryByText(/Updated/)).not.toBeInTheDocument();
    expect(screen.getByText(/Created/)).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Members (3)" })).toHaveAttribute(
      "href",
      "/organization/acme/members",
    );
    expect(screen.getByText("Used in registry URLs")).toBeInTheDocument();
  });

  it("uses two columns when instances are shown", () => {
    vi.spyOn(apiClient, "get").mockResolvedValue({
      ok: true,
      status: 200,
      data: { instances: [] },
    });
    const { container } = render(Settings, {
      props: {
        organization,
        settings,
        can_manage: true,
        source_provider_instances_enabled: true,
      },
    });

    expect(container.querySelector("section")).toHaveClass("lg:grid-cols-2");
  });

  it("hides a stale confirmation error when the dialog is reopened", async () => {
    render(Settings, {
      props: {
        organization,
        settings,
        can_manage: true,
        errors: { confirmation_name: ["The name does not match."] },
      },
    });
    const opener = screen.getByRole("button", { name: "Delete organization" });
    await fireEvent.click(opener);
    expect(
      screen.queryByText("The name does not match."),
    ).not.toBeInTheDocument();
    await fireEvent.input(screen.getByLabelText("Confirmation name"), {
      target: { value: "Acme" },
    });
    await fireEvent.click(
      within(screen.getByRole("dialog")).getByRole("button", {
        name: "Delete organization",
      }),
    );
    expect(screen.getByText("The name does not match.")).toBeInTheDocument();
    await fireEvent.click(
      screen.getByRole("button", { name: "Keep organization" }),
    );
    await fireEvent.click(opener);
    expect(
      screen.queryByText("The name does not match."),
    ).not.toBeInTheDocument();
  });

  it("shows a read-only view to members without instances or danger zone", () => {
    const get = vi.spyOn(apiClient, "get");
    render(Settings, {
      props: {
        organization,
        settings,
        can_manage: false,
        source_provider_instances_enabled: true,
      },
    });

    expect(screen.getByText("Disabled")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Save settings/ })).toBeNull();
    expect(screen.queryByText("Danger zone")).not.toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Delete organization" }),
    ).toBeNull();
    expect(get).not.toHaveBeenCalled();
  });

  it("confirms organization deletion only with the exact name", async () => {
    render(Settings, {
      props: { organization, settings, can_manage: true },
    });
    const opener = screen.getByRole("button", { name: "Delete organization" });
    opener.focus();
    await fireEvent.click(opener);

    const dialog = await screen.findByRole("dialog");
    const input = within(dialog).getByLabelText("Confirmation name");
    const confirm = within(dialog).getByRole("button", {
      name: "Delete organization",
    });
    await waitFor(() => expect(input).toHaveFocus());
    expect(confirm).toBeDisabled();

    await fireEvent.input(input, { target: { value: "acme" } });
    expect(confirm).toBeDisabled();
    await fireEvent.input(input, { target: { value: "Acme" } });
    expect(confirm).toBeEnabled();
    await fireEvent.click(confirm);

    expect(router.post).toHaveBeenCalledWith(
      "/organization/acme/settings/delete",
      { confirmation_name: "Acme" },
      expect.objectContaining({ preserveState: "errors" }),
    );
  });

  it("keeps the deletion dialog open on a confirmation error and refocuses on cancel", async () => {
    render(Settings, {
      props: {
        organization,
        settings,
        can_manage: true,
        errors: { confirmation_name: ["The name does not match."] },
      },
    });
    const opener = screen.getByRole("button", { name: "Delete organization" });
    opener.focus();
    await fireEvent.click(opener);

    const dialog = await screen.findByRole("dialog");
    await fireEvent.input(within(dialog).getByLabelText("Confirmation name"), {
      target: { value: "Acme" },
    });
    await fireEvent.click(
      within(dialog).getByRole("button", { name: "Delete organization" }),
    );
    expect(
      within(dialog).getByText("The name does not match."),
    ).toBeInTheDocument();
    const options = vi.mocked(router.post).mock.calls.at(-1)?.[2] as {
      onFinish: () => void;
    };
    options.onFinish();
    expect(screen.getByRole("dialog")).toBeInTheDocument();

    await fireEvent.click(
      within(screen.getByRole("dialog")).getByRole("button", {
        name: "Keep organization",
      }),
    );
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(opener).toHaveFocus();
  });

  it("loads, saves, toggles, and deletes provider instances", async () => {
    vi.spyOn(apiClient, "get")
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: { instances: [gitlabInstance] },
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: noDependencies,
      });
    vi.spyOn(apiClient, "post")
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: {
          instance: {
            ...gitlabInstance,
            id: "instance-2",
            label: "Second GitLab",
            base_url: "https://second.example.com",
            status: "active",
          },
        },
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: {
          instance: {
            ...gitlabInstance,
            status: "inactive",
          },
        },
      });
    vi.spyOn(apiClient, "delete").mockResolvedValue({
      ok: true,
      status: 200,
      data: { deleted: true },
    });

    render(Settings, {
      props: {
        organization,
        settings,
        branding: { appBaseUrl: "https://registry.example.com" },
        source_provider_instances_enabled: true,
        can_manage: true,
      },
    });

    expect(apiClient.get).toHaveBeenCalledWith(
      "/organization/acme/source-provider-instances",
    );
    expect(await screen.findByText("Company GitLab")).toBeInTheDocument();

    await fireEvent.input(screen.getByLabelText("Label"), {
      target: { value: "Second GitLab" },
    });
    await fireEvent.input(screen.getByLabelText("Base URL"), {
      target: { value: "https://second.example.com" },
    });
    await fireEvent.input(screen.getByLabelText("OAuth client ID"), {
      target: { value: "second-client" },
    });
    await fireEvent.input(screen.getByLabelText("OAuth client secret"), {
      target: { value: "secret" },
    });
    await fireEvent.click(screen.getByRole("button", { name: "Add instance" }));

    await waitFor(() => {
      expect(apiClient.post).toHaveBeenCalledWith(
        "/organization/acme/source-provider-instances",
        {
          providerType: "gitlab_self_hosted",
          label: "Second GitLab",
          baseUrl: "https://second.example.com",
          clientId: "second-client",
          clientSecret: "secret",
          authMode: "oauth2_and_token",
        },
      );
    });
    expect(await screen.findByText("Second GitLab")).toBeInTheDocument();

    await fireEvent.click(
      screen.getAllByRole("button", { name: "Disable" })[0],
    );

    await waitFor(() => {
      expect(apiClient.post).toHaveBeenCalledWith(
        "/organization/acme/source-provider-instances/instance-1/disable",
      );
    });
    expect(await screen.findByText("inactive")).toBeInTheDocument();

    await fireEvent.click(screen.getAllByRole("button", { name: "Delete" })[0]);
    expect(
      await screen.findByText("Delete GitLab instance?"),
    ).toBeInTheDocument();
    await fireEvent.click(
      screen.getByRole("button", { name: "Delete instance" }),
    );

    await waitFor(() => {
      expect(apiClient.delete).toHaveBeenCalledWith(
        "/organization/acme/source-provider-instances/instance-1",
      );
    });
  });

  it("lets the owner pick the instance type and uses its callback", async () => {
    const forgejoInstance: SourceProviderInstancePayload = {
      ...gitlabInstance,
      id: "instance-f",
      provider_type: "forgejo_self_hosted",
      label: "Company Forgejo",
      base_url: "https://forgejo.example.com",
    };
    const get = vi.spyOn(apiClient, "get").mockResolvedValue({
      ok: true,
      status: 200,
      data: { instances: [gitlabInstance, forgejoInstance] },
    });
    const post = vi.spyOn(apiClient, "post").mockResolvedValueOnce({
      ok: true,
      status: 200,
      data: { instance: { ...forgejoInstance, id: "instance-g" } },
    });

    render(Settings, {
      props: {
        organization,
        settings,
        branding: { appBaseUrl: "https://registry.example.com" },
        source_provider_instances_enabled: true,
        can_manage: true,
        self_hosted_source_providers: [
          { key: "gitlab_self_hosted", label: "GitLab Self-Hosted" },
          { key: "forgejo_self_hosted", label: "Forgejo Self-Hosted" },
        ],
      },
    });

    expect(await screen.findByText("Company GitLab")).toBeInTheDocument();
    expect(screen.getByText("Company Forgejo")).toBeInTheDocument();
    const typeSelect = screen.getByLabelText(
      "Instance type",
    ) as HTMLSelectElement;
    expect(typeSelect.value).toBe("");
    expect(
      screen.getByRole("option", { name: "Select instance type" }),
    ).toBeInTheDocument();
    expect(screen.queryByLabelText("Label")).not.toBeInTheDocument();
    expect(screen.queryByText("OAuth redirect URI")).not.toBeInTheDocument();

    await fireEvent.change(typeSelect, {
      target: { value: "forgejo_self_hosted" },
    });

    expect(get).toHaveBeenCalledTimes(1);
    expect(screen.getByText("Company GitLab")).toBeInTheDocument();
    expect(screen.getByText("Company Forgejo")).toBeInTheDocument();
    const instanceHeader = screen.getByText("Company Forgejo").parentElement!;
    expect(
      within(instanceHeader).getByText("Forgejo Self-Hosted"),
    ).toBeInTheDocument();
    expect(
      screen.getByText(
        "https://registry.example.com/auth/oauth/forgejo_self_hosted/source-callback",
      ),
    ).toBeInTheDocument();

    await fireEvent.input(screen.getByLabelText("Label"), {
      target: { value: "Company Forgejo" },
    });
    await fireEvent.input(screen.getByLabelText("Base URL"), {
      target: { value: "https://forgejo.example.com" },
    });
    await fireEvent.click(screen.getByRole("button", { name: "Add instance" }));

    await waitFor(() => {
      expect(post).toHaveBeenCalledWith(
        "/organization/acme/source-provider-instances",
        expect.objectContaining({ providerType: "forgejo_self_hosted" }),
      );
    });
    await waitFor(() => expect(typeSelect.value).toBe(""));
    expect(screen.queryByLabelText("Label")).not.toBeInTheDocument();
  });

  it("shows the base URL validation error at the field", async () => {
    vi.spyOn(apiClient, "get").mockResolvedValue({
      ok: true,
      status: 200,
      data: { instances: [] },
    });
    vi.spyOn(apiClient, "post").mockResolvedValueOnce({
      ok: false,
      status: 422,
      error: "Invalid source provider instance data.",
      data: { messages: { baseUrl: ["Base URL must start with https://."] } },
    });

    render(Settings, {
      props: {
        organization,
        settings,
        branding: { appBaseUrl: "https://registry.example.com" },
        source_provider_instances_enabled: true,
        can_manage: true,
        self_hosted_source_providers: [
          { key: "forgejo_self_hosted", label: "Forgejo Self-Hosted" },
        ],
      },
    });

    await fireEvent.input(await screen.findByLabelText("Label"), {
      target: { value: "Company Forgejo" },
    });
    await fireEvent.input(screen.getByLabelText("Base URL"), {
      target: { value: "http://forgejo.example.com" },
    });
    await fireEvent.click(screen.getByRole("button", { name: "Add instance" }));

    expect(
      await screen.findByText("Base URL must start with https://."),
    ).toBeInTheDocument();
  });

  it("hides OAuth fields in token mode and sends no OAuth values", async () => {
    vi.spyOn(apiClient, "get").mockResolvedValue({
      ok: true,
      status: 200,
      data: { instances: [] },
    });
    const post = vi.spyOn(apiClient, "post").mockResolvedValueOnce({
      ok: true,
      status: 201,
      data: { instance: gitlabInstance },
    });

    render(Settings, {
      props: {
        organization,
        settings,
        branding: { appBaseUrl: "https://registry.example.com" },
        source_provider_instances_enabled: true,
        can_manage: true,
        self_hosted_source_providers: [
          { key: "forgejo_self_hosted", label: "Forgejo Self-Hosted" },
        ],
      },
    });

    await fireEvent.input(await screen.findByLabelText("Label"), {
      target: { value: "Company Forgejo" },
    });
    await fireEvent.input(screen.getByLabelText("Base URL"), {
      target: { value: "https://forgejo.example.com" },
    });
    await fireEvent.input(screen.getByLabelText("OAuth client ID"), {
      target: { value: "stale-id" },
    });
    await fireEvent.change(screen.getByLabelText("Authorization mode"), {
      target: { value: "token" },
    });

    expect(screen.queryByLabelText("OAuth client ID")).not.toBeInTheDocument();
    expect(
      screen.queryByLabelText("OAuth client secret"),
    ).not.toBeInTheDocument();
    expect(screen.queryByText("OAuth redirect URI")).not.toBeInTheDocument();

    await fireEvent.click(screen.getByRole("button", { name: "Add instance" }));

    await waitFor(() =>
      expect(post).toHaveBeenCalledWith(
        expect.any(String),
        expect.objectContaining({
          authMode: "token",
          clientId: "",
          clientSecret: "",
        }),
      ),
    );
  });

  it("keeps the stored client ID when saving a token-mode instance", async () => {
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(apiClient, "get").mockResolvedValue({
      ok: true,
      status: 200,
      data: { instances: [{ ...gitlabInstance, auth_mode: "token" }] },
    });
    const patch = vi.spyOn(apiClient, "patch").mockResolvedValueOnce({
      ok: true,
      status: 200,
      data: { instance: { ...gitlabInstance, auth_mode: "token" } },
    });

    render(Settings, {
      props: {
        organization,
        settings,
        branding: { appBaseUrl: "https://registry.example.com" },
        source_provider_instances_enabled: true,
        can_manage: true,
        self_hosted_source_providers: [
          { key: "forgejo_self_hosted", label: "Forgejo Self-Hosted" },
        ],
      },
    });

    await screen.findByText("Company GitLab");
    await fireEvent.click(screen.getByRole("button", { name: "Edit" }));
    await fireEvent.click(
      screen.getByRole("button", { name: "Update instance" }),
    );

    await waitFor(() =>
      expect(patch).toHaveBeenCalledWith(
        expect.any(String),
        expect.objectContaining({
          authMode: "token",
          clientId: "client-id",
          clientSecret: "",
        }),
      ),
    );
  });

  it("clears the base URL error when editing is cancelled", async () => {
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(apiClient, "get").mockResolvedValue({
      ok: true,
      status: 200,
      data: { instances: [gitlabInstance] },
    });
    vi.spyOn(apiClient, "patch").mockResolvedValueOnce({
      ok: false,
      status: 422,
      error: "Invalid source provider instance data.",
      data: { messages: { baseUrl: ["Base URL must start with https://."] } },
    });

    render(Settings, {
      props: {
        organization,
        settings,
        branding: { appBaseUrl: "https://registry.example.com" },
        source_provider_instances_enabled: true,
        can_manage: true,
        self_hosted_source_providers: [
          { key: "forgejo_self_hosted", label: "Forgejo Self-Hosted" },
        ],
      },
    });

    await screen.findByText("Company GitLab");
    await fireEvent.click(screen.getByRole("button", { name: "Edit" }));
    await fireEvent.input(screen.getByLabelText("Base URL"), {
      target: { value: "http://forgejo.example.com" },
    });
    await fireEvent.click(
      screen.getByRole("button", { name: "Update instance" }),
    );

    expect(
      await screen.findByText("Base URL must start with https://."),
    ).toBeInTheDocument();

    await fireEvent.click(screen.getByRole("button", { name: "Cancel edit" }));

    expect(
      screen.queryByText("Base URL must start with https://."),
    ).not.toBeInTheDocument();
  });

  it("shows no type picker when only Forgejo is enabled", async () => {
    const get = vi.spyOn(apiClient, "get").mockResolvedValueOnce({
      ok: true,
      status: 200,
      data: { instances: [] },
    });

    render(Settings, {
      props: {
        organization,
        settings,
        branding: { appBaseUrl: "https://registry.example.com" },
        source_provider_instances_enabled: true,
        can_manage: true,
        self_hosted_source_providers: [
          { key: "forgejo_self_hosted", label: "Forgejo Self-Hosted" },
        ],
      },
    });

    await waitFor(() => {
      expect(get).toHaveBeenCalledWith(
        "/organization/acme/source-provider-instances",
      );
    });
    expect(
      screen.getByText(
        "https://registry.example.com/auth/oauth/forgejo_self_hosted/source-callback",
      ),
    ).toBeInTheDocument();
    expect(screen.queryByLabelText("Instance type")).toBeNull();
  });

  it("deletes inactive authorizations and the instance when they are the only dependencies", async () => {
    const inactiveDependencies: SourceProviderInstanceDependenciesPayload = {
      ...noDependencies,
      authorization_count: 2,
      inactive_authorization_count: 2,
      authorizations: [
        {
          id: "authorization-1",
          account_name: "Former admin",
          provider: "gitlab_self_hosted",
          auth_strategy: "oauth",
          status: "inactive",
        },
        {
          id: "authorization-2",
          account_name: "Former automation",
          provider: "gitlab_self_hosted",
          auth_strategy: "token",
          status: "inactive",
        },
      ],
    };
    vi.spyOn(apiClient, "get")
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: { instances: [gitlabInstance] },
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: inactiveDependencies,
      });
    vi.spyOn(apiClient, "post").mockResolvedValue({
      ok: true,
      status: 200,
      data: {
        deleted: true,
        deleted_inactive_authorizations_count: 2,
        deleted_source_oauth_accounts_count: 1,
      },
    });

    render(Settings, {
      props: {
        organization,
        settings,
        source_provider_instances_enabled: true,
        can_manage: true,
      },
    });

    await screen.findByText("Company GitLab");
    await fireEvent.click(screen.getByRole("button", { name: "Delete" }));

    expect(
      await screen.findByText(
        "Delete inactive authorizations and GitLab instance?",
      ),
    ).toBeInTheDocument();
    expect(screen.getByText("Former admin")).toBeInTheDocument();
    expect(screen.getByText("Former automation")).toBeInTheDocument();

    await fireEvent.click(
      screen.getByRole("button", {
        name: "Delete 2 inactive authorization(s) and instance",
      }),
    );

    expect(apiClient.post).toHaveBeenCalledWith(
      "/organization/acme/source-provider-instances/instance-1/delete-inactive-authorizations",
    );
  });

  it("shows source dependencies and disables instance deletion", async () => {
    vi.spyOn(apiClient, "get")
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: { instances: [gitlabInstance] },
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: {
          ...noDependencies,
          source_count: 1,
          sources: [
            {
              id: "source-1",
              name: "Registry",
              url: "https://gitlab.example.com/team/registry",
              provider: "gitlab_self_hosted",
              status: "active",
            },
          ],
        },
      });

    render(Settings, {
      props: {
        organization,
        settings,
        source_provider_instances_enabled: true,
        can_manage: true,
      },
    });

    await screen.findByText("Company GitLab");
    await fireEvent.click(screen.getByRole("button", { name: "Delete" }));

    expect(await screen.findByText("Registry")).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Delete instance" }),
    ).toBeDisabled();
  });

  it("shows active authorizations and disables instance deletion", async () => {
    vi.spyOn(apiClient, "get")
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: { instances: [gitlabInstance] },
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: {
          ...noDependencies,
          authorization_count: 1,
          active_authorization_count: 1,
          authorizations: [
            {
              id: "authorization-1",
              account_name: "Current admin",
              provider: "gitlab_self_hosted",
              auth_strategy: "oauth",
              status: "active",
            },
          ],
        },
      });

    render(Settings, {
      props: {
        organization,
        settings,
        source_provider_instances_enabled: true,
        can_manage: true,
      },
    });

    await screen.findByText("Company GitLab");
    await fireEvent.click(screen.getByRole("button", { name: "Delete" }));

    expect(await screen.findByText("Current admin")).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Delete instance" }),
    ).toBeDisabled();
  });

  it("replaces stale cleanup dependencies after a conflict response", async () => {
    const inactiveDependencies: SourceProviderInstanceDependenciesPayload = {
      ...noDependencies,
      authorization_count: 1,
      inactive_authorization_count: 1,
      authorizations: [
        {
          id: "authorization-1",
          account_name: "Former admin",
          provider: "gitlab_self_hosted",
          auth_strategy: "oauth",
          status: "inactive",
        },
      ],
    };
    const conflictDependencies: SourceProviderInstanceDependenciesPayload = {
      ...inactiveDependencies,
      active_authorization_count: 1,
      inactive_authorization_count: 0,
      authorizations: [
        {
          ...inactiveDependencies.authorizations[0],
          account_name: "Current admin",
          status: "active",
        },
      ],
    };
    vi.spyOn(apiClient, "get")
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: { instances: [gitlabInstance] },
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: inactiveDependencies,
      });
    vi.spyOn(apiClient, "post").mockResolvedValue({
      ok: false,
      status: 409,
      error:
        "Source provider instance cannot be deleted while sources or authorizations depend on it.",
      data: { dependencies: conflictDependencies },
    });

    render(Settings, {
      props: {
        organization,
        settings,
        source_provider_instances_enabled: true,
        can_manage: true,
      },
    });

    await screen.findByText("Company GitLab");
    await fireEvent.click(screen.getByRole("button", { name: "Delete" }));
    await fireEvent.click(
      screen.getByRole("button", {
        name: "Delete 1 inactive authorization(s) and instance",
      }),
    );

    expect(await screen.findByText("Current admin")).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Delete instance" }),
    ).toBeDisabled();
  });
});
