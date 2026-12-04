<?php
declare(strict_types=1);

namespace SymconMusic;

use Closure;
use RuntimeException;
use Socket;
use Throwable;

final class AppleTvAirPlaySession
{
    private $tcp;
    private $events;
    private ?Socket $event = null;
    private ?Socket $general = null;
    private string $clock;
    private string $address;
    private string $url;
    private string $writeKey = '';
    private string $readKey = '';
    private string $wire = '';
    private string $plain = '';
    private int $writeNonce = 0;
    private int $readNonce = 0;
    private int $cseq = 0;
    private int $mono;
    private int $wall;
    private int $announce = 0;
    private int $sync = 0;
    private int $syncSeq = 0;
    private int $announceSeq = 0;
    private int $exchanges = 0;

    private ?Socket $audio = null;
    private ?Socket $control = null;
    private int $dataPort = 0;
    private int $controlPort = 0;
    private bool $opened = false;
    private string $shared = '';
    private Closure $active;
    private string $sessionId;
    private string $groupId;
    private bool $nowPlaying = false;

    public function __construct(private string $host, private string $receiverId, Closure $active)
    {
        if (!MusicNetwork::isLocalIp($host)) {
            throw new RuntimeException('Apple TV benötigt eine lokale IPv4-Adresse.');
        }
        $this->active = $active;
    }

    private static function need(bool $value, string $message): void
    {
        if (!$value) {
            throw new RuntimeException($message);
        }
    }

    public function open(#[\SensitiveParameter] array $pair): void
    {
        self::need(extension_loaded('sodium') && extension_loaded('sockets') && PHP_INT_SIZE === 8,
            'Apple TV benötigt PHP 64 Bit mit Sodium und Sockets.');
        $this->connect();
        $shared = $this->shared = $this->verify($pair);

        $this->event = $this->udp(319);
        $this->general = $this->udp(320);
        $this->audio = $this->udp(0);
        $this->control = $this->udp(0);
        socket_getsockname($this->audio, $unused, $dataPort);
        socket_getsockname($this->control, $unused, $controlPort);
        $ourPeer = ['ID' => self::uuid(), 'DeviceType' => 0,
            'ClockID' => unpack('J', $this->clock)[1], 'Addresses' => [$this->address],
            'SupportsClockPortMatchingOverride' => false];
        $tvPeer = ['ID' => self::uuid(), 'DeviceType' => 0, 'Addresses' => [$this->host],
            'SupportsClockPortMatchingOverride' => false];
        $this->sessionId = self::uuid();
        $this->groupId = self::uuid();
        $session = $this->plist('SETUP', [
            'timingProtocol' => 'PTP', 'deviceID' => self::colon($this->clock),
            'macAddress' => self::colon(substr($this->clock, 0, 6)),
            'name' => 'Symcon Musikzentrale', 'sessionUUID' => $this->sessionId,
            'groupUUID' => $this->groupId, 'groupContainsGroupLeader' => false,
            'timingPeerInfo' => $ourPeer, 'timingPeerList' => [$ourPeer],
        ]);
        $this->opened = true;
        $this->events = $this->tcp((int) ($session['eventPort'] ?? 0));
        $this->request('RECORD', $this->url);
        $stream = $this->plist('SETUP', ['streams' => [[
            'audioFormat' => 0x40000, 'audioMode' => 'default', 'ct' => 2,
            'controlPort' => $controlPort, 'dataPort' => $dataPort, 'isMedia' => true,
            'latencyMax' => 88200, 'latencyMin' => 11025, 'spf' => 352, 'sr' => 44100,
            'shk' => new AppleTvPlistData($shared), 'streamConnectionID' => random_int(1, 2147483647),
            'type' => 96, 'supportsDynamicStreamID' => false,
        ]]])['streams'][0] ?? [];
        $this->dataPort = self::mediaPort($stream['dataPort'] ?? 0);
        $this->controlPort = self::mediaPort($stream['controlPort'] ?? 0);
        $this->plist('SETPEERSX', [$ourPeer, $tvPeer]);
        $until = hrtime(true) + 6500000000;
        while ($this->exchanges < 6 && hrtime(true) < $until) {
            $this->guard();
            $this->tick();
            usleep(1500);
        }
        self::need($this->exchanges >= 6, 'Apple TV hat den PTP-Takt nicht synchronisiert.');
    }

    private function connect(): void
    {
        $this->clock = "\x02" . random_bytes(7);
        $this->tcp = $this->tcp(7000);
        $this->address = explode(':', stream_socket_get_name($this->tcp, false), 2)[0];
        $this->url = 'rtsp://' . $this->address . '/' . random_int(1, 2147483647);
        $this->mono = hrtime(true);
        $this->wall = (int) round(microtime(true) * 1000000000);
        $info = self::decode($this->request('GET', '/info'));
        $id = strtoupper(str_replace(':', '', (string) ($info['deviceID'] ?? '')));
        self::need(preg_match('/\AAppleTV[0-9]+,[0-9]+\z/', (string) ($info['model'] ?? '')) === 1
            && $id === $this->receiverId, 'Empfängerkennung passt nicht zum gewählten Apple TV.');
    }

    public function pair(Closure $waitForPin): array
    {
        $this->connect();
        $headers = ['X-Apple-HKP: 3', 'Content-Type: application/octet-stream'];
        $this->request('POST', '/pair-pin-start', '', [...$headers, 'X-Apple-Client-Name: Symcon Musikzentrale'], true);
        $exchange = fn (array $tlv) => self::tlvRead($this->request('POST', '/pair-setup', self::tlv($tlv), $headers, true));
        $challenge = $exchange([0 => "\x00", 6 => "\x01"]);
        self::need(($challenge[6] ?? '') === "\x02" && !isset($challenge[7]), 'Apple TV hat die PIN-Anfrage abgewiesen.');
        $pin = $waitForPin();
        [$public, $proof, $serverProof, $session] = AppleTvSrp::client(
            $challenge[2] ?? '', $challenge[3] ?? '', $pin, random_bytes(32));
        $verified = $exchange([6 => "\x03", 3 => $public, 4 => $proof]);
        self::need(($verified[6] ?? '') === "\x04" && !isset($verified[7]) &&
            hash_equals($serverProof, $verified[4] ?? ''), 'Apple TV hat den PIN abgewiesen.');
        $id = self::uuid();
        $seed = random_bytes(32);
        $signing = sodium_crypto_sign_seed_keypair($seed);
        $pub = sodium_crypto_sign_publickey($signing);
        $hkdf = static fn (string $goal) => hash_hkdf(
            'sha512', $session, 32, 'Pair-Setup-' . $goal . '-Info', 'Pair-Setup-' . $goal . '-Salt');
        $sig = sodium_crypto_sign_detached($hkdf('Controller-Sign') . $id . $pub, sodium_crypto_sign_secretkey($signing));
        $m5 = sodium_crypto_aead_chacha20poly1305_ietf_encrypt(
            self::tlv([1 => $id, 3 => $pub, 10 => $sig]), '', "\0\0\0\0PS-Msg05", $hkdf('Encrypt'));
        $reply = $exchange([6 => "\x05", 5 => $m5]);
        self::need(($reply[6] ?? '') === "\x06" && !isset($reply[7]), 'Apple TV hat den Identitätsaustausch abgelehnt.');
        $clear = sodium_crypto_aead_chacha20poly1305_ietf_decrypt($reply[5] ?? '', '', "\0\0\0\0PS-Msg06", $hkdf('Encrypt'));
        self::need(is_string($clear), 'Kopplungsantwort konnte nicht entschlüsselt werden.');
        $peer = self::tlvRead($clear);
        self::need(isset($peer[1]) && strlen($peer[3] ?? '') === 32 && strlen($peer[10] ?? '') === 64
            && sodium_crypto_sign_verify_detached($peer[10], $hkdf('Accessory-Sign') . $peer[1] . $peer[3], $peer[3]),
            'Die Apple-TV-Signatur der Kopplung ist ungültig.');
        return [$peer[3], $seed, $peer[1], $id];
    }

    public function close(): void
    {
        if ($this->opened) {
            try {
                if ($this->nowPlaying) $this->mediaCommand(
                    ['type' => 'updateMRPlaybackState', 'params' => ['mrPlaybackState' => 0]], true);
            } catch (Throwable) {
            }
            try {
                $this->request('TEARDOWN', $this->url, '', [], false, 0.75);
            } catch (Throwable) {
            }
            $this->opened = false;
        }
        if (is_resource($this->events)) fclose($this->events);
        if (is_resource($this->tcp)) fclose($this->tcp);
        $this->event = $this->general = $this->audio = $this->control = null;
    }

    private function guard(): void
    {
        if (!(($this->active)())) throw new AppleTvPlaybackCancelled();
    }

    private static function mediaPort(mixed $port): int
    {
        self::need(is_int($port) && $port > 0 && $port <= 65535, 'Apple TV hat keinen Audioport geliefert.');
        return $port;
    }

    private function verify(#[SensitiveParameter] array $pair): string
    {
        [$peerKey, $seed, $peerId, $clientId] = $pair;
        $secret = random_bytes(32);
        $public = sodium_crypto_scalarmult_base($secret);
        $headers = ['X-Apple-HKP: 3', 'Content-Type: application/octet-stream'];
        $reply = self::tlvRead($this->request('POST', '/pair-verify',
            self::tlv([6 => "\x01", 3 => $public]), $headers, true));
        self::need(($reply[6] ?? '') === "\x02" && !isset($reply[7]) && strlen($reply[3] ?? '') === 32,
            'Pair Verify M2 abgelehnt.');
        $peerPublic = $reply[3];
        $shared = sodium_crypto_scalarmult($secret, $peerPublic);
        $key = hash_hkdf('sha512', $shared, 32, 'Pair-Verify-Encrypt-Info', 'Pair-Verify-Encrypt-Salt');
        $body = sodium_crypto_aead_chacha20poly1305_ietf_decrypt($reply[5] ?? '', '', "\0\0\0\0PV-Msg02", $key);
        self::need(is_string($body), 'Pair Verify M2 lässt sich nicht entschlüsseln.');
        $fields = self::tlvRead($body);
        self::need(($fields[1] ?? '') === $peerId && strlen($fields[10] ?? '') === 64
            && sodium_crypto_sign_verify_detached($fields[10], $peerPublic . $peerId . $public, $peerKey),
            'Signatur oder Identität des Apple TV stimmt nicht mit der gespeicherten Kopplung überein.');
        $signing = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
        $sig = sodium_crypto_sign_detached($public . $clientId . $peerPublic, $signing);
        $m3 = sodium_crypto_aead_chacha20poly1305_ietf_encrypt(self::tlv([1 => $clientId, 10 => $sig]),
            '', "\0\0\0\0PV-Msg03", $key);
        $m4 = self::tlvRead($this->request('POST', '/pair-verify', self::tlv([6 => "\x03", 5 => $m3]), $headers, true));
        self::need(($m4[6] ?? '') === "\x04" && !isset($m4[7]), 'Apple TV lehnt die Anmeldung ab.');
        $this->writeKey = hash_hkdf('sha512', $shared, 32, 'Control-Write-Encryption-Key', 'Control-Salt');
        $this->readKey = hash_hkdf('sha512', $shared, 32, 'Control-Read-Encryption-Key', 'Control-Salt');
        return $shared;
    }

    private static function tlv(array $values): string
    {
        $out = '';
        foreach ($values as $type => $value) {
            foreach (str_split($value, 255) as $chunk) {
                $out .= pack('CC', $type, strlen($chunk)) . $chunk;
            }
        }
        return $out;
    }

    private static function tlvRead(string $wire): array
    {
        $out = [];
        for ($pos = 0; $pos + 2 <= strlen($wire); $pos += 2 + $length) {
            $type = ord($wire[$pos]);
            $length = ord($wire[$pos + 1]);
            self::need($pos + 2 + $length <= strlen($wire), 'Ungültige HAP-Antwort.');
            $out[$type] = ($out[$type] ?? '') . substr($wire, $pos + 2, $length);
        }
        return $out;
    }

    private static function uuid(): string
    {
        $hex = strtoupper(bin2hex(random_bytes(16)));
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3)
            . '-8' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
    }

    private static function colon(string $bytes): string
    {
        return strtoupper(implode(':', str_split(bin2hex($bytes), 2)));
    }

    private function tcp(int $port): mixed
    {
        self::need($port > 0 && $port <= 65535, 'Ungültiger TCP-Port vom Apple TV.');
        $socket = @stream_socket_client('tcp://' . $this->host . ':' . $port, $code, $msg, 3);
        self::need(is_resource($socket), 'TCP-Verbindung zum Apple TV fehlgeschlagen.');
        stream_set_blocking($socket, false);
        return $socket;
    }

    private function udp(int $port): Socket
    {
        $socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        self::need($socket !== false && @socket_bind($socket, $this->address, $port)
            && socket_set_nonblock($socket),
            'UDP-Bindung fehlgeschlagen für Port ' . $port . '.');
        return $socket;
    }

    private function send(Socket $socket, int $port, string $packet): void
    {
        self::need(@socket_sendto($socket, $packet, strlen($packet), 0, $this->host, $port) === strlen($packet),
            'UDP-Paket konnte nicht an das Apple TV gesendet werden.');
    }

    private function request(string $verb, string $uri, string $body = '', array $headers = [],
                             bool $http = false, float $timeout = 5.0, bool $closing = false): string
    {
        $protocol = $http ? 'HTTP/1.1' : 'RTSP/1.0';
        $seq = $this->cseq;
        $headers[] = 'User-Agent: AirPlay/320.20';
        if ($http) {
            $headers[] = 'Host: ' . $this->host . ':7000';
            $headers[] = 'Connection: keep-alive';
        } else {
            $this->cseq++;
            $headers[] = 'CSeq: ' . $seq;
            $headers[] = 'DACP-ID: ' . strtoupper(bin2hex($this->clock));
            $headers[] = 'Active-Remote: 0';
        }
        $headers[] = 'Content-Length: ' . strlen($body);
        $out = "$verb $uri $protocol\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $body;
        if ($this->writeKey !== '') {
            $encoded = '';
            foreach (str_split($out, 1024) as $part) {
                $prefix = pack('v', strlen($part));
                $encoded .= $prefix . sodium_crypto_aead_chacha20poly1305_ietf_encrypt(
                    $part, $prefix, "\0\0\0\0" . pack('P', $this->writeNonce++), $this->writeKey);
            }
            $out = $encoded;
        }
        $deadline = microtime(true) + $timeout;
        while ($out !== '') {
            self::need(microtime(true) < $deadline, "$verb konnte nicht vollständig gesendet werden.");
            $sent = @fwrite($this->tcp, $out);
            self::need($sent !== false, "$verb konnte nicht gesendet werden.");
            $out = substr($out, $sent);
            if ($sent === 0) {
                usleep(1000);
            }
        }
        while (microtime(true) < $deadline) {
            if (!$closing && $verb !== 'TEARDOWN') $this->guard();
            $this->tick();
            $in = @fread($this->tcp, 16384);
            self::need(is_string($in) && ($in !== '' || !feof($this->tcp)), "$verb: Verbindung geschlossen.");
            if ($this->readKey === '') {
                $this->plain .= $in;
            } else {
                $this->wire .= $in;
                while (strlen($this->wire) >= 2) {
                    $size = unpack('v', $this->wire)[1];
                    self::need($size <= 1024, 'AirPlay-Kontrollkanal ist nicht korrekt verschlüsselt.');
                    $total = 18 + $size;
                    if (strlen($this->wire) < $total) {
                        break;
                    }
                    $chunk = sodium_crypto_aead_chacha20poly1305_ietf_decrypt(substr($this->wire, 2, $size + 16),
                        substr($this->wire, 0, 2), "\0\0\0\0" . pack('P', $this->readNonce++), $this->readKey);
                    self::need(is_string($chunk), 'AirPlay-Kontrollantwort lässt sich nicht entschlüsseln.');
                    $this->plain .= $chunk;
                    $this->wire = substr($this->wire, $total);
                }
            }
            self::need(strlen($this->plain) <= 65536, "$verb: Antwort zu gross.");
            $end = strpos($this->plain, "\r\n\r\n");
            if ($end !== false) {
                $head = substr($this->plain, 0, $end);
                preg_match('/^Content-Length:\h*(\d+)/mi', $head, $length);
                $length = (int) ($length[1] ?? 0);
                if (strlen($this->plain) >= $end + 4 + $length) {
                    $answer = substr($this->plain, $end + 4, $length);
                    $this->plain = substr($this->plain, $end + 4 + $length);
                    if (!$http && preg_match('/^CSeq:\h*(\d+)/mi', $head, $replySeq)
                        && (int) $replySeq[1] < $seq) continue;
                    preg_match('~^(?:HTTP|RTSP)/1\.[01] (\d{3})~', $head, $status);
                    self::need(isset($status[1]), "$verb: Ungültige Antwort.");
                    self::need($status[1] === '200', "$verb: HTTP/RTSP " . $status[1] . '.');
                    return $answer;
                }
            }
            usleep(950);
        }
        throw new RuntimeException("$verb $uri: keine Antwort.");
    }

    private function plist(string $verb, array $data): array
    {
        $answer = $this->request($verb, $this->url, self::encode($data), ['Content-Type: application/x-apple-binary-plist']);
        return $answer === '' ? [] : self::decode($answer);
    }

    private function now(): int
    {
        return $this->wall + hrtime(true) - $this->mono;
    }

    private static function ptpTs(int $ns): string
    {
        return substr(pack('J', intdiv($ns, 1000000000)), 2) . pack('N', $ns % 1000000000);
    }

    private function ptp(int $type, int $flags, int $sequence, int $interval, string $body, int $control = 0): string
    {
        return pack('CCnCCn', 0x10 | $type, 2, 34 + strlen($body), 0, 0, $flags)
            . str_repeat("\0", 12) . $this->clock . pack('nnCC', 0x8005, $sequence & 65535, $control, $interval & 255) . $body;
    }

    private function tick(): void
    {
        if ($this->event === null || $this->general === null) {
            return;
        }
        $now = hrtime(true);
        if ($now >= $this->announce) {
            $body = str_repeat("\0", 13) . hex2bin('800621436a80') . $this->clock
                . hex2bin('00002000080008') . $this->clock;
            $this->send($this->general, 320, $this->ptp(11, 0x0408, $this->announceSeq, 0, $body));
            $signaling = str_repeat("\0", 10)
                . hex2bin('00030016000d9300000100000301') . str_repeat("\0", 12)
                . hex2bin('00030020000d9300000500000301') . str_repeat("\0", 22);
            $this->send($this->general, 320, $this->ptp(12, 0x0408, $this->announceSeq++, -128, $signaling, 5));
            $this->announce = $now + 1000000000;
        }
        if ($now >= $this->sync) {
            $seq = $this->syncSeq++;
            $this->send($this->event, 319, $this->ptp(0, 0x0608, $seq, -3, str_repeat("\0", 10)));
            $body = self::ptpTs($this->now()) . hex2bin('0003001c0080c2000001') . str_repeat("\0", 22)
                . hex2bin('00030010000d93000004') . $this->clock . "\0\0";
            $this->send($this->general, 320, $this->ptp(8, 0x0408, $seq, -3, $body));
            $this->sync = $now + 125000000;
        }
        for ($i = 0; $i < 12; $i++) {
            $size = @socket_recvfrom($this->event, $packet, 512, 0, $source, $port);
            if ($size === false) {
                break;
            }
            if ($size >= 44 && $source === $this->host && (ord($packet[0]) & 15) === 1) {
                $seq = unpack('n', substr($packet, 30, 2))[1];
                $data = self::ptpTs($this->now()) . substr($packet, 20, 10);
                $this->send($this->general, 320, $this->ptp(9, 0x0608, $seq, -3, $data));
                $this->exchanges++;
            }
        }
    }

    public function volume(int $percent): void
    {
        $db = $percent === 0 ? -144.0 : -30.0 + 0.3 * max(0, min(100, $percent));
        $this->request('SET_PARAMETER', $this->url,
            'volume: ' . number_format($db, 2, '.', '') . "\r\n", ['Content-Type: text/parameters'], false, 0.75);
    }

    public function nowPlaying(array $track, float $position, string $artwork): void
    {
        // tvOS renders MediaRemote information carried by the encrypted /command channel.
        $name = 'Symcon Musikzentrale';
        $bundle = 'com.apple.Music';
        $device = self::protobuf([
            1 => $this->sessionId, 2 => $name, 3 => 'iPhone', 5 => $bundle, 7 => 1,
            8 => 139, 9 => 1, 10 => 1, 12 => $bundle, 13 => 1, 14 => 1, 17 => 2,
            19 => strtoupper(bin2hex($this->clock)), 21 => 1, 22 => 1,
            41 => $this->sessionId, 42 => $this->groupId,
        ]);
        $this->mediaCommand(['params' => ['data' => new AppleTvPlistData(
            self::protobuf([1 => 15, 20 => $device, 85 => self::uuid()]))]]);
        $prefix = 'kMRMediaRemoteNowPlayingInfo';
        $info = [
            $prefix . 'Title' => (string) ($track['title'] ?? ''),
            $prefix . 'Artist' => (string) ($track['artist'] ?? ''),
            $prefix . 'Album' => (string) ($track['album'] ?? ''),
            $prefix . 'ElapsedTime' => $position,
            $prefix . 'PlaybackRate' => 1.0,
            $prefix . 'DefaultPlaybackRate' => 1.0,
            $prefix . 'Timestamp' => new \DateTimeImmutable('+2 seconds'),
            $prefix . 'MediaType' => 'MRMediaRemoteMediaTypeMusic',
            $prefix . 'UniqueIdentifier' => random_int(1, PHP_INT_MAX),
        ];
        if (($track['duration'] ?? 0) > 0) $info[$prefix . 'Duration'] = (float) $track['duration'];
        $command = ['type' => 'updateMRNowPlayingInfo',
            'params' => ['type' => 'npi-text', 'mergePolicy' => 'replace', 'params' => $info]];
        $this->mediaCommand($command);
        $this->mediaCommand(['type' => 'updateMRPlaybackState', 'params' => ['mrPlaybackState' => 1]]);
        $this->nowPlaying = true;
        $this->mediaCommand(['type' => 'updateMRNowPlayingClient', 'params' => ['mrNowPlayingClient' =>
            new AppleTvPlistData(self::protobuf([1 => (int) getmypid(), 2 => $bundle, 7 => $name]))]]);
        if ($artwork !== '') {
            $command['params']['params'] += [
                $prefix . 'ArtworkIdentifier' => hash('sha256', $artwork),
                $prefix . 'ArtworkMIMEType' => 'image/jpeg',
                $prefix . 'ArtworkData' => new AppleTvPlistData($artwork),
            ];
            $this->mediaCommand($command);
        }
    }

    private function mediaCommand(array $command, bool $closing = false): void
    {
        $this->request('POST', '/command', self::encode($command),
            ['Content-Type: application/x-apple-binary-plist'], false, $closing ? 0.3 : 1.25, $closing);
    }

    private static function protobuf(array $fields): string
    {
        $message = '';
        foreach ($fields as $field => $value) {
            if (is_int($value)) {
                $message .= self::varint($field << 3) . self::varint($value);
            } else {
                $message .= self::varint(($field << 3) | 2) . self::varint(strlen($value)) . $value;
            }
        }
        return $message;
    }

    private static function varint(int $value): string
    {
        $out = '';
        while ($value >= 128) {
            $out .= chr(($value & 127) | 128);
            $value >>= 7;
        }
        return $out . chr($value);
    }

    public function play(Closure $read, Closure $progress): void
    {
        $rtp = random_int(100000, 0x7E000000);
        $sequence = random_int(0, 25000);
        $start = hrtime(true);
        $clockStart = $this->now();
        $interval = 352000000000 / 44100;
        $nextFeedback = $start + 2000000000;
        $drain = 0;
        $content = 0;
        for ($i = 0; $drain <= 265; $i++) {
            $due = $start + (int) round($i * $interval);
            while (hrtime(true) < $due) {
                $this->guard();
                $this->tick();
                usleep(800);
            }
            $this->guard();
            $this->tick();
            if ($i % 100 === 0) {
                $wall = $this->now();
                $playRtp = $rtp + (int) round(($wall - $clockStart - 2000000000) * 44100 / 1000000000);
                $sync = pack('nnNJN', $i === 0 ? 0x90d7 : 0x80d7, 6, $playRtp + 11035, $wall, $playRtp + 88210)
                    . $this->clock;
                $this->send($this->control, $this->controlPort, $sync);
            }
            $pcm = $drain > 0 ? null : $read(1408);
            if ($pcm === null) {
                $drain++;
            } else {
                $content += intdiv(strlen($pcm), 4);
            }
            $encoded = self::alac(str_pad($pcm ?? '', 1408, "\0"));
            $seq = ($sequence + $i) & 65535;
            $header = pack('CCnNN', 0x80, $i === 0 ? 0xE0 : 0x60, $seq, $rtp + $i * 352, 0);
            $nonce = str_repeat("\0", 4) . pack('P', $sequence + $i);
            $encrypted = sodium_crypto_aead_chacha20poly1305_ietf_encrypt($encoded, substr($header, 4), $nonce, $this->shared);
            $this->send($this->audio, $this->dataPort, $header . $encrypted . substr($nonce, 4));
            if ($i % 31 === 0) $progress(max(0, min($content, $i * 352 - 88200)) / 44100);
            if (hrtime(true) >= $nextFeedback) {
                $this->request('POST', '/feedback', '', [], false, 0.75);
                $nextFeedback += 2000000000;
            }
        }
    }

    // ALAC uncompressed stereo, 16-bit PCM L/R, 352 samples per RTP packet.
    private static function alac(string $wavSamples): string
    {
        $data = pack('n*', ...array_values(unpack('v*', $wavSamples)));
        $prefix = (0x100009 << 32) | 352;
        $out = substr(pack('J', $prefix << 9), 0, 6);
        $carry = $prefix & 127;
        for ($i = 0, $end = strlen($data); $i < $end; $i++) {
            $sample = ord($data[$i]);
            $out .= chr(($carry << 1) | ($sample >> 7));
            $carry = $sample & 127;
        }
        return $out . pack('n', ($carry << 9) | (7 << 6));
    }

    private static function encode(array $plist): string
    {
        $objects = [];
        $append = static function (mixed $item) use (&$objects, &$append): int {
            if (is_array($item)) {
                $list = array_is_list($item);
                $refs = '';
                if (!$list) {
                    foreach (array_keys($item) as $key) {
                        $refs .= pack('n', $append((string) $key));
                    }
                }
                foreach ($item as $child) {
                    $refs .= pack('n', $append($child));
                }
                $bytes = self::lengthPrefix($list ? 0xa0 : 0xd0, count($item)) . $refs;
            } elseif ($item instanceof AppleTvPlistData) {
                $bytes = self::lengthPrefix(0x40, strlen($item->bytes)) . $item->bytes;
            } elseif (is_string($item)) {
                if (preg_match('/[^\x00-\x7F]/', $item)) {
                    $utf16 = iconv('UTF-8', 'UTF-16BE', $item);
                    $bytes = self::lengthPrefix(0x60, intdiv(strlen($utf16), 2)) . $utf16;
                } else {
                    $bytes = self::lengthPrefix(0x50, strlen($item)) . $item;
                }
            } elseif (is_int($item)) {
                $bytes = "\x13" . pack('J', $item);
            } elseif (is_float($item)) {
                $bytes = "\x23" . pack('E', $item);
            } elseif ($item instanceof \DateTimeInterface) {
                $bytes = "\x33" . pack('E', (float) $item->format('U.u') - 978307200);
            } else {
                $bytes = $item === true ? "\x09" : "\x08";
            }
            $objects[] = $bytes;
            return count($objects) - 1;
        };
        $root = $append($plist);
        $blob = 'bplist00';
        $offsets = '';
        foreach ($objects as $object) {
            $offsets .= pack('N', strlen($blob));
            $blob .= $object;
        }
        return $blob . $offsets . str_repeat("\0", 6) . "\x04\x02"
            . pack('JJJ', count($objects), $root, strlen($blob));
    }

    private static function lengthPrefix(int $tag, int $count): string
    {
        if ($count < 15) return chr($tag | $count);
        return chr($tag | 15) . ($count <= 65535 ? "\x11" . pack('n', $count) : "\x12" . pack('N', $count));
    }

    private static function decode(string $input): array
    {
        self::need(str_starts_with($input, 'bplist00') && strlen($input) >= 40, 'Binäre AirPlay-Antwort fehlt.');
        $trailer = unpack('x6/CoffsetSize/CrefSize/Jcount/Jroot/Jtable', substr($input, -32));
        self::need($trailer['count'] <= 2048 && $trailer['count'] > 0
            && $trailer['table'] >= 8 && $trailer['table'] + $trailer['count'] * $trailer['offsetSize'] <= strlen($input) - 32
            && in_array($trailer['offsetSize'], [1, 2, 4, 8], true) && in_array($trailer['refSize'], [1, 2, 4, 8], true),
            'Ungültige AirPlay-Objekttabelle.');
        $number = static function (int $pos, int $size) use ($input): int {
            self::need($pos >= 0 && $size > 0 && $pos + $size <= strlen($input), 'Ungültiger Plist-Wert.');
            return unpack('J', str_pad(substr($input, $pos, min(8, $size)), 8, "\0", STR_PAD_LEFT))[1];
        };
        $read = static function (int $index, int $depth = 0) use (&$read, $input, $trailer, $number): mixed {
            self::need($index >= 0 && $index < $trailer['count'] && $depth < 18, 'Ungültige AirPlay-Objektreferenz.');
            $pos = $number($trailer['table'] + $index * $trailer['offsetSize'], $trailer['offsetSize']);
            self::need($pos >= 8 && $pos < $trailer['table'], 'Ungültiger AirPlay-Objektoffset.');
            $tag = ord($input[$pos++]);
            $type = $tag >> 4;
            $count = $tag & 15;
            if ($type === 0) return $tag === 9;
            if ($type === 1) return $number($pos, 1 << $count);
            if ($type === 2 || $type === 3) return null;
            if ($count === 15) {
                $lengthTag = ord($input[$pos++]);
                self::need(($lengthTag >> 4) === 1 && ($lengthTag & 15) <= 3, 'Ungültige AirPlay-Objektlänge.');
                $size = 1 << ($lengthTag & 15);
                $count = $number($pos, $size);
                $pos += $size;
            }
            self::need($count >= 0 && $count <= 16384, 'AirPlay-Objekt zu gross.');
            if (in_array($type, [4, 5, 6], true)) {
                $value = substr($input, $pos, $count * ($type === 6 ? 2 : 1));
                return $type === 6 ? iconv('UTF-16BE', 'UTF-8', $value) : $value;
            }
            if ($type !== 10 && $type !== 13) return null;
            $result = [];
            $ref = $trailer['refSize'];
            for ($i = 0; $i < $count; $i++) {
                $child = $number($pos + $i * $ref, $ref);
                if ($type === 10) {
                    $result[] = $read($child, $depth + 1);
                } else {
                    $key = $read($child, $depth + 1);
                    self::need(is_string($key), 'Ungültiger AirPlay-Objektschlüssel.');
                    $value = $number($pos + ($count + $i) * $ref, $ref);
                    $result[$key] = $read($value, $depth + 1);
                }
            }
            return $result;
        };
        $value = $read($trailer['root']);
        self::need(is_array($value), 'AirPlay-Antwort enthält keine Parameter.');
        return $value;
    }
}

final class AppleTvPlistData
{
    public function __construct(public readonly string $bytes) {}
}

final class AppleTvPlaybackCancelled extends RuntimeException {}
