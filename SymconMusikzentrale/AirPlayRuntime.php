<?php
declare(strict_types=1);

namespace SymconMusic;

use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

final class AirPlayRuntime
{
    public static function python(): string
    {
        $architecture = strtolower(php_uname('m'));
        $target = match ([PHP_OS_FAMILY, $architecture]) {
            ['Windows', 'amd64'], ['Windows', 'x86_64'] => 'windows-x64',
            ['Linux', 'amd64'], ['Linux', 'x86_64'] => 'linux-x64',
            ['Linux', 'arm64'], ['Linux', 'aarch64'] => 'linux-arm64',
            default => throw new RuntimeException('Für diese Symcon-Plattform ist kein AirPlay-Sender enthalten.'),
        };
        $binary = PHP_OS_FAMILY === 'Windows' ? '/python.exe' : '/bin/python3.13';
        $archive = dirname(__DIR__) . '/libs/airplay/' . $target . '.zip';
        $checksum = @file_get_contents($archive . '.sha256');
        if (!is_file($archive) || !is_string($checksum) || !preg_match('/\A[a-f0-9]{64}\z/', trim($checksum))) {
            throw new RuntimeException('Das AirPlay-Paket für ' . $target . ' fehlt im Modul.');
        }
        $checksum = trim($checksum);
        $base = rtrim(IPS_GetKernelDir(), '/\\') . '/data/music-airplay-runtime';
        $runtime = $base . '/' . $target . '-' . substr($checksum, 0, 16);
        clearstatcache();
        if (is_file($runtime . $binary) && is_file($runtime . '/site/pyatv/__init__.py')) return $runtime . $binary;

        $lock = 'SymconMusicBundledAirPlayRuntime';
        if (!IPS_SemaphoreEnter($lock, 10000)) throw new RuntimeException('AirPlay wird vorbereitet. Bitte erneut versuchen.');
        $temporary = $runtime . '.' . bin2hex(random_bytes(6));
        try {
            clearstatcache();
            if (is_file($runtime . $binary) && is_file($runtime . '/site/pyatv/__init__.py')) return $runtime . $binary;
            if (hash_file('sha256', $archive) !== $checksum) throw new RuntimeException('AirPlay-Paket ist beschädigt.');
            if (!mkdir($temporary, 0700, true)) throw new RuntimeException('Der AirPlay-Ordner konnte nicht erstellt werden.');
            (new PharData($archive))->extractTo($temporary);
            if (!is_file($temporary . $binary) || !is_file($temporary . '/site/pyatv/__init__.py') ||
                (PHP_OS_FAMILY !== 'Windows' && !chmod($temporary . $binary, 0700)) || !rename($temporary, $runtime)) {
                throw new RuntimeException('Das entpackte AirPlay-Paket konnte nicht aktiviert werden.');
            }
            return $runtime . $binary;
        } catch (Throwable $error) {
            throw new RuntimeException('Symcon konnte das mitgelieferte AirPlay-Paket nicht entpacken.', 0, $error);
        } finally {
            if (is_dir($temporary)) {
                $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary,
                    RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($files as $file) {
                    $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
                }
                @rmdir($temporary);
            }
            IPS_SemaphoreLeave($lock);
        }
    }
}
