<?php
declare(strict_types=1);

namespace SymconMusic;

use RuntimeException;

final class MusicAirPlay
{
    private const SETUP_LOCK = 'SymconMusicAirPlaySetup';
    private const SENDER_PROTOCOL = 6;
    public const SETUP_SECONDS = 240;

    public function __construct(private MusicNetwork $network, private int $instance, private string $python)
    {
    }

    public function call(string $action, array $data): array
    {
        $directory = rtrim(IPS_GetKernelDir(), '/\\') . DIRECTORY_SEPARATOR . 'data' .
            DIRECTORY_SEPARATOR . 'music-airplay-' . $this->instance;
        if ($action === 'status') {
            $endpoint = $this->readEndpoint($directory . DIRECTORY_SEPARATOR . 'sender.json');
            if ($endpoint !== []) {
                try {
                    return $this->request($endpoint, $action, $data, 450);
                } catch (RuntimeException) {}
            }
            return ['state' => 'stopped'];
        }
        $timeout = in_array($action, ['pair_begin', 'pair_finish'], true) ? 13000 : 3200;
        return $this->request($this->endpoint($directory), $action, $data, $timeout);
    }

    private function runtimeDirectory(): string
    {
        return rtrim(IPS_GetKernelDir(), '/\\') . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'airplay-python-managed-v1';
    }

    private function managedWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows' && IPS_GetKernelArchitecture() === 'amd64' && !is_file($this->python);
    }

    public function prepare(bool $retry): bool
    {
        if (!$this->managedWindows()) return true;
        $root = $this->runtimeDirectory();
        if ($this->installedPython() !== '') return true;
        if (!IPS_SemaphoreEnter(self::SETUP_LOCK, 500)) return false;
        try {
            if ($this->installedPython() !== '') return true;
            $status = $root . '/setup.json';
            clearstatcache(true, $status);
            $raw = is_file($status) ? @file_get_contents($status, false, null, 0, 4096) : false;
            $progress = $raw ? json_decode($raw, true) : [];
            if (!empty($progress['error']) && !$retry) {
                throw new RuntimeException('AirPlay-Einrichtung fehlgeschlagen. ' . $progress['error']);
            }
            if (($progress['started'] ?? 0) > time() - self::SETUP_SECONDS) return false;
            if (!$retry) throw new RuntimeException('Die AirPlay-Einrichtung hat zu lange gedauert.');
            $this->startSetup($root, $status);
            return false;
        } finally {
            IPS_SemaphoreLeave(self::SETUP_LOCK);
        }
    }

    private function startSetup(string $root, string $status): void
    {
        $system = getenv('SystemRoot') ?: 'C:\\Windows';
        $shell = $system . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
        $installer = file_get_contents(__DIR__ . '/airplay_setup.ps1');
        $requirements = __DIR__ . '/airplay-requirements-windows-x64.txt';
        if ($installer === false || !is_file($requirements) || !is_file($shell) || !function_exists('IPS_Execute')) {
            throw new RuntimeException('Der Symcon-Server kann die AirPlay-Einrichtung nicht starten.');
        }
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Symcon kann das AirPlay-Verzeichnis nicht anlegen.');
        }
        // Encode the script and data for PowerShell's native Unicode command argument.
        foreach (['root' => $root, 'requirements' => $requirements] as $variable => $value) {
            $installer = '$' . $variable . " = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('" .
                base64_encode($value) . "'))\n" . $installer;
        }
        $encoded = function_exists('iconv') ? iconv('UTF-8', 'UTF-16LE', $installer) : mb_convert_encoding($installer, 'UTF-16LE', 'UTF-8');
        if ($encoded === false || @file_put_contents($status, json_encode(['started' => time()]), LOCK_EX) === false) {
            throw new RuntimeException('Die AirPlay-Einrichtung konnte nicht vorbereitet werden.');
        }
        if (@IPS_Execute($shell, '-NoLogo -NoProfile -NonInteractive -EncodedCommand ' . base64_encode($encoded), false, false) === false) {
            file_put_contents($status, json_encode(['error' => 'PowerShell konnte nicht gestartet werden.']), LOCK_EX);
            throw new RuntimeException('AirPlay-Einrichtung konnte nicht gestartet werden.');
        }
    }

    private function installedPython(): string
    {
        clearstatcache();
        $runtime = $this->runtimeDirectory() . '/runtime';
        return is_file($runtime . '/ready') && is_file($runtime . '/python.exe') ? $runtime . '/python.exe' : '';
    }

    private function python(): string
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $environment = rtrim(IPS_GetKernelDir(), '/\\') . '/data/airplay-python';
        if ($this->managedWindows()) {
            $managed = $this->installedPython();
            if ($managed !== '') return $managed;
            throw new RuntimeException('AirPlay-Sender wird eingerichtet.');
        }
        $paths = [$this->python, $environment . ($windows ? '/Scripts/python.exe' : '/bin/python')];
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            $directory = trim($directory, '"');
            if ($directory !== '' && preg_match('~\A(?:[A-Za-z]:[\\\\/]|/)~', $directory)) {
                $paths[] = rtrim($directory, '/\\') . ($windows ? '/python.exe' : '/python3');
            }
        }
        if ($windows) {
            foreach (['ProgramFiles' => '/Python3*/python.exe', 'LOCALAPPDATA' => '/Programs/Python/Python3*/python.exe'] as $key => $suffix) {
                $root = getenv($key);
                if ($root) array_push($paths, ...array_reverse(glob($root . $suffix) ?: []));
            }
        } else {
            array_push($paths, '/usr/local/bin/python3', '/usr/bin/python3', '/opt/homebrew/bin/python3');
        }
        foreach ($paths as $path) {
            if (!str_contains(str_replace('\\', '/', strtolower($path)), '/microsoft/windowsapps/') &&
                is_file($path) && ($windows || is_executable($path))) return $path;
        }
        throw new RuntimeException('Auf dem Symcon-Server fehlt Python für die AirPlay-Wiedergabe. Siehe AirPlay in der Moduldokumentation.');
    }

    private function endpoint(string $directory): array
    {
        if (!function_exists('IPS_Execute')) throw new RuntimeException('Der Symcon-Server kann den AirPlay-Sender nicht starten.');
        $ready = $directory . DIRECTORY_SEPARATOR . 'sender.json';
        $guard = 'MusicAirPlay' . $this->instance;
        if (!IPS_SemaphoreEnter($guard, 5000)) throw new RuntimeException('AirPlay-Sender startet gerade.');
        try {
            $reusing = $this->readEndpoint($ready);
            if ($reusing !== []) {
                try {
                    $this->request($reusing, 'ping', [], 400);
                    return $reusing;
                } catch (RuntimeException) {}
            }
            if (is_file($ready)) @unlink($ready);
            $command = array_map(static function (string $argument): string {
                if (PHP_OS_FAMILY !== 'Windows') return escapeshellarg($argument);
                if (preg_match('/["\x00-\x1f]/', $argument)) throw new RuntimeException('Ungültiger AirPlay-Pfad.');
                return '"' . $argument . '"';
            }, [__DIR__ . '/airplay_sender.py', $directory]);
            $options = $this->managedWindows() ? '-I ' : '';
            if (@IPS_Execute($this->python(), $options . implode(' ', $command), false, false) === false) {
                throw new RuntimeException('Die Musikzentrale konnte ihren AirPlay-Sender nicht starten.');
            }
            for ($attempt = 0; $attempt < 30; $attempt++) {
                usleep(100000);
                $endpoint = $this->readEndpoint($ready);
                if ($endpoint !== []) return $endpoint;
            }
            throw new RuntimeException('AirPlay-Sender nicht bereit. Die Python-Pakete auf dem Symcon-Server prüfen.');
        } finally {
            IPS_SemaphoreLeave($guard);
        }
    }

    private function readEndpoint(string $path): array
    {
        clearstatcache(true, $path);
        $raw = is_file($path) ? @file_get_contents($path, false, null, 0, 300) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data) || ($data['protocol'] ?? null) !== self::SENDER_PROTOCOL ||
            !is_int($data['port'] ?? null) || $data['port'] < 1024 || $data['port'] > 65535 ||
            !is_string($data['token'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $data['token'])) return [];
        return $data;
    }

    private function request(array $endpoint, string $action, array $data, int $timeout): array
    {
        $value = $this->network->request('http://127.0.0.1:' . $endpoint['port'] . '/' . $action,
            json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ['Content-Type: application/json', 'X-AirPlay-Key: ' . $endpoint['token']], [], $timeout, 65536);
        $reply = json_decode($value['body'], true);
        if (!is_array($reply)) throw new RuntimeException('AirPlay-Sender hat keine gültige Antwort geliefert.');
        if (is_string($reply['error'] ?? null)) throw new RuntimeException($reply['error']);
        return $reply;
    }
}
