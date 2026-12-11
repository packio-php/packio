<script lang="ts" module>
  export type InstanceType = { key: string; label: string };

  // Labels for types switched off in this environment: their instances still show up.
  // shortcut: labels duplicate the backend catalog, move them into settings props if more types appear
  const knownTypes: InstanceType[] = [
    { key: "gitlab_self_hosted", label: "GitLab Self-Hosted" },
    { key: "forgejo_self_hosted", label: "Forgejo Self-Hosted" },
    { key: "gitea_self_hosted", label: "Gitea Self-Hosted" },
  ];

  export function typeLabel(types: InstanceType[], key: string): string {
    return (
      [...types, ...knownTypes].find((type) => type.key === key)?.label ?? key
    );
  }

  // "GitLab Self-Hosted" -> "GitLab" for sentences
  export function typeNoun(types: InstanceType[], key: string): string {
    return typeLabel(types, key).replace(/ Self-Hosted$/, "");
  }

  export const authModeLabels = {
    oauth2_and_token: "OAuth + token",
    oauth2: "OAuth only",
    token: "Manual token only",
  } as const;
</script>

<script lang="ts">
  import { untrack } from "svelte";
  import { apiClient, Endpoints } from "@/lib/api";
  import ConfirmationModal from "@/Components/ui/ConfirmationModal.svelte";
  import CopyButton from "@/Components/ui/CopyButton.svelte";
  import Select from "@/Components/ui/Select.svelte";
  import Input from "@/Components/ui/Input.svelte";
  import FieldErrors from "@/Components/forms/FieldErrors.svelte";
  import { hasFieldErrors } from "@/lib/validationErrors";
  import { toast } from "@/lib/toast";
  import type {
    SourceProviderInstancePayload,
    ValidationErrors,
  } from "@/types/pages";

  interface Props {
    organizationSlug: string;
    appBaseUrl: string;
    types: InstanceType[];
    // null adds a new instance.
    instance: SourceProviderInstancePayload | null;
    onsaved: (instance: SourceProviderInstancePayload) => void;
    onclose: () => void;
  }

  let {
    organizationSlug,
    appBaseUrl,
    types,
    instance,
    onsaved,
    onclose,
  }: Props = $props();

  // The dialog is mounted per opening, so the form starts from the props once.
  const editing = $derived(instance !== null);
  const initial = untrack(() => ({ instance, types }));
  let selectedType = $state(
    initial.instance?.provider_type ??
      (initial.types.length === 1 ? initial.types[0].key : ""),
  );
  let form = $state({
    label: initial.instance?.label ?? "",
    baseUrl: initial.instance?.base_url ?? "",
    clientId: initial.instance?.client_id ?? "",
    clientSecret: "",
    authMode: initial.instance?.auth_mode ?? "oauth2_and_token",
  });
  let errors: ValidationErrors = $state({});
  let error = $state("");
  let saving = $state(false);

  const usesOAuth = $derived(form.authMode !== "token");
  const noun = $derived(typeNoun(types, selectedType));
  const redirectUri = $derived(
    `${appBaseUrl.replace(/\/+$/, "")}/auth/oauth/${selectedType}/source-callback`,
  );

  type ProviderInstanceResponse = {
    instance: SourceProviderInstancePayload;
  };

  async function save(): Promise<void> {
    const org = organizationSlug;
    if (!org || saving || selectedType === "") {
      return;
    }

    saving = true;
    errors = {};
    error = "";
    const payload = {
      providerType: selectedType,
      label: form.label,
      baseUrl: form.baseUrl,
      // Hidden OAuth fields must not send stale values in token mode.
      // On edit the stored client ID is kept; only a new token instance sends none.
      clientId: usesOAuth || editing ? form.clientId : "",
      clientSecret: usesOAuth ? form.clientSecret : "",
      authMode: form.authMode,
    };
    const result = instance
      ? await apiClient.patch<ProviderInstanceResponse>(
          Endpoints.sources.providerInstance(org, instance.id),
          payload,
        )
      : await apiClient.post<ProviderInstanceResponse>(
          Endpoints.sources.providerInstances(org),
          payload,
        );
    saving = false;

    if (result.ok) {
      const saved = result.data.instance;
      toast.success(`${typeNoun(types, saved.provider_type)} instance saved.`);
      onsaved(saved);
      return;
    }

    errors =
      (result.data as { messages?: ValidationErrors } | null)?.messages ?? {};
    error = result.error;
  }
</script>

<ConfirmationModal
  open
  eyebrow="Self-hosted instance"
  title={editing ? "Edit instance" : "Add instance"}
  variant="primary"
  confirmLabel={editing ? "Save changes" : "Add instance"}
  confirming={saving}
  confirmDisabled={selectedType === ""}
  initialFocus={editing ? '[name="label"]' : '[name="provider_type"]'}
  onConfirm={save}
  onCancel={onclose}
>
  <div class="grid gap-4 px-1 pb-1">
    {#if error}
      <p class="text-sm" role="alert" style="color: var(--flash-error-text);">
        {error}
      </p>
    {/if}

    {#if instance}
      <div class="grid gap-1">
        <span class="text-sm font-medium ui-title">Instance type</span>
        <p class="text-sm ui-muted">
          {typeLabel(types, instance.provider_type)}
        </p>
      </div>
    {:else}
      <label class="grid gap-2">
        <span class="text-sm font-medium ui-title">Instance type</span>
        <Select bind:value={selectedType} name="provider_type">
          <option value="" disabled>Select instance type</option>
          {#each types as type (type.key)}
            <option value={type.key}>{type.label}</option>
          {/each}
        </Select>
      </label>
    {/if}

    {#if selectedType !== ""}
      <label class="grid gap-2">
        <span class="text-sm font-medium ui-title">Label</span>
        <Input
          name="label"
          bind:value={form.label}
          placeholder={`Company ${noun}`}
          invalid={hasFieldErrors(errors, "label")}
          required
        />
      </label>
      <FieldErrors {errors} field="label" />
      <label class="grid gap-2">
        <span class="text-sm font-medium ui-title">Base URL</span>
        <Input
          name="base_url"
          type="url"
          bind:value={form.baseUrl}
          placeholder={`https://${{ forgejo_self_hosted: "forgejo", gitea_self_hosted: "gitea" }[selectedType] ?? "gitlab"}.company.com`}
          invalid={hasFieldErrors(errors, "baseUrl")}
          required
        />
      </label>
      <FieldErrors {errors} field="baseUrl" />
      <label class="grid gap-2">
        <span class="text-sm font-medium ui-title">Authorization mode</span>
        <Select bind:value={form.authMode} name="auth_mode">
          {#each Object.entries(authModeLabels) as [value, label] (value)}
            <option {value}>{label}</option>
          {/each}
        </Select>
      </label>
      <FieldErrors {errors} field="authMode" />

      {#if usesOAuth}
        <label class="grid gap-2">
          <span class="text-sm font-medium ui-title">OAuth client ID</span>
          <Input
            name="client_id"
            bind:value={form.clientId}
            autocomplete="off"
            placeholder="Application ID"
            invalid={hasFieldErrors(errors, "clientId")}
          />
        </label>
        <FieldErrors {errors} field="clientId" />
        <label class="grid gap-2">
          <span class="text-sm font-medium ui-title">OAuth client secret</span>
          <Input
            name="client_secret"
            type="password"
            bind:value={form.clientSecret}
            autocomplete="off"
            placeholder={editing ? "" : "Application secret"}
            invalid={hasFieldErrors(errors, "clientSecret")}
          />
        </label>
        {#if editing}
          <p class="-mt-2 text-xs ui-muted">
            Leave blank to keep the current secret.
          </p>
        {/if}
        <FieldErrors {errors} field="clientSecret" />
        <div class="grid gap-2">
          <span class="text-sm font-medium ui-title">OAuth redirect URI</span>
          <div
            class="ui-code flex min-w-0 items-center gap-3 rounded-2xl px-4 py-3"
          >
            <code class="min-w-0 flex-1 break-all text-xs">{redirectUri}</code>
            <CopyButton value={redirectUri} label="Copy OAuth redirect URI" />
          </div>
          <p class="text-xs ui-muted">
            Add this callback URL to the {noun} OAuth application for every self-hosted
            instance.
          </p>
        </div>
      {/if}
    {/if}
  </div>
</ConfirmationModal>
