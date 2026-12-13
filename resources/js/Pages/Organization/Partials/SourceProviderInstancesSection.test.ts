import {
  fireEvent,
  render,
  screen,
  waitFor,
  within,
} from "@testing-library/svelte";
import { describe, expect, it, vi } from "vitest";
import { apiClient } from "@/lib/api";
import SourceProviderInstancesSection from "./SourceProviderInstancesSection.svelte";
import type {
  SourceProviderInstanceDependenciesPayload,
  SourceProviderInstancePayload,
} from "@/types/pages";

const gitlabInstance: SourceProviderInstancePayload = {
  id: "instance-1",
  provider_type: "gitlab_self_hosted",
  label: "Company GitLab",
  base_url: "https://gitlab.example.com/sub",
  client_id: "client-id",
  has_client_secret: true,
  auth_mode: "oauth2_and_token",
  status: "active",
};

const forgejoInstance: SourceProviderInstancePayload = {
  ...gitlabInstance,
  id: "instance-f",
  provider_type: "forgejo_self_hosted",
  label: "Company Forgejo",
  base_url: "https://forgejo.example.com",
};

const gitlab = { key: "gitlab_self_hosted", label: "GitLab Self-Hosted" };
const forgejo = { key: "forgejo_self_hosted", label: "Forgejo Self-Hosted" };
const gitea = { key: "gitea_self_hosted", label: "Gitea Self-Hosted" };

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

function mockList(instances: SourceProviderInstancePayload[]) {
  return vi.spyOn(apiClient, "get").mockResolvedValueOnce({
    ok: true,
    status: 200,
    data: { instances },
  });
}

function renderSection(providers = [gitlab]) {
  return render(SourceProviderInstancesSection, {
    props: {
      organizationSlug: "acme",
      appBaseUrl: "https://registry.example.com/",
      providers,
    },
  });
}

async function openMenu(label: string): Promise<HTMLElement> {
  const trigger = await screen.findByRole("button", {
    name: `Actions for ${label}`,
  });
  await fireEvent.click(trigger);
  return trigger;
}

async function chooseMenuItem(label: string, item: string): Promise<void> {
  await openMenu(label);
  await fireEvent.click(screen.getByRole("menuitem", { name: item }));
}

describe("Self-hosted instances section", () => {
  it("shows the empty state", async () => {
    const get = mockList([]);
    renderSection();

    expect(
      await screen.findByText("No self-hosted instances yet"),
    ).toBeInTheDocument();
    expect(get).toHaveBeenCalledWith(
      "/organization/acme/source-provider-instances",
    );
  });

  it("shows a compact row with host, type, status and mode", async () => {
    mockList([gitlabInstance, { ...forgejoInstance, status: "inactive" }]);
    renderSection([gitlab]);

    const row = (await screen.findByText("Company GitLab")).closest("li")!;
    expect(within(row).getByText("gitlab.example.com")).toBeInTheDocument();
    expect(within(row).getByText("GitLab Self-Hosted")).toBeInTheDocument();
    expect(within(row).getByText("Active")).toHaveClass("ui-badge-accent");
    expect(within(row).getByText("OAuth + token")).toBeInTheDocument();
    expect(within(row).getByRole("button", { name: "Edit" })).toBeVisible();

    const disabledRow = screen.getByText("Company Forgejo").closest("li")!;
    // Type switched off in this environment still gets its label.
    expect(
      within(disabledRow).getByText("Forgejo Self-Hosted"),
    ).toBeInTheDocument();
    expect(within(disabledRow).getByText("Disabled")).toHaveClass(
      "ui-badge-muted",
    );
  });

  it("shows an unparsable base URL as is", async () => {
    mockList([{ ...gitlabInstance, base_url: "not a url" }]);
    renderSection();

    expect(await screen.findByText("not a url")).toBeInTheDocument();
  });

  it("shows a load error with Retry instead of a toast", async () => {
    vi.spyOn(apiClient, "get")
      .mockResolvedValueOnce({
        ok: false,
        status: 500,
        error: "Could not load instances.",
        data: null,
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: { instances: [gitlabInstance] },
      });
    renderSection();

    expect(
      await screen.findByText("Could not load instances."),
    ).toBeInTheDocument();
    await fireEvent.click(screen.getByRole("button", { name: "Retry" }));

    expect(await screen.findByText("Company GitLab")).toBeInTheDocument();
    expect(
      screen.queryByText("Could not load instances."),
    ).not.toBeInTheDocument();
  });

  it("adds an instance with one type preselected and returns focus", async () => {
    mockList([]);
    const post = vi.spyOn(apiClient, "post").mockResolvedValueOnce({
      ok: true,
      status: 201,
      data: {
        instance: {
          ...gitlabInstance,
          id: "instance-2",
          label: "Second GitLab",
          base_url: "https://second.example.com",
        },
      },
    });
    renderSection();

    await screen.findByText("No self-hosted instances yet");
    const opener = screen.getByRole("button", { name: "Add instance" });
    opener.focus();
    await fireEvent.click(opener);

    const dialog = screen.getByRole("dialog");
    const typeSelect = within(dialog).getByLabelText(
      "Instance type",
    ) as HTMLSelectElement;
    expect(typeSelect.value).toBe("gitlab_self_hosted");
    await waitFor(() => expect(typeSelect).toHaveFocus());
    expect(
      within(dialog).getByText(
        "https://registry.example.com/auth/oauth/gitlab_self_hosted/source-callback",
      ),
    ).toBeInTheDocument();

    await fireEvent.input(within(dialog).getByLabelText("Label"), {
      target: { value: "Second GitLab" },
    });
    await fireEvent.input(within(dialog).getByLabelText("Base URL"), {
      target: { value: "https://second.example.com" },
    });
    await fireEvent.input(within(dialog).getByLabelText("OAuth client ID"), {
      target: { value: "second-client" },
    });
    await fireEvent.input(
      within(dialog).getByLabelText("OAuth client secret"),
      { target: { value: "secret" } },
    );
    await fireEvent.click(
      within(dialog).getByRole("button", { name: "Add instance" }),
    );

    expect(post).toHaveBeenCalledWith(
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
    expect(await screen.findByText("Second GitLab")).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(opener).toHaveFocus();
  });

  it("waits for a type choice when several types are enabled", async () => {
    mockList([]);
    const post = vi.spyOn(apiClient, "post").mockResolvedValueOnce({
      ok: true,
      status: 201,
      data: { instance: forgejoInstance },
    });
    renderSection([gitlab, forgejo]);

    await screen.findByText("No self-hosted instances yet");
    await fireEvent.click(screen.getByRole("button", { name: "Add instance" }));
    const dialog = screen.getByRole("dialog");
    const typeSelect = within(dialog).getByLabelText(
      "Instance type",
    ) as HTMLSelectElement;
    expect(typeSelect.value).toBe("");
    expect(within(dialog).queryByLabelText("Label")).not.toBeInTheDocument();
    expect(
      within(dialog).getByRole("button", { name: "Add instance" }),
    ).toBeDisabled();

    await fireEvent.change(typeSelect, {
      target: { value: "forgejo_self_hosted" },
    });

    expect(
      within(dialog).getByText(
        "https://registry.example.com/auth/oauth/forgejo_self_hosted/source-callback",
      ),
    ).toBeInTheDocument();
    await fireEvent.input(within(dialog).getByLabelText("Label"), {
      target: { value: "Company Forgejo" },
    });
    await fireEvent.click(
      within(dialog).getByRole("button", { name: "Add instance" }),
    );

    expect(post).toHaveBeenCalledWith(
      "/organization/acme/source-provider-instances",
      expect.objectContaining({ providerType: "forgejo_self_hosted" }),
    );
  });

  it("adds a Gitea instance and lists it with its type label", async () => {
    const giteaInstance: SourceProviderInstancePayload = {
      ...gitlabInstance,
      id: "instance-g",
      provider_type: "gitea_self_hosted",
      label: "Company Gitea",
      base_url: "https://gitea.example.com",
    };
    mockList([]);
    const post = vi.spyOn(apiClient, "post").mockResolvedValueOnce({
      ok: true,
      status: 201,
      data: { instance: giteaInstance },
    });
    renderSection([gitlab, forgejo, gitea]);

    await screen.findByText("No self-hosted instances yet");
    await fireEvent.click(screen.getByRole("button", { name: "Add instance" }));
    const dialog = screen.getByRole("dialog");
    await fireEvent.change(within(dialog).getByLabelText("Instance type"), {
      target: { value: "gitea_self_hosted" },
    });

    expect(
      within(dialog).getByText(
        "https://registry.example.com/auth/oauth/gitea_self_hosted/source-callback",
      ),
    ).toBeInTheDocument();
    expect(within(dialog).getByLabelText("Base URL")).toHaveAttribute(
      "placeholder",
      "https://gitea.company.com",
    );
    await fireEvent.input(within(dialog).getByLabelText("Label"), {
      target: { value: "Company Gitea" },
    });
    await fireEvent.input(within(dialog).getByLabelText("Base URL"), {
      target: { value: "https://gitea.example.com" },
    });
    await fireEvent.click(
      within(dialog).getByRole("button", { name: "Add instance" }),
    );

    expect(post).toHaveBeenCalledWith(
      "/organization/acme/source-provider-instances",
      expect.objectContaining({ providerType: "gitea_self_hosted" }),
    );
    const row = (await screen.findByText("Company Gitea")).closest("li")!;
    expect(within(row).getByText("Gitea Self-Hosted")).toBeInTheDocument();
  });

  it("shows OAuth fields only in OAuth modes and sends none in token mode", async () => {
    mockList([]);
    const post = vi.spyOn(apiClient, "post").mockResolvedValueOnce({
      ok: true,
      status: 201,
      data: { instance: gitlabInstance },
    });
    renderSection();

    await screen.findByText("No self-hosted instances yet");
    await fireEvent.click(screen.getByRole("button", { name: "Add instance" }));
    const dialog = screen.getByRole("dialog");
    const mode = within(dialog).getByLabelText("Authorization mode");
    expect(
      within(dialog)
        .getAllByRole("option")
        .map((option) => option.textContent),
    ).toEqual(
      expect.arrayContaining([
        "OAuth + token",
        "OAuth only",
        "Manual token only",
      ]),
    );

    await fireEvent.input(within(dialog).getByLabelText("OAuth client ID"), {
      target: { value: "stale-id" },
    });
    await fireEvent.input(
      within(dialog).getByLabelText("OAuth client secret"),
      { target: { value: "stale-secret" } },
    );

    await fireEvent.change(mode, { target: { value: "oauth2" } });
    expect(within(dialog).getByLabelText("OAuth client ID")).toBeVisible();
    expect(within(dialog).getByText("OAuth redirect URI")).toBeVisible();

    await fireEvent.change(mode, { target: { value: "token" } });
    expect(
      within(dialog).queryByLabelText("OAuth client ID"),
    ).not.toBeInTheDocument();
    expect(
      within(dialog).queryByLabelText("OAuth client secret"),
    ).not.toBeInTheDocument();
    expect(
      within(dialog).queryByText("OAuth redirect URI"),
    ).not.toBeInTheDocument();

    await fireEvent.click(
      within(dialog).getByRole("button", { name: "Add instance" }),
    );
    expect(post).toHaveBeenCalledWith(
      expect.any(String),
      expect.objectContaining({
        authMode: "token",
        clientId: "",
        clientSecret: "",
      }),
    );
  });

  it("edits with the type as text, a blank secret and the stored client ID", async () => {
    // Forgejo is switched off here, yet its instance stays editable.
    mockList([{ ...forgejoInstance, auth_mode: "token" }]);
    const patch = vi.spyOn(apiClient, "patch").mockResolvedValueOnce({
      ok: true,
      status: 200,
      data: {
        instance: { ...forgejoInstance, auth_mode: "token", label: "Renamed" },
      },
    });
    renderSection([gitlab]);

    await screen.findByText("Company Forgejo");
    const opener = screen.getByRole("button", { name: "Edit" });
    opener.focus();
    await fireEvent.click(opener);

    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText("Edit instance")).toBeInTheDocument();
    expect(
      within(dialog).queryByRole("combobox", { name: "Instance type" }),
    ).toBeNull();
    expect(within(dialog).queryByText("Select instance type")).toBeNull();
    expect(within(dialog).getByText("Forgejo Self-Hosted")).toBeInTheDocument();
    await waitFor(() =>
      expect(within(dialog).getByLabelText("Label")).toHaveFocus(),
    );

    await fireEvent.change(
      within(dialog).getByLabelText("Authorization mode"),
      {
        target: { value: "oauth2" },
      },
    );
    expect(within(dialog).getByLabelText("OAuth client secret")).toHaveValue(
      "",
    );
    expect(
      within(dialog).getByText("Leave blank to keep the current secret."),
    ).toBeInTheDocument();
    await fireEvent.change(
      within(dialog).getByLabelText("Authorization mode"),
      {
        target: { value: "token" },
      },
    );
    await fireEvent.input(within(dialog).getByLabelText("Label"), {
      target: { value: "Renamed" },
    });
    await fireEvent.click(
      within(dialog).getByRole("button", { name: "Save changes" }),
    );

    expect(patch).toHaveBeenCalledWith(
      "/organization/acme/source-provider-instances/instance-f",
      {
        providerType: "forgejo_self_hosted",
        label: "Renamed",
        baseUrl: "https://forgejo.example.com",
        clientId: "client-id",
        clientSecret: "",
        authMode: "token",
      },
    );
    expect(await screen.findByText("Renamed")).toBeInTheDocument();
    expect(screen.queryByText("Company Forgejo")).not.toBeInTheDocument();
    await waitFor(() => expect(opener).toHaveFocus());
  });

  it("keeps the dialog and the input open on validation errors", async () => {
    mockList([gitlabInstance]);
    vi.spyOn(apiClient, "patch").mockResolvedValueOnce({
      ok: false,
      status: 422,
      error: "Invalid source provider instance data.",
      data: {
        messages: {
          label: ["Label is required."],
          baseUrl: ["Base URL must start with https://."],
          clientId: ["Client ID is required."],
          clientSecret: ["Client secret is required."],
          authMode: ["Unknown mode."],
        },
      },
    });
    renderSection();

    await screen.findByText("Company GitLab");
    await fireEvent.click(screen.getByRole("button", { name: "Edit" }));
    const dialog = screen.getByRole("dialog");
    await fireEvent.input(within(dialog).getByLabelText("Base URL"), {
      target: { value: "http://gitlab.example.com" },
    });
    await fireEvent.click(
      within(dialog).getByRole("button", { name: "Save changes" }),
    );

    for (const message of [
      "Invalid source provider instance data.",
      "Label is required.",
      "Base URL must start with https://.",
      "Client ID is required.",
      "Client secret is required.",
      "Unknown mode.",
    ]) {
      expect(await within(dialog).findByText(message)).toBeInTheDocument();
    }
    expect(screen.getByRole("dialog")).toBeInTheDocument();
    expect(within(dialog).getByLabelText("Base URL")).toHaveValue(
      "http://gitlab.example.com",
    );
  });

  it("closes the dialog with Escape and returns focus to Edit", async () => {
    mockList([gitlabInstance]);
    renderSection();

    await screen.findByText("Company GitLab");
    const opener = screen.getByRole("button", { name: "Edit" });
    opener.focus();
    await fireEvent.click(opener);
    expect(screen.getByRole("dialog")).toBeInTheDocument();

    await fireEvent.keyDown(window, { key: "Escape" });

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(opener).toHaveFocus();
  });

  it("works the row menu from the keyboard", async () => {
    mockList([gitlabInstance]);
    renderSection();

    const trigger = await openMenu("Company GitLab");
    expect(trigger).toHaveAttribute("aria-expanded", "true");
    const menu = screen.getByRole("menu");
    const [disable, remove] = within(menu).getAllByRole("menuitem");
    expect(disable).toHaveTextContent("Disable");
    expect(remove).toHaveTextContent("Delete");
    await waitFor(() => expect(disable).toHaveFocus());

    await fireEvent.keyDown(menu, { key: "ArrowDown" });
    expect(remove).toHaveFocus();
    await fireEvent.keyDown(menu, { key: "ArrowDown" });
    expect(disable).toHaveFocus();
    await fireEvent.keyDown(menu, { key: "ArrowUp" });
    expect(remove).toHaveFocus();
    await fireEvent.keyDown(menu, { key: "Escape" });

    expect(screen.queryByRole("menu")).toBeNull();
    expect(trigger).toHaveFocus();
    expect(trigger).toHaveAttribute("aria-expanded", "false");
  });

  it("confirms Disable with its consequences and enables without asking", async () => {
    mockList([gitlabInstance]);
    const post = vi
      .spyOn(apiClient, "post")
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: { instance: { ...gitlabInstance, status: "inactive" } },
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        data: { instance: gitlabInstance },
      });
    renderSection();

    await chooseMenuItem("Company GitLab", "Disable");
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText("Disable instance?")).toBeInTheDocument();
    expect(within(dialog).getByText("Company GitLab")).toBeInTheDocument();
    expect(
      within(dialog).getByText(
        /New sources and OAuth connections through this instance stop working\..*Sources and their settings are kept\./,
      ),
    ).toBeInTheDocument();
    expect(post).not.toHaveBeenCalled();

    await fireEvent.click(
      within(dialog).getByRole("button", { name: "Disable instance" }),
    );
    expect(post).toHaveBeenCalledWith(
      "/organization/acme/source-provider-instances/instance-1/disable",
    );
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(screen.getByText("Disabled")).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Actions for Company GitLab" }),
    ).toHaveFocus();

    await chooseMenuItem("Company GitLab", "Enable");
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(post).toHaveBeenLastCalledWith(
      "/organization/acme/source-provider-instances/instance-1/enable",
    );
    expect(await screen.findByText("Active")).toBeInTheDocument();
  });

  it("keeps the row and shows the reason when an action fails", async () => {
    mockList([{ ...gitlabInstance, status: "inactive" }]);
    vi.spyOn(apiClient, "post").mockResolvedValueOnce({
      ok: false,
      status: 500,
      error: "Could not enable the instance.",
      data: null,
    });
    renderSection();

    await chooseMenuItem("Company GitLab", "Enable");

    const row = screen.getByText("Company GitLab").closest("li")!;
    expect(
      await within(row).findByText("Could not enable the instance."),
    ).toBeInTheDocument();
    expect(within(row).getByText("Disabled")).toBeInTheDocument();
  });

  it("deletes an instance without dependencies from the menu", async () => {
    mockList([gitlabInstance]).mockResolvedValueOnce({
      ok: true,
      status: 200,
      data: noDependencies,
    });
    const remove = vi.spyOn(apiClient, "delete").mockResolvedValue({
      ok: true,
      status: 200,
      data: { deleted: true },
    });
    renderSection();

    await chooseMenuItem("Company GitLab", "Delete");
    expect(
      await screen.findByText("Delete GitLab instance?"),
    ).toBeInTheDocument();
    await fireEvent.click(
      screen.getByRole("button", { name: "Delete instance" }),
    );

    expect(remove).toHaveBeenCalledWith(
      "/organization/acme/source-provider-instances/instance-1",
    );
    expect(
      await screen.findByText("No self-hosted instances yet"),
    ).toBeInTheDocument();
  });

  it("deletes inactive authorizations and the instance when they are the only dependencies", async () => {
    mockList([gitlabInstance]).mockResolvedValueOnce({
      ok: true,
      status: 200,
      data: {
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
      },
    });
    const post = vi.spyOn(apiClient, "post").mockResolvedValue({
      ok: true,
      status: 200,
      data: {
        deleted: true,
        deleted_inactive_authorizations_count: 2,
        deleted_source_oauth_accounts_count: 1,
      },
    });
    renderSection();

    await chooseMenuItem("Company GitLab", "Delete");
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

    expect(post).toHaveBeenCalledWith(
      "/organization/acme/source-provider-instances/instance-1/delete-inactive-authorizations",
    );
  });

  it("shows source dependencies and disables instance deletion", async () => {
    mockList([gitlabInstance]).mockResolvedValueOnce({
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
    renderSection();

    await chooseMenuItem("Company GitLab", "Delete");

    expect(await screen.findByText("Registry")).toBeInTheDocument();
    expect(
      screen.getByText(
        "Sources and active authorizations cannot be removed by this action. Resolve or reassign them first.",
      ),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Delete instance" }),
    ).toBeDisabled();
  });

  it("shows active authorizations and disables instance deletion", async () => {
    mockList([gitlabInstance]).mockResolvedValueOnce({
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
    renderSection();

    await chooseMenuItem("Company GitLab", "Delete");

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
    mockList([gitlabInstance]).mockResolvedValueOnce({
      ok: true,
      status: 200,
      data: inactiveDependencies,
    });
    vi.spyOn(apiClient, "post").mockResolvedValue({
      ok: false,
      status: 409,
      error:
        "Source provider instance cannot be deleted while sources or authorizations depend on it.",
      data: {
        dependencies: {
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
        },
      },
    });
    renderSection();

    await chooseMenuItem("Company GitLab", "Delete");
    await fireEvent.click(
      await screen.findByRole("button", {
        name: "Delete 1 inactive authorization(s) and instance",
      }),
    );

    expect(await screen.findByText("Current admin")).toBeInTheDocument();
    expect(
      screen.getByText(
        "Source provider instance cannot be deleted while sources or authorizations depend on it.",
      ),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Delete instance" }),
    ).toBeDisabled();
  });
});
