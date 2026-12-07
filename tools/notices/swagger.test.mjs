import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { after, test } from "node:test";
import { fileURLToPath } from "node:url";
import { collectLegalFiles, render } from "./swagger.mjs";

const script = join(dirname(fileURLToPath(import.meta.url)), "swagger.mjs");
const mit = "MIT License\n\nCopyright (c) Example\n";
const dirs = [];
after(() =>
  dirs.forEach((dir) => rmSync(dir, { recursive: true, force: true })),
);

function writeTree(files) {
  const dir = mkdtempSync(join(tmpdir(), "swagger-notices-test-"));
  dirs.push(dir);
  for (const [name, text] of Object.entries(files)) {
    mkdirSync(dirname(join(dir, name)), { recursive: true });
    writeFileSync(join(dir, name), text);
  }
  return dir;
}

test("finds nested license files", async () => {
  const dir = writeTree({
    LICENSE: mit,
    "LICENSES/Apache-2.0.txt": "Apache\r\n",
    "src/license_header": "/*! header */",
    "lib/deep/NOTICE.md": "notice\n",
    Copying: "copying\n",
    "README.md": "readme\n",
    "src/elements/License.mjs": "class License {}\n",
    "src/visitors/license/index.cjs": "module.exports = {};\n",
    "node_modules/inner/LICENSE": "belongs to another package\n",
  });
  assert.deepEqual(await collectLegalFiles(dir), [
    { path: "Copying", text: "copying\n" },
    { path: "LICENSE", text: mit },
    { path: "LICENSES/Apache-2.0.txt", text: "Apache\n" },
    { path: "lib/deep/NOTICE.md", text: "notice\n" },
    { path: "src/license_header", text: "/*! header */\n" },
  ]);
});

test("skips test paths", async () => {
  const dir = writeTree({
    LICENSE: mit,
    "testdata/LICENSE": "x\n",
    "pkg_test/LICENSE": "x\n",
    "mocks/LICENSE": "x\n",
    "lib/license_test.txt": "x\n",
    "lib/MockLicense/LICENSE": "x\n",
  });
  assert.deepEqual(
    (await collectLegalFiles(dir)).map((file) => file.path),
    ["LICENSE"],
  );
});

const packages = [
  {
    name: "b-pkg",
    version: "2.0.0",
    license: "MIT",
    files: [{ path: "LICENSE", text: mit }],
  },
  {
    name: "a-pkg",
    version: "1.0.0",
    license: "MIT",
    files: [{ path: "license.txt", text: mit }],
  },
  { name: "c-pkg", version: "3.0.0", license: "MIT", files: [] },
  { name: "d-pkg", version: "4.0.0", license: "ISC", files: [] },
];
const supplement = "## Supplement\n\n### `isc:text`\n\n```text\nISC\n```\n";
const exceptions = [
  {
    package: "c-pkg@3.0.0",
    texts: ["b-pkg@2.0.0:LICENSE"],
    reason: "MIT, no file",
  },
  { package: "d-pkg@4.0.0", texts: ["### `isc:text`"], reason: "ISC, no file" },
];

test("dedupes identical texts", () => {
  const out = render({ version: "5.32.8", packages, supplement, exceptions });
  assert.equal(out.split(mit).length - 1, 1);
  assert.match(
    out,
    /- `a-pkg` 1\.0\.0: `license\.txt`\n- `b-pkg` 2\.0\.0: `LICENSE`\n/,
  );
  assert.match(
    out,
    /^Applies to the distributed Swagger UI 5\.32\.8 assets:$/m,
  );
  assert.match(out, /^\| `c-pkg` \| 3\.0\.0 \| MIT \| \[S001\]\(#s001\) \|$/m);
  assert.match(
    out,
    /^\| `d-pkg` \| 4\.0\.0 \| ISC \| \[isc:text\]\(#isctext\) \|$/m,
  );
  assert.ok(out.endsWith(supplement));
});

test("render is deterministic", () => {
  const first = render({ version: "5.32.8", packages, supplement, exceptions });
  const second = render({
    version: "5.32.8",
    packages: [...packages].reverse(),
    supplement,
    exceptions: [...exceptions].reverse(),
  });
  assert.equal(first, second);
});

test("fails when a package has no legal file and is not in exceptions", () => {
  assert.throws(
    () =>
      render({
        version: "1.0.0",
        packages: [
          { name: "bare", version: "1.0.0", license: "MIT", files: [] },
        ],
        supplement: "",
      }),
    /bare@1\.0\.0 has no legal file/,
  );
});

test("fails on an unused exception", () => {
  for (const [extra, message] of [
    [
      { package: "gone@1.0.0", texts: ["### `isc:text`"], reason: "r" },
      /gone@1\.0\.0 is unused/,
    ],
    [
      { package: "a-pkg@1.0.0", texts: ["### `isc:text`"], reason: "r" },
      /a-pkg@1\.0\.0 is unused/,
    ],
  ]) {
    assert.throws(
      () =>
        render({
          version: "5.32.8",
          packages,
          supplement,
          exceptions: [...exceptions, extra],
        }),
      message,
    );
  }
});

test("fails when an exception points at a missing text", () => {
  assert.throws(
    () =>
      render({
        version: "5.32.8",
        packages,
        supplement,
        exceptions: [
          exceptions[0],
          { ...exceptions[1], texts: ["### `nope`"] },
        ],
      }),
    /no "### `nope`" in the supplement/,
  );
});

test("check fails when version differs", () => {
  const dir = writeTree({
    "package-lock.json": JSON.stringify({
      packages: { "node_modules/swagger-ui-dist": { version: "5.32.9" } },
    }),
    "public/api-doc/assets/THIRD_PARTY_NOTICES.md":
      "# Third-party notices for Swagger UI assets\n\nApplies to the distributed Swagger UI 5.32.8 assets:\n",
  });
  // An unroutable proxy makes any accidental download fail fast instead of passing.
  const result = spawnSync(process.execPath, [script, "--check"], {
    cwd: dir,
    encoding: "utf8",
    env: {
      ...process.env,
      HTTPS_PROXY: "http://127.0.0.1:9",
      https_proxy: "http://127.0.0.1:9",
      NODE_USE_ENV_PROXY: "1",
    },
  });
  assert.equal(result.status, 1, result.stderr);
  assert.match(result.stderr, /5\.32\.9/);
});
