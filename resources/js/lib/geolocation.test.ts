import { describe, expect, it } from "vitest";
import { describeGeolocation } from "./geolocation";

describe("describeGeolocation", () => {
  it.each([
    [null, ""],
    [{}, ""],
    [
      {
        city: "Riga",
        region: "Riga",
        country: "Latvia",
        country_code: "LV",
        isp: "SIA Tet",
        asn: "12578",
      },
      "Riga, Latvia (LV) · SIA Tet · AS12578",
    ],
    [{ country: "Latvia", country_code: "LV" }, "Latvia (LV)"],
    [{ country_code: "LV" }, "LV"],
    [
      {
        city: "Tallinn",
        region: "Harju",
        country: "Estonia",
        country_code: "EE",
      },
      "Tallinn, Harju, Estonia (EE)",
    ],
    [{ isp: "SIA Tet" }, "SIA Tet"],
  ])("describes %j", (geo, expected) => {
    expect(describeGeolocation(geo)).toBe(expected);
  });
});
