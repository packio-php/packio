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
// Logos and scans in license folders are not texts to reproduce.
const isImage = (name) => /\.(png|jpe?g|gif|svg|ico|webp|pdf)$/i.test(name);
const normalize = (text) => {
  text = text.replace(/\r\n?/g, "\n");
  return text.endsWith("\n") ? text : text + "\n";
};
const byPath = (a, b) => (a.path < b.path ? -1 : a.path > b.path ? 1 : 0);

// Every legal file in the package tree, sorted by path; nested node_modules are separate packages and are not entered.
// A file counts if its name or any folder above it is legal-named (LICENSES/MIT.txt); source code and images never do.
export async function collectLegalFiles(packageDir) {
  const files = [];
  async function walk(dir, inLegalFolder) {
    for (const entry of await readdir(dir, { withFileTypes: true })) {
      if (entry.name === "node_modules" || skipped(entry.name)) continue;
      const path = join(dir, entry.name);
      const legal = inLegalFolder || isLegal(entry.name);
      if (entry.isDirectory()) {
        await walk(path, legal);
        continue;
      }
      if (
        !entry.isFile() ||
        !legal ||
        isCode(entry.name) ||
        isImage(entry.name)
      ) {
        continue;
      }
      const data = await readFile(path);
      // UTF-16 or an unknown binary: fail rather than drop or garble a legal text.
      if (data.includes(0)) {
        throw new Error(
          `${relative(packageDir, path)} is not UTF-8 text; convert it or extend isImage`,
        );
      }
      files.push({
        path: relative(packageDir, path).split(sep).join("/"),
        text: normalize(data.toString("utf8")),
      });
    }
  }
  await walk(packageDir, false);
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

// ATX headings outside fenced code blocks, as {level, text}. Setext headings (=== or --- underlines) are not
// recognised; the notices and the supplement do not use them.
function headings(markdown) {
  const found = [];
  let fence = null;
  for (const line of markdown.split("\n")) {
    if (fence) {
      const close = line.match(/^ {0,3}(`{3,}|~{3,})\s*$/);
      if (
        close &&
        close[1][0] === fence[0] &&
        close[1].length >= fence.length
      ) {
        fence = null;
      }
      continue;
    }
    const open = line.match(/^ {0,3}(`{3,}|~{3,})/);
    if (open) {
      fence = open[1];
      continue;
    }
    const heading = line.match(
      /^ {0,3}(#{1,6})[ \t]+(.*?)(?:[ \t]+#+)?[ \t]*$/,
    );
    if (heading) found.push({ level: heading[1].length, text: heading[2] });
  }
  return found;
}

// GitHub adds -1, -2 to repeated anchors, which the links here do not; so every heading must have its own anchor.
function checkAnchors(markdown) {
  const seen = new Set();
  for (const { text } of headings(markdown)) {
    const id = anchor(text);
    if (seen.has(id)) {
      throw new Error(`"#${id}" is used by more than one heading`);
    }
    seen.add(id);
  }
}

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

  const unused = new Map();
  for (const exception of exceptions) {
    if (unused.has(exception.package)) {
      throw new Error(
        `exception for ${exception.package} is listed twice in scripts/notices/swagger-exceptions.json`,
      );
    }
    unused.set(exception.package, exception);
  }
  const supplementHeadings = new Set(
    headings(supplement ?? "")
      .filter(({ level }) => level === 3)
      .map(({ text }) => `### ${text}`),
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
          if (!supplementHeadings.has(ref)) {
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

  const output =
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
    (supplement ? `\n${supplement}` : "");
  checkAnchors(output);
  return output;
}

// Also reads the object form and the legacy `licenses` array.
export const licenseField = ({ license, licenses }) =>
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
export async function installedPackages(root) {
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

// Production entries whose lockfile `resolved` points outside registry.npmjs.org (git, other hosts, local paths).
// Dev entries are not installed with --omit=dev; an entry without `resolved` is fetched from the registry that
// npm ci is pinned to below.
export function nonRegistryPackages(lock) {
  if (!lock.packages) {
    throw new Error(
      "upstream package-lock.json has no packages map (lockfileVersion 1?)",
    );
  }
  return Object.entries(lock.packages)
    .filter(
      ([path, entry]) =>
        path !== "" &&
        !entry.dev &&
        entry.resolved !== undefined &&
        !entry.resolved.startsWith("https://registry.npmjs.org/"),
    )
    .map(([path, entry]) => `${path}: ${entry.resolved}`)
    .sort();
}

async function download(url, path) {
  const response = await fetch(url, {
    signal: AbortSignal.timeout(60_000),
  }).catch((error) => {
    throw new Error(`${url}: ${error.message}`, { cause: error });
  });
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
    const foreign = nonRegistryPackages(
      JSON.parse(await readFile(join(work, "package-lock.json"), "utf8")),
    );
    if (foreign.length > 0) {
      throw new Error(
        `upstream package-lock.json installs from outside the npm registry:\n${foreign.join("\n")}`,
      );
    }
    const npm = spawnSync(
      "npm",
      [
        "ci",
        "--registry=https://registry.npmjs.org/",
        "--omit=dev",
        "--ignore-scripts",
        "--no-audit",
        "--no-fund",
      ],
      {
        cwd: work,
        stdio: ["ignore", 2, 2],
        // No user or global .npmrc and no npm_config_* variables: a scoped registry there would beat --registry.
        env: {
          ...Object.fromEntries(
            Object.entries(process.env).filter(
              ([key]) => !key.toLowerCase().startsWith("npm_config_"),
            ),
          ),
          npm_config_userconfig: join(work, "no-user-npmrc"),
          npm_config_globalconfig: join(work, "no-global-npmrc"),
        },
      },
    );
    if (npm.status !== 0) {
      // work is removed below, so the message must not point at it.
      throw new Error(
        `npm ci failed (${npm.error?.message ?? npm.signal ?? `exit code ${npm.status}`}); see its output above`,
      );
    }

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
