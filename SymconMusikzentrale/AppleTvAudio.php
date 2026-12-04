<?php
declare(strict_types=1);

namespace SymconMusic;

require_once __DIR__ . '/AirPlayRuntime.php';

use Closure;
use RuntimeException;
use Throwable;

final class AppleTvAudio
{
    private $process;
    private string $folder;
    private string $input = '';
    private string $buffer = '';
    private int $sequence = 0;
    private ?float $waitingSince = null;
    private bool $ended = false;
    private int $exitCode = 0;

    public function __construct(string $root, array $track, #[\SensitiveParameter] array $source, float $offset, Closure $active)
    {
        $this->folder = $root . '/pcm-' . bin2hex(random_bytes(8));
        if (!@mkdir($this->folder, 0700)) throw new RuntimeException('Apple-TV-Audiopuffer konnte nicht erstellt werden.');
        try {
            $url = MusicNetwork::mediaUrl((string) ($track['url'] ?? ''));
            if ($url === '') throw new RuntimeException('Ungültige Apple-TV-Audioquelle.');
            if (($track['kind'] ?? '') === 'station') {
                $this->input = $url;
                $offset = 0;
            } else {
                if (MusicNetwork::localResource((string) ($source['url'] ?? ''), $url) === '') {
                    throw new RuntimeException('Der Audiotitel gehört nicht zum ausgewählten Musikserver.');
                }
                $this->input = $this->download($url, $source, $active);
            }
            if (!$active()) throw new AppleTvPlaybackCancelled();
            $this->start($offset, ($track['kind'] ?? '') === 'station');
            $deadline = microtime(true) + 18;
            while (!$this->available() && microtime(true) < $deadline) {
                if (!$active()) throw new AppleTvPlaybackCancelled();
                if (!$this->isRunning()) throw $this->decoderError();
                usleep(20000);
            }
            if (!$this->available()) throw new RuntimeException('Der Audiodecoder hat nicht rechtzeitig Daten geliefert.');
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    private function download(string $url, #[\SensitiveParameter] array $source, Closure $active): string
    {
        $path = $this->folder . '/source';
        $file = @fopen($path, 'xb');
        if ($file === false) throw new RuntimeException('Der Musiktitel kann nicht zwischengespeichert werden.');
        $curl = curl_init($url);
        $length = 0;
        try {
            $options = [
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_CONNECTTIMEOUT_MS => 2500,
                CURLOPT_TIMEOUT => 35, CURLOPT_NOPROGRESS => false,
                CURLOPT_XFERINFOFUNCTION => static fn () => $active() ? 0 : 1,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($file, &$length, $active): int {
                    $length += strlen($chunk);
                    if ($length > 256 * 1024 * 1024 || !$active()) return 0;
                    return (int) fwrite($file, $chunk);
                },
            ];
            if (($source['provider'] ?? '') === 'lms' && ($source['user'] ?? '') !== '') {
                $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
                $options[CURLOPT_USERPWD] = $source['user'] . ':' . ($source['password'] ?? '');
            }
            if (($source['provider'] ?? '') === 'plex' && ($source['token'] ?? '') !== '') {
                $options[CURLOPT_HTTPHEADER] = ['X-Plex-Token: ' . $source['token']];
            }
            curl_setopt_array($curl, $options);
            $received = curl_exec($curl);
            $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if (!$active()) throw new AppleTvPlaybackCancelled();
            if (!$received || $code < 200 || $code >= 300 || $length === 0) {
                throw new RuntimeException($code === 401 || $code === 403 ? 'Musikserver hat den Zugang abgewiesen.'
                    : 'Der Musiktitel konnte nicht vom Server geladen werden.');
            }
        } finally {
            fclose($file);
        }
        $head = (string) file_get_contents($path, false, null, 0, 16);
        $extension = match (true) {
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE' => 'wav',
            str_starts_with($head, 'fLaC') => 'flac',
            str_starts_with($head, 'OggS') => 'ogg',
            str_starts_with($head, 'ID3') => 'mp3',
            strlen($head) >= 2 && ord($head[0]) === 0xff && (ord($head[1]) & 0xe0) === 0xe0
                => (ord($head[1]) & 0x06) === 0 ? '' : 'mp3',
            default => '',
        };
        if ($extension === '' || !rename($path, $path . '.' . $extension)) {
            throw new RuntimeException('Dieses Audioformat wird für Apple TV nicht unterstützt.');
        }
        return $path . '.' . $extension;
    }

    private function start(float $offset, bool $live): void
    {
        $python = AirPlayRuntime::python();
        $request = $this->folder . '/decode.json';
        $payload = json_encode(['input' => $this->input, 'live' => $live,
            'output' => $this->folder, 'frames' => (int) round(max(0.0, $offset) * 44100)], JSON_THROW_ON_ERROR);
        if (file_put_contents($request, $payload) !== strlen($payload)) throw new RuntimeException('Audiodecoder konnte nicht vorbereitet werden.');
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $this->process = @proc_open([$python, '-I', '-B', __DIR__ . '/apple_tv_decode.py'],
            [0 => ['file', $request, 'r'], 1 => ['file', $null, 'a'], 2 => ['file', $null, 'a']],
            $pipes, null, null, ['bypass_shell' => true, 'create_no_window' => true]);
        if (!is_resource($this->process)) throw new RuntimeException('Der mitgelieferte Audiodecoder konnte nicht gestartet werden.');
    }

    private function chunk(): string
    {
        return $this->folder . '/' . sprintf('%08d.pcm', $this->sequence);
    }

    private function available(): bool
    {
        $path = $this->chunk();
        clearstatcache(true, $path);
        return is_file($path);
    }

    private function isRunning(): bool
    {
        if (!is_resource($this->process) || $this->ended) return false;
        $status = proc_get_status($this->process);
        if (!$status['running']) {
            $this->ended = true;
            $this->exitCode = $status['exitcode'];
        }
        return !$this->ended;
    }

    private function decoderError(): RuntimeException
    {
        return new RuntimeException('Der Audiodecoder konnte die Apple-TV-Audioquelle nicht lesen.');
    }

    public function read(int $size): ?string
    {
        if (strlen($this->buffer) < $size && $this->available()) {
            $path = $this->chunk();
            $pcm = file_get_contents($path);
            if (!is_string($pcm) || !unlink($path)) throw new RuntimeException('Apple-TV-Audiopuffer konnte nicht gelesen werden.');
            $this->buffer .= $pcm;
            $this->sequence++;
            $this->waitingSince = null;
        }
        if ($this->buffer !== '') {
            $part = substr($this->buffer, 0, $size);
            $this->buffer = substr($this->buffer, strlen($part));
            return $part;
        }
        if (!$this->isRunning()) {
            if ($this->available()) return $this->read($size);
            if ($this->exitCode > 0) throw $this->decoderError();
            return null;
        }
        $this->waitingSince ??= microtime(true);
        if (microtime(true) - $this->waitingSince > 12) throw new RuntimeException('Die Audioquelle liefert keine weiteren Daten.');
        return '';
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            if ($this->isRunning()) proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            if (is_file($file)) @unlink($file);
        }
        @rmdir($this->folder);
    }
}
