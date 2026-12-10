<?php

declare(strict_types=1);

/**
 * IP-Symcon Modul für den Creality K2 Plus – nur Auslesen.
 *
 * Liest über die lokale WebSocket-Schnittstelle des Druckers (ws://<IP>:9999):
 * Druckt er? Gibt es einen Fehler? Wie lange dauert der Druck noch?
 *
 * Das Modul verändert nichts am Drucker. Gesendet werden ausschließlich die
 * Statusabfrage und die Antwort auf den Heartbeat, die der Drucker zum
 * Halten der Verbindung erwartet.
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

    /** Variablen früherer Versionen, die entfernt werden */
    private const OBSOLETE_IDENTS = [
        'Control', 'Layer', 'TotalLayers', 'PrintTime',
        'NozzleTemp', 'NozzleTarget', 'BedTemp', 'BedTarget', 'ChamberTemp', 'ChamberTarget',
        'Light', 'Speed', 'ModelFan', 'CaseFan', 'AuxFan', 'Model', 'Firmware',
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

        foreach (self::OBSOLETE_IDENTS as $ident) {
            $this->UnregisterVariable($ident);
        }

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
        if (strlen($buffer) > 65536) {
            $buffer = '';
        }
        $this->WriteAttributeString('Buffer', $buffer);
        return '';
    }

    // ---------------------------------------------------------------------
    // Öffentliche Funktionen (CK2_*)
    // ---------------------------------------------------------------------

    /**
     * Fordert den aktuellen Status beim Drucker an (reine Leseanfrage).
     */
    public function RequestStatus(): bool
    {
        return $this->SendRaw(json_encode(['method' => 'get', 'params' => ['reqPrinterPara' => 1]]));
    }

    /**
     * Markiert den Drucker als offline, wenn längere Zeit keine Daten kamen.
     */
    public function Watchdog(): void
    {
        $timeout = max(60, 3 * $this->ReadPropertyInteger('UpdateInterval'));
        $online = (time() - $this->ReadAttributeInteger('LastMessage')) < $timeout;
        $this->UpdateValue('Online', $online);
    }

    // ---------------------------------------------------------------------
    // Verarbeitung
    // ---------------------------------------------------------------------

    private function ProcessMessage(array $message): void
    {
        // Heartbeat beantworten, sonst trennt der Drucker die Verbindung
        if (($message['ModeCode'] ?? '') === 'heart_beat') {
            $this->SendRaw('ok');
            return;
        }

        $this->WriteAttributeInteger('LastMessage', time());
        $this->UpdateValue('Online', true);

        if (isset($message['state']) && is_numeric($message['state'])) {
            $state = (int) $message['state'];
            $this->UpdateValue('State', $state);
            $this->UpdateValue('Printing', $state === self::STATE_PRINTING);
            if ($state !== self::STATE_PRINTING && $state !== self::STATE_PAUSED) {
                $this->UpdateValue('RemainingTime', 0);
                $this->UpdateValue('EstimatedEnd', 0);
            }
            if ($state === self::STATE_FINISHED) {
                $this->UpdateValue('Progress', 100);
            }
        }

        if (isset($message['err']) && is_array($message['err'])) {
            $this->UpdateValue('ErrorCode', (int) ($message['err']['errcode'] ?? 0));
        }
        $this->UpdateValue('Error', $this->GetValue('ErrorCode') !== 0 || $this->GetValue('State') === self::STATE_FAILED);

        if (isset($message['printProgress']) && is_numeric($message['printProgress'])) {
            $this->UpdateValue('Progress', (int) $message['printProgress']);
        }

        if (isset($message['printFileName']) && is_string($message['printFileName'])) {
            $this->UpdateValue('FileName', basename($message['printFileName']));
        }

        $active = in_array($this->GetValue('State'), [self::STATE_PRINTING, self::STATE_PAUSED], true);
        if (isset($message['printLeftTime']) && is_numeric($message['printLeftTime']) && $active) {
            $left = max(0, (int) $message['printLeftTime']);
            $this->UpdateValue('RemainingTime', (int) ceil($left / 60));
            $this->UpdateValue('EstimatedEnd', $left > 0 ? time() + $left : 0);
        }
    }

    /**
     * Zerlegt den Puffer in vollständige JSON-Objekte. Der unvollständige Rest bleibt in $buffer.
     */
    private function ExtractJsonObjects(string &$buffer): array
    {
        $result = [];

        $start = strpos($buffer, '{');
        if ($start === false) {
            $buffer = '';
            return $result;
        }
        $buffer = substr($buffer, $start);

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
        if ($this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    // ---------------------------------------------------------------------
    // Variablen & Profile
    // ---------------------------------------------------------------------

    private function CreateVariables(): void
    {
        $this->RegisterVariableBoolean('Online', 'Online', 'CK2.Online', 1);
        $this->RegisterVariableBoolean('Printing', 'Druckt', 'CK2.Printing', 2);
        $this->RegisterVariableBoolean('Error', 'Fehler', 'CK2.Error', 3);
        $this->RegisterVariableInteger('RemainingTime', 'Restzeit', 'CK2.Minutes', 4);
        $this->RegisterVariableInteger('EstimatedEnd', 'Voraussichtliches Ende', '~UnixTimestamp', 5);
        $this->RegisterVariableInteger('Progress', 'Fortschritt', 'CK2.Percent', 6);
        $this->RegisterVariableInteger('State', 'Status', 'CK2.State', 7);
        $this->RegisterVariableInteger('ErrorCode', 'Fehlercode', '', 8);
        $this->RegisterVariableString('FileName', 'Datei', '', 9);
    }

    private function CreateProfiles(): void
    {
        $this->RegisterProfile(VARIABLETYPE_BOOLEAN, 'CK2.Online', 'Network', '', [
            [false, 'Offline', '', 0xFF0000],
            [true, 'Online', '', 0x00AA00],
        ]);
        $this->RegisterProfile(VARIABLETYPE_BOOLEAN, 'CK2.Printing', 'Factory', '', [
            [false, 'Nein', '', -1],
            [true, 'Ja', '', 0x0080FF],
        ]);
        $this->RegisterProfile(VARIABLETYPE_BOOLEAN, 'CK2.Error', 'Warning', '', [
            [false, 'OK', '', 0x00AA00],
            [true, 'Fehler', '', 0xFF0000],
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'CK2.State', 'Information', '', [
            [self::STATE_IDLE, 'Bereit', '', -1],
            [self::STATE_PRINTING, 'Druckt', '', 0x0080FF],
            [self::STATE_FINISHED, 'Fertig', '', 0x00AA00],
            [self::STATE_FAILED, 'Fehlgeschlagen', '', 0xFF0000],
            [self::STATE_ABORTED, 'Abgebrochen', '', 0xFF8000],
            [self::STATE_PAUSED, 'Pausiert', '', 0xFFCC00],
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'CK2.Percent', 'Intensity', ' %');
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'CK2.Minutes', 'Clock', ' min');
    }

    private function RegisterProfile(int $type, string $name, string $icon, string $suffix, array $associations = []): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        } elseif (IPS_GetVariableProfile($name)['ProfileType'] !== $type) {
            throw new Exception('Variablenprofil ' . $name . ' hat einen falschen Typ');
        }
        IPS_SetVariableProfileIcon($name, $icon);
        IPS_SetVariableProfileText($name, '', $suffix);
        foreach ($associations as $a) {
            IPS_SetVariableProfileAssociation($name, $a[0], $a[1], $a[2], $a[3]);
        }
    }
}
