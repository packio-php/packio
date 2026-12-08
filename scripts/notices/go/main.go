// Command notices prints the THIRD_PARTY_NOTICES.md sections for the Go modules linked into a binary.
// It must run under the Go version that built the binary, so the standard-library license matches.
package main

import (
	"bytes"
	"debug/buildinfo"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
)

func main() {
	binary := flag.String("binary", "", "Go binary to read build information from")
	exceptionsPath := flag.String("exceptions", "", "JSON file with texts for modules that ship none")
	version := flag.String("version", "", "main module version when the binary reports (devel)")
	flag.Parse()
	out, err := run(*binary, *exceptionsPath, *version)
	if err != nil {
		fmt.Fprintln(os.Stderr, "notices:", err)
		os.Exit(1)
	}
	fmt.Print(out)
}

func run(binary, exceptionsPath, version string) (string, error) {
	info, err := buildinfo.ReadFile(binary)
	if err != nil {
		return "", err
	}
	if info.GoVersion != runtime.Version() {
		return "", fmt.Errorf("binary built with %s, generator runs %s: use the golang image of the binary's version", info.GoVersion, runtime.Version())
	}
	if info.Main.Version == "" || info.Main.Version == "(devel)" {
		if version == "" {
			return "", errors.New("binary reports no main module version: pass -version")
		}
		info.Main.Version = version
	}
	var exc []Exception
	data, err := os.ReadFile(exceptionsPath)
	if err != nil {
		return "", err
	}
	if err := json.Unmarshal(data, &exc); err != nil {
		return "", fmt.Errorf("%s: %w", exceptionsPath, err)
	}

	modules, err := Modules(info)
	if err != nil {
		return "", err
	}
	dirs, err := download(modules)
	if err != nil {
		return "", err
	}
	files := map[Module][]LegalFile{}
	for _, m := range modules {
		if files[m], err = Collect(dirs[m]); err != nil {
			return "", err
		}
	}

	goroot, err := exec.Command("go", "env", "GOROOT").Output()
	if err != nil {
		return "", err
	}
	license, err := os.ReadFile(filepath.Join(strings.TrimSpace(string(goroot)), "LICENSE"))
	if err != nil {
		return "", err
	}
	files[Module{StdModule, info.GoVersion}] = []LegalFile{{Path: "LICENSE", Text: normalize(string(license))}}

	return Render(info, files, exc)
}

// download fetches the modules through the module proxy, checked against sum.golang.org, and returns their directories.
func download(modules []Module) (map[Module]string, error) {
	args := []string{"mod", "download", "-json"}
	for _, m := range modules {
		args = append(args, m.Path+"@"+m.Version)
	}
	cmd := exec.Command("go", args...)
	// Outside any module, so the command cannot touch this tool's go.mod.
	cmd.Dir = os.TempDir()
	// Only the checksum-verified module proxy: no direct VCS fetch and no private-module bypass. An empty value
	// falls back to the go env file, so GOENV=off is needed for the cleared ones to stay clear.
	cmd.Env = append(os.Environ(), "GOENV=off", "GOFLAGS=-mod=mod", "GOPROXY=https://proxy.golang.org", "GOPRIVATE=", "GONOPROXY=", "GONOSUMDB=", "GOINSECURE=", "GOSUMDB=sum.golang.org")
	cmd.Stderr = os.Stderr
	out, err := cmd.Output()
	dirs := map[Module]string{}
	var failures []string
	dec := json.NewDecoder(bytes.NewReader(out))
	for {
		var r struct{ Path, Version, Dir, Error string }
		if derr := dec.Decode(&r); derr == io.EOF {
			break
		} else if derr != nil {
			return nil, derr
		}
		if r.Error != "" {
			failures = append(failures, r.Error)
			continue
		}
		dirs[Module{r.Path, r.Version}] = r.Dir
	}
	if len(failures) > 0 {
		return nil, errors.New(strings.Join(failures, "\n"))
	}
	if err != nil {
		return nil, fmt.Errorf("go mod download: %w", err)
	}
	for _, m := range modules {
		if dirs[m] == "" {
			return nil, fmt.Errorf("go mod download returned no directory for %s@%s", m.Path, m.Version)
		}
	}
	return dirs, nil
}
