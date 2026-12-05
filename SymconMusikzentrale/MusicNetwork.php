<?php
declare(strict_types=1);

namespace SymconMusic;

use RuntimeException;
use SimpleXMLElement;

class MusicNetwork
{
    public static function isLocalIp(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false &&
            preg_match('~\A(?:10\.|192\.168\.|172\.(?:1[6-9]|2[0-9]|3[01])\.|169\.254\.)~', $address) === 1;
    }

    public static function endpoint(string $value): string
    {
        $url = parse_url(trim($value));
        if ($url === false || !in_array($url['scheme'] ?? '', ['http', 'https'], true) ||
            !self::isLocalIp($url['host'] ?? '') || isset($url['user']) || isset($url['pass']) ||
            isset($url['query']) || isset($url['fragment']) || !in_array($url['path'] ?? '', ['', '/'], true) ||
            (isset($url['port']) && $url['port'] < 1)) {
            throw new RuntimeException('Bitte eine lokale HTTP-Adresse mit IPv4 und Port eingeben.');
        }
        return $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
    }

    public static function mediaUrl(string $value): string
    {
        if (strlen($value) > 4096 || preg_match('/[\x00-\x20\x7f]/', $value)) {
            return '';
        }
        $url = parse_url($value);
        return $url !== false && in_array($url['scheme'] ?? '', ['http', 'https'], true) &&
            !empty($url['host']) && !isset($url['user']) && !isset($url['pass']) && !isset($url['fragment']) ? $value : '';
    }

    public static function localResource(string $base, string $path): string
    {
        $url = str_starts_with($path, '/') && !str_starts_with($path, '//') ? $base . $path : $path;
        if (self::mediaUrl($url) === '' || parse_url($url, PHP_URL_HOST) !== parse_url($base, PHP_URL_HOST)) {
            return '';
        }
        return $url;
    }

    public static function sameOrigin(string $url, string $base): bool
    {
        if (self::mediaUrl($url) === '') return false;
        $origin = static function (string $value): array {
            $parts = parse_url($value);
            $scheme = $parts['scheme'] ?? '';
            return [$scheme, strtolower($parts['host'] ?? ''), $parts['port'] ?? ($scheme === 'https' ? 443 : 80)];
        };
        return $origin($url) === $origin($base);
    }

    public function request(string $url, ?string $body = null, array $headers = [], array $auth = [], int $milliseconds = 3000, int $limit = 2097152): array
    {
        return $this->transfer($url, $body, $headers, $auth, $milliseconds, $limit);
    }

    public function publicArtwork(string $url): array
    {
        for ($hop = 0; $hop < 3; ++$hop) {
            $host = (string) parse_url($url, PHP_URL_HOST);
            $port = parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80;
            if (self::mediaUrl($url) === '' || str_contains($url, '\\') ||
                !preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/i', $host) ||
                (parse_url($url, PHP_URL_PORT) ?? $port) !== $port) break;
            $address = '';
            foreach (@gethostbynamel($host) ?: [] as $candidate) {
                $flags = FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
                if (defined('FILTER_FLAG_GLOBAL_RANGE')) $flags |= constant('FILTER_FLAG_GLOBAL_RANGE');
                if (!filter_var($candidate, FILTER_VALIDATE_IP, $flags) ||
                    preg_match('/\A(?:100\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|19[28]\.(?:0|18|19)\.|(?:22[4-9]|23[0-9]|24[0-9]|25[0-5])\.)/', $candidate)) continue;
                $address = $candidate;
                break;
            }
            if ($address === '') break;
            // Pin the connection and repeat the public-address check for redirects.
            $response = $this->transfer($url, null, [], [], 1400, 393216, "$host:$port:$address");
            if (!isset($response['redirect'])) return $response;
            $url = $response['redirect'];
        }
        throw new RuntimeException('Das öffentliche Bild ist gerade nicht verfügbar.');
    }

    private function transfer(string $url, ?string $body, array $headers, array $auth, int $milliseconds, int $limit, string $resolve = ''): array
    {
        if (!function_exists('curl_init') || self::mediaUrl($url) === '') {
            throw new RuntimeException('Die HTTP-Verbindung konnte nicht vorbereitet werden.');
        }
        $reply = '';
        $client = curl_init($url);
        if ($client === false) throw new RuntimeException('Die HTTP-Verbindung konnte nicht vorbereitet werden.');
        $options = [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT_MS => min(550, $milliseconds), CURLOPT_TIMEOUT_MS => $milliseconds,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$reply, $limit): int {
                if (strlen($reply) + strlen($chunk) > $limit) return 0;
                $reply .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($resolve !== '') $options[CURLOPT_RESOLVE] = [$resolve];
        if ($body !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if (($auth['user'] ?? '') !== '') {
            $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            $options[CURLOPT_USERPWD] = $auth['user'] . ':' . ($auth['password'] ?? '');
        }
        curl_setopt_array($client, $options);
        $success = curl_exec($client);
        $code = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
        if ($resolve !== '' && $success !== false && $code >= 300 && $code < 400) {
            $redirect = curl_getinfo($client, CURLINFO_REDIRECT_URL);
            if (is_string($redirect) && $redirect !== '') return ['redirect' => $redirect];
        }
        if ($success === false || $code < 200 || $code >= 300) {
            $code = (int) $code;
            throw new RuntimeException($code === 401 || $code === 403 ? 'Zugangsdaten prüfen.' :
                ($code ? 'Gerät meldet HTTP ' . $code . '.' : 'Gerät hat nicht rechtzeitig geantwortet.'), $code);
        }
        return ['body' => $reply, 'content_type' => curl_getinfo($client, CURLINFO_CONTENT_TYPE) ?: ''];
    }

    public function json(string $url, ?array $data = null, array $headers = [], array $auth = [], int $timeout = 3000): array
    {
        $reply = $this->request($url, $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR),
            ['Accept: application/json', 'Content-Type: application/json', ...$headers], $auth, $timeout);
        $parsed = json_decode($reply['body'], true, 40);
        if (!is_array($parsed) || isset($parsed['error'])) {
            throw new RuntimeException('Der Musikserver hat keine gültige Antwort geliefert.');
        }
        return $parsed;
    }

    public function radioHosts(): array
    {
        $hosts = [];
        foreach ((function_exists('dns_get_record') ? @dns_get_record('_api._tcp.radio-browser.info', DNS_SRV) : []) ?: [] as $service) {
            $host = rtrim((string) ($service['target'] ?? ''), '.');
            if (preg_match('/\A[a-z0-9-]+\.api\.radio-browser\.info\z/i', $host)) $hosts[] = $host;
        }
        return array_slice(array_values(array_unique([...$hosts, 'de1.api.radio-browser.info', 'nl1.api.radio-browser.info'])), 0, 3);
    }

    public static function xml(string $payload): SimpleXMLElement
    {
        if (stripos($payload, '<!DOCTYPE') !== false || stripos($payload, '<!ENTITY') !== false ||
            !function_exists('simplexml_load_string')) {
            throw new RuntimeException('Ungültige XML-Antwort des Players.');
        }
        $result = @simplexml_load_string($payload, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        if ($result === false) throw new RuntimeException('Ungültige XML-Antwort des Players.');
        return $result;
    }

    public static function node(SimpleXMLElement $xml, string $tag): string
    {
        return (string) ($xml->xpath('//*[local-name()="' . $tag . '"]')[0] ?? '');
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function lms(array $server, string $player, array $args, int $timeout = 3000): array
    {
        $response = $this->json($server['url'] . '/jsonrpc.js', [
            'id' => 1, 'method' => 'slim.request', 'params' => [$player, $args]
        ], [], $server, $timeout);
        if (!is_array($response['result'] ?? null)) throw new RuntimeException('LMS hat die Anfrage nicht bestätigt.');
        return $response['result'];
    }

    public function soap(array $target, string $service, string $command, array $fields = [], int $timeout = 1300): SimpleXMLElement
    {
        $namespace = 'urn:schemas-upnp-org:service:' . $service . ':1';
        $address = match ($service) {
            'AVTransport' => $target['av'] ?? '',
            'RenderingControl' => $target['render'] ?? '',
            'ZoneGroupTopology' => $target['url'] . '/ZoneGroupTopology/Control',
        };
        if ($address === '' || self::localResource($target['url'], $address) !== $address) {
            throw new RuntimeException('Der Player bietet diesen Wiedergabedienst nicht an.');
        }
        $arguments = '';
        foreach ($fields as $tag => $value) {
            $arguments .= '<' . $tag . '>' . self::escape((string) $value) . '</' . $tag . '>';
        }
        $body = '<?xml version="1.0" encoding="utf-8"?>' .
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">' .
            '<s:Body><u:' . $command . ' xmlns:u="' . $namespace . '">' . $arguments . '</u:' . $command . '></s:Body></s:Envelope>';
        $reply = $this->request($address, $body, ['Content-Type: text/xml; charset="utf-8"', 'SOAPAction: "' . $namespace . '#' . $command . '"'], [], $timeout, 524288);
        $result = self::xml($reply['body']);
        if ($result->xpath('//*[local-name()="Fault"]')) throw new RuntimeException('Der Player hat den Wiedergabebefehl abgelehnt.');
        return $result;
    }

    public function discover(string $interface = ''): array
    {
        if (!function_exists('socket_create')) {
            throw new RuntimeException('Die PHP-Sockets-Erweiterung für die LAN-Suche fehlt.');
        }
        $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket === false) throw new RuntimeException('LAN-Suche konnte nicht gestartet werden.');
        try {
            if (($interface !== '' && !self::isLocalIp($interface)) ||
                !@socket_bind($socket, $interface === '' ? '0.0.0.0' : $interface, 0) ||
                !@socket_set_option($socket, SOL_SOCKET, SO_BROADCAST, 1) || !@socket_set_nonblock($socket)) {
                throw new RuntimeException('Die lokale Suchadresse gehört zu keiner erreichbaren Netzwerkschnittstelle.');
            }
            if (defined('IP_MULTICAST_TTL')) @socket_set_option($socket, IPPROTO_IP, IP_MULTICAST_TTL, 1);
            $requests = [
                ['239.0.0.250', 32414, 'M-SEARCH * HTTP/1.0'],
                ['255.255.255.255', 3483, "eNAME\0JSON\0VERS\0"],
            ];
            $interfaces = function_exists('net_get_interfaces') ? @net_get_interfaces() : [];
            foreach ($interfaces ?: [] as $device) {
                foreach ($device['unicast'] ?? [] as $route) {
                    $ip = $route['address'] ?? '';
                    $mask = ip2long($route['netmask'] ?? '');
                    if (self::isLocalIp($ip) && ($interface === '' || $interface === $ip) && $mask !== false && $mask !== -1) {
                        $requests[] = [long2ip(ip2long($ip) | ~$mask), 3483, "eNAME\0JSON\0VERS\0"];
                    }
                }
            }
            foreach (['urn:schemas-upnp-org:device:ZonePlayer:1', 'urn:schemas-upnp-org:device:MediaRenderer:1', 'urn:schemas-upnp-org:service:AVTransport:1'] as $type) {
                $requests[] = ['239.255.255.250', 1900,
                    "M-SEARCH * HTTP/1.1\r\nHOST: 239.255.255.250:1900\r\nMAN: \"ssdp:discover\"\r\nMX: 1\r\nST: $type\r\n\r\n"];
            }
            $sent = false;
            foreach ($requests as [$address, $port, $message]) {
                $sent = @socket_sendto($socket, $message, strlen($message), 0, $address, $port) === strlen($message) || $sent;
            }
            if (!$sent) throw new RuntimeException('Die LAN-Suche konnte nicht gesendet werden.');
            $found = [];
            $end = microtime(true) + 2;
            for ($received = 0; $received < 256 && microtime(true) < $end;) {
                $read = [$socket];
                $write = $exception = null;
                if (@socket_select($read, $write, $exception, 0, 100000) !== 1) continue;
                if (@socket_recvfrom($socket, $packet, 8192, 0, $peer, $port) <= 0) continue;
                ++$received;
                foreach (self::advertisement($packet, $peer) as $item) {
                    $found[$item['provider'] . '|' . $item['url']] = $item;
                }
            }
            return array_slice(array_values($found), 0, 32);
        } finally {
            socket_close($socket);
        }
    }

    public function discoverAirPlay(): array
    {
        if (!function_exists('ZC_QueryServiceTypeEx') || !function_exists('ZC_QueryServiceEx')) return [];
        $dns = IPS_GetInstanceListByModuleID('{780B2D48-916C-4D59-AD35-5A429B2355A5}')[0] ?? 0;
        if ($dns === 0) return [];
        $found = [];
        foreach (self::bonjourServices($dns, '_raop._tcp', 1700, 5) as [$name, $address, $records]) {
            $parts = explode('@', $name, 2);
            $uid = count($parts) === 2 ? $parts[0] : ($records['pk'] ?? '');
            if (!preg_match('/\A[0-9a-f:]{12,64}\z/i', $uid)) continue;
            $key = str_replace(':', '', strtolower($uid));
            $model = self::airPlayModel($records['am'] ?? $records['model'] ?? '');
            $found[$key] = ['uid' => $uid, 'url' => $address, 'name' => trim($parts[1] ?? $name),
                'model' => $model !== '' ? $model : ($found[$key]['model'] ?? '')];
            if (count($found) >= 32) break;
        }
        $unidentified = array_filter($found, static fn ($receiver) => $receiver['model'] === '');
        if ($unidentified !== []) {
            foreach (self::bonjourServices($dns, '_airplay._tcp', 850, 2) as [, $address, $records]) {
                $key = str_replace(':', '', strtolower($records['deviceid'] ?? ''));
                if (!isset($unidentified[$key]) || $found[$key]['url'] !== $address) continue;
                $found[$key]['model'] = self::airPlayModel($records['model'] ?? '');
                if ($found[$key]['model'] !== '') unset($unidentified[$key]);
                if ($unidentified === []) break;
            }
        }
        return array_values($found);
    }

    private static function bonjourServices(int $dns, string $type, int $browseTimeout, int $resolveSeconds): iterable
    {
        $services = @ZC_QueryServiceTypeEx($dns, $type, 'local.', $browseTimeout) ?: [];
        $deadline = microtime(true) + $resolveSeconds;
        foreach ($services as $service) {
            if (microtime(true) >= $deadline) break;
            $name = $service['Name'] ?? '';
            if (!is_string($name) || $name === '' || strlen($name) > 255) continue;
            $rows = @ZC_QueryServiceEx($dns, $name, $type, 'local.', 550) ?: [];
            foreach ($rows as $row) {
                if ((int) ($row['Port'] ?? 0) < 1) continue;
                $records = [];
                foreach ($row['TXTRecords'] ?? [] as $record) {
                    if (is_string($record) && str_contains($record, '=')) {
                        [$key, $value] = explode('=', $record, 2);
                        $records[strtolower($key)] = $value;
                    }
                }
                foreach ($row['IPv4'] ?? [] as $address) {
                    if (!is_string($address) || !self::isLocalIp($address)) continue;
                    yield [$name, $address, $records];
                    break 2;
                }
            }
        }
    }

    private static function airPlayModel(string $model): string
    {
        $model = trim($model);
        return match ($model) {
            'AppleTV5,3' => 'Apple TV HD',
            'AppleTV6,2' => 'Apple TV 4K (1. Gen.)',
            'AppleTV11,1' => 'Apple TV 4K (2. Gen.)',
            'AppleTV14,1' => 'Apple TV 4K (3. Gen.)',
            'AudioAccessory5,1', 'AudioAccessorySingle5,1' => 'HomePod mini',
            'AudioAccessory1,1', 'AudioAccessory1,2' => 'HomePod',
            'AudioAccessory6,1' => 'HomePod (2. Gen.)',
            default => preg_match('/\AAppleTV\d+,\d+\z/', $model) ? 'Apple TV' : $model,
        };
    }

    public static function advertisement(string $packet, string $peer): array
    {
        if (!self::isLocalIp($peer)) return [];
        $headers = [];
        if (($packet[0] ?? '') === 'E') {
            for ($i = 1, $end = strlen($packet); $i < $end;) {
                if ($end - $i < 5) return [];
                $length = ord($packet[$i + 4]);
                if ($i + 5 + $length > $end) return [];
                $headers[substr($packet, $i, 4)] = substr($packet, $i + 5, $length);
                $i += $length + 5;
            }
            return self::advertisedServer('lms', $peer, $headers['JSON'] ?? '', $headers['NAME'] ?? '');
        }
        if (!preg_match('~\AHTTP/1\.[01] 200~', $packet)) return [];
        foreach (preg_split('/\r?\n/', $packet) as $line) {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($key))] = trim($value);
            }
        }
        if (($headers['content-type'] ?? '') === 'plex/media-server') {
            return self::advertisedServer('plex', $peer, $headers['port'] ?? '', $headers['name'] ?? '');
        }
        $location = $headers['location'] ?? '';
        if (self::mediaUrl($location) === '' || parse_url($location, PHP_URL_HOST) !== $peer) return [];
        return [['provider' => 'upnp', 'url' => $location, 'name' => $peer]];
    }

    private static function advertisedServer(string $provider, string $peer, string $port, string $name): array
    {
        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) return [];
        return [['provider' => $provider, 'url' => 'http://' . $peer . ':' . (int) $port,
            'name' => substr(trim($name), 0, 100) ?: ($provider === 'plex' ? 'Plex Media Server' : 'Lyrion Music Server')]];
    }
}
