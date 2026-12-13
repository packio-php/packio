export function providerIconKey(provider: string): string {
  switch (provider) {
    case "gitlab_self_hosted":
      return "gitlab";
    case "forgejo_self_hosted":
      return "forgejo";
    case "gitea_self_hosted":
      return "gitea";
    default:
      return provider;
  }
}
