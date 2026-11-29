import { describe, expect, it } from "vitest";
import { isWebhookFailure, webhookStatusLabel } from "./webhookStatusLabel";

describe("webhookStatusLabel", () => {
  it("maps the five statuses", () => {
    expect(webhookStatusLabel("received")).toBe("Received");
    expect(webhookStatusLabel("processed")).toBe("Processed");
    expect(webhookStatusLabel("ignored")).toBe("Ignored");
    expect(webhookStatusLabel("rejected")).toBe("Rejected");
    expect(webhookStatusLabel("sync_schedule_failed")).toBe(
      "Sync schedule failed",
    );
  });

  it("returns an unknown status as is", () => {
    expect(webhookStatusLabel("brand_new")).toBe("brand_new");
    expect(webhookStatusLabel("constructor")).toBe("constructor");
  });

  it("flags only rejected and sync_schedule_failed as failures", () => {
    expect(isWebhookFailure("rejected")).toBe(true);
    expect(isWebhookFailure("sync_schedule_failed")).toBe(true);
    for (const status of ["received", "processed", "ignored", "brand_new"]) {
      expect(isWebhookFailure(status)).toBe(false);
    }
  });
});
