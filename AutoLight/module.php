<?php

declare(strict_types=1);

class AutoLight extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();

        // Konfiguration
        $this->RegisterPropertyInteger('Motion1ID', 0);
        $this->RegisterPropertyInteger('Illum1ID', 0);
        $this->RegisterPropertyInteger('Motion2ID', 0);
        $this->RegisterPropertyInteger('Illum2ID', 0);
        $this->RegisterPropertyInteger('LuxThreshold', 20);
        $this->RegisterPropertyInteger('LightID', 0);
        $this->RegisterPropertyInteger('DayID', 0);
        $this->RegisterPropertyInteger('Duration', 120);
        $this->RegisterPropertyBoolean('ManualOverrideEnabled', true);

        // Status-Variablen
        $this->RegisterVariableBoolean('AutoEnabled', 'Automatik aktiv', '~Switch', 1);
        $this->EnableAction('AutoEnabled');

        $this->RegisterVariableString('StatusText', 'Status', '', 2);
        $this->RegisterVariableInteger('TimerEnd', 'Timer Ende (Timestamp)', '', 3);

        // Timer
        $this->RegisterTimer('LightOffTimer', 0, 'AL_TimerExpired($_IPS[\'TARGET\']);');

        // Buffer für Erkennung von manuellen vs. automatischen Schaltvorgängen
        $this->SetBuffer('LastAutoAction', '0');

        // Visualisierungs-Typ: HTML-Kachel aktivieren
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        // Alte Registrierungen bereinigen
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        // Auf Änderungen der konfigurierten Variablen lauschen (VM_UPDATE = 10603)
        $vars = ['Motion1ID', 'Illum1ID', 'Motion2ID', 'Illum2ID', 'LightID', 'DayID'];
        foreach ($vars as $prop) {
            $id = $this->ReadPropertyInteger($prop);
            if ($id > 0 && IPS_VariableExists($id)) {
                $this->RegisterMessage($id, VM_UPDATE);
            }
        }

        // Initialstatus setzen
        if (!$this->GetValue('AutoEnabled') && $this->GetValue('StatusText') === '') {
            $this->SetValue('AutoEnabled', true);
        }

        $this->UpdateStatusAndTile();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message !== VM_UPDATE) {
            return;
        }

        $motion1ID = $this->ReadPropertyInteger('Motion1ID');
        $motion2ID = $this->ReadPropertyInteger('Motion2ID');
        $lightID   = $this->ReadPropertyInteger('LightID');
        $dayID     = $this->ReadPropertyInteger('DayID');

        // Data[0] = neuer Wert, Data[1] = hat sich geändert
        $newValue = $Data[0];

        // 1. Bewegung erkannt
        if (($SenderID === $motion1ID || $SenderID === $motion2ID) && $newValue === true) {
            $this->HandleMotion();
        }

        // 2. Lichtaktor wurde geschaltet
        if ($SenderID === $lightID && $Data[1]) {
            $this->HandleLightChange((bool)$newValue);
        }

        // 3. Tag/Nacht Wechsel
        if ($SenderID === $dayID && $newValue === true) {
            // Optional: Wenn es Tag wird, laufenden Automatik-Timer stoppen
            if ($this->GetTimerInterval('LightOffTimer') > 0) {
                $this->SetTimerInterval('LightOffTimer', 0);
                $this->SetValue('TimerEnd', 0);
            }
        }

        $this->UpdateStatusAndTile();
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'AutoEnabled':
                $this->SetValue('AutoEnabled', (bool)$Value);
                if (!$Value) {
                    $this->SetTimerInterval('LightOffTimer', 0);
                    $this->SetValue('TimerEnd', 0);
                }
                break;

            case 'ToggleLight':
                $lightID = $this->ReadPropertyInteger('LightID');
                if ($lightID > 0 && IPS_VariableExists($lightID)) {
                    $currentState = (bool)GetValue($lightID);
                    RequestAction($lightID, !$currentState);
                }
                break;

            case 'ToggleAuto':
                $newState = !$this->GetValue('AutoEnabled');
                $this->RequestAction('AutoEnabled', $newState);
                break;
        }

        $this->UpdateStatusAndTile();
    }

    private function HandleMotion(): void
    {
        if (!$this->GetValue('AutoEnabled')) {
            return;
        }

        if ($this->IsDay()) {
            return;
        }

        if (!$this->IsDark()) {
            return;
        }

        $lightID  = $this->ReadPropertyInteger('LightID');
        $duration = $this->ReadPropertyInteger('Duration');

        if ($lightID > 0 && IPS_VariableExists($lightID)) {
            $currentLight = (bool)GetValue($lightID);

            if (!$currentLight) {
                $this->SetBuffer('LastAutoAction', (string)microtime(true));
                RequestAction($lightID, true);
            }

            // Timer starten / verlängern
            $this->SetTimerInterval('LightOffTimer', $duration * 1000);
            $this->SetValue('TimerEnd', time() + $duration);
        }
    }

    private function HandleLightChange(bool $isOn): void
    {
        if (!$this->ReadPropertyBoolean('ManualOverrideEnabled')) {
            return;
        }

        // Prüfen, ob der Schaltvorgang von diesem Modul selbst kam (innerhalb von 2,5 Sek.)
        $lastAuto = (float)$this->GetBuffer('LastAutoAction');
        if ((microtime(true) - $lastAuto) < 2.5) {
            return;
        }

        // Manueller Schaltvorgang im Dunkeln erkannt
        if ($this->IsDark()) {
            if ($isOn && $this->GetValue('AutoEnabled')) {
                // Manuell eingeschaltet -> Automatik deaktivieren
                $this->SetValue('AutoEnabled', false);
                $this->SetTimerInterval('LightOffTimer', 0);
                $this->SetValue('TimerEnd', 0);
            } elseif (!$isOn && !$this->GetValue('AutoEnabled')) {
                // Im Manuell-Modus ausgeschaltet -> Automatik wieder aktivieren
                $this->SetValue('AutoEnabled', true);
            }
        }
    }

    public function TimerExpired(): void
    {
        $this->SetTimerInterval('LightOffTimer', 0);
        $this->SetValue('TimerEnd', 0);

        $lightID = $this->ReadPropertyInteger('LightID');
        if ($lightID > 0 && IPS_VariableExists($lightID) && GetValue($lightID)) {
            $this->SetBuffer('LastAutoAction', (string)microtime(true));
            RequestAction($lightID, false);
        }

        $this->UpdateStatusAndTile();
    }

    private function IsDay(): bool
    {
        $dayID = $this->ReadPropertyInteger('DayID');
        if ($dayID > 0 && IPS_VariableExists($dayID)) {
            return (bool)GetValue($dayID);
        }
        return false;
    }

    private function IsDark(): bool
    {
        $threshold = $this->ReadPropertyInteger('LuxThreshold');
        $luxValues = [];

        $illum1ID = $this->ReadPropertyInteger('Illum1ID');
        if ($illum1ID > 0 && IPS_VariableExists($illum1ID)) {
            $luxValues[] = (float)GetValue($illum1ID);
        }

        $illum2ID = $this->ReadPropertyInteger('Illum2ID');
        if ($illum2ID > 0 && IPS_VariableExists($illum2ID)) {
            $luxValues[] = (float)GetValue($illum2ID);
        }

        if (empty($luxValues)) {
            return true; // Fallback, falls kein Sensor zugewiesen
        }

        // Dunkel, wenn der niedrigste gemessene Wert <= Schwelle ist
        return min($luxValues) <= $threshold;
    }

    public function GetVisualizationTile(): string
    {
        $initialData = json_encode($this->GetTileState());
        $html = file_get_contents(__DIR__ . '/module.html');
        return str_replace('%INITIAL_DATA%', $initialData, $html);
    }

    private function GetTileState(): array
    {
        $lightID   = $this->ReadPropertyInteger('LightID');
        $motion1ID = $this->ReadPropertyInteger('Motion1ID');
        $motion2ID = $this->ReadPropertyInteger('Motion2ID');
        $illum1ID  = $this->ReadPropertyInteger('Illum1ID');
        $illum2ID  = $this->ReadPropertyInteger('Illum2ID');

        $lux1 = ($illum1ID > 0 && IPS_VariableExists($illum1ID)) ? round((float)GetValue($illum1ID), 1) : null;
        $lux2 = ($illum2ID > 0 && IPS_VariableExists($illum2ID)) ? round((float)GetValue($illum2ID), 1) : null;

        return [
            'lightOn'   => ($lightID > 0 && IPS_VariableExists($lightID)) ? (bool)GetValue($lightID) : false,
            'autoOn'    => $this->GetValue('AutoEnabled'),
            'isDay'     => $this->IsDay(),
            'isDark'    => $this->IsDark(),
            'motion1'   => ($motion1ID > 0 && IPS_VariableExists($motion1ID)) ? (bool)GetValue($motion1ID) : false,
            'motion2'   => ($motion2ID > 0 && IPS_VariableExists($motion2ID)) ? (bool)GetValue($motion2ID) : false,
            'lux1'      => $lux1,
            'lux2'      => $lux2,
            'threshold' => $this->ReadPropertyInteger('LuxThreshold'),
            'timerEnd'  => $this->GetValue('TimerEnd')
        ];
    }

    private function UpdateStatusAndTile(): void
    {
        $state = $this->GetTileState();

        if (!$state['autoOn']) {
            $text = $state['lightOn'] ? 'Manuell EIN (Auto aus)' : 'Automatik deaktiviert';
        } elseif ($state['isDay']) {
            $text = 'Standby (Es ist Tag)';
        } elseif (!$state['isDark']) {
            $text = 'Standby (Zu hell)';
        } elseif ($state['lightOn'] && $state['timerEnd'] > time()) {
            $text = 'Automatik EIN (Timer läuft)';
        } else {
            $text = 'Bereit (Dunkel)';
        }

        $this->SetValue('StatusText', $text);
        $this->UpdateVisualizationValue(json_encode($state));
    }
}
