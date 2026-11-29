const labels: Record<string, string> = {
  received: "Received",
  processed: "Processed",
  ignored: "Ignored",
  rejected: "Rejected",
  sync_schedule_failed: "Sync schedule failed",
};

// Unknown statuses are shown as they came from the server.
export function webhookStatusLabel(status: string): string {
  return Object.hasOwn(labels, status) ? labels[status] : status;
}

export function isWebhookFailure(status: string): boolean {
  return status === "rejected" || status === "sync_schedule_failed";
}
