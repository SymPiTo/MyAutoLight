<?php

declare(strict_types=1);

class AutoLight extends IPSModuleStrict
{
    private const AUTO_OVERRIDE_WINDOW = 2.5;

    public function Create(): void
    {
        parent::Create();

        // Konfiguration
        $this->RegisterPropertyInteger('Motion1ID', 0);
        $this->RegisterPropertyInteger('Illum1ID', 0);
        $this->RegisterPropertyInteger('Motion2ID', 0);
        $this->RegisterPropertyInteger('Illum2ID', 0);
        $this->RegisterPropertyInteger('LuxThreshold', 20);
        $this->RegisterPropertyInteger('LightInstanceID', 0);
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

        // Buffer
        $this->SetBuffer('LastAutoAction', '0');
        $this->SetBuffer('DayForcedManual', '0');
        $this->SetBuffer('LightStateVarID', '0');
        $this->SetBuffer('LastTileJson', '');

        // Visualisierungs-Typ: HTML-Kachel aktivieren
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        foreach (['Motion1ID', 'Illum1ID', 'Motion2ID', 'Illum2ID', 'DayID'] as $prop) {
            $id = $this->ReadPropertyInteger($prop);
            if ($id > 0 && IPS_VariableExists($id)) {
                $this->RegisterMessage($id, VM_UPDATE);
            }
        }

        $stateVarID = $this->ResolveLightStateVarID();
        $this->SetBuffer('LightStateVarID', (string)$stateVarID);
        if ($stateVarID > 0 && IPS_VariableExists($stateVarID)) {
            $this->RegisterMessage($stateVarID, VM_UPDATE);
        }

        $this->SyncModeWithDayNight();
        $this->UpdateStatusAndTile(true);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message !== VM_UPDATE) {
            return;
        }

        $motion1ID  = $this->ReadPropertyInteger('Motion1ID');
        $motion2ID  = $this->ReadPropertyInteger('Motion2ID');
        $illum1ID   = $this->ReadPropertyInteger('Illum1ID');
        $illum2ID   = $this->ReadPropertyInteger('Illum2ID');
        $dayID      = $this->ReadPropertyInteger('DayID');
        $stateVarID = (int)$this->GetBuffer('LightStateVarID');

        $newValue = $Data[0] ?? null;
        $changed  = (bool)($Data[1] ?? false);

        if ($SenderID === $dayID && $changed) {
            if ((bool)$newValue) {
                $this->SetBuffer('DayForcedManual', '1');
                $this->SetValue('AutoEnabled', false);
                $this->StopTimer();
            } else {
                $this->TryEnableAutoForDarkNight();
            }
        }

        if (($SenderID === $illum1ID || $SenderID === $illum2ID) && $changed) {
            if ($this->GetBuffer('DayForcedManual') === '1') {
                $this->TryEnableAutoForDarkNight();
            }
        }

        if (($SenderID === $motion1ID || $SenderID === $motion2ID) && $newValue === true) {
            $this->HandleMotion();
        }

        if ($stateVarID > 0 && $SenderID === $stateVarID && $changed) {
            $this->HandleLightChange((bool)$newValue);
        }

        $this->UpdateStatusAndTile();
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'AutoEnabled':
                $enabled = (bool)$Value;
                $this->SetBuffer('DayForcedManual', '0');
                $this->SetValue('AutoEnabled', $enabled);
                if (!$enabled) {
                    $this->StopTimer();
                }
                break;

            case 'ToggleLight':
                $this->SetLightState(!$this->GetLightState(), false);
                break;

            case 'ToggleAuto':
                $this->RequestAction('AutoEnabled', !$this->GetValue('AutoEnabled'));
                break;
        }

        $this->UpdateStatusAndTile();
    }

    private function StopTimer(): void
    {
        $this->SetTimerInterval('LightOffTimer', 0);
        $this->SetValue('TimerEnd', 0);
    }

    private function SyncModeWithDayNight(): void
    {
        if ($this->IsDay()) {
            $this->SetBuffer('DayForcedManual', '1');
            $this->SetValue('AutoEnabled', false);
            $this->StopTimer();
            return;
        }

        if ($this->IsDark()) {
            $this->SetBuffer('DayForcedManual', '0');
            $this->SetValue('AutoEnabled', true);
        }
    }

    private function TryEnableAutoForDarkNight(): void
    {
        if (!$this->IsDay() && $this->IsDark()) {
            $this->SetBuffer('DayForcedManual', '0');
            $this->SetValue('AutoEnabled', true);
        }
    }

    private function ResolveLightStateVarID(): int
    {
        $instanceID = $this->ReadPropertyInteger('LightInstanceID');
        if ($instanceID <= 0 || !IPS_InstanceExists($instanceID)) {
            return 0;
        }

        foreach (IPS_GetChildrenIDs($instanceID) as $childID) {
            if (!IPS_VariableExists($childID)) {
                continue;
            }
            $obj = IPS_GetObject($childID);
            if (($obj['ObjectIdent'] ?? '') === 'state' || strtolower($obj['ObjectName'] ?? '') === 'state') {
                return $childID;
            }
        }

        return 0;
    }

    private function GetLightState(): bool
    {
        $stateVarID = (int)$this->GetBuffer('LightStateVarID');
        if ($stateVarID > 0 && IPS_VariableExists($stateVarID)) {
            return (bool)GetValue($stateVarID);
        }
        return false;
    }

    private function SetLightState(bool $state, bool $isAuto): void
    {
        $instanceID = $this->ReadPropertyInteger('LightInstanceID');
        if ($instanceID <= 0 || !IPS_InstanceExists($instanceID)) {
            return;
        }

        if ($isAuto) {
            $this->SetBuffer('LastAutoAction', (string)microtime(true));
        }

        if (function_exists('Z2M_WriteValueBoolean')) {
            Z2M_WriteValueBoolean($instanceID, 'state', $state);
        } else {
            $this->SendDebug('SetLightState', 'Z2M_WriteValueBoolean nicht verfügbar', 0);
        }
    }

    private function HandleMotion(): void
    {
        if (!$this->GetValue('AutoEnabled') || $this->IsDay() || !$this->IsDark()) {
            return;
        }

        $duration = $this->ReadPropertyInteger('Duration');
        if (!$this->GetLightState()) {
            $this->SetLightState(true, true);
        }

        $this->SetTimerInterval('LightOffTimer', $duration * 1000);
        $this->SetValue('TimerEnd', time() + $duration);
    }

    private function HandleLightChange(bool $isOn): void
    {
        if (!$this->ReadPropertyBoolean('ManualOverrideEnabled')) {
            return;
        }

        $lastAuto = (float)$this->GetBuffer('LastAutoAction');
        if ((microtime(true) - $lastAuto) < self::AUTO_OVERRIDE_WINDOW) {
            return;
        }

        if (!$this->IsDay() && $this->IsDark()) {
            if ($isOn && $this->GetValue('AutoEnabled')) {
                $this->SetBuffer('DayForcedManual', '0');
                $this->SetValue('AutoEnabled', false);
                $this->StopTimer();
            } elseif (!$isOn && !$this->GetValue('AutoEnabled')) {
                $this->SetBuffer('DayForcedManual', '0');
                $this->SetValue('AutoEnabled', true);
            }
        }
    }

    public function TimerExpired(): void
    {
        $this->StopTimer();

        if ($this->GetLightState()) {
            $this->SetLightState(false, true);
        }

        $this->UpdateStatusAndTile();
    }

    private function IsDay(): bool
    {
        $dayID = $this->ReadPropertyInteger('DayID');
        return ($dayID > 0 && IPS_VariableExists($dayID)) ? (bool)GetValue($dayID) : false;
    }

    private function IsDark(): bool
    {
        $threshold = (float)$this->ReadPropertyInteger('LuxThreshold');
        $luxValues = [];

        foreach (['Illum1ID', 'Illum2ID'] as $prop) {
            $id = $this->ReadPropertyInteger($prop);
            if ($id > 0 && IPS_VariableExists($id)) {
                $luxValues[] = (float)GetValue($id);
            }
        }

        return empty($luxValues) ? false : (min($luxValues) < $threshold);
    }

    private function ReadBoolVar(string $prop): bool
    {
        $id = $this->ReadPropertyInteger($prop);
        return ($id > 0 && IPS_VariableExists($id)) ? (bool)GetValue($id) : false;
    }

    private function ReadLuxVar(string $prop): ?float
    {
        $id = $this->ReadPropertyInteger($prop);
        return ($id > 0 && IPS_VariableExists($id)) ? round((float)GetValue($id), 1) : null;
    }

    public function GetVisualizationTile(): string
    {
        $initialData = json_encode($this->GetTileState());
        $html = file_get_contents(__DIR__ . '/module.html');
        return str_replace('%INITIAL_DATA%', $initialData ?: '{}', $html ?: '');
    }

    private function GetTileState(): array
    {
        return [
            'lightOn'   => $this->GetLightState(),
            'autoOn'    => $this->GetValue('AutoEnabled'),
            'isDay'     => $this->IsDay(),
            'isDark'    => $this->IsDark(),
            'motion1'   => $this->ReadBoolVar('Motion1ID'),
            'motion2'   => $this->ReadBoolVar('Motion2ID'),
            'lux1'      => $this->ReadLuxVar('Illum1ID'),
            'lux2'      => $this->ReadLuxVar('Illum2ID'),
            'threshold' => $this->ReadPropertyInteger('LuxThreshold'),
            'timerEnd'  => $this->GetValue('TimerEnd')
        ];
    }

    private function UpdateStatusAndTile(bool $force = false): void
    {
        $state = $this->GetTileState();
        $json  = json_encode($state) ?: '{}';

        if (!$force && $json === $this->GetBuffer('LastTileJson')) {
            return;
        }
        $this->SetBuffer('LastTileJson', $json);

        if ($state['isDay']) {
            $text = 'Manuell (Tag)';
        } elseif (!$state['autoOn']) {
            $text = $state['lightOn'] ? 'Manuell EIN (Auto aus)' : 'Manuell (Auto aus)';
        } elseif (!$state['isDark']) {
            $text = 'Standby (Zu hell)';
        } elseif ($state['lightOn'] && $state['timerEnd'] > time()) {
            $text = 'Automatik EIN (Timer läuft)';
        } else {
            $text = 'Bereit (Dunkel)';
        }

        if ($this->GetValue('StatusText') !== $text) {
            $this->SetValue('StatusText', $text);
        }

        $this->UpdateVisualizationValue($json);
    }
}