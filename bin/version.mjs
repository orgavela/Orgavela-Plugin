// One source for the version number: package.json.
//   node bin/version.mjs            print the version
//   node bin/version.mjs --check    fail unless every derived place agrees
//   node bin/version.mjs --set X    write X to package.json and every derived place
//   node bin/version.mjs --notes    print the CHANGELOG.md section of the current
//                                   version; fail if it is missing or empty, or
//                                   if it links to a file that does not exist
//   node bin/version.mjs --notes --links <url>
//                                   the same, with <url>/ in front of every link
//                                   into the repository (for a release page)
import { existsSync, readFileSync, writeFileSync } from 'node:fs';

const root = new URL('../', import.meta.url);
const read = file => readFileSync(new URL(file, root), 'utf8');
const write = (file, text) => writeFileSync(new URL(file, root), text);
// Composer keeps exactly these forms unchanged; it rewrites others (0.2.0-dev becomes
// 0.2.0.x-dev), which would break the reproducible package check in bin/package.php.
// No leading zeros: 01.2.3 is not a version number (Semantic Versioning 2.0.0, rule 2).
const pattern = /^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(-(alpha|beta|rc)\.(0|[1-9]\d*))?$/;

// Each derived place: file, a regular expression with the version in group 2,
// and a label for error messages.
const places = [
  ['uop-core.php', /^( \* Version: )(\S+)$/m, 'plugin header'],
  ['uop-core.php', /^(define\( 'UOP_CORE_VERSION', ')([^']+)(' \);)$/m, 'UOP_CORE_VERSION'],
  ['readme.txt', /^(Stable tag: )(\S+)$/m, 'readme.txt stable tag'],
];

function current() {
  const version = JSON.parse(read('package.json')).version;
  if (typeof version !== 'string' || !pattern.test(version)) throw new Error('package.json has no valid version');
  return version;
}

function check() {
  const version = current();
  const problems = [];
  for (const [file, expression, label] of places) {
    const match = read(file).match(expression);
    if (!match) problems.push(`${label}: not found in ${file}`);
    else if (match[2] !== version) problems.push(`${label}: ${match[2]} instead of ${version}`);
  }
  const lock = JSON.parse(read('package-lock.json'));
  if (lock.version !== version) problems.push(`package-lock.json: ${lock.version} instead of ${version}`);
  if (lock.packages?.['']?.version !== version) problems.push(`package-lock.json root package: ${lock.packages?.['']?.version} instead of ${version}`);
  if (problems.length) throw new Error('Version mismatch. Run: node bin/version.mjs --set ' + version + '\n' + problems.join('\n'));
  return version;
}

function set(version) {
  if (!pattern.test(version ?? '')) throw new Error('Expected a version such as 0.2.0, 0.2.0-alpha.1, 0.2.0-beta.1 or 1.0.0-rc.1');
  const manifest = read('package.json');
  const replaced = manifest.replace(/^(\s*"version":\s*")[^"]+(")/m, `$1${version}$2`);
  if (replaced === manifest && JSON.parse(manifest).version !== version) throw new Error('Could not update package.json');
  write('package.json', replaced);
  const lock = JSON.parse(read('package-lock.json'));
  lock.version = version;
  lock.packages[''].version = version;
  write('package-lock.json', JSON.stringify(lock, null, 2) + '\n');
  for (const [file, expression, label] of places) {
    const text = read(file);
    if (!expression.test(text)) throw new Error(`${label}: not found in ${file}`);
    const match = text.match(expression);
    const after = typeof match[3] === 'string' ? match[3] : '';
    write(file, text.replace(expression, () => match[1] + version + after));
  }
}

// The section starts at "## [<version>]" and ends before the next "## " heading.
// CHANGELOG.md links into the repository with paths relative to the repository
// root. Each such path must exist. A release page resolves a relative link
// against its own address, so with a base every such link gets the base in front.
function notes(base) {
  if (base !== undefined && !/^https:\/\/[^\s()]*[^\s()/]$/.test(base)) throw new Error('Expected --links https://<host>/<owner>/<repository>/blob/<commit> without a trailing slash');
  const version = check();
  const lines = read('CHANGELOG.md').split('\n');
  const start = lines.findIndex(line => line.startsWith(`## [${version}]`));
  if (start === -1) throw new Error(`CHANGELOG.md has no section "## [${version}]"`);
  const rest = lines.slice(start + 1);
  const end = rest.findIndex(line => line.startsWith('## '));
  const body = (end === -1 ? rest : rest.slice(0, end)).join('\n').trim();
  if (!body) throw new Error(`CHANGELOG.md section "## [${version}]" is empty`);
  const missing = [];
  const linked = body.replace(/\]\(([^()\s]+)\)/g, (whole, target) => {
    if (/^([a-z][a-z0-9+.-]*:|#)/i.test(target)) return whole;
    const path = target.split('#')[0];
    if (path.startsWith('/') || path.split('/').includes('..') || !existsSync(new URL(path, root))) missing.push(target);
    return base === undefined ? whole : `](${base}/${target})`;
  });
  if (missing.length) throw new Error(`CHANGELOG.md section "## [${version}]" links to missing files: ${missing.join(', ')}`);
  return linked;
}

const args = process.argv.slice(2);
try {
  if (args[0] === '--set' && args.length === 2) {
    set(args[1]);
    console.log(check());
  } else if (args[0] === '--notes' && (args.length === 1 || (args.length === 3 && args[1] === '--links'))) {
    console.log(notes(args[2]));
  } else if ((args[0] === '--check' && args.length === 1) || args.length === 0) {
    console.log(args.length === 0 ? current() : check());
  } else {
    throw new Error('Usage: node bin/version.mjs [--check | --notes [--links <url>] | --set <version>]');
  }
} catch (error) {
  console.error(error.message);
  process.exitCode = 1;
}
