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

        // Dämmerungsschaltung
        $this->RegisterPropertyInteger('AstroOnOffset', 0);
        $this->RegisterPropertyInteger('AstroOffMode', 0); // 0 = Sonnenaufgang, 1 = feste Uhrzeit
        $this->RegisterPropertyInteger('AstroOffOffset', 0);
        $this->RegisterPropertyString('AstroOffTime', '{"hour":23,"minute":0,"second":0}');
        $this->RegisterPropertyFloat('Latitude', 0.0);
        $this->RegisterPropertyFloat('Longitude', 0.0);

        // Schaltprotokoll
        $this->RegisterPropertyInteger('LogEntries', 30);
        $this->RegisterPropertyBoolean('LogToMessages', false);

        // Abwesenheit
        $this->RegisterPropertyInteger('PresenceVariable', 0);
        $this->RegisterPropertyBoolean('PresenceInverted', false);

        $this->RegisterAttributeString('DetectedVersion', '');
        $this->RegisterAttributeBoolean('IsAbsent', false);
        $this->RegisterAttributeInteger('AstroNextAction', -1);
        $this->RegisterAttributeBoolean('StateKnown', false);
        $this->RegisterAttributeString('Log', '[]');
        $this->RegisterAttributeInteger('StateBeforeAbsence', -1);
        $this->RegisterAttributeInteger('RegisteredPresenceVariable', 0);
        $this->RegisterAttributeBoolean('HasEnergy', false);
        $this->RegisterAttributeFloat('LastPowerTime', 0.0);
        $this->RegisterAttributeInteger('OnSince', 0);
        $this->RegisterAttributeFloat('OnEnergy', -1.0);

        $this->RegisterVariableBoolean('STATE', 'Status', '~Switch', 1);
        $this->EnableAction('STATE');

        $this->RegisterTimer('Update', 0, 'ETS_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('AutoOff', 0, 'ETS_AutoOff($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Astro', 0, 'ETS_AstroTimer($_IPS[\'TARGET\']);');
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
        $this->RegisterVariableBoolean('ASTRO_ACTIVE', 'Dämmerungsschaltung aktiv', '~Switch', 5);
        $this->EnableAction('ASTRO_ACTIVE');
        $this->RegisterVariableString('ASTRO_NEXT', 'Nächste Dämmerungsschaltung', '', 6);
        $this->RegisterVariableString('LOG', 'Schaltprotokoll', '~HTMLBox', 20);
        $this->RenderLog();
        if ($this->ReadPropertyBoolean('ArchiveLogging')) {
            $this->EnableArchiveLogging();
        }
        $this->ScheduleAstroTimer();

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
                $this->DoSwitch((bool) $Value, 'Visualisierung');
                break;
            case 'SCHEDULE_ACTIVE':
                $this->SetScheduleActive((bool) $Value);
                break;
            case 'ASTRO_ACTIVE':
                $this->SetValue('ASTRO_ACTIVE', (bool) $Value);
                $this->ScheduleAstroTimer();
                if ($Value) {
                    // sofort den aktuell passenden Zustand herstellen (nachts an, tagsüber aus)
                    $current = $this->AstroCurrentState();
                    if ($current !== null) {
                        $this->PlannedSwitch($current, 'Dämmerung (aktiviert)');
                    }
                }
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
        return $this->DoSwitch($State, 'Skript/Konsole');
    }

    private function DoSwitch(bool $State, string $Source): bool
    {
        $dp = (string) $this->ReadPropertyInteger('SwitchDP');
        $result = $this->Communicate(function (TuyaLocalDevice $dev) use ($dp, $State) {
            return $dev->setDps([$dp => $State]);
        });
        if ($result === null) {
            $this->AddLog($State, $Source, false);
            return false;
        }
        if (!$State) {
            $this->SetTimerInterval('AutoOff', 0);
        }
        $this->SetValue('STATE', array_key_exists($dp, $result) ? (bool) $result[$dp] : $State);
        if (count($result) > 1) {
            $this->ProcessDps($result);
        }
        $this->AddLog($State, $Source, true);
        return true;
    }

    /**
     * Wird vom Wochenplan aufgerufen. Während der Abwesenheit wird der Plan ignoriert,
     * sofern für diese Dose "Ein" oder "Aus" bei Abwesenheit gewählt ist.
     */
    public function ScheduleSwitch(bool $State): bool
    {
        return $this->PlannedSwitch($State, 'Wochenplan');
    }

    private function PlannedSwitch(bool $State, string $Source): bool
    {
        if ($this->ReadAttributeBoolean('IsAbsent') && $this->GetValue('ABSENCE_MODE') !== 0) {
            $this->SendDebug('Zeitplan', 'Abwesend - Schaltbefehl ignoriert (' . $Source . ')', 0);
            $this->AddLogText(($State ? 'Ein' : 'Aus') . ' ignoriert', $Source . ' (abwesend)');
            // Nach Rückkehr soll der zuletzt geplante Zustand gelten
            $this->WriteAttributeInteger('StateBeforeAbsence', $State ? 1 : 0);
            return false;
        }
        return $this->DoSwitch($State, $Source);
    }

    /** Wird vom Timer der Dämmerungsschaltung aufgerufen. */
    public function AstroTimer()
    {
        $action = $this->ReadAttributeInteger('AstroNextAction');
        if ($this->GetValue('ASTRO_ACTIVE') && $action >= 0) {
            $this->SendDebug('Dämmerung', $action === 1 ? 'Einschalten' : 'Ausschalten', 0);
            $this->PlannedSwitch($action === 1, 'Dämmerung');
        }
        $this->ScheduleAstroTimer();
    }

    /** Zeigt die nächsten Schaltzeiten der Dämmerungsschaltung (für den Test-Button). */
    public function ShowAstroTimes()
    {
        $events = $this->AstroEvents(time() - 60, 3);
        if (count($events) === 0) {
            echo 'Kein Standort bekannt. Bitte Standort im Location Control oder hier Breiten-/Längengrad eintragen.';
            return;
        }
        $out = [];
        foreach ($events as $e) {
            $out[] = date('d.m. H:i', $e[0]) . ' ' . ($e[1] === 1 ? 'EIN' : 'AUS');
        }
        echo "Nächste Schaltzeiten:\n" . implode("\n", $out);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === VM_UPDATE && $SenderID === $this->ReadPropertyInteger('PresenceVariable')) {
            $this->CheckPresence();
        }
    }

    public function Toggle(): bool
    {
        return $this->DoSwitch(!$this->GetValue('STATE'), 'Umschalten');
    }

    /** Schaltet für die angegebene Anzahl Minuten ein, danach automatisch aus. */
    public function SwitchOnFor(int $Minutes): bool
    {
        if (!$this->DoSwitch(true, sprintf('Ein für %d Min.', $Minutes))) {
            return false;
        }
        $this->SetTimerInterval('AutoOff', max(1, $Minutes) * 60 * 1000);
        return true;
    }

    public function AutoOff()
    {
        $this->SetTimerInterval('AutoOff', 0);
        $this->DoSwitch(false, 'Ablauf Ein-Zeit');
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
            $new = (bool) $dps[$switchDP];
            if ($this->ReadAttributeBoolean('StateKnown') && $new !== $this->GetValue('STATE')) {
                $this->AddLog($new, 'extern (App/Taste an der Dose)', true);
            }
            $this->WriteAttributeBoolean('StateKnown', true);
            $this->SetValue('STATE', $new);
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
        foreach (['STATE' => 0, 'POWER' => 0, 'ENERGY' => 1, 'CURRENT' => 0, 'VOLTAGE' => 0] as $ident => $aggregation) {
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
    // Schaltprotokoll
    // ----------------------------------------------------------------------

    /** Löscht das Schaltprotokoll dieser Dose. */
    public function ClearLog()
    {
        $this->WriteAttributeString('Log', '[]');
        $this->RenderLog();
    }

    private function AddLog(bool $State, string $Source, bool $Success): void
    {
        $extra = [];
        if ($Success) {
            $energyNow = $this->CurrentEnergy();
            if ($State) {
                // Beginn der Einschaltphase merken (erneutes "Ein" bei bereits eingeschalteter Dose zählt weiter)
                if ($this->ReadAttributeInteger('OnSince') === 0) {
                    $this->WriteAttributeInteger('OnSince', time());
                    $this->WriteAttributeFloat('OnEnergy', $energyNow ?? -1.0);
                }
            } else {
                $since = $this->ReadAttributeInteger('OnSince');
                if ($since > 0) {
                    $extra['d'] = max(0, time() - $since);
                    $startEnergy = $this->ReadAttributeFloat('OnEnergy');
                    if ($energyNow !== null && $startEnergy >= 0 && $energyNow >= $startEnergy) {
                        $extra['e'] = round($energyNow - $startEnergy, 6);
                    }
                }
                $this->WriteAttributeInteger('OnSince', 0);
                $this->WriteAttributeFloat('OnEnergy', -1.0);
            }
        }
        $this->AddLogText(($State ? 'Ein' : 'Aus') . ($Success ? '' : ' – FEHLER (nicht erreichbar)'), $Source, $extra);
    }

    /** Aktueller Zählerstand (kWh) oder null, wenn die Dose keine Strommessung hat. */
    private function CurrentEnergy(): ?float
    {
        if (!$this->ReadAttributeBoolean('HasEnergy') || !$this->ReadPropertyBoolean('EnergyEnabled') || !@$this->GetIDForIdent('ENERGY')) {
            return null;
        }
        return (float) $this->GetValue('ENERGY');
    }

    private function AddLogText(string $Action, string $Source, array $Extra = []): void
    {
        $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
        array_unshift($log, array_merge(['t' => time(), 'a' => $Action, 's' => $Source], $Extra));
        $log = array_slice($log, 0, max(1, $this->ReadPropertyInteger('LogEntries')));
        $this->WriteAttributeString('Log', json_encode($log));
        $this->RenderLog();
        if ($this->ReadPropertyBoolean('LogToMessages')) {
            $info = '';
            if (isset($Extra['d'])) {
                $info .= ', Einschaltdauer ' . self::FormatDuration((int) $Extra['d']);
            }
            if (isset($Extra['e'])) {
                $info .= ', Verbrauch ' . self::FormatEnergy((float) $Extra['e']);
            }
            $this->LogMessage(sprintf('%s: %s (%s%s)', IPS_GetName($this->InstanceID), $Action, $Source, $info), KL_NOTIFY);
        }
    }

    private static function FormatDuration(int $Seconds): string
    {
        $d = intdiv($Seconds, 86400);
        $h = intdiv($Seconds % 86400, 3600);
        $m = intdiv($Seconds % 3600, 60);
        $s = $Seconds % 60;
        if ($d > 0) {
            return sprintf('%d T %d Std. %d Min.', $d, $h, $m);
        }
        if ($h > 0) {
            return sprintf('%d Std. %d Min.', $h, $m);
        }
        if ($m > 0) {
            return sprintf('%d Min. %d s', $m, $s);
        }
        return sprintf('%d s', $s);
    }

    private static function FormatEnergy(float $Kwh): string
    {
        return number_format($Kwh, 3, ',', '.') . ' kWh';
    }

    private function RenderLog(): void
    {
        if (!@$this->GetIDForIdent('LOG')) {
            return;
        }
        $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
        if (count($log) === 0) {
            $this->SetValue('LOG', '<i>Noch keine Schaltvorgänge.</i>');
            return;
        }
        // Spalte Verbrauch nur bei Dosen mit Strommessung
        $withEnergy = $this->CurrentEnergy() !== null;
        $html = '<table style="width:100%;border-collapse:collapse;font-size:90%">'
            . '<tr><th style="text-align:left">Zeit</th><th style="text-align:left">Aktion</th>'
            . '<th style="text-align:right">Einschaltdauer</th>'
            . ($withEnergy ? '<th style="text-align:right">Verbrauch</th>' : '')
            . '<th style="text-align:left;padding-left:1em">Auslöser</th></tr>';
        foreach ($log as $e) {
            $color = strpos($e['a'], 'FEHLER') !== false ? '#e74c3c' : (strpos($e['a'], 'Ein') === 0 ? '#2ecc40' : 'inherit');
            $isOff = strpos($e['a'], 'Aus') === 0 && strpos($e['a'], 'FEHLER') === false && strpos($e['a'], 'ignoriert') === false;
            $duration = isset($e['d']) ? self::FormatDuration((int) $e['d']) : ($isOff ? '–' : '');
            $energy = isset($e['e']) ? self::FormatEnergy((float) $e['e']) : ($isOff ? '–' : '');
            $html .= sprintf(
                '<tr><td>%s</td><td style="color:%s">%s</td><td style="text-align:right">%s</td>%s<td style="padding-left:1em">%s</td></tr>',
                date('d.m.Y H:i:s', $e['t']),
                $color,
                htmlspecialchars($e['a']),
                $duration,
                $withEnergy ? '<td style="text-align:right">' . $energy . '</td>' : '',
                htmlspecialchars($e['s'])
            );
        }
        $this->SetValue('LOG', $html . '</table>');
    }

    // ----------------------------------------------------------------------
    // Dämmerungsschaltung
    // ----------------------------------------------------------------------

    private function GetCoordinates(): ?array
    {
        $lat = $this->ReadPropertyFloat('Latitude');
        $lon = $this->ReadPropertyFloat('Longitude');
        if ($lat != 0.0 || $lon != 0.0) {
            return [$lat, $lon];
        }
        foreach (IPS_GetInstanceListByModuleID('{45E97A63-F870-408A-B259-2933F7EABF74}') as $lid) {
            $loc = @IPS_GetProperty($lid, 'Location');
            if (is_string($loc) && $loc !== '') {
                $j = json_decode($loc, true);
                if (isset($j['latitude'], $j['longitude'])) {
                    return [(float) $j['latitude'], (float) $j['longitude']];
                }
            }
            $la = @IPS_GetProperty($lid, 'Latitude');
            $lo = @IPS_GetProperty($lid, 'Longitude');
            if (is_numeric($la) && is_numeric($lo) && ($la != 0 || $lo != 0)) {
                return [(float) $la, (float) $lo];
            }
        }
        return null;
    }

    /** Liefert sortierte Schaltzeitpunkte [timestamp, 1=ein/0=aus] ab $from für $days Tage (beginnend am Vortag). */
    private function AstroEvents(int $from, int $days): array
    {
        $coords = $this->GetCoordinates();
        if ($coords === null) {
            return [];
        }
        $events = [];
        $offTime = json_decode($this->ReadPropertyString('AstroOffTime'), true) ?: ['hour' => 23, 'minute' => 0, 'second' => 0];
        for ($d = -1; $d <= $days; $d++) {
            $noon = mktime(12, 0, 0, (int) date('n', $from), (int) date('j', $from) + $d, (int) date('Y', $from));
            $sun = date_sun_info($noon, $coords[0], $coords[1]);
            if (is_int($sun['sunset'])) {
                $events[] = [$sun['sunset'] + $this->ReadPropertyInteger('AstroOnOffset') * 60, 1];
            }
            if ($this->ReadPropertyInteger('AstroOffMode') === 1) {
                $events[] = [mktime((int) $offTime['hour'], (int) $offTime['minute'], (int) ($offTime['second'] ?? 0), (int) date('n', $noon), (int) date('j', $noon), (int) date('Y', $noon)), 0];
            } elseif (is_int($sun['sunrise'])) {
                $events[] = [$sun['sunrise'] + $this->ReadPropertyInteger('AstroOffOffset') * 60, 0];
            }
        }
        usort($events, function ($a, $b) {
            return $a[0] <=> $b[0];
        });
        return array_values(array_filter($events, function ($e) use ($from) {
            return $e[0] > $from;
        }));
    }

    /** Zustand, den die Dämmerungsschaltung jetzt hätte (letzter vergangener Schaltpunkt). */
    private function AstroCurrentState(): ?bool
    {
        $now = time();
        $last = null;
        foreach ($this->AstroEvents($now - 2 * 86400, 3) as $e) {
            if ($e[0] <= $now) {
                $last = $e;
            }
        }
        return $last === null ? null : ($last[1] === 1);
    }

    private function ScheduleAstroTimer(): void
    {
        if (!@$this->GetIDForIdent('ASTRO_ACTIVE') || !$this->GetValue('ASTRO_ACTIVE')) {
            $this->SetTimerInterval('Astro', 0);
            $this->WriteAttributeInteger('AstroNextAction', -1);
            if (@$this->GetIDForIdent('ASTRO_NEXT')) {
                $this->SetValue('ASTRO_NEXT', 'inaktiv');
            }
            return;
        }
        $events = $this->AstroEvents(time() + 5, 2);
        if (count($events) === 0) {
            $this->SetTimerInterval('Astro', 0);
            $this->WriteAttributeInteger('AstroNextAction', -1);
            $this->SetValue('ASTRO_NEXT', 'Standort fehlt');
            return;
        }
        [$ts, $action] = $events[0];
        $this->WriteAttributeInteger('AstroNextAction', $action);
        $this->SetTimerInterval('Astro', max(1000, ($ts - time()) * 1000));
        $this->SetValue('ASTRO_NEXT', date('d.m. H:i', $ts) . ($action === 1 ? ' ein' : ' aus'));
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
                $this->DoSwitch($before === 1, 'Rückkehr');
            }
            $this->WriteAttributeInteger('StateBeforeAbsence', -1);
        }
    }

    private function ApplyAbsenceMode(): void
    {
        switch ($this->GetValue('ABSENCE_MODE')) {
            case 1:
                $this->DoSwitch(false, 'Abwesenheit');
                break;
            case 2:
                $this->DoSwitch(true, 'Abwesenheit');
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
