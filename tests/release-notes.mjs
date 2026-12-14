// Checks "node bin/version.mjs --notes [--links <url>]" on a throwaway copy:
//   node tests/release-notes.mjs
// The release workflow builds the text of a GitHub release from this output.
import { spawnSync } from 'node:child_process';
import { copyFileSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const work = mkdtempSync(join(tmpdir(), 'uop-release-notes-'));
const version = JSON.parse(readFileSync(join(root, 'package.json'), 'utf8')).version;
const base = 'https://example.invalid/owner/repository/blob/abc';
let failed = 0;

function run(body, ...args) {
  writeFileSync(join(work, 'CHANGELOG.md'), `# Log\n\n## [Unveröffentlicht]\n\n## [${version}] – 2026-01-01\n\n${body}\n\n## Earlier\n\nold [x](docs/not-there.md)\n`);
  const result = spawnSync(process.execPath, ['bin/version.mjs', ...args], { cwd: work, encoding: 'utf8' });
  return { code: result.status, text: result.stdout + result.stderr };
}

function expect(name, body, args, code, needle) {
  const result = run(body, ...args);
  if (result.code === code && result.text.includes(needle)) return;
  failed++;
  console.error(`FAIL ${name}: exit ${result.code}, output: ${result.text.trim()}`);
}

try {
  mkdirSync(join(work, 'bin'));
  mkdirSync(join(work, 'docs/a'), { recursive: true });
  copyFileSync(join(root, 'bin/version.mjs'), join(work, 'bin/version.mjs'));
  for (const file of ['package.json', 'package-lock.json', 'uop-core.php', 'readme.txt']) copyFileSync(join(root, file), join(work, file));
  writeFileSync(join(work, 'docs/a/there.md'), 'x\n');

  const notes = ['--notes'];
  const linked = ['--notes', '--links', base];
  expect('a relative link stays as written', 'Text [a](docs/a/there.md).', notes, 0, '[a](docs/a/there.md)');
  expect('a relative link gets the base', 'Text [a](docs/a/there.md).', linked, 0, `[a](${base}/docs/a/there.md)`);
  expect('an anchor is kept', 'Text [a](docs/a/there.md#part-2).', linked, 0, `[a](${base}/docs/a/there.md#part-2)`);
  expect('two links on one line', 'Text [a](docs/a/there.md) and [b](readme.txt).', linked, 0, `[a](${base}/docs/a/there.md) and [b](${base}/readme.txt)`);
  expect('an address stays untouched', 'Text [s](https://semver.org/) and [a](docs/a/there.md).', linked, 0, '[s](https://semver.org/)');
  expect('mailto and anchors stay untouched', 'Text [m](mailto:x@example.invalid) [h](#top).', linked, 0, '[m](mailto:x@example.invalid) [h](#top)');
  expect('a link in another section is not checked', 'Only text.', notes, 0, 'Only text.');
  expect('a missing file fails', 'Text [a](docs/a/gone.md).', notes, 1, 'links to missing files: docs/a/gone.md');
  expect('a missing file fails with a base', 'Text [a](docs/a/gone.md).', linked, 1, 'links to missing files: docs/a/gone.md');
  expect('an anchor may hold any text', 'Text [a](docs/a/there.md#a/../b).', linked, 0, `[a](${base}/docs/a/there.md#a/../b)`);
  expect('a path outside the repository fails', 'Text [a](../x.md).', notes, 1, 'links to missing files: ../x.md');
  expect('a path with ".." fails even if the file exists', 'Text [a](docs/a/../../readme.txt).', notes, 1, 'links to missing files: docs/a/../../readme.txt');
  expect('a path from the host root fails', 'Text [a](/docs/a/there.md).', notes, 1, 'links to missing files: /docs/a/there.md');
  expect('a path from the host root fails even if the file exists', `Text [a](${join(work, 'docs/a/there.md')}).`, notes, 1, 'links to missing files: /');
  expect('an empty section fails', '', notes, 1, 'is empty');
  expect('a base with a trailing slash is refused', 'Text.', ['--notes', '--links', `${base}/`], 1, 'Expected --links');
  expect('a base without https is refused', 'Text.', ['--notes', '--links', 'http://example.invalid/x'], 1, 'Expected --links');
  expect('--links without a value is a usage error', 'Text.', ['--notes', '--links'], 1, 'Usage:');
  expect('an unknown argument is a usage error', 'Text.', ['--notes', '--other', base], 1, 'Usage:');
  expect('--check still prints the version', 'Text.', ['--check'], 0, version);
} finally {
  rmSync(work, { recursive: true, force: true });
}

if (failed) {
  console.error(`${failed} release notes check(s) failed`);
  process.exitCode = 1;
} else {
  console.log('PASS release notes: links, missing files, arguments');
}
