#!/usr/bin/env php
<?php

/*
 * Fallback build script (used when humbug/box cannot be downloaded):
 *   php -d phar.readonly=0 build.php
 * Stages the app, installs production dependencies, and packs builds/ws (a self-contained phar
 * with a shebang). Requires composer on PATH.
 */

if (ini_get('phar.readonly')) {
    fwrite(STDERR, "Run with: php -d phar.readonly=0 build.php\n");
    exit(1);
}

$root = __DIR__;
$stage = sys_get_temp_dir().'/ws-build-'.bin2hex(random_bytes(4));
mkdir($stage, 0700, true);

foreach (['app', 'bootstrap', 'config'] as $dir) {
    passthru('cp -R '.escapeshellarg("$root/$dir").' '.escapeshellarg("$stage/$dir"));
}
foreach (['composer.json', 'composer.lock', 'ws'] as $file) {
    copy("$root/$file", "$stage/$file");
}
// Reuse an existing vendor/ so `composer install --no-dev` only prunes dev packages (no downloads).
if (is_dir("$root/vendor")) {
    passthru('cp -R '.escapeshellarg("$root/vendor").' '.escapeshellarg("$stage/vendor"));
}

passthru('cd '.escapeshellarg($stage).' && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-source --optimize-autoloader --no-interaction --no-scripts 2>&1 | tail -3', $code);
if ($code !== 0) {
    exit($code);
}

@mkdir("$root/builds", 0755, true);
$out = "$root/builds/ws";
@unlink($out);
@unlink("$out.phar");

$phar = new Phar("$out.phar", 0, 'ws.phar');
$phar->startBuffering();
// Prune VCS, test and doc directories while walking (source installs carry full .git trees).
$skip = ['.git', '.github', 'tests', 'test', 'Tests', 'Test', 'docs', 'doc', 'examples'];
$filter = new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
    function (SplFileInfo $file) use ($skip, $stage): bool {
        $rel = substr($file->getPathname(), strlen($stage) + 1);

        return ! ($file->isDir() && str_starts_with($rel, 'vendor/') && in_array($file->getFilename(), $skip, true));
    },
);
$phar->buildFromIterator(new RecursiveIteratorIterator($filter), $stage);
$phar->setStub("#!/usr/bin/env php\n".<<<'STUB'
<?php
Phar::mapPhar('ws.phar');
require 'phar://ws.phar/ws';
__HALT_COMPILER();
STUB);
$phar->stopBuffering();
if (Phar::canCompress(Phar::GZ)) {
    $phar->compressFiles(Phar::GZ);
}
rename("$out.phar", $out);
chmod($out, 0755);
passthru('rm -rf '.escapeshellarg($stage));
echo "Built $out (".round(filesize($out) / 1024)." KB)\n";
