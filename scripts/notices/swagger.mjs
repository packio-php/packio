// Regenerates public/api-doc/assets/THIRD_PARTY_NOTICES.md for the swagger-ui-dist version in package-lock.json
// from the production dependency tree of the upstream swagger-ui release, plus swagger-supplement.md.
// Usage (from the repository root): node scripts/notices/swagger.mjs [--check]
// --check prints a diff and exits 1 when the file is out of date. Needs npm and network.
import { spawnSync } from "node:child_process";
import { mkdtemp, readdir, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, join, relative, sep } from "node:path";
import { fileURLToPath } from "node:url";

const legalPrefixes = [
  "license",
  "licence",
  "copying",
  "copyright",
  "notice",
  "patents",
];
const notices = "public/api-doc/assets/THIRD_PARTY_NOTICES.md";
const here = dirname(fileURLToPath(import.meta.url));
const supplementFile = join(here, "swagger-supplement.md");
const exceptionsFile = join(here, "swagger-exceptions.json");

// Same rules as scripts/notices/go/notices.go (skipped, isLegal, isCode, normalize; Go also treats .go as code).
const skipped = (name) => {
  name = name.toLowerCase();
  return (
    name === "testdata" || name.includes("_test") || name.startsWith("mock")
  );
};
const isLegal = (name) =>
  legalPrefixes.some((prefix) => name.toLowerCase().startsWith(prefix));
// npm packages ship code named after licenses (apidom `License.mjs`, `license/index.cjs`): not legal texts.
const isCode = (name) => /\.([cm]?[jt]sx?|map)$/i.test(name);
const normalize = (text) => {
  text = text.replace(/\r\n?/g, "\n");
  return text.endsWith("\n") ? text : text + "\n";
};
const byPath = (a, b) => (a.path < b.path ? -1 : a.path > b.path ? 1 : 0);

// Every legal file in the package tree, sorted by path; nested node_modules are separate packages.
// A file counts if its name or any folder above it is legal-named (LICENSES/MIT.txt); source code never does.
export async function collectLegalFiles(packageDir) {
  const files = [];
  for (const entry of await readdir(packageDir, {
    recursive: true,
    withFileTypes: true,
  })) {
    const path = relative(packageDir, join(entry.parentPath, entry.name));
    const parts = path.split(sep);
    if (
      !entry.isFile() ||
      !parts.some(isLegal) ||
      isCode(entry.name) ||
      parts.includes("node_modules") ||
      parts.some(skipped)
    ) {
      continue;
    }
    files.push({
      path: parts.join("/"),
      text: normalize(await readFile(join(packageDir, path), "utf8")),
    });
  }
  return files.sort(byPath);
}

function fence(text) {
  const longest = Math.max(
    0,
    ...(text.match(/`+/g) ?? []).map((run) => run.length),
  );
  const marks = "`".repeat(Math.max(3, longest + 1));
  return `${marks}text\n${text}${marks}\n`;
}

const compare = (a, b) =>
  a.name < b.name
    ? -1
    : a.name > b.name
      ? 1
      : a.version < b.version
        ? -1
        : a.version > b.version
          ? 1
          : 0;

// GitHub's heading anchor: lowercase, punctuation dropped, spaces to dashes.
const anchor = (heading) =>
  heading
    .trim()
    .toLowerCase()
    .replace(/[^\p{L}\p{N}\s_-]/gu, "")
    .replace(/\s/g, "-");

// packages: [{name, version, license, files: [{path, text}]}]; supplement is appended as is.
// exceptions: [{package: "name@version", texts: ["name@version:path" | "### supplement heading"], reason}]
// cover the packages that ship no legal file; each must be used.
export function render({ version, packages, supplement, exceptions = [] }) {
  const sorted = [...packages].sort(compare);
  const blocks = [];
  const byText = new Map();
  const byOrigin = new Map();
  for (const pkg of sorted) {
    for (const file of [...pkg.files].sort(byPath)) {
      let block = byText.get(file.text);
      if (!block) {
        block = {
          id: `S${String(blocks.length + 1).padStart(3, "0")}`,
          text: file.text,
          origins: [],
        };
        byText.set(file.text, block);
        blocks.push(block);
      }
      block.origins.push(
        `- \`${pkg.name}\` ${pkg.version}: \`${file.path}\`\n`,
      );
      byOrigin.set(`${pkg.name}@${pkg.version}:${file.path}`, block);
    }
  }

  const unused = new Map(exceptions.map((e) => [e.package, e]));
  const headings = new Set(
    (supplement ?? "").split("\n").filter((line) => line.startsWith("### ")),
  );
  const rows = sorted.map((pkg) => {
    const key = `${pkg.name}@${pkg.version}`;
    const exception = unused.get(key);
    unused.delete(key);
    const links = [];
    const add = (link) => links.includes(link) || links.push(link);
    if (pkg.files.length > 0) {
      if (exception) {
        throw new Error(
          `exception for ${key} is unused: the package has its own legal files`,
        );
      }
      for (const file of [...pkg.files].sort(byPath)) {
        const { id } = byText.get(file.text);
        add(`[${id}](#${id.toLowerCase()})`);
      }
    } else if (!exception) {
      throw new Error(
        `${key} has no legal file; add the text that covers it to scripts/notices/swagger-exceptions.json`,
      );
    } else {
      if (!exception.texts?.length || !exception.reason) {
        throw new Error(`exception for ${key} needs texts and a reason`);
      }
      for (const ref of exception.texts) {
        if (ref.startsWith("### ")) {
          if (!headings.has(ref)) {
            throw new Error(
              `exception for ${key}: no "${ref}" in the supplement`,
            );
          }
          add(
            `[${ref.slice(4).replaceAll("`", "")}](#${anchor(ref.slice(4))})`,
          );
        } else {
          const block = byOrigin.get(ref);
          if (!block) {
            throw new Error(`exception for ${key}: no generated text ${ref}`);
          }
          add(`[${block.id}](#${block.id.toLowerCase()})`);
        }
      }
    }
    return `| \`${pkg.name}\` | ${pkg.version} | ${pkg.license ?? ""} | ${links.join(", ")} |\n`;
  });
  for (const key of unused.keys()) {
    throw new Error(
      `exception for ${key} is unused: the package is not in the tree`,
    );
  }

  return (
    "# Third-party notices for Swagger UI assets\n\n" +
    `Applies to the distributed Swagger UI ${version} assets:\n\n` +
    "- `swagger-ui-bundle.js`\n- `swagger-ui-standalone-preset.js`\n\n" +
    `The packages below are Swagger UI ${version} and its production dependency tree, installed from the\n` +
    `upstream \`package-lock.json\` at tag \`v${version}\`. The tree is wider than what the bundles contain; retaining\n` +
    "a text does not assert that every listed package or license applies to the emitted bytes. Legal files are\n" +
    "taken from each installed package; identical texts are reproduced once, with every originating package and\n" +
    "file listed under them. Code embedded from outside this tree is attributed after the package texts.\n\n" +
    "## Packages\n\n| Package | Version | License | Texts |\n| --- | --- | --- | --- |\n" +
    rows.join("") +
    "\n## License texts\n" +
    blocks
      .map(
        (block) =>
          `\n### ${block.id}\n\n${block.origins.join("")}\n${fence(block.text)}`,
      )
      .join("") +
    (supplement ? `\n${supplement}` : "")
  );
}

// Also reads the object form and the legacy `licenses` array.
const licenseField = ({ license, licenses }) =>
  typeof license === "string"
    ? license
    : (license?.type ?? licenses?.map((entry) => entry.type).join(" OR "));

async function readPackage(dir) {
  const manifest = JSON.parse(
    await readFile(join(dir, "package.json"), "utf8"),
  );
  return {
    name: manifest.name,
    version: manifest.version,
    license: licenseField(manifest),
    files: await collectLegalFiles(dir),
  };
}

// Every package under node_modules, nested ones included, once per name and version.
async function installedPackages(root) {
  const found = new Map();
  async function walk(modules) {
    let entries;
    try {
      entries = await readdir(modules, { withFileTypes: true });
    } catch (error) {
      if (error.code === "ENOENT") return;
      throw error;
    }
    for (const entry of entries) {
      if (!entry.isDirectory() || entry.name.startsWith(".")) continue;
      const dirs = entry.name.startsWith("@")
        ? (await readdir(join(modules, entry.name), { withFileTypes: true }))
            .filter((scoped) => scoped.isDirectory())
            .map((scoped) => join(modules, entry.name, scoped.name))
        : [join(modules, entry.name)];
      for (const dir of dirs) {
        const pkg = await readPackage(dir);
        found.set(`${pkg.name}@${pkg.version}`, pkg);
        await walk(join(dir, "node_modules"));
      }
    }
  }
  await walk(join(root, "node_modules"));
  return [...found.values()];
}

async function download(url, path) {
  const response = await fetch(url);
  if (!response.ok) throw new Error(`${url}: HTTP ${response.status}`);
  await writeFile(path, Buffer.from(await response.arrayBuffer()));
}

async function main(args) {
  if (args.length > 1 || (args.length === 1 && args[0] !== "--check")) {
    throw new Error("usage: node scripts/notices/swagger.mjs [--check]");
  }
  const check = args[0] === "--check";
  const lock = JSON.parse(await readFile("package-lock.json", "utf8"));
  const version = lock.packages?.["node_modules/swagger-ui-dist"]?.version;
  if (!version) throw new Error("no swagger-ui-dist in package-lock.json");
  const current = await readFile(notices, "utf8").catch((error) =>
    error.code === "ENOENT" ? "" : Promise.reject(error),
  );

  // Fails before any download, so a version bump without regeneration is caught offline.
  if (
    check &&
    !current
      .split("\n")
      .includes(`Applies to the distributed Swagger UI ${version} assets:`)
  ) {
    console.error(
      `${notices} does not describe swagger-ui-dist ${version}; run npm run notices:swagger`,
    );
    return 1;
  }

  const work = await mkdtemp(join(tmpdir(), "swagger-notices-"));
  try {
    const base = `https://raw.githubusercontent.com/swagger-api/swagger-ui/v${version}/`;
    for (const file of [
      "package.json",
      "package-lock.json",
      "LICENSE",
      "NOTICE",
    ]) {
      await download(base + file, join(work, file));
    }
    const npm = spawnSync(
      "npm",
      ["ci", "--omit=dev", "--ignore-scripts", "--no-audit", "--no-fund"],
      {
        cwd: work,
        stdio: ["ignore", 2, 2],
      },
    );
    if (npm.status !== 0) throw new Error(`npm ci failed in ${work}`);

    const root = await readPackage(work);
    if (root.name !== "swagger-ui" || root.version !== version) {
      throw new Error(
        `upstream package.json is ${root.name}@${root.version}, expected swagger-ui@${version}`,
      );
    }
    const output = render({
      version,
      packages: [root, ...(await installedPackages(work))],
      supplement: await readFile(supplementFile, "utf8"),
      exceptions: JSON.parse(await readFile(exceptionsFile, "utf8")),
    });
    if (!check) {
      await writeFile(notices, output);
      return 0;
    }
    if (output === current) return 0;
    await writeFile(join(work, "notices.md"), output);
    spawnSync("diff", ["-u", notices, join(work, "notices.md")], {
      stdio: "inherit",
    });
    return 1;
  } finally {
    await rm(work, { recursive: true, force: true });
  }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  main(process.argv.slice(2)).then(
    (code) => (process.exitCode = code),
    (error) => {
      console.error(`swagger.mjs: ${error.message}`);
      process.exitCode = 2;
    },
  );
}
