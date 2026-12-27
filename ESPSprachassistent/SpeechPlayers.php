<?php
declare(strict_types=1);

namespace EspSpeech;

use RuntimeException;

final class SpeechPlayers
{
    private SpeechNetwork $net;

    public function __construct(SpeechNetwork $network)
    {
        $this->net = $network;
    }

    public static function id(string $provider, string $identity): string
    {
        return $provider . '-' . substr(hash('sha256', strtolower($identity)), 0, 24);
    }

    public function discoverLms(array $server): array
    {
        $result = $this->net->lms($server, '', ['players', 0, 100]);
        $targets = [];
        foreach ($result['players_loop'] ?? [] as $player) {
            $uid = (string) ($player['playerid'] ?? '');
            if (!preg_match('~\A[0-9a-f]{2}(?::[0-9a-f]{2}){5}\z~i', $uid)) continue;
            $id = self::id('lms', $server['url'] . '|' . $uid);
            $targets[$id] = [
                'id' => $id, 'uid' => $uid, 'provider' => 'lms', 'name' => (string) ($player['name'] ?? $uid),
                'url' => $server['url'], 'source_id' => $server['id'],
                'model' => trim((string) ($player['modelname'] ?? '')) ?: (string) ($player['model'] ?? ''),
                'available' => (bool) ($player['connected'] ?? true),
            ];
        }
        return $targets;
    }

    public function describe(string $address, string $description = ''): array
    {
        $base = SpeechNetwork::endpoint($address);
        $host = parse_url($base, PHP_URL_HOST);
        $sonos = 'http://' . $host . ':1400';
        $descriptionByPort = (int) parse_url($description, PHP_URL_PORT);
        if ($description === '' || $descriptionByPort === 1400) {
            try {
                $xml = SpeechNetwork::xml($this->net->request($sonos . '/xml/device_description.xml', null, [], [], 800)['body']);
                $uid = preg_replace('/^uuid:/', '', SpeechNetwork::node($xml, 'UDN'));
                if (str_contains(strtolower(SpeechNetwork::node($xml, 'manufacturer')), 'sonos') &&
                    preg_match('/\ARINCON_[0-9A-Za-z]+\z/', $uid)) {
                    return [
                        'id' => self::id('sonos', $uid), 'uid' => $uid, 'provider' => 'sonos', 'url' => $sonos,
                        'name' => 'Sonos ' . (SpeechNetwork::node($xml, 'roomName') ?: SpeechNetwork::node($xml, 'friendlyName')),
                        'model' => SpeechNetwork::node($xml, 'modelName'),
                        'av' => $sonos . '/MediaRenderer/AVTransport/Control',
                        'render' => $sonos . '/MediaRenderer/RenderingControl/Control', 'available' => true,
                    ];
                }
            } catch (RuntimeException) {
                // Continue with Bose identity verification.
            }
        }
        $base = 'http://' . $host . ':8090';
        $info = SpeechNetwork::xml($this->net->request($base . '/info', null, [], [], 800)['body']);
        $uid = (string) ($info['deviceID'] ?? '');
        $name = SpeechNetwork::node($info, 'name');
        $model = SpeechNetwork::node($info, 'type');
        if ($info->getName() !== 'info' || !preg_match('/\A[0-9A-Fa-f]{12}\z/', $uid) ||
            stripos($model, 'SoundTouch') === false) {
            throw new RuntimeException('Kein kompatibler Sonos- oder Bose-SoundTouch-Player erreichbar.');
        }
        $target = [
            'id' => self::id('bose', $uid), 'uid' => $uid, 'provider' => 'bose',
            'name' => $name !== '' ? 'Bose ' . $name : 'Bose SoundTouch', 'url' => $base, 'available' => true,
            'model' => $model,
            'av' => 'http://' . $host . ':8091/AVTransport/Control',
        ];
        if ($description !== '' && SpeechNetwork::localResource($base, $description) === $description) {
            try {
                $xml = SpeechNetwork::xml($this->net->request($description, null, [], [], 800)['body']);
                $parts = parse_url($description);
                $upnpBase = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
                foreach ($xml->xpath('//*[local-name()="service"]') ?: [] as $service) {
                    $fields = $service->children($service->getNamespaces()[''] ?? '');
                    if ((string) $fields->serviceType === 'urn:schemas-upnp-org:service:AVTransport:1') {
                        $address = SpeechNetwork::localResource($upnpBase, (string) $fields->controlURL);
                        if ($address !== '') $target['av'] = $address;
                        break;
                    }
                }
            } catch (RuntimeException) {}
        }
        return $target;
    }

    public function sonosGroups(array $target, ?array &$satellites = null): array
    {
        $reply = $this->net->soap($target, 'ZoneGroupTopology', 'GetZoneGroupState', [], 900);
        $xml = SpeechNetwork::xml(SpeechNetwork::node($reply, 'ZoneGroupState'));
        $groups = [];
        $satellites = [];
        foreach ($xml->xpath('//*[local-name()="ZoneGroup"]') ?: [] as $group) {
            $leader = (string) $group['Coordinator'];
            $members = [];
            foreach ($group->xpath('.//*[local-name()="ZoneGroupMember" or local-name()="Satellite"]') ?: [] as $member) {
                $uid = (string) $member['UUID'];
                if (!preg_match('/\ARINCON_[0-9A-Za-z]+\z/', $uid)) continue;
                if ($member->getName() === 'Satellite' || (string) $member['Invisible'] === '1') {
                    $satellites[] = self::id('sonos', $uid);
                    continue;
                }
                $members[$uid] = (string) $member['Location'];
            }
            if (isset($members[$leader])) $groups[$leader] = $members;
        }
        return $groups;
    }


    public function scan(): array
    {
        $targets = $servers = $hidden = $seen = [];
        $candidates = $this->net->discover();
        $deadline = microtime(true) + 10;
        foreach ($candidates as $candidate) {
            if (microtime(true) >= $deadline) throw new RuntimeException('Zeitlimit bei der Suche erreicht.');
            $url = $candidate['url'];
            $host = parse_url($url, PHP_URL_HOST);
            if (!SpeechNetwork::isLocalIp((string) $host)) continue;
            try {
                if ($candidate['provider'] === 'lms') {
                    $server = ['url' => $url, 'user' => '', 'password' => ''];
                    $players = $this->discoverLms($server + ['id' => $url]);
                    foreach ($players as $id => $player) {
                        if (!$player['available']) continue;
                        $servers[$url] = $server;
                        $targets[$id] = ['provider' => 'lms', 'uuid' => $player['uid'],
                            'name' => $player['name'], 'server' => $url];
                    }
                } elseif ($candidate['provider'] === 'upnp') {
                    $key = $host . ':' . parse_url($url, PHP_URL_PORT);
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;
                    $player = $this->describe('http://' . $host, $url);
                    $targets[$player['id']] = ['provider' => $player['provider'], 'uuid' => $player['uid'],
                        'name' => $player['name'], 'host' => $host];
                    if ($player['provider'] === 'sonos') {
                        $satellites = [];
                        $this->sonosGroups($player, $satellites);
                        $hidden += array_fill_keys($satellites, true);
                    }
                }
            } catch (RuntimeException) {
                // Individual devices may be offline or require credentials.
            }
        }
        $targets = array_diff_key($targets, $hidden);
        if (count($targets) > 24 || count($servers) > 4) {
            throw new RuntimeException('Mehr als 24 Ziele oder 4 LMS-Server gefunden. Bitte in der Musikzentrale auswählen.');
        }
        return ['targets' => array_values($targets), 'servers' => array_values($servers)];
    }
}
