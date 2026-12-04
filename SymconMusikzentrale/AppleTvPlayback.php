<?php
declare(strict_types=1);

namespace SymconMusic;

require_once __DIR__ . '/AppleTvAirPlaySession.php';
require_once __DIR__ . '/AppleTvAudio.php';

use Closure;
use RuntimeException;
use Throwable;

final class AppleTvPlayback
{
    private string $root;

    public static function supports(array $target): bool
    {
        return ($target['provider'] ?? '') === 'airplay'
            && str_starts_with((string) ($target['model'] ?? ''), 'Apple TV');
    }

    public function __construct(private int $instance)
    {
        $this->root = rtrim(IPS_GetKernelDir(), '/\\') . '/data/music-airplay-' . $instance;
    }

    public function status(string $target): array
    {
        $state = $this->state();
        if (($state['target']['uid'] ?? '') !== $target) return ['state' => 'stopped'];
        $stateName = $state['state'];
        $track = $state['tracks'][$state['index']] ?? [];
        if (in_array($stateName, ['buffering', 'playing'], true) && ($state['updated'] ?? 0) < time() - 65) {
            return ['state' => 'error', 'playback_error' => 'Die Apple-TV-Wiedergabe wurde beendet.',
                'transport_commands' => ['start', 'stop']];
        }
        if ($stateName === 'stopped') return ['state' => 'stopped', 'volume' => $state['volume']];
        $commands = ['stop'];
        if ($stateName !== 'playing' && $stateName !== 'buffering') $commands[] = 'start';
        if ($stateName === 'playing' || $stateName === 'buffering') $commands[] = 'pause';
        if ($state['index'] > 0) $commands[] = 'previous';
        if ($state['index'] + 1 < count($state['tracks'])) $commands[] = 'next';
        $metadata = ($track['kind'] ?? '') === 'station' ? ['station' => $track['title'] ?? ''] :
            array_intersect_key($track, array_flip(['title', 'artist', 'album', 'cover_url', 'duration']));
        return ['state' => $stateName, 'position' => $state['position'], 'volume' => $state['volume'],
            'transport_commands' => $commands, 'playback_error' => $state['message'] ?? ''] + $metadata;
    }

    public function call(array $target, string $action, #[\SensitiveParameter] array $data): array
    {
        if ($action === 'status') return $this->status($target['uid']);
        if ($action === 'play') {
            if (!extension_loaded('sockets') || !extension_loaded('sodium') || !function_exists('proc_open')) {
                throw new RuntimeException('Apple TV benötigt Sodium, Sockets und den Start von Hilfsprogrammen in Symcon.');
            }
            $this->credentials($target['uid']);
            $tracks = $data['tracks'];
            if (($data['source']['provider'] ?? '') === 'plex') {
                foreach ($tracks as &$track) {
                    $track['url'] = rtrim(preg_replace('/([?&])X-Plex-Token=[^&]*(?:&|$)/i', '$1', $track['url']), '?&');
                }
                unset($track);
            }
            $this->state(static fn (array $previous) => [
                'target' => $target, 'tracks' => $tracks, 'source_id' => $data['source_id'], 'state' => 'buffering',
                'index' => 0, 'position' => 0.0, 'volume' => ($previous['target']['uid'] ?? '') === $target['uid'] ?
                    ($previous['volume'] ?? null) : null,
                'revision' => bin2hex(random_bytes(12)), 'updated' => time(),
            ]);
            $this->launch();
            return ['ok' => true];
        }
        $next = $this->state(static function (array $state) use ($target, $action, $data): array {
            if (($state['target']['uid'] ?? '') !== $target['uid']) {
                if ($action === 'stop') return $state;
                throw new RuntimeException('Für dieses Apple TV ist keine Wiedergabe gewählt.');
            }
            if ($action === 'volume') {
                $state['volume'] = $data['volume'];
                return $state;
            }
            switch ($action) {
                case 'start':
                    if (in_array($state['state'], ['playing', 'buffering'], true) &&
                        ($state['updated'] ?? 0) >= time() - 65) return $state;
                    $state['state'] = 'buffering';
                    break;
                case 'pause':
                    if (!in_array($state['state'], ['playing', 'buffering'], true)) return $state;
                    $state['state'] = 'paused';
                    break;
                case 'stop':
                    $state['state'] = 'stopped';
                    $state['position'] = 0.0;
                    $state['tracks'] = [];
                    break;
                case 'previous':
                case 'next':
                    $position = $state['index'] + ($action === 'next' ? 1 : -1);
                    if (!isset($state['tracks'][$position])) return $state;
                    $state['index'] = $position;
                    $state['position'] = 0.0;
                    $state['state'] = 'buffering';
                    break;
                default:
                    throw new RuntimeException('Unbekannter Apple-TV-Befehl.');
            }
            if ($state['state'] === 'buffering' && !isset($state['tracks'][$state['index']])) {
                throw new RuntimeException('Bitte zuerst Musik zum Abspielen auswählen.');
            }
            $state['revision'] = bin2hex(random_bytes(12));
            $state['updated'] = time();
            $state['message'] = '';
            return $state;
        });
        if ($action !== 'volume' && ($next['state'] ?? '') === 'buffering') $this->launch();
        return ['ok' => true];
    }

    private function launch(): void
    {
        IPS_RunScriptText('MUSIKZENTRALE_RunAppleTvPlayback(' . $this->instance . ');');
    }

    public function run(Closure $resolveSource): void
    {
        $lock = 'SymconMusicAppleTvPtp';
        if (!IPS_SemaphoreEnter($lock, 0)) return;
        try {
            if (!set_time_limit(0)) throw new RuntimeException('Die Symcon-Laufzeit kann nicht für die Wiedergabe eingestellt werden.');
            while (($job = $this->state()) && ($job['state'] ?? '') === 'buffering') {
                try {
                    $source = $resolveSource($job['source_id']);
                    if ($source === []) throw new RuntimeException('Die Musikquelle ist nicht mehr verfügbar.');
                    $this->track($job, $source);
                    $this->finish($job);
                } catch (AppleTvPlaybackCancelled) {
                    // A control command has replaced the session state.
                } catch (Throwable $error) {
                    $this->finish($job, $error instanceof RuntimeException ?
                        $error->getMessage() : 'Apple-TV-Wiedergabe fehlgeschlagen.');
                }
            }
        } finally {
            IPS_SemaphoreLeave($lock);
            if (($this->state()['state'] ?? '') === 'buffering') $this->launch();
        }
    }

    private function finish(array $job, string $failure = ''): void
    {
        $this->state(static function (array $current) use ($job, $failure): array {
            if (($current['revision'] ?? '') !== $job['revision']) return $current;
            if ($failure !== '') {
                $current['state'] = 'error';
                $current['message'] = $failure;
            } elseif (isset($current['tracks'][$current['index'] + 1])) {
                $current['index']++;
                $current['position'] = 0.0;
                $current['state'] = 'buffering';
                $current['revision'] = bin2hex(random_bytes(12));
            } else {
                $current['state'] = 'stopped';
                $current['tracks'] = [];
            }
            $current['updated'] = time();
            return $current;
        });
    }

    private function track(array $job, #[\SensitiveParameter] array $source): void
    {
        $track = $job['tracks'][$job['index']];
        $volume = $job['volume'];
        $refresh = 0.0;
        $current = $job;
        $active = function () use ($job, &$refresh, &$current): bool {
            $now = microtime(true);
            if ($now >= $refresh) {
                $current = $this->state();
                $refresh = $now + 0.05;
            }
            return ($current['revision'] ?? '') === $job['revision'];
        };
        $receiver = $job['target'];
        $session = new AppleTvAirPlaySession($receiver['url'], self::receiverId($receiver['uid']), $active);
        $audio = null;
        try {
            $audio = new AppleTvAudio($this->root, $track, $source, $job['position'], $active);
            $artwork = $this->artwork($track, $source);
            $session->open($this->credentials($receiver['uid']));
            if ($volume !== null) $session->volume($volume);
            try {
                $session->nowPlaying($track, $job['position'], $artwork);
            } catch (AppleTvPlaybackCancelled $error) {
                throw $error;
            } catch (RuntimeException) {
                IPS_LogMessage('Musikzentrale', 'Apple TV hat Titelinformationen oder Cover nicht bestätigt.');
            }
            $progress = function (float $elapsed) use ($job, &$volume, &$current, $session, $active): void {
                if (!$active()) throw new AppleTvPlaybackCancelled();
                $current = $this->state(static function (array $state) use ($job, $elapsed): array {
                    if (($state['revision'] ?? '') !== $job['revision']) return $state;
                    $state['position'] = $job['position'] + $elapsed;
                    $state['state'] = $elapsed > 0 ? 'playing' : 'buffering';
                    $state['updated'] = time();
                    return $state;
                });
                if (($current['volume'] ?? null) !== $volume && $current['volume'] !== null) {
                    $volume = $current['volume'];
                    $session->volume($volume);
                }
            };
            $session->play($audio->read(...), $progress);
        } finally {
            $session->close();
            if ($audio !== null) $audio->close();
        }
    }

    private function artwork(array $track, #[\SensitiveParameter] array $source): string
    {
        $url = MusicNetwork::localResource((string) ($source['url'] ?? ''), (string) ($track['cover_url'] ?? ''));
        if ($url === '') return '';
        $headers = ($source['provider'] ?? '') === 'plex' && ($source['token'] ?? '') !== '' ?
            ['X-Plex-Token: ' . $source['token']] : [];
        try {
            $body = (new MusicNetwork())->request($url, null, $headers, $source, 1500, 524288)['body'];
            $image = @getimagesizefromstring($body);
            if (!is_array($image)) return '';
            if ($image['mime'] === 'image/jpeg' && str_ends_with($body, "\xff\xd9")) return $body;
            if (!extension_loaded('gd') || $image[0] > 2048 || $image[1] > 2048) return '';
            $original = @imagecreatefromstring($body);
            if ($original === false) return '';
            $thumbnail = imagescale($original, min(600, $image[0]));
            if ($thumbnail === false) return '';
            ob_start();
            try {
                imagejpeg($thumbnail, null, 80);
                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        } catch (RuntimeException) {
            return '';
        }
    }

    private static function receiverId(string $id): string
    {
        return strtoupper(str_replace(':', '', $id));
    }

    public function credentials(string $id): array
    {
        $identifier = self::receiverId($id);
        $data = @file_get_contents($this->root . '/pairings.json', false, null, 0, 1048576);
        foreach (json_decode((string) $data, true, 32)['devices'] ?? [] as $device) {
            $raop = $device['protocols']['raop'] ?? [];
            $key = $raop['credentials'] ?? '';
            if (self::receiverId((string) ($raop['identifier'] ?? '')) === $identifier &&
                preg_match('/\A[a-f0-9]{64}:[a-f0-9]{64}:(?:[a-f0-9]{2}){1,64}:(?:[a-f0-9]{2}){1,64}\z/i', $key)) {
                return array_map('hex2bin', explode(':', $key));
            }
        }
        throw new RuntimeException('Bitte das Apple TV zuerst mit der Musikzentrale koppeln.');
    }

    private function state(?Closure $update = null): array
    {
        $path = $this->root . '/apple-tv-state.json';
        if ($update === null && !is_file($path)) return [];
        if (!is_dir($this->root) && !@mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw new RuntimeException('Apple-TV-Sitzung konnte nicht vorbereitet werden.');
        }
        $file = @fopen($path, 'c+b');
        if ($file === false || !flock($file, $update === null ? LOCK_SH : LOCK_EX)) {
            if (is_resource($file)) fclose($file);
            throw new RuntimeException('Auf den Apple-TV-Wiedergabestatus kann nicht zugegriffen werden.');
        }
        try {
            $state = json_decode((string) stream_get_contents($file), true) ?: [];
            if ($update === null) return $state;
            $next = $update($state);
            if ($next !== $state) {
                $json = json_encode($next, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                rewind($file);
                if (!ftruncate($file, 0) || fwrite($file, $json) !== strlen($json) || !fflush($file)) {
                    throw new RuntimeException('Apple-TV-Wiedergabestatus konnte nicht gespeichert werden.');
                }
            }
            return $next;
        } finally {
            fclose($file);
        }
    }
}
