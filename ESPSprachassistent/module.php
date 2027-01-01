<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/ESPVoiceSearch.php';

class ESPSprachassistent extends IPSModule
{
    private const DEVICE_PANEL_SUFFIX = ' · Individuelle Konfiguration';
    private const CONTROLS = ['pause', 'resume', 'stop', 'previous', 'next'];
    private const MODULE = '{AC4EC68E-0577-4D25-B53E-C43E9857FC74}';
    private const WEBHOOK_CONTROL = '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}';
    private const MUSIC_CENTRE = '{B9C3C7D5-C578-445A-A123-D2774902CDD0}';
    private const PORTABLE_SETTINGS = [
        'location', 'timezone', 'voice', 'web_search', 'auto_memory', 'idle_seconds',
        'gain', 'automatic_gain', 'volume', 'speech_volume', 'sonos_speech_volume', 'voice_output',
        'enabled', 'coordinate', 'sensitivity', 'wake_tone', 'noise_guard_mode',
    ];

    public function Create()
    {
        parent::Create();
        foreach (self::MODEL_OPTIONS as $role => $options) {
            $this->RegisterPropertyString('Choice' . ucfirst($role), 'auto');
        }
        $this->RegisterAttributeString('SharedAccess', '{}');
        $this->RegisterAttributeString('AccessReceipts', '{}');
        $this->RegisterAttributeString('SharedSettings', '{}');
        $this->RegisterAttributeBoolean('CommonInitialised', false);
        $this->RegisterAttributeString('Devices', '{}');
        $this->RegisterAttributeInteger('FleetOwner', 0);
        $this->RegisterPropertyString('FormRevision', '');
        $this->RegisterAttributeString('AppliedRevision', '');
        $this->RegisterPropertyString('Address', '');
        $this->RegisterPropertyString('DeviceID', '');
        $this->RegisterPropertyString('WebPassword', '');
        $this->RegisterPropertyString('SymconAddress', '');
        $this->RegisterPropertyBoolean('PreferredMusicTile', false); // Preserve historical configurations.
        $this->RegisterPropertyInteger('MusicCentreID', -1);
        $this->RegisterPropertyBoolean('DiscoveryRequiresPairing', false);
        $this->RegisterPropertyString('SetupSourceDevice', '');
        $this->RegisterPropertyBoolean('ApproveFirstSetup', false);
        $this->RegisterAttributeString('LinkDevice', '');
        $this->RegisterAttributeString('LinkToken', '');
        $this->RegisterAttributeInteger('LinkSeen', 0);
        $this->RegisterAttributeBoolean('SetupDiscoverySeen', false);
        $this->RegisterAttributeString('SetupDiscoverySource', '');
        $this->RegisterTimer('MusicTile', 0, 'ESPVOICE_RefreshMusicTile($_IPS["TARGET"]);');
        $this->RegisterTimer('PairingStatus', 0, 'ESPVOICE_PollPairingStatus($_IPS["TARGET"]);');
        $this->RegisterTimer('FirmwareStatus', 0, 'ESPVOICE_PollFirmwareStatus($_IPS["TARGET"]);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        if ($this->Retired()) {
            $this->SetVisualizationType(0);
            $this->SetTimerInterval('MusicTile', 0);
            return;
        }
        foreach ($this->ActiveKeys() as $key) $this->At($key, fn() => $this->DSetBuffer('RestoreLinkOnTick', '1'));
        $this->DSetBuffer('SpeechPreview', '');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() === KR_READY) {
            // Symcon can call ApplyChanges while the instance interfaces are still being created.
            $this->DSetTimerInterval('MusicTile', 5000);
            $this->ApplyFormRevision();
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    public function Destroy()
    {
        if (!$this->Retired() && !IPS_InstanceExists($this->InstanceID) && IPS_GetKernelRunlevel() === KR_READY &&
            $this->DReadAttributeString('LinkToken') !== '') {
            try {
                foreach ($this->ActiveKeys() as $id) $this->At($id, fn() => $this->UpdateLinkHook(false));
            } catch (RuntimeException $error) {
                $this->SendDebug('Webhook', $error->getMessage(), 0);
            }
        }
        parent::Destroy();
    }

    private function ActiveCentre(): int
    {
        if (!function_exists('MUSIKZENTRALE_VoiceMusic')) return 0;
        $ids = IPS_GetInstanceListByModuleID(self::MUSIC_CENTRE);
        return $ids === [] ? 0 : min($ids);
    }

    private function SharedCentre(): ?int
    {
        $rule = $this->Rules()['centre'] ?? null;
        return $rule && !in_array($this->Key(), $rule['except'], true) ? $rule['value'] : null;
    }

    private function SelectedCentre(): int
    {
        $selected = $this->SharedCentre() ?? $this->DReadPropertyInteger('MusicCentreID');
        if ($selected === 0) return 0;
        $active = $this->ActiveCentre();
        return $selected === -1 || $selected === $active ? $active : 0;
    }

    private function CentreOptions(): array
    {
        $id = $this->ActiveCentre();
        $name = $id ? IPS_GetName($id) . ' (#' . $id . ')' : 'keine verfügbar';
        $options = [['caption' => 'Keine', 'value' => 0],
            ['caption' => 'Automatisch · ' . $name, 'value' => -1]];
        if ($id) $options[] = ['caption' => $name, 'value' => $id];
        $saved = $this->DReadPropertyInteger('MusicCentreID');
        if ($saved > 0 && $saved !== $id) {
            $options[] = ['caption' => 'Nicht verfügbar (#' . $saved . ')', 'value' => $saved];
        }
        return $options;
    }

    private function RefreshOne(): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        if ($this->DGetBuffer('RestoreLinkOnTick') === '1') {
            $this->DSetBuffer('RestoreLinkOnTick', '');
            $this->RestoreLinkHook();
        }
        if (!$this->HasConfirmedPairing() && trim($this->DReadPropertyString('Address')) !== '' &&
            $this->DGetBuffer('PairingDeadline') === '' && $this->DGetBuffer('FirmwareWatch') === '' &&
            $this->DGetBuffer('PairingAttempt') !== $this->PairingKey()) {
            $this->PairDevice();
        }
        $type = ($this->HasConfirmedPairing() || count($this->ActiveKeys()) > 1)
            ? (defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN') ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN : 1)
            : 0;
        if (!$this->slot && $this->DGetBuffer('MusicTileType') !== (string) $type) {
            $this->SetVisualizationType($type);
            $this->DSetBuffer('MusicTileType', (string) $type);
        }
        if ($this->DGetBuffer('PairingRefresh') === '1') {
            $this->DSetBuffer('PairingRefresh', '');
            $this->DSetTimerInterval('MusicTile', 5000);
            $this->DSetBuffer('DeviceSummaryNext', '');
            $this->ReloadForm();
            if ($type !== 0) {
                $this->UpdateVisualizationValue(json_encode(['event' => 'music_configuration_changed'], JSON_THROW_ON_ERROR));
            }
        }
        $checkingAccess = (int) $this->DGetBuffer('AccessCheckDeadline') > time();
        if ($this->HasConfirmedPairing() && ($checkingAccess || (int) $this->DGetBuffer('DeviceSummaryNext') <= time()) &&
            $this->DGetBuffer('PairingDeadline') === '' && $this->DGetBuffer('FirmwareWatch') === '') {
            $this->DSetBuffer('DeviceSummaryNext', (string) (time() + 15));
            try {
                $status = $this->DeviceStatus();
                $status = $this->CompleteFirstSetup($status);
                $status = $this->SyncDefaults($status);
                $this->UpdateDeviceSummary($status);
                $this->UpdateAccessStatus($this->LinkConfirmed($status) ? $status : []);
                if (!($status['openai_diagnostics']['running'] ?? false) && !($status['mcp_diagnostics']['running'] ?? false)) {
                    $this->DSetBuffer('AccessCheckDeadline', '');
                }
            } catch (RuntimeException) {
                $this->UpdateDeviceSummary([]);
                $this->UpdateAccessStatus([]);
            }
        }
    }

    public function GetVisualizationTile(): string
    {
        if ($this->Retired() || (!$this->HasConfirmedPairing() && count($this->ActiveKeys()) === 1)) {
            return '';
        }
        $name = htmlspecialchars($this->DeviceTileName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return str_replace(['[[ESP_DEVICE_NAME]]','[[ESP_FLEET]]'], [$name,
            json_encode($this->FleetDevicesArray(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR)], file_get_contents(__DIR__ . '/device-tile.html'));
    }

    private function DeviceTileName(array $status = []): string
    {
        $name = trim((string) ($status['symcon']['device_name'] ?? '')) ?: $this->DGetBuffer('ReportedName');
        if ($name !== '') return $name;
        if ($this->slot) return trim((string) ($this->Members()[$this->slot]['name'] ?? '')) ?: 'ESP #' . $this->slot;
        return trim((string) IPS_GetName($this->InstanceID)) ?: 'ESP-Lautsprecher';
    }

    private function SyncOne(int $centre, string $revision, string $json): void
    {
        if ($centre <= 0 || $centre !== $this->SelectedCentre()) return;
        if (!$this->HasConfirmedPairing() || $this->DGetBuffer('FirmwareWatch') !== '' ||
            strlen($json) > 16000 || hash('sha256', $json) !== $revision) return;
        try {
            $status = $this->PairedStatus();
            if (!isset($status['voice_targets']) || ($status['voice_targets']['revision'] ?? '') === $revision ||
                ($status['active'] ?? false)) return;
            $payload = json_decode($json, true, 6, JSON_THROW_ON_ERROR);
            $this->Api('/api/voice-targets', ['action' => 'sync', 'revision' => $revision] + $payload, 5);
            $this->ReloadForm();
        } catch (RuntimeException | JsonException $error) {
            $this->SendDebug('Sprachausgabe-Abgleich', $error->getMessage(), 0);
        }
    }

    public function FindSpeechPlayers(): string
    {
        $this->DSetBuffer('SpeechPreview', '');
        if ($this->SelectedCentre()) return 'Die Musikzentrale verwaltet die Sprachziele.';
        try {
            $this->PairedStatus();
            require_once __DIR__ . '/SpeechNetwork.php';
            require_once __DIR__ . '/SpeechPlayers.php';
            $net = new \EspSpeech\SpeechNetwork();
            $plan = (new \EspSpeech\SpeechPlayers($net))->scan();
            if (!$plan['targets']) return 'Keine Sprachlautsprecher gefunden. Bestehende Ziele bleiben erhalten.';
            $this->DSetBuffer('SpeechPreview', json_encode($plan, JSON_THROW_ON_ERROR));
            $this->ReloadForm();
            return count($plan['targets']) . ' Sprachziele gefunden.';
        } catch (Throwable $error) {
            return 'Suche fehlgeschlagen. ' . $error->getMessage();
        }
    }

    public function ApplySpeechPlayers(): string
    {
        if ($this->SelectedCentre()) return 'Die Musikzentrale verwaltet die Sprachziele.';
        $json = $this->DGetBuffer('SpeechPreview');
        $plan = json_decode($json, true);
        if (empty($plan['targets'])) return 'Bitte zuerst Sprachlautsprecher suchen.';
        try {
            $status = $this->PairedStatus();
            if (!isset($status['voice_targets']) || !empty($status['active']) || $this->DGetBuffer('FirmwareWatch') !== '') {
                return 'Der ESP kann zurzeit keine Sprachziele übernehmen.';
            }
            $this->Api('/api/voice-targets', ['action' => 'sync', 'revision' => hash('sha256', $json)] + $plan, 5);
            $this->DSetBuffer('SpeechPreview', '');
            $this->ReloadForm();
            return 'Sprachziele übernommen. Sprachausgabe in den Geräteeinstellungen auswählen.';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    private function LinkPath(): string
    {
        return '/hook/esp-voice-' . $this->Key();
    }

    private function LinkUrl(): string
    {
        $base = $this->LocalAddress();
        if (!preg_match('~\A(?:http://)?([0-9.]+)(?::([1-9][0-9]{0,4}))?/?\z~', $base, $match)) {
            throw new RuntimeException('Symcon konnte seine lokale IPv4-Adresse für diesen ESP nicht ermitteln.');
        }
        $ip = $match[1];
        $port = (int) ($match[2] ?? 3777);
        $private = preg_match('~\A(?:10\.|192\.168\.|172\.(?:1[6-9]|2[0-9]|3[01])\.)~', $ip);
        if (!$private || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || $port > 65535) {
            throw new RuntimeException('Der Webhook benötigt eine private IPv4-Adresse und einen gültigen HTTP-Port.');
        }
        return 'http://' . $ip . ':' . $port . $this->LinkPath();
    }

    protected function LocalAddress(): string
    {
        $socket = @stream_socket_client('udp://' . $this->Ip() . ':80', $errno, $message, 1);
        if ($socket !== false) {
            $local = explode(':', (string) stream_socket_get_name($socket, false), 2)[0];
            fclose($socket);
            if (filter_var($local, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $local;
        }
        return trim($this->DReadPropertyString('SymconAddress'));
    }

    private function UpdateLinkHook(bool $add, bool $transfer = false): void
    {
        $controller = IPS_GetInstanceListByModuleID(self::WEBHOOK_CONTROL)[0] ?? 0;
        if (!$controller || !IPS_SemaphoreEnter('ESPVoiceWebhookConfig', 3000)) {
            throw new RuntimeException('Symcon-Webhooks sind gerade nicht verfügbar.');
        }
        try {
            $hooks = json_decode(IPS_GetProperty($controller, 'Hooks'), true);
            if (!is_array($hooks)) {
                throw new RuntimeException('Die Webhook-Konfiguration konnte nicht gelesen werden.');
            }
            $path = $this->LinkPath();
            foreach ($hooks as $index => $hook) {
                if (($hook['Hook'] ?? '') !== $path) {
                    continue;
                }
                if ((int) ($hook['TargetID'] ?? 0) !== $this->InstanceID) {
                    if ($transfer && $this->slot && (int) $hook['TargetID'] === $this->slot) {
                        unset($hooks[$index]);
                        continue;
                    }
                    throw new RuntimeException('Dieser Webhook-Pfad ist bereits vergeben.');
                }
                if ($add) {
                    return;
                }
                unset($hooks[$index]);
            }
            if ($add) {
                $hooks[] = ['Hook' => $path, 'TargetID' => $this->InstanceID];
            }
            IPS_SetProperty($controller, 'Hooks', json_encode(array_values($hooks), JSON_THROW_ON_ERROR));
            IPS_ApplyChanges($controller);
        } finally {
            IPS_SemaphoreLeave('ESPVoiceWebhookConfig');
        }
    }

    private function RestoreLinkHook(): void
    {
        if ($this->DReadAttributeString('LinkToken') !== '') {
            try {
                $this->UpdateLinkHook(true);
            } catch (RuntimeException $error) {
                $this->SendDebug('Webhook', $error->getMessage(), 0);
            }
        }
    }

    private function DeviceStatus(): array
    {
        $status = $this->Api('/api/status', null, 3);
        $device = $status['symcon_link']['device_id'] ?? '';
        if (!is_string($device) || !preg_match('~\A[0-9a-f]{12}\z~', $device)) {
            throw new RuntimeException('Die installierte Firmware unterstützt die Kopplung in Symcon noch nicht. Bitte aktualisieren.');
        }
        $expected = strtolower(trim($this->DReadPropertyString('DeviceID')));
        $linked = $this->DReadAttributeString('LinkDevice');
        if (($expected !== '' && $expected !== $device) || ($linked !== '' && $linked !== $device)) {
            throw new RuntimeException('Die gespeicherte Adresse gehört zu einem anderen ESP-Lautsprecher.');
        }
        return $status;
    }

    private function PairingKey(): string
    {
        return hash('sha256', serialize([
            trim($this->DReadPropertyString('Address')),
            $this->DReadPropertyString('DeviceID'),
            $this->DReadPropertyString('WebPassword'),
        ]));
    }

    public function PairDevice(): string
    {
        if ((int) $this->DGetBuffer('PairingDeadline') > time()) {
            return $this->DGetBuffer('PairingCaption');
        }
        $this->DSetBuffer('PairingAttempt', $this->PairingKey());
        $this->ShowPairingStatus('Kopplung läuft …');
        try {
            $status = $this->DeviceStatus();
            $link = $status['symcon_link'];
            if (!($status['web_password_set'] ?? false) && !($link['passwordless'] ?? false) &&
                !($link['physical_confirmation'] ?? false)) {
                throw new RuntimeException('Die installierte Firmware unterstützt die Kopplung ohne Web-Passwort noch nicht. Bitte aktualisieren.');
            }
            $device = $status['symcon_link']['device_id'];
            $url = $this->LinkUrl();
            $this->UpdateLinkHook(true);
            $token = $this->DReadAttributeString('LinkToken') ?: bin2hex(random_bytes(32));
            $this->DWriteAttributeString('LinkToken', $token);
            $this->DWriteAttributeString('LinkDevice', $device);
            $this->DWriteAttributeInteger('LinkSeen', 0);
            $result = $this->Api('/api/symcon-link', ['url' => $url, 'token' => $token, 'device_id' => $device], 5);
            if (!$this->HasConfirmedPairing()) {
                $waiting = ($result['awaiting_confirmation'] ?? false) === true;
                $this->DSetBuffer('PairingDeadline', (string) (time() + ($waiting ? 75 : 16)));
                $this->DSetTimerInterval('PairingStatus', 1000);
                return $this->ShowPairingStatus($waiting ? 'Der ESP wartet auf die Bestätigung mit der BOOT-Taste.'
                    : 'Kopplung läuft. Warte auf den ESP.');
            }
            return $this->ShowPairingStatus('Gekoppelt. Der ESP ist verbunden.');
        } catch (RuntimeException $error) {
            return $this->ShowPairingStatus($error->getMessage(), true);
        }
    }

    private function ProcessDeviceHook()
    {
        $token = $this->DReadAttributeString('LinkToken');
        $paths = array_map(static fn ($path) => parse_url((string) $path, PHP_URL_PATH),
            [$_SERVER['SCRIPT_NAME'] ?? '', $_SERVER['REQUEST_URI'] ?? '', $_SERVER['HOOK'] ?? '']);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !in_array($this->LinkPath(), $paths, true) ||
            (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 4096 || $token === '' ||
            !hash_equals($token, (string) ($_SERVER['HTTP_X_ESP_LINK'] ?? ''))) {
            http_response_code(403);
            echo '{"handled":true,"ok":false,"error":"Webhook-Zugriff verweigert."}';
            return;
        }
        $body = file_get_contents('php://input', false, null, 0, 4097);
        if ($body === false || strlen($body) > 4096) $body = '';
        if ($this->AcceptLinkMessage($body)) {
            header('Content-Type: application/json');
            echo '{"ok":true}';
        } elseif (($request = json_decode($body, true, 12)) && is_array($request) &&
            in_array($request['event'] ?? '', ['music','firmware'], true) &&
            ($request['device_id'] ?? '') === $this->DReadAttributeString('LinkDevice')) {
            header('Content-Type: application/json');
            if ($request['event'] === 'firmware') {
                echo json_encode($this->VoiceFirmware($request), JSON_INVALID_UTF8_SUBSTITUTE);
                return;
            }
            $centre = $this->SelectedCentre();
            echo $centre > 0
                ? MUSIKZENTRALE_VoiceMusic($centre, json_encode($request, JSON_THROW_ON_ERROR))
                : '{"handled":false}';
        } else {
            http_response_code(400);
            echo '{"handled":true,"ok":false,"error":"Ungültige Webhook-Nachricht."}';
        }
    }

    protected function AcceptLinkMessage(string $body): bool
    {
        $message = json_decode($body, true, 4);
        $device = $this->DReadAttributeString('LinkDevice');
        if (!is_array($message) || count($message) !== 2 || $device === '' ||
            ($message['device_id'] ?? '') !== $device || ($message['event'] ?? '') !== 'paired') {
            return false;
        }
        $this->CompletePairing();
        return true;
    }

    private function CompletePairing(): void
    {
        $this->DSetBuffer('PairingDeadline', '');
        $this->DSetTimerInterval('PairingStatus', 0);
        $this->ShowPairingStatus('Gekoppelt. Der ESP ist verbunden.');
        if ($this->HasConfirmedPairing()) return;
        $this->DWriteAttributeInteger('LinkSeen', time());
        $this->DSetBuffer('PairingRefresh', '1');
        $this->DSetTimerInterval('MusicTile', 250);
    }

    private function ShowPairingStatus(string $caption, bool $retry = false): string
    {
        $this->DSetBuffer('PairingCaption', $caption);
        $this->DUpdateFormField('LinkStatus', 'caption', $caption);
        $this->DUpdateFormField('RetryPairing', 'visible', $retry);
        return $caption;
    }

    private function PollOnePairing(): void
    {
        $deadline = (int) $this->DGetBuffer('PairingDeadline');
        if ($deadline === 0) {
            $this->DSetTimerInterval('PairingStatus', 0);
            return;
        }
        try {
            $status = $this->DeviceStatus();
            $link = $status['symcon_link'];
            if (($link['authenticated'] ?? false) && ($link['configured'] ?? false) &&
                !($link['checking'] ?? false) && !($link['awaiting_confirmation'] ?? false)) {
                $this->CompletePairing();
                return;
            }
            $caption = $this->LinkSummary($status);
        } catch (RuntimeException $error) {
            $caption = $error->getMessage();
        }
        if (time() >= $deadline) {
            $this->DSetBuffer('PairingDeadline', '');
            $this->DSetTimerInterval('PairingStatus', 0);
            $this->ShowPairingStatus($caption, true);
        }
    }

    public function HasConfirmedPairing(): bool
    {
        return $this->DReadAttributeInteger('LinkSeen') > 0;
    }

    private function LinkSummary(array $status): string
    {
        $link = $status['symcon_link'];
        if ($link['awaiting_confirmation'] ?? false) {
            return 'Der ESP wartet auf die Bestätigung mit der BOOT-Taste.';
        }
        if ($link['checking'] ?? false) {
            return 'Der ESP prüft den Webhook.';
        }
        if ($this->LinkConfirmed($status)) {
            return 'Gekoppelt. Der ESP ist verbunden.';
        }
        if ($this->DReadAttributeString('LinkToken') !== '') {
            $code = (int) ($link['last_http'] ?? 0);
            return $code ? sprintf('Der Webhook hat noch keine Kopplung bestätigt (HTTP %d).', $code)
                : 'Keine Rückmeldung vom ESP. Symcon-Adresse und HTTP-Port prüfen und erneut koppeln.';
        }
        return ($link['passwordless'] ?? false) || ($link['physical_confirmation'] ?? false) || ($status['web_password_set'] ?? false)
            ? 'Bereit zum Koppeln.' : 'Direkte Kopplung ohne Web-Passwort ab Beta 0.50.81 verfügbar.';
    }

    public function CheckPairing(): string
    {
        try {
            $status = $this->DeviceStatus();
            if ($this->LinkConfirmed($status)) {
                $this->ReloadForm();
            }
            return $this->LinkSummary($status);
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    private function DeviceSettings(array $status): array
    {
        $settings = [];
        $add = static function (string $key, string $caption, mixed $value, array $field = []) use (&$settings): void {
            if ($value === null) {
                return;
            }
            $settings[$key] = $field + [
                'type' => is_bool($value) ? 'CheckBox' : 'ValidationTextBox',
                'name' => 'DeviceSetting_' . $key, 'caption' => $caption, 'value' => $value
            ];
        };
        $choices = static fn (array $options): array => [
            'type' => 'Select', 'options' => array_map(
                static fn ($caption, $value): array => ['caption' => $caption, 'value' => $value],
                $options, array_keys($options)
            )
        ];
        $number = static fn (int $maximum, string $suffix): array => [
            'type' => 'NumberSpinner', 'minimum' => 0, 'maximum' => $maximum, 'suffix' => $suffix,
        ];

        $add('device_name', 'Gerätename', $status['symcon']['device_name'] ?? null);
        $add('room', 'Raum', $status['symcon']['room'] ?? null);
        $add('location', 'Standort', $status['assistant']['location'] ?? null);
        $add('timezone', 'Zeitzone', $status['assistant']['timezone'] ?? null, $choices(
            array_combine($status['timezones'] ?? [], $status['timezones'] ?? [])
        ));
        $add('voice', 'Stimme', $status['assistant']['voice'] ?? null, $choices(
            array_combine($status['voices'] ?? [], $status['voices'] ?? [])
        ));
        $add('web_search', 'Websuche erlauben', $status['assistant']['web_search'] ?? null);
        $add('auto_memory', 'Automatische Erinnerungen', $status['assistant']['auto_memory'] ?? null);
        $add('idle_seconds', 'Gesprächsnachlauf', $status['idle_seconds'] ?? null, $number(60, 's'));
        $add('volume', 'ESP-Lautstärke', $status['volume'] ?? null, $number(100, '%'));
        $add('gain', 'Mikrofonverstärkung', $status['gain'] ?? null, $choices(
            array_combine([0, 3, 6, 9, 12, 15, 18, 21, 24, 27, 30, 36],
                ['0 dB', '3 dB', '6 dB', '9 dB', '12 dB', '15 dB', '18 dB', '21 dB', '24 dB', '27 dB', '30 dB', '36 dB'])
        ));
        $add('automatic_gain', 'Automatische Mikrofonverstärkung', $status['microphone']['automatic'] ?? null);
        $add('enabled', 'Aktivierungswort einschalten', $status['wake']['enabled'] ?? null);
        $add('coordinate', 'Mit anderen ESP-Lautsprechern abstimmen', $status['wake']['coordinate'] ?? null);
        $linear = ($status['wake']['sensitivity_scale'] ?? 1) === 2;
        $add('sensitivity', $linear ? 'Weckwortempfindlichkeit (Stufe 0–418)' : 'Empfindlichkeit des Aktivierungsworts',
            $status['wake']['sensitivity'] ?? null, $linear ? $number(418, '') : $number(100, '%'));
        $add('wake_tone', 'Quittierton', $status['wake']['wake_tone'] ?? null);
        $add('verify_local', 'Zweite lokale KI-Prüfung (Test)', $status['wake']['verify_local'] ?? null);
        $add('noise_guard_mode', 'Sprachprüfung', $status['wake']['noise_guard_mode'] ?? null, $choices([0 => 'Aus', 4 => 'OpenAI']));

        $targets = ['esp' => 'Dieser ESP-Lautsprecher'];
        $voiceOutput = 'esp';
        $voiceTargets = $status['voice_targets'] ?? $status['music_targets'] ?? null;
        foreach ($voiceTargets['targets'] ?? [] as $target) {
            if (!($target['allowed'] ?? false) || !in_array($target['provider'] ?? '', ['sonos', 'lms', 'bose'], true)) {
                continue;
            }
            $targets[$target['id']] = $target['name'];
            if (isset($status['voice_targets'])) {
                $add('mute_' . $target['id'], 'Im Gespräch stumm · ' . $target['name'],
                    (bool) ($target['conversation_mute'] ?? false), ['name' => 'DeviceMute_' . bin2hex($target['id'])]);
            }
            if ($target['voice_output'] ?? false) {
                $voiceOutput = $target['id'];
            }
        }
        $add('voice_output', 'Sprachantwort ausgeben auf', $voiceTargets !== null ? $voiceOutput : null, $choices($targets));
        $add('speech_volume', 'Sprachlautstärke', $status['speech_volume'] ?? null,
            $number(100, '%') + ['visible' => $voiceOutput === 'esp' || !isset($status['sonos_speech_volume'])]);
        $add('sonos_speech_volume', 'Sprachlautstärke', $status['sonos_speech_volume'] ?? null,
            $number(100, '%') + ['visible' => $voiceOutput !== 'esp']);
        return $settings;
    }

    public function DownloadLmsPcmPlugin(): string
    {
        $file = dirname(__DIR__) . '/libs/lms/ESPSprachassistentPCM-0.1.2.zip';
        $archive = @file_get_contents($file);
        if ($archive === false || $archive === '') {
            return 'Das PCM-Plugin fehlt im installierten Symcon-Modul.';
        }
        return 'data:application/zip;base64,' . base64_encode($archive);
    }

    private const SETTING_GROUPS = [
        'Sprachassistent'=>['voice','idle_seconds','location','timezone','web_search','auto_memory'],
        'Ton und Weckwort'=>['volume','speech_volume','sonos_speech_volume','gain','automatic_gain',
            'enabled','coordinate','sensitivity','wake_tone','verify_local','noise_guard_mode']
    ];

    private static function ConfigurationPanels(array $sections): array
    {
        $items = [];
        foreach (['OpenAI','MCP','Sprachassistent','Ton und Weckwort','Musikzentrale','Nextcloud'] as $title) {
            if (empty($sections[$title])) continue;
            $items[] = ['type'=>'ExpansionPanel','caption'=>$title,'expanded'=>false,'items'=>$sections[$title]];
        }
        return $items;
    }

    private function OneForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 16, JSON_THROW_ON_ERROR);
        $support = array_shift($form['actions']);
        foreach ($form['elements'] as $index => $element) {
            if (($element['name'] ?? '') === 'MusicCentreID') {
                $form['elements'][$index]['options'] = $this->CentreOptions();
                if ($this->SharedCentre() !== null) {
                    $form['elements'][$index]['value'] = $this->SharedCentre();
                    $form['elements'][$index]['onChange'] = 'ESPVOICE_DraftField($id, $FormRevision, "ESP' . $this->InstanceID . '_PrimaryCentre", json_encode($MusicCentreID));';
                }
            }
        }
        if (trim($this->DReadPropertyString('Address')) === '') {
            $form['actions'][] = $support;
            return json_encode($form, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        // Keep the static LMS download below the device-specific panels.
        $lmsDownload = array_pop($form['actions']);
        try {
            $status = $this->DeviceStatus();
            $paired = $this->LinkConfirmed($status);
            if ($paired) {
                $this->RememberFields($status);
                // Internal to GetConfigurationForm. Only the admin form receives matching links.
                $form['accessSnapshot'] = [
                    'openai'=>$status['key_set'] ?? $status['key_saved'] ?? null,
                    'mcp'=>$status['symcon']['token_saved'] ?? null,
                    'endpoint'=>$status['symcon']['endpoint'] ?? '',
                    'connected'=>!empty($status['mcp_diagnostics']['ok']) && !empty($status['symcon']['capabilities']['known']),
                    'test'=>$status['update']['test']['url'] ?? null,
                    'diag'=>$status['diagnostics_upload']['url'] ?? null
                ];
            }
            $pairing = (int) $this->DGetBuffer('PairingDeadline') > time();
            $attempted = $this->DGetBuffer('PairingAttempt') === $this->PairingKey();
            $form['actions'][0]['visible'] = !$paired && !$pairing && ($attempted || $this->HasConfirmedPairing());
            $form['actions'][1]['caption'] = match (true) {
                $paired => $this->LinkSummary($status),
                $pairing, $attempted => $this->DGetBuffer('PairingCaption') ?: $this->LinkSummary($status),
                $this->HasConfirmedPairing() => $this->LinkSummary($status),
                default => 'Automatische Kopplung wird vorbereitet.',
            };
            $form['actions'][2]['caption'] = $this->DeviceSummary($status);
            if ($paired) {
                if (isset($status['first_setup'])) {
                    $setupMessage = $this->FirstSetupMessage($status);
                    $form['actions'][] = ['type' => 'Label', 'name' => 'FirstSetupStatus',
                        'caption' => $setupMessage, 'visible' => $setupMessage !== ''];
                }
                $fields = [];
                $prepared = $status['first_setup']['source'] ?? '';
                if (is_string($prepared) && preg_match('/\A[0-9a-f]{12}\z/', $prepared)) {
                    $sourceId = $this->FindSetupSource($prepared);
                    if ($sourceId !== 0) {
                        $fields[] = ['type' => 'Button', 'caption' => 'Übernahme von ' . $this->At($sourceId, fn() => $this->DeviceTileName()) . ' bestätigen',
                            'onClick' => 'ESPVOICE_ConfirmPreparedSetup($id, ' . var_export($prepared, true) . ');'];
                    }
                }
                $sources = ($status['first_setup']['stage'] ?? 'complete') === 'complete' ? $this->SettingsSources() : [];
                if ($sources !== []) {
                    $fields[] = ['type' => 'Select', 'name' => 'SettingsSource', 'caption' => 'Einstellungen übernehmen von',
                        'options' => [['caption' => 'Bitte wählen', 'value' => 0], ...$sources], 'value' => 0];
                    $fields[] = ['type'=>'Label','caption'=>'Name, Raum und zentrale Vorgaben bleiben erhalten. ' .
                        ($this->ManagedAccess() || empty($status['first_setup']['supports_existing'])
                            ? 'Die bisherigen Zugänge bleiben erhalten.'
                            : 'OpenAI, MCP und Nextcloud-Zugänge werden mitkopiert.')];
                    $fields[] = ['type' => 'Button', 'caption' => 'Auf ' . $this->DeviceTileName($status) . ' übernehmen',
                        'onClick' => 'echo ESPVOICE_CopyDeviceSettings($id, (int) $SettingsSource);'];
                }
                $settings = $this->DeviceSettings($status);
                foreach ($this->DefaultsForDevice() as $field=>$value) {
                    // Show the actual wake threshold until the ESP confirms the shared value.
                    if ($field !== 'sensitivity' && isset($settings[$field])) $settings[$field]['value'] = $value;
                }
                if ($fields) {
                    $form['actions'][] = ['type'=>'ExpansionPanel','caption'=>'Einstellungen übernehmen','items'=>$fields];
                    $fields = [];
                }
                foreach (['speech_volume'=>'Sprachlautstärke am ESP', 'sonos_speech_volume'=>'Sprachlautstärke externe Geräte'] as $k=>$caption) {
                    if (isset($settings[$k])) {
                        $settings[$k]['caption'] = $caption;
                        unset($settings[$k]['visible']);
                    }
                }
                [$openai, $mcp] = $this->AccessStatusFields($status);
                $sections = [
                    'OpenAI'=>[$openai,
                        ['type'=>'PasswordTextBox','name'=>'OpenAIInput','caption'=>'Neuer OpenAI-Schlüssel'],
                        ['type'=>'Label','caption'=>'Leer lassen, um den gespeicherten Schlüssel zu behalten.']],
                    'MCP'=>[$mcp,
                        ['type'=>'ValidationTextBox','name'=>'MCPAddressInput','caption'=>'MCP-Adresse',
                            'value'=>(string) ($status['symcon']['endpoint'] ?? '')],
                        ['type'=>'PasswordTextBox','name'=>'MCPTokenInput','caption'=>'Neuer MCP-Token'],
                        ['type'=>'Button','caption'=>'OpenAI und MCP prüfen','onClick'=>'ESPVOICE_SaveAndCheckAccess($id, "", "", "");'],
                        ['type'=>'Label','name'=>'AccessFeedback','caption'=>'']]
                ];
                foreach (self::SETTING_GROUPS as $title=>$keys) {
                    $extra = $title === 'Sprachassistent' ? ['device_name','room'] : ['voice_output'];
                    foreach ([...$extra, ...$keys] as $name) {
                        if (isset($settings[$name])) $sections[$title][] = $settings[$name];
                    }
                }
                $mute = array_filter($settings, static fn($k)=>str_starts_with($k, 'mute_'), ARRAY_FILTER_USE_KEY);
                if ($mute) $sections['Ton und Weckwort'][] = ['type'=>'ExpansionPanel','caption'=>'Im Gespräch stumm','items'=>array_values($mute)];
                $sections['Ton und Weckwort'][] = ['type'=>'Label','name'=>'DeviceSettingsStatus','caption'=>''];
                if (isset($status['update'])) {
                    $form['actions'][] = $this->FirmwareForm($status);
                    if (isset($status['update']['test'])) {
                        $sections['Nextcloud'][] = ['type'=>'ValidationTextBox','name'=>'TestFirmwareAddress',
                            'caption'=>'Nextcloud · Testfirmware (Freigabelink oder HTTPS-Adresse zu ota-test.json)',
                            'value'=>(string) ($status['update']['test']['url'] ?? '')];
                    }
                }
                if (isset($status['diagnostics_upload'])) {
                    $sections['Nextcloud'] = [...($sections['Nextcloud'] ?? []), ...$this->DiagnosticsForm($status['diagnostics_upload'])['items']];
                }
                $form['sections'] = $sections;
            }
        } catch (RuntimeException $error) {
            $form['actions'][0]['visible'] = $this->HasConfirmedPairing() ||
                ($this->DGetBuffer('PairingDeadline') === '' && $this->DGetBuffer('PairingAttempt') === $this->PairingKey());
            $form['actions'][1]['caption'] = $error->getMessage();
            $form['actions'][2]['caption'] = $this->DeviceSummary([]);
        }
        if (!$this->SelectedCentre() && isset($status['voice_targets']) && !empty($paired)) {
            $preview = json_decode($this->DGetBuffer('SpeechPreview'), true);
            $form['actions'][] = ['type' => 'ExpansionPanel', 'caption' => 'Sprachlautsprecher im Heimnetz', 'items' => [
                ['type' => 'Button', 'caption' => 'Sprachlautsprecher suchen', 'onClick' => 'echo ESPVOICE_FindSpeechPlayers($id);'],
                ['type' => 'Label', 'caption' => $preview ? implode(', ', array_column($preview['targets'], 'name')) :
                    'Sonos, Bose SoundTouch und LMS ohne Serverpasswort. Die Suche ändert keine Einstellungen.'],
                ['type' => 'Button', 'caption' => 'Gefundene Sprachziele übernehmen', 'visible' => !empty($preview),
                    'confirm' => 'Bisherige Sprachziele und LMS-Zugänge auf diesem ESP durch die Suchergebnisse ersetzen?',
                    'onClick' => 'echo ESPVOICE_ApplySpeechPlayers($id);']
            ]];
        }
        $form['actions'][] = $lmsDownload;
        $form['actions'][] = $support;
        return json_encode($form, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function DeviceSummary(array $status): string
    {
        $version = $status['update']['installed_version'] ?? $status['firmware'] ?? '';
        if ($version !== '') $this->DSetBuffer('LastFirmwareVersion', $version);
        $firmware = $version ?: $this->DGetBuffer('LastFirmwareVersion');
        $detail = $status === [] ? 'ESP nicht erreichbar · Kein aktueller Abgleich'
            : (!$this->LinkConfirmed($status) ? 'Kopplung ausstehend'
                : (($status['update']['boot_confirmed'] ?? true) ? 'Mit ESP synchronisiert' : 'Warte auf Bestätigung des Neustarts'));
        return ($firmware === '' ? 'Firmware unbekannt' : 'Firmware ' . $firmware) . ' · ' . $detail;
    }

    private function UpdateDeviceSummary(array $status): void
    {
        if ($status) $this->DSetBuffer('ModelStatus', json_encode($status['openai_models'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE));
        $this->RememberFields($status);
        $caption = $this->DeviceSummary($status);
        $shared = $this->SharedStatus($status);
        if ($shared !== '') $caption .= ' · ' . $shared;
        if (!empty($status['symcon']['device_name'])) $this->DSetBuffer('ReportedName', $status['symcon']['device_name']);
        $this->DSetBuffer('Activity', !$status ? 'Offline' : (!empty($status['active']) ? 'Gespräch aktiv' : 'Bereit'));
        if ($status) {
            $field = $this->DeviceSettings($status)['voice_output'] ?? [];
            $this->DSetBuffer('Output', array_column($field['options'] ?? [], 'caption', 'value')[$field['value'] ?? ''] ?? '');
        }
        $overview = $this->DeviceTileName($status) . ' · ' . $this->DGetBuffer('Activity');
        if ($this->DGetBuffer('LastFirmwareVersion') !== '') $overview .= ' · ' . $this->DGetBuffer('LastFirmwareVersion');
        if ($shared !== '' && $shared !== 'Gemeinsame Einstellungen übernommen') $overview .= ' · ' . $shared;
        if ($overview !== $this->DGetBuffer('Overview')) {
            $this->DSetBuffer('Overview', $overview);
            $this->DUpdateFormField('Overview', 'caption', $overview . (count($this->ActiveKeys()) > 1 ? self::DEVICE_PANEL_SUFFIX : ''));
        }
        if ($caption !== $this->DGetBuffer('DeviceSummaryCaption')) {
            $this->DSetBuffer('DeviceSummaryCaption', $caption);
            $this->DUpdateFormField('DeviceSummary', 'caption', $caption);
        }
    }

    private function AccessStatusFields(array $status): array
    {
        $openai = $status['openai_diagnostics'] ?? [];
        $openaiHttp = (int) ($openai['http_status'] ?? 0);
        $hasKey = $status['key_set'] ?? $status['key_saved'] ?? null;
        $openaiText = match (true) {
            $status === [] => 'Kein aktueller Abgleich mit dem ESP',
            $hasKey === false => 'Kein Schlüssel gespeichert',
            ($status['active'] ?? false) && ($status['voice_ready'] ?? false) => 'Sprachverbindung aktiv',
            $hasKey && !isset($status['openai_diagnostics']) => 'Schlüssel gespeichert · Prüfung auf dieser Firmware nicht verfügbar',
            ($openai['running'] ?? false) === true => 'Prüfung läuft',
            ($openai['checked'] ?? false) !== true => $hasKey ? 'Schlüssel gespeichert · Noch nicht geprüft' : 'Schlüsselstatus unbekannt',
            $openaiHttp >= 200 && $openaiHttp < 300 => 'Schlüssel bei der letzten Prüfung bestätigt',
            $openaiHttp === 401 => 'Schlüssel abgewiesen (HTTP 401)',
            $openaiHttp === 403 => 'Berechtigung für die Prüfung fehlt (HTTP 403)',
            $openaiHttp === 429 => 'API-Limit erreicht (HTTP 429)',
            $openaiHttp > 0 => 'API-Prüfung fehlgeschlagen (HTTP ' . $openaiHttp . ')',
            default => 'OpenAI war bei der Prüfung nicht erreichbar',
        };

        $mcp = $status['mcp_diagnostics'] ?? [];
        $symcon = $status['symcon'] ?? [];
        $mcpHttp = (int) ($mcp['http_status'] ?? 0);
        $mcpText = match (true) {
            $status === [] => 'Kein aktueller Abgleich mit dem ESP',
            empty($symcon['endpoint']) => 'Keine MCP-Adresse eingerichtet',
            ($mcp['running'] ?? false) === true => 'Prüfung läuft',
            ($mcp['ok'] ?? false) && ($symcon['capabilities']['known'] ?? false) => 'Verbunden · Funktionskatalog erfolgreich gelesen',
            $mcpHttp === 401 => empty($symcon['token_saved']) ? 'Token erforderlich (HTTP 401)' : 'Token abgewiesen (HTTP 401)',
            $mcpHttp === 403 => 'Zugriff verweigert (HTTP 403)',
            $mcpHttp === 404 => 'MCP-Pfad nicht gefunden (HTTP 404)',
            !empty($mcp['transport_error']) || !empty($mcp['errno']) => 'MCP-Server war bei der Prüfung nicht erreichbar',
            empty($mcp['stage']) || ($mcp['ok'] ?? false) => 'Eingerichtet · Noch nicht geprüft',
            $mcpHttp > 0 && ($mcpHttp < 200 || $mcpHttp >= 300) => 'Prüfung fehlgeschlagen (HTTP ' . $mcpHttp . ')',
            default => 'MCP-Prüfung fehlgeschlagen',
        };
        return [
            ['type' => 'Label', 'name' => 'OpenAIStatus', 'caption' => 'OpenAI · ' . $openaiText],
            ['type' => 'Label', 'name' => 'McpStatus', 'caption' => 'MCP · ' . $mcpText],
        ];
    }

    private function UpdateAccessStatus(array $status): void
    {
        foreach ($this->AccessStatusFields($status) as $field) {
            $buffer = $field['name'] . 'Caption';
            if ($this->DGetBuffer($buffer) !== $field['caption']) {
                $this->DSetBuffer($buffer, $field['caption']);
                $this->DUpdateFormField($field['name'], 'caption', $field['caption']);
            }
        }
    }

    private static function FirmwareFields(array $status, bool $test): array
    {
        $update = $status['update'];
        $channel = $test ? ($update['test'] ?? []) : $update;
        $name = $test ? 'TestFirmware' : 'Firmware';
        $version = (string) ($channel['available'] ?? '');
        $busy = ($update['busy'] ?? false) || ($status['active'] ?? false);
        $message = (string) ($channel['message'] ?? '');
        if ($channel['installing'] ?? false) $message .= ' · ' . (int) ($channel['progress'] ?? 0) . ' %';
        return [
            ['type' => 'Label', 'name' => $name . 'Status', 'caption' => $message],
            ['type' => 'Button', 'name' => $name . 'Check', 'caption' => 'Nach Update suchen',
                'enabled' => !$busy && (!$test || !empty($channel['url'])),
                'onClick' => 'ESPVOICE_CheckFirmware($id, ' . ($test ? 'true' : 'false') . ');'],
            ['type' => 'Button', 'name' => $name . 'Install', 'caption' => $version === '' ? 'Installieren' : $version . ' installieren',
                'enabled' => !$busy && $version !== '',
                'confirm' => 'Die Firmware wird installiert. Dieser ESP startet anschliessend neu.',
                'onClick' => 'ESPVOICE_InstallFirmware($id, ' . ($test ? 'true' : 'false') . ');'],
        ];
    }

    private function FirmwareForm(array $status): array
    {
        $update = $status['update'];
        $items = [['type' => 'Label', 'name' => 'InstalledFirmware',
            'caption' => 'Installiert · ' . ($update['installed_version'] ?? 'unbekannt')]];
        foreach ([false, true] as $test) {
            if ($test && !isset($update['test'])) continue;
            $name = $test ? 'TestFirmware' : 'Firmware';
            $channel = $test ? $update['test'] : $update;
            $this->RememberFirmwareOffer($test, $channel);
            $fields = [];
            if (!$test) {
                $fields = [['type' => 'CheckBox', 'name' => 'AutoFirmware', 'caption' => 'Reguläre Updates automatisch installieren',
                    'value' => (bool) ($update['auto_install'] ?? false)]];
            }
            $items[] = ['type' => 'ExpansionPanel', 'caption' => $test ? 'Testversion' : 'Reguläre Firmware',
                'items' => array_merge($fields, self::FirmwareFields($status, $test))];
        }
        return ['type' => 'ExpansionPanel', 'caption' => 'Firmware-Update', 'items' => $items];
    }

    private function RememberFirmwareOffer(bool $test, array $channel): void
    {
        $version = (string) ($channel['available'] ?? '');
        $hash = (string) ($channel['sha256'] ?? '');
        $this->DSetBuffer($test ? 'TestFirmwareOffer' : 'FirmwareOffer',
            $version !== '' && preg_match('/\A[0-9a-f]{64}\z/i', $hash) ? $version . '|' . $hash : '');
    }

    private function UpdateFirmwareStatus(array $status): void
    {
        $update = $status['update'];
        $this->UpdateDeviceSummary($status);
        $this->DUpdateFormField('InstalledFirmware', 'caption', 'Installiert · ' . ($update['installed_version'] ?? 'unbekannt'));
        foreach ([false, true] as $test) {
            if ($test && !isset($update['test'])) continue;
            $this->RememberFirmwareOffer($test, $test ? $update['test'] : $update);
            foreach (self::FirmwareFields($status, $test) as $field) {
                $this->DUpdateFormField($field['name'], 'caption', $field['caption']);
                if (isset($field['enabled'])) $this->DUpdateFormField($field['name'], 'enabled', $field['enabled']);
            }
        }
    }

    public function SaveTestFirmwareAddress(string $url): void
    {
        if (isset($this->ManagedAccess()['test'])) return;
        $status = [];
        try {
            $status = $this->PairedStatus();
            $url = $this->ConfigureTestFirmware($url);
            $this->DUpdateFormField('TestFirmwareAddress', 'value', $url);
        } catch (RuntimeException $error) {
            $channel = $status['update']['test'] ?? [];
            if (isset($channel['url'])) $this->DUpdateFormField('TestFirmwareAddress', 'value', $channel['url']);
            $this->DUpdateFormField('TestFirmwareStatus', 'caption', $error->getMessage());
        }
    }

    private function ConfigureTestFirmware(string $url): string
    {
        $url = trim($url);
        if (preg_match('~\A(https://[a-z0-9.:-]+(?:/[^\x00-\x20?#]+)?)/s/([a-z0-9_-]+)/?\z~i', $url, $match)) {
            $url = $match[1] . '/public.php/dav/files/' . $match[2] . '/ota-test.json';
        }
        $this->Api('/api/update', ['action' => 'configure_test', 'url' => $url], 5);
        $this->WatchFirmware(true, '', 30);
        return $url;
    }

    public function SetAutoFirmware(bool $enabled): void
    {
        $status = [];
        try {
            $status = $this->PairedStatus();
            $this->Api('/api/update', ['action' => 'auto_install', 'enabled' => $enabled], 5);
            $this->DUpdateFormField('FirmwareStatus', 'caption', 'Update-Einstellung am ESP gespeichert.');
        } catch (RuntimeException $error) {
            if (isset($status['update']['auto_install'])) {
                $this->DUpdateFormField('AutoFirmware', 'value', $status['update']['auto_install']);
            }
            $this->DUpdateFormField('FirmwareStatus', 'caption', $error->getMessage());
        }
    }

    public function CheckFirmware(bool $test): void
    {
        $name = $test ? 'TestFirmware' : 'Firmware';
        try {
            $this->PairedStatus();
            $this->StartFirmwareCheck($test);
            $this->DUpdateFormField($name . 'Status', 'caption', 'Der ESP sucht nach einem Update …');
        } catch (RuntimeException $error) {
            $this->DUpdateFormField($name . 'Status', 'caption', $error->getMessage());
        }
    }

    private function StartFirmwareCheck(bool $test): void
    {
        $this->Api('/api/update', ['action' => $test ? 'check_test' : 'check'], 5);
        $this->WatchFirmware($test, '', 30);
    }

    public function InstallFirmware(bool $test): void
    {
        $name = $test ? 'TestFirmware' : 'Firmware';
        try {
            $status = $this->PairedStatus();
            $offer = explode('|', $this->DGetBuffer($name . 'Offer'), 2);
            $this->StartFirmwareInstall($test, $status, $offer);
            $this->DUpdateFormField($name . 'Status', 'caption', 'Der ESP lädt die Firmware …');
        } catch (RuntimeException $error) {
            $this->DUpdateFormField($name . 'Status', 'caption', $error->getMessage());
        }
    }

    // The requesting ESP checks itself and queues its own OTA after the conversation.
    // Peers always use their own configured manifests. No URLs or secrets cross this hook.
    private function VoiceFirmware(array $request): array
    {
        $invalid = ['handled'=>true,'ok'=>false,'accepted'=>false,'error'=>'Ungültige Anfrage oder unbekanntes Ziel.'];
        $tool = $request['tool'] ?? '';
        $install = $tool === 'speaker_update_install';
        $args = $request['arguments'] ?? null;
        if (!$this->HasConfirmedPairing() || !is_array($args) ||
            (!$install && ($tool !== 'speaker_update_check' || $args !== []))) return $invalid;
        $source = $args['source'] ?? '';
        $target = $args['target'] ?? '';
        if ($install && (count($args) !== 2 || !is_string($target) ||
            !in_array($source, ['github','nextcloud'], true))) return $invalid;
        $origin = $this->Key();
        $rows = [];
        foreach ($this->FleetDevicesArray() as $device) {
            $id = $device['key'];
            if (!$device['paired'] || $id === $origin ||
                ($install && $target !== 'all' && $target !== (string)$id)) continue;
            $rows[$id] = ['target'=>(string)$id,'name'=>$device['name']];
        }
        if ($install && !$rows && $target !== 'all') return $invalid;
        $deadline = microtime(true) + 21;
        $ok = true;
        foreach ($install ? [$source] : ['github','nextcloud'] as $channel) {
            $test = $channel === 'nextcloud';
            $waiting = [];
            $end = min($deadline, microtime(true) + ($install ? 17 : 10));
            foreach (array_keys($rows) as $id) {
                $rows[$id][$channel] = 'check_failed';
                if (microtime(true) >= $end) { $ok = false; continue; }
                try {
                    $status = $this->At($id, fn() => $this->PairedStatus());
                    $u = $status['update'] ?? [];
                    $rows[$id]['installed_version'] = $u['installed_version'] ?? '';
                    if ($test && empty($u['test']['url']) && empty($u['test']['configured'])) {
                        $rows[$id][$channel] = 'not_configured';
                        if ($install) $ok = false;
                        continue;
                    }
                    if (!empty($status['active']) || !empty($u['busy']) || !empty($u['voice_pending'])) {
                        $rows[$id][$channel] = 'busy';
                        $ok = false;
                        continue;
                    }
                    $this->At($id, fn() => $this->Api('/api/update', ['action'=>$test ? 'check_test' : 'check'], 3));
                    $waiting[$id] = true;
                } catch (RuntimeException $e) { $ok = false; }
            }
            while ($waiting && microtime(true) < $end) {
                usleep(150000);
                foreach (array_keys($waiting) as $id) {
                    if (microtime(true) >= $end) break;
                    try {
                        $status = $this->At($id, fn() => $this->PairedStatus());
                        $u = $status['update'] ?? [];
                        if (!empty($u['busy'])) continue;
                        $offer = $test ? ($u['test'] ?? []) : $u;
                        $version = $offer['available'] ?? '';
                        if ($version !== '') {
                            $rows[$id][$channel] = ['available'=>$version];
                            if ($install) {
                                $this->At($id, fn() => $this->StartFirmwareInstall($test, $status,
                                    [$version, $offer['sha256'] ?? '']));
                                $rows[$id][$channel]['result'] = 'install_started';
                            }
                        } elseif (!empty($offer['server_version'])) {
                            $rows[$id][$channel] = ['no_newer_version'=>$offer['server_version']];
                        } else $ok = false;
                    } catch (RuntimeException $e) {
                        $ok = false;
                        $rows[$id][$channel] = $install ? 'install_unconfirmed' : 'check_failed';
                    }
                    unset($waiting[$id]);
                }
            }
            if ($waiting) $ok = false;
        }
        return ['handled'=>true,'accepted'=>true,'ok'=>$ok,'here'=>$this->DeviceTileName(),'others'=>array_values($rows)];
    }

    private function StartFirmwareInstall(bool $test, array $status, array $offer): void
    {
        $channel = $test ? ($status['update']['test'] ?? []) : ($status['update'] ?? []);
        if ($offer !== [$channel['available'] ?? '', $channel['sha256'] ?? ''] ||
            $offer[0] === '' || !preg_match('/\A[0-9a-f]{64}\z/i', $offer[1])) {
            throw new RuntimeException('Das Update-Angebot hat sich geändert. Bitte erneut suchen.');
        }
        if ($status['active'] ?? false) throw new RuntimeException('Bitte zuerst das Gespräch beenden.');
        $this->Api('/api/update', ['action' => $test ? 'install_test' : 'install',
            'version' => $offer[0], 'sha256' => $offer[1]], 5);
        $this->WatchFirmware($test, $offer[0], 240);
    }

    private function WatchFirmware(bool $test, string $expected, int $seconds): void
    {
        $this->DSetBuffer('FirmwareWatch', json_encode([$test, $expected, time() + $seconds], JSON_THROW_ON_ERROR));
        foreach (['FirmwareInstall', 'TestFirmwareInstall', 'FirmwareCheck', 'TestFirmwareCheck'] as $field) {
            $this->DUpdateFormField($field, 'enabled', false);
        }
        $this->DSetTimerInterval('FirmwareStatus', 1500);
    }

    private function PollOneFirmware(): void
    {
        $watch = json_decode($this->DGetBuffer('FirmwareWatch'), true);
        if (!$watch) {
            $this->DSetTimerInterval('FirmwareStatus', 0);
            return;
        }
        [$test, $expected, $deadline] = $watch;
        $name = $test ? 'TestFirmware' : 'Firmware';
        $stop = time() >= $deadline;
        try {
            $status = $this->PairedStatus();
            $update = $status['update'] ?? null;
            if (!is_array($update) || !$update) throw new RuntimeException('Der ESP meldet noch keinen Firmwarestatus.');
            $this->UpdateFirmwareStatus($status);
            if ($expected !== '' && ($update['installed_version'] ?? '') === $expected && ($update['boot_confirmed'] ?? false)) {
                $this->DUpdateFormField($name . 'Status', 'caption', $expected . ' installiert und Neustart bestätigt.');
                $stop = true;
            } elseif (!($update['busy'] ?? false) && ($expected === '' || ($update['boot_confirmed'] ?? false))) {
                $stop = true;
            } elseif ($stop) {
                $this->DUpdateFormField($name . 'Status', 'caption', 'Der Abschluss wurde noch nicht bestätigt. Installierte Version prüfen.');
            }
        } catch (RuntimeException $error) {
            $this->UpdateDeviceSummary([]);
            if ($stop) $this->DUpdateFormField($name . 'Status', 'caption', $error->getMessage());
        }
        if ($stop) {
            $this->DSetBuffer('FirmwareWatch', '');
            $this->DSetTimerInterval('FirmwareStatus', 0);
        }
    }

    private function DiagnosticsForm(array $upload): array
    {
        return ['type' => 'ExpansionPanel', 'caption' => 'Nextcloud-Diagnose', 'items' => [
            ['type' => 'ValidationTextBox', 'name' => 'DiagnosticsAddress', 'caption' => 'HTTPS-Freigabe des Diagnoseordners (optional)',
                'value' => (string) ($upload['url'] ?? '')],
            ['type' => 'CheckBox', 'name' => 'DiagnosticsEnabled', 'caption' => 'Diagnose-Upload aktivieren',
                'value' => (bool) ($upload['enabled'] ?? false),
                'onChange' => 'ESPVOICE_ChangeDiagnostics($id, "enabled", "", $DiagnosticsEnabled);'],
            ['type' => 'CheckBox', 'name' => 'DiagnosticsTraining', 'caption' => 'Weckworttraining',
                'visible' => isset($upload['wake_training']), 'value' => (bool) ($upload['wake_training'] ?? false),
                'enabled' => !empty($upload['active']) || !empty($upload['wake_training']),
                'onChange' => 'ESPVOICE_ChangeDiagnostics($id, "wake_training", "", $DiagnosticsTraining);'],
            ['type' => 'Label', 'visible' => isset($upload['wake_training']), 'caption' => 'Der ESP lädt kurze Weckwortausschnitte nach Nextcloud hoch, auch lokale Kandidaten bei aktiver zweiter KI oder ausgeschalteter Sprachprüfung. Nur bei OpenAI-Prüfungen kommt der erkannte Wortlaut mit. Der Ausschnitt kann auch Hintergrundgespräche enthalten (bis zu 2,28 Sekunden).'],
            ['type' => 'Label', 'name' => 'DiagnosticsUploadStatus', 'caption' => ''],
        ]];
    }

    public function ChangeDiagnostics(string $field, string $address, bool $value): void
    {
        $status = [];
        $message = '';
        if ($field === 'address' && isset($this->ManagedAccess()['diag'])) return;
        try {
            $status = $this->PairedStatus()['diagnostics_upload'] ?? throw new RuntimeException('Diagnose nicht verfügbar.');
            $url = (string) ($status['url'] ?? '');
            $payload = match ($field) {
                'address' => ['action' => 'configure_upload', 'url' => trim($address),
                    'enabled' => trim($address) !== '' && !empty($status['enabled'])],
                'enabled' => ['action' => 'configure_upload', 'url' => $url, 'enabled' => $value],
                'wake_training' => ['action' => 'configure_wake_training', 'enabled' => $value],
                default => throw new RuntimeException('Unbekannte Diagnose-Einstellung.'),
            };
            $status = $this->Api('/api/wake-diag', $payload, 5) + $status;
            if ($field === 'wake_training') {
                $this->SyncLegacyTrainingWords($status, $value);
            }
            $message = match ($field) {
                'address' => 'Freigabeadresse gespeichert.',
                'enabled' => !empty($status['active']) ? 'Diagnose-Upload aktiv.' : 'Diagnose-Upload aus.',
                'wake_training' => !empty($status['wake_training']) ? 'Weckworttraining aktiv.' : 'Weckworttraining aus.',
            };
        } catch (RuntimeException $error) {
            $message = $error->getMessage();
            try {
                $status = $this->PairedStatus()['diagnostics_upload'] ?? $status;
            } catch (RuntimeException $unavailable) {
                if (!$status) $this->ReloadForm();
            }
        }
        if ($field === 'address' && isset($status['url'])) $this->DUpdateFormField('DiagnosticsAddress', 'value', $status['url']);
        if (isset($status['enabled'])) $this->DUpdateFormField('DiagnosticsEnabled', 'value', $status['enabled']);
        if (isset($status['wake_training'])) {
            $this->DUpdateFormField('DiagnosticsTraining', 'value', $status['wake_training']);
            $this->DUpdateFormField('DiagnosticsTraining', 'enabled', !empty($status['active']) || $status['wake_training']);
        }
        $this->DUpdateFormField('DiagnosticsUploadStatus', 'caption', $message);
    }

    // Compatibility with forms still open during a module update.
    public function SaveDiagnosticsUpload(string $url, bool $enabled, ?bool $cloudWords = null, ?bool $training = null): void
    {
        if (isset($this->ManagedAccess()['diag'])) return;
        $status = [];
        try {
            $status = $this->PairedStatus()['diagnostics_upload'] ?? [];
            $url = trim($url);
            if ($url !== ($status['url'] ?? '') || $enabled !== ($status['enabled'] ?? false)) {
                $status = $this->Api('/api/wake-diag', ['action' => 'configure_upload', 'url' => $url, 'enabled' => $enabled], 5) + $status;
            }
            if ($training !== null && isset($status['wake_training']) && $training !== $status['wake_training']) {
                $status = $this->Api('/api/wake-diag', ['action' => 'configure_wake_training', 'enabled' => $training], 5) + $status;
            }
            if ($training !== null && isset($status['wake_training'])) {
                $this->SyncLegacyTrainingWords($status, $training);
            }
            $this->DUpdateFormField('DiagnosticsAddress', 'value', $status['url'] ?? $url);
            $this->DUpdateFormField('DiagnosticsUploadStatus', 'caption', $enabled ? 'Diagnose-Upload aktiv.' : 'Diagnose-Upload aus.');
        } catch (RuntimeException $error) {
            if (isset($status['url'])) $this->DUpdateFormField('DiagnosticsAddress', 'value', $status['url']);
            if (isset($status['enabled'])) $this->DUpdateFormField('DiagnosticsEnabled', 'value', $status['enabled']);
            if (isset($status['wake_training'])) $this->DUpdateFormField('DiagnosticsTraining', 'value', $status['wake_training']);
            $this->DUpdateFormField('DiagnosticsUploadStatus', 'caption', $error->getMessage());
        }
    }

    // Firmware 0.50.101 used separate switches. Newer firmware combines both in one event.
    private function SyncLegacyTrainingWords(array $upload, bool $training): void
    {
        if (isset($upload['cloud_words']) && $upload['cloud_words'] !== $training && (!$training || !empty($upload['active']))) {
            $this->Api('/api/wake-diag', ['action' => 'configure_cloud_words', 'enabled' => $training], 5);
        }
    }

    private function PairedStatus(): array
    {
        $status = $this->DeviceStatus();
        if (!$this->LinkConfirmed($status)) {
            throw new RuntimeException('Bitte den ESP zuerst koppeln.');
        }
        return $status;
    }

    private function LinkConfirmed(array $status): bool
    {
        $link = $status['symcon_link'];
        return $this->DReadAttributeInteger('LinkSeen') > 0 && ($link['configured'] ?? false) &&
            ($link['authenticated'] ?? $status['web_password_set'] ?? false);
    }

    public function SaveAccess(string $openai, string $endpoint, string $token): string
    {
        try {
            $status = $this->PairedStatus();
            $this->WriteIndividualAccess($openai, $endpoint, $token, $status);
            $this->DUpdateFormField('OpenAIInput', 'value', '');
            $this->DUpdateFormField('MCPTokenInput', 'value', '');
            return 'Zugangsdaten am ESP gespeichert.';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    public function SaveAndCheckAccess(string $openai, string $endpoint, string $token): void
    {
        try {
            [, $message] = $this->StartAccessChecks($openai, $endpoint, $token, $this->PairedStatus());
            $this->DUpdateFormField('AccessFeedback', 'caption', $message);
        } catch (RuntimeException $error) {
            $this->DSetBuffer('DeviceSummaryNext', '0');
            $this->DUpdateFormField('AccessFeedback', 'caption', $error->getMessage());
        }
    }

    private function StartAccessChecks(string $openai, string $endpoint, string $token, array $status): array
    {
        if (($status['active'] ?? false) || ($status['update']['busy'] ?? false)) {
            throw new RuntimeException('Bitte zuerst das Gespräch oder das Update abwarten.');
        }
        $this->WriteIndividualAccess($openai, $endpoint, $token, $status);
        $this->DUpdateFormField('OpenAIInput', 'value', '');
        $this->DUpdateFormField('MCPTokenInput', 'value', '');
        $status = $this->PairedStatus();
        if ($endpoint !== '') $this->DUpdateFormField('MCPAddressInput', 'value', (string) ($status['symcon']['endpoint'] ?? ''));
        $checks = [];
        $messages = [];
        if ($status['key_set'] ?? $status['key_saved'] ?? false) {
            if (isset($status['openai_diagnostics'])) {
                $checks['OpenAI'] = ['/api/openai-test', 'openai_diagnostics'];
            } else {
                $messages[] = 'Für die OpenAI-Schlüsselprüfung brauchst du Firmware 0.50.84 oder neuer.';
            }
        }
        if (!empty($status['symcon']['endpoint'])) {
            $checks['MCP'] = ['/api/mcp-test', 'mcp_diagnostics'];
        }
        $poll = false;
        foreach ($checks as $name => [$path, $field]) {
            if (!($status[$field]['running'] ?? false)) {
                try {
                    $this->Api($path, ['check' => true], 5);
                    $status[$field]['running'] = true;
                } catch (RuntimeException) {
                    $messages[] = $name . '-Prüfung konnte nicht gestartet werden.';
                    continue;
                }
            }
            $poll = true;
        }
        if ($poll) $this->DSetBuffer('AccessCheckDeadline', (string) (time() + 90));
        $this->UpdateAccessStatus($status);
        return [$status, implode(' ', $messages)];
    }

    private function WriteIndividualAccess(string $openai, string $endpoint, string $token, array $status): void
    {
        $managed = $this->ManagedAccess();
        if (isset($managed['openai'])) $openai = '';
        if (isset($managed['mcp'])) $endpoint = $token = '';
        $this->WriteAccess($openai, $endpoint, $token, $status);
    }

    private function WriteAccess(string $openai, string $endpoint, string $token, array $status): void
    {
        foreach ([$openai, $endpoint, $token] as $field) {
            if (strlen($field) > 512 || preg_match('/[\x00-\x20\x7f]/', $field)) {
                throw new RuntimeException('Bitte die Zugangsdaten und die MCP-Adresse prüfen.');
            }
        }
        $mcp = [];
        if ($endpoint !== '' && $endpoint !== ($status['symcon']['endpoint'] ?? '')) {
            $parts = parse_url($endpoint);
            if ($parts === false || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) ||
                empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                throw new RuntimeException('Bitte eine gültige MCP-Adresse mit HTTP oder HTTPS eingeben.');
            }
            $mcp['endpoint'] = $endpoint;
        }
        if ($token !== '') $mcp['token'] = $token;
        if ($mcp !== []) {
            if (($mcp['endpoint'] ?? ($status['symcon']['endpoint'] ?? '')) === '') {
                throw new RuntimeException('Zum MCP-Token gehört auch eine MCP-Adresse.');
            }
            $this->Api('/api/mcp', $mcp, 5);
        }
        if ($openai !== '') $this->Api('/api/key', ['key' => $openai], 5);
    }

    private function SettingsSources(): array
    {
        $sources = [];
        foreach ($this->FleetDevicesArray() as $row) {
            if ($row['key'] !== $this->Key() && $row['paired'] && $row['device'] !== $this->SetupDeviceIdentifier())
                $sources[] = ['caption' => $row['name'], 'value' => $row['key']];
        }
        usort($sources, static fn (array $a, array $b): int => strnatcasecmp($a['caption'], $b['caption']));
        return $sources;
    }

    public function ReadPortableSettings(): string
    {
        try {
            $fields = $this->PortableFields($this->PairedStatus());
            return json_encode(array_map(static fn (array $field) => $field['value'], $fields),
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (RuntimeException) {
            return 'null';
        }
    }

    private function PortableFields(array $status): array
    {
        $fields = array_filter($this->DeviceSettings($status), static fn (string $key): bool =>
            in_array($key, self::PORTABLE_SETTINGS, true) || str_starts_with($key, 'mute_'), ARRAY_FILTER_USE_KEY);
        if (is_bool($status['update']['auto_install'] ?? null))
            $fields['auto_install'] = ['type' => 'CheckBox', 'name' => 'AutoFirmware',
                'caption' => 'Reguläre Updates automatisch installieren', 'value' => $status['update']['auto_install']];
        return $fields;
    }

    public function SetupDeviceIdentifier(): string
    {
        return $this->HasConfirmedPairing() ? $this->DReadAttributeString('LinkDevice') : '';
    }

    public function SealSetupProfile(string $recipient): string
    {
        try {
            $status = $this->PairedStatus();
            if (!($status['first_setup']['available'] ?? false) || ($status['first_setup']['stage'] ?? '') !== 'complete') {
                return '';
            }
            if (strlen($recipient) !== 88 || base64_decode($recipient, true) === false) return '';
            $result = $this->Api('/api/setup-transfer', ['action' => 'export', 'recipient' => $recipient], 10);
            return is_string($result['capsule'] ?? null) ? $result['capsule'] : '';
        } catch (RuntimeException) {
            return '';
        }
    }

    private function FirstSetupMessage(array $status): string
    {
        $setup = $status['first_setup'] ?? [];
        if ($setup['transferred'] ?? false) return 'Einstellungen und Zugangsdaten wurden übernommen.';
        if (($setup['stage'] ?? '') !== 'waiting') return '';
        if (($setup['source'] ?? '') !== $this->ApprovedSetupSource()) {
            return 'Am ESP ist eine Übernahme vorbereitet. Wähle «Übernahme bestätigen», um sie auszuführen.';
        }
        return $this->DGetBuffer('FirstSetupMessage') ?: 'Die Übernahme vom bisherigen ESP wird vorbereitet.';
    }

    private function ApprovedSetupSource(): string
    {
        return $this->DReadPropertyString('SetupSourceDevice') ?: $this->DReadAttributeString('SetupDiscoverySource');
    }

    private function ReportPreparedSetupFailure(array $status, string $message): void
    {
        $this->DSetBuffer('FirstSetupMessage', $message);
        if (!($status['first_setup']['supports_existing'] ?? false)) return;
        try {
            $this->Api('/api/setup-transfer', ['action' => 'notice', 'message' => $message], 3);
        } catch (RuntimeException) {}
    }

    private function FindSetupSource(string $device): int
    {
        foreach ($this->SettingsSources() as $option) {
            if ($this->At($option['value'], fn() => $this->SetupDeviceIdentifier()) === $device) return $option['value'];
        }
        return 0;
    }

    private function CompleteFirstSetup(array $status): array
    {
        $setup = $status['first_setup'] ?? [];
        if (!$this->LinkConfirmed($status)) return $status;
        if ($this->DReadPropertyBoolean('ApproveFirstSetup') && !$this->DReadAttributeBoolean('SetupDiscoverySeen') &&
            isset($setup['stage'])) {
            // The administrator may have opened Discovery before the mobile selection was made.
            $this->DWriteAttributeBoolean('SetupDiscoverySeen', true);
            $selected = $setup['source'] ?? '';
            if ($setup['stage'] === 'waiting' && $this->ApprovedSetupSource() === '' &&
                is_string($selected) && preg_match('/\A[0-9a-f]{12}\z/', $selected)) {
                $this->DWriteAttributeString('SetupDiscoverySource', $selected);
            }
        }
        if (($setup['stage'] ?? '') !== 'waiting') return $status;
        $approved = $this->ApprovedSetupSource();
        if (!preg_match('/\A[0-9a-f]{12}\z/', $approved) || ($setup['source'] ?? '') !== $approved) return $status;
        try {
            $source = $this->FindSetupSource($approved);
            if (!$source) throw new RuntimeException('Der gewählte ESP ist mit dieser Symcon-Installation nicht gekoppelt.');
            [$status] = $this->TransferSettingsFrom($source, $status);
        } catch (RuntimeException $error) {
            $this->ReportPreparedSetupFailure($status, $error->getMessage());
        }
        $message = $this->FirstSetupMessage($status);
        $this->DUpdateFormField('FirstSetupStatus', 'caption', $message);
        $this->DUpdateFormField('FirstSetupStatus', 'visible', $message !== '');
        return $status;
    }

    public function ConfirmPreparedSetup(string $device): void
    {
        try {
            $status = $this->PairedStatus();
            if (($status['first_setup']['stage'] ?? '') !== 'waiting' || ($status['first_setup']['source'] ?? '') !== $device)
                throw new RuntimeException('Die vorbereitete Auswahl hat sich geändert. Bitte die Instanz neu öffnen.');
            $source = $this->FindSetupSource($device);
            if (!$source) throw new RuntimeException('Der gewählte ESP muss in dieser Symcon-Installation gekoppelt sein.');
            [, $message] = $this->TransferSettingsFrom($source, $status);
        } catch (RuntimeException $error) {
            $message = $error->getMessage();
            if (isset($status) && ($status['first_setup']['source'] ?? '') === $device)
                $this->ReportPreparedSetupFailure($status, $message);
        }
        $this->DUpdateFormField('FirstSetupStatus', 'caption', $message);
        $this->DUpdateFormField('FirstSetupStatus', 'visible', true);
    }

    private function TransferSettingsFrom(int $source, array $status): array
    {
        $setup = $status['first_setup'] ?? [];
        $waiting = ($setup['stage'] ?? '') === 'waiting';
        $sources = array_column($this->SettingsSources(), 'caption', 'value');
        if (!isset($sources[$source])) throw new RuntimeException('Bitte einen anderen gekoppelten ESP wählen.');
        if (!$waiting && ($this->ManagedAccess() || !($setup['supports_existing'] ?? false))) {
            [$status, $message] = $this->ApplySettingsFrom($source, $status);
            if ($this->ManagedAccess()) return [$status, $message . ' Zentrale Zugänge bleiben bestehen.'];
            return [$status, $message . ' Für Zugangsdaten braucht der Ziel-ESP Beta 0.50.90.'];
        }
        if (!($setup['available'] ?? false))
            throw new RuntimeException('Die verschlüsselte Übernahme ist über diese Symcon-Kopplung momentan nicht erreichbar.');
        if (($status['active'] ?? false) || ($status['update']['busy'] ?? false))
            throw new RuntimeException('Bitte zuerst das Gespräch oder das Update abwarten.');
        $device = $this->At($source, fn() => $this->SetupDeviceIdentifier());
        if (!preg_match('/\A[0-9a-f]{12}\z/', $device) || ($waiting && ($setup['source'] ?? '') !== $device))
            throw new RuntimeException('Der gewählte ESP stimmt nicht mit der vorbereiteten Quelle überein.');
        $request = ['action' => 'offer', 'source' => $device];
        if (!$waiting) $request['existing'] = true;
        $offer = $this->Api('/api/setup-transfer', $request, 10);
        $recipient = $offer['recipient'] ?? '';
        $capsule = is_string($recipient) ?
            $this->At($source, fn() => $this->SealSetupProfile($recipient)) : '';
        if ($capsule === '') throw new RuntimeException('Der gewählte ESP konnte das Profil nicht liefern. Er muss gekoppelt sein und mindestens Beta 0.50.89 verwenden.');
        $previous = array_map(static fn (array $field) => $field['value'], $this->PortableFields($status));
        $confirmed = static fn (array $state): bool => ($setup['supports_existing'] ?? false)
            ? ($state['first_setup']['receipt'] ?? null) === $recipient
            : (bool) ($state['first_setup']['transferred'] ?? false);
        try {
            $this->ApplySettingsFrom($source, $status);
            $this->Api('/api/setup-transfer', ['action' => 'import', 'source' => $device, 'capsule' => $capsule], 15);
            $status = $this->PairedStatus();
            if (!$confirmed($status)) throw new RuntimeException('Der ESP hat die Übernahme noch nicht bestätigt.');
        } catch (RuntimeException $error) {
            try {
                $status = $this->PairedStatus();
                $done = $confirmed($status);
                if (!$done)
                    $this->ApplyDeviceSettings($this->ValidateChanges($previous, $this->PortableFields($status)), $status);
            } catch (RuntimeException) {
                throw new RuntimeException($error->getMessage() . ' Bitte den gespeicherten Stand prüfen.', 0, $error);
            }
            if (!$done) throw $error;
        }
        $this->DSetBuffer('FirstSetupMessage', '');
        $this->ReloadForm();
        $this->UpdateVisualizationValue(json_encode(['event' => 'music_configuration_changed'], JSON_THROW_ON_ERROR));
        return [$status, 'Einstellungen und Zugangsdaten von «' . $sources[$source] . '» übernommen.'];
    }

    public function CopyDeviceSettings(int $source): string
    {
        try {
            [, $message] = $this->TransferSettingsFrom($source, $this->PairedStatus());
        } catch (RuntimeException $error) {
            $message = $error->getMessage();
        }
        return $message;
    }

    private function ApplySettingsFrom(int $source, array $status): array
    {
        $sources = array_column($this->SettingsSources(), 'caption', 'value');
        if (!isset($sources[$source])) throw new RuntimeException('Bitte einen anderen gekoppelten ESP wählen.');
        if (($status['active'] ?? false) || ($status['update']['busy'] ?? false)) {
            throw new RuntimeException('Bitte zuerst das Gespräch oder das Update abwarten.');
        }
        $profile = json_decode($this->At($source, fn() => $this->ReadPortableSettings()), true, 6);
        if (!is_array($profile)) {
            throw new RuntimeException('Die Einstellungen von «' . $sources[$source] . '» konnten nicht gelesen werden.');
        }
        $fields = $this->PortableFields($status);
        $changes = array_intersect_key($profile, $fields);
        if (isset($profile['voice_output'], $fields['voice_output']) &&
            !in_array($profile['voice_output'], array_column($fields['voice_output']['options'], 'value'), true))
            throw new RuntimeException('Das gewählte Sprachausgabeziel des Quell-ESP ist am Ziel-ESP noch nicht verfügbar. Bitte die Freigaben der Musikzentrale prüfen.');
        if ($changes === []) throw new RuntimeException('Die beiden ESPs haben keine übertragbaren Einstellungen gemeinsam.');
        $pending = $this->ValidateChanges(array_diff_key($changes, $this->DefaultsForDevice()), $fields);
        if ($pending === []) {
            return [$status, 'Die übertragbaren Einstellungen stimmen bereits überein.'];
        }

        try {
            $this->ApplyDeviceSettings($pending, $status);
            $status = $this->PairedStatus();
        } catch (RuntimeException $error) {
            $this->ReloadForm();
            throw new RuntimeException('Übernahme konnte nicht vollständig bestätigt werden. ' . $error->getMessage(), 0, $error);
        }
        $actual = array_intersect_key($this->PortableFields($status), $pending);
        $actualValues = array_map(static fn (array $field) => $field['value'], $actual);
        foreach ($actual as $field) {
            $this->DUpdateFormField($field['name'], 'value', $field['value']);
        }
        if (array_replace($pending, $actualValues) !== $pending || count($actualValues) !== count($pending)) {
            throw new RuntimeException('Der ESP hat nicht alle Werte bestätigt. Die tatsächlich gespeicherten Einstellungen werden angezeigt.');
        }
        return [$status, 'Einstellungen von «' . $sources[$source] . '» übernommen.'];
    }

    private function DeviceSettingsBaseline(array $fields): string
    {
        return json_encode(array_map(static fn ($field) => $field['value'], $fields),
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function ShowDeviceSpeechVolume(string $target): void
    {
        $this->DUpdateFormField('DeviceSetting_speech_volume', 'visible', $target === 'esp');
        $this->DUpdateFormField('DeviceSetting_sonos_speech_volume', 'visible', $target !== 'esp');
    }

    public function RefreshDeviceSettingsDialog(): string
    {
        try {
            $fields = array_diff_key($this->DeviceSettings($this->PairedStatus()), $this->DefaultsForDevice());
            foreach ($fields as $field) {
                $this->DUpdateFormField($field['name'], 'value', $field['value']);
                $this->DUpdateFormField($field['name'], 'visible', $field['visible'] ?? true);
            }
            $this->DUpdateFormField('DeviceSettingsBaseline', 'value', $this->DeviceSettingsBaseline($fields));
            return '';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    public function SaveDeviceSettings(string $json, string $baselineJson = ''): string
    {
        try {
            $status = $this->PairedStatus();
            $fields = $this->DeviceSettings($status);
            $changes = strlen($json) <= 4096 ? json_decode($json, true, 4) : null;
            if ($baselineJson !== '' && is_array($changes)) {
                $baseline = strlen($baselineJson) <= 4096 ? json_decode($baselineJson, true, 4) : null;
                if (!is_array($baseline)) throw new RuntimeException('Bitte die Geräteeinstellungen erneut öffnen.');
                $changes = array_filter($changes, static fn ($key) =>
                    array_key_exists($key, $baseline) && $changes[$key] !== $baseline[$key], ARRAY_FILTER_USE_KEY);
            }
            if (!is_array($changes) || array_diff_key($changes, $fields) !== []) {
                throw new RuntimeException('Unbekannte Geräteeinstellung.');
            }
            if (array_intersect_key($changes, $this->DefaultsForDevice())) throw new RuntimeException('Bitte zuerst unter Gemeinsame Einstellungen eine Ausnahme festlegen.');
            $pending = $this->ValidateChanges($changes, $fields);
            $this->ApplyDeviceSettings($pending, $status);
            $this->DUpdateFormField('DeviceSettingsStatus', 'caption', 'Einstellungen am ESP gespeichert.');
            return '';
        } catch (RuntimeException $error) {
            $this->DUpdateFormField('DeviceSettingsStatus', 'caption', $error->getMessage());
            return $error->getMessage();
        }
    }

    private function ValidateChanges(array $changes, array $fields): array
    {
        $pending = [];
        foreach ($changes as $key => $value) {
            if (!isset($fields[$key])) continue;
            $field = $fields[$key];
            $valid = match ($field['type']) {
                'CheckBox' => is_bool($value),
                'NumberSpinner' => is_int($value) && $value >= $field['minimum'] && $value <= $field['maximum'],
                'Select' => in_array($value, array_column($field['options'], 'value'), true),
                default => is_string($value) && strlen($value) <= 96 && !preg_match('/[\x00-\x1f\x7f]/', $value),
            };
            if (!$valid) throw new RuntimeException('Ungültiger Wert für «' . $field['caption'] . '».');
            if ($value !== $field['value']) $pending[$key] = $value;
        }
        return $pending;
    }

    private function ApplyDeviceSettings(array $changes, array $status): void
    {
        $identity = array_intersect_key($changes, array_flip(['device_name', 'room']));
        if ($identity !== []) {
            $this->Api('/api/mcp', $identity, 5);
        }
        foreach (['location', 'timezone', 'voice', 'web_search', 'auto_memory'] as $key) {
            if (array_key_exists($key, $changes)) {
                $this->Api('/api/assistant', ['changes' => [$key => $changes[$key]]], 5);
            }
        }
        foreach (['volume', 'speech_volume', 'sonos_speech_volume'] as $key) {
            if (isset($changes[$key])) {
                $this->Api('/api/volume', [$key => $changes[$key]], 5);
            }
        }
        if (isset($changes['idle_seconds'])) {
            $this->Api('/api/conversation', ['idle_seconds' => $changes['idle_seconds']], 5);
        }
        if (isset($changes['gain']) || isset($changes['automatic_gain'])) {
            $this->Api('/api/preferences', [
                'gain' => $changes['gain'] ?? $status['gain'],
                'automatic_gain' => $changes['automatic_gain'] ?? $status['microphone']['automatic']
            ], 5);
        }
        $wake = array_intersect_key($changes, array_flip(['enabled', 'sensitivity', 'coordinate', 'noise_guard_mode']));
        if ($wake !== []) {
            $current = array_intersect_key($status['wake'], array_flip(['enabled', 'sensitivity', 'phrase']));
            $this->Api('/api/wake', $wake + $current, 5);
        }
        if (isset($changes['verify_local'])) {
            $this->Api('/api/wake', ['verify_local'=>$changes['verify_local']], 5);
        }
        if (isset($changes['wake_tone'])) {
            $this->Api('/api/wake', ['wake_tone' => $changes['wake_tone']], 5);
        }
        if (isset($changes['auto_install'])) {
            $this->Api('/api/update', ['action' => 'auto_install', 'enabled' => $changes['auto_install']], 5);
        }
        if (isset($changes['voice_output'])) {
            $path = isset($status['voice_targets']) ? '/api/voice-targets' : '/api/music/targets';
            $this->Api($path, ['action' => 'voice_output', 'target_id' => $changes['voice_output'], 'enabled' => true], 5);
            if (isset($status['sonos_speech_volume'])) {
                $this->DUpdateFormField('DeviceSetting_sonos_speech_volume', 'visible', $changes['voice_output'] !== 'esp');
                if (isset($status['speech_volume'])) {
                    $this->DUpdateFormField('DeviceSetting_speech_volume', 'visible', $changes['voice_output'] === 'esp');
                }
            }
        }
        foreach ($changes as $key => $value) {
            if (!str_starts_with($key, 'mute_')) continue;
            $this->Api('/api/voice-targets', ['action' => 'conversation_mute', 'target_id' => substr($key, 5), 'enabled' => $value], 5);
        }
    }

    public function TestConnection(): string
    {
        try {
            $state = $this->ReadMusicState();
            if (!$state['enabled']) {
                return 'Verbindung erfolgreich. Die Musiksuche ist auf dem ESP ausgeschaltet.';
            }
            return sprintf('Verbindung erfolgreich. %d Quellen und %d freigegebene Wiedergabeziele.',
                count($state['sources']), count($state['targets']));
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    public function PlayRadio(): void
    {
        $centre = $this->SelectedCentre();
        if (!$centre) throw new RuntimeException('Keine Musikzentrale verbunden.');
        MUSIKZENTRALE_PlayRadio($centre);
    }

    public function ControlPlayback(string $action): void
    {
        if (!in_array($action, self::CONTROLS, true)) {
            throw new RuntimeException('Unbekannter Wiedergabebefehl.');
        }
        $centre = $this->SelectedCentre();
        if (!$centre) throw new RuntimeException('Keine Musikzentrale verbunden.');
        MUSIKZENTRALE_ControlPlayback($centre, $action === 'resume' ? 'start' : $action);
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident !== 'Device' || !is_string($Value) || strlen($Value) > 4096) {
            throw new RuntimeException('Ungültige Anfrage.');
        }
        $request = json_decode($Value, true, 12);
        if (!is_array($request)) {
            throw new RuntimeException('Ungültige Anfrage.');
        }
        $id = $request['request_id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[a-z0-9-]{1,80}\z/', $id)) {
            throw new RuntimeException('Ungültige Anfrage-ID.');
        }

        $reply = ['request_id' => $id];
        try {
            $key = $request['key'] ?? $this->InstanceID;
            if ($this->Retired() || !in_array($key, $this->ActiveKeys(), true)) throw new RuntimeException('Unbekannter ESP.');
            if (($request['action'] ?? '') === 'shared') {
                $user = function_exists('IPS_GetLoggedInUser') ? IPS_GetLoggedInUser() : '';
                if (!$user || $user === '@unknown' || !function_exists('IPS_IsAdministrator') || !IPS_IsAdministrator())
                    throw new RuntimeException('Nur für Administratoren.');
                $error = $this->SaveSharedSettings(json_encode($request['changes'] ?? [], JSON_THROW_ON_ERROR));
                if ($error !== '') throw new RuntimeException($error);
                $reply['result'] = ['rules'=>$this->Rules()];
            } else {
                $reply['result'] = $this->At($key, fn() => $this->DeviceRequest($request));
            }
        } catch (RuntimeException $error) {
            $reply['error'] = $error->getMessage();
        }
        $reply['devices'] = $this->FleetDevicesArray();
        $this->UpdateVisualizationValue(json_encode($reply, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function DeviceRequest(array $request): array
    {
        if (!$this->HasConfirmedPairing()) throw new RuntimeException('Bitte den ESP zuerst koppeln.');
        $status = $this->PairedStatus();
        $user = function_exists('IPS_GetLoggedInUser') ? IPS_GetLoggedInUser() : '';
        $admin = is_string($user) && $user !== '' && $user !== '@unknown' &&
            function_exists('IPS_IsAdministrator') && IPS_IsAdministrator();
        $message = '';
        $action = $request['action'] ?? '';
        if ($action === 'save') {
            $fields = $this->DeviceSettings($status);
            $changes = $request['changes'] ?? null;
            if (!is_array($changes) || $changes === [] || array_diff_key($changes, $fields) !== []) {
                throw new RuntimeException('Unbekannte Geräteeinstellung.');
            }
            if (array_intersect_key($changes, $this->DefaultsForDevice())) throw new RuntimeException('Bitte zuerst unter Gemeinsame Einstellungen eine Ausnahme festlegen.');
            $pending = $this->ValidateChanges($changes, $fields);
            if ($pending !== []) {
                $this->ApplyDeviceSettings($pending, $status);
                $status = $this->PairedStatus();
            }
            $message = 'Einstellungen am ESP gespeichert.';
            $this->DUpdateFormField('DeviceSettingsStatus', 'caption', $message);
        } elseif ($action === 'copy_settings') {
            if (!$admin) throw new RuntimeException('Geräteübergreifende Einstellungen können nur als Symcon-Administrator übernommen werden.');
            $source = $request['source'] ?? null;
            if (!is_int($source)) throw new RuntimeException('Bitte einen anderen gekoppelten ESP wählen.');
            [$status, $message] = $this->TransferSettingsFrom($source, $status);
        } elseif ($action === 'firmware') {
            $message = $this->DeviceTileFirmwareAction($request, $status, $admin);
            try {
                $status = $this->PairedStatus();
            } catch (RuntimeException $error) {
                if (($request['operation'] ?? '') !== 'install') throw $error;
                // The install command was accepted. The next status fetch may happen during reboot.
                $status['update']['busy'] = true;
            }
        } elseif ($action !== 'state') {
            throw new RuntimeException('Unbekannte Geräteaktion.');
        }
        $this->UpdateDeviceSummary($status);
        $wake = $status['wake'] ?? [];
        $history = $wake['cloud_history'] ?? null;
        if (!is_array($history)) {
            try {
                $wake = $this->Api('/api/wake', null, 3) + $wake;
                $history = $wake['cloud_history'] ?? null;
            } catch (RuntimeException) {
                $history = null;
            }
        }
        $available = is_array($history);
        $history = $available ? $history : [];
        foreach ($wake['hits'] ?? [] as $hit) {
            if (in_array($hit['state'] ?? '', ['local_rejected','local_pass','candidate'], true)) $history[]=$hit;
        }
        usort($history, static fn($a,$b)=>($b['epoch']??0)<=>($a['epoch']??0) ?: ($b['at_ms']??0)<=>($a['at_ms']??0));
        return [
            'local_check'=>isset($wake['verify_local']) ? array_intersect_key($wake, array_flip([
                'verify_local','verify_count','verify_blocked','verify_skipped','verify_log_missed','verify_last_ms','noise_guard_mode'
            ])) : null,
            'name' => $this->DeviceTileName($status),
            'summary' => $this->DeviceSummary($status),
            'firmware' => $this->DGetBuffer('LastFirmwareVersion'),
            'active' => (bool) ($status['active'] ?? false),
            'settings' => array_diff_key($this->DeviceSettings($status), $this->DefaultsForDevice()),
            'shared_status' => $this->SharedStatus($status),
            'common_fields' => $admin ? $this->SharedFields() : [],
            'rules' => $admin ? $this->Rules() : [],
            'central_test' => isset($this->ManagedAccess()['test']),
            'admin' => $admin,
            'message' => $message,
            'update' => isset($status['update']) ? $this->DeviceTileFirmware($status) : null,
            'wake_history_available' => $available,
            'wake_history' => array_values(array_map(static fn (array $item): array =>
                array_intersect_key($item, array_flip(['id', 'epoch', 'state', 'text', 'local_ms', 'test'])),
                array_filter(array_slice(is_array($history) ? $history : [], 0, 16), 'is_array'))),
        ];
    }

    private static function TileInput(array $request, string $key, int $length, ?string $default = null): string
    {
        $value = $request[$key] ?? $default;
        if (!is_string($value) || strlen($value) > $length || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new RuntimeException('Bitte die Eingabe prüfen.');
        }
        return $value;
    }

    private static function TileToggle(array $request): bool
    {
        $value = $request['enabled'] ?? null;
        if (!is_bool($value)) throw new RuntimeException('Ungültiger Schalterwert.');
        return $value;
    }

    private function DeviceTileFirmwareAction(array $request, array $status, bool $admin): string
    {
        $test = $request['test'] ?? false;
        if (!is_bool($test) || !isset($status['update']) || ($test && !isset($status['update']['test']))) {
            throw new RuntimeException('Dieser Update-Kanal ist nicht verfügbar.');
        }
        if (($status['active'] ?? false) || ($status['update']['busy'] ?? false)) {
            throw new RuntimeException('Bitte zuerst das Gespräch oder das Update abwarten.');
        }
        switch ($request['operation'] ?? '') {
            case 'check':
                $this->StartFirmwareCheck($test);
                return 'Der ESP sucht nach einem Update …';
            case 'install':
                $this->StartFirmwareInstall($test, $status, [
                    self::TileInput($request, 'version', 32),
                    self::TileInput($request, 'sha256', 64),
                ]);
                return 'Der ESP lädt die Firmware und startet danach neu.';
            case 'auto':
                $enabled = self::TileToggle($request);
                $this->Api('/api/update', ['action' => 'auto_install', 'enabled' => $enabled], 5);
                $this->DUpdateFormField('AutoFirmware', 'value', $enabled);
                return 'Einstellung gespeichert.';
            case 'address':
                if (isset($this->ManagedAccess()['test'])) throw new RuntimeException('Der Testlink wird zentral verwaltet.');
                if (!$admin || !$test) throw new RuntimeException('Den Testlink kann ein Symcon-Administrator ändern.');
                $url = $this->ConfigureTestFirmware(self::TileInput($request, 'url', 1024));
                $this->DUpdateFormField('TestFirmwareAddress', 'value', $url);
                return $url === '' ? 'Testlink entfernt.' : 'Testlink gespeichert.';
        }
        throw new RuntimeException('Unbekannte Firmware-Aktion.');
    }

    private function DeviceTileFirmware(array $status): array
    {
        $update = $status['update'];
        $result = [
            'installed' => (string) ($update['installed_version'] ?? ''),
            'boot_confirmed' => (bool) ($update['boot_confirmed'] ?? true),
            'busy' => (bool) ($update['busy'] ?? false),
            'auto_install' => (bool) ($update['auto_install'] ?? false),
        ];
        foreach ([false, true] as $test) {
            if ($test && !isset($update['test'])) continue;
            $channel = $test ? $update['test'] : $update;
            $fields = self::FirmwareFields($status, $test);
            $result[$test ? 'test' : 'regular'] = [
                'message' => $fields[0]['caption'],
                'can_check' => $fields[1]['enabled'],
                'can_install' => $fields[2]['enabled'] && preg_match('/\A[0-9a-f]{64}\z/i', $channel['sha256'] ?? ''),
                'available' => (string) ($channel['available'] ?? ''),
                'sha256' => (string) ($channel['sha256'] ?? ''),
                'configured' => !$test || !empty($channel['url']),
            ];
        }
        return $result;
    }

    private function Ip(): string
    {
        $address = preg_replace('~\Ahttp://~i', '', trim($this->DReadPropertyString('Address')));
        $ip = preg_replace('~(?::80)?/?\z~', '', $address);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('Bitte die lokale IPv4-Adresse des ESP speichern, zum Beispiel http://192.168.1.50.');
        }
        return $ip;
    }

    protected function Api(string $path, ?array $payload = null, int $timeout = 22): array
    {
        $ip = $this->Ip();
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Die PHP-cURL-Erweiterung von Symcon ist nicht verfügbar.');
        }
        $password = $this->DReadPropertyString('WebPassword');
        $client = curl_init('http://' . $ip . $path);
        if ($client === false) {
            throw new RuntimeException('Verbindung zum ESP konnte nicht vorbereitet werden.');
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'X-Home-Voice: 1']
        ];
        $token = $this->DReadAttributeString('LinkToken');
        if ($token !== '' && ($path === '/api/status' || ($payload !== null && $path !== '/api/symcon-link' &&
            $this->DReadAttributeInteger('LinkSeen') > 0))) {
            $options[CURLOPT_HTTPHEADER][] = 'X-ESP-Link: ' . $token;
        }
        if ($password !== '') {
            $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            $options[CURLOPT_USERPWD] = 'admin:' . $password;
        }
        if ($payload !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        if (!curl_setopt_array($client, $options)) {
            throw new RuntimeException('Verbindung zum ESP konnte nicht konfiguriert werden.');
        }
        $body = curl_exec($client);
        $code = (int) curl_getinfo($client, CURLINFO_RESPONSE_CODE);
        if ($code === 401 || $code === 403) {
            throw new RuntimeException('Der ESP hat den Zugriff verweigert. Bitte Adresse und Web-Passwort prüfen.');
        }
        if (!is_string($body) || $code === 0) {
            throw new RuntimeException('Der ESP-Lautsprecher hat nicht rechtzeitig geantwortet.');
        }
        $response = json_decode($body, true);
        if (!is_array($response)) {
            throw new RuntimeException('Die Adresse liefert keine ESP-API-Antwort.', $code);
        }
        if ($code !== 200 || isset($response['error']) || ($response['ok'] ?? true) === false) {
            $detail = $response['error'] ?? $response['message'] ?? null;
            throw new RuntimeException(is_string($detail) && $detail !== '' ? $detail : 'Die Anfrage an den ESP ist fehlgeschlagen.', $code);
        }
        return $response;
    }

    private function DReadAttributeBoolean(string $field): bool
    {
        return $this->slot ? $this->Members()[$this->slot][$field] : $this->ReadAttributeBoolean($field);
    }

    private function DReadAttributeInteger(string $field): int
    {
        return $this->slot ? $this->Members()[$this->slot][$field] : $this->ReadAttributeInteger($field);
    }

    private function DReadAttributeString(string $field): string
    {
        return $this->slot ? $this->Members()[$this->slot][$field] : $this->ReadAttributeString($field);
    }

    private function DReadPropertyBoolean(string $field): bool
    {
        return $this->slot ? $this->Members()[$this->slot][$field] : $this->ReadPropertyBoolean($field);
    }

    private function DReadPropertyInteger(string $field): int
    {
        return $this->slot ? $this->Members()[$this->slot][$field] : $this->ReadPropertyInteger($field);
    }

    private function DReadPropertyString(string $field): string
    {
        return $this->slot ? $this->Members()[$this->slot][$field] : $this->ReadPropertyString($field);
    }

    private function DWriteAttributeBoolean(string $field, bool $value): void
    {
        if ($this->slot) $this->StoreMember($this->slot, [$field => $value]);
        else $this->WriteAttributeBoolean($field, $value);
    }

    private function DWriteAttributeInteger(string $field, int $value): void
    {
        if ($this->slot) $this->StoreMember($this->slot, [$field => $value]);
        else $this->WriteAttributeInteger($field, $value);
    }

    private function DWriteAttributeString(string $field, string $value): void
    {
        if ($this->slot) $this->StoreMember($this->slot, [$field => $value]);
        else $this->WriteAttributeString($field, $value);
    }

    // The first device keeps its legacy properties. Other devices keep their original
    // webhook numbers even after their former Symcon objects have been removed.
    private int $slot = 0;

    private function Key(): int
    {
        return $this->slot ?: $this->InstanceID;
    }

    private function Members(): array
    {
        return json_decode($this->ReadAttributeString('Devices') ?: '{}', true, 10, JSON_THROW_ON_ERROR);
    }

    private function Keys(): array
    {
        return [$this->InstanceID, ...array_keys($this->Members())];
    }

    private function At(int $id, callable $operation): mixed
    {
        if (!in_array($id, $this->Keys(), true)) throw new RuntimeException('Unbekannter ESP.');
        $previous = $this->slot;
        $this->slot = $id === $this->InstanceID ? 0 : $id;
        try {
            return $operation();
        } finally {
            $this->slot = $previous;
        }
    }

    private function StoreMember(int $key, array $values): void
    {
        $lock = 'ESPVoiceDevices' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 2000)) throw new RuntimeException('Geräteliste ist belegt.');
        try {
            $devices = $this->Members();
            $devices[$key] = $values + ($devices[$key] ?? []);
            $this->WriteAttributeString('Devices', json_encode($devices, JSON_THROW_ON_ERROR));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function DGetBuffer(string $name): string
    {
        return $this->GetBuffer($this->slot ? $this->slot . '_' . $name : $name);
    }

    private function DSetBuffer(string $name, string $value): void
    {
        $this->SetBuffer($this->slot ? $this->slot . '_' . $name : $name, $value);
    }

    private function DUpdateFormField(string $name, string $field, mixed $value): void
    {
        if (($name === 'DiagnosticsAddress' && isset($this->ManagedAccess()['diag'])) ||
            ($name === 'TestFirmwareAddress' && isset($this->ManagedAccess()['test']))) return;
        if ($field === 'value' && $this->GetBuffer('FormDraft') !== '') return;
        $this->UpdateFormField('ESP' . $this->Key() . '_' . $name, $field, $value);
    }

    private function DSetTimerInterval(string $name, int $ms): void
    {
        if (!$ms && $name !== 'MusicTile') {
            $buffer = $name === 'FirmwareStatus' ? 'FirmwareWatch' : 'PairingDeadline';
            foreach ($this->Keys() as $id) {
                if ($this->At($id, fn() => $this->DGetBuffer($buffer)) !== '') return;
            }
        }
        $this->SetTimerInterval($name, $ms);
    }

    private function Original(): array
    {
        $record = ['name' => IPS_GetName($this->InstanceID)];
        foreach (['Address', 'WebPassword', 'DeviceID', 'SymconAddress', 'SetupSourceDevice'] as $key)
            $record[$key] = $this->ReadPropertyString($key);
        foreach (['ApproveFirstSetup','DiscoveryRequiresPairing'] as $key)
            $record[$key] = $this->ReadPropertyBoolean($key);
        $record['MusicCentreID'] = $this->ReadPropertyInteger('MusicCentreID');
        foreach (['LinkToken','LinkDevice','SetupDiscoverySource'] as $key)
            $record[$key] = $this->ReadAttributeString($key);
        $record['LinkSeen'] = $this->ReadAttributeInteger('LinkSeen');
        $record['SetupDiscoverySeen'] = $this->ReadAttributeBoolean('SetupDiscoverySeen');
        return $record;
    }

    public function FleetRole(): int
    {
        return $this->ReadAttributeInteger('FleetOwner');
    }

    public function FleetProof(): string
    {
        if (!$this->HasConfirmedPairing() || $this->GetBuffer('FirmwareWatch') !== '' ||
            $this->GetBuffer('PairingDeadline') !== '' || $this->Members()) return '';
        return hash('sha256', json_encode($this->Original(), JSON_THROW_ON_ERROR));
    }

    // Only stage a candidate. The timer independently checks the original instance,
    // the authenticated device and the route before committing ownership.
    public function OfferDevice(int $id, string $json): bool
    {
        if ($this->FleetRole() !== $this->InstanceID || $id === $this->InstanceID ||
            !in_array($id, IPS_GetInstanceListByModuleID(self::MODULE), true) || strlen($json) > 8000) return false;
        $record = $this->Members()[$id] ?? [];
        if (!$record || (!empty($record['pending']) && !hash_equals($record['proof'], hash('sha256', $json)))) $this->SetBuffer('Incoming' . $id, $json);
        return empty($record['pending']) && isset($record['proof']) && hash_equals($record['proof'], hash('sha256', $json))
            && $this->RouteReady($id);
    }

    private function RouteReady(int $key): bool
    {
        $control = IPS_GetInstanceListByModuleID(self::WEBHOOK_CONTROL)[0] ?? 0;
        if (!$control) return false;
        foreach (json_decode(IPS_GetProperty($control, 'Hooks'), true) ?: [] as $hook) {
            if (($hook['Hook'] ?? '') === '/hook/esp-voice-' . $key)
                return (int) $hook['TargetID'] === $this->InstanceID;
        }
        return false;
    }

    private function VerifiedDevice(): array
    {
        $status = $this->PairedStatus();
        if (empty($status['symcon_link']['authenticated']) || !empty($status['update']['busy']) ||
            !empty($status['active'])) throw new RuntimeException('Übernahme wartet auf einen freien, authentifizierten ESP.');
        return $status;
    }

    private function Dependent(int $id): bool
    {
        if (IPS_GetChildrenIDs($id)) return true;
        foreach (IPS_GetLinkList() as $link) if (IPS_GetLink($link)['TargetID'] === $id) return true;
        foreach (IPS_GetInstanceList() as $other) {
            if ($other !== $id && in_array($id, IPS_GetReferenceList($other), true)) return true;
        }
        return false;
    }

    private function ImportPeer(int $id): void
    {
        $member = $this->Members()[$id] ?? null;
        if (!$member || (!empty($member['pending']) && $this->GetBuffer('Incoming' . $id) !== '')) {
            $raw = $this->GetBuffer('Incoming' . $id);
            if ($raw === '') return;
            $proof = hash('sha256', $raw);
            if (!hash_equals($proof, ESPVOICE_FleetProof($id))) return;
            $record = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (!$this->HasConfirmedPairing() || !$this->RouteReady($this->InstanceID)) return;
            if (!$this->Members()) $this->VerifiedDevice();
            if (!$record['LinkToken'] || !$record['LinkDevice'] ||
                in_array($record['LinkDevice'], array_column($this->FleetDevicesArray(), 'device'), true)) return;
            $this->StoreMember($id, $record + ['proof' => $proof, 'pending' => true]);
            $this->SetBuffer('Incoming' . $id, '');
            $member = $this->Members()[$id];
        }
        if (!isset($member['proof']) || !hash_equals($member['proof'], ESPVOICE_FleetProof($id))) return;
        if ($member['pending']) {
            if ((int) $this->GetBuffer('NextImport' . $id) > time()) return;
            $this->SetBuffer('NextImport' . $id, (string) (time() + 15));
            $this->At($id, function () {
                $status = $this->VerifiedDevice();
                $this->UpdateLinkHook(true, true);
                if (!$this->RouteReady($this->Key())) throw new RuntimeException('Webhook noch nicht bestätigt.');
                $this->UpdateDeviceSummary($status);
                $this->StoreMember($this->Key(), ['pending' => false]);
            });
            $this->ReloadForm();
            return;
        }
        if (ESPVOICE_FleetRole($id) !== $this->InstanceID || !$this->RouteReady($id)) return;
        if ((int) $this->GetBuffer('CheckReferences' . $id) > time()) return;
        if ($this->Dependent($id)) {
            $this->SetBuffer('CheckReferences' . $id, (string) (time() + 60));
            return;
        }
        // Never remove the source if the persisted copy has changed in the meantime.
        $copy = array_diff_key($member, ['pending'=>true, 'proof'=>true]);
        if (!hash_equals($member['proof'], hash('sha256', json_encode($copy, JSON_THROW_ON_ERROR)))) return;
        $this->At($id, fn() => $this->VerifiedDevice());
        if (hash_equals($member['proof'], ESPVOICE_FleetProof($id)) && IPS_DeleteInstance($id)) {
            $this->StoreMember($id, ['proof' => null]);
            $this->SendDebug('Übernahme', 'ESP aus Instanz #' . $id . ' übernommen.', 0);
        }
    }

    private function CoordinateFleet(): void
    {
        $ids = IPS_GetInstanceListByModuleID(self::MODULE);
        $me = $this->InstanceID;
        if (!$this->FleetRole()) {
            $eligible = [];
            $owner = 0;
            foreach ($ids as $id) {
                $role = $id === $me ? 0 : ESPVOICE_FleetRole($id);
                if ($role === $id) { $owner = $id; break; }
                if (!$role && ($id === $me ? $this->HasConfirmedPairing() : ESPVOICE_HasConfirmedPairing($id)))
                    $eligible[] = $id;
            }
            if (!$eligible && !$owner) return;
            $owner = $owner ?: min($eligible);
            if ($owner !== $me) {
                if ($this->FleetProof() !== '' && ESPVOICE_OfferDevice($owner, $me, json_encode($this->Original(), JSON_THROW_ON_ERROR))) {
                    $this->WriteAttributeInteger('FleetOwner', $owner);
                    $this->SetVisualizationType(0);
                    $this->SetTimerInterval('MusicTile', 0);
                }
                return;
            }
            $this->WriteAttributeInteger('FleetOwner', $me);
        }
        if ($this->FleetRole() !== $me) return;
        foreach ($ids as $id) {
            if ($id === $me) continue;
            try {
                $this->ImportPeer($id);
            } catch (Throwable $error) {
                $this->SendDebug('Übernahme #' . $id, $error->getMessage(), 0);
            }
        }
    }

    private function Retired(): bool
    {
        return $this->FleetRole() && $this->FleetRole() !== $this->InstanceID;
    }

    private function ActiveKeys(): array
    {
        return [$this->InstanceID, ...array_keys(array_filter($this->Members(), fn($d) => empty($d['pending'])))];
    }

    // A running timer may outlive its module interface during a library reload.
    // Abort this tick at the first failed read, before empty defaults can be saved.
    private function TimerTick(callable $work): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY || !IPS_InstanceExists($this->InstanceID)) return;
        $previous = null;
        $unavailable = null;
        $previous = set_error_handler(static function ($level, $message, $file, $line) use (&$previous, &$unavailable) {
            if (($level === E_WARNING || $level === E_USER_WARNING) && trim($message) === 'InstanceInterface is not available') {
                $unavailable = new ErrorException($message, 0, $level, $file, $line);
                throw $unavailable;
            }
            return $previous ? $previous($level, $message, $file, $line) : false;
        });
        try {
            if (!$this->Retired()) $work();
        } catch (ErrorException $error) {
            if ($error !== $unavailable) throw $error;
        } finally {
            restore_error_handler();
        }
    }

    public function RefreshMusicTile(): void
    {
        $this->TimerTick(fn() => $this->RefreshFleet());
    }

    private function RefreshFleet(): void
    {
        $draft = $this->GetBuffer('FormDraft');
        if ($draft !== '' && (json_decode($draft, true)['expires'] ?? 0) < time()) $this->SetBuffer('FormDraft', '');
        if ($this->GetBuffer('SyncSoon') === '1') {
            $this->SetBuffer('SyncSoon', '');
            $this->SetTimerInterval('MusicTile', 5000);
        }
        if (IPS_SemaphoreEnter('ESPVoiceFleetMigration', 150)) {
            try {
                $this->CoordinateFleet();
            } catch (Throwable $e) {
                $this->SendDebug('Übernahme', $e->getMessage(), 0);
            } finally {
                IPS_SemaphoreLeave('ESPVoiceFleetMigration');
            }
        }
        if ($this->Retired()) return;
        foreach ($this->ActiveKeys() as $key) {
            try {
                $this->At($key, fn() => $this->RefreshOne());
            } catch (RuntimeException $error) {
                $this->SendDebug('Gerätestatus #' . $key, $error->getMessage(), 0);
            }
        }
        $this->InitialiseCommonValues();
    }

    // Only promote unanimous settings once. Never infer credentials or upload consent.
    private function InitialiseCommonValues(): void
    {
        if ($this->ReadAttributeBoolean('CommonInitialised') || $this->FleetRole() !== $this->InstanceID ||
            array_diff(IPS_GetInstanceListByModuleID(self::MODULE), $this->ActiveKeys()) ||
            count($this->ActiveKeys()) !== count($this->Keys()) || $this->GetBuffer('FormDraft') !== '') return;
        $lock = 'ESPShared' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 0)) return;
        try {
            $common = null;
            foreach ($this->ActiveKeys() as $key) {
                $values = $this->At($key, function () {
                    if (!$this->HasConfirmedPairing()) return [];
                    $fields = json_decode($this->DGetBuffer('CommonFields'), true) ?: [];
                    if (!$fields) return [];
                    $values = ['centre'=>$this->DReadPropertyInteger('MusicCentreID')];
                    foreach (self::DEFAULT_SHARED as $name) {
                        if (isset($fields[$name]['value']) && $fields[$name]['value'] !== '') $values[$name] = $fields[$name]['value'];
                    }
                    return $values;
                });
                if (!$values) return;
                $common ??= $values;
                foreach ($common as $name=>$value) if (($values[$name] ?? null) !== $value) unset($common[$name]);
            }
            $rules = $this->Rules();
            foreach ($common as $name=>$value) $rules[$name] ??= ['value'=>$value,'except'=>[]];
            $this->WriteAttributeString('SharedSettings', json_encode($rules, JSON_THROW_ON_ERROR));
            $this->WriteAttributeBoolean('CommonInitialised', true);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    public function PollFirmwareStatus(): void
    {
        $this->TimerTick(function () {
            foreach ($this->ActiveKeys() as $id) $this->At($id, fn() => $this->PollOneFirmware());
        });
    }

    public function PollPairingStatus(): void
    {
        $this->TimerTick(function () {
            foreach ($this->ActiveKeys() as $id) $this->At($id, fn() => $this->PollOnePairing());
        });
    }

    public function UsesMusicCentre(int $centre): bool
    {
        if (!$this->Retired() && $centre > 0) foreach ($this->ActiveKeys() as $id)
            if ($this->At($id, fn() => $this->SelectedCentre()) === $centre) return true;
        return false;
    }

    public function ReceiveCentreTargets(int $centre, string $revision, string $json): void
    {
        if ($this->Retired()) return;
        foreach ($this->ActiveKeys() as $id) $this->At($id, fn() => $this->SyncOne($centre, $revision, $json));
    }

    private function FleetDevicesArray(): array
    {
        $rows = [];
        foreach ($this->ActiveKeys() as $id) {
            $rows[] = $this->At($id, fn() => [
                'key' => $id, 'paired' => $this->HasConfirmedPairing(), 'device' => $this->SetupDeviceIdentifier() ?: $this->DReadPropertyString('DeviceID'),
                'ip' => $this->DReadPropertyString('Address'), 'name' => $this->DeviceTileName(),
                'summary' => $this->DGetBuffer('DeviceSummaryCaption'),
                'activity' => $this->DGetBuffer('Activity'), 'output' => $this->DGetBuffer('Output')
            ]);
        }
        return $rows;
    }

    public function FleetDevices(): string
    {
        return json_encode($this->Retired() ? [] : $this->FleetDevicesArray(), JSON_THROW_ON_ERROR);
    }

    public function DeviceFormAction(int $key, string $method, string $args): string
    {
        if (!in_array($method, ['PairDevice','ConfirmPreparedSetup','CopyDeviceSettings','ShowDeviceSpeechVolume',
            'RefreshDeviceSettingsDialog','SaveDeviceSettings','SaveAndCheckAccess','FindSpeechPlayers','ApplySpeechPlayers',
            'CheckFirmware','InstallFirmware','SaveTestFirmwareAddress','SetAutoFirmware','ChangeDiagnostics'], true) ||
            !in_array($key, $this->ActiveKeys(), true)) throw new RuntimeException('Unbekannte Geräteaktion.');
        $values = json_decode($args, true, 10, JSON_THROW_ON_ERROR);
        return (string) $this->At($key, fn() => $this->$method(...$values));
    }

    public function ConfigureMember(int $key, string $address, string $password, int $centre): string
    {
        if ($key === $this->InstanceID || !in_array($key, $this->ActiveKeys(), true)) return 'Ungültige Auswahl.';
        if (!preg_match('~\A(?:http://)?([0-9.]+)(?::80)?/?\z~i', trim($address), $m) ||
            !filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return 'Bitte die lokale IPv4-Adresse prüfen.';
        return $this->At($key, function () use ($key, $m, $password, $centre) {
            $changes = ['Address' => 'http://' . $m[1], 'MusicCentreID' => $centre];
            if ($password !== '') $changes['WebPassword'] = $password;
            $previous = array_intersect_key($this->Members()[$key], $changes);
            if (!$this->HasConfirmedPairing()) {
                $this->StoreMember($key, $changes);
                return $this->PairDevice();
            }
            $this->StoreMember($key, $changes);
            try {
                $this->PairedStatus();
            } catch (RuntimeException $error) {
                $this->StoreMember($key, $previous);
                return $error->getMessage();
            }
            if (!$this->applyingForm) $this->ReloadForm();
            return 'Verbindung geprüft und gespeichert.';
        });
    }

    public function GetConfigurationForm(): string
    {
        if ($this->Retired()) return json_encode(['actions' => [['type' => 'Label',
            'caption' => 'Übernommen in Instanz #' . $this->FleetRole() . '.']]], JSON_THROW_ON_ERROR);
        $form = ['elements'=>[], 'actions'=>[]];
        $items = [];
        if ($this->FleetRole() === $this->InstanceID) {
            $results = json_decode($this->GetBuffer('SearchResults'), true) ?: [];
            $items[] = ['type'=>'Button','caption'=>'ESP suchen',
                'onClick'=>'echo ESPVOICE_FindDevices($id);'];
            $add = [];
            if ($results) $add[] = ['type'=>'Label','caption'=>'Neue ESPs anhaken und mit Symcon übernehmen. Sie erhalten auch die gemeinsamen Zugänge.'];
            foreach ($results as $mac => $result) {
                if (!preg_match('/^[a-f0-9]{12}$/D', (string)$mac)) continue;
                $prefix = 'Join_' . $mac;
                $add[] = ['type'=>'RowLayout','items'=>[
                    ['type'=>'CheckBox','name'=>$prefix . '_add','caption'=>$result['name'] . ' · ' . $result['ip'],'value'=>false],
                    ['type'=>'PasswordTextBox','name'=>$prefix . '_password','caption'=>'Web-Passwort (falls gesetzt)']
                ]];
            }
            if ($add) $items[] = ['type'=>'ExpansionPanel','caption'=>'ESP hinzufügen','expanded'=>true,'items'=>$add];
        }
        $single = count($this->ActiveKeys()) === 1;
        $panels = $snapshots = [];
        foreach ($this->ActiveKeys() as $key) {
            $deviceForm = json_decode($this->At($key, fn() => $this->OneForm()), true, 24, JSON_THROW_ON_ERROR);
            $snapshots[$key] = $deviceForm['accessSnapshot'] ?? [];
            $support = array_pop($deviceForm['actions']);
            $download = array_pop($deviceForm['actions']);
            $controls = [];
            $sections = $deviceForm['sections'] ?? [];
            if ($key !== $this->InstanceID) {
                $device = $this->Members()[$key];
                $controls[] = ['type' => 'ExpansionPanel', 'caption' => 'Verbindung',
                    'expanded'=>$this->At($key, fn() => !$this->HasConfirmedPairing()), 'items' => [
                    ['type'=>'ValidationTextBox','name'=>'MemberIP','caption'=>'Lokale Adresse des ESP-Lautsprechers','value'=>$device['Address']],
                    ['type'=>'PasswordTextBox','name'=>'MemberPassword','caption'=>'Neues Web-Passwort (leer behält das bisherige)'],
                ]];
                $sections['Musikzentrale'] = [
                    ['type'=>'Select','name'=>'MemberCentre','caption'=>'Musikzentrale (optional)','value'=>$this->At($key, fn() => $this->SharedCentre()) ?? $device['MusicCentreID'],
                        'options'=>$this->At($key, fn() => $this->CentreOptions())]
                ];
            }
            $controls = array_merge($deviceForm['actions'], $controls);
            $controls['sections'] = $sections;
            $managed = $this->At($key, fn() => $this->ManagedAccess());
            if ($managed) {
                foreach ($controls['sections'] as &$section) $this->PrefillManagedInputs($section, $managed);
                unset($section);
                if (!$single) array_unshift($controls, ['type'=>'Label','caption'=>'Zentral verwaltet · ' .
                    implode(', ', array_intersect_key(self::SERVICES, $managed))]);
            }
            $prefix = 'ESP' . $key . '_';
            array_walk_recursive($controls, static function (&$v, $k) use ($key, $prefix) {
                if ($k === 'name') { $v = $prefix . $v; return; }
                if (!in_array($k, ['onChange','onClick'], true) || !is_string($v)) return;
                $v = preg_replace_callback('/\$([A-Z]\w*)/', static fn($m) => '$' . $prefix . $m[1], $v);
                if (preg_match('/^(echo )?ESPVOICE_(\w+)\(\$id(?:,\s*(.*))?\);$/s', $v, $m) && $m[2] !== 'ConfigureMember') {
                    $v = $m[1] . 'ESPVOICE_DeviceFormAction($id, ' . $key . ', "' . $m[2] . '", json_encode([' . ($m[3] ?? '') . ']));';
                }
            });
            $sections = $controls['sections'];
            unset($controls['sections']);
            // Keep the original instance property names for the first ESP.
            if ($key === $this->InstanceID) {
                $connection = $deviceForm['elements'];
                if ($this->HasConfirmedPairing()) {
                    $connection = array_values(array_filter($connection, static fn($field) => $field['type'] !== 'Label'));
                }
                foreach ($connection as $index=>$field) {
                    if (($field['name'] ?? '') !== 'MusicCentreID') continue;
                    $sections['Musikzentrale'] = [$field];
                    unset($connection[$index]);
                }
                $connection = array_values($connection);
                $controls[] = ['type'=>'ExpansionPanel','caption'=>'Verbindung',
                    'expanded'=>!$this->HasConfirmedPairing(),'items'=>$connection];
            }
            if ($single) {
                $sections['OpenAI'] = [...($sections['OpenAI'] ?? []), ...$this->ModelControls($this->FleetDevicesArray())];
            }
            $header = $extras = [];
            foreach ($controls as $control) {
                if ($control['type'] === 'ExpansionPanel') $extras[] = $control;
                else $header[] = $control;
            }
            $controls = [...$header, ...self::ConfigurationPanels($sections), ...$extras];
            $panels[$key] = ['type'=>'ExpansionPanel','name'=>'ESP' . $key . '_Overview',
                'expanded'=>$this->At($key, fn() => !$this->HasConfirmedPairing()),
                'caption'=>$this->At($key, fn() => $this->DGetBuffer('Overview') ?:
                    $this->DeviceTileName() . ' · ' . ($this->HasConfirmedPairing() ? 'Status wird geprüft' : 'Kopplung ausstehend')) . (count($this->ActiveKeys()) > 1 ? self::DEVICE_PANEL_SUFFIX : ''),
                'items'=>$controls];
        }
        $shared = $single ? [] : $this->SharedForm($panels, $snapshots);
        $configuration = [...$items, ...$shared, ...array_values($panels)];
        $this->BindForm($configuration);
        array_unshift($form['elements'], ['type'=>'ValidationTextBox','name'=>'FormRevision','visible'=>false]);
        if ($this->GetBuffer('FormFeedback') !== '') $form['elements'][] = ['type'=>'Label','caption'=>$this->GetBuffer('FormFeedback')];
        array_push($form['elements'], ...$configuration);
        $form['actions'] = [$download, $support];
        return json_encode($form, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    protected function ProcessHookData()
    {
        foreach (['REQUEST_URI','HOOK','SCRIPT_NAME'] as $field) {
            $path = parse_url((string) ($_SERVER[$field] ?? ''), PHP_URL_PATH);
            if (preg_match('~^/hook/esp-voice-([0-9]+)$~D', (string) $path, $matches)) {
                $id = (int) $matches[1];
                if (in_array($id, $this->Keys(), true)) {
                    $this->At($id, fn() => $this->ProcessDeviceHook());
                    return;
                }
                break;
            }
        }
        http_response_code(403);
    }


    public function FindDevices(): string
    {
        try {
            $found = (new ESPVoiceSearch())->Discover();
            foreach (IPS_GetInstanceListByModuleID(self::MODULE) as $id) {
                $rows = $id === $this->InstanceID ? $this->FleetDevicesArray() : json_decode(ESPVOICE_FleetDevices($id), true);
                foreach ($rows as $row) unset($found[$row['device']]);
            }
            $this->SetBuffer('SearchResults', json_encode($found, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            $this->ReloadForm();
            return $found ? 'Neue ESPs gefunden · ' . count($found) : 'Keine neuen ESPs gefunden.';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    public function AddDevice(string $mac, string $password): string
    {
        if ($this->FleetRole() !== $this->InstanceID || !IPS_SemaphoreEnter('ESPVoiceFleetMigration', 1000))
            return 'Bitte kurz warten und erneut versuchen.';
        try {
            $found = json_decode($this->GetBuffer('SearchResults'), true);
            if (!isset($found[$mac]) || in_array($mac, array_column($this->FleetDevicesArray(), 'device'), true))
                return 'Bitte erneut suchen.';
            $item = $found[$mac];
            do { $id = random_int(100000, 99999999); } while (isset($this->Members()[$id]));
            $this->StoreMember($id, [
                'name'=>$item['name'], 'Address'=>'http://' . $item['ip'], 'DeviceID'=>$mac, 'WebPassword'=>$password,
                'SymconAddress'=>'', 'MusicCentreID'=>-1, 'ApproveFirstSetup'=>true,
                'SetupSourceDevice'=>$item['setupSource'] ?? '', 'DiscoveryRequiresPairing'=>true,
                'LinkSeen'=>0, 'LinkDevice'=>'', 'LinkToken'=>'', 'SetupDiscoverySeen'=>false, 'SetupDiscoverySource'=>''
            ]);
            unset($found[$mac]);
            $this->SetBuffer('SearchResults', json_encode($found, JSON_THROW_ON_ERROR));
        } finally {
            IPS_SemaphoreLeave('ESPVoiceFleetMigration');
        }
        $result = $this->At($id, fn() => $this->PairDevice());
        if (!$this->applyingForm) $this->ReloadForm();
        return $result;
    }

    private const DEFAULT_SHARED = ['voice','location','timezone','web_search','auto_memory','idle_seconds','coordinate','noise_guard_mode'];

    private const COMMON = ['location','timezone','voice','web_search','auto_memory','idle_seconds',
        'volume','gain','automatic_gain','enabled','coordinate','sensitivity','wake_tone',
        'verify_local','noise_guard_mode','speech_volume','sonos_speech_volume'];

    private function Rules(): array
    {
        return json_decode($this->ReadAttributeString('SharedSettings') ?: '{}', true, 8, JSON_THROW_ON_ERROR);
    }

    private function DefaultsForDevice(): array
    {
        $values = [];
        foreach ($this->Rules() as $field => $rule) {
            if ($field === 'sensitivity' && isset($rule['scale']) && $this->DGetBuffer('WakeScale') !== '2') continue;
            if ($field !== 'centre' && !in_array($this->Key(), $rule['except'], true)) $values[$field] = $rule['value'];
        }
        return $values;
    }

    private function SharedFields(): array
    {
        $fields = [];
        foreach ($this->ActiveKeys() as $id) {
            $device = $this->At($id, fn() => json_decode($this->DGetBuffer('CommonFields'), true) ?: []);
            $fields += $device;
            if (($device['sensitivity']['maximum'] ?? 0) === 418) $fields['sensitivity'] = $device['sensitivity'];
        }
        return $fields;
    }

    private function RememberFields(array $status): void
    {
        $fields = array_intersect_key($this->DeviceSettings($status), array_flip(self::COMMON));
        if ($fields) $this->DSetBuffer('CommonFields', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    public function SaveSharedSettings(string $json): string
    {
        if (isset(json_decode($json,true)['centre'])) return 'Musikzentrale in der Instanz einstellen.';
        return $this->SaveSharedForm($json, '[]');
    }

    public function SaveSharedForm(string $json, string $credentials): string
    {
        $data = json_decode($json, true, 8);
        $services = json_decode($credentials, true, 8);
        if (!is_array($data) || !is_array($services) || (!$data && !$services) || $this->Retired()) return 'Bitte die Einstellungen prüfen.';
        $lock = 'ESPShared' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 3000)) return 'Abgleich läuft. Bitte erneut versuchen.';
        try {
            $rules = $this->Rules();
            $fields = $this->SharedFields();
            if (isset($data['centre'])) $fields['centre'] = $this->CentreField();
            foreach ($data as $name => $entry) {
                if (!isset($fields[$name]) || !in_array($name, [...self::COMMON, 'centre'], true) ||
                    !is_array($entry) || !is_bool($entry['enabled'] ?? null)) return 'Ungültige gemeinsame Einstellung.';
                if (!$entry['enabled']) {
                    unset($rules[$name]);
                    continue;
                }
                $except = $entry['except'] ?? [];
                if (!is_array($except)) return 'Ungültige Ausnahmen.';
                foreach ($except as $id) if (!in_array($id, $this->ActiveKeys(), true)) return 'Unbekannter ESP.';
                $this->ValidateChanges([$name => $entry['value'] ?? null], $fields);
                $next = ['value'=>$entry['value'], 'except'=>array_values(array_unique($except))];
                if ($name === 'sensitivity') {
                    if ($fields[$name]['maximum'] === 418 || isset($rules[$name]['scale'])) $next['scale'] = 2;
                    if (($rules[$name]['value'] ?? null) === $entry['value'] && isset($rules[$name]['pending'])) {
                        $next['pending'] = array_values(array_diff($rules[$name]['pending'], $except));
                        if ($next['pending'] && isset($rules[$name]['legacyPercent'])) $next['legacyPercent'] = $rules[$name]['legacyPercent'];
                    }
                }
                $rules[$name] = $next;
            }
            $access = $this->AccessRules();
            foreach ($services as $service=>$entry) {
                if (!is_array($entry) || !isset(self::SERVICES[$service])) return 'Unbekannter Zugang.';
                $error = $this->StageAccess($access, $service, $entry);
                if ($error !== '') return self::SERVICES[$service] . ' · ' . $error;
            }
            if ($services) $this->WriteAttributeString('SharedAccess', json_encode($access, JSON_THROW_ON_ERROR));
            $this->WriteAttributeString('SharedSettings', json_encode($rules, JSON_THROW_ON_ERROR));
            $this->ScheduleSync();
        } catch (RuntimeException $error) {
            return $error->getMessage();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        if (!$this->applyingForm) $this->ReloadForm();
        return '';
    }

    private function ScheduleSync(): void
    {
        foreach ($this->ActiveKeys() as $id) {
            $this->At($id, function () {
                $this->DSetBuffer('DeviceSummaryNext', '');
                $this->DSetBuffer('RetryAccess', '');
                $this->DSetBuffer('Overview', $this->DeviceTileName() . ' · Abgleich angefordert');
            });
        }
        $this->SetBuffer('SyncSoon', '1');
        $this->SetTimerInterval('MusicTile', 250);
    }

    // Match firmware wake_scale_migrate. An older synchronizer can have
    // written the raw percentage back before this module sees the new ESP.
    private static function MigratedWakeStep(int $old, array $wake): int
    {
        $actual = (int)$wake['sensitivity'];
        if ($actual !== $old || !isset($wake['noise_guard_mode'])) return $actual;
        $effective = min(100, $old + ($wake['noise_guard_mode'] === 4 ? 10 : 0));
        $units = 9600 + (60 - $effective) * ($effective < 60 ? 1 : 20);
        return 4699 - intdiv($units * 4864 + 9999, 10000);
    }

    // Under ESPShared. Never reinterpret an explicitly saved linear step.
    private function AdoptWakeScale(array $wake): void
    {
        if (!isset($wake['sensitivity'])) return;
        $modern = ($wake['sensitivity_scale'] ?? 1) === 2;
        $this->DSetBuffer('WakeScale', $modern ? '2' : '1');
        $rules = $this->Rules();
        $id = $this->Key();
        if (!$modern || !isset($rules['sensitivity']) || in_array($id, $rules['sensitivity']['except'], true)) return;
        $rule = &$rules['sensitivity'];
        if (!isset($rule['scale'])) {
            $rule['scale'] = 2;
            $rule['pending'] = array_values(array_diff($this->ActiveKeys(), $rule['except'], [$id]));
            $rule['legacyPercent'] = $rule['value'];
            $rule['value'] = self::MigratedWakeStep($rule['legacyPercent'], $wake);
        } elseif (in_array($id, $rule['pending'] ?? [], true)) {
            $rule['pending'] = array_values(array_diff($rule['pending'], [$id]));
            $step = isset($rule['legacyPercent']) ? self::MigratedWakeStep($rule['legacyPercent'], $wake) : $wake['sensitivity'];
            if ($rule['value'] !== $step) $rule['except'][] = $id;
        } else {
            return;
        }
        if (!$rule['pending']) unset($rule['pending'], $rule['legacyPercent']);
        $this->WriteAttributeString('SharedSettings', json_encode($rules, JSON_THROW_ON_ERROR));
    }

    // Automatic selection uses the first available model, cheapest first.
    private const MODEL_OPTIONS = [
        'live' => [
            'gpt-live-1.1' => 'GPT-Live-1.1',
            'gpt-live-1.2' => 'GPT-Live-1.2 · gleicher Preis',
        ],
        'backend' => [
            'gpt-6-luna' => 'GPT-6 Luna',
            'gpt-5.6-luna' => 'GPT-5.6 Luna · ca. doppelt so teuer',
            'gpt-6-sol' => 'GPT-6 Sol · 20-facher Preis',
        ],
        'web' => [
            'gpt-6-luna' => 'GPT-6 Luna',
            'gpt-6.1-terra' => 'GPT-6.1 Terra · 10-facher Textpreis',
            'gpt-6.3-astra' => 'GPT-6.3 Astra · 80-facher Textpreis',
        ],
    ];
    private const MODEL_NAMES = ['live'=>'Sprachgespräch', 'backend'=>'Verarbeitung und MCP', 'web'=>'Websuche'];

    private function ModelSelection(array $state): array
    {
        $result = [];
        foreach (self::MODEL_OPTIONS as $role => $options) {
            $id = $this->ReadPropertyString('Choice' . ucfirst($role));
            if (isset($options[$id])) {
                $result[$role] = $id;
                continue;
            }
            $available = !empty($state['known']) && is_array($state['available'] ?? null) ? $state['available'] : [];
            $matches = array_intersect(array_keys($options), $available);
            $current = $state['selected'][$role] ?? '';
            // Keep existing settings until the ESP has a usable model list.
            $result[$role] = $matches ? reset($matches) : (isset($options[$current]) ? $current : array_key_first($options));
        }
        return $result;
    }

    private function ModelControls(array $devices): array
    {
        $items = [];
        foreach (self::MODEL_OPTIONS as $role => $options) {
            $choices = [['caption'=>'Automatisch · günstigstes verfügbares Modell','value'=>'auto']];
            foreach ($options as $key => $label) {
                $choices[] = ['caption'=>$label,'value'=>$key];
            }
            $items[] = ['type'=>'Select','name'=>'Choice' . ucfirst($role),'caption'=>self::MODEL_NAMES[$role],'width'=>'100%','options'=>$choices];
        }
        $items[] = ['type'=>'Label','caption'=>'Vergleich mit dem ersten Modell je Liste. Die Suchgebühr ist bei allen gleich.'];
        $pending = [];
        foreach ($devices as $device) {
            if (!$device['paired']) continue;
            $state = $this->At($device['key'], fn() => json_decode($this->DGetBuffer('ModelStatus'), true));
            if (empty($state['known'])) {
                $pending[] = $device['name'];
                if (!$state) continue;
            }
            $info = [];
            foreach ($this->ModelSelection($state) as $role => $id) {
                $actual = $state['active'][$role] ?? '';
                if (in_array($role, $state['missing'] ?? [], true)) {
                    $info[] = self::MODEL_NAMES[$role] . ' ohne verfügbares Ersatzmodell';
                } elseif ($actual !== '' && $actual !== $id) {
                    $info[] = self::MODEL_NAMES[$role] . ' aktiv mit ' . explode(' · ', self::MODEL_OPTIONS[$role][$actual] ?? $actual)[0];
                }
            }
            if ($info) $items[] = ['type'=>'Label','caption'=>$device['name'] . ' · ' . implode(' · ', $info)];
        }
        if ($pending) $items[] = ['type'=>'Label','caption'=>'Modellliste ausstehend (ab Firmware 0.50.114) · ' . implode(', ', $pending)];
        return $items;
    }

    private function ModelsPending(array $status): bool
    {
        $reported = $status['openai_models']['selected'] ?? null;
        if (!is_array($reported)) return false;
        $wanted = $this->ModelSelection($status['openai_models']);
        return array_keys(array_intersect_key($wanted, $reported)) === array_keys($wanted)
            && (bool) array_diff_assoc($wanted, $reported);
    }

    private function SyncDefaults(array $status): array
    {
        if (!$this->LinkConfirmed($status) || !empty($status['active']) || !empty($status['update']['busy']) ||
            ($status['update']['boot_confirmed'] ?? true) === false ||
            ($status['first_setup']['stage'] ?? 'complete') !== 'complete') return $status;
        $lock = 'ESPShared' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 0)) return $status;
        try {
            $fields = $this->DeviceSettings($status);
            $this->AdoptWakeScale($status['wake'] ?? []);
            $changes = $this->ValidateChanges(array_intersect_key($this->DefaultsForDevice(), $fields), $fields);
            if ($changes) {
                $this->ApplyDeviceSettings($changes, $status);
                $status = $this->PairedStatus();
            }
            if ((int) $this->DGetBuffer('RetryAccess') <= time()) {
                $status = $this->SyncAccess($status);
                if ($this->ModelsPending($status)) {
                    $this->Api('/api/assistant', ['models'=>$this->ModelSelection($status['openai_models'])], 5);
                    $status = $this->PairedStatus();
                }
                $this->DSetBuffer('SharedError', '');
            }
        } catch (RuntimeException $e) {
            $this->DSetBuffer('RetryAccess', (string) (time() + 120));
            $this->DSetBuffer('SharedError', str_starts_with($e->getMessage(), 'Noch nicht bestätigt · ') ? $e->getMessage() : 'Gemeinsame Einstellungen noch nicht bestätigt');
            $this->SendDebug('Abgleich #' . $this->Key(), $e->getMessage(), 0);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        return $status;
    }

    private function SharedStatus(array $status): string
    {
        if ($this->ModelsPending($status)) return 'Modellabgleich ausstehend';
        $expected = $this->DefaultsForDevice();
        if (!$expected && !$this->ManagedAccess()) return '';
        if (!$status) return 'Abgleich ausstehend';
        if ($this->DGetBuffer('SharedError') !== '') return $this->DGetBuffer('SharedError');
        if ($this->PendingAccess()) {
            if (!empty($status['active'])) return 'Zugänge nach Gesprächsende';
            if (!empty($status['update']['busy'])) return 'Zugänge nach Firmware-Update';
            return 'Abgleich der Zugänge ausstehend';
        }
        $fields = $this->DeviceSettings($status);
        foreach ($expected as $name => $value) {
            if (!isset($fields[$name])) return 'Einstellung nicht unterstützt';
            if ($fields[$name]['value'] !== $value) {
                if (!empty($status['active'])) return 'Abgleich nach Gesprächsende';
                if (!empty($status['update']['busy'])) return 'Abgleich nach Firmware-Update';
                return 'Abgleich ausstehend';
            }
        }
        return 'Gemeinsame Einstellungen übernommen';
    }

    private function CentreField(): array
    {
        $value = $this->Rules()['centre']['value'] ?? -1;
        $options = $this->CentreOptions();
        if (!in_array($value, array_column($options, 'value'), true)) {
            $options[] = ['caption'=>'Nicht verfügbar (#' . $value . ')','value'=>$value];
        }
        return ['type'=>'Select','name'=>'Common_centre_value','caption'=>'Musikzentrale','options'=>$options,'value'=>$value];
    }

    private bool $applyingForm = false;

    // Only a revision identifier enters Symcon properties. Drafts stay in memory until ApplyChanges.
    private function BindForm(array &$items): void
    {
        foreach ($items as &$item) {
            if (isset($item['items'])) $this->BindForm($item['items']);
            if ($item['type'] === 'Button' && isset($item['onClick'])) {
                $item['onClick'] = 'if (ESPVOICE_HasDraft($id, $FormRevision)) { echo "Bitte Änderungen erst übernehmen oder verwerfen."; } else { ' . $item['onClick'] . ' }';
            }
            $name = $item['name'] ?? '';
            if (!in_array($item['type'], ['CheckBox','NumberSpinner','Select','PasswordTextBox','ValidationTextBox'], true)
                || !preg_match('/^(?:Join_|Common_|Service_|ESP\d+_)\w+$/D', $name) || str_ends_with($name, '_SettingsSource')) continue;
            // The tile and the settings validator keep their numeric field schema.
            if ($item['type'] === 'NumberSpinner' && (($item['suffix'] ?? '') === '%' || ($item['maximum'] ?? 0) === 418)) {
                $item['type'] = 'HorizontalSlider';
                $item['displayValue'] = true;
                if ($item['suffix'] === '%') $item['caption'] .= ' (%)';
                unset($item['suffix']);
            }
            $payload = '$' . $name;
            if (preg_match('/^(Common|Service)_(\w+)_(value|endpoint|secret|\d+)$/D', $name, $m)) {
                $prefix = $m[1] . '_' . $m[2];
                $rule = $m[1] === 'Common' ? ($this->Rules()[$m[2]] ?? null) : ($this->AccessRules()[$m[2]] ?? null);
                $payload = '["enabled"=>true,"exceptionOnly"=>' . (ctype_digit($m[3]) && !$rule ? 'true' : 'false');
                if ($m[1] === 'Common') $payload .= ',"value"=>$' . $prefix . '_value';
                else $payload .= ',"secret"=>$' . $prefix . '_secret,"endpoint"=>' . ($m[2] === 'mcp' ? '$Service_mcp_endpoint' : '""');
                $args = [];
                foreach ($this->ActiveKeys() as $id) $args[] = '($' . $prefix . '_' . $id . ' ? ' . $id . ' : 0)';
                $payload .= ',"except"=>array_values(array_filter([' . implode(',', $args) . ']))]';
                $key = $prefix;
            } else {
                $key = $name;
            }
            $item['onChange'] = 'ESPVOICE_DraftField($id, $FormRevision, "' . $key . '", json_encode(' . $payload . '));';
        }
    }

    public function HasDraft(string $revision): bool
    {
        return $revision !== $this->ReadPropertyString('FormRevision');
    }

    // Edit the draft only. Discarding the form must leave the fleet untouched.
    private function DraftOverride(array &$fields, int $id, string $field, mixed $value): void
    {
        $service = self::ACCESS_INPUTS[$field] ?? null;
        $key = $service ?? (str_starts_with($field, 'DeviceSetting_') ? substr($field, 14) :
            (in_array($field, ['MemberCentre','PrimaryCentre'], true) ? 'centre' : ''));
        if ($key === '') return;
        $prefix = ($service ? 'Service_' : 'Common_') . $key;
        $rule = ($service ? $this->AccessRules() : $this->Rules())[$key] ?? null;
        $entry = $fields[$prefix] ?? null;
        if (!$rule && !$entry) return;
        if ($service && (trim((string)$value) === '' || str_contains((string)$value, '•'))) return;
        if (!$service && $value === ($entry['value'] ?? $rule['value'])) return;
        if (in_array($id, $entry['except'] ?? $rule['except'] ?? [], true)) return;
        $entry ??= ['enabled'=>true,'except'=>$rule['except']] + ($service
            ? ['endpoint'=>$rule['endpoint'],'secret'=>''] : ['value'=>$rule['value']]);
        $entry['except'][] = $id;
        $fields[$prefix] = $entry;
        if (count($this->ActiveKeys()) > 1) $this->UpdateFormField($prefix . '_' . $id, 'value', true);
    }

    public function DraftField(string $revision, string $name, string $json): void
    {
        if ($this->Retired() || !preg_match('/^(?:Join_|Common_|Service_|ESP\d+_)\w+$/D', $name) || strlen($json)>8192) return;
        $value = json_decode($json, true, 6, JSON_THROW_ON_ERROR);
        $lock = 'ESPForm' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 3000)) throw new RuntimeException('Bitte die Änderung erneut vornehmen.');
        try {
            $draft = json_decode($this->GetBuffer('FormDraft'), true) ?: [];
            if ($revision === $this->ReadPropertyString('FormRevision')) {
                $draft = ['id'=>bin2hex(random_bytes(16)), 'fields'=>[]];
            } elseif ($revision !== ($draft['id'] ?? null)) {
                throw new RuntimeException('Bitte die Konfiguration neu öffnen.');
            }
            $draft['expires'] = time() + 1800;
            if (is_array($value) && !empty($value['exceptionOnly'])) {
                if (!isset($draft['fields'][$name])) {
                    $this->UpdateFormField('FormRevision', 'value', $revision);
                    return;
                }
            }
            if (is_array($value) && (str_starts_with($name,'Common_') || str_starts_with($name,'Service_'))) {
                foreach ($this->ActiveKeys() as $key) {
                    $this->UpdateFormField('Exceptions_' . $key,'visible',true);
                    $this->UpdateFormField($name . '_' . $key,'visible',!empty($value['enabled']));
                }
            }
            if (preg_match('/^ESP(\d+)_(.+)$/D', $name, $match)) {
                $this->DraftOverride($draft['fields'], (int)$match[1], $match[2], $value);
            }
            $draft['fields'][$name] = $value;
            $this->SetBuffer('FormDraft', json_encode($draft, JSON_THROW_ON_ERROR));
            if (preg_match('/^ESP(\d+)_DiagnosticsEnabled$/D', $name, $m))
                $this->UpdateFormField('ESP' . $m[1] . '_DiagnosticsTraining','enabled',(bool)$value);
            $this->UpdateFormField('FormRevision', 'value', $draft['id']);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function ApplyFormRevision(): void
    {
        $revision = $this->ReadPropertyString('FormRevision');
        if ($revision === '' || $revision === $this->ReadAttributeString('AppliedRevision')) return;
        $draft = json_decode($this->GetBuffer('FormDraft'), true);
        $this->WriteAttributeString('AppliedRevision', $revision);
        if (($draft['id'] ?? null) !== $revision || ($draft['expires'] ?? 0) < time()) {
            $this->SetBuffer('FormFeedback', 'Entwurf abgelaufen. Bitte Änderungen erneut eingeben.');
            return;
        }
        $this->SetBuffer('FormDraft', '');
        $this->applyingForm = true;
        $errors = $common = $services = $individual = $joins = [];
        try {
            foreach ($draft['fields'] as $name=>$value) {
                if (str_starts_with($name,'Common_')) $common[substr($name,7)] = $value;
                elseif (str_starts_with($name,'Service_')) $services[substr($name,8)] = $value;
                elseif (preg_match('/^Join_([a-f0-9]{12})_(add|password)$/D', $name, $m)) $joins[$m[1]][$m[2]] = $value;
                elseif (preg_match('/^ESP(\d+)_(\w+)$/D', $name, $m)) $individual[(int)$m[1]][$m[2]] = $value;
            }
            foreach ($individual as $key=>&$values) {
                if (isset($values['MCPAddressInput']) && isset($this->AccessRules()['mcp']) &&
                    $values['MCPAddressInput'] !== $this->AccessRules()['mcp']['endpoint'] &&
                    (empty($values['MCPTokenInput']) || str_contains($values['MCPTokenInput'], '•')))
                    throw new RuntimeException('Für eine neue MCP-Adresse bitte auch den Token eintragen.');
                foreach (self::ACCESS_INPUTS as $input=>$service) {
                    if (!isset($values[$input])) continue;
                    $text = trim($values[$input]);
                    if (str_contains($text, '•')) {
                        if ($text !== self::STORED_MASK && !preg_match('~^https://[^/]+/••••••••$~D', $text))
                            throw new RuntimeException('Bitte den gesamten Feldinhalt ersetzen.');
                        unset($values[$input]);
                    }
                    if ($text === '' && isset($this->AccessRules()[$service])) unset($values[$input]);
                }
            }
            unset($values);
            if ($common || $services) {
                $error = $this->SaveSharedForm(json_encode($common, JSON_THROW_ON_ERROR), json_encode($services, JSON_THROW_ON_ERROR));
                if ($error !== '') throw new RuntimeException($error);
            }
            foreach ($joins as $mac=>$entry) {
                if (($entry['add'] ?? false) !== true) continue;
                $result = $this->AddDevice((string)$mac, $entry['password'] ?? '');
                if ($result !== '') $errors[] = $mac . ' · ' . $result;
            }
            foreach ($individual as $key=>$values) {
                if (!in_array($key, $this->ActiveKeys(), true)) { $errors[] = 'ESP nicht mehr vorhanden.'; continue; }
                try {
                    $this->At($key, fn() => $this->ApplyIndividualDraft($key, $values));
                } catch (RuntimeException $e) {
                    $errors[] = $this->At($key, fn() => $this->DeviceTileName()) . ' · ' . $e->getMessage();
                }
            }
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        } finally {
            $this->applyingForm = false;
            $this->SetBuffer('FormFeedback', implode(' · ', $errors));
            $this->ReloadForm();
        }
    }

    private function ApplyIndividualDraft(int $key, array $v): void
    {
        if (isset($v['MemberIP']) || isset($v['MemberPassword']) || isset($v['MemberCentre'])) {
            $result = $this->ConfigureMember($key, $v['MemberIP'] ?? $this->DReadPropertyString('Address'),
                $v['MemberPassword'] ?? '', $v['MemberCentre'] ?? $this->DReadPropertyInteger('MusicCentreID'));
            if ($result !== '' && $result !== 'Verbindung geprüft und gespeichert.') throw new RuntimeException($result);
        }
        $changes = [];
        foreach ($v as $name=>$value) {
            if (str_starts_with($name, 'DeviceSetting_')) $changes[substr($name,14)] = $value;
            if (preg_match('/^DeviceMute_([a-f0-9]+)$/D',$name,$m)) $changes['mute_' . hex2bin($m[1])] = $value;
        }
        $changes = array_diff_key($changes, $this->DefaultsForDevice());
        if ($changes) {
            $error = $this->SaveDeviceSettings(json_encode($changes, JSON_THROW_ON_ERROR));
            if ($error !== '') throw new RuntimeException($error);
        }
        if (isset($v['OpenAIInput']) || isset($v['MCPAddressInput']) || isset($v['MCPTokenInput']))
            $this->WriteIndividualAccess($v['OpenAIInput'] ?? '', $v['MCPAddressInput'] ?? '', $v['MCPTokenInput'] ?? '', $this->PairedStatus());
        if (isset($v['AutoFirmware']) || isset($v['TestFirmwareAddress'])) $this->PairedStatus();
        if (isset($v['TestFirmwareAddress']) && !isset($this->ManagedAccess()['test'])) $this->ConfigureTestFirmware($v['TestFirmwareAddress']);
        if (isset($v['AutoFirmware'])) $this->Api('/api/update',['action'=>'auto_install','enabled'=>$v['AutoFirmware']],5);
        if (isset($v['DiagnosticsAddress']) || isset($v['DiagnosticsEnabled']) || isset($v['DiagnosticsTraining'])) {
            $upload = $this->PairedStatus()['diagnostics_upload'] ?? throw new RuntimeException('Diagnose nicht verfügbar.');
            $managed = $this->ManagedAccess()['diag'] ?? null;
            $url = $managed ? $managed['secret'] : ($v['DiagnosticsAddress'] ?? $upload['url'] ?? '');
            $url = preg_replace('~/s/([^/]+)/?$~', '/public.php/dav/files/$1/', trim($url));
            if (!empty($v['DiagnosticsEnabled']) && $url === '') throw new RuntimeException('Zuerst die Diagnosefreigabe einrichten.');
            if (isset($v['DiagnosticsAddress']) || isset($v['DiagnosticsEnabled']) || ($managed && isset($this->PendingAccess()['diag'])))
                $this->Api('/api/wake-diag',['action'=>'configure_upload','url'=>$url,
                    'enabled'=>$url !== '' && ($v['DiagnosticsEnabled'] ?? $upload['enabled'])],5);
            if (isset($v['DiagnosticsTraining'])) {
                $result = $this->Api('/api/wake-diag',['action'=>'configure_wake_training','enabled'=>$v['DiagnosticsTraining']],5);
                $this->SyncLegacyTrainingWords($result, $v['DiagnosticsTraining']);
            }
        }
    }

    private function AccessOverview(array $devices, array $snapshots, array $access, string $only): array
    {
        $labels = [];
        $total = count($devices);
        foreach (self::SERVICES as $service=>$caption) {
            if ($only !== $service) continue;
            $saved = $unknown = $missing = $connected = [];
            foreach ($devices as $device) {
                $row = $snapshots[$device['key']] ?? [];
                $value = $row[$service] ?? null;
                if ($value === null) $unknown[] = $device['name'];
                elseif ($value === '' || $value === false) $missing[] = $device['name'];
                else $saved[] = $value;
                if (!empty($row['connected'])) $connected[] = $device['name'];
            }
            if ($service === 'mcp') {
                $caption = 'MCP-Token';
                $endpoints = array_unique(array_filter(array_column($snapshots,'endpoint')));
                if (count($endpoints) > 1) $labels[] = ['type'=>'Label','caption'=>'MCP-Adresse je ESP unterschiedlich'];
            }
            $text = $caption . ' · ' . count($saved) . ' von ' . $total . ' gespeichert';
            if (in_array($service,['test','diag'],true) && count($saved)>1)
                $text .= count(array_unique($saved)) === 1 ? ' · gleicher Link' : ' · unterschiedliche Links';
            if (isset($access[$service])) $text .= ' · zentral verwaltet';
            if ($missing) $text .= ' · fehlt bei ' . implode(', ', $missing);
            if ($unknown) $text .= ' · unbekannt bei ' . implode(', ', $unknown);
            $labels[] = ['type'=>'Label','caption'=>$text];
            if ($service === 'mcp' && $connected)
                $labels[] = ['type'=>'Label','caption'=>'MCP zuletzt bestätigt · ' . implode(', ', $connected)];
        }
        return $labels;
    }

    private function SharedForm(array &$panels, array $snapshots): array
    {
        $rules = $this->Rules();
        $access = $this->AccessRules();
        $fields = $this->SharedFields();
        $devices = $this->FleetDevicesArray();
        $actual = $exceptions = $sections = [];
        foreach ($devices as $device) {
            $id = $device['key'];
            $actual[$id] = $this->At($id, fn() => json_decode($this->DGetBuffer('CommonFields'), true) ?: []);
        }
        $items = [['type'=>'Label','caption'=>'Änderungen gelten für alle ESPs. Ausnahmen legst du beim jeweiligen Gerät fest.']];
        $groups = self::SETTING_GROUPS;
        foreach ($groups as $title=>$keys) {
            $rows = [];
            foreach ($keys as $name) {
                if (!isset($fields[$name])) continue;
                $field = $fields[$name];
                $prefix = 'Common_' . $name;
                $rule = $rules[$name] ?? null;
                $caption = match ($name) {
                    'speech_volume'=>'Sprachlautstärke am ESP','sonos_speech_volume'=>'Sprachlautstärke externe Geräte',
                    default=>$field['caption']
                };
                $field['name'] = $prefix . '_value';
                $field['value'] = $rule['value'] ?? $field['value'];
                $field['caption'] = $caption;
                $field['width'] = '330px';
                unset($field['visible']);
                $detail = [];
                foreach ($devices as $device) {
                    $f = $actual[$device['key']][$name] ?? null;
                    if (!$f) continue;
                    $v = $f['value'];
                    $detail[$device['key']] = is_bool($v) ? ($v ? 'Ein' : 'Aus') :
                        (array_column($f['options'] ?? [], 'caption', 'value')[$v] ?? trim($v . ' ' . ($f['suffix'] ?? '')));
                }
                if (count(array_unique($detail)) > 1 || !empty($rule['except'])) $field['caption'] .= ' · unterschiedlich';
                $row = [$field];
                if (count(array_unique($detail)) > 1 || !empty($rule['except'])) {
                    $labels = [];
                    foreach ($devices as $d) if (isset($detail[$d['key']])) $labels[] = $d['name'] . ' ' . $detail[$d['key']];
                    $row[] = ['type'=>'Label','caption'=>implode(' · ', $labels)];
                }
                $rows[] = ['type'=>'RowLayout','items'=>$row];
                if ($name === 'verify_local') {
                    $rows[] = ['type'=>'Label','caption'=>'Die zweite lokale Prüfung läuft vor der Sprachprüfung. Die OpenAI-Einstellung bleibt unverändert.'];
                }
                $this->ExceptionFields($exceptions, $devices, $prefix, $caption, $rule);
            }
            if ($rows) $sections[$title] = $rows;
        }
        $different = [];
        foreach ($devices as $d) {
            $names = [];
            foreach ($exceptions[$d['key']] ?? [] as $f) if ($f['value']) $names[] = $f['caption'];
            foreach (['centre'=>'Musikzentrale'] + self::SERVICES as $key=>$caption)
                if (in_array($d['key'], ($key==='centre' ? $rules : $access)[$key]['except'] ?? [], true)) $names[] = $caption;
            if ($names) $different[] = ['type'=>'Label','caption'=>$d['name'] . ' · ' . implode(', ', $names)];
        }
        $sections['Musikzentrale'] = [$this->CentreField()];
        $endpoints = array_column($snapshots, 'endpoint');
        $commonEndpoint = count($endpoints) === count($devices) && count(array_unique($endpoints)) === 1
            && strpbrk($endpoints[0], '?#@') === false ? $endpoints[0] : '';
        $this->ExceptionFields($exceptions, $devices, 'Common_centre', 'Musikzentrale', $rules['centre'] ?? null);
        foreach (self::SERVICES as $name=>$caption) {
            $title = match ($name) {
                'openai'=>'OpenAI', 'mcp'=>'MCP', 'test','diag'=>'Nextcloud'
            };
            $edits = $this->AccessOverview($devices, $snapshots, $access, $name);
            $rule = $access[$name] ?? null;
            $prefix = 'Service_' . $name;
            $values = array_column($snapshots, $name);
            $complete = count($values) === count($devices) && $values && !in_array(false, array_map('boolval', $values), true);
            $link = in_array($name, ['test','diag'], true);
            if ($name === 'mcp') $edits[] = ['type'=>'ValidationTextBox','name'=>$prefix . '_endpoint',
                'caption'=>'MCP-Adresse','width'=>'100%','value'=>$rule['endpoint'] ?? $commonEndpoint];
            $value = ($rule || $complete) ? self::STORED_MASK : '';
            if ($link) {
                // Existing device links are already visible in the individual admin forms.
                // Never expose a centrally held share token in the form JSON.
                $value = $complete && count(array_unique($values)) === 1 ? $values[0] : '';
                if ($rule) {
                    $host = parse_url($rule['secret'], PHP_URL_HOST);
                    $value = 'https://' . $host . '/' . self::STORED_MASK;
                }
            }
            $edits[] = ['type'=>$link ? 'ValidationTextBox' : 'PasswordTextBox','name'=>$prefix . '_secret',
                'caption'=>$name === 'mcp' ? 'MCP-Token' : $caption, 'width'=>'100%', 'value'=>$value];
            if ($name === 'mcp') $edits[] = ['type'=>'Label','caption'=>'Die ESPs verwenden diese Adresse für die Haussteuerung. Bei einem Serverwechsel auch den Token eingeben.'];
            if ($name === 'diag') $edits[] = ['type'=>'Label','caption'=>'Die Freigabelinks sind optional. Diagnose und Weckworttraining aktivierst du am jeweiligen ESP.'];
            $sections[$title] = [...($sections[$title] ?? []), ...$edits];
            $this->ExceptionFields($exceptions, $devices, $prefix, $caption, $rule);
        }
        $sections['OpenAI'] = [...($sections['OpenAI'] ?? []), ...$this->ModelControls($devices)];
        array_push($items, ...self::ConfigurationPanels($sections));
        if ($different) $items[] = ['type'=>'ExpansionPanel','caption'=>'Unterschiedliche Einstellungen je ESP','expanded'=>false,'items'=>$different];
        foreach ($devices as $device) {
            $id = $device['key'];
            $panels[$id]['items'][] = [
                'type'=>'ExpansionPanel','name'=>'Exceptions_' . $id,'expanded'=>false,
                'visible'=>!!array_filter($exceptions[$id], static fn($field) => $field['visible']),'caption'=>'Ausnahmen für dieses Gerät','items'=>[
                ['type'=>'Label','caption'=>'Eigene Werte werden automatisch markiert. Häkchen entfernen und übernehmen, um wieder die gemeinsame Vorgabe zu verwenden.'],
                ...$exceptions[$id]
            ]];
        }
        return [['type'=>'ExpansionPanel','caption'=>'Zentrale Konfiguration für alle ESPs','expanded'=>false,'items'=>$items]];
    }

    private function ExceptionFields(array &$exceptions, array $devices, string $prefix, string $caption, ?array $rule): void
    {
        foreach ($devices as $device) {
            $id = $device['key'];
            $name = $prefix . '_' . $id;
            $exceptions[$id][] = ['type'=>'CheckBox','caption'=>$caption,'name'=>$name,'visible'=>$rule !== null,'value'=>in_array($id, $rule['except'] ?? [], true)];
        }
    }

    private const ACCESS_INPUTS = ['OpenAIInput'=>'openai','MCPAddressInput'=>'mcp','MCPTokenInput'=>'mcp',
        'TestFirmwareAddress'=>'test','DiagnosticsAddress'=>'diag'];
    private const STORED_MASK = '••••••••';
    private const SERVICES = ['openai'=>'OpenAI-Schlüssel','mcp'=>'MCP-Adresse und Token',
        'test'=>'Nextcloud · Testfirmware','diag'=>'Nextcloud · Diagnose'];

    private function AccessRules(): array
    {
        return json_decode($this->ReadAttributeString('SharedAccess') ?: '{}', true, 8, JSON_THROW_ON_ERROR);
    }

    private function ManagedAccess(): array
    {
        return array_filter($this->AccessRules(), fn($rule) => !in_array($this->Key(), $rule['except'], true));
    }

    public function SaveSharedAccess(string $service, bool $enabled, string $secret, string $endpoint, string $exceptions): string
    {
        $except = json_decode($exceptions, true);
        return $this->SaveSharedForm('[]', json_encode([$service=>compact('enabled','secret','endpoint','except')], JSON_THROW_ON_ERROR));
    }

    private function StageAccess(array &$rules, string $service, array $entry): string
    {
        $except = $entry['except'] ?? null;
        $enabled = $entry['enabled'] ?? null;
        $secret = $entry['secret'] ?? '';
        $endpoint = $entry['endpoint'] ?? '';
        if (!isset(self::SERVICES[$service]) || !is_array($except) || !is_bool($enabled) ||
            !is_string($secret) || !is_string($endpoint)) return 'Ungültige Auswahl.';
        $secret = trim($secret);
        if (str_contains($secret, '•')) {
            $masked = in_array($service, ['test','diag'], true) && isset($rules[$service])
                ? 'https://' . parse_url($rules[$service]['secret'], PHP_URL_HOST) . '/' . self::STORED_MASK
                : self::STORED_MASK;
            if ($secret !== $masked) return 'Bitte den gesamten Feldinhalt ersetzen.';
            $secret = '';
        }
        foreach ($except as $id) if (!in_array($id, $this->ActiveKeys(), true)) return 'Unbekannter ESP.';
        if (!$enabled) {
            if (trim($secret) !== '') return 'Zum Speichern bitte das Häkchen setzen.';
            unset($rules[$service]);
        } else {
            $secret = trim($secret);
            $endpoint = $service === 'mcp' ? trim($endpoint) : '';
            $old = $rules[$service] ?? [];
            if ($service === 'mcp' && $endpoint !== ($old['endpoint'] ?? '') && $secret === '')
                return 'Für eine neue MCP-Adresse bitte auch den Token eintragen.';
            if ($secret === '' && !$old && $endpoint === '') return '';
            if ($secret === '') $secret = $old['secret'] ?? '';
            $link = $service === 'diag' || $service === 'test';
            if ($secret === '' || strlen($secret) > ($link ? 1024 : 512) ||
                strlen($endpoint) > 512 || preg_match('/[\x00-\x20\x7f]/', $secret . $endpoint))
                return 'Bitte die Zugangsdaten prüfen.';
            if ($link || $service === 'mcp') {
                $parts = parse_url($link ? $secret : $endpoint);
                if (!$parts || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) ||
                    isset($parts['fragment']) || !in_array($parts['scheme'] ?? '', $link ? ['https'] : ['http','https'], true))
                    return 'Bitte die Adresse prüfen. Nextcloud benötigt HTTPS.';
            }
            if ($secret === ($old['secret'] ?? null) && $endpoint === $old['endpoint'] && $except === $old['except']) return '';
            $rules[$service] = ['secret'=>$secret,'endpoint'=>$endpoint,'except'=>$except,'version'=>bin2hex(random_bytes(12))];
        }
        return '';
    }

    private function PendingAccess(): array
    {
        $done = json_decode($this->ReadAttributeString('AccessReceipts') ?: '{}', true);
        return array_filter($this->ManagedAccess(), fn($rule,$service) =>
            ($done[$this->Key()][$service] ?? '') !== $rule['version'], ARRAY_FILTER_USE_BOTH);
    }

    private function SyncAccess(array $status): array
    {
        $pending = $this->PendingAccess();
        if (!$pending) return $status;
        if (empty($status['symcon_link']['authenticated']) ||
            $this->DReadAttributeString('LinkDevice') !== $status['symcon_link']['device_id'])
            throw new RuntimeException('Kopplung prüfen.');
        $done = json_decode($this->ReadAttributeString('AccessReceipts') ?: '{}', true);
        $failed = [];
        foreach ($pending as $service=>$rule) {
            try {
                $value = $rule['secret'];
                switch ($service) {
                    case 'openai': $this->WriteAccess($value, '', '', $status); break;
                    case 'mcp': $this->WriteAccess('', $rule['endpoint'], $value, $status); break;
                    case 'test': $value = $this->ConfigureTestFirmware($value); break;
                    case 'diag':
                        $value = preg_replace('~/s/([^/]+)/?$~', '/public.php/dav/files/$1/', $value);
                        $upload = $status['diagnostics_upload'] ?? throw new RuntimeException();
                        $this->Api('/api/wake-diag', ['action'=>'configure_upload', 'url'=>$value,
                            'enabled'=>(bool) ($upload['enabled'] ?? false)], 5);
                        break;
                }
                $status = $this->PairedStatus();
                $ok = match ($service) {
                    'openai'=>!empty($status['key_set']) || !empty($status['key_saved']),
                    'mcp'=>($status['symcon']['endpoint'] ?? '') === $rule['endpoint'] && !empty($status['symcon']['token_saved']),
                    'test'=>rtrim($status['update']['test']['url'] ?? '', '/') === rtrim($value, '/'),
                    'diag'=>rtrim($status['diagnostics_upload']['url'] ?? '', '/') === rtrim($value, '/')
                };
                if (!$ok) throw new RuntimeException();
                $done[$this->Key()][$service] = $rule['version'];
                $this->WriteAttributeString('AccessReceipts', json_encode($done, JSON_THROW_ON_ERROR));
            } catch (RuntimeException) {
                $failed[] = self::SERVICES[$service];
            }
        }
        if ($failed) throw new RuntimeException('Noch nicht bestätigt · ' . implode(', ', $failed));
        return $status;
    }

    private function PrefillManagedInputs(array &$items, array $rules): void
    {
        $mapping = self::ACCESS_INPUTS;
        foreach ($items as &$item) {
            $service = $mapping[$item['name'] ?? ''] ?? '';
            if (isset($rules[$service])) {
                $item['value'] = match ($item['name']) {
                    'MCPAddressInput'=>$rules[$service]['endpoint'],
                    'TestFirmwareAddress','DiagnosticsAddress'=>'https://' . parse_url($rules[$service]['secret'], PHP_URL_HOST) . '/' . self::STORED_MASK,
                    default=>self::STORED_MASK
                };
            }
            $click = $item['onClick'] ?? '';
            if ((isset($rules['test']) && str_contains($click, 'SaveTestFirmwareAddress')) ||
                (isset($rules['diag']) && str_contains($click, 'ChangeDiagnostics($id, "address"')))
                $item['visible'] = false;
            if (isset($item['items'])) $this->PrefillManagedInputs($item['items'], $rules);
        }
    }
}
