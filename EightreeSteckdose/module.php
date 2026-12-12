<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/TuyaLocal.php';

class EightreeSteckdose extends IPSModule
{
    private const ARCHIVE_GUID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const STATUS_CONFIG = 201;
    private const STATUS_UNREACHABLE = 202;
    private const STATUS_BAD_KEY = 203;

    public function Create()
    {
        parent::Create();

        // Verbindung
        $this->RegisterPropertyString('DeviceID', '');
        $this->RegisterPropertyString('LocalKey', '');
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('Version', 'auto');
        $this->RegisterPropertyInteger('UpdateInterval', 15);

        // Datenpunkte (Standard für Tuya-Steckdosen)
        $this->RegisterPropertyInteger('SwitchDP', 1);
        $this->RegisterPropertyBoolean('EnergyEnabled', true);
        $this->RegisterPropertyInteger('PowerDP', 19);
        $this->RegisterPropertyInteger('PowerDivisor', 10);
        $this->RegisterPropertyInteger('CurrentDP', 18);
        $this->RegisterPropertyInteger('CurrentDivisor', 1000);
        $this->RegisterPropertyInteger('VoltageDP', 20);
        $this->RegisterPropertyInteger('VoltageDivisor', 10);
        $this->RegisterPropertyBoolean('ArchiveLogging', true);

        // Zeitplan
        $this->RegisterPropertyBoolean('ScheduleEnabled', true);
        $this->RegisterPropertyString('ScheduleOnTime', '{"hour":7,"minute":0,"second":0}');
        $this->RegisterPropertyString('ScheduleOffTime', '{"hour":22,"minute":0,"second":0}');

        // Abwesenheit
        $this->RegisterPropertyInteger('PresenceVariable', 0);
        $this->RegisterPropertyBoolean('PresenceInverted', false);

        $this->RegisterAttributeString('DetectedVersion', '');
        $this->RegisterAttributeBoolean('IsAbsent', false);
        $this->RegisterAttributeInteger('StateBeforeAbsence', -1);
        $this->RegisterAttributeInteger('RegisteredPresenceVariable', 0);
        $this->RegisterAttributeBoolean('HasEnergy', false);
        $this->RegisterAttributeFloat('LastPowerTime', 0.0);

        $this->RegisterVariableBoolean('STATE', 'Status', '~Switch', 1);
        $this->EnableAction('STATE');

        $this->RegisterTimer('Update', 0, 'ETS_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('AutoOff', 0, 'ETS_AutoOff($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->WriteAttributeString('DetectedVersion', '');

        $this->MaintainVariable('SCHEDULE_ACTIVE', 'Zeitplan aktiv', VARIABLETYPE_BOOLEAN, '~Switch', 2, $this->ReadPropertyBoolean('ScheduleEnabled'));
        if ($this->ReadPropertyBoolean('ScheduleEnabled')) {
            $this->EnableAction('SCHEDULE_ACTIVE');
            $this->EnsureSchedule(false);
        }

        $this->MaintainEnergyVariables($this->ReadAttributeBoolean('HasEnergy'));
        $this->SetupAbsence();

        $deviceId = trim($this->ReadPropertyString('DeviceID'));
        $key = $this->ReadPropertyString('LocalKey');
        $host = trim($this->ReadPropertyString('Host'));
        if ($deviceId === '' && $key === '' && $host === '') {
            $this->SetTimerInterval('Update', 0);
            $this->SetStatus(IS_INACTIVE);
            return;
        }
        if ($deviceId === '' || strlen($key) !== 16 || $host === '') {
            $this->SetTimerInterval('Update', 0);
            $this->SetStatus(self::STATUS_CONFIG);
            return;
        }
        $this->SetSummary($host);
        $this->SetTimerInterval('Update', max(5, $this->ReadPropertyInteger('UpdateInterval')) * 1000);
        $this->SetStatus(IS_ACTIVE);

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->Update();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'STATE':
                $this->SetState((bool) $Value);
                break;
            case 'SCHEDULE_ACTIVE':
                $this->SetScheduleActive((bool) $Value);
                break;
            case 'ABSENCE_MODE':
                $this->SetValue('ABSENCE_MODE', (int) $Value);
                if ($this->ReadAttributeBoolean('IsAbsent')) {
                    $this->ApplyAbsenceMode();
                }
                break;
            default:
                throw new Exception('Ungültiger Ident: ' . $Ident);
        }
    }

    // ----------------------------------------------------------------------
    // Öffentliche Funktionen (ETS_...)
    // ----------------------------------------------------------------------

    /** Schaltet die Steckdose ein (true) oder aus (false). */
    public function SetState(bool $State): bool
    {
        $dp = (string) $this->ReadPropertyInteger('SwitchDP');
        $result = $this->Communicate(function (TuyaLocalDevice $dev) use ($dp, $State) {
            return $dev->setDps([$dp => $State]);
        });
        if ($result === null) {
            return false;
        }
        if (!$State) {
            $this->SetTimerInterval('AutoOff', 0);
        }
        $this->SetValue('STATE', array_key_exists($dp, $result) ? (bool) $result[$dp] : $State);
        if (count($result) > 1) {
            $this->ProcessDps($result);
        }
        return true;
    }

    /**
     * Wird vom Wochenplan aufgerufen. Während der Abwesenheit wird der Plan ignoriert,
     * sofern für diese Dose "Ein" oder "Aus" bei Abwesenheit gewählt ist.
     */
    public function ScheduleSwitch(bool $State): bool
    {
        if ($this->ReadAttributeBoolean('IsAbsent') && $this->GetValue('ABSENCE_MODE') !== 0) {
            $this->SendDebug('Zeitplan', 'Abwesend - Schaltbefehl des Wochenplans ignoriert', 0);
            // Nach Rückkehr soll der zuletzt geplante Zustand gelten
            $this->WriteAttributeInteger('StateBeforeAbsence', $State ? 1 : 0);
            return false;
        }
        return $this->SetState($State);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === VM_UPDATE && $SenderID === $this->ReadPropertyInteger('PresenceVariable')) {
            $this->CheckPresence();
        }
    }

    public function Toggle(): bool
    {
        return $this->SetState(!$this->GetValue('STATE'));
    }

    /** Schaltet für die angegebene Anzahl Minuten ein, danach automatisch aus. */
    public function SwitchOnFor(int $Minutes): bool
    {
        if (!$this->SetState(true)) {
            return false;
        }
        $this->SetTimerInterval('AutoOff', max(1, $Minutes) * 60 * 1000);
        return true;
    }

    public function AutoOff()
    {
        $this->SetTimerInterval('AutoOff', 0);
        $this->SetState(false);
    }

    /** Liest den aktuellen Zustand (und ggf. Messwerte) vom Gerät. */
    public function Update(): bool
    {
        $result = $this->Communicate(function (TuyaLocalDevice $dev) {
            return $dev->getStatus();
        });
        if ($result === null) {
            return false;
        }
        $this->ProcessDps($result);
        return true;
    }

    /** Legt den Wochenplan neu mit den Standardzeiten aus der Konfiguration an. */
    public function ResetSchedule()
    {
        $this->EnsureSchedule(true);
        echo 'Wochenplan wurde neu angelegt.';
    }

    /** Verbindungstest aus dem Formular. */
    public function TestConnection()
    {
        $result = $this->Communicate(function (TuyaLocalDevice $dev) {
            return $dev->getStatus();
        });
        if ($result === null) {
            echo 'Fehler: Gerät nicht erreichbar oder Local Key/Version falsch. Details im Debug-Fenster.';
            return;
        }
        $this->ProcessDps($result);
        echo 'Verbindung OK (Protokoll ' . $this->CurrentVersion() . "). Datenpunkte:\n" . json_encode($result);
    }

    // ----------------------------------------------------------------------
    // Kommunikation
    // ----------------------------------------------------------------------

    private function CurrentVersion(): string
    {
        $v = $this->ReadPropertyString('Version');
        if ($v !== 'auto') {
            return $v;
        }
        $d = $this->ReadAttributeString('DetectedVersion');
        return $d !== '' ? $d : 'auto';
    }

    private function Communicate(callable $action): ?array
    {
        $deviceId = trim($this->ReadPropertyString('DeviceID'));
        $key = $this->ReadPropertyString('LocalKey');
        $host = trim($this->ReadPropertyString('Host'));
        if ($deviceId === '' || strlen($key) !== 16 || $host === '') {
            $this->SetStatus(self::STATUS_CONFIG);
            return null;
        }

        $sem = 'ETS_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 10000)) {
            $this->SendDebug('Fehler', 'Gerät ist beschäftigt (Semaphore).', 0);
            return null;
        }
        try {
            $version = $this->CurrentVersion();
            $candidates = $version === 'auto' ? ['3.3', '3.4', '3.5', '3.1'] : [$version];
            $lastError = null;
            foreach ($candidates as $v) {
                $logger = function (string $tag, string $msg) use ($v) {
                    $this->SendDebug($tag . ' (' . $v . ')', $msg, 0);
                };
                try {
                    $dev = new TuyaLocalDevice($deviceId, $key, $host, $v, count($candidates) > 1 ? 2.0 : 3.0, $logger);
                    $result = $action($dev);
                    if ($version === 'auto') {
                        $this->WriteAttributeString('DetectedVersion', $v);
                        $this->SendDebug('Info', 'Protokollversion erkannt: ' . $v, 0);
                    }
                    if ($this->GetStatus() !== IS_ACTIVE) {
                        $this->SetStatus(IS_ACTIVE);
                    }
                    return $result;
                } catch (TuyaLocalException $e) {
                    $lastError = $e;
                    $this->SendDebug('Fehler (' . $v . ')', $e->getMessage(), 0);
                    if ($e->getCode() === TuyaLocalException::UNREACHABLE) {
                        break; // andere Versionen bringen nichts
                    }
                }
            }
            $status = ($lastError && $lastError->getCode() === TuyaLocalException::UNREACHABLE) ? self::STATUS_UNREACHABLE : self::STATUS_BAD_KEY;
            if ($this->GetStatus() !== $status) {
                $this->SetStatus($status);
                $this->LogMessage(($lastError ? $lastError->getMessage() : 'Unbekannter Fehler'), KL_WARNING);
            }
            return null;
        } finally {
            IPS_SemaphoreLeave($sem);
        }
    }

    // ----------------------------------------------------------------------
    // Messwerte
    // ----------------------------------------------------------------------

    private function ProcessDps(array $dps): void
    {
        $this->SendDebug('Datenpunkte', json_encode($dps), 0);
        $switchDP = (string) $this->ReadPropertyInteger('SwitchDP');
        if (array_key_exists($switchDP, $dps)) {
            $this->SetValue('STATE', (bool) $dps[$switchDP]);
        }

        if (!$this->ReadPropertyBoolean('EnergyEnabled')) {
            return;
        }
        $powerDP = (string) $this->ReadPropertyInteger('PowerDP');
        if (!array_key_exists($powerDP, $dps) || !is_numeric($dps[$powerDP])) {
            return;
        }
        if (!$this->ReadAttributeBoolean('HasEnergy')) {
            $this->WriteAttributeBoolean('HasEnergy', true);
            $this->MaintainEnergyVariables(true);
        }

        $power = $dps[$powerDP] / max(1, $this->ReadPropertyInteger('PowerDivisor'));
        $this->SetValue('POWER', $power);

        $currentDP = (string) $this->ReadPropertyInteger('CurrentDP');
        if (array_key_exists($currentDP, $dps) && is_numeric($dps[$currentDP])) {
            $this->SetValue('CURRENT', $dps[$currentDP] / max(1, $this->ReadPropertyInteger('CurrentDivisor')));
        }
        $voltageDP = (string) $this->ReadPropertyInteger('VoltageDP');
        if (array_key_exists($voltageDP, $dps) && is_numeric($dps[$voltageDP])) {
            $this->SetValue('VOLTAGE', $dps[$voltageDP] / max(1, $this->ReadPropertyInteger('VoltageDivisor')));
        }

        // Energie (kWh) durch Aufsummieren der Leistung über die Zeit
        $now = microtime(true);
        $last = $this->ReadAttributeFloat('LastPowerTime');
        $maxGap = max(5, $this->ReadPropertyInteger('UpdateInterval')) * 3;
        if ($last > 0 && ($now - $last) > 0 && ($now - $last) <= $maxGap) {
            $lastPower = (float) $this->GetBuffer('LastPower');
            $kwh = (($lastPower + $power) / 2) * ($now - $last) / 3600 / 1000;
            $this->SetValue('ENERGY', $this->GetValue('ENERGY') + $kwh);
        }
        $this->WriteAttributeFloat('LastPowerTime', $now);
        $this->SetBuffer('LastPower', (string) $power);
    }

    private function MaintainEnergyVariables(bool $keep): void
    {
        $keep = $keep && $this->ReadPropertyBoolean('EnergyEnabled');
        $this->MaintainVariable('POWER', 'Leistung', VARIABLETYPE_FLOAT, '~Watt.3680', 10, $keep);
        $this->MaintainVariable('ENERGY', 'Verbrauch', VARIABLETYPE_FLOAT, '~Electricity', 11, $keep);
        $this->MaintainVariable('CURRENT', 'Strom', VARIABLETYPE_FLOAT, '~Ampere', 12, $keep);
        $this->MaintainVariable('VOLTAGE', 'Spannung', VARIABLETYPE_FLOAT, '~Volt', 13, $keep);
        if ($keep && $this->ReadPropertyBoolean('ArchiveLogging')) {
            $this->EnableArchiveLogging();
        }
    }

    private function EnableArchiveLogging(): void
    {
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        if (count($archives) === 0 || !function_exists('AC_SetLoggingStatus')) {
            return;
        }
        $archiveID = $archives[0];
        $changed = false;
        // Ident => Aggregation (0 = Standard, 1 = Zähler)
        foreach (['POWER' => 0, 'ENERGY' => 1, 'CURRENT' => 0, 'VOLTAGE' => 0] as $ident => $aggregation) {
            $vid = @$this->GetIDForIdent($ident);
            if (!$vid) {
                continue;
            }
            if (!AC_GetLoggingStatus($archiveID, $vid)) {
                AC_SetLoggingStatus($archiveID, $vid, true);
                AC_SetAggregationType($archiveID, $vid, $aggregation);
                $changed = true;
            }
        }
        if ($changed) {
            IPS_ApplyChanges($archiveID);
        }
    }

    // ----------------------------------------------------------------------
    // Abwesenheit
    // ----------------------------------------------------------------------

    private function SetupAbsence(): void
    {
        if (!IPS_VariableProfileExists('ETS.AbsenceMode')) {
            IPS_CreateVariableProfile('ETS.AbsenceMode', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('ETS.AbsenceMode', 'Plug');
            IPS_SetVariableProfileAssociation('ETS.AbsenceMode', 0, 'unverändert', '', -1);
            IPS_SetVariableProfileAssociation('ETS.AbsenceMode', 1, 'ausschalten', '', 0x808080);
            IPS_SetVariableProfileAssociation('ETS.AbsenceMode', 2, 'einschalten', '', 0x2ECC40);
        }
        $this->RegisterVariableInteger('ABSENCE_MODE', 'Bei Abwesenheit', 'ETS.AbsenceMode', 4);
        $this->EnableAction('ABSENCE_MODE');

        $old = $this->ReadAttributeInteger('RegisteredPresenceVariable');
        if ($old > 0) {
            $this->UnregisterMessage($old, VM_UPDATE);
            $this->UnregisterReference($old);
        }
        $vid = $this->ReadPropertyInteger('PresenceVariable');
        if ($vid > 0 && IPS_VariableExists($vid)) {
            $this->RegisterMessage($vid, VM_UPDATE);
            $this->RegisterReference($vid);
            $this->WriteAttributeInteger('RegisteredPresenceVariable', $vid);
            if (IPS_GetKernelRunlevel() === KR_READY) {
                $this->CheckPresence();
            }
        } else {
            $this->WriteAttributeInteger('RegisteredPresenceVariable', 0);
        }
    }

    private function CheckPresence(): void
    {
        $vid = $this->ReadPropertyInteger('PresenceVariable');
        if ($vid <= 0 || !IPS_VariableExists($vid)) {
            return;
        }
        // Standard: Variable true = anwesend. Invertiert: true = abwesend.
        $absent = !((bool) GetValue($vid));
        if ($this->ReadPropertyBoolean('PresenceInverted')) {
            $absent = !$absent;
        }
        if ($absent === $this->ReadAttributeBoolean('IsAbsent')) {
            return;
        }
        $this->WriteAttributeBoolean('IsAbsent', $absent);
        if ($absent) {
            $this->SendDebug('Abwesenheit', 'Abwesend', 0);
            $this->WriteAttributeInteger('StateBeforeAbsence', $this->GetValue('STATE') ? 1 : 0);
            $this->ApplyAbsenceMode();
        } else {
            $this->SendDebug('Abwesenheit', 'Wieder anwesend', 0);
            $before = $this->ReadAttributeInteger('StateBeforeAbsence');
            if ($this->GetValue('ABSENCE_MODE') !== 0 && $before >= 0) {
                $this->SetState($before === 1);
            }
            $this->WriteAttributeInteger('StateBeforeAbsence', -1);
        }
    }

    private function ApplyAbsenceMode(): void
    {
        switch ($this->GetValue('ABSENCE_MODE')) {
            case 1:
                $this->SetState(false);
                break;
            case 2:
                $this->SetState(true);
                break;
        }
    }

    // ----------------------------------------------------------------------
    // Wochenplan
    // ----------------------------------------------------------------------

    private function EnsureSchedule(bool $reset): void
    {
        $eid = @IPS_GetObjectIDByIdent('Schedule', $this->InstanceID);
        if ($eid && !$reset) {
            return;
        }
        $active = false;
        if ($eid) {
            $active = IPS_GetEvent($eid)['EventActive'];
            IPS_DeleteEvent($eid);
        }
        $eid = IPS_CreateEvent(2); // Wochenplan
        IPS_SetParent($eid, $this->InstanceID);
        IPS_SetIdent($eid, 'Schedule');
        IPS_SetName($eid, 'Wochenplan');
        IPS_SetPosition($eid, 3);
        IPS_SetEventScheduleAction($eid, 1, 'Aus', 0x808080, 'ETS_ScheduleSwitch(' . $this->InstanceID . ', false);');
        IPS_SetEventScheduleAction($eid, 2, 'An', 0x2ECC40, 'ETS_ScheduleSwitch(' . $this->InstanceID . ', true);');
        IPS_SetEventScheduleGroup($eid, 0, 127); // Mo-So

        $on = json_decode($this->ReadPropertyString('ScheduleOnTime'), true) ?: ['hour' => 7, 'minute' => 0, 'second' => 0];
        $off = json_decode($this->ReadPropertyString('ScheduleOffTime'), true) ?: ['hour' => 22, 'minute' => 0, 'second' => 0];
        $points = [
            [0, 0, 0, 1],
            [(int) $on['hour'], (int) $on['minute'], (int) ($on['second'] ?? 0), 2],
            [(int) $off['hour'], (int) $off['minute'], (int) ($off['second'] ?? 0), 1],
        ];
        usort($points, function ($a, $b) {
            return ($a[0] * 3600 + $a[1] * 60 + $a[2]) <=> ($b[0] * 3600 + $b[1] * 60 + $b[2]);
        });
        $seen = [];
        $pid = 0;
        foreach ($points as $p) {
            $k = sprintf('%02d%02d%02d', $p[0], $p[1], $p[2]);
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            IPS_SetEventScheduleGroupPoint($eid, 0, $pid++, $p[0], $p[1], $p[2], $p[3]);
        }
        IPS_SetEventActive($eid, $active);
        if (@$this->GetIDForIdent('SCHEDULE_ACTIVE')) {
            $this->SetValue('SCHEDULE_ACTIVE', $active);
        }
    }

    private function SetScheduleActive(bool $active): void
    {
        $this->EnsureSchedule(false);
        $eid = @IPS_GetObjectIDByIdent('Schedule', $this->InstanceID);
        if ($eid) {
            IPS_SetEventActive($eid, $active);
        }
        $this->SetValue('SCHEDULE_ACTIVE', $active);
    }
}
