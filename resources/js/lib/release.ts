export const repositoryUrl = "https://github.com/packio-php/packio";

export function releaseUrl(version: string): string {
  return `${repositoryUrl}/releases/tag/v${version}`;
}
