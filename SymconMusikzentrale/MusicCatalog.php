<?php
declare(strict_types=1);

namespace SymconMusic;

use RuntimeException;

final class MusicCatalog
{
    public const RADIO = ['id' => 'radio', 'name' => 'Radio Browser', 'provider' => 'radio'];
    private const KINDS = ['artist' => ['artists', 'artist', 8], 'album' => ['albums', 'album', 9],
        'track' => ['titles', 'title', 10], 'playlist' => ['playlists', 'playlist', 15]];
    private const PAGE = 30;
    public const QUEUE_LIMIT = 50;
    private MusicNetwork $network;

    public function __construct(MusicNetwork $network)
    {
        $this->network = $network;
    }

    public function probe(array $server): void
    {
        if ($server['provider'] === 'lms') {
            $this->network->lms($server, '', ['version', '?']);
        } else {
            $this->plex($server, '/library/sections');
        }
    }

    private function plex(array $source, string $path): array
    {
        $headers = ['X-Plex-Client-Identifier: symcon-musikzentrale', 'X-Plex-Product: Symcon Musikzentrale'];
        if (($source['token'] ?? '') !== '') $headers[] = 'X-Plex-Token: ' . $source['token'];
        $result = $this->network->json($source['url'] . $path, null, $headers);
        if (!is_array($result['MediaContainer'] ?? null)) {
            throw new RuntimeException('Die Adresse liefert keine Plex-Bibliothek.');
        }
        return $result['MediaContainer'];
    }

    private function radio(string $path): array
    {
        foreach ($this->network->radioHosts() as $host) {
            try {
                return $this->network->json('https://' . $host . '/json/stations/' . $path, null,
                    ['User-Agent: SymconMusikzentrale/0.2.24'], [], 2300);
            } catch (RuntimeException $error) {
                $failure = $error;
            }
        }
        throw $failure ?? new RuntimeException('Radio Browser ist gerade nicht erreichbar.');
    }

    public static function catalogId(string $id, bool $radio = false): string
    {
        $pattern = $radio ? '~\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z~i' : '~\A[0-9]{1,18}\z~';
        if (!preg_match($pattern, $id)) throw new RuntimeException('Ungültige Musikauswahl.');
        return $id;
    }

    private function page(array $source, string $kind, int $offset, int $limit, string $query = '', string $parentKind = '', string $parent = ''): array
    {
        if ($source['provider'] === 'radio') {
            if ($kind !== 'station') return [[], false];
            $reply = $this->radio('search?' . http_build_query([
                'name' => $query, 'hidebroken' => 'true', 'order' => 'votes', 'reverse' => 'true',
                'offset' => $offset, 'limit' => $limit + 1,
            ], '', '&', PHP_QUERY_RFC3986));
            $rows = array_values(array_filter($reply, static fn ($r) => is_array($r) && !empty($r['stationuuid'])));
            return [array_map(fn ($r) => $this->result($source, $kind, $r), array_slice($rows, 0, $limit)), count($reply) > $limit];
        }
        if (!isset(self::KINDS[$kind])) return [[], false];
        [$command, , $plexType] = self::KINDS[$kind];
        if ($parentKind === 'playlist') {
            [$rows, $more] = $this->playlistTracks($source, self::catalogId($parent), $offset, $limit);
        } elseif ($source['provider'] === 'plex' && $kind === 'playlist') {
            $result = $this->plex($source, '/playlists?playlistType=audio&type=15');
            $matches = array_values(array_filter($result['Metadata'] ?? [], static function (array $row) use ($query): bool {
                if (($row['playlistType'] ?? '') !== 'audio') return false;
                $title = (string) ($row['title'] ?? '');
                return $query === '' || (function_exists('mb_stripos') ? mb_stripos($title, $query, 0, 'UTF-8') !== false
                    : stripos($title, $query) !== false);
            }));
            $rows = array_slice($matches, $offset, $limit);
            $more = count($matches) > $offset + $limit;
        } elseif ($source['provider'] === 'plex') {
            $parameters = ['X-Plex-Container-Start' => $offset, 'X-Plex-Container-Size' => $limit + 1];
            if ($parent !== '') {
                $path = '/library/metadata/' . self::catalogId($parent) .
                    ($parentKind === 'artist' && $kind === 'track' ? '/allLeaves' : '/children');
            } else {
                $path = '/library/all';
                $parameters += ['type' => $plexType, 'title' => $query, 'sort' => 'titleSort:asc'];
            }
            $result = $this->plex($source, $path . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
            $rows = $result['Metadata'] ?? [];
            $more = isset($result['totalSize']) ? (int) $result['totalSize'] > $offset + $limit : count($rows) > $limit;
        } else {
            $filter = $parent === '' ? 'search:' . $query : $parentKind . '_id:' . self::catalogId($parent);
            $args = [$command, $offset, $limit + 1, $filter];
            if ($kind === 'track') $args[] = 'tags:atlcjJ';
            if ($kind === 'album') $args[] = 'tags:lajK';
            if ($kind === 'track' && $parentKind === 'album') $args[] = 'sort:tracknum';
            $result = $this->network->lms($source, '', $args);
            $rows = $result[$command . '_loop'] ?? [];
            $more = isset($result['count']) ? (int) $result['count'] > $offset + $limit : count($rows) > $limit;
        }
        $rows = array_filter(array_slice($rows, 0, $limit), static fn ($r) => isset($r['id']) || isset($r['ratingKey']));
        $items = [];
        foreach ($rows as $index => $row) {
            $item = $this->result($source, $kind, $row);
            if ($parentKind === 'playlist') $item['playlist_position'] = $offset + $index;
            $items[] = $item;
        }
        return [$items, $more];
    }

    private function result(array $source, string $kind, array $row): array
    {
        $title = (string) ($row['title'] ?? $row[match ($kind) {
            'artist' => 'artist', 'album' => 'album', 'station' => 'name', 'playlist' => 'playlist', default => 'title'
        }] ?? $row['name'] ?? '');
        if ($kind === 'album' && $source['provider'] === 'lms') {
            $album = trim((string) ($row['album'] ?? ''));
            $title = $album !== '' ? $album : ($title !== '' ? $title : 'Album ohne Titel');
        }
        $result = [
            'id' => (string) ($row['stationuuid'] ?? $row['ratingKey'] ?? $row['id']),
            'kind' => $kind,
            'title' => $title,
            'artist' => (string) ($row['grandparentTitle'] ?? ($kind === 'album' ? ($row['parentTitle'] ?? null) : null) ?? $row['artist'] ?? ''),
            'album' => (string) ($row['parentTitle'] ?? $row['album'] ?? ''),
            'source_id' => $source['id'], 'source_name' => $source['name'],
        ];
        $art = $this->artwork($source, $kind, $row);
        if ($art !== '') $result['browse_art'] = $art;
        return $result;
    }

    private function artwork(array $source, string $kind, array $row): string
    {
        if ($source['provider'] === 'radio') {
            return MusicNetwork::mediaUrl((string) ($row['favicon'] ?? ''));
        }
        if (!in_array($kind, ['album', 'track', 'playlist'], true)) return '';
        if ($source['provider'] === 'plex') {
            $thumb = (string) (($row['thumb'] ?? '') ?: (($row['parentThumb'] ?? '') ?: ($row['composite'] ?? '')));
            $local = MusicNetwork::localResource($source['url'], $thumb);
            $path = (string) parse_url($local, PHP_URL_PATH);
            if (MusicNetwork::sameOrigin($local, $source['url']) &&
                preg_match('~\A/(?:library/metadata/[0-9]+/thumb|playlists/[0-9]+/composite)(?:/[0-9]+)?\z~', $path)) {
                return $source['url'] . '/photo/:/transcode?' . http_build_query([
                    'url' => $path, 'width' => 192, 'height' => 192, 'upscale' => 0,
                ], '', '&', PHP_QUERY_RFC3986);
            }
            return MusicNetwork::sameOrigin($local, $source['url']) ? '' : MusicNetwork::mediaUrl($thumb);
        }
        $id = (string) (($row['coverid'] ?? '') ?: ($row['artwork_track_id'] ?? ''));
        if ($id !== '' && $id !== '0' && preg_match('/\A[0-9a-z_-]{1,64}\z/i', $id)) {
            return $source['url'] . '/music/' . $id . '/cover_192x192_p.jpg';
        }
        return MusicNetwork::mediaUrl((string) ($row['artwork_url'] ?? ''));
    }

    private function playlistTracks(array $source, string $id, int $offset, int $limit): array
    {
        if ($source['provider'] === 'lms') {
            $result = $this->network->lms($source, '', ['playlists', 'tracks', $offset, $limit + 1,
                'playlist_id:' . $id, 'tags:atldocjJu']);
            $rows = $result['playlisttracks_loop'] ?? [];
            $total = $result['count'] ?? null;
        } else {
            $result = $this->plex($source, '/playlists/' . $id . '/items?' . http_build_query([
                'X-Plex-Container-Start' => $offset, 'X-Plex-Container-Size' => $limit + 1,
            ], '', '&', PHP_QUERY_RFC3986));
            $rows = $result['Metadata'] ?? [];
            $total = $result['totalSize'] ?? null;
        }
        return [array_slice($rows, 0, $limit), $total === null ? count($rows) > $limit : (int) $total > $offset + $limit];
    }

    public function playlistArtwork(array $source, string $id): string
    {
        [$tracks] = $this->playlistTracks($source, self::catalogId($id), 0, 1);
        return $this->artwork($source, 'track', $tracks[0] ?? []);
    }

    public function recentAlbums(array $source): array
    {
        if ($source['provider'] === 'lms') {
            $reply = $this->network->lms($source, '', ['albums', 0, 8, 'sort:recentlyplayed', 'tags:lajK'], 1800);
            $rows = $reply['albums_loop'] ?? [];
        } elseif ($source['provider'] === 'plex') {
            $reply = $this->plex($source, '/library/all?type=9&sort=lastViewedAt%3Adesc&X-Plex-Container-Start=0&X-Plex-Container-Size=8');
            $rows = array_filter($reply['Metadata'] ?? [], static fn ($row) => (int) ($row['lastViewedAt'] ?? 0) > 0);
        } else {
            return [];
        }
        $rows = array_filter(array_slice($rows, 0, 8), static fn ($row) =>
            preg_match('/\A[0-9]{1,18}\z/', (string) ($row['id'] ?? $row['ratingKey'] ?? '')) === 1);
        return array_values(array_map(fn ($row) => $this->result($source, 'album', $row), $rows));
    }

    public function search(array $sources, string $kind, string $query, int $offset): array
    {
        $page = ['results' => [], 'source_errors' => [], 'page_size' => self::PAGE, 'has_more' => false];
        foreach ($sources as $source) {
            $kinds = $kind === 'all' ? ($source['provider'] === 'radio' ? ['station'] : array_keys(self::KINDS)) : [$kind];
            foreach ($kinds as $filter) {
                try {
                    [$rows, $more] = $this->page($source, $filter, $offset, $kind === 'all' ? 4 : self::PAGE, $query);
                    array_push($page['results'], ...$rows);
                    $page['has_more'] = $page['has_more'] || $more;
                } catch (RuntimeException $error) {
                    if (!isset($page['source_errors'][$source['id']])) {
                        $page['source_errors'][$source['id']] = [
                            'source_id' => $source['id'], 'source_name' => $source['name'], 'error' => $error->getMessage()
                        ];
                    }
                }
            }
        }
        $page['source_errors'] = array_values($page['source_errors']);
        return $page;
    }

    public function browse(array $source, string $kind, string $id, int $offset): array
    {
        if ($source['provider'] === 'radio') throw new RuntimeException('Dieser Treffer hat keine Unterliste.');
        [$rows, $more] = $this->page($source, $kind === 'artist' ? 'album' : 'track', $offset, self::PAGE, '', $kind, $id);
        return ['results' => $rows, 'source_errors' => [], 'page_size' => self::PAGE, 'has_more' => $more];
    }

    public function playbackItems(array $source, string $kind, string $id, bool $shuffle, ?bool &$playlistLimited = null): array
    {
        $id = self::catalogId($id, $source['provider'] === 'radio');
        if ($source['provider'] === 'radio') {
            if ($kind !== 'station') throw new RuntimeException('Bitte einen Radiosender auswählen.');
            $station = $this->radio('byuuid/' . $id)[0] ?? [];
            $url = MusicNetwork::mediaUrl((string) ($station['url_resolved'] ?? '')) ?: MusicNetwork::mediaUrl((string) ($station['url'] ?? ''));
            if (($station['stationuuid'] ?? '') !== $id || $url === '') throw new RuntimeException('Der Radiosender liefert keine abspielbare Adresse.');
            return [$this->result($source, $kind, $station) + ['url' => $url]];
        }
        if (!isset(self::KINDS[$kind])) throw new RuntimeException('Bitte einen Musiktitel, ein Album, einen Interpreten oder eine Playlist auswählen.');
        $items = [];
        $playlistLimited = false;
        if ($kind === 'playlist') {
            [$tracks, $playlistLimited] = $this->playlistTracks($source, $id, 0, self::QUEUE_LIMIT);
        }
        if ($source['provider'] === 'lms') {
            if ($kind !== 'playlist') {
                [$name] = self::KINDS['track'];
                $args = [$name, 0, self::QUEUE_LIMIT, $kind . '_id:' . $id, 'tags:atldocjJ'];
                if ($kind === 'album') $args[] = 'sort:tracknum';
                $response = $this->network->lms($source, '', $args);
                $tracks = $response['titles_loop'] ?? [];
            }
            foreach ($tracks as $track) {
                if ($kind === 'playlist' && !preg_match('/\A[0-9]{1,18}\z/', (string) ($track['id'] ?? ''))) continue;
                $trackId = self::catalogId((string) $track['id']);
                $url = $kind === 'playlist' ? MusicNetwork::mediaUrl((string) ($track['url'] ?? '')) : '';
                $items[] = $this->result($source, 'track', $track) + [
                    'url' => $url ?: $source['url'] . '/music/' . $trackId . '/download',
                    'format' => (string) ($track['type'] ?? ''),
                    'cover_url' => $source['url'] . '/music/' . $trackId . '/cover.jpg',
                    'duration' => (float) ($track['duration'] ?? 0),
                ];
            }
        } else {
            if ($kind !== 'playlist') {
                $suffix = match ($kind) { 'artist' => '/allLeaves', 'album' => '/children', default => '' };
                $reply = $this->plex($source, '/library/metadata/' . $id . $suffix .
                    '?X-Plex-Container-Start=0&X-Plex-Container-Size=' . self::QUEUE_LIMIT);
                $tracks = $reply['Metadata'] ?? [];
            }
            foreach ($tracks as $track) {
                $media = $track['Media'][0] ?? [];
                $part = $media['Part'][0] ?? [];
                $url = MusicNetwork::localResource($source['url'], (string) ($part['key'] ?? ''));
                if (($track['type'] ?? '') !== 'track' || $url === '') continue;
                if (($source['token'] ?? '') !== '') $url .= (str_contains($url, '?') ? '&' : '?') . 'X-Plex-Token=' . rawurlencode($source['token']);
                $items[] = $this->result($source, 'track', $track) + [
                    'url' => $url, 'format' => (string) ($part['container'] ?? $media['container'] ?? ''),
                    'cover_url' => MusicNetwork::localResource($source['url'], (string) ($track['thumb'] ?? $track['parentThumb'] ?? '')),
                    'duration' => (float) ($track['duration'] ?? 0) / 1000,
                ];
            }
        }
        if ($items === []) throw new RuntimeException('Zu dieser Auswahl wurden keine abspielbaren Titel gefunden.');
        if ($shuffle) shuffle($items);
        return $items;
    }
}
