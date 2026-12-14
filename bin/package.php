<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
// Run after composer install --no-dev and npm run build in a clean checkout.
$root = dirname(__DIR__);
$installed = json_decode(file_get_contents($root . '/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
if ($installed['dev'] ?? true) { throw new RuntimeException('Install production dependencies before packaging.'); }
$version = json_decode(file_get_contents($root . '/package.json'), true, 512, JSON_THROW_ON_ERROR)['version'];
$metadata = require $root . '/vendor/composer/installed.php';
if ($metadata['root']['pretty_version'] !== $version) {
    throw new RuntimeException('Set COMPOSER_ROOT_VERSION to the package.json version before composer install for a reproducible release.');
}
// Only what the installed plugin needs at runtime, plus the licence texts. Build
// metadata (composer.json, lock files, package.json) stays in the repository.
$files = ['uop-core.php', 'uninstall.php', 'readme.txt', 'LICENSE', 'THIRD-PARTY-NOTICES.md'];
// A dependency installed from source instead of from its release archive brings
// its repository, tests and tooling along. None of that belongs in the package,
// whichever way Composer fetched it.
$development = static function (string $path): bool {
    $segments = explode('/', $path);
    $name = array_pop($segments);
    foreach ($segments as $segment) {
        if ($segment[0] === '.' || in_array($segment, ['tests', 'test', 'docs', 'node_modules'], true)) { return true; }
    }
    return $name[0] === '.'
        || in_array($name, ['composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'Gruntfile.js', 'codecov.yml', 'AGENTS.md', 'CLAUDE.md', 'RELEASING.md'], true)
        || preg_match('/^(phpcs|phpunit)\./', $name) === 1;
};
foreach (['src', 'vendor', 'build', 'schema', 'languages'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (!$file->isFile()) { continue; }
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if (!$development($path)) { $files[] = $path; }
    }
}
sort($files, SORT_STRING);
@mkdir($root . '/dist', 0775, true);
$zip = new ZipArchive();
if ($zip->open($root . '/dist/uop-core.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { throw new RuntimeException('Cannot create archive'); }
foreach ($files as $file) {
    $path = 'uop-core/' . $file;
    $zip->addFile($root . '/' . $file, $path);
    $zip->setMtimeName($path, 946684800);
    $zip->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, 0100644 << 16);
}
$zip->close();
echo hash_file('sha256', $root . '/dist/uop-core.zip') . PHP_EOL;
