<?php

namespace App\Support;

use Symfony\Component\Process\Process;

/**
 * Where the CLI keeps its URL (config.json) and token (OS keychain, falling back to a 0600 file).
 * Set WS_CREDENTIAL_STORE=file to skip the keychain.
 */
class Store
{
    public const SERVICE = 'ws-agent-workspace';

    public static function home(): string
    {
        return rtrim((string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? sys_get_temp_dir())), '/');
    }

    public static function dir(): string
    {
        return self::home().'/.config/ws';
    }

    public static function config(): array
    {
        return self::readJson(self::dir().'/config.json');
    }

    public static function saveUrl(string $url): void
    {
        self::writeJson(self::dir().'/config.json', array_merge(self::config(), ['url' => $url]));
    }

    public static function clearUrl(): void
    {
        @unlink(self::dir().'/config.json');
    }

    /** Returns [url, token] by precedence: flags > env > stored. */
    public static function resolve(?string $urlFlag, ?string $tokenFlag): array
    {
        $url = $urlFlag ?: (getenv('WS_URL') ?: null) ?: (self::config()['url'] ?? null);
        $url = $url ? rtrim($url, '/') : null;
        $token = $tokenFlag ?: (getenv('WS_TOKEN') ?: null) ?: ($url ? self::loadToken($url) : null);

        return [$url, $token];
    }

    /** @return string where the token went: keychain|file */
    public static function saveToken(string $url, string $token): string
    {
        if (self::keychainEnabled()) {
            $ok = match (PHP_OS_FAMILY) {
                'Darwin' => self::run(['security', 'add-generic-password', '-s', self::SERVICE, '-a', $url, '-w', $token, '-U'])[0] === 0,
                default => self::run(['secret-tool', 'store', '--label=ws', 'service', self::SERVICE, 'url', $url], $token)[0] === 0,
            };
            if ($ok) {
                self::forgetFileToken($url);

                return 'keychain';
            }
        }

        $creds = self::readJson(self::dir().'/credentials');
        $creds[$url] = $token;
        self::writeJson(self::dir().'/credentials', $creds);

        return 'file';
    }

    public static function loadToken(string $url): ?string
    {
        if (self::keychainEnabled()) {
            [$code, $out] = PHP_OS_FAMILY === 'Darwin'
                ? self::run(['security', 'find-generic-password', '-s', self::SERVICE, '-a', $url, '-w'])
                : self::run(['secret-tool', 'lookup', 'service', self::SERVICE, 'url', $url]);
            if ($code === 0 && trim($out) !== '') {
                return trim($out);
            }
        }

        return self::readJson(self::dir().'/credentials')[$url] ?? null;
    }

    public static function deleteToken(string $url): void
    {
        if (self::keychainEnabled()) {
            PHP_OS_FAMILY === 'Darwin'
                ? self::run(['security', 'delete-generic-password', '-s', self::SERVICE, '-a', $url])
                : self::run(['secret-tool', 'clear', 'service', self::SERVICE, 'url', $url]);
        }
        self::forgetFileToken($url);
    }

    private static function forgetFileToken(string $url): void
    {
        $path = self::dir().'/credentials';
        $creds = self::readJson($path);
        if (isset($creds[$url])) {
            unset($creds[$url]);
            self::writeJson($path, $creds);
        }
    }

    private static function keychainEnabled(): bool
    {
        if (getenv('WS_CREDENTIAL_STORE') === 'file') {
            return false;
        }
        $bin = PHP_OS_FAMILY === 'Darwin' ? 'security' : 'secret-tool';

        return PHP_OS_FAMILY !== 'Windows' && self::run(['sh', '-c', 'command -v '.$bin])[0] === 0;
    }

    /** @return array{0:int,1:string} */
    private static function run(array $cmd, ?string $input = null): array
    {
        try {
            $p = new Process($cmd);
            $p->setTimeout(10);
            if ($input !== null) {
                $p->setInput($input);
            }
            $p->run();

            return [$p->getExitCode() ?? 1, $p->getOutput()];
        } catch (\Throwable) {
            return [1, ''];
        }
    }

    private static function readJson(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    private static function writeJson(string $path, array $data): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        chmod($path, 0600);
    }
}
