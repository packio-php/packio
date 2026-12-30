const units = ["B", "KB", "MB", "GB", "TB"];

export function formatBytes(bytes: number): string {
  let value = bytes;
  let unit = 0;

  // Compare the rounded value so that 1023.95 KB reads as 1 MB, not 1024 KB.
  while (Math.round(value * 10) / 10 >= 1024 && unit < units.length - 1) {
    value /= 1024;
    unit += 1;
  }

  return `${Math.round(value * 10) / 10} ${units[unit]}`;
}
