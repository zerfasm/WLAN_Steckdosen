<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/TuyaLocal.php';

class EightreeKonfigurator extends IPSModule
{
    private const DEVICE_GUID = '{88CAF1AC-ADC3-424E-8AAC-87F67E40A26E}';

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('CloudRegion', 'eu');
        $this->RegisterPropertyString('CloudAccessID', '');
        $this->RegisterPropertyString('CloudAccessSecret', '');
        $this->RegisterPropertyInteger('ScanSeconds', 10);
        $this->RegisterPropertyInteger('TargetCategory', 0);
        $this->RegisterPropertyBoolean('OnlySockets', true);

        $this->RegisterAttributeString('Discovered', '{}');
        $this->RegisterAttributeString('CloudDevices', '{}');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetStatus(IS_ACTIVE);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        foreach ($form['actions'] as &$a) {
            if (($a['name'] ?? '') === 'Devices') {
                $a['values'] = $this->BuildRows();
            }
        }
        return json_encode($form);
    }

    // ----------------------------------------------------------------------
    // Öffentliche Funktionen (ETC_...)
    // ----------------------------------------------------------------------

    /** Sucht Steckdosen per UDP-Broadcast im lokalen Netz. */
    public function Scan()
    {
        $this->UpdateFormField('ScanProgress', 'visible', true);
        $errors = [];
        $found = TuyaDiscovery::scan(max(3, $this->ReadPropertyInteger('ScanSeconds')), $errors);
        $this->UpdateFormField('ScanProgress', 'visible', false);
        foreach ($errors as $err) {
            $this->SendDebug('Scan', $err, 0);
        }
        $this->SendDebug('Scan', json_encode($found), 0);

        $known = json_decode($this->ReadAttributeString('Discovered'), true) ?: [];
        foreach ($found as $id => $info) {
            $known[$id] = [
                'ip'         => $info['ip'] ?? '',
                'version'    => (string) ($info['version'] ?? ''),
                'productKey' => $info['productKey'] ?? '',
                'seen'       => time(),
            ];
        }
        $this->WriteAttributeString('Discovered', json_encode($known));
        $this->UpdateIPsOfExistingInstances($found);
        $this->UpdateFormField('Devices', 'values', json_encode($this->BuildRows()));

        $msg = sprintf('%d Gerät(e) im Netz gefunden.', count($found));
        if (count($found) === 0) {
            $msg .= "\n\nTipps: IP-Symcon muss im selben Netz/VLAN wie die Steckdosen sein. In UniFi ggf. 'Client Device Isolation' und "
                . "'Multicast and Broadcast Control/Filtering' für das WLAN prüfen. Die Steckdosen senden etwa alle 5 Sekunden.";
        }
        if (count($errors) > 0) {
            $msg .= "\n\n" . implode("\n", $errors);
        }
        echo $msg;
    }

    /** Lädt Namen und Local Keys aus der Tuya-Cloud (Tuya IoT Platform Projekt). */
    public function LoadCloud(string $Region, string $AccessID, string $AccessSecret)
    {
        if (trim($AccessID) === '' || trim($AccessSecret) === '') {
            echo 'Bitte Access ID und Access Secret aus dem Tuya-IoT-Projekt eintragen.';
            return;
        }
        try {
            $cloud = new TuyaCloud($Region, $AccessID, $AccessSecret);
            $devices = $cloud->getDevices();
        } catch (Exception $e) {
            echo 'Fehler: ' . $e->getMessage() . "\n\nHäufige Ursachen: falsches Rechenzentrum (für Deutschland meist 'Mitteleuropa'), App-Konto nicht mit dem Projekt verknüpft, oder Testzeitraum des 'IoT Core'-Dienstes abgelaufen.";
            return;
        }
        $this->WriteAttributeString('CloudDevices', json_encode($devices));
        $this->UpdateFormField('Devices', 'values', json_encode($this->BuildRows()));
        echo sprintf('%d Gerät(e) mit Local Key aus der Tuya-Cloud geladen.', count($devices));
    }

    /** Legt alle angehakten Steckdosen an (bzw. aktualisiert vorhandene). */
    public function CreateSelected(string $RowsJSON)
    {
        $rows = json_decode($RowsJSON, true) ?: [];
        $created = 0;
        $updated = 0;
        $skipped = [];
        $existing = $this->ExistingInstances();
        foreach ($rows as $row) {
            if (empty($row['selected'])) {
                continue;
            }
            $id = trim((string) ($row['deviceId'] ?? ''));
            $key = (string) ($row['localKey'] ?? '');
            $ip = trim((string) ($row['ip'] ?? ''));
            $name = trim((string) ($row['name'] ?? '')) ?: ('Steckdose ' . substr($id, -4));
            if ($id === '' || $ip === '' || strlen($key) !== 16) {
                $skipped[] = $name . ' (IP oder Local Key fehlt)';
                continue;
            }
            $version = in_array($row['version'] ?? '', ['3.1', '3.3', '3.4', '3.5'], true) ? $row['version'] : 'auto';

            if (isset($existing[$id])) {
                $iid = $existing[$id];
                $updated++;
            } else {
                $iid = IPS_CreateInstance(self::DEVICE_GUID);
                IPS_SetName($iid, $name);
                $cat = $this->ReadPropertyInteger('TargetCategory');
                if ($cat > 0 && IPS_ObjectExists($cat)) {
                    IPS_SetParent($iid, $cat);
                }
                $created++;
            }
            IPS_SetProperty($iid, 'DeviceID', $id);
            IPS_SetProperty($iid, 'LocalKey', $key);
            IPS_SetProperty($iid, 'Host', $ip);
            IPS_SetProperty($iid, 'Version', $version);
            IPS_ApplyChanges($iid);
        }
        $this->UpdateFormField('Devices', 'values', json_encode($this->BuildRows()));
        $msg = sprintf('%d Steckdose(n) angelegt, %d aktualisiert.', $created, $updated);
        if (count($skipped) > 0) {
            $msg .= "\nÜbersprungen:\n- " . implode("\n- ", $skipped);
        }
        if ($created + $updated + count($skipped) === 0) {
            $msg = 'Keine Steckdose angehakt.';
        }
        echo $msg;
    }

    // ----------------------------------------------------------------------
    // Intern
    // ----------------------------------------------------------------------

    private function ExistingInstances(): array
    {
        $result = [];
        foreach (IPS_GetInstanceListByModuleID(self::DEVICE_GUID) as $iid) {
            $id = (string) IPS_GetProperty($iid, 'DeviceID');
            if ($id !== '') {
                $result[$id] = $iid;
            }
        }
        return $result;
    }

    private function UpdateIPsOfExistingInstances(array $found): void
    {
        foreach ($this->ExistingInstances() as $id => $iid) {
            if (!isset($found[$id]['ip']) || $found[$id]['ip'] === '') {
                continue;
            }
            if (IPS_GetProperty($iid, 'Host') !== $found[$id]['ip']) {
                $this->SendDebug('IP', sprintf('%s: neue IP %s', IPS_GetName($iid), $found[$id]['ip']), 0);
                IPS_SetProperty($iid, 'Host', $found[$id]['ip']);
                IPS_ApplyChanges($iid);
            }
        }
    }

    private function BuildRows(): array
    {
        $discovered = json_decode($this->ReadAttributeString('Discovered'), true) ?: [];
        $cloud = json_decode($this->ReadAttributeString('CloudDevices'), true) ?: [];
        $existing = $this->ExistingInstances();
        $onlySockets = $this->ReadPropertyBoolean('OnlySockets');

        $ids = array_unique(array_merge(array_keys($discovered), array_keys($cloud), array_keys($existing)));
        $rows = [];
        foreach ($ids as $id) {
            $id = (string) $id;
            $d = $discovered[$id] ?? [];
            $c = $cloud[$id] ?? [];
            $iid = $existing[$id] ?? 0;
            // Nur Steckdosen/Steckerleisten aus der Cloud zeigen (Kategorie cz/pc), Unbekanntes trotzdem zeigen
            if ($onlySockets && !$iid && isset($c['category']) && $c['category'] !== '' && !in_array($c['category'], ['cz', 'pc', 'kg'], true)) {
                continue;
            }
            $ip = $d['ip'] ?? '';
            $key = $c['local_key'] ?? '';
            $name = $c['name'] ?? '';
            $version = $d['version'] ?? '';
            if ($iid) {
                $ip = $ip ?: (string) IPS_GetProperty($iid, 'Host');
                $key = $key ?: (string) IPS_GetProperty($iid, 'LocalKey');
                $name = $name ?: IPS_GetName($iid);
            }
            $status = $iid ? sprintf('angelegt (#%d)', $iid) : ($ip === '' ? 'nicht im Netz gefunden' : (strlen($key) === 16 ? 'bereit' : 'Local Key fehlt'));
            $rows[] = [
                'selected'   => false,
                'name'       => $name !== '' ? $name : ('Steckdose ' . substr($id, -4)),
                'deviceId'   => $id,
                'ip'         => $ip,
                'version'    => $version,
                'localKey'   => $key,
                'product'    => $c['product_name'] ?? '',
                'status'     => $status,
                'rowColor'   => $iid ? '#C0FFC0' : (strlen($key) === 16 && $ip !== '' ? '' : '#FFFFC0'),
            ];
        }
        usort($rows, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });
        return $rows;
    }
}
