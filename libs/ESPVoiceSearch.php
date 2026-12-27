<?php

declare(strict_types=1);

final class ESPVoiceSearch
{
    private const PORT = 37741;
    private const QUERY = 'ESPVoiceDiscover/1?';
    private const REPLY = 'ESPVoiceDiscover/1!';
    private const SETUP_QUERY = 'ESPVoiceDiscover/2?';
    private const SETUP_REPLY = 'ESPVoiceDiscover/2!';
    public function Discover(): array
    {
        if (!function_exists('socket_create')) {
            throw new RuntimeException('Die PHP-Socket-Erweiterung von Symcon ist nicht verfügbar.');
        }
        $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket === false) {
            throw new RuntimeException('Der UDP-Socket für die Suche konnte nicht geöffnet werden.');
        }
        try {
            if (!@socket_bind($socket, '0.0.0.0', 0) || !@socket_set_nonblock($socket) ||
                !@socket_set_option($socket, SOL_SOCKET, SO_BROADCAST, 1)) {
                throw new RuntimeException('UDP-Broadcast steht auf diesem Symcon-Server nicht zur Verfügung.');
            }
            $nonce = random_bytes(8);
            $query = self::QUERY . $nonce;
            $setupQuery = self::SETUP_QUERY . $nonce;
            $sent = false;
            foreach ($this->Broadcasts() as $address) {
                @socket_sendto($socket, $setupQuery, strlen($setupQuery), 0, $address, self::PORT);
                if (@socket_sendto($socket, $query, strlen($query), 0, $address, self::PORT) === strlen($query)) {
                    $sent = true;
                }
            }
            if (!$sent) {
                throw new RuntimeException('Die Netzwerksuche konnte nicht gesendet werden.');
            }

            $devices = [];
            $deadline = hrtime(true) + 1200000000;
            while (count($devices) < 64 && ($remaining = $deadline - hrtime(true)) > 0) {
                $read = [$socket];
                $write = $except = null;
                if (@socket_select($read, $write, $except, 0, intdiv($remaining, 1000)) !== 1) {
                    break;
                }
                $packet = $ip = '';
                $port = 0;
                if (@socket_recvfrom($socket, $packet, 193, 0, $ip, $port) === false || $port !== self::PORT) {
                    continue;
                }
                $record = $this->Decode($packet, $nonce, $ip);
                if ($record !== null) {
                    [$id, $device] = $record;
                    if (array_key_exists('setupSource', $device) || !isset($devices[$id])) $devices[$id] = $device;
                }
            }
            uasort($devices, static fn (array $a, array $b) =>
                strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['ip'], $b['ip']));
            return $devices;
        } finally {
            socket_close($socket);
        }
    }

    private function Broadcasts(): array
    {
        $addresses = ['255.255.255.255'];
        $interfaces = function_exists('net_get_interfaces') ? @net_get_interfaces() : [];
        foreach ($interfaces ?: [] as $interface) {
            foreach ($interface['unicast'] ?? [] as $entry) {
                $ip = ip2long($entry['address'] ?? '');
                $mask = ip2long($entry['netmask'] ?? '');
                if ($ip !== false && $mask !== false && $mask !== 0 && ($mask & 0xffffffff) !== 0xffffffff &&
                    ($ip & 0xff000000) !== 0x7f000000) {
                    $addresses[] = long2ip($ip | ~$mask);
                }
            }
        }
        return array_unique($addresses);
    }

    private function Decode(string $packet, string $nonce, string $ip): ?array
    {
        $setup = str_starts_with($packet, self::SETUP_REPLY);
        $prefix = ($setup ? self::SETUP_REPLY : self::REPLY) . $nonce;
        $length = strlen($prefix);
        if (!str_starts_with($packet, $prefix) || strlen($packet) <= $length + 6 ||
            strlen($packet) > 192 || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }
        $source = '';
        if ($setup) {
            if (strlen($packet) < $length + 6 + 3 + 7 || ord($packet[-7]) > 1) return null;
            $source = bin2hex(substr($packet, -6));
            $packet = substr($packet, 0, -7);
        }
        $id = bin2hex(substr($packet, $length, 6));
        $fields = explode("\0", substr($packet, $length + 6));
        if (count($fields) !== 4 || $fields[3] !== '' || !preg_match('/\A\d{1,5}\.\d{1,5}\.\d{1,5}\z/', $fields[0])) {
            return null;
        }
        [$version, $name, $room] = $fields;
        if (strlen($name) > 48 || strlen($room) > 64 || preg_match('/[\x00-\x1f\x7f]/', $name . $room)) {
            return null;
        }
        $device = ['name' => $name ?: 'ESP-Sprachassistent ' . strtoupper(substr($id, -4)),
            'room' => $room, 'ip' => $ip, 'version' => $version];
        if ($setup) $device['setupSource'] = $source !== '000000000000' && $source !== $id ? $source : '';
        return [$id, $device];
    }
}
