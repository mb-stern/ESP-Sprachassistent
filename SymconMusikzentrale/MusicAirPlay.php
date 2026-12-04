<?php
declare(strict_types=1);

namespace SymconMusic;

require_once __DIR__ . '/AirPlayRuntime.php';

use RuntimeException;

final class MusicAirPlay
{
    private const SENDER_PROTOCOL = 7;

    public function __construct(private MusicNetwork $network, private int $instance)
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

    private function endpoint(string $directory): array
    {
        if (!function_exists('IPS_Execute')) throw new RuntimeException('Der Symcon-Server kann den AirPlay-Sender nicht starten.');
        $ready = $directory . DIRECTORY_SEPARATOR . 'sender.json';
        $guard = 'MusicAirPlay' . $this->instance;
        if (!IPS_SemaphoreEnter($guard, 1000)) throw new RuntimeException('AirPlay-Sender startet gerade.');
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
            if (@IPS_Execute(AirPlayRuntime::python(), '-I -B ' . implode(' ', $command), false, false) === false) {
                throw new RuntimeException('Die Musikzentrale konnte ihren AirPlay-Sender nicht starten.');
            }
            $deadline = microtime(true) + 15;
            do {
                usleep(100000);
                $endpoint = $this->readEndpoint($ready);
                if ($endpoint !== []) return $endpoint;
            } while (microtime(true) < $deadline);
            throw new RuntimeException('AirPlay-Sender nicht bereit. Das mitgelieferte AirPlay-Paket prüfen.');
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
