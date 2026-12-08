#!/bin/sh
# Regenerates the RoadRunner sections of THIRD_PARTY_NOTICES.md from the rr binary in the image pinned by
# .docker/Dockerfile.roadrunner. Usage: sh scripts/notices/roadrunner.sh [--check|--test]
# --check prints a diff and exits 1 when the file is out of date. --test runs the splice self-test and the generator unit tests.
# Needs docker and network.
set -eu

# Must be the Go version that built rr (go version -m), so the standard-library license matches.
golang_image=golang:1.27.4@sha256:6c84d962396dfb090cedb41e7ec9e9f979888641bb159a317a2bcb11c4f99bd5
modcache_volume=packio-notices-gomodcache

fail() { echo "roadrunner.sh: $*" >&2; exit 2; }

# check_markers FILE: exactly one begin and one end marker, begin first.
check_markers() {
  for marker in begin end; do
    [ "$(grep -cx "<!-- generated:roadrunner:$marker -->" "$1")" -eq 1 ] || fail "need exactly one $marker marker in $1"
  done
  [ "$(grep -nx '<!-- generated:roadrunner:begin -->' "$1" | cut -d: -f1)" -lt "$(grep -nx '<!-- generated:roadrunner:end -->' "$1" | cut -d: -f1)" ] ||
    fail "the begin marker must come before the end marker in $1"
}

# splice SECTION FILE: prints FILE with the lines between the markers replaced by SECTION.
splice() {
  awk -v section="$1" '
    $0 == "<!-- generated:roadrunner:begin -->" { print; while ((getline line < section) > 0) print line; skip = 1; next }
    $0 == "<!-- generated:roadrunner:end -->" { skip = 0 }
    !skip { print }
  ' "$2"
}

# self_test: splice and check_markers on small fixtures.
self_test() {
  t=$(mktemp -d)
  # --test exits through exec or fail, so the main trap below is never set; this one cleans up.
  trap 'rm -rf "$t"' EXIT
  printf 'before\n<!-- generated:roadrunner:begin -->\nold\n<!-- generated:roadrunner:end -->\nafter\n' > "$t/notices.md"
  printf 'new 1\nnew 2\n' > "$t/section.md"
  check_markers "$t/notices.md"
  splice "$t/section.md" "$t/notices.md" > "$t/out.md"
  printf 'before\n<!-- generated:roadrunner:begin -->\nnew 1\nnew 2\n<!-- generated:roadrunner:end -->\nafter\n' | cmp -s - "$t/out.md" ||
    fail "self-test: splice output differs"
  printf '<!-- generated:roadrunner:end -->\n<!-- generated:roadrunner:begin -->\n' > "$t/reversed.md"
  printf '<!-- generated:roadrunner:begin -->\n<!-- generated:roadrunner:begin -->\n<!-- generated:roadrunner:end -->\n' > "$t/duplicate.md"
  printf '<!-- generated:roadrunner:begin -->\n' > "$t/missing.md"
  for bad in reversed duplicate missing; do
    if (check_markers "$t/$bad.md") 2>/dev/null; then fail "self-test: $bad markers accepted"; fi
  done
  rm -rf "$t"
  trap - EXIT
  echo "roadrunner.sh: self-test ok"
}

case "${1:-}" in
  --test)
    self_test
    exec docker run --rm -v "$(cd "$(dirname "$0")/go" && pwd):/src:ro" -v "$modcache_volume:/go/pkg/mod" -w /src "$golang_image" go test ./... ;;
  '') check=0 ;;
  --check) check=1 ;;
  *) fail "usage: $0 [--check|--test]" ;;
esac

root=$(cd "$(dirname "$0")/../.." && pwd)
dockerfile=$root/.docker/Dockerfile.roadrunner
notices=$root/THIRD_PARTY_NOTICES.md

image=$(sed -n 's/^FROM \(ghcr\.io\/roadrunner-server\/roadrunner:[^ @]*@sha256:[0-9a-f]\{64\}\) AS roadrunner$/\1/p' "$dockerfile")
[ "$(printf '%s\n' "$image" | grep -c .)" -eq 1 ] || fail "no single digest-pinned 'FROM ... AS roadrunner' line in $dockerfile"
tag=${image#*:}
tag=${tag%@*}
binary=$(sed -n 's/^COPY --from=roadrunner \([^ ]*\) .*/\1/p' "$dockerfile")
[ "$(printf '%s\n' "$binary" | grep -c .)" -eq 1 ] || fail "no single 'COPY --from=roadrunner' line in $dockerfile"
check_markers "$notices"

work=$(mktemp -d)
container=
trap 'rm -rf "$work"; [ -z "$container" ] || docker rm "$container" >/dev/null' EXIT
trap 'exit 130' INT TERM

container=$(docker create "$image")
docker cp -q "$container:$binary" "$work/rr"

docker run --rm \
  -v "$root/scripts/notices/go:/src:ro" \
  -v "$work:/work" \
  -v "$modcache_volume:/go/pkg/mod" \
  -w /src \
  "$golang_image" \
  go run . -binary /work/rr -exceptions /src/exceptions.json -version "v$tag" > "$work/section.md"

splice "$work/section.md" "$notices" > "$work/notices.md"

if [ "$check" -eq 1 ]; then
  diff -u "$notices" "$work/notices.md" || exit 1
else
  cat "$work/notices.md" > "$notices"
fi
