<?php
declare(strict_types=1);

require_once __DIR__ . '/MusicNetwork.php';
require_once __DIR__ . '/MusicCatalog.php';
require_once __DIR__ . '/MusicPlayers.php';

use SymconMusic\MusicCatalog;
use SymconMusic\MusicNetwork;
use SymconMusic\MusicPlayers;

class SymconMusikzentrale extends IPSModule
{
    private const MODULE = '{B9C3C7D5-C578-445A-A123-D2774902CDD0}';
    private const SPEAKER = '{AC4EC68E-0577-4D25-B53E-C43E9857FC74}';
    private const KINDS = ['artist', 'album', 'track', 'station'];
    private const COMMANDS = ['start', 'pause', 'stop', 'previous', 'next'];
    private ?MusicNetwork $network = null;

    public function Create()
    {
        parent::Create();
        foreach (['Sources', 'Players', 'Selection', 'LastRadio', 'SpeakerDefaults'] as $attribute) {
            $this->RegisterAttributeString($attribute, '{}');
        }
        $this->RegisterTimer('MusicStatus', 0, 'MUSIKZENTRALE_UpdatePlayback($_IPS["TARGET"]);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $primary = $this->Primary();
        $this->SetVisualizationType($primary ?
            (defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN') ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN : 1) : 0);
        $this->SetTimerInterval('MusicStatus', $primary ? 1000 : 0);
    }

    private function Primary(): bool
    {
        $instances = IPS_GetInstanceListByModuleID(self::MODULE);
        return $instances !== [] && min($instances) === $this->InstanceID;
    }

    public function GetVisualizationTile(): string
    {
        return $this->Primary() ? file_get_contents(__DIR__ . '/../ESPSprachassistent/tile.html') : '';
    }

    protected function Network(): MusicNetwork
    {
        return $this->network ??= new MusicNetwork();
    }

    private function Attribute(string $name): array
    {
        return json_decode($this->ReadAttributeString($name), true) ?? [];
    }

    private function Store(string $name, array $value): void
    {
        $this->WriteAttributeString($name, json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function BufferArray(string $name): array
    {
        return json_decode($this->GetBuffer($name), true) ?? [];
    }

    private function StoreBuffer(string $name, array $data): void
    {
        $this->SetBuffer($name, json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function Sources(): array
    {
        return [MusicCatalog::RADIO['id'] => MusicCatalog::RADIO] + $this->Attribute('Sources');
    }

    private function Player(array $targets, string $id): array
    {
        if (!isset($targets[$id]) || empty($targets[$id]['allowed'])) {
            throw new RuntimeException('Dieser Player ist in Symcon nicht freigegeben.');
        }
        return $targets[$id];
    }

    private function Server(array $target): array
    {
        $sourceId = $target['source_id'] ?? '';
        return $sourceId === '' ? [] : ($this->Sources()[$sourceId] ??
            throw new RuntimeException('Der LMS-Server dieses Players ist nicht mehr eingerichtet.'));
    }

    public function DiscoverMusic(): string
    {
        try {
            $network = $this->Network();
            $api = new MusicPlayers($network);
            $candidates = $network->discover();
            $players = $this->Attribute('Players');
            $sources = [];
            $networks = [];
            $deadline = microtime(true) + 8;
            foreach ($candidates as $candidate) {
                if ($candidate['provider'] !== 'upnp') {
                    $sources[] = $candidate;
                    continue;
                }
                if (microtime(true) >= $deadline) continue;
                $host = parse_url($candidate['url'], PHP_URL_HOST);
                $key = $host . '|' . (int) parse_url($candidate['url'], PHP_URL_PORT);
                if (isset($networks[$key])) continue;
                $networks[$key] = true;
                try {
                    $target = $api->describe('http://' . $host, $candidate['url']);
                    $this->RememberPlayer($players, $target);
                    if ($target['provider'] !== 'sonos') continue;
                    foreach ($api->sonosGroups($target) as $group) {
                        foreach ($group as $uid => $location) {
                            $id = MusicPlayers::id('sonos', $uid);
                            $memberHost = (string) parse_url($location, PHP_URL_HOST);
                            if ((isset($players[$id]) && parse_url($players[$id]['url'], PHP_URL_HOST) === $memberHost) ||
                                !MusicNetwork::isLocalIp($memberHost) ||
                                microtime(true) >= $deadline) continue;
                            $member = $api->describe('http://' . $memberHost, $location);
                            if ($member['id'] === $id) $this->RememberPlayer($players, $member);
                        }
                    }
                } catch (RuntimeException) {
                    // An advertisement is insufficient to admit a device.
                }
            }
            foreach ($this->Sources() as $server) {
                if ($server['provider'] !== 'lms') continue;
                try {
                    foreach ($api->discoverLms($server) as $target) $this->RememberPlayer($players, $target);
                } catch (RuntimeException) {}
            }
            $this->StoreBuffer('DiscoveredSources', $sources);
            $this->Store('Players', $players);
            $this->ReloadForm();
            return sprintf('%d Musikserver gefunden. %d Player in der Liste.', count($sources), count($players));
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    private function RememberPlayer(array &$players, array $target): void
    {
        $old = $players[$target['id']] ?? [];
        if ($target['name'] === '') $target['name'] = $old['name'] ?? $target['uid'];
        $players[$target['id']] = $target + ['allowed' => $old['allowed'] ?? false, 'av' => $old['av'] ?? ''];
    }

    public function SaveMusicServer(string $provider, string $url, string $name, string $token, string $user, string $password): string
    {
        try {
            if (!in_array($provider, ['lms', 'plex'], true)) throw new RuntimeException('Bitte Plex oder LMS auswählen.');
            $url = MusicNetwork::endpoint($url);
            foreach ([$name, $token, $user, $password] as $value) {
                if (strlen($value) > 512 || preg_match('/[\x00-\x1f\x7f]/', $value)) throw new RuntimeException('Ungültige Serverangabe.');
            }
            $id = MusicPlayers::id($provider, $url);
            $all = $this->Attribute('Sources');
            $prior = $all[$id] ?? [];
            $source = ['id' => $id, 'provider' => $provider, 'url' => $url,
                'name' => trim($name) ?: (string) ($prior['name'] ?? strtoupper($provider)),
                'token' => $provider === 'plex' ? ($token ?: ($prior['token'] ?? '')) : '',
                'user' => $provider === 'lms' ? ($user ?: ($prior['user'] ?? '')) : '',
                'password' => $provider === 'lms' ? ($password ?: ($prior['password'] ?? '')) : ''];
            (new MusicCatalog($this->Network()))->probe($source);
            $players = $this->Attribute('Players');
            if ($provider === 'lms') {
                foreach ((new MusicPlayers($this->Network()))->discoverLms($source) as $target) {
                    $this->RememberPlayer($players, $target);
                }
            }
            $all[$id] = $source;
            $this->Store('Sources', $all);
            $this->Store('Players', $players);
            $this->PublishMusicConfiguration();
            $this->ReloadForm();
            return 'Musikserver gespeichert und Verbindung geprüft.';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    public function DeleteMusicServer(string $id): string
    {
        $sources = $this->Attribute('Sources');
        if (!isset($sources[$id])) return 'Bitte einen eingerichteten Musikserver wählen.';
        unset($sources[$id]);
        $players = array_filter($this->Attribute('Players'), static fn ($target) => ($target['source_id'] ?? '') !== $id);
        $this->Store('Sources', $sources);
        $this->Store('Players', $players);
        $this->PublishMusicConfiguration();
        $this->ReloadForm();
        return 'Musikserver und seine zugehörigen Player entfernt.';
    }

    public function DeleteSelectedMusicServer(string $choice, string $provider, string $url): string
    {
        try {
            $editedId = MusicPlayers::id($provider, MusicNetwork::endpoint($url));
            if ($choice === '' || $choice !== $editedId) {
                return 'Bitte den Server, dessen Zugang gelöscht werden soll, oben nochmals auswählen.';
            }
            return $this->DeleteMusicServer($choice);
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    public function AddPlayer(string $address): string
    {
        try {
            $api = new MusicPlayers($this->Network());
            $target = $api->describe('http://' . trim($address));
            $targets = $this->Attribute('Players');
            $this->RememberPlayer($targets, $target);
            $this->Store('Players', $targets);
            $this->ReloadForm();
            return 'Player gefunden. Du kannst ihn jetzt freigeben.';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    public function SetPlayerAllowed(string $id, bool $allowed): string
    {
        $targets = $this->Attribute('Players');
        if (!isset($targets[$id])) return 'Bitte einen Player wählen.';
        $targets[$id]['allowed'] = $allowed;
        if ($allowed) {
            $status = $this->ReadPlayer($targets[$id], $targets);
            if (!($status['status_known'] ?? false)) {
                return 'Der Player ist momentan nicht erreichbar. Die Freigabe wurde nicht bestätigt.';
            }
        }
        $this->Store('Players', $targets);
        $this->PublishMusicConfiguration();
        $this->ReloadForm();
        return $allowed ? 'Player freigegeben.' : 'Player ausgeblendet.';
    }

    private static function Choices(array $rows, bool $placeholder = true): array
    {
        $choices = $placeholder ? [['caption' => 'Bitte wählen', 'value' => '']] : [];
        foreach ($rows as $row) $choices[] = ['caption' => $row['name'], 'value' => $row['id']];
        return $choices;
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 16, JSON_THROW_ON_ERROR);
        $servers = array_map(static fn (array $server): array => [
            'id' => $server['id'],
            'name' => $server['name'] . ' · ' . strtoupper($server['provider']) . ' · ' . $server['url'] .
                ($server['saved'] ? ' (gespeichert)' : ''),
        ], $this->MusicServerRows());
        $players = array_map(
            static fn ($player) => ['id' => $player['id'], 'name' => $player['name'] . ' · ' .
                strtoupper($player['provider']) . ($player['allowed'] ? ' · freigegeben' : ' · Freigabe ausstehend')],
            $this->Attribute('Players')
        );
        $form['actions'][1]['items'][0]['options'] = self::Choices($servers);
        $form['actions'][2]['items'][2]['options'] = self::Choices($players);
        $defaults = $this->Attribute('SpeakerDefaults');
        foreach (IPS_GetInstanceListByModuleID(self::SPEAKER) as $instance) {
            $form['actions'][3]['items'][1]['options'][] = ['caption' => IPS_GetName($instance), 'value' => $instance];
        }
        $form['actions'][3]['items'][2]['value'] = (string) ($defaults['endpoint'] ?? '');
        $form['actions'][3]['items'][6]['caption'] = sprintf('Geräteeinstellungen %s · MCP-Token %s · OpenAI-Schlüssel %s.',
            empty($defaults['settings']) ? 'offen' : 'gespeichert',
            empty($defaults['token']) ? 'offen' : 'gespeichert',
            empty($defaults['openai']) ? 'offen' : 'gespeichert');
        if (!$this->Primary()) {
            array_unshift($form['actions'], ['type' => 'Label', 'caption' => 'Die erste Musikzentrale stellt die Kachel bereit.']);
        }
        return json_encode($form, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function ChooseMusicServer(string $choice): void
    {
        $server = $this->MusicServerRows()[$choice] ?? null;
        if ($server === null) {
            $this->UpdateFormField('DeleteServerAccess', 'enabled', false);
            return;
        }
        $this->UpdateFormField('Provider', 'value', $server['provider']);
        $this->UpdateFormField('ServerUrl', 'value', $server['url']);
        $this->UpdateFormField('ServerName', 'value', $server['name']);
        foreach (['PlexToken', 'LmsUser', 'LmsPassword'] as $field) {
            $this->UpdateFormField($field, 'value', '');
        }
        $this->ChangeMusicProvider($server['provider'], $choice);
    }

    private function MusicServerRows(): array
    {
        $rows = array_map(static fn (array $server): array => [
            'id' => $server['id'], 'provider' => $server['provider'], 'url' => $server['url'],
            'name' => $server['name'], 'saved' => true,
        ], $this->Attribute('Sources'));
        foreach ($this->BufferArray('DiscoveredSources') as $server) {
            try {
                $url = MusicNetwork::endpoint($server['url']);
            } catch (RuntimeException) {
                continue;
            }
            $id = MusicPlayers::id($server['provider'], $url);
            $rows[$id] ??= [
                'id' => $id, 'provider' => $server['provider'], 'url' => $url,
                'name' => $server['name'], 'saved' => false,
            ];
        }
        return $rows;
    }

    public function ChangeMusicProvider(string $provider, string $choice = ''): void
    {
        if (!in_array($provider, ['plex', 'lms'], true)) return;
        $lms = $provider === 'lms';
        $this->UpdateFormField('PlexToken', 'visible', !$lms);
        $this->UpdateFormField('LmsUser', 'visible', $lms);
        $this->UpdateFormField('LmsPassword', 'visible', $lms);
        $saved = $this->Attribute('Sources')[$choice] ?? null;
        $this->UpdateFormField('DeleteServerAccess', 'enabled', ($saved['provider'] ?? '') === $provider);
    }

    public function SaveSpeakerDefaults(int $speaker, string $endpoint, string $token, string $openai, bool $clear): string
    {
        try {
            foreach ([$endpoint, $token, $openai] as $value) {
                if (strlen($value) > 512 || preg_match('/[\x00-\x20\x7f]/', $value)) {
                    throw new RuntimeException('Bitte die gemeinsamen Zugangsdaten prüfen.');
                }
            }
            if ($endpoint !== '' && MusicNetwork::mediaUrl($endpoint) === '') {
                throw new RuntimeException('Bitte eine gültige MCP-Adresse eingeben.');
            }
            $data = $this->Attribute('SpeakerDefaults');
            if ($speaker > 0) {
                if (!in_array($speaker, IPS_GetInstanceListByModuleID(self::SPEAKER), true)) {
                    throw new RuntimeException('Bitte eine ESP-Sprachassistent-Instanz wählen.');
                }
                $profile = json_decode(ESPVOICE_ReadSharedDefaults($speaker), true);
                if (!is_array($profile) || $profile === []) throw new RuntimeException('Die gewählte ESP-Instanz liefert keine Einstellungen.');
                $data['settings'] = $profile;
            }
            if ($clear) {
                unset($data['endpoint'], $data['token'], $data['openai']);
            } else {
                if ($endpoint !== '') $data['endpoint'] = $endpoint;
                if ($token !== '') $data['token'] = $token;
                if ($openai !== '') $data['openai'] = $openai;
                if (!empty($data['token']) && empty($data['endpoint'])) {
                    throw new RuntimeException('Zum gemeinsamen MCP-Token gehört auch die MCP-Adresse.');
                }
            }
            $this->Store('SpeakerDefaults', $data);
            $this->ReloadForm();
            return 'Standards für neue ESP-Lautsprecher gespeichert.';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    public function QueueDefaults(int $speaker): bool
    {
        if ($this->Attribute('SpeakerDefaults') === [] ||
            !in_array($speaker, IPS_GetInstanceListByModuleID(self::SPEAKER), true)) return false;
        $queued = $this->BufferArray('DefaultsQueue');
        $queued[$speaker] = $speaker;
        $this->StoreBuffer('DefaultsQueue', $queued);
        return true;
    }

    private function ApplyQueuedDefaults(): void
    {
        $queue = $this->BufferArray('DefaultsQueue');
        if ($queue === []) return;
        $speaker = reset($queue);
        unset($queue[$speaker]);
        $this->StoreBuffer('DefaultsQueue', $queue);
        $defaults = $this->Attribute('SpeakerDefaults');
        if ($defaults === [] || !in_array($speaker, IPS_GetInstanceListByModuleID(self::SPEAKER), true)) return;
        ESPVOICE_ApplySharedDefaults($speaker, json_encode($defaults['settings'] ?? [], JSON_THROW_ON_ERROR),
            $defaults['endpoint'] ?? '', $defaults['token'] ?? '', $defaults['openai'] ?? '');
    }

    private function Snapshot(): array
    {
        return $this->BufferArray('Playback');
    }

    public function UpdatePlayback(): void
    {
        if (!$this->Primary()) return;
        $this->ApplyQueuedDefaults();
        $targets = array_filter($this->Attribute('Players'), static fn ($row) => $row['allowed']);
        if ($targets === []) return;
        $ids = array_keys($targets);
        $step = (int) $this->GetBuffer('StatusStep') % count($ids);
        $this->SetBuffer('StatusStep', (string) ($step + 1));
        $this->ReadPlayer($targets[$ids[$step]], $targets);
        $this->AdvanceBose($ids[$step]);
    }

    private function SonosGroups(array $targets, bool $refresh = false): array
    {
        $saved = $this->BufferArray('SonosGroups');
        if (!$refresh && ($saved['time'] ?? 0) >= time() - 5) return $saved['groups'];
        $groups = [];
        $examined = [];
        $api = new MusicPlayers($this->Network());
        foreach ($targets as $target) {
            if ($target['provider'] !== 'sonos' || isset($examined[$target['uid']])) continue;
            try {
                foreach ($api->sonosGroups($target) as $leader => $members) {
                    $groups[$leader] = $members;
                    $examined += $members;
                }
            } catch (RuntimeException) {}
        }
        $this->StoreBuffer('SonosGroups', ['time' => time(), 'groups' => $groups]);
        return $groups;
    }

    private function ReadPlayer(array $target, array $targets): array
    {
        $last = $this->Snapshot();
        $id = $target['id'];
        $api = new MusicPlayers($this->Network());
        $row = ['target_id' => $id, 'target_name' => $target['name'], 'allowed' => true, 'volume_max' => 100];
        $members = [$id];
        $coordinator = $id;
        try {
            $reader = $target;
            if ($target['provider'] === 'sonos') {
                foreach ($this->SonosGroups($targets) as $leader => $rooms) {
                    if (!isset($rooms[$target['uid']])) continue;
                    $members = array_map(static fn ($uid) => MusicPlayers::id('sonos', $uid), array_keys($rooms));
                    $coordinator = MusicPlayers::id('sonos', $leader);
                    if (isset($targets[$coordinator])) {
                        $reader = $targets[$coordinator];
                    } elseif (MusicNetwork::isLocalIp((string) parse_url($rooms[$leader], PHP_URL_HOST))) {
                        $reader = $api->describe('http://' . parse_url($rooms[$leader], PHP_URL_HOST), $rooms[$leader]);
                    }
                    break;
                }
            }
            $status = $api->status($target, $this->Server($target), $reader);
            if (isset($status['cover_base'])) {
                $status['cover_url'] = $this->ResolvePlayerArt($status['cover_base'], $status['cover_url']);
                unset($status['cover_base']);
            }
            if ($target['provider'] === 'lms' && ($status['master'] || $status['slaves'])) {
                $master = $status['master'] ?: $target['uid'];
                $members = array_values(array_unique(array_map(
                    static fn ($uid) => MusicPlayers::id('lms', $target['url'] . '|' . $uid),
                    array_filter([$master, $target['uid'], ...explode(',', $status['slaves'])])
                )));
                $coordinator = MusicPlayers::id('lms', $target['url'] . '|' . $master);
            }
            if ($target['provider'] === 'bose' && ($status['cover_url'] ?? '') === '') {
                $queue = $this->BufferArray('QueueBose')[$id] ?? [];
                $item = $queue['items'][$queue['index'] ?? 0] ?? [];
                if ($item && $this->BoseOwns($item, $status)) {
                    $status['cover_url'] = $item['cover_url'] ?? '';
                    $status['title'] = $item['title'];
                    $status['artist'] = $item['artist'];
                    $status['album'] = $item['album'];
                }
            }
            $allowedGroup = $members !== [] && count(array_diff($members, array_keys(array_filter($targets, static fn ($t) => $t['allowed'])))) === 0;
            $row += $status + [
                'status_known' => $status['state'] !== 'unavailable', 'stale' => false,
                'group_id' => $coordinator, 'members' => $members, 'group_size' => count($members),
                'grouped' => count($members) > 1, 'group_volume_sync' => $allowedGroup,
                'card_transport' => $allowedGroup && $id === $coordinator,
            ];
        } catch (RuntimeException) {
            $row += ['state' => 'unavailable', 'status_known' => false, 'stale' => false];
        }
        $last[$id] = $row;
        $this->StoreBuffer('Playback', $last);
        return $row;
    }

    private function ResolvePlayerArt(string $origin, string $art): string
    {
        $local = MusicNetwork::localResource($origin, $art);
        if ($local !== '') return $local;
        if (MusicNetwork::mediaUrl($art) === '') return '';
        foreach ($this->Attribute('Sources') as $server) {
            if (parse_url($server['url'], PHP_URL_HOST) === parse_url($art, PHP_URL_HOST) &&
                parse_url($server['url'], PHP_URL_PORT) === parse_url($art, PHP_URL_PORT)) return $art;
        }
        return '';
    }

    private function BoseOwns(array $item, array $status): bool
    {
        return ($status['source'] ?? '') === 'UPNP' && ($status['uri'] ?? '') !== '' &&
            html_entity_decode($status['uri'], ENT_QUOTES | ENT_XML1) === $item['url'];
    }

    private function AdvanceBose(string $id): void
    {
        $queue = $this->BufferArray('QueueBose');
        if (!isset($queue[$id])) return;
        $entry = $queue[$id];
        $current = $entry['items'][$entry['index']];
        $status = $this->Snapshot()[$id] ?? [];
        if ($this->BoseOwns($current, $status)) {
            $seconds = ($status['duration'] ?? 0) ?: ($current['duration'] ?? 0);
            if ($seconds > 0 && ($status['position'] ?? 0) >= $seconds - 4 && $status['state'] === 'playing') {
                $queue[$id]['at_end'] = true;
            }
            if (!($queue[$id]['at_end'] ?? false) || $status['state'] !== 'stopped') {
                $this->StoreBuffer('QueueBose', $queue);
                return;
            }
        } else {
            $onAnotherSource = in_array($status['state'] ?? '', ['playing', 'paused'], true) &&
                (($status['uri'] ?? '') !== '' || ($status['source'] ?? '') !== 'UPNP');
            if ($onAnotherSource && time() - ($entry['started'] ?? 0) >= 3) {
                unset($queue[$id]);
                $this->StoreBuffer('QueueBose', $queue);
                return;
            }
            if (($status['state'] ?? '') !== 'stopped' || !($entry['at_end'] ?? false)) return;
        }
        try {
            if ($this->SkipBose($id, 1)) return;
        } catch (RuntimeException) {
            // A failed track start does not retry or replace a new source.
        }
        unset($queue[$id]);
        $this->StoreBuffer('QueueBose', $queue);
    }

    private function SkipBose(string $id, int $offset): bool
    {
        $queues = $this->BufferArray('QueueBose');
        if (!isset($queues[$id])) return false;
        $entry = $queues[$id];
        $index = $entry['index'] + $offset;
        if (!isset($entry['items'][$index])) return false;
        $target = $this->Player($this->Attribute('Players'), $id);
        (new MusicPlayers($this->Network()))->play($target, [], [], [$entry['items'][$index]]);
        $queues[$id]['index'] = $index;
        $queues[$id]['at_end'] = false;
        $queues[$id]['started'] = time();
        $this->StoreBuffer('QueueBose', $queues);
        return true;
    }

    private function Outputs(array $targets): array
    {
        $snapshot = $this->Snapshot();
        $references = $this->BufferArray('CoverReferences');
        $result = [];
        $fields = array_fill_keys(['target_id', 'target_name', 'allowed', 'state', 'title', 'album', 'artist',
            'station', 'radio_text', 'volume', 'volume_max', 'status_known', 'stale', 'group_id', 'group_size',
            'grouped', 'group_volume_sync', 'card_transport'], true);
        foreach ($targets as $id => $target) {
            if (!$target['allowed'] || !isset($snapshot[$id])) continue;
            $row = $snapshot[$id];
            $item = array_intersect_key($row, $fields);
            if (($row['cover_url'] ?? '') !== '') {
                $ref = hash('sha256', $id . '|' . $row['cover_url']);
                $references[$ref] = ['target' => $id, 'url' => $row['cover_url']];
                $item['cover'] = $ref;
            }
            $result[] = $item;
        }
        $this->StoreBuffer('CoverReferences', array_slice($references, -32, null, true));
        return $result;
    }

    private function Cover(string $reference, array $targets): string
    {
        $stored = $this->BufferArray('CoverReferences')[$reference] ?? null;
        if ($stored === null) return '';
        $target = $this->Player($targets, $stored['target']);
        $source = $this->Server($target);
        $headers = [];
        foreach ($this->Sources() as $server) {
            if (($server['provider'] ?? '') !== 'plex' || empty($server['token']) ||
                parse_url($stored['url'], PHP_URL_HOST) !== parse_url($server['url'], PHP_URL_HOST) ||
                parse_url($stored['url'], PHP_URL_PORT) !== parse_url($server['url'], PHP_URL_PORT)) continue;
            $headers[] = 'X-Plex-Token: ' . $server['token'];
            break;
        }
        $reply = $this->Network()->request($stored['url'], null, $headers, $source, 1900, 524288);
        $image = $reply['body'];
        $mime = match (true) {
            str_starts_with($image, "\xff\xd8\xff") => 'image/jpeg',
            str_starts_with($image, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($image, 'GIF87a'), str_starts_with($image, 'GIF89a') => 'image/gif',
            str_starts_with($image, 'RIFF') && substr($image, 8, 4) === 'WEBP' => 'image/webp',
            default => '',
        };
        return $mime === '' ? '' : 'data:' . $mime . ';base64,' . base64_encode($image);
    }

    private function State(array $sources, array $targets): array
    {
        $selection = $this->Attribute('Selection');
        $permitted = array_filter($targets, static fn ($target) => $target['allowed']);
        $sourceIds = array_values(array_intersect($selection['sources'] ?? [], array_keys($sources)));
        $targetIds = array_values(array_intersect($selection['targets'] ?? [], array_keys($permitted)));
        $seen = $this->Snapshot();
        return [
            'enabled' => true, 'voice_active' => false, 'source_ids' => $sourceIds ?: ['radio'],
            'target_ids' => $targetIds ?: array_slice(array_keys($permitted), 0, 1),
            'sources' => array_values(array_map(static fn ($s) => array_intersect_key($s, array_fill_keys(['id', 'name', 'provider', 'url'], true)), $sources)),
            'targets' => array_values(array_map(static fn ($t) => [
                'id' => $t['id'], 'name' => $t['name'], 'provider' => $t['provider'],
                'server_url' => $t['provider'] === 'lms' ? $t['url'] : '',
                'available' => ($seen[$t['id']]['state'] ?? '') !== 'unavailable',
            ], $permitted)),
            'outputs' => $this->Outputs($targets),
        ];
    }

    private function PublishMusicConfiguration(): void
    {
        $this->UpdateVisualizationValue(json_encode([
            'event' => 'music_configuration_changed',
            'state' => $this->State($this->Sources(), $this->Attribute('Players')),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function Text($value, int $limit = 384): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > $limit || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new RuntimeException('Ein Suchbegriff oder eine Auswahl fehlt oder ist ungültig.');
        }
        return trim($value);
    }

    private static function Ids($value, array $available, bool $empty = false): array
    {
        if (!is_array($value) || count($value) > 24 || (!$empty && $value === [])) throw new RuntimeException('Bitte eine gültige Auswahl treffen.');
        $ids = array_values(array_unique(array_map(static fn ($id) => self::Text($id, 100), $value)));
        if (array_diff($ids, array_keys($available))) throw new RuntimeException('Die Auswahl hat sich geändert. Bitte neu wählen.');
        return $ids;
    }

    private static function Level($value): int
    {
        if (!is_int($value) || $value < 0 || $value > 100) throw new RuntimeException('Ungültige Lautstärke.');
        return $value;
    }

    private static function Offset(array $input): int
    {
        $offset = $input['offset'] ?? 0;
        if (!is_int($offset) || $offset < 0 || $offset > 10000) throw new RuntimeException('Ungültige Ergebnisseite.');
        return $offset;
    }

    private function Group(array $target, array $targets, ?array $expected, bool $mustKnow = true): array
    {
        if ($target['provider'] === 'sonos') $this->SonosGroups($targets, true);
        $current = $this->ReadPlayer($target, $targets);
        if (!($current['status_known'] ?? false) || ($mustKnow && $target['provider'] === 'sonos' &&
            !array_filter($this->SonosGroups($targets), static fn ($rooms) => isset($rooms[$target['uid']])))) {
            throw new RuntimeException('Die aktuelle Player-Gruppe konnte nicht bestätigt werden.');
        }
        $members = $current['members'] ?? [$target['id']];
        if ($expected !== null && (array_diff($members, $expected) || array_diff($expected, $members))) {
            throw new RuntimeException('Die Gruppe hat sich geändert. Bitte die aktualisierte Auswahl verwenden.');
        }
        foreach ($members as $member) $this->Player($targets, $member);
        return [$this->Player($targets, $current['group_id'] ?? $target['id']), $members, $current];
    }

    private function PlaySelection(array $input, array $sources, array $targets, MusicCatalog $catalog, MusicPlayers $api): array
    {
        $source = $sources[self::Text($input['source_id'] ?? null)] ?? throw new RuntimeException('Musikquelle fehlt.');
        $kind = $input['kind'] ?? '';
        if (!in_array($kind, self::KINDS, true)) throw new RuntimeException('Ungültiger Typ der Musikauswahl.');
        $targetIds = self::Ids($input['target_ids'] ?? null, $targets);
        $outputs = array_map(fn ($id) => $this->Player($targets, $id), $targetIds);
        $master = $outputs[0];
        if (count($outputs) > 1 && ($master['provider'] === 'bose' ||
            array_filter($outputs, static fn ($row) => $row['provider'] !== $master['provider'] ||
                ($row['provider'] === 'lms' && $row['url'] !== $master['url'])))) {
            throw new RuntimeException('Bitte Player desselben Systems oder ein einzelnes Bose-Gerät wählen.');
        }
        if ($source['provider'] === 'lms' && ($source['user'] ?? '') !== '' && ($master['source_id'] ?? '') !== $source['id']) {
            throw new RuntimeException('Für geschützte LMS-Dateien bitte einen Player dieses LMS auswählen.');
        }
        $id = self::Text($input['id'] ?? null);
        $items = $catalog->playbackItems($source, $kind, $id, ($input['shuffle'] ?? false) === true);
        if ($master['provider'] === 'bose' && array_filter($items, static fn ($i) => !str_starts_with($i['url'], 'http://'))) {
            throw new RuntimeException('Diese Bose-Schnittstelle benötigt eine direkte HTTP-Quelle.');
        }
        $previous = [];
        foreach ($outputs as $target) {
            [, $priorMembers] = $this->Group($target, $targets, null);
            $previous[$target['id']] = $priorMembers;
        }
        $lms = $this->Server($master);
        if ($master['provider'] !== 'bose') {
            $requiresSplit = array_diff($previous[$master['id']], $targetIds) !== [];
            if ($requiresSplit) {
                $api->grouping($master, $master, $lms, false);
            }
            foreach (array_slice($outputs, 1) as $target) {
                if ($requiresSplit || !in_array($target['id'], $previous[$master['id']], true)) {
                    $api->grouping($master, $target, $lms, true);
                }
            }
            for ($attempt = 0; ; $attempt++) {
                try {
                    [$master] = $this->Group($master, $targets, $targetIds);
                    break;
                } catch (RuntimeException $error) {
                    if ($attempt >= 2) throw $error;
                    usleep(180000);
                }
            }
        }
        $api->play($master, $lms, $source, $items);
        if ($master['provider'] === 'bose') {
            $queues = $this->BufferArray('QueueBose');
            $queues[$master['id']] = ['items' => $items, 'index' => 0, 'at_end' => false, 'started' => time()];
            $this->StoreBuffer('QueueBose', $queues);
        }
        if ($kind === 'station') $this->Store('LastRadio', ['id' => $id, 'kind' => $kind, 'source_id' => $source['id'], 'target_ids' => $targetIds]);
        $selection = $this->Attribute('Selection');
        $selection['targets'] = $targetIds;
        $this->Store('Selection', $selection);
        $this->ReadPlayer($master, $targets);
        return [];
    }

    public function PlayRadio(): void
    {
        $this->MusicRequest(['action' => 'radio']);
    }

    public function ControlPlayback(string $command, string $targetId = ''): void
    {
        $request = ['action' => 'control', 'command' => $command];
        if ($targetId !== '') $request['target_id'] = $targetId;
        $this->MusicRequest($request);
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident !== 'Music' || !is_string($Value) || strlen($Value) > 8192) throw new RuntimeException('Ungültige Musikanfrage.');
        $request = json_decode($Value, true, 16);
        $id = $request['request_id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[a-z0-9-]{1,80}\z/', $id)) throw new RuntimeException('Ungültige Anfrage-ID.');
        $reply = ['request_id' => $id];
        try {
            $reply['result'] = $this->MusicRequest($request);
        } catch (RuntimeException $error) {
            $reply['error'] = $error->getMessage();
        }
        $this->UpdateVisualizationValue(json_encode($reply, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    protected function MusicRequest(array $input): array
    {
        $sources = $this->Sources();
        $targets = $this->Attribute('Players');
        $catalog = new MusicCatalog($this->Network());
        $api = new MusicPlayers($this->Network());
        $action = $input['action'] ?? '';
        switch ($action) {
            case 'state':
                return $this->State($sources, $targets);
            case 'playback':
                return ['outputs' => $this->Outputs($targets)];
            case 'cover':
                return ['image' => $this->Cover(self::Text($input['ref'] ?? null, 70), $targets)];
            case 'refresh':
                if (isset($input['target_id'])) $this->ReadPlayer($this->Player($targets, self::Text($input['target_id'])), $targets);
                return ['outputs' => $this->Outputs($targets), 'complete' => true];
            case 'sources':
            case 'targets':
                $selection = $this->Attribute('Selection');
                $permitted = $action === 'sources' ? $sources : array_filter($targets, static fn ($t) => $t['allowed']);
                if ($action === 'sources' && isset($input['expected_sources'])) {
                    $expected = self::Ids($input['expected_sources'], $sources, true);
                    $current = $this->State($sources, $targets)['source_ids'];
                    if (array_diff($expected, $current) || array_diff($current, $expected)) {
                        throw new RuntimeException('Die Quellenwahl hat sich geändert. Bitte nochmals öffnen.');
                    }
                }
                $selection[$action] = self::Ids($input[$action === 'sources' ? 'source_ids' : 'target_ids'] ?? null, $permitted);
                $this->Store('Selection', $selection);
                return $this->State($sources, $targets);
            case 'search':
                $kind = $input['kind'] ?? '';
                if (!in_array($kind, ['all', ...self::KINDS], true)) throw new RuntimeException('Unbekannter Suchfilter.');
                $ids = self::Ids($input['source_ids'] ?? null, $sources);
                return $catalog->search(array_intersect_key($sources, array_fill_keys($ids, true)), $kind, self::Text($input['query'] ?? null, 160), self::Offset($input));
            case 'browse':
                $kind = $input['kind'] ?? '';
                if (!in_array($kind, ['artist', 'album'], true)) throw new RuntimeException('Nur Interpreten und Alben lassen sich öffnen.');
                $source = $sources[self::Text($input['source_id'] ?? null)] ?? throw new RuntimeException('Musikquelle fehlt.');
                return $catalog->browse($source, $kind, self::Text($input['id'] ?? null), self::Offset($input));
            case 'play':
                return $this->PlaySelection($input, $sources, $targets, $catalog, $api);
            case 'radio':
                return $this->PlaySelection($this->Attribute('LastRadio'), $sources, $targets, $catalog, $api);
            case 'volume':
                $target = $this->Player($targets, self::Text($input['target_id'] ?? null));
                $level = self::Level($input['volume'] ?? null);
                $api->volume($target, $this->Server($target), $level);
                $result = $this->ReadPlayer($target, $targets);
                return ['volume' => $result['volume'] ?? $level];
            case 'control':
            case 'transport':
                $command = $input['command'] ?? '';
                if ($command === 'resume') $command = 'start';
                if (!in_array($command, self::COMMANDS, true)) throw new RuntimeException('Ungültiger Wiedergabebefehl.');
                $id = $input['target_id'] ?? ($this->Attribute('Selection')['targets'][0] ?? null);
                $target = $this->Player($targets, self::Text($id));
                $expected = isset($input['expected_members']) ? self::Ids($input['expected_members'], $targets) : null;
                [$coordinator, $members] = $this->Group($target, $targets, $expected);
                if (count($members) > 1 && empty($input['grouped']) && $action === 'transport') {
                    throw new RuntimeException('Dieser Befehl betrifft die ganze Gruppe.');
                }
                if ($target['provider'] === 'bose' && in_array($command, ['next', 'previous'], true) &&
                    $this->SkipBose($target['id'], $command === 'next' ? 1 : -1)) return [];
                $api->transport($coordinator, $this->Server($coordinator), $command);
                if ($target['provider'] === 'bose' && $command === 'stop') {
                    $queue = $this->BufferArray('QueueBose');
                    unset($queue[$target['id']]);
                    $this->StoreBuffer('QueueBose', $queue);
                }
                $this->ReadPlayer($coordinator, $targets);
                return [];
            case 'group_join':
            case 'group_leave':
            case 'group_volume':
            case 'group_sync_volume':
                $target = $this->Player($targets, self::Text($input['target_id'] ?? null));
                if ($target['provider'] === 'bose') throw new RuntimeException('Gruppierung steht für Sonos und LMS zur Verfügung.');
                [$master, $members] = $this->Group($target, $targets, self::Ids($input['expected_members'] ?? null, $targets));
                if ($action === 'group_join' || $action === 'group_leave') {
                    $member = $this->Player($targets, self::Text($input['member_id'] ?? null));
                    $join = $action === 'group_join';
                    if ($master['id'] === $member['id'] || $master['provider'] !== $member['provider'] ||
                        ($master['provider'] === 'lms' && $master['url'] !== $member['url']) ||
                        $join === in_array($member['id'], $members, true)) throw new RuntimeException('Ungültige Gruppenänderung.');
                    $api->grouping($master, $member, $this->Server($master), $join);
                    $this->SetBuffer('SonosGroups', '');
                    $this->ReadPlayer($member, $targets);
                } else {
                    $levels = [];
                    foreach ($members as $member) {
                        $state = $this->ReadPlayer($targets[$member], $targets);
                        $levels[$member] = self::Level($state['volume'] ?? null);
                    }
                    $average = (int) round(array_sum($levels) / count($levels));
                    $delta = $action === 'group_volume' ? self::Level($input['volume'] ?? null) - $average : 0;
                    foreach ($levels as $member => $level) {
                        $requested = $action === 'group_volume' ? max(0, min(100, $level + $delta)) : min($levels);
                        $api->volume($targets[$member], $this->Server($targets[$member]), $requested);
                    }
                    foreach ($members as $member) $this->ReadPlayer($targets[$member], $targets);
                }
                return [];
        }
        throw new RuntimeException('Unbekannte Musikanfrage.');
    }
}
