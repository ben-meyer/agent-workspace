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
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $rel = substr($file->getPathname(), strlen($stage) + 1);
    // skip tests/docs/VCS dirs inside vendor to keep the archive small
    if (preg_match('#(^|/)(\.git|tests?|Tests?|docs?|examples?)/#', $rel) && str_starts_with($rel, 'vendor/')) {
        continue;
    }
    $phar->addFile($file->getPathname(), $rel);
}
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
