package main

import (
	"debug/buildinfo"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"runtime/debug"
	"slices"
	"strings"
)

// StdModule keys the Go standard-library license in the files map, as `go list` names the standard library.
const StdModule = "std"

type Module struct{ Path, Version string }

// LegalFile is a license or notice file; Path is relative to the module root, Text has "\n" line endings.
type LegalFile struct{ Path, Text string }

// Exception supplies the text for a module whose published source carries no legal file.
type Exception struct {
	Module  string `json:"module"`
	Version string `json:"version"`
	Text    string `json:"text"`
	Source  string `json:"source"`
}

var legalPrefixes = []string{"license", "licence", "copying", "copyright", "notice", "patents"}

// Collect returns every legal file in the module tree (legal-named file or folder, not code), sorted by path,
// skipping test and mock material.
func Collect(modDir string) ([]LegalFile, error) {
	var files []LegalFile
	err := filepath.WalkDir(modDir, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if p == modDir {
			return nil
		}
		if skipped(d.Name()) {
			if d.IsDir() {
				return filepath.SkipDir
			}
			return nil
		}
		if !d.Type().IsRegular() || isCode(d.Name()) {
			return nil
		}
		rel, err := filepath.Rel(modDir, p)
		if err != nil {
			return err
		}
		// A file counts if its name or any folder above it is legal-named (LICENSES/MIT.txt).
		if !slices.ContainsFunc(strings.Split(filepath.ToSlash(rel), "/"), isLegal) {
			return nil
		}
		data, err := os.ReadFile(p)
		if err != nil {
			return err
		}
		files = append(files, LegalFile{Path: filepath.ToSlash(rel), Text: normalize(string(data))})
		return nil
	})
	slices.SortFunc(files, func(a, b LegalFile) int { return strings.Compare(a.Path, b.Path) })
	return files, err
}

func skipped(name string) bool {
	name = strings.ToLower(name)
	return name == "testdata" || strings.Contains(name, "_test") || strings.HasPrefix(name, "mock")
}

func isLegal(name string) bool {
	name = strings.ToLower(name)
	for _, prefix := range legalPrefixes {
		if strings.HasPrefix(name, prefix) {
			return true
		}
	}
	return false
}

// Source code named after licenses (license.go, License.mjs) is not a legal text; same rule as swagger.mjs plus .go.
var codeFile = regexp.MustCompile(`(?i)\.([cm]?[jt]sx?|map|go)$`)

func isCode(name string) bool { return codeFile.MatchString(name) }

func normalize(text string) string {
	text = strings.ReplaceAll(strings.ReplaceAll(text, "\r\n", "\n"), "\r", "\n")
	if !strings.HasSuffix(text, "\n") {
		text += "\n"
	}
	return text
}

// Effective returns the module whose source is linked: the replacement if the build replaced it.
func Effective(m *debug.Module) Module {
	if m.Replace != nil {
		return Module{m.Replace.Path, m.Replace.Version}
	}
	return Module{m.Path, m.Version}
}

type origin struct{ module, version, file string }

type block struct {
	text    string
	origins []origin
}

// Render writes the "RoadRunner" and "RoadRunner: Go standard library and linked modules" sections.
// files must hold the main module, every effective dependency and StdModule at info.GoVersion.
func Render(info *buildinfo.BuildInfo, files map[Module][]LegalFile, exc []Exception) (string, error) {
	rr := Module{info.Main.Path, info.Main.Version}
	mainFiles := files[rr]
	if len(mainFiles) == 0 {
		return "", fmt.Errorf("no legal files in main module %s@%s", rr.Path, rr.Version)
	}
	std := files[Module{StdModule, info.GoVersion}]
	if len(std) == 0 {
		return "", fmt.Errorf("no Go %s standard-library license", info.GoVersion)
	}

	exceptions := map[Module]Exception{}
	for _, e := range exc {
		exceptions[Module{e.Module, e.Version}] = e
	}

	deps := slices.Clone(info.Deps)
	slices.SortFunc(deps, func(a, b *debug.Module) int { return strings.Compare(a.Path, b.Path) })

	var blocks []*block
	byText := map[string]*block{}
	var table strings.Builder
	for _, dep := range deps {
		mod := Effective(dep)
		legal := slices.Clone(files[mod])
		slices.SortFunc(legal, func(a, b LegalFile) int { return strings.Compare(a.Path, b.Path) })
		if e, ok := exceptions[mod]; ok {
			if len(legal) > 0 {
				return "", fmt.Errorf("exception for %s@%s is unused: the module has its own legal files", mod.Path, mod.Version)
			}
			legal = []LegalFile{{Path: e.Source, Text: normalize(e.Text)}}
			delete(exceptions, mod)
		}
		if len(legal) == 0 {
			return "", fmt.Errorf("no legal files in module %s@%s; add the upstream text to exceptions.json", mod.Path, mod.Version)
		}
		var ids []string
		for _, f := range legal {
			b, ok := byText[f.Text]
			if !ok {
				b = &block{text: f.Text}
				byText[f.Text] = b
				blocks = append(blocks, b)
			}
			b.origins = append(b.origins, origin{mod.Path, mod.Version, f.Path})
			if id := blockID(slices.Index(blocks, b)); !slices.Contains(ids, id) {
				ids = append(ids, id)
			}
		}
		name := "`" + dep.Path + "`"
		if dep.Replace != nil {
			name += " => `" + mod.Path + "`"
		}
		links := make([]string, len(ids))
		for i, id := range ids {
			links[i] = fmt.Sprintf("[%s](#%s)", id, strings.ToLower(id))
		}
		fmt.Fprintf(&table, "| %s | %s | %s |\n", name, mod.Version, strings.Join(links, ", "))
	}
	for mod := range exceptions {
		return "", fmt.Errorf("exception for %s@%s is unused: the module is not in the binary", mod.Path, mod.Version)
	}

	goVersion := strings.TrimPrefix(info.GoVersion, "go")
	repo := "https://" + regexp.MustCompile(`/v[0-9]+$`).ReplaceAllString(rr.Path, "")
	var out strings.Builder
	fmt.Fprintf(&out, "## RoadRunner\n\n")
	fmt.Fprintf(&out, "RoadRunner %s binary is included unmodified. Source: [%s, tag %s](%s/tree/%s).\n",
		rr.Version, strings.TrimPrefix(repo, "https://github.com/"), rr.Version, repo, rr.Version)
	for _, f := range mainFiles {
		fmt.Fprintf(&out, "\n`%s`:\n\n%s", f.Path, fence(f.Text))
	}
	fmt.Fprintf(&out, "\n## RoadRunner: Go standard library and linked modules\n\n")
	fmt.Fprintf(&out, "The RoadRunner binary above is copied unmodified from the digest-pinned upstream image.\n"+
		"It reports Go %s; the modules below are listed from its embedded build information,\n"+
		"and their legal files are taken from the published module source. Identical texts\n"+
		"are reproduced once, with every originating module and file listed under them. Some\n"+
		"modules include legal material for optional components; retaining that material does\n"+
		"not assert that every optional component is linked or that its name or logo is used.\n", goVersion)
	fmt.Fprintf(&out, "\n### Go %s standard-library license\n", goVersion)
	for _, f := range std {
		fmt.Fprintf(&out, "\n%s", fence(f.Text))
	}
	fmt.Fprintf(&out, "\n### Modules\n\n| Module | Version | Texts |\n| --- | --- | --- |\n%s", table.String())
	for i, b := range blocks {
		fmt.Fprintf(&out, "\n### %s\n\n", blockID(i))
		for _, o := range b.origins {
			if strings.Contains(o.file, "://") {
				fmt.Fprintf(&out, "- `%s` %s: %s\n", o.module, o.version, o.file)
			} else {
				fmt.Fprintf(&out, "- `%s` %s: `%s`\n", o.module, o.version, o.file)
			}
		}
		fmt.Fprintf(&out, "\n%s", fence(b.text))
	}
	return out.String(), nil
}

func blockID(i int) string { return fmt.Sprintf("G%03d", i+1) }

// fence wraps text in a code block whose fence is longer than any backtick run inside it.
func fence(text string) string {
	longest := 0
	for _, run := range regexp.MustCompile("`+").FindAllString(text, -1) {
		longest = max(longest, len(run))
	}
	marks := strings.Repeat("`", max(3, longest+1))
	return marks + "text\n" + text + marks + "\n"
}
