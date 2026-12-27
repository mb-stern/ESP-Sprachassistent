<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/ESPVoiceSearch.php';

class ESPSprachassistentDiscovery extends IPSModule
{
    private const DEVICE_MODULE = '{AC4EC68E-0577-4D25-B53E-C43E9857FC74}';
    private const TIMER = 'DiscoveryScan';
    private const RUNNING_MESSAGE = 'Lautsprecher werden gesucht …';
    private const START_FAILED = 'Die Gerätesuche konnte nicht gestartet werden.';

    public function Create()
    {
        parent::Create();
        $this->RegisterTimer(self::TIMER, 0, 'ESPVOICEDISC_RunScan($_IPS["TARGET"]);');
        $this->SetBuffer('ScanPending', '');
    }

    public function Reload(): void
    {
        if ($this->QueueScan()) {
            $this->UpdateFormField('DiscoveryStatus', 'caption', self::RUNNING_MESSAGE);
        } elseif ($this->GetBuffer('ScanPending') === '') {
            $this->UpdateFormField('DiscoveryStatus', 'caption', self::START_FAILED);
        }
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 16, JSON_THROW_ON_ERROR);
        $snapshot = json_decode($this->GetBuffer('DiscoverySnapshot'), true);
        if (is_array($snapshot)) {
            $form['elements'][1]['values'] = $this->DeviceRows($snapshot['devices']);
            $form['elements'][0]['caption'] = $snapshot['message'];
        }
        if ((!is_array($snapshot) || time() - $snapshot['updated'] >= 30) &&
            !$this->QueueScan() && $this->GetBuffer('ScanPending') === '') {
            $form['elements'][0]['caption'] = self::START_FAILED;
        }
        if ($this->GetBuffer('ScanPending') !== '') {
            $form['elements'][0]['caption'] = self::RUNNING_MESSAGE;
        }
        return json_encode($form, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function QueueScan(): bool
    {
        if ($this->GetBuffer('ScanPending') !== '') {
            return false;
        }
        $this->SetBuffer('ScanPending', 'queued');
        if (!$this->SetTimerInterval(self::TIMER, 100)) {
            $this->SetBuffer('ScanPending', '');
            return false;
        }
        return true;
    }

    public function RunScan(): void
    {
        $this->SetTimerInterval(self::TIMER, 0);
        if ($this->GetBuffer('ScanPending') !== 'queued') {
            return;
        }
        $this->SetBuffer('ScanPending', 'running');
        $devices = [];
        try {
            $devices = (new ESPVoiceSearch())->Discover();
            $message = $devices === []
                ? 'Keine Lautsprecher gefunden. Firmware ab 0.40.5 und dasselbe lokale Netz prüfen.'
                : count($devices) . ' Lautsprecher gefunden. Beim Anlegen der Instanz startet die Kopplung automatisch.';
        } catch (Throwable $error) {
            $message = 'Gerätesuche fehlgeschlagen. ' . $error->getMessage();
        } finally {
            $this->SetBuffer('DiscoverySnapshot', json_encode([
                'updated' => time(), 'devices' => $devices, 'message' => $message
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            $this->SetBuffer('ScanPending', '');
        }
        $this->UpdateFormField('Lautsprecher', 'values',
            json_encode($this->DeviceRows($devices), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->UpdateFormField('DiscoveryStatus', 'caption', $message);
    }

    private function DeviceRows(array $devices): array
    {
        if ($devices === []) {
            return [];
        }
        $ids = [];
        $addresses = [];
        $paired = [];
        foreach (IPS_GetInstanceListByModuleID(self::DEVICE_MODULE) as $instance) {
            $status = @IPS_GetInstance($instance)['InstanceStatus'] ?? IS_NOTCREATED;
            if (in_array($status, [IS_CREATING, IS_DELETING, IS_NOTCREATED], true)) {
                continue;
            }
            if (function_exists('ESPVOICE_FleetDevices')) {
                foreach (json_decode(ESPVOICE_FleetDevices($instance), true) ?: [] as $row) {
                    $paired[$row['device']] = $row['paired'];
                    if ($row['device'] !== '') $ids[$row['device']] = $instance;
                    $addresses[preg_replace('~\Ahttp://|(?::80)?/?\z~i', '', trim($row['ip']))] = $instance;
                }
                continue;
            }
            $id = strtolower((string) @IPS_GetProperty($instance, 'DeviceID'));
            $address = (string) @IPS_GetProperty($instance, 'Address');
            $address = preg_replace('~\Ahttp://|(?::80)?/?\z~i', '', trim($address));
            if ($id !== '') {
                $ids[$id] = $instance;
            }
            $addresses[$address] = $instance;
        }
        $values = [];
        foreach ($devices as $id => $device) {
            $row = $device;
            $row['id'] = count($values) + 1;
            $row['instanceID'] = $ids[$id] ?? $addresses[$device['ip']] ?? 0;
            $row['setupState'] = $row['instanceID'] === 0 ? 'Gefunden' :
                (($paired[$id] ?? (function_exists('ESPVOICE_HasConfirmedPairing') && @ESPVOICE_HasConfirmedPairing($row['instanceID'])))
                    ? 'Gekoppelt' : 'Angelegt · Kopplung ausstehend');
            $source = $device['setupSource'] ?? '';
            if ($row['instanceID'] === 0 && $source !== '') {
                $row['setupState'] = 'Übernahme von ' . ($devices[$source]['name'] ?? 'ESP ' . strtoupper(substr($source, -4)));
            }
            $row['create'] = [
                'moduleID' => self::DEVICE_MODULE,
                'name' => $device['name'],
                'configuration' => ['Address' => 'http://' . $device['ip'], 'DeviceID' => $id,
                    'DiscoveryRequiresPairing' => true, 'SetupSourceDevice' => $source, 'ApproveFirstSetup' => true]
            ];
            $values[] = $row;
        }
        return $values;
    }

}
