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
        // Nur noch registriert, um einen von Version <= 1.3 gespeicherten Wert löschen zu können
        $this->RegisterPropertyString('CloudAccessSecret', '');
        $this->RegisterPropertyInteger('ScanSeconds', 10);
        $this->RegisterPropertyInteger('TargetCategory', 0);
        $this->RegisterPropertyBoolean('OnlySockets', true);

        $this->RegisterAttributeString('Discovered', '{}');
        $this->RegisterAttributeString('CloudDevices', '{}');
        $this->RegisterAttributeBoolean('OldCloudKeysRemoved', false);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetStatus(IS_ACTIVE);
        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->RemoveOldSecrets();
        } else {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->RemoveOldSecrets();
        }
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
        $hints = $this->UpdateIPsOfExistingInstances($found);
        $this->UpdateFormField('Devices', 'values', json_encode($this->BuildRows()));

        $msg = sprintf('%d Gerät(e) im Netz gefunden.', count($found));
        if (count($found) === 0) {
            $msg .= "\n\nTipps: IP-Symcon muss im selben Netz/VLAN wie die Steckdosen sein. In UniFi ggf. 'Client Device Isolation' und "
                . "'Multicast and Broadcast Control/Filtering' für das WLAN prüfen. Die Steckdosen senden etwa alle 5 Sekunden.";
        }
        if (count($hints) > 0) {
            $msg .= "\n\n" . implode("\n", $hints);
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
        // Keys, die eine angelegte Steckdose bereits hat, gar nicht erst ablegen
        foreach ($this->ExistingInstances() as $id => $iid) {
            if (isset($devices[$id]) && $devices[$id]['local_key'] === (string) IPS_GetProperty($iid, 'LocalKey')) {
                $devices[$id]['local_key'] = '';
            }
        }
        $this->WriteAttributeString('CloudDevices', json_encode($devices));
        $this->UpdateFormField('CloudSecretInput', 'value', '');
        $this->UpdateFormField('Devices', 'values', json_encode($this->BuildRows()));
        echo sprintf('%d Gerät(e) aus der Tuya-Cloud geladen. Das Access Secret wurde nicht gespeichert.', count($devices));
    }

    /** Löscht alle aus der Tuya-Cloud geladenen Daten. Angelegte Steckdosen behalten ihren Local Key. */
    public function ClearCloudData()
    {
        $this->WriteAttributeString('CloudDevices', '{}');
        $this->RemoveOldSecrets();
        $this->UpdateFormField('CloudSecretInput', 'value', '');
        $this->UpdateFormField('Devices', 'values', json_encode($this->BuildRows()));
        echo 'Cloud-Daten gelöscht. Angelegte Steckdosen behalten ihren Local Key.';
    }

    /** Legt alle angehakten Steckdosen an (bzw. aktualisiert vorhandene). */
    public function CreateSelected(string $RowsJSON)
    {
        $rows = json_decode($RowsJSON, true) ?: [];
        $created = 0;
        $updated = 0;
        $skipped = [];
        $existing = $this->ExistingInstances();
        $cloud = json_decode($this->ReadAttributeString('CloudDevices'), true) ?: [];
        foreach ($rows as $row) {
            if (empty($row['selected'])) {
                continue;
            }
            $id = trim((string) ($row['deviceId'] ?? ''));
            $newKey = trim((string) ($row['newKey'] ?? ''));
            $ip = trim((string) ($row['ip'] ?? ''));
            $name = trim((string) ($row['name'] ?? '')) ?: ('Steckdose ' . substr($id, -4));
            if ($newKey !== '' && !self::IsPlausibleKey($newKey)) {
                $skipped[] = $name . ' (neuer Local Key ungültig, er muss genau 16 Zeichen haben)';
                continue;
            }
            // Ohne neue Eingabe gilt der gespeicherte Key; die verdeckte Anzeige wird nie ausgewertet
            $key = $newKey;
            if ($key === '') {
                $key = (string) ($cloud[$id]['local_key'] ?? '');
            }
            if (strlen($key) !== 16 && isset($existing[$id])) {
                $key = (string) IPS_GetProperty($existing[$id], 'LocalKey');
            }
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
            // Der Key liegt jetzt in der Steckdose und wird hier nicht mehr gebraucht
            if (isset($cloud[$id])) {
                $cloud[$id]['local_key'] = '';
                $this->WriteAttributeString('CloudDevices', json_encode($cloud));
            }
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

    /** Übernimmt geänderte IPs erst nach geprüfter Verbindung. Liefert Hinweise für den Benutzer. */
    private function UpdateIPsOfExistingInstances(array $found): array
    {
        $hints = [];
        foreach ($this->ExistingInstances() as $id => $iid) {
            $ip = $found[$id]['ip'] ?? '';
            $oldIp = trim((string) IPS_GetProperty($iid, 'Host'));
            if ($ip === '' || $ip === $oldIp) {
                continue;
            }
            $name = IPS_GetName($iid);
            if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                $hint = sprintf('%s: ungültige IP-Adresse gemeldet, bisherige IP %s bleibt.', $name, $oldIp);
            } elseif (!$this->VerifyDeviceAt((string) $id, $iid, $ip, (string) IPS_GetProperty($iid, 'LocalKey'))) {
                $hint = sprintf('%s: neue IP %s gemeldet, aber die Prüfung mit dem gespeicherten Local Key ist fehlgeschlagen. Bisherige IP %s bleibt.', $name, $ip, $oldIp);
            } else {
                IPS_SetProperty($iid, 'Host', $ip);
                IPS_ApplyChanges($iid);
                $this->SendDebug('IP', sprintf('%s: neue IP %s geprüft und übernommen', $name, $ip), 0);
                $hints[] = sprintf('%s: neue IP %s geprüft und übernommen.', $name, $ip);
                continue;
            }
            $this->SendDebug('IP', $hint, 0);
            $this->LogMessage($hint, KL_WARNING);
            $hints[] = $hint;
        }
        return $hints;
    }

    /** Prüft, ob unter der IP ein Gerät antwortet, das den gespeicherten Local Key kennt (schaltet nichts). */
    private function VerifyDeviceAt(string $id, int $iid, string $ip, string $key): bool
    {
        $version = (string) IPS_GetProperty($iid, 'Version');
        foreach ($version === 'auto' ? ['3.3', '3.4', '3.5'] : [$version] as $v) {
            try {
                if ((new TuyaLocalDevice($id, $key, $ip, $v, 2.0))->verifyKey()) {
                    return true;
                }
            } catch (TuyaLocalException $e) {
                $this->SendDebug('IP-Prüfung (' . $v . ')', $e->getMessage(), 0);
                if ($e->getCode() === TuyaLocalException::UNREACHABLE) {
                    break;
                }
            }
        }
        return false;
    }

    /** Entfernt das von Version <= 1.3 gespeicherte Access Secret und nicht mehr benötigte Keys. */
    private function RemoveOldSecrets(): void
    {
        if (!$this->ReadAttributeBoolean('OldCloudKeysRemoved')) {
            $cloud = json_decode($this->ReadAttributeString('CloudDevices'), true) ?: [];
            foreach ($this->ExistingInstances() as $id => $iid) {
                if (isset($cloud[$id]) && strlen((string) IPS_GetProperty($iid, 'LocalKey')) === 16) {
                    $cloud[$id]['local_key'] = '';
                }
            }
            $this->WriteAttributeString('CloudDevices', json_encode($cloud));
            $this->WriteAttributeBoolean('OldCloudKeysRemoved', true);
        }
        if ($this->ReadPropertyString('CloudAccessSecret') !== '') {
            IPS_SetProperty($this->InstanceID, 'CloudAccessSecret', '');
            IPS_ApplyChanges($this->InstanceID);
        }
    }

    private static function IsPlausibleKey(string $key): bool
    {
        // 16 druckbare Zeichen, keine Platzhalter wie "****************"
        return preg_match('/^[\x21-\x7e]{16}$/D', $key) === 1 && count(array_unique(str_split($key))) > 1;
    }

    private static function MaskKey(string $key): string
    {
        return strlen($key) === 16 ? 'vorhanden (…' . substr($key, -3) . ')' : 'fehlt';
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
            $keyHint = '';
            if ($iid) {
                // Bei angelegten Dosen gilt die geprüfte IP aus der Instanz, nicht die zuletzt gemeldete
                $ip = (string) IPS_GetProperty($iid, 'Host') ?: $ip;
                $storedKey = (string) IPS_GetProperty($iid, 'LocalKey');
                if (strlen($key) === 16 && $key !== $storedKey) {
                    $keyHint = ', neuer Key geladen';
                }
                $key = $storedKey;
                $name = $name ?: IPS_GetName($iid);
            }
            $status = $iid ? sprintf('angelegt (#%d)', $iid) . $keyHint : ($ip === '' ? 'nicht im Netz gefunden' : (strlen($key) === 16 ? 'bereit' : 'Local Key fehlt'));
            $rows[] = [
                'selected'   => false,
                'name'       => $name !== '' ? $name : ('Steckdose ' . substr($id, -4)),
                'deviceId'   => $id,
                'ip'         => $ip,
                'version'    => $version,
                'keyStatus'  => self::MaskKey($key),
                'newKey'     => '',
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
