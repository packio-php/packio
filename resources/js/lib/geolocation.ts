import type { SignInGeolocation } from "@/types/pages";

export function describeGeolocation(geo: SignInGeolocation | null): string {
  if (!geo) return "";

  const place = [
    geo.city,
    geo.region !== geo.city ? geo.region : "",
    geo.country,
  ]
    .filter(Boolean)
    .join(", ");
  const code = geo.country_code ? `(${geo.country_code})` : "";
  // Without a country name the bare code stands on its own.
  const where = geo.country
    ? `${place} ${code}`.trim()
    : [place.replace(/, $/, ""), geo.country_code].filter(Boolean).join(", ");

  return [where, geo.isp, geo.asn ? `AS${geo.asn}` : ""]
    .filter(Boolean)
    .join(" · ");
}
