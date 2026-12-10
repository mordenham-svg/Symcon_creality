<?php

declare(strict_types=1);

/**
 * IP-Symcon Modul für den Creality K2 Plus.
 *
 * Kommuniziert über die lokale WebSocket-Schnittstelle des Druckers (ws://<IP>:9999),
 * die auch Creality Print verwendet. Als Parent wird automatisch ein
 * Symcon "WebSocket Client" angelegt und konfiguriert.
 */
class CrealityK2Plus extends IPSModule
{
    private const WEBSOCKET_CLIENT = '{D68FD31F-0E90-7019-F16C-1949BD3079EF}';
    private const DATA_TO_PARENT = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';

    private const STATE_IDLE = 0;
    private const STATE_PRINTING = 1;
    private const STATE_FINISHED = 2;
    private const STATE_FAILED = 3;
    private const STATE_ABORTED = 4;
    private const STATE_PAUSED = 5;

    private const CONTROL_PAUSE = 0;
    private const CONTROL_RESUME = 1;
    private const CONTROL_STOP = 2;

    /** Lüfter => G-Code-Index für M106 P<n> */
    private const FANS = [
        'ModelFan' => 0,
        'CaseFan'  => 1,
        'AuxFan'   => 2,
    ];

    public function Create()
    {
        parent::Create();

        $this->RequireParent(self::WEBSOCKET_CLIENT);

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 9999);
        $this->RegisterPropertyInteger('UpdateInterval', 10);

        $this->RegisterAttributeInteger('LastMessage', 0);
        $this->RegisterAttributeString('Buffer', '');

        $this->RegisterTimer('Update', 0, 'CK2_RequestStatus($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Watchdog', 0, 'CK2_Watchdog($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);

        $this->CreateProfiles();
        $this->CreateVariables();

        $host = trim($this->ReadPropertyString('Host'));
        if ($host === '') {
            $this->SetTimerInterval('Update', 0);
            $this->SetTimerInterval('Watchdog', 0);
            $this->SetStatus(201);
            return;
        }

        $this->SetStatus(102);
        $this->SetTimerInterval('Update', max(5, $this->ReadPropertyInteger('UpdateInterval')) * 1000);
        $this->SetTimerInterval('Watchdog', 30 * 1000);

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->RequestStatus();
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    /**
     * Konfiguriert den WebSocket Client (Parent) automatisch.
     */
    public function GetConfigurationForParent()
    {
        $host = trim($this->ReadPropertyString('Host'));
        $port = $this->ReadPropertyInteger('Port');
        return json_encode([
            'URL' => $host === '' ? '' : sprintf('ws://%s:%d', $host, $port),
        ]);
    }

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data) || !isset($data['Buffer'])) {
            return '';
        }
        $chunk = mb_convert_encoding((string) $data['Buffer'], 'ISO-8859-1', 'UTF-8');
        $this->SendDebug('Empfangen', $chunk, 0);

        $buffer = $this->ReadAttributeString('Buffer') . $chunk;
        foreach ($this->ExtractJsonObjects($buffer) as $message) {
            $this->ProcessMessage($message);
        }
        // Unvollständige Reste nicht unbegrenzt wachsen lassen
        if (strlen($buffer) > 65536) {
            $buffer = '';
        }
        $this->WriteAttributeString('Buffer', $buffer);
        return '';
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Light':
                $this->SetLight((bool) $Value);
                break;
            case 'NozzleTarget':
                $this->SetNozzleTemperature((float) $Value);
                break;
            case 'BedTarget':
                $this->SetBedTemperature((float) $Value);
                break;
            case 'ChamberTarget':
                $this->SetChamberTemperature((float) $Value);
                break;
            case 'Speed':
                $this->SetSpeed((int) $Value);
                break;
            case 'ModelFan':
            case 'CaseFan':
            case 'AuxFan':
                $this->SetFan($Ident, (int) $Value);
                break;
            case 'Control':
                switch ((int) $Value) {
                    case self::CONTROL_PAUSE:
                        $this->Pause();
                        break;
                    case self::CONTROL_RESUME:
                        $this->Resume();
                        break;
                    case self::CONTROL_STOP:
                        $this->Stop();
                        break;
                }
                break;
            default:
                throw new Exception('Ungültiger Ident: ' . $Ident);
        }
    }

    // ---------------------------------------------------------------------
    // Öffentliche Funktionen (CK2_*)
    // ---------------------------------------------------------------------

    public function RequestStatus(): bool
    {
        return $this->SendCommand('get', ['reqPrinterPara' => 1]);
    }

    public function Pause(): bool
    {
        return $this->SendCommand('set', ['pause' => 1]);
    }

    public function Resume(): bool
    {
        return $this->SendCommand('set', ['pause' => 0]);
    }

    public function Stop(): bool
    {
        return $this->SendCommand('set', ['stop' => 1]);
    }

    public function SetLight(bool $On): bool
    {
        $ok = $this->SendCommand('set', ['lightSw' => $On ? 1 : 0]);
        if ($ok) {
            $this->SetValue('Light', $On);
        }
        return $ok;
    }

    public function SetNozzleTemperature(float $Temperature): bool
    {
        return $this->SendCommand('set', ['nozzleTempControl' => (int) round($Temperature)]);
    }

    public function SetBedTemperature(float $Temperature): bool
    {
        return $this->SendCommand('set', ['bedTempControl' => ['num' => 0, 'val' => (int) round($Temperature)]]);
    }

    public function SetChamberTemperature(float $Temperature): bool
    {
        return $this->SendGCode(sprintf('M141 S%d', (int) round($Temperature)));
    }

    public function SetSpeed(int $Percent): bool
    {
        $Percent = max(10, min(300, $Percent));
        return $this->SendGCode(sprintf('M220 S%d', $Percent));
    }

    /**
     * @param string $Fan ModelFan, CaseFan oder AuxFan
     */
    public function SetFan(string $Fan, int $Percent): bool
    {
        if (!array_key_exists($Fan, self::FANS)) {
            trigger_error('Unbekannter Lüfter: ' . $Fan, E_USER_WARNING);
            return false;
        }
        $Percent = max(0, min(100, $Percent));
        $pwm = (int) round($Percent * 255 / 100);
        return $this->SendGCode(sprintf('M106 P%d S%d', self::FANS[$Fan], $pwm));
    }

    public function SendGCode(string $GCode): bool
    {
        return $this->SendCommand('set', ['gcodeCmd' => $GCode]);
    }

    /**
     * Markiert den Drucker als offline, wenn längere Zeit keine Daten kamen.
     */
    public function Watchdog(): void
    {
        $timeout = max(60, 3 * $this->ReadPropertyInteger('UpdateInterval'));
        $online = (time() - $this->ReadAttributeInteger('LastMessage')) < $timeout;
        if ($this->GetValue('Online') !== $online) {
            $this->SetValue('Online', $online);
        }
    }

    // ---------------------------------------------------------------------
    // Verarbeitung
    // ---------------------------------------------------------------------

    private function ProcessMessage($message): void
    {
        if (!is_array($message)) {
            return;
        }

        // Heartbeat des Druckers beantworten, sonst trennt er die Verbindung
        if (($message['ModeCode'] ?? '') === 'heart_beat') {
            $this->SendRaw('ok');
            return;
        }

        $this->WriteAttributeInteger('LastMessage', time());
        if (!$this->GetValue('Online')) {
            $this->SetValue('Online', true);
        }

        $floatMap = [
            'nozzleTemp'       => 'NozzleTemp',
            'targetNozzleTemp' => 'NozzleTarget',
            'bedTemp0'         => 'BedTemp',
            'targetBedTemp0'   => 'BedTarget',
            'boxTemp'          => 'ChamberTemp',
            'targetBoxTemp'    => 'ChamberTarget',
        ];
        foreach ($floatMap as $key => $ident) {
            if (isset($message[$key]) && is_numeric($message[$key])) {
                $this->UpdateValue($ident, round((float) $message[$key], 1));
            }
        }

        $intMap = [
            'printProgress'   => 'Progress',
            'layer'           => 'Layer',
            'TotalLayer'      => 'TotalLayers',
            'modelFanPct'     => 'ModelFan',
            'caseFanPct'      => 'CaseFan',
            'auxiliaryFanPct' => 'AuxFan',
            'curFeedratePct'  => 'Speed',
        ];
        foreach ($intMap as $key => $ident) {
            if (isset($message[$key]) && is_numeric($message[$key])) {
                $this->UpdateValue($ident, (int) $message[$key]);
            }
        }

        if (isset($message['state']) && is_numeric($message['state'])) {
            $this->UpdateValue('State', (int) $message['state']);
            if ((int) $message['state'] === self::STATE_FINISHED) {
                $this->UpdateValue('Progress', 100);
                $this->UpdateValue('RemainingTime', $this->FormatDuration(0));
            }
        }

        if (isset($message['lightSw'])) {
            $this->UpdateValue('Light', (int) $message['lightSw'] === 1);
        }

        if (isset($message['printFileName']) && is_string($message['printFileName'])) {
            $this->UpdateValue('FileName', basename($message['printFileName']));
        }

        if (isset($message['printJobTime']) && is_numeric($message['printJobTime'])) {
            $this->UpdateValue('PrintTime', $this->FormatDuration((int) $message['printJobTime']));
        }

        if (isset($message['printLeftTime']) && is_numeric($message['printLeftTime'])) {
            $left = (int) $message['printLeftTime'];
            $this->UpdateValue('RemainingTime', $this->FormatDuration($left));
            if ($left > 0 && $this->GetValue('State') === self::STATE_PRINTING) {
                $this->UpdateValue('EstimatedEnd', time() + $left);
            }
        }

        if (isset($message['err']) && is_array($message['err'])) {
            $this->UpdateValue('ErrorCode', (int) ($message['err']['errcode'] ?? 0));
        }

        if (isset($message['model']) && is_string($message['model'])) {
            $this->UpdateValue('Model', $message['model']);
        }
        if (isset($message['modelVersion']) && is_string($message['modelVersion'])) {
            $this->UpdateValue('Firmware', $message['modelVersion']);
        }
    }

    /**
     * Zerlegt den Puffer in vollständige JSON-Objekte. Der verbleibende Rest
     * (unvollständiges Objekt) bleibt in $buffer.
     */
    private function ExtractJsonObjects(string &$buffer): array
    {
        $result = [];

        // Heartbeat kommt teilweise als reiner Text
        $trimmed = trim($buffer);
        if ($trimmed !== '' && $trimmed[0] !== '{') {
            $start = strpos($buffer, '{');
            $buffer = $start === false ? '' : substr($buffer, $start);
        }

        $depth = 0;
        $inString = false;
        $escape = false;
        $start = -1;
        $consumed = 0;
        $len = strlen($buffer);

        for ($i = 0; $i < $len; $i++) {
            $c = $buffer[$i];
            if ($inString) {
                if ($escape) {
                    $escape = false;
                } elseif ($c === '\\') {
                    $escape = true;
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($c === '"') {
                $inString = true;
            } elseif ($c === '{') {
                if ($depth === 0) {
                    $start = $i;
                }
                $depth++;
            } elseif ($c === '}' && $depth > 0) {
                $depth--;
                if ($depth === 0 && $start >= 0) {
                    $decoded = json_decode(substr($buffer, $start, $i - $start + 1), true);
                    if (is_array($decoded)) {
                        $result[] = $decoded;
                    }
                    $consumed = $i + 1;
                    $start = -1;
                }
            }
        }

        $buffer = substr($buffer, $consumed);
        return $result;
    }

    private function SendCommand(string $method, array $params): bool
    {
        return $this->SendRaw(json_encode(['method' => $method, 'params' => $params]));
    }

    private function SendRaw(string $payload): bool
    {
        if (!$this->HasActiveParent()) {
            $this->SendDebug('Senden', 'Kein aktiver WebSocket Client', 0);
            return false;
        }
        $this->SendDebug('Senden', $payload, 0);
        try {
            $this->SendDataToParent(json_encode([
                'DataID' => self::DATA_TO_PARENT,
                'Buffer' => mb_convert_encoding($payload, 'UTF-8', 'ISO-8859-1'),
            ]));
        } catch (Exception $e) {
            $this->SendDebug('Fehler', $e->getMessage(), 0);
            return false;
        }
        return true;
    }

    private function UpdateValue(string $ident, $value): void
    {
        if (@$this->GetIDForIdent($ident) === false) {
            return;
        }
        if ($this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function FormatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '-';
        }
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        return $h > 0 ? sprintf('%d h %02d min', $h, $m) : sprintf('%d min', $m);
    }

    // ---------------------------------------------------------------------
    // Variablen & Profile
    // ---------------------------------------------------------------------

    private function CreateVariables(): void
    {
        $this->RegisterVariableBoolean('Online', 'Online', 'CK2.Online', 1);
        $this->RegisterVariableInteger('State', 'Status', 'CK2.State', 2);
        $this->RegisterVariableInteger('Control', 'Steuerung', 'CK2.Control', 3);
        $this->EnableAction('Control');
        $this->RegisterVariableString('FileName', 'Datei', '', 4);
        $this->RegisterVariableInteger('Progress', 'Fortschritt', 'CK2.Percent', 5);
        $this->RegisterVariableInteger('Layer', 'Schicht', '', 6);
        $this->RegisterVariableInteger('TotalLayers', 'Schichten gesamt', '', 7);
        $this->RegisterVariableString('PrintTime', 'Druckdauer', '', 8);
        $this->RegisterVariableString('RemainingTime', 'Restzeit', '', 9);
        $this->RegisterVariableInteger('EstimatedEnd', 'Voraussichtliches Ende', '~UnixTimestamp', 10);

        $this->RegisterVariableFloat('NozzleTemp', 'Düse', 'CK2.Temperature', 20);
        $this->RegisterVariableFloat('NozzleTarget', 'Düse Soll', 'CK2.Temperature.Nozzle', 21);
        $this->EnableAction('NozzleTarget');
        $this->RegisterVariableFloat('BedTemp', 'Druckbett', 'CK2.Temperature', 22);
        $this->RegisterVariableFloat('BedTarget', 'Druckbett Soll', 'CK2.Temperature.Bed', 23);
        $this->EnableAction('BedTarget');
        $this->RegisterVariableFloat('ChamberTemp', 'Bauraum', 'CK2.Temperature', 24);
        $this->RegisterVariableFloat('ChamberTarget', 'Bauraum Soll', 'CK2.Temperature.Chamber', 25);
        $this->EnableAction('ChamberTarget');

        $this->RegisterVariableBoolean('Light', 'Licht', '~Switch', 30);
        $this->EnableAction('Light');
        $this->RegisterVariableInteger('Speed', 'Geschwindigkeit', 'CK2.Speed', 31);
        $this->EnableAction('Speed');
        $this->RegisterVariableInteger('ModelFan', 'Bauteillüfter', 'CK2.Percent', 32);
        $this->EnableAction('ModelFan');
        $this->RegisterVariableInteger('CaseFan', 'Gehäuselüfter', 'CK2.Percent', 33);
        $this->EnableAction('CaseFan');
        $this->RegisterVariableInteger('AuxFan', 'Seitenlüfter', 'CK2.Percent', 34);
        $this->EnableAction('AuxFan');

        $this->RegisterVariableInteger('ErrorCode', 'Fehlercode', '', 40);
        $this->RegisterVariableString('Model', 'Modell', '', 41);
        $this->RegisterVariableString('Firmware', 'Firmware', '', 42);
    }

    private function CreateProfiles(): void
    {
        $this->RegisterProfile(VARIABLETYPE_BOOLEAN, 'CK2.Online', 'Network', '', '', 0, 0, 0, 0, [
            [false, 'Offline', '', 0xFF0000],
            [true, 'Online', '', 0x00AA00],
        ]);

        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'CK2.State', 'Information', '', '', 0, 5, 0, 0, [
            [self::STATE_IDLE, 'Bereit', '', -1],
            [self::STATE_PRINTING, 'Druckt', '', 0x0080FF],
            [self::STATE_FINISHED, 'Fertig', '', 0x00AA00],
            [self::STATE_FAILED, 'Fehlgeschlagen', '', 0xFF0000],
            [self::STATE_ABORTED, 'Abgebrochen', '', 0xFF8000],
            [self::STATE_PAUSED, 'Pausiert', '', 0xFFCC00],
        ]);

        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'CK2.Control', 'Execute', '', '', 0, 2, 0, 0, [
            [self::CONTROL_PAUSE, 'Pause', '', 0xFFCC00],
            [self::CONTROL_RESUME, 'Fortsetzen', '', 0x00AA00],
            [self::CONTROL_STOP, 'Abbrechen', '', 0xFF0000],
        ]);

        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'CK2.Percent', 'Intensity', '', ' %', 0, 100, 1, 0);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'CK2.Speed', 'Speedo', '', ' %', 10, 300, 10, 0);
        $this->RegisterProfile(VARIABLETYPE_FLOAT, 'CK2.Temperature', 'Temperature', '', ' °C', 0, 350, 1, 1);
        $this->RegisterProfile(VARIABLETYPE_FLOAT, 'CK2.Temperature.Nozzle', 'Temperature', '', ' °C', 0, 350, 5, 0);
        $this->RegisterProfile(VARIABLETYPE_FLOAT, 'CK2.Temperature.Bed', 'Temperature', '', ' °C', 0, 120, 5, 0);
        $this->RegisterProfile(VARIABLETYPE_FLOAT, 'CK2.Temperature.Chamber', 'Temperature', '', ' °C', 0, 60, 5, 0);
    }

    private function RegisterProfile(int $type, string $name, string $icon, string $prefix, string $suffix, float $min, float $max, float $step, int $digits, array $associations = []): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        } elseif (IPS_GetVariableProfile($name)['ProfileType'] !== $type) {
            throw new Exception('Variablenprofil ' . $name . ' hat einen falschen Typ');
        }
        IPS_SetVariableProfileIcon($name, $icon);
        IPS_SetVariableProfileText($name, $prefix, $suffix);
        if ($type !== VARIABLETYPE_BOOLEAN) {
            IPS_SetVariableProfileValues($name, $min, $max, $step);
        }
        if ($type === VARIABLETYPE_FLOAT) {
            IPS_SetVariableProfileDigits($name, $digits);
        }
        foreach ($associations as $a) {
            IPS_SetVariableProfileAssociation($name, $a[0], $a[1], $a[2], $a[3]);
        }
    }
}
