import { describe, expect, it } from "vitest";
import { releaseUrl, repositoryUrl } from "./release";

describe("release", () => {
  it("builds the release page from a bare version", () => {
    expect(repositoryUrl).toBe("https://github.com/packio-php/packio");
    expect(releaseUrl("0.11.0")).toBe(
      "https://github.com/packio-php/packio/releases/tag/v0.11.0",
    );
  });
});
