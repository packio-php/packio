import { expect, it } from "vitest";
import { lockPageScroll } from "./scrollLock";

it("keeps the page locked until the last dialog releases it", () => {
  const html = document.documentElement;
  html.style.overflow = "clip";

  const releaseFirst = lockPageScroll();
  const releaseSecond = lockPageScroll();
  expect(html.style.overflow).toBe("hidden");
  expect(document.body.style.overflow).toBe("hidden");

  releaseSecond();
  releaseSecond();
  expect(html.style.overflow).toBe("hidden");

  releaseFirst();
  expect(html.style.overflow).toBe("clip");
  expect(document.body.style.overflow).toBe("");
});
