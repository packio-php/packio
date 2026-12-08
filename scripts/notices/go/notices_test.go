package main

import (
	"debug/buildinfo"
	"os"
	"path/filepath"
	"runtime/debug"
	"strconv"
	"strings"
	"testing"
)

const mit = "MIT License\n\nCopyright (c) Example\n"

func writeFiles(t *testing.T, files map[string]string) string {
	t.Helper()
	dir := t.TempDir()
	for name, text := range files {
		path := filepath.Join(dir, filepath.FromSlash(name))
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte(text), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	return dir
}

func paths(files []LegalFile) []string {
	var out []string
	for _, f := range files {
		out = append(out, f.Path)
	}
	return out
}

func TestCollectFindsNestedLicenses(t *testing.T) {
	dir := writeFiles(t, map[string]string{
		"a/LICENSE":       mit,
		"a/s2/LICENSE":    "BSD\r\nline\r\n",
		"a/s2/code.go":    "package s2",
		"NOTICE.txt":      "notice",
		"Licence.md":      "licence",
		"x/COPYING":       "copying",
		"x/PATENTS":       "patents",
		"x/copyright":     "copyright",
		"x/notlicense.md": "no",
	})
	files, err := Collect(dir)
	if err != nil {
		t.Fatal(err)
	}
	got := strings.Join(paths(files), ",")
	want := "Licence.md,NOTICE.txt,a/LICENSE,a/s2/LICENSE,x/COPYING,x/PATENTS,x/copyright"
	if got != want {
		t.Fatalf("got %s, want %s", got, want)
	}
	if files[3].Text != "BSD\nline\n" {
		t.Fatalf("line endings not normalized: %q", files[3].Text)
	}
	// A missing final newline must not split otherwise identical texts.
	if files[1].Text != "notice\n" {
		t.Fatalf("final newline not added: %q", files[1].Text)
	}
}

func TestSkipsTestPaths(t *testing.T) {
	dir := writeFiles(t, map[string]string{
		"testdata/LICENSE":     mit,
		"x/testdata/y/LICENSE": mit,
		"mockgen/x/LICENSE":    mit,
		"foo_test/LICENSE":     mit,
		"bar/LICENSE_test.txt": mit,
		"bar/LICENSE":          mit,
	})
	files, err := Collect(dir)
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(paths(files), ","); got != "bar/LICENSE" {
		t.Fatalf("got %s", got)
	}
}

func info(deps ...*debug.Module) *buildinfo.BuildInfo {
	return &buildinfo.BuildInfo{
		GoVersion: "go1.26.4",
		Main:      debug.Module{Path: "example.com/rr/v2025", Version: "v2025.1.15"},
		Deps:      deps,
	}
}

func baseFiles() map[Module][]LegalFile {
	return map[Module][]LegalFile{
		{Path: StdModule, Version: "go1.26.4"}:                {{Path: "LICENSE", Text: "Go license\n"}},
		{Path: "example.com/rr/v2025", Version: "v2025.1.15"}: {{Path: "LICENSE", Text: "RR license\n"}},
	}
}

func TestDedupesIdenticalTexts(t *testing.T) {
	files := baseFiles()
	files[Module{"example.com/a", "v1.0.0"}] = []LegalFile{{Path: "LICENSE", Text: mit}}
	files[Module{"example.com/b", "v2.0.0"}] = []LegalFile{{Path: "LICENSE.txt", Text: mit}}
	out, err := Render(info(
		&debug.Module{Path: "example.com/a", Version: "v1.0.0"},
		&debug.Module{Path: "example.com/b", Version: "v2.0.0"},
	), files, nil)
	if err != nil {
		t.Fatal(err)
	}
	if n := strings.Count(out, "Copyright (c) Example"); n != 1 {
		t.Fatalf("MIT text rendered %d times:\n%s", n, out)
	}
	for _, want := range []string{
		"### G001",
		"- `example.com/a` v1.0.0: `LICENSE`",
		"- `example.com/b` v2.0.0: `LICENSE.txt`",
		"| `example.com/a` | v1.0.0 | [G001](#g001) |",
		"| `example.com/b` | v2.0.0 | [G001](#g001) |",
		"RR license",
		"Go license",
		"### Go 1.26.4 standard-library license",
	} {
		if !strings.Contains(out, want) {
			t.Fatalf("output lacks %q:\n%s", want, out)
		}
	}
	if strings.Contains(out, "### G002") {
		t.Fatalf("duplicate block:\n%s", out)
	}
}

func TestMissingLicenseFails(t *testing.T) {
	_, err := Render(info(&debug.Module{Path: "example.com/nolicense", Version: "v1.0.0"}), baseFiles(), nil)
	if err == nil || !strings.Contains(err.Error(), "example.com/nolicense") {
		t.Fatalf("want error naming the module, got %v", err)
	}
}

func TestExceptionSuppliesMissingLicense(t *testing.T) {
	exc := []Exception{{Module: "example.com/nolicense", Version: "v1.0.0", Text: "Granted\n", Source: "https://example.com/LICENSE", Note: "n"}}
	out, err := Render(info(&debug.Module{Path: "example.com/nolicense", Version: "v1.0.0"}), baseFiles(), exc)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out, "Granted") || !strings.Contains(out, "- `example.com/nolicense` v1.0.0: https://example.com/LICENSE") {
		t.Fatalf("exception not rendered:\n%s", out)
	}
}

func TestUnusedExceptionFails(t *testing.T) {
	files := baseFiles()
	files[Module{"example.com/a", "v1.0.0"}] = []LegalFile{{Path: "LICENSE", Text: mit}}
	for _, exc := range []Exception{
		{Module: "example.com/absent", Version: "v1.0.0", Text: "x", Source: "https://example.com", Note: "n"},
		// A module that ships its own license needs no exception either.
		{Module: "example.com/a", Version: "v1.0.0", Text: "x", Source: "https://example.com", Note: "n"},
	} {
		_, err := Render(info(&debug.Module{Path: "example.com/a", Version: "v1.0.0"}), files, []Exception{exc})
		if err == nil || !strings.Contains(err.Error(), exc.Module) {
			t.Fatalf("want error naming %s, got %v", exc.Module, err)
		}
	}
}

func TestReplacedModuleUsesReplacement(t *testing.T) {
	files := baseFiles()
	files[Module{"example.com/fork", "v1.1.0"}] = []LegalFile{{Path: "LICENSE", Text: mit}}
	out, err := Render(info(&debug.Module{
		Path: "example.com/a", Version: "v1.0.0",
		Replace: &debug.Module{Path: "example.com/fork", Version: "v1.1.0"},
	}), files, nil)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out, "| `example.com/a` => `example.com/fork` | v1.1.0 | [G001](#g001) |") {
		t.Fatalf("replacement not rendered:\n%s", out)
	}
}

func TestRenderIsDeterministic(t *testing.T) {
	a := &debug.Module{Path: "example.com/a", Version: "v1.0.0"}
	b := &debug.Module{Path: "example.com/b", Version: "v1.0.0"}
	files := func() map[Module][]LegalFile {
		f := baseFiles()
		f[Module{"example.com/a", "v1.0.0"}] = []LegalFile{{Path: "NOTICE", Text: "a notice\n"}, {Path: "LICENSE", Text: mit}}
		f[Module{"example.com/b", "v1.0.0"}] = []LegalFile{{Path: "LICENSE", Text: "b license\n"}}
		return f
	}
	first, err := Render(info(a, b), files(), nil)
	if err != nil {
		t.Fatal(err)
	}
	second, err := Render(info(b, a), files(), nil)
	if err != nil {
		t.Fatal(err)
	}
	if first != second {
		t.Fatalf("output depends on input order:\n%s\n---\n%s", first, second)
	}
}

func TestFenceOutlastsBackticksInText(t *testing.T) {
	files := baseFiles()
	files[Module{"example.com/a", "v1.0.0"}] = []LegalFile{{Path: "LICENSE", Text: "see ```code```\n"}}
	out, err := Render(info(&debug.Module{Path: "example.com/a", Version: "v1.0.0"}), files, nil)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out, "````text\nsee ```code```\n````\n") {
		t.Fatalf("fence not lengthened:\n%s", out)
	}
}

func TestCollectFindsFilesInLicensesFolder(t *testing.T) {
	dir := writeFiles(t, map[string]string{
		"a/LICENSES/MIT.txt":        mit,
		"licenses/Apache-2.0.txt":   "apache",
		"a/LICENSES/sub/BSD.txt":    "bsd",
		"a/other/MIT.txt":           mit,
		"licenses/testdata/Old.txt": "skipped",
	})
	files, err := Collect(dir)
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(paths(files), ","); got != "a/LICENSES/MIT.txt,a/LICENSES/sub/BSD.txt,licenses/Apache-2.0.txt" {
		t.Fatalf("got %s", got)
	}
}

func TestCollectSkipsCode(t *testing.T) {
	dir := writeFiles(t, map[string]string{
		"license.go":          "package x",
		"license/check.go":    "package license",
		"license/index.cjs":   "x",
		"License.mjs":         "x",
		"license.js.map":      "x",
		"licenses/types.d.ts": "x",
		"LICENSE.txt":         mit,
	})
	files, err := Collect(dir)
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(paths(files), ","); got != "LICENSE.txt" {
		t.Fatalf("got %s", got)
	}
}

func TestExceptionNoteIsRendered(t *testing.T) {
	exc := []Exception{{Module: "example.com/nolicense", Version: "v1.0.0", Text: "Granted\n", Source: "https://example.com/LICENSE", Note: "The archive omits the file."}}
	out, err := Render(info(&debug.Module{Path: "example.com/nolicense", Version: "v1.0.0"}), baseFiles(), exc)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out, "- `example.com/nolicense` v1.0.0: https://example.com/LICENSE\n  - The archive omits the file.\n") {
		t.Fatalf("note not rendered under the origin:\n%s", out)
	}
}

func TestExceptionWithoutNoteFails(t *testing.T) {
	exc := []Exception{{Module: "example.com/nolicense", Version: "v1.0.0", Text: "Granted\n", Source: "https://example.com/LICENSE"}}
	_, err := Render(info(&debug.Module{Path: "example.com/nolicense", Version: "v1.0.0"}), baseFiles(), exc)
	if err == nil || !strings.Contains(err.Error(), "note") {
		t.Fatalf("want error about the missing note, got %v", err)
	}
}

func TestAllUnusedExceptionsAreNamedInOrder(t *testing.T) {
	exc := []Exception{
		{Module: "example.com/z", Version: "v1.0.0", Text: "x", Source: "https://example.com", Note: "n"},
		{Module: "example.com/m", Version: "v1.0.0", Text: "x", Source: "https://example.com", Note: "n"},
	}
	_, err := Render(info(), baseFiles(), exc)
	if err == nil || !strings.Contains(err.Error(), "example.com/m@v1.0.0 (not in the binary), example.com/z@v1.0.0 (not in the binary)") {
		t.Fatalf("want both modules sorted, got %v", err)
	}
}

func TestBlocksAreNumberedByText(t *testing.T) {
	files := baseFiles()
	files[Module{"example.com/a", "v1.0.0"}] = []LegalFile{{Path: "LICENSE", Text: "zeta\n"}}
	files[Module{"example.com/b", "v1.0.0"}] = []LegalFile{{Path: "LICENSE", Text: "alpha\n"}}
	out, err := Render(info(
		&debug.Module{Path: "example.com/a", Version: "v1.0.0"},
		&debug.Module{Path: "example.com/b", Version: "v1.0.0"},
	), files, nil)
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{
		"| `example.com/a` | v1.0.0 | [G002](#g002) |",
		"| `example.com/b` | v1.0.0 | [G001](#g001) |",
		"### G001\n\n- `example.com/b` v1.0.0: `LICENSE`\n\n```text\nalpha\n",
	} {
		if !strings.Contains(out, want) {
			t.Fatalf("missing %q in:\n%s", want, out)
		}
	}
}

func TestCollectIgnoresGoPackageNamedLicense(t *testing.T) {
	dir := writeFiles(t, map[string]string{
		"license/check.go":    "package license",
		"license/README.md":   "docs",
		"license/spdx.json":   "{}",
		"license/LICENSE":     mit,
		"LICENSES/MIT.txt":    mit,
		"notice/sub/data.txt": "data",
		"notice/notice.go":    "package notice",
	})
	files, err := Collect(dir)
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(paths(files), ","); got != "LICENSES/MIT.txt,license/LICENSE" {
		t.Fatalf("got %s", got)
	}
}

func TestModulesRejectsLocalReplacement(t *testing.T) {
	_, err := Modules(info(&debug.Module{
		Path: "example.com/a", Version: "v1.0.0",
		Replace: &debug.Module{Path: "../a"},
	}))
	if err == nil || !strings.Contains(err.Error(), "example.com/a is replaced by local directory ../a") {
		t.Fatalf("want error naming the local replacement, got %v", err)
	}
}

// fakeGo puts a "go" on PATH that prints out and exits with code.
func fakeGo(t *testing.T, out string, code int) {
	t.Helper()
	dir := writeFiles(t, map[string]string{"out.json": out})
	script := "#!/bin/sh\ncat '" + filepath.Join(dir, "out.json") + "'\nexit " + strconv.Itoa(code) + "\n"
	if err := os.WriteFile(filepath.Join(dir, "go"), []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", dir+string(os.PathListSeparator)+os.Getenv("PATH"))
}

func TestDownloadReturnsDirectories(t *testing.T) {
	fakeGo(t, `{"Path":"example.com/a","Version":"v1.0.0","Dir":"/mod/a"}
{"Path":"example.com/b","Version":"v2.0.0","Dir":"/mod/b"}`, 0)
	dirs, err := download([]Module{{"example.com/a", "v1.0.0"}, {"example.com/b", "v2.0.0"}})
	if err != nil {
		t.Fatal(err)
	}
	if dirs[Module{"example.com/a", "v1.0.0"}] != "/mod/a" || dirs[Module{"example.com/b", "v2.0.0"}] != "/mod/b" {
		t.Fatalf("got %v", dirs)
	}
}

func TestDownloadReportsEveryFailure(t *testing.T) {
	fakeGo(t, `{"Path":"example.com/a","Version":"v1.0.0","Error":"a: not found"}
{"Path":"example.com/b","Version":"v2.0.0","Error":"b: checksum mismatch"}`, 1)
	_, err := download([]Module{{"example.com/a", "v1.0.0"}, {"example.com/b", "v2.0.0"}})
	if err == nil || !strings.Contains(err.Error(), "a: not found\nb: checksum mismatch") {
		t.Fatalf("want both failures, got %v", err)
	}
}

func TestDownloadFailsOnMissingDirectory(t *testing.T) {
	fakeGo(t, `{"Path":"example.com/a","Version":"v1.0.0","Dir":"/mod/a"}`, 0)
	_, err := download([]Module{{"example.com/a", "v1.0.0"}, {"example.com/b", "v2.0.0"}})
	if err == nil || !strings.Contains(err.Error(), "example.com/b@v2.0.0") {
		t.Fatalf("want error naming the missing module, got %v", err)
	}
}

func TestBothKindsOfUnusedExceptionsAreNamed(t *testing.T) {
	files := baseFiles()
	files[Module{"example.com/a", "v1.0.0"}] = []LegalFile{{Path: "LICENSE", Text: mit}}
	exc := []Exception{
		{Module: "example.com/a", Version: "v1.0.0", Text: "x", Source: "https://example.com", Note: "n"},
		{Module: "example.com/absent", Version: "v1.0.0", Text: "x", Source: "https://example.com", Note: "n"},
	}
	_, err := Render(info(&debug.Module{Path: "example.com/a", Version: "v1.0.0"}), files, exc)
	want := "example.com/a@v1.0.0 (has its own legal files), example.com/absent@v1.0.0 (not in the binary)"
	if err == nil || !strings.Contains(err.Error(), want) {
		t.Fatalf("want %q, got %v", want, err)
	}
}

func TestRowLinksFollowBlockOrder(t *testing.T) {
	files := baseFiles()
	files[Module{"example.com/a", "v1.0.0"}] = []LegalFile{{Path: "A_LICENSE", Text: "zeta\n"}, {Path: "B_NOTICE", Text: "alpha\n"}}
	out, err := Render(info(&debug.Module{Path: "example.com/a", Version: "v1.0.0"}), files, nil)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(out, "| `example.com/a` | v1.0.0 | [G001](#g001), [G002](#g002) |") {
		t.Fatalf("links not in block order:\n%s", out)
	}
}

func TestDownloadUsesOnlyTheModuleProxy(t *testing.T) {
	dir := t.TempDir()
	script := "#!/bin/sh\nprintf '{\"Path\":\"example.com/a\",\"Version\":\"v1.0.0\",\"Dir\":\"%s,%s,%s,%s,%s,%s,%s\"}' " +
		"\"$GOPROXY\" \"$GOPRIVATE\" \"$GONOPROXY\" \"$GONOSUMDB\" \"$GOINSECURE\" \"$GOSUMDB\" \"$GOENV\"\n"
	if err := os.WriteFile(filepath.Join(dir, "go"), []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", dir+string(os.PathListSeparator)+os.Getenv("PATH"))
	t.Setenv("GOPRIVATE", "example.com/*")
	t.Setenv("GOPROXY", "https://proxy.golang.org,direct")
	t.Setenv("GOSUMDB", "off")
	dirs, err := download([]Module{{"example.com/a", "v1.0.0"}})
	if err != nil {
		t.Fatal(err)
	}
	if got := dirs[Module{"example.com/a", "v1.0.0"}]; got != "https://proxy.golang.org,,,,,sum.golang.org,off" {
		t.Fatalf("download environment: got %q", got)
	}
}
