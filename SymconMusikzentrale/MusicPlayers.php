<?php
declare(strict_types=1);

namespace SymconMusic;

use RuntimeException;

final class MusicPlayers
{
    private MusicNetwork $net;

    public function __construct(MusicNetwork $network)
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
        $base = MusicNetwork::endpoint($address);
        $host = parse_url($base, PHP_URL_HOST);
        $sonos = 'http://' . $host . ':1400';
        $descriptionByPort = (int) parse_url($description, PHP_URL_PORT);
        if ($description === '' || $descriptionByPort === 1400) {
            try {
                $xml = MusicNetwork::xml($this->net->request($sonos . '/xml/device_description.xml', null, [], [], 800)['body']);
                $uid = preg_replace('/^uuid:/', '', MusicNetwork::node($xml, 'UDN'));
                if (str_contains(strtolower(MusicNetwork::node($xml, 'manufacturer')), 'sonos') &&
                    preg_match('/\ARINCON_[0-9A-Za-z]+\z/', $uid)) {
                    return [
                        'id' => self::id('sonos', $uid), 'uid' => $uid, 'provider' => 'sonos', 'url' => $sonos,
                        'name' => 'Sonos ' . (MusicNetwork::node($xml, 'roomName') ?: MusicNetwork::node($xml, 'friendlyName')),
                        'model' => MusicNetwork::node($xml, 'modelName'),
                        'av' => $sonos . '/MediaRenderer/AVTransport/Control',
                        'render' => $sonos . '/MediaRenderer/RenderingControl/Control', 'available' => true,
                    ];
                }
            } catch (RuntimeException) {
                // Continue with Bose identity verification.
            }
        }
        $base = 'http://' . $host . ':8090';
        $info = MusicNetwork::xml($this->net->request($base . '/info', null, [], [], 800)['body']);
        $uid = (string) ($info['deviceID'] ?? '');
        $name = MusicNetwork::node($info, 'name');
        $model = MusicNetwork::node($info, 'type');
        if ($info->getName() !== 'info' || !preg_match('/\A[A-Za-z0-9:-]{6,48}\z/', $uid) ||
            stripos($model, 'SoundTouch') === false) {
            throw new RuntimeException('Kein kompatibler Sonos- oder Bose-SoundTouch-Player erreichbar.');
        }
        $target = [
            'id' => self::id('bose', $uid), 'uid' => $uid, 'provider' => 'bose',
            'name' => $name !== '' ? 'Bose ' . $name : 'Bose SoundTouch', 'url' => $base, 'available' => true,
            'model' => $model,
            'av' => 'http://' . $host . ':8091/AVTransport/Control',
        ];
        if ($description !== '' && MusicNetwork::localResource($base, $description) === $description) {
            try {
                $xml = MusicNetwork::xml($this->net->request($description, null, [], [], 800)['body']);
                $parts = parse_url($description);
                $upnpBase = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
                foreach ($xml->xpath('//*[local-name()="service"]') ?: [] as $service) {
                    $fields = $service->children($service->getNamespaces()[''] ?? '');
                    if ((string) $fields->serviceType === 'urn:schemas-upnp-org:service:AVTransport:1') {
                        $address = MusicNetwork::localResource($upnpBase, (string) $fields->controlURL);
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
        $xml = MusicNetwork::xml(MusicNetwork::node($reply, 'ZoneGroupState'));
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

    private static function state(string $state): string
    {
        return match ($state) {
            'PLAYING', 'PLAY_STATE', 'play' => 'playing',
            'PAUSED_PLAYBACK', 'PAUSE_STATE', 'pause' => 'paused',
            'TRANSITIONING', 'BUFFERING_STATE' => 'buffering',
            'STOPPED', 'STOP_STATE', 'NO_MEDIA_PRESENT', 'INVALID_PLAY_STATUS', 'STANDBY', 'stop' => 'stopped',
            default => 'unavailable',
        };
    }

    public function status(array $target, array $source, array $reader, bool $metadata = true, array $previous = []): array
    {
        if ($target['provider'] === 'lms') {
            $status = $this->net->lms($source, $target['uid'], ['status', '-', 1, 'tags:alcJjKN'], 850);
            if (isset($status['player_connected']) && !$status['player_connected']) throw new RuntimeException('Player getrennt.');
            $track = $status['playlist_loop'][0] ?? [];
            $station = (string) ($status['remote_title'] ?? $track['remote_title'] ?? '');
            $cover = '';
            if ($station === '') {
                $cover = MusicNetwork::localResource($source['url'], (string) ($track['artwork_url'] ?? ''));
                if ($cover === '') {
                    foreach (['coverid', 'artwork_track_id', 'id'] as $key) {
                        $id = (string) ($track[$key] ?? '');
                        if (!preg_match('/\A[0-9a-f]{1,32}\z/i', $id)) continue;
                        $cover = $source['url'] . '/music/' . $id . '/cover.jpg';
                        break;
                    }
                }
            }
            return [
                'state' => !empty($status['waitingToPlay']) ? 'buffering' : self::state((string) ($status['mode'] ?? '')),
                'title' => (string) ($track['title'] ?? $status['current_title'] ?? ''),
                'artist' => (string) ($track['artist'] ?? ''), 'album' => (string) ($track['album'] ?? ''),
                'station' => $station, 'radio_text' => $station !== '' ? (string) ($status['current_title'] ?? '') : '',
                'cover_url' => $cover,
                'volume' => self::level($status['mixer volume'] ?? null),
                'master' => (string) ($status['sync_master'] ?? ''), 'slaves' => (string) ($status['sync_slaves'] ?? ''),
            ];
        }
        if ($target['provider'] === 'bose') {
            $now = MusicNetwork::xml($this->net->request($target['url'] . '/now_playing', null, [], [], 900)['body']);
            $sourceName = (string) ($now['source'] ?? '');
            $volume = MusicNetwork::xml($this->net->request($target['url'] . '/volume', null, [], [], 700)['body']);
            $status = $sourceName === 'STANDBY' || $now->getName() === 'nowPlaying' && $sourceName === ''
                ? 'stopped' : self::state(MusicNetwork::node($now, 'playStatus'));
            $uri = (string) ($now->ContentItem['location'] ?? '');
            if ($sourceName === 'UPNP' && MusicNetwork::mediaUrl($uri) === '') {
                try {
                    $position = $this->net->soap($target, 'AVTransport', 'GetPositionInfo', ['InstanceID' => 0], 650);
                    $uri = MusicNetwork::node($position, 'TrackURI');
                } catch (RuntimeException) {}
            }
            return [
                'state' => $status, 'title' => MusicNetwork::node($now, 'track'), 'artist' => MusicNetwork::node($now, 'artist'),
                'album' => MusicNetwork::node($now, 'album'), 'volume' => self::level(MusicNetwork::node($volume, 'actualvolume')),
                'station' => MusicNetwork::node($now, 'stationName'),
                'cover_url' => MusicNetwork::localResource($target['url'], MusicNetwork::node($now, 'art')),
                'uri' => $uri, 'position' => (float) ($now->time ?? 0),
                'duration' => (float) ($now->time['total'] ?? 0), 'source' => $sourceName,
            ];
        }
        $status = $this->sonosTransportState($reader);
        $row = ['state' => $status];
        try {
            $row['volume'] = $this->readVolume($target, $source);
        } catch (RuntimeException) {}
        if (!$metadata || !in_array($status, ['playing', 'paused', 'buffering'], true)) return $row;
        try {
            $position = $this->net->soap($reader, 'AVTransport', 'GetPositionInfo', ['InstanceID' => 0], 700);
        } catch (RuntimeException) {
            return $row;
        }
        $uri = MusicNetwork::node($position, 'TrackURI');
        if (str_starts_with($uri, 'x-sonos-htastream:')) return $row + ['title' => 'TV', 'uri' => $uri];
        if (preg_match('/\A(?:x-sonos-vli|x-sonos-airplay):/i', $uri)) $row['playback_source'] = 'airplay';
        $track = self::sonosMetadata(MusicNetwork::node($position, 'TrackMetaData'));
        $radio = preg_match('~\A(?:(?:x-rincon-mp3radio|x-sonosapi-(?:stream|radio|hls)):|(?:aac|mp3)://https?://)~i', $uri) ||
            str_contains($track['class'], 'audioBroadcast');
        if ($radio) {
            $station = self::radioLabel($track['title']) && str_contains($track['class'], 'audioBroadcast') ? $track['title'] : '';
            if ($station === '' && $uri !== '' && ($previous['uri'] ?? '') === $uri && !empty($previous['station_verified']) &&
                self::radioLabel((string) ($previous['station'] ?? ''))) {
                $station = $previous['station'];
            }
            if ($station === '') {
                try {
                    $media = $this->net->soap($reader, 'AVTransport', 'GetMediaInfo', ['InstanceID' => 0], 700);
                    $metadata = self::sonosMetadata(MusicNetwork::node($media, 'CurrentURIMetaData'));
                    $station = self::radioLabel($metadata['title']) ? $metadata['title'] : '';
                } catch (RuntimeException) {}
            }
            return $row + [
                'station' => $station ?: (self::radioLabel($track['show']) ? $track['show'] : 'Radio'),
                'station_verified' => $station !== '',
                'radio_text' => self::radioLabel($track['text']) ? $track['text'] : '',
                'uri' => $uri,
            ];
        }
        return $row + [
            'title' => $track['title'], 'album' => $track['album'], 'artist' => $track['artist'], 'uri' => $uri,
            'cover_url' => $track['cover'],
            'cover_base' => $reader['url'],
        ];
    }

    private static function sonosMetadata(string $raw): array
    {
        $tags = ['title' => 'title', 'album' => 'album', 'artist' => 'creator', 'class' => 'class',
            'show' => 'radioShowMd', 'text' => 'streamContent', 'cover' => 'albumArtURI'];
        $fields = array_fill_keys(array_keys($tags), '');
        if ($raw === '' || $raw === 'NOT_IMPLEMENTED') return $fields;
        try {
            $xml = MusicNetwork::xml($raw);
            foreach ($tags as $key => $tag) $fields[$key] = trim(MusicNetwork::node($xml, $tag));
            if ($fields['artist'] === '') $fields['artist'] = MusicNetwork::node($xml, 'artist');
        } catch (RuntimeException) {}
        return $fields;
    }

    private static function radioLabel(string $text): bool
    {
        return $text !== '' && strcasecmp($text, 'Radio') !== 0 && !preg_match('/\A[0-9]+\z/', $text);
    }

    public function sonosTransportState(array $target): string
    {
        $reply = $this->net->soap($target, 'AVTransport', 'GetTransportInfo', ['InstanceID' => 0], 700);
        return self::state(MusicNetwork::node($reply, 'CurrentTransportState'));
    }

    public function readVolume(array $target, array $source): ?int
    {
        if ($target['provider'] === 'lms') return $this->status($target, $source, $target, false)['volume'];
        if ($target['provider'] === 'bose') {
            $reply = MusicNetwork::xml($this->net->request($target['url'] . '/volume', null, [], [], 700)['body']);
            return self::level(MusicNetwork::node($reply, 'actualvolume'));
        }
        $reply = $this->net->soap($target, 'RenderingControl', 'GetVolume', ['InstanceID' => 0, 'Channel' => 'Master'], 700);
        return self::level(MusicNetwork::node($reply, 'CurrentVolume'));
    }

    private static function level($volume): ?int
    {
        return is_numeric($volume) && $volume >= 0 && $volume <= 100 ? (int) round((float) $volume) : null;
    }

    private function av(array $target, string $command, array $arguments = []): void
    {
        $this->net->soap($target, 'AVTransport', $command, ['InstanceID' => 0] + $arguments);
    }

    private function boseWrite(array $target, string $path, string $xml): void
    {
        $this->net->request($target['url'] . $path, $xml, ['Content-Type: application/xml']);
    }

    public function transport(array $target, array $source, string $command): void
    {
        if ($target['provider'] === 'lms') {
            $args = match ($command) {
                'start' => ['play'], 'pause' => ['pause', 1], 'stop' => ['stop'],
                'next' => ['playlist', 'index', '+1'], 'previous' => ['playlist', 'index', '-1'],
            };
            $this->net->lms($source, $target['uid'], $args);
            return;
        }
        if ($target['provider'] === 'bose') {
            $key = match ($command) {
                'start' => 'PLAY', 'pause' => 'PAUSE', 'stop' => 'STOP', 'next' => 'NEXT_TRACK', 'previous' => 'PREV_TRACK',
            };
            foreach (['press', 'release'] as $state) {
                $this->boseWrite($target, '/key', '<key state="' . $state . '" sender="Gabbo">' . $key . '</key>');
            }
            return;
        }
        $verb = match ($command) {'start' => 'Play', 'previous' => 'Previous', default => ucfirst($command)};
        $this->av($target, $verb, $verb === 'Play' ? ['Speed' => 1] : []);
    }

    public function volume(array $target, array $source, int $value): void
    {
        if ($target['provider'] === 'lms') {
            $this->net->lms($source, $target['uid'], ['mixer', 'volume', $value]);
        } elseif ($target['provider'] === 'bose') {
            $this->boseWrite($target, '/volume', '<volume>' . $value . '</volume>');
        } else {
            $this->net->soap($target, 'RenderingControl', 'SetVolume', ['InstanceID' => 0, 'Channel' => 'Master', 'DesiredVolume' => $value]);
        }
    }

    public function grouping(array $master, array $member, array $source, bool $join): void
    {
        if ($master['provider'] === 'lms') {
            $this->net->lms($source, $join ? $master['uid'] : $member['uid'], ['sync', $join ? $member['uid'] : '-']);
        } elseif ($join) {
            $this->av($member, 'SetAVTransportURI', ['CurrentURI' => 'x-rincon:' . $master['uid'], 'CurrentURIMetaData' => '']);
        } else {
            $this->av($member, 'BecomeCoordinatorOfStandaloneGroup');
        }
    }

    public function handOverSonosGroup(array $coordinator, array $successor): void
    {
        $this->av($coordinator, 'DelegateGroupCoordinationTo', [
            'NewCoordinator' => $successor['uid'],
            'RejoinGroup' => 0,
        ]);
    }

    private static function didl(array $item): string
    {
        $header = '<DIDL-Lite xmlns="urn:schemas-upnp-org:metadata-1-0/DIDL-Lite/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:upnp="urn:schemas-upnp-org:metadata-1-0/upnp/">';
        $text = '';
        foreach (['title' => 'dc:title', 'artist' => 'dc:creator', 'album' => 'upnp:album', 'cover_url' => 'upnp:albumArtURI'] as $key => $tag) {
            if (($item[$key] ?? '') !== '') $text .= '<' . $tag . '>' . MusicNetwork::escape($item[$key]) . '</' . $tag . '>';
        }
        $radio = $item['kind'] === 'station';
        $text .= '<upnp:class>object.item.audioItem.' . ($radio ? 'audioBroadcast' : 'musicTrack') . '</upnp:class>';
        if (!$radio) {
            $format = ($item['format'] ?? '') ?: pathinfo((string) parse_url($item['url'], PHP_URL_PATH), PATHINFO_EXTENSION);
            $mime = match (strtolower($format)) {
                'mp3' => 'audio/mpeg',
                'aac', 'adts' => 'audio/aac',
                'm4a', 'mp4', 'alac' => 'audio/mp4',
                'flc', 'flac' => 'audio/flac',
                'ogg', 'oga', 'ops', 'opus' => 'audio/ogg',
                'wav', 'wave', 'pcm' => 'audio/wav',
                'aif', 'aiff' => 'audio/aiff',
                'wma', 'asf' => 'audio/x-ms-wma',
                default => '*',
            };
            $text .= '<res protocolInfo="http-get:*:' . $mime . ':*">' . MusicNetwork::escape($item['url']) . '</res>';
        }
        return $header . '<item id="0" parentID="0" restricted="1">' . $text . '</item></DIDL-Lite>';
    }

    public function play(array $target, array $lms, array $source, array $items, string $lmsPlaylist = ''): void
    {
        if ($target['provider'] === 'lms') {
            if ($lmsPlaylist !== '') {
                $this->net->lms($lms, $target['uid'], ['playlistcontrol', 'cmd:load', 'playlist_id:' . $lmsPlaylist]);
                return;
            }
            foreach ($items as $index => $track) {
                if ($source['id'] === ($target['source_id'] ?? '') && $source['provider'] === 'lms') {
                    $args = ['playlistcontrol', 'cmd:' . ($index === 0 ? 'load' : 'add'), 'track_id:' . $track['id']];
                } else {
                    $args = ['playlist', $index === 0 ? 'play' : 'add', $track['url'], $track['title']];
                }
                $this->net->lms($lms, $target['uid'], $args);
            }
            return;
        }
        $item = $items[0];
        if ($target['provider'] === 'bose' || $item['kind'] === 'station') {
            if ($target['provider'] === 'bose') $this->requireStandaloneBose($target);
            $uri = $item['url'];
            if ($target['provider'] === 'sonos' && str_starts_with($uri, 'http://')) $uri = 'x-rincon-mp3radio://' . substr($uri, 7);
            $this->av($target, 'SetAVTransportURI', ['CurrentURIMetaData' => $target['provider'] === 'bose' ? '' : self::didl($item), 'CurrentURI' => $uri]);
            $this->av($target, 'Play', ['Speed' => 1]);
            return;
        }
        $this->av($target, 'RemoveAllTracksFromQueue');
        foreach ($items as $track) {
            $this->av($target, 'AddURIToQueue', [
                'EnqueuedURI' => $track['url'], 'EnqueuedURIMetaData' => self::didl($track),
                'DesiredFirstTrackNumberEnqueued' => 0, 'EnqueueAsNext' => 0,
            ]);
        }
        $this->av($target, 'SetAVTransportURI', ['CurrentURI' => 'x-rincon-queue:' . $target['uid'] . '#0', 'CurrentURIMetaData' => '']);
        $this->av($target, 'SetPlayMode', ['NewPlayMode' => 'NORMAL']);
        $this->av($target, 'Seek', ['Unit' => 'TRACK_NR', 'Target' => 1]);
        $this->av($target, 'Play', ['Speed' => 1]);
    }

    private function requireStandaloneBose(array $target): void
    {
        $zone = MusicNetwork::xml($this->net->request($target['url'] . '/getZone', null, [], [], 900)['body']);
        $master = (string) ($zone['master'] ?? '');
        if ($zone->getName() !== 'zone' || ($master !== '' && strcasecmp($master, $target['uid']) !== 0)) {
            throw new RuntimeException('Bitte ein einzelnes Bose-Gerät statt einer Gruppe wählen.');
        }
        foreach ($zone->member as $member) {
            if (strcasecmp((string) $member, $target['uid']) !== 0) {
                throw new RuntimeException('Bitte ein einzelnes Bose-Gerät statt einer Gruppe wählen.');
            }
        }
    }
}
