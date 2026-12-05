<?php

declare(strict_types=1);

class ESPSprachassistent extends IPSModule
{
    private const KINDS = ['artist', 'album', 'track', 'station'];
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
        $this->RegisterPropertyString('Address', '');
        $this->RegisterPropertyString('DeviceID', '');
        $this->RegisterPropertyString('WebPassword', '');
        $this->RegisterPropertyString('SymconAddress', '');
        $this->RegisterPropertyBoolean('PreferredMusicTile', false);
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
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() === KR_READY) {
            // Symcon can call ApplyChanges while the instance interfaces are still being created.
            $this->SetBuffer('RestoreLinkOnTick', '1');
            $this->SetTimerInterval('MusicTile', 5000);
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
        if (!IPS_InstanceExists($this->InstanceID) && IPS_GetKernelRunlevel() === KR_READY &&
            $this->ReadAttributeString('LinkToken') !== '') {
            try {
                $this->UpdateLinkHook(false);
            } catch (RuntimeException $error) {
                $this->SendDebug('Webhook', $error->getMessage(), 0);
            }
        }
        parent::Destroy();
    }

    private function MusicTileOwner(): int
    {
        if (IPS_GetInstanceListByModuleID(self::MUSIC_CENTRE) !== []) {
            return 0;
        }
        $ids = IPS_GetInstanceListByModuleID(self::MODULE);
        sort($ids, SORT_NUMERIC);
        $first = 0;
        foreach ($ids as $id) {
            $own = $id === $this->InstanceID;
            if (!$own) {
                $status = @IPS_GetInstance($id)['InstanceStatus'] ?? IS_NOTCREATED;
                if (in_array($status, [IS_CREATING, IS_DELETING, IS_NOTCREATED], true)) {
                    continue;
                }
            }
            $address = $own ? $this->ReadPropertyString('Address') : @IPS_GetProperty($id, 'Address');
            if (trim((string) $address) === '') {
                continue;
            }
            $requiresPairing = $own ? $this->ReadPropertyBoolean('DiscoveryRequiresPairing') : @IPS_GetProperty($id, 'DiscoveryRequiresPairing');
            if ($requiresPairing || ($own ? $this->HasConfirmedPairing() :
                (function_exists('ESPVOICE_HasConfirmedPairing') && @ESPVOICE_HasConfirmedPairing($id)))) {
                continue;
            }
            $preferred = $own ? $this->ReadPropertyBoolean('PreferredMusicTile') : @IPS_GetProperty($id, 'PreferredMusicTile');
            if ($preferred) {
                return $id;
            }
            $first = $first ?: $id;
        }
        return $first;
    }

    public function RefreshMusicTile(): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        if ($this->GetBuffer('RestoreLinkOnTick') === '1') {
            $this->SetBuffer('RestoreLinkOnTick', '');
            $this->RestoreLinkHook();
        }
        if (!$this->HasConfirmedPairing() && trim($this->ReadPropertyString('Address')) !== '' &&
            $this->GetBuffer('PairingDeadline') === '' && $this->GetBuffer('FirmwareWatch') === '' &&
            $this->GetBuffer('PairingAttempt') !== $this->PairingKey()) {
            $this->PairDevice();
        }
        $type = $this->HasConfirmedPairing() ||
            ($this->GetBuffer('SpeechOnlyFirmware') !== '1' && $this->MusicTileOwner() === $this->InstanceID)
            ? (defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN') ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN : 1)
            : 0;
        if ($this->GetBuffer('MusicTileType') !== (string) $type) {
            $this->SetVisualizationType($type);
            $this->SetBuffer('MusicTileType', (string) $type);
        }
        if ($this->GetBuffer('PairingRefresh') === '1') {
            $this->SetBuffer('PairingRefresh', '');
            $this->SetTimerInterval('MusicTile', 5000);
            $this->SetBuffer('DeviceSummaryNext', '');
            $this->ReloadForm();
            if ($type !== 0) {
                $this->UpdateVisualizationValue(json_encode(['event' => 'music_configuration_changed'], JSON_THROW_ON_ERROR));
            }
        }
        $checkingAccess = (int) $this->GetBuffer('AccessCheckDeadline') > time();
        if ($this->HasConfirmedPairing() && ($checkingAccess || (int) $this->GetBuffer('DeviceSummaryNext') <= time()) &&
            $this->GetBuffer('PairingDeadline') === '' && $this->GetBuffer('FirmwareWatch') === '') {
            $this->SetBuffer('DeviceSummaryNext', (string) (time() + 15));
            try {
                $status = $this->DeviceStatus();
                $status = $this->CompleteFirstSetup($status);
                $this->UpdateDeviceSummary($status);
                $this->UpdateAccessStatus($this->LinkConfirmed($status) ? $status : []);
                if (!($status['openai_diagnostics']['running'] ?? false) && !($status['mcp_diagnostics']['running'] ?? false)) {
                    $this->SetBuffer('AccessCheckDeadline', '');
                }
            } catch (RuntimeException) {
                $this->UpdateDeviceSummary([]);
                $this->UpdateAccessStatus([]);
            }
        }
    }

    public function GetVisualizationTile(): string
    {
        if (!$this->HasConfirmedPairing()) {
            return $this->GetBuffer('SpeechOnlyFirmware') !== '1' && $this->MusicTileOwner() === $this->InstanceID
                ? file_get_contents(__DIR__ . '/tile.html')
                : '';
        }
        $name = htmlspecialchars($this->DeviceTileName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return str_replace('[[ESP_DEVICE_NAME]]', $name, file_get_contents(__DIR__ . '/device-tile.html'));
    }

    private function DeviceTileName(array $status = []): string
    {
        return trim((string) ($status['symcon']['device_name'] ?? '')) ?:
            (trim(IPS_GetName($this->InstanceID)) ?: 'ESP-Lautsprecher');
    }

    public function ReceiveSpeechTargets(string $revision, string $json): void
    {
        if (!$this->HasConfirmedPairing() || $this->GetBuffer('FirmwareWatch') !== '' ||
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

    private function LinkPath(): string
    {
        return '/hook/esp-voice-' . $this->InstanceID;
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
        return trim($this->ReadPropertyString('SymconAddress'));
    }

    private function UpdateLinkHook(bool $add): void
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
        if ($this->ReadAttributeString('LinkToken') !== '') {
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
        $expected = strtolower(trim($this->ReadPropertyString('DeviceID')));
        $linked = $this->ReadAttributeString('LinkDevice');
        if (($expected !== '' && $expected !== $device) || ($linked !== '' && $linked !== $device)) {
            throw new RuntimeException('Die gespeicherte Adresse gehört zu einem anderen ESP-Lautsprecher.');
        }
        $this->SetBuffer('SpeechOnlyFirmware', isset($status['voice_targets']) ? '1' : '0');
        return $status;
    }

    private function PairingKey(): string
    {
        return hash('sha256', serialize([
            trim($this->ReadPropertyString('Address')),
            $this->ReadPropertyString('DeviceID'),
            $this->ReadPropertyString('WebPassword'),
        ]));
    }

    public function PairDevice(): string
    {
        if ((int) $this->GetBuffer('PairingDeadline') > time()) {
            return $this->GetBuffer('PairingCaption');
        }
        $this->SetBuffer('PairingAttempt', $this->PairingKey());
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
            $token = $this->ReadAttributeString('LinkToken') ?: bin2hex(random_bytes(32));
            $this->WriteAttributeString('LinkToken', $token);
            $this->WriteAttributeString('LinkDevice', $device);
            $this->WriteAttributeInteger('LinkSeen', 0);
            $result = $this->Api('/api/symcon-link', ['url' => $url, 'token' => $token, 'device_id' => $device], 5);
            if (!$this->HasConfirmedPairing()) {
                $waiting = ($result['awaiting_confirmation'] ?? false) === true;
                $this->SetBuffer('PairingDeadline', (string) (time() + ($waiting ? 75 : 16)));
                $this->SetTimerInterval('PairingStatus', 1000);
                return $this->ShowPairingStatus($waiting ? 'Der ESP wartet auf die Bestätigung mit der BOOT-Taste.'
                    : 'Kopplung läuft. Warte auf den ESP.');
            }
            return $this->ShowPairingStatus('Gekoppelt. Der ESP ist verbunden.');
        } catch (RuntimeException $error) {
            return $this->ShowPairingStatus($error->getMessage(), true);
        }
    }

    // Symcon's generated HookInstance calls this through a parameterless override.
    protected function ProcessHookData()
    {
        $token = $this->ReadAttributeString('LinkToken');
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
            ($request['event'] ?? '') === 'music' &&
            ($request['device_id'] ?? '') === $this->ReadAttributeString('LinkDevice')) {
            header('Content-Type: application/json');
            $centres = IPS_GetInstanceListByModuleID(self::MUSIC_CENTRE);
            echo $centres !== [] && function_exists('MUSIKZENTRALE_VoiceMusic')
                ? MUSIKZENTRALE_VoiceMusic(min($centres), json_encode($request, JSON_THROW_ON_ERROR))
                : '{"handled":false}';
        } else {
            http_response_code(400);
            echo '{"handled":true,"ok":false,"error":"Ungültige Webhook-Nachricht."}';
        }
    }

    protected function AcceptLinkMessage(string $body): bool
    {
        $message = json_decode($body, true, 4);
        $device = $this->ReadAttributeString('LinkDevice');
        if (!is_array($message) || count($message) !== 2 || $device === '' ||
            ($message['device_id'] ?? '') !== $device || ($message['event'] ?? '') !== 'paired') {
            return false;
        }
        $this->CompletePairing();
        return true;
    }

    private function CompletePairing(): void
    {
        $this->SetBuffer('PairingDeadline', '');
        $this->SetTimerInterval('PairingStatus', 0);
        $this->ShowPairingStatus('Gekoppelt. Der ESP ist verbunden.');
        if ($this->HasConfirmedPairing()) return;
        $this->WriteAttributeInteger('LinkSeen', time());
        $this->SetBuffer('PairingRefresh', '1');
        $this->SetTimerInterval('MusicTile', 250);
    }

    private function ShowPairingStatus(string $caption, bool $retry = false): string
    {
        $this->SetBuffer('PairingCaption', $caption);
        $this->UpdateFormField('LinkStatus', 'caption', $caption);
        $this->UpdateFormField('RetryPairing', 'visible', $retry);
        return $caption;
    }

    public function PollPairingStatus(): void
    {
        $deadline = (int) $this->GetBuffer('PairingDeadline');
        if ($deadline === 0) {
            $this->SetTimerInterval('PairingStatus', 0);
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
            $this->SetBuffer('PairingDeadline', '');
            $this->SetTimerInterval('PairingStatus', 0);
            $this->ShowPairingStatus($caption, true);
        }
    }

    public function HasConfirmedPairing(): bool
    {
        return $this->ReadAttributeInteger('LinkSeen') > 0;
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
        if ($this->ReadAttributeString('LinkToken') !== '') {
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
        $add('sensitivity', 'Empfindlichkeit des Aktivierungsworts', $status['wake']['sensitivity'] ?? null, $number(100, '%'));
        $add('wake_tone', 'Quittierton', $status['wake']['wake_tone'] ?? null);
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

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 16, JSON_THROW_ON_ERROR);
        $hasCentre = IPS_GetInstanceListByModuleID(self::MUSIC_CENTRE) !== [];
        if ($hasCentre) {
            $form['elements'] = array_values(array_filter($form['elements'], static fn ($field) =>
                ($field['name'] ?? '') !== 'PreferredMusicTile'));
        }
        if (trim($this->ReadPropertyString('Address')) === '') {
            return json_encode($form, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        // Keep the static LMS download below the device-specific panels.
        $lmsDownload = array_pop($form['actions']);
        try {
            $status = $this->DeviceStatus();
            if (!$hasCentre) {
                $form['elements'][] = ['type' => 'Label', 'caption' => isset($status['voice_targets'])
                    ? 'Für Musik und die Auswahl externer Sprachausgaben einmal die Musikzentrale im Objektbaum anlegen.'
                    : 'Für die zentrale Musikkachel einmal die Musikzentrale im Objektbaum anlegen.'];
            }
            $paired = $this->LinkConfirmed($status);
            $pairing = (int) $this->GetBuffer('PairingDeadline') > time();
            $attempted = $this->GetBuffer('PairingAttempt') === $this->PairingKey();
            $form['actions'][0]['visible'] = !$paired && !$pairing && ($attempted || $this->HasConfirmedPairing());
            $form['actions'][1]['caption'] = match (true) {
                $paired => $this->LinkSummary($status),
                $pairing, $attempted => $this->GetBuffer('PairingCaption') ?: $this->LinkSummary($status),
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
                        $fields[] = ['type' => 'Button', 'caption' => 'Übernahme von ' . IPS_GetName($sourceId) . ' bestätigen',
                            'onClick' => 'ESPVOICE_ConfirmPreparedSetup($id, ' . var_export($prepared, true) . ');'];
                    }
                }
                $sources = ($status['first_setup']['stage'] ?? 'complete') === 'complete' ? $this->SettingsSources() : [];
                if ($sources !== []) {
                    $fields[] = ['type' => 'Select', 'name' => 'SettingsSource', 'caption' => 'Einstellungen von ESP übernehmen',
                        'options' => [['caption' => 'Bitte wählen', 'value' => 0], ...$sources], 'value' => 0];
                    $fields[] = ['type' => 'Button', 'caption' => 'Einstellungen übernehmen',
                        'onClick' => 'ESPVOICE_CopyDeviceSettings($id, (int) $SettingsSource);'];
                }
                $settings = $this->DeviceSettings($status);
                if (isset($settings['voice_output'], $settings['speech_volume'], $settings['sonos_speech_volume'])) {
                    $settings['voice_output']['onChange'] = 'ESPVOICE_ShowDeviceSpeechVolume($id, $DeviceSetting_voice_output);';
                }
                $formValues = [];
                foreach ($settings as $key => $field) {
                    $formValues[] = var_export($key, true) . ' => $' . $field['name'];
                }
                if ($settings !== []) {
                    $fields[] = [
                        'type' => 'PopupButton', 'name' => 'EditDeviceSettings', 'caption' => 'Geräteeinstellungen bearbeiten',
                        'onClick' => 'echo ESPVOICE_RefreshDeviceSettingsDialog($id);',
                        'popup' => [
                            'caption' => 'Geräteeinstellungen', 'closeCaption' => 'Abbrechen',
                            'items' => [
                                ...array_values($settings),
                                ['type' => 'ValidationTextBox', 'name' => 'DeviceSettingsBaseline', 'caption' => '',
                                    'visible' => false, 'value' => $this->DeviceSettingsBaseline($settings)],
                            ],
                            'buttons' => [['caption' => 'OK', 'onClick' =>
                                'echo ESPVOICE_SaveDeviceSettings($id, json_encode([' . implode(', ', $formValues) .
                                ']), $DeviceSettingsBaseline);']],
                        ],
                    ];
                }
                $fields[] = ['type' => 'Label', 'name' => 'DeviceSettingsStatus', 'caption' => ''];
                $form['actions'][] = ['type' => 'ExpansionPanel', 'caption' => 'ESP-Geräteeinstellungen', 'items' => $fields];
                $form['actions'][] = ['type' => 'ExpansionPanel', 'caption' => 'OpenAI und MCP', 'items' => [
                    ...$this->AccessStatusFields($status),
                    ['type' => 'PasswordTextBox', 'name' => 'OpenAIInput', 'caption' => 'Neuer OpenAI-Schlüssel'],
                    ['type' => 'ValidationTextBox', 'name' => 'MCPAddressInput', 'caption' => 'MCP-Adresse',
                        'value' => (string) ($status['symcon']['endpoint'] ?? '')],
                    ['type' => 'PasswordTextBox', 'name' => 'MCPTokenInput', 'caption' => 'Neuer MCP-Token'],
                    ['type' => 'Label', 'caption' => 'Leere Schlüsselfelder behalten die am ESP gespeicherten Werte.'],
                    ['type' => 'Button', 'caption' => isset($status['openai_diagnostics'])
                            ? 'Speichern und Verbindungen prüfen' : 'Speichern und MCP prüfen',
                        'onClick' => 'ESPVOICE_SaveAndCheckAccess($id, $OpenAIInput, $MCPAddressInput, $MCPTokenInput);'],
                    ['type' => 'Label', 'name' => 'AccessFeedback', 'caption' => ''],
                ]];
                if (isset($status['update'])) {
                    $form['actions'][] = $this->FirmwareForm($status);
                }
                if (isset($status['diagnostics_upload'])) {
                    $form['actions'][] = $this->DiagnosticsForm($status['diagnostics_upload']);
                }
            }
        } catch (RuntimeException $error) {
            $form['actions'][0]['visible'] = $this->HasConfirmedPairing() ||
                ($this->GetBuffer('PairingDeadline') === '' && $this->GetBuffer('PairingAttempt') === $this->PairingKey());
            $form['actions'][1]['caption'] = $error->getMessage();
            $form['actions'][2]['caption'] = $this->DeviceSummary([]);
        }
        $form['actions'][] = $lmsDownload;
        return json_encode($form, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function DeviceSummary(array $status): string
    {
        $version = $status['update']['installed_version'] ?? $status['firmware'] ?? '';
        if ($version !== '') $this->SetBuffer('LastFirmwareVersion', $version);
        $firmware = $version ?: $this->GetBuffer('LastFirmwareVersion');
        $detail = $status === [] ? 'ESP nicht erreichbar · Kein aktueller Abgleich'
            : (!$this->LinkConfirmed($status) ? 'Kopplung ausstehend'
                : (($status['update']['boot_confirmed'] ?? true) ? 'Mit ESP synchronisiert' : 'Warte auf Bestätigung des Neustarts'));
        return ($firmware === '' ? 'Firmware unbekannt' : 'Firmware ' . $firmware) . ' · ' . $detail;
    }

    private function UpdateDeviceSummary(array $status): void
    {
        $caption = $this->DeviceSummary($status);
        if ($caption !== $this->GetBuffer('DeviceSummaryCaption')) {
            $this->SetBuffer('DeviceSummaryCaption', $caption);
            $this->UpdateFormField('DeviceSummary', 'caption', $caption);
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
            if ($this->GetBuffer($buffer) !== $field['caption']) {
                $this->SetBuffer($buffer, $field['caption']);
                $this->UpdateFormField($field['name'], 'caption', $field['caption']);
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
            if ($test) {
                $fields = [['type' => 'ValidationTextBox', 'name' => 'TestFirmwareAddress',
                    'caption' => 'Nextcloud-Freigabelink oder HTTPS-Adresse zu ota-test.json (optional)',
                    'value' => (string) ($channel['url'] ?? '')],
                    ['type' => 'Button', 'caption' => 'Testlink übernehmen',
                        'onClick' => 'ESPVOICE_SaveTestFirmwareAddress($id, $TestFirmwareAddress);']];
            } else {
                $fields = [['type' => 'CheckBox', 'name' => 'AutoFirmware', 'caption' => 'Reguläre Updates automatisch installieren',
                    'value' => (bool) ($update['auto_install'] ?? false)],
                    ['type' => 'Button', 'caption' => 'Update-Einstellung übernehmen',
                        'onClick' => 'ESPVOICE_SetAutoFirmware($id, $AutoFirmware);']];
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
        $this->SetBuffer($test ? 'TestFirmwareOffer' : 'FirmwareOffer',
            $version !== '' && preg_match('/\A[0-9a-f]{64}\z/i', $hash) ? $version . '|' . $hash : '');
    }

    private function UpdateFirmwareStatus(array $status): void
    {
        $update = $status['update'];
        $this->UpdateDeviceSummary($status);
        $this->UpdateFormField('InstalledFirmware', 'caption', 'Installiert · ' . ($update['installed_version'] ?? 'unbekannt'));
        foreach ([false, true] as $test) {
            if ($test && !isset($update['test'])) continue;
            $this->RememberFirmwareOffer($test, $test ? $update['test'] : $update);
            foreach (self::FirmwareFields($status, $test) as $field) {
                $this->UpdateFormField($field['name'], 'caption', $field['caption']);
                if (isset($field['enabled'])) $this->UpdateFormField($field['name'], 'enabled', $field['enabled']);
            }
        }
    }

    public function SaveTestFirmwareAddress(string $url): void
    {
        $status = [];
        try {
            $status = $this->PairedStatus();
            $url = $this->ConfigureTestFirmware($url);
            $this->UpdateFormField('TestFirmwareAddress', 'value', $url);
        } catch (RuntimeException $error) {
            $channel = $status['update']['test'] ?? [];
            if (isset($channel['url'])) $this->UpdateFormField('TestFirmwareAddress', 'value', $channel['url']);
            $this->UpdateFormField('TestFirmwareStatus', 'caption', $error->getMessage());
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
            $this->UpdateFormField('FirmwareStatus', 'caption', 'Update-Einstellung am ESP gespeichert.');
        } catch (RuntimeException $error) {
            if (isset($status['update']['auto_install'])) {
                $this->UpdateFormField('AutoFirmware', 'value', $status['update']['auto_install']);
            }
            $this->UpdateFormField('FirmwareStatus', 'caption', $error->getMessage());
        }
    }

    public function CheckFirmware(bool $test): void
    {
        $name = $test ? 'TestFirmware' : 'Firmware';
        try {
            $this->PairedStatus();
            $this->StartFirmwareCheck($test);
            $this->UpdateFormField($name . 'Status', 'caption', 'Der ESP sucht nach einem Update …');
        } catch (RuntimeException $error) {
            $this->UpdateFormField($name . 'Status', 'caption', $error->getMessage());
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
            $offer = explode('|', $this->GetBuffer($name . 'Offer'), 2);
            $this->StartFirmwareInstall($test, $status, $offer);
            $this->UpdateFormField($name . 'Status', 'caption', 'Der ESP lädt die Firmware …');
        } catch (RuntimeException $error) {
            $this->UpdateFormField($name . 'Status', 'caption', $error->getMessage());
        }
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
        $this->SetBuffer('FirmwareWatch', json_encode([$test, $expected, time() + $seconds], JSON_THROW_ON_ERROR));
        foreach (['FirmwareInstall', 'TestFirmwareInstall', 'FirmwareCheck', 'TestFirmwareCheck'] as $field) {
            $this->UpdateFormField($field, 'enabled', false);
        }
        $this->SetTimerInterval('FirmwareStatus', 1500);
    }

    public function PollFirmwareStatus(): void
    {
        $watch = json_decode($this->GetBuffer('FirmwareWatch'), true);
        if (!$watch) {
            $this->SetTimerInterval('FirmwareStatus', 0);
            return;
        }
        [$test, $expected, $deadline] = $watch;
        $name = $test ? 'TestFirmware' : 'Firmware';
        $stop = time() >= $deadline;
        try {
            $status = $this->PairedStatus();
            $update = $status['update'];
            $this->UpdateFirmwareStatus($status);
            if ($expected !== '' && ($update['installed_version'] ?? '') === $expected && ($update['boot_confirmed'] ?? false)) {
                $this->UpdateFormField($name . 'Status', 'caption', $expected . ' installiert und Neustart bestätigt.');
                $stop = true;
            } elseif (!($update['busy'] ?? false) && ($expected === '' || ($update['boot_confirmed'] ?? false))) {
                $stop = true;
            } elseif ($stop) {
                $this->UpdateFormField($name . 'Status', 'caption', 'Der Abschluss wurde noch nicht bestätigt. Installierte Version prüfen.');
            }
        } catch (RuntimeException $error) {
            $this->UpdateDeviceSummary([]);
            if ($stop) $this->UpdateFormField($name . 'Status', 'caption', $error->getMessage());
        }
        if ($stop) {
            $this->SetBuffer('FirmwareWatch', '');
            $this->SetTimerInterval('FirmwareStatus', 0);
        }
    }

    private function DiagnosticsForm(array $upload): array
    {
        return ['type' => 'ExpansionPanel', 'caption' => 'Nextcloud-Diagnose', 'items' => [
            ['type' => 'ValidationTextBox', 'name' => 'DiagnosticsAddress', 'caption' => 'HTTPS-Freigabe des Diagnoseordners (optional)',
                'value' => (string) ($upload['url'] ?? '')],
            ['type' => 'CheckBox', 'name' => 'DiagnosticsEnabled', 'caption' => 'Diagnose-Upload aktivieren',
                'value' => (bool) ($upload['enabled'] ?? false)],
            ['type' => 'CheckBox', 'name' => 'DiagnosticsCloudWords', 'caption' => 'Wortlaut der OpenAI-Weckwortprüfung hochladen',
                'value' => (bool) ($upload['cloud_words'] ?? false), 'enabled' => (bool) ($upload['active'] ?? false)],
            ['type' => 'Button', 'caption' => 'Diagnose-Einstellungen übernehmen',
                'onClick' => 'ESPVOICE_SaveDiagnosticsUpload($id, $DiagnosticsAddress, $DiagnosticsEnabled, $DiagnosticsCloudWords ?? null);'],
            ['type' => 'Label', 'name' => 'DiagnosticsUploadStatus', 'caption' => ''],
        ]];
    }

    public function SaveDiagnosticsUpload(string $url, bool $enabled, ?bool $cloudWords = null): void
    {
        $status = [];
        try {
            $status = $this->PairedStatus()['diagnostics_upload'] ?? [];
            $url = trim($url);
            if ($url !== ($status['url'] ?? '') || $enabled !== ($status['enabled'] ?? false)) {
                $status = $this->Api('/api/wake-diag', ['action' => 'configure_upload', 'url' => $url, 'enabled' => $enabled], 5) + $status;
            }
            if ($cloudWords !== null && $cloudWords !== ($status['cloud_words'] ?? false)) {
                $status = $this->Api('/api/wake-diag', ['action' => 'configure_cloud_words', 'enabled' => $cloudWords], 5) + $status;
            }
            $this->UpdateFormField('DiagnosticsAddress', 'value', $status['url'] ?? $url);
            $this->UpdateFormField('DiagnosticsCloudWords', 'enabled', (bool) ($status['active'] ?? false));
            $this->UpdateFormField('DiagnosticsUploadStatus', 'caption', $enabled ? 'Diagnose-Upload aktiv.' : 'Diagnose-Upload aus.');
        } catch (RuntimeException $error) {
            if (isset($status['url'])) $this->UpdateFormField('DiagnosticsAddress', 'value', $status['url']);
            if (isset($status['enabled'])) $this->UpdateFormField('DiagnosticsEnabled', 'value', $status['enabled']);
            if (isset($status['cloud_words'])) $this->UpdateFormField('DiagnosticsCloudWords', 'value', $status['cloud_words']);
            $this->UpdateFormField('DiagnosticsUploadStatus', 'caption', $error->getMessage());
        }
    }

    public function SetDiagnosticsCloudWords(bool $enabled): void
    {
        $status = [];
        try {
            $status = $this->PairedStatus()['diagnostics_upload'] ?? [];
            $this->Api('/api/wake-diag', ['action' => 'configure_cloud_words', 'enabled' => $enabled], 5);
            $this->UpdateFormField('DiagnosticsUploadStatus', 'caption', 'Einstellung gespeichert.');
        } catch (RuntimeException $error) {
            if (isset($status['cloud_words'])) $this->UpdateFormField('DiagnosticsCloudWords', 'value', $status['cloud_words']);
            $this->UpdateFormField('DiagnosticsUploadStatus', 'caption', $error->getMessage());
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
        return $this->ReadAttributeInteger('LinkSeen') > 0 && ($link['configured'] ?? false) &&
            ($link['authenticated'] ?? $status['web_password_set'] ?? false);
    }

    public function SaveAccess(string $openai, string $endpoint, string $token): string
    {
        try {
            $status = $this->PairedStatus();
            $this->WriteAccess($openai, $endpoint, $token, $status);
            $this->UpdateFormField('OpenAIInput', 'value', '');
            $this->UpdateFormField('MCPTokenInput', 'value', '');
            return 'Zugangsdaten am ESP gespeichert.';
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    public function SaveAndCheckAccess(string $openai, string $endpoint, string $token): void
    {
        try {
            [, $message] = $this->StartAccessChecks($openai, $endpoint, $token, $this->PairedStatus());
            $this->UpdateFormField('AccessFeedback', 'caption', $message);
        } catch (RuntimeException $error) {
            $this->SetBuffer('DeviceSummaryNext', '0');
            $this->UpdateFormField('AccessFeedback', 'caption', $error->getMessage());
        }
    }

    private function StartAccessChecks(string $openai, string $endpoint, string $token, array $status): array
    {
        if (($status['active'] ?? false) || ($status['update']['busy'] ?? false)) {
            throw new RuntimeException('Bitte zuerst das Gespräch oder das Update abwarten.');
        }
        $this->WriteAccess($openai, $endpoint, $token, $status);
        $this->UpdateFormField('OpenAIInput', 'value', '');
        $this->UpdateFormField('MCPTokenInput', 'value', '');
        $status = $this->PairedStatus();
        if ($endpoint !== '') $this->UpdateFormField('MCPAddressInput', 'value', (string) ($status['symcon']['endpoint'] ?? ''));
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
        if ($poll) $this->SetBuffer('AccessCheckDeadline', (string) (time() + 90));
        $this->UpdateAccessStatus($status);
        return [$status, implode(' ', $messages)];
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
        if (!function_exists('ESPVOICE_HasConfirmedPairing')) return [];
        $sources = [];
        foreach (IPS_GetInstanceListByModuleID(self::MODULE) as $id) {
            if ($id === $this->InstanceID ||
                in_array(@IPS_GetInstance($id)['InstanceStatus'] ?? IS_NOTCREATED, [IS_CREATING, IS_DELETING, IS_NOTCREATED], true) ||
                !ESPVOICE_HasConfirmedPairing($id)) {
                continue;
            }
            $sources[] = ['caption' => IPS_GetName($id), 'value' => $id];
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
        return $this->HasConfirmedPairing() ? $this->ReadAttributeString('LinkDevice') : '';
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
        return $this->GetBuffer('FirstSetupMessage') ?: 'Die Übernahme vom bisherigen ESP wird vorbereitet.';
    }

    private function ApprovedSetupSource(): string
    {
        return $this->ReadPropertyString('SetupSourceDevice') ?: $this->ReadAttributeString('SetupDiscoverySource');
    }

    private function ReportPreparedSetupFailure(array $status, string $message): void
    {
        $this->SetBuffer('FirstSetupMessage', $message);
        if (!($status['first_setup']['supports_existing'] ?? false)) return;
        try {
            $this->Api('/api/setup-transfer', ['action' => 'notice', 'message' => $message], 3);
        } catch (RuntimeException) {}
    }

    private function FindSetupSource(string $device): int
    {
        if (!function_exists('ESPVOICE_SetupDeviceIdentifier')) return 0;
        foreach ($this->SettingsSources() as $option) {
            if (ESPVOICE_SetupDeviceIdentifier($option['value']) === $device) return $option['value'];
        }
        return 0;
    }

    private function CompleteFirstSetup(array $status): array
    {
        $setup = $status['first_setup'] ?? [];
        if (!$this->LinkConfirmed($status)) return $status;
        if ($this->ReadPropertyBoolean('ApproveFirstSetup') && !$this->ReadAttributeBoolean('SetupDiscoverySeen') &&
            isset($setup['stage'])) {
            // The administrator may have opened Discovery before the mobile selection was made.
            $this->WriteAttributeBoolean('SetupDiscoverySeen', true);
            $selected = $setup['source'] ?? '';
            if ($setup['stage'] === 'waiting' && $this->ApprovedSetupSource() === '' &&
                is_string($selected) && preg_match('/\A[0-9a-f]{12}\z/', $selected)) {
                $this->WriteAttributeString('SetupDiscoverySource', $selected);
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
        $this->UpdateFormField('FirstSetupStatus', 'caption', $message);
        $this->UpdateFormField('FirstSetupStatus', 'visible', $message !== '');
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
        $this->UpdateFormField('FirstSetupStatus', 'caption', $message);
        $this->UpdateFormField('FirstSetupStatus', 'visible', true);
    }

    private function TransferSettingsFrom(int $source, array $status): array
    {
        $setup = $status['first_setup'] ?? [];
        $waiting = ($setup['stage'] ?? '') === 'waiting';
        $sources = array_column($this->SettingsSources(), 'caption', 'value');
        if (!isset($sources[$source])) throw new RuntimeException('Bitte einen anderen gekoppelten ESP wählen.');
        if (!$waiting && !($setup['supports_existing'] ?? false)) {
            [$status, $message] = $this->ApplySettingsFrom($source, $status);
            return [$status, $message . ' Für Zugangsdaten braucht der Ziel-ESP Beta 0.50.90.'];
        }
        if (!($setup['available'] ?? false))
            throw new RuntimeException('Die verschlüsselte Übernahme ist über diese Symcon-Kopplung momentan nicht erreichbar.');
        if (($status['active'] ?? false) || ($status['update']['busy'] ?? false))
            throw new RuntimeException('Bitte zuerst das Gespräch oder das Update abwarten.');
        $device = function_exists('ESPVOICE_SetupDeviceIdentifier') ? ESPVOICE_SetupDeviceIdentifier($source) : '';
        if (!preg_match('/\A[0-9a-f]{12}\z/', $device) || ($waiting && ($setup['source'] ?? '') !== $device))
            throw new RuntimeException('Der gewählte ESP stimmt nicht mit der vorbereiteten Quelle überein.');
        $request = ['action' => 'offer', 'source' => $device];
        if (!$waiting) $request['existing'] = true;
        $offer = $this->Api('/api/setup-transfer', $request, 10);
        $recipient = $offer['recipient'] ?? '';
        $capsule = is_string($recipient) && function_exists('ESPVOICE_SealSetupProfile') ?
            ESPVOICE_SealSetupProfile($source, $recipient) : '';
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
        $this->SetBuffer('FirstSetupMessage', '');
        $this->ReloadForm();
        $this->UpdateVisualizationValue(json_encode(['event' => 'music_configuration_changed'], JSON_THROW_ON_ERROR));
        return [$status, 'Einstellungen und Zugangsdaten von «' . $sources[$source] . '» übernommen.'];
    }

    public function CopyDeviceSettings(int $source): void
    {
        try {
            [, $message] = $this->TransferSettingsFrom($source, $this->PairedStatus());
        } catch (RuntimeException $error) {
            $message = $error->getMessage();
        }
        $this->UpdateFormField('DeviceSettingsStatus', 'caption', $message);
    }

    private function ApplySettingsFrom(int $source, array $status): array
    {
        $sources = array_column($this->SettingsSources(), 'caption', 'value');
        if (!isset($sources[$source])) throw new RuntimeException('Bitte einen anderen gekoppelten ESP wählen.');
        if (($status['active'] ?? false) || ($status['update']['busy'] ?? false)) {
            throw new RuntimeException('Bitte zuerst das Gespräch oder das Update abwarten.');
        }
        $profile = function_exists('ESPVOICE_ReadPortableSettings')
            ? json_decode((string) ESPVOICE_ReadPortableSettings($source), true, 6) : null;
        if (!is_array($profile)) {
            throw new RuntimeException('Die Einstellungen von «' . $sources[$source] . '» konnten nicht gelesen werden.');
        }
        $fields = $this->PortableFields($status);
        $changes = array_intersect_key($profile, $fields);
        if (isset($profile['voice_output'], $fields['voice_output']) &&
            !in_array($profile['voice_output'], array_column($fields['voice_output']['options'], 'value'), true))
            throw new RuntimeException('Das gewählte Sprachausgabeziel des Quell-ESP ist am Ziel-ESP noch nicht verfügbar. Bitte die Freigaben der Musikzentrale prüfen.');
        if ($changes === []) throw new RuntimeException('Die beiden ESPs haben keine übertragbaren Einstellungen gemeinsam.');
        $pending = $this->ValidateChanges($changes, $fields);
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
            $this->UpdateFormField($field['name'], 'value', $field['value']);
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
        $this->UpdateFormField('DeviceSetting_speech_volume', 'visible', $target === 'esp');
        $this->UpdateFormField('DeviceSetting_sonos_speech_volume', 'visible', $target !== 'esp');
    }

    public function RefreshDeviceSettingsDialog(): string
    {
        try {
            $fields = $this->DeviceSettings($this->PairedStatus());
            foreach ($fields as $field) {
                $this->UpdateFormField($field['name'], 'value', $field['value']);
                $this->UpdateFormField($field['name'], 'visible', $field['visible'] ?? true);
            }
            $this->UpdateFormField('DeviceSettingsBaseline', 'value', $this->DeviceSettingsBaseline($fields));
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
            $pending = $this->ValidateChanges($changes, $fields);
            $this->ApplyDeviceSettings($pending, $status);
            $this->UpdateFormField('DeviceSettingsStatus', 'caption', 'Einstellungen am ESP gespeichert.');
            return '';
        } catch (RuntimeException $error) {
            $this->UpdateFormField('DeviceSettingsStatus', 'caption', $error->getMessage());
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
                $this->UpdateFormField('DeviceSetting_sonos_speech_volume', 'visible', $changes['voice_output'] !== 'esp');
                if (isset($status['speech_volume'])) {
                    $this->UpdateFormField('DeviceSetting_speech_volume', 'visible', $changes['voice_output'] === 'esp');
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
        $this->Api('/api/music/radio-resume', ['target_ids' => []]);
    }

    public function ControlPlayback(string $action): void
    {
        if (!in_array($action, self::CONTROLS, true)) {
            throw new RuntimeException('Unbekannter Wiedergabebefehl.');
        }
        $this->Api('/api/music/control', ['action' => $action, 'target_ids' => ['active']]);
    }

    public function RequestAction($Ident, $Value)
    {
        if (!in_array($Ident, ['Music', 'Device'], true) || !is_string($Value) || strlen($Value) > 4096) {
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
            $reply['result'] = $Ident === 'Music' ? $this->MusicRequest($request) : $this->DeviceRequest($request);
        } catch (RuntimeException $error) {
            $reply['error'] = $error->getMessage();
        }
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
        if ($action === 'mark_wake') {
            $id = $request['id'] ?? null;
            if (!is_int($id) || $id < 1) throw new RuntimeException('Ungültige Weckwortprüfung.');
            $this->Api('/api/wake', ['confirm_cloud_wake' => $id], 5);
            $status = $this->PairedStatus();
        } elseif ($action === 'save') {
            $fields = $this->DeviceSettings($status);
            $changes = $request['changes'] ?? null;
            if (!is_array($changes) || $changes === [] || array_diff_key($changes, $fields) !== []) {
                throw new RuntimeException('Unbekannte Geräteeinstellung.');
            }
            $pending = $this->ValidateChanges($changes, $fields);
            if ($pending !== []) {
                $this->ApplyDeviceSettings($pending, $status);
                $status = $this->PairedStatus();
            }
            $message = 'Einstellungen am ESP gespeichert.';
            $this->UpdateFormField('DeviceSettingsStatus', 'caption', $message);
        } elseif ($action === 'copy_settings') {
            if (!$admin) throw new RuntimeException('Geräteübergreifende Einstellungen können nur als Symcon-Administrator übernommen werden.');
            $source = $request['source'] ?? null;
            if (!is_int($source)) throw new RuntimeException('Bitte einen anderen gekoppelten ESP wählen.');
            [$status, $message] = $this->TransferSettingsFrom($source, $status);
        } elseif ($action === 'access') {
            $openai = self::TileInput($request, 'openai', 512, '');
            $endpoint = self::TileInput($request, 'endpoint', 512, '');
            $token = self::TileInput($request, 'token', 512, '');
            if (!$admin && ($openai !== '' || $endpoint !== '' || $token !== '')) {
                throw new RuntimeException('Zugangsdaten können nur als Symcon-Administrator geändert werden.');
            }
            if ($endpoint !== '' && $endpoint !== ($status['symcon']['endpoint'] ?? '') &&
                ($status['symcon']['token_saved'] ?? false) && $token === '') {
                throw new RuntimeException('Für die neue MCP-Adresse bitte auch den zugehörigen Token eingeben.');
            }
            [$status, $message] = $this->StartAccessChecks($openai, $endpoint, $token, $status);
        } elseif ($action === 'firmware') {
            $message = $this->DeviceTileFirmwareAction($request, $status, $admin);
            try {
                $status = $this->PairedStatus();
            } catch (RuntimeException $error) {
                if (($request['operation'] ?? '') !== 'install') throw $error;
                // The install command was accepted. The next status fetch may happen during reboot.
                $status['update']['busy'] = true;
            }
        } elseif ($action === 'diagnostics') {
            if (!$admin) throw new RuntimeException('Diagnose-Einstellungen können nur als Symcon-Administrator geändert werden.');
            $upload = $status['diagnostics_upload'] ?? throw new RuntimeException('Der ESP unterstützt keine Diagnose-Uploads.');
            $operation = $request['operation'] ?? '';
            $url = $operation === 'address' ? trim(self::TileInput($request, 'url', 1024)) : (string) ($upload['url'] ?? '');
            $cfg = match ($operation) {
                'address' => ['action' => 'configure_upload', 'url' => $url,
                    'enabled' => $url !== '' && (bool) ($upload['enabled'] ?? false)],
                'enabled' => ['action' => 'configure_upload', 'url' => (string) ($upload['url'] ?? ''),
                    'enabled' => self::TileToggle($request)],
                'cloud_words' => ['action' => 'configure_cloud_words', 'enabled' => self::TileToggle($request)],
                default => throw new RuntimeException('Unbekannte Diagnose-Einstellung.'),
            };
            $this->Api('/api/wake-diag', $cfg, 5);
            $status = $this->PairedStatus();
            $this->ReloadForm();
            $message = 'Diagnose-Einstellungen gespeichert.';
        } elseif ($action !== 'state') {
            throw new RuntimeException('Unbekannte Geräteaktion.');
        }
        $history = $status['wake']['cloud_history'] ?? null;
        if (!is_array($history)) {
            try {
                $history = $this->Api('/api/wake', null, 3)['cloud_history'] ?? null;
            } catch (RuntimeException) {
                $history = null;
            }
        }
        return [
            'name' => $this->DeviceTileName($status),
            'summary' => $this->DeviceSummary($status),
            'firmware' => $this->GetBuffer('LastFirmwareVersion'),
            'active' => (bool) ($status['active'] ?? false),
            'settings' => $this->DeviceSettings($status),
            'settings_sources' => $admin ? $this->SettingsSources() : [],
            'admin' => $admin,
            'message' => $message,
            'update' => isset($status['update']) ? $this->DeviceTileFirmware($status) : null,
            'access' => [
                'status' => array_column($this->AccessStatusFields($status), 'caption', 'name'),
                'openai_check' => isset($status['openai_diagnostics']),
                'running' => (bool) (($status['openai_diagnostics']['running'] ?? false) || ($status['mcp_diagnostics']['running'] ?? false)),
            ],
            'diagnostics' => isset($status['diagnostics_upload']) ? [
                'configured' => !empty($status['diagnostics_upload']['url']),
                'enabled' => (bool) ($status['diagnostics_upload']['enabled'] ?? false),
                'active' => (bool) ($status['diagnostics_upload']['active'] ?? false),
                'cloud_words' => (bool) ($status['diagnostics_upload']['cloud_words'] ?? false),
            ] : null,
            'wake_history_available' => is_array($history),
            'wake_history' => array_values(array_map(static fn (array $item): array =>
                array_intersect_key($item, array_flip(['id', 'epoch', 'state', 'text', 'user_confirmed'])),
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
                $this->UpdateFormField('AutoFirmware', 'value', $enabled);
                return 'Einstellung gespeichert.';
            case 'address':
                if (!$admin || !$test) throw new RuntimeException('Den Testlink kann ein Symcon-Administrator ändern.');
                $url = $this->ConfigureTestFirmware(self::TileInput($request, 'url', 1024));
                $this->UpdateFormField('TestFirmwareAddress', 'value', $url);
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

    private function MusicRequest(array $request): array
    {
        switch ($request['action'] ?? '') {
            case 'state':
                return $this->ReadMusicState();
            case 'playback':
                try {
                    return ['outputs' => $this->PublicOutputs($this->Api('/api/music/playback', null, 3))];
                } catch (RuntimeException $error) {
                    if ($error->getCode() === 404) {
                        return ['unsupported' => true];
                    }
                    throw $error;
                }
            case 'group_join':
            case 'group_leave':
            case 'group_volume':
            case 'group_sync_volume':
                $action = $request['action'];
                $fields = [
                    'action' => $action,
                    'target_id' => $this->Text($request['target_id'] ?? null),
                    'expected_members' => $this->Ids($request['expected_members'] ?? null, 24)
                ];
                if ($action === 'group_volume') {
                    $level = $request['volume'] ?? null;
                    if (!is_int($level) || $level < 0 || $level > 100) {
                        throw new RuntimeException('Ungültige Gruppenlautstärke.');
                    }
                    $fields['volume'] = $level;
                } elseif ($action !== 'group_sync_volume') {
                    $fields['member_id'] = $this->Text($request['member_id'] ?? null);
                }
                return $this->Api('/api/music/targets', $fields);
            case 'volume':
                $id = $this->Text($request['target_id'] ?? null);
                $volume = $request['volume'] ?? null;
                if (!is_int($volume) || $volume < 0 || $volume > ($id === 'esp' ? 80 : 100)) {
                    throw new RuntimeException('Ungültige Lautstärke.');
                }
                return $this->Api('/api/music/targets', [
                    'action' => 'volume', 'target_id' => $id, 'volume' => $volume
                ]);
            case 'cover':
                return ['image' => $this->ReadCover($this->Text($request['ref'] ?? null))];
            case 'transport':
                $id = $this->Text($request['target_id'] ?? null);
                $command = $request['command'] ?? '';
                $grouped = $request['grouped'] ?? false;
                if (!in_array($command, ['start', 'stop', 'pause', 'previous', 'next'], true) || !is_bool($grouped)) {
                    throw new RuntimeException('Ungültiger Wiedergabebefehl.');
                }
                if (($request['legacy'] ?? false) === true) {
                    return $this->Api('/api/music/control', [
                        'action' => $command === 'start' ? 'resume' : $command, 'target_ids' => [$id]
                    ]);
                }
                $fields = ['action' => 'transport', 'target_id' => $id, 'command' => $command, 'grouped' => $grouped];
                if (array_key_exists('expected_members', $request)) {
                    $fields['expected_members'] = $this->Ids($request['expected_members'], 24);
                }
                return $this->Api('/api/music/targets', $fields);
            case 'refresh':
                $target = isset($request['target_id']) ? $this->Text($request['target_id']) : null;
                if ($target === 'esp') {
                    $outputs = $this->ReadMusicState(4)['outputs'];
                    return ['outputs' => array_values(array_filter($outputs,
                        static fn (array $row) => ($row['target_id'] ?? null) === 'esp')), 'complete' => true];
                }
                $status = $this->Api('/api/music/targets', [
                    'action' => 'status', 'target_ids' => $target === null ? [] : [$target]
                ], $target === null ? 22 : 4);
                return ['outputs' => $this->PublicOutputs($status['outputs'] ?? []),
                    'complete' => ($status['complete'] ?? false) === true];
            case 'sources':
                $this->Api('/api/music/sources', [
                    'action' => 'default',
                    'source_ids' => $this->Ids($request['source_ids'] ?? null, 4),
                    'expected_sources' => $this->Ids($request['expected_sources'] ?? [], 4, true),
                    'remember_last' => true
                ]);
                return $this->ReadMusicState();
            case 'targets':
                $this->Api('/api/music/targets', [
                    'action' => 'select', 'target_ids' => $this->Ids($request['target_ids'] ?? null, 16)
                ]);
                return $this->ReadMusicState();
            case 'search':
                $query = $this->Text($request['query'] ?? null);
                $kind = $request['kind'] ?? 'all';
                if (!in_array($kind, [...self::KINDS, 'all'], true)) {
                    throw new RuntimeException('Unbekannter Suchfilter.');
                }
                return $this->PublicResults($this->Api('/api/music/search', [
                    'query' => $query, 'kind' => $kind, 'offset' => $this->Offset($request),
                    'source_ids' => $this->Ids($request['source_ids'] ?? null, 4),
                    'remember_source' => false
                ]));
            case 'browse':
                $kind = $request['kind'] ?? '';
                if (!in_array($kind, ['artist', 'album'], true)) {
                    throw new RuntimeException('Bitte einen Interpreten oder ein Album öffnen.');
                }
                return $this->PublicResults($this->Api('/api/music/browse', [
                    'id' => $this->Text($request['id'] ?? null), 'kind' => $kind,
                    'view' => $kind === 'artist' ? 'album' : 'track',
                    'source_id' => $this->Text($request['source_id'] ?? null),
                    'offset' => $this->Offset($request)
                ]));
            case 'play':
                $kind = $request['kind'] ?? '';
                if (!in_array($kind, self::KINDS, true)) {
                    throw new RuntimeException('Bitte einen Musiktitel oder Radiosender auswählen.');
                }
                $result = $this->Api('/api/music/control', [
                    'id' => $this->Text($request['id'] ?? null), 'kind' => $kind,
                    'source_id' => $this->Text($request['source_id'] ?? null),
                    'target_ids' => $this->Ids($request['target_ids'] ?? null, 16),
                    'shuffle' => in_array($kind, ['artist', 'album'], true) && ($request['shuffle'] ?? false) === true
                ]);
                return ['message' => !empty($result['partial']) ? 'Wiedergabe nur auf einem Teil der Ziele gestartet.'
                    : ($result['notice'] ?? $result['queue_notice'] ?? 'Wiedergabe angefordert.')];
            case 'control':
                $this->ControlPlayback($this->Text($request['command'] ?? null));
                return ['message' => 'Wiedergabebefehl gesendet.'];
            case 'radio':
                $this->PlayRadio();
                return ['message' => 'Letztes Radio angefordert.'];
            default:
                throw new RuntimeException('Unbekannte Musikanfrage.');
        }
    }

    private function ReadMusicState(int $timeout = 22): array
    {
        $status = $this->Api('/api/status', null, $timeout);
        $sources = $status['music_settings']['sources'] ?? null;
        $targets = $status['music_targets'] ?? null;
        if (!is_array($sources['servers'] ?? null) || !is_array($targets['targets'] ?? null)) {
            throw new RuntimeException('Die Firmware liefert keine kompatible Musik-Schnittstelle.');
        }
        $enabled = $sources['enabled'] ?? $status['music_settings']['enabled'] ?? null;
        if (!is_bool($enabled)) {
            throw new RuntimeException('Der ESP meldet derzeit keinen gültigen Status der Musiksuche.');
        }
        return [
            'enabled' => $enabled,
            'voice_active' => ($status['active'] ?? false) === true,
            'sources' => $this->Pick($sources['servers'], ['id', 'name', 'provider', 'url']),
            'source_ids' => $sources['default_sources'] ?? [],
            'targets' => $this->Pick(array_filter($targets['targets'], static fn ($target) =>
                is_array($target) && ($target['allowed'] ?? false) === true),
                ['id', 'name', 'provider', 'available', 'server_url']),
            'target_ids' => $targets['last_targets'] ?? [],
            'outputs' => $this->PublicOutputs($status['music']['outputs'] ?? [])
        ];
    }

    private function PublicResults(array $result): array
    {
        return [
            'results' => $this->Pick($result['results'] ?? [], ['id', 'kind', 'title', 'artist', 'album', 'source_id', 'source_name']),
            'source_errors' => $this->Pick($result['source_errors'] ?? [], ['source_id', 'source_name', 'error']),
            'has_more' => ($result['has_more'] ?? false) === true,
            'page_size' => max(1, (int) ($result['page_size'] ?? 50))
        ];
    }

    private function PublicOutputs(array $outputs): array
    {
        return $this->Pick($outputs, ['target_id', 'target_name', 'state', 'title', 'artist',
            'album', 'station', 'radio_text', 'status_known', 'stale', 'allowed', 'cover',
            'volume', 'volume_max', 'grouped', 'group_id', 'group_size', 'group_volume_sync', 'queue_count', 'card_transport']);
    }

    private function Pick(array $rows, array $keys): array
    {
        $allowed = array_fill_keys($keys, true);
        $result = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $result[] = array_intersect_key($row, $allowed);
            }
        }
        return $result;
    }

    private function Offset(array $request): int
    {
        $offset = $request['offset'] ?? 0;
        if (!is_int($offset) || $offset < 0 || $offset > 10000) {
            throw new RuntimeException('Ungültige Ergebnisseite.');
        }
        return $offset;
    }

    private function Text($value): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > 384) {
            throw new RuntimeException('Ein Suchbegriff oder eine Auswahl fehlt oder ist zu lang.');
        }
        return trim($value);
    }

    private function Ids($value, int $limit, bool $allowEmpty = false): array
    {
        if (!is_array($value) || count($value) > $limit || (!$allowEmpty && $value === [])) {
            throw new RuntimeException('Bitte eine gültige Quelle oder Ausgabe wählen.');
        }
        return array_values(array_unique(array_map(fn ($id) => $this->Text($id), $value)));
    }

    private function Ip(): string
    {
        $address = preg_replace('~\Ahttp://~i', '', trim($this->ReadPropertyString('Address')));
        $ip = preg_replace('~(?::80)?/?\z~', '', $address);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('Bitte die lokale IPv4-Adresse des ESP speichern, zum Beispiel http://192.168.1.50.');
        }
        return $ip;
    }

    private function ReadCover(string $ref): string
    {
        if (!function_exists('curl_init')) {
            return '';
        }
        if (!preg_match('~\A/art/[0-9a-f]{32}\z~', $ref)) {
            throw new RuntimeException('Ungültige Cover-Referenz.');
        }
        $data = '';
        $client = curl_init('http://' . $this->Ip() . ':8767' . $ref);
        if ($client === false) {
            return '';
        }
        curl_setopt_array($client, [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_CONNECTTIMEOUT_MS => 800,
            CURLOPT_TIMEOUT_MS => 4500,
            CURLOPT_WRITEFUNCTION => static function ($client, string $chunk) use (&$data): int {
                if (strlen($data) + strlen($chunk) > 768 * 1024) {
                    return 0;
                }
                $data .= $chunk;
                return strlen($chunk);
            }
        ]);
        if (curl_exec($client) !== true || curl_getinfo($client, CURLINFO_RESPONSE_CODE) !== 200) {
            return '';
        }
        $mime = match (true) {
            str_starts_with($data, "\xff\xd8\xff") => 'image/jpeg',
            str_starts_with($data, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($data, 'GIF87a'), str_starts_with($data, 'GIF89a') => 'image/gif',
            str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP' => 'image/webp',
            default => ''
        };
        return $mime === '' ? '' : 'data:' . $mime . ';base64,' . base64_encode($data);
    }

    protected function Api(string $path, ?array $payload = null, int $timeout = 22): array
    {
        $ip = $this->Ip();
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Die PHP-cURL-Erweiterung von Symcon ist nicht verfügbar.');
        }
        $password = $this->ReadPropertyString('WebPassword');
        $client = curl_init('http://' . $ip . $path);
        if ($client === false) {
            throw new RuntimeException('Verbindung zum ESP konnte nicht vorbereitet werden.');
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'X-Home-Voice: 1']
        ];
        $token = $this->ReadAttributeString('LinkToken');
        if ($token !== '' && ($path === '/api/status' || ($payload !== null && $path !== '/api/symcon-link' &&
            $this->ReadAttributeInteger('LinkSeen') > 0))) {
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
}
