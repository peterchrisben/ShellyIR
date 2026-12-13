<?php

declare(strict_types=1);

/*
 * ShellyIR – Aktionen: was eine Verknüpfung (Fernbedienung) oder ein Makro-Schritt tut.
 * Autor: Peter Chrisben · Lizenz: CC BY-NC-SA 4.0
 *
 * Eine Aktion ist ein Array mit „Type“ und je nach Typ weiteren Feldern:
 *   script   – Target (Skript-ID)
 *   variable – Target (Variablen-ID), Mode (toggle/on/off/set/up/down), Value, Min, Max, Text
 *   macro    – Target (ID der Makro-Instanz)
 *   ir       – Remote (ID der Fernbedienungs-Instanz), Target (Code-ID im Shelly)
 *   pause    – Seconds
 * Verknüpfungen nutzen script/variable/macro, Makros alle Typen.
 */
trait ShellyIRActions
{
    private const ACTION_FIELDS = ['Type', 'Target', 'Remote', 'Mode', 'Value', 'Min', 'Max', 'Text', 'Seconds'];

    // Modi je Variablentyp
    private static array $ACTION_MODES = [
        VARIABLETYPE_BOOLEAN => ['toggle', 'on', 'off'],
        VARIABLETYPE_INTEGER => ['set', 'up', 'down'],
        VARIABLETYPE_FLOAT   => ['set', 'up', 'down'],
        VARIABLETYPE_STRING  => ['set']
    ];

    // ---------------------------------------------------------- Ausführen

    /** Aktion ausführen. Wirft eine Exception mit Klartext, wenn sie nicht ausgeführt werden kann. */
    private function ExecuteAction(array $action, array $scriptParameters): void
    {
        $target = (int) ($action['Target'] ?? 0);
        switch ($action['Type'] ?? '') {
            case 'script':
                if (!IPS_ScriptExists($target)) {
                    throw new Exception($this->T('script %d does not exist', $target));
                }
                IPS_RunScriptEx($target, $scriptParameters);
                return;
            case 'macro':
                if (!self::IsMacro($target)) {
                    throw new Exception($this->T('macro %d does not exist', $target));
                }
                if (!SIRM_Run($target)) {
                    $this->SendDebug('Aktion', 'Makro ' . $target . ' läuft schon oder hat keine Schritte', 0);
                }
                return;
            case 'ir':
                $remote = (int) ($action['Remote'] ?? 0);
                if (!self::IsRemote($remote)) {
                    throw new Exception($this->T('remote %d does not exist', $remote));
                }
                if (!SIRF_SendCode($remote, $target)) {
                    throw new Exception($this->Translate('sending failed – see the messages of the remote'));
                }
                return;
            case 'variable':
                if (!IPS_VariableExists($target)) {
                    throw new Exception($this->T('variable %d does not exist', $target));
                }
                $value = self::ActionValue($action, IPS_GetVariable($target)['VariableType'], GetValue($target));
                // Variablen mit Aktion (z. B. KNX) über die Aktion schalten – dann schaltet das Gerät wirklich
                if (HasAction($target)) {
                    RequestAction($target, $value);
                } else {
                    SetValue($target, $value);
                }
                return;
        }
        throw new Exception($this->Translate('unknown action'));
    }

    /** Neuer Wert der Ziel-Variable aus Modus und aktuellem Wert. */
    private static function ActionValue(array $action, int $type, $current)
    {
        $mode = (string) ($action['Mode'] ?? '');
        switch ($type) {
            case VARIABLETYPE_BOOLEAN:
                return $mode === 'on' ? true : ($mode === 'off' ? false : !$current);
            case VARIABLETYPE_STRING:
                return (string) ($action['Text'] ?? '');
        }
        $value = (float) ($action['Value'] ?? 0);
        $min = (float) ($action['Min'] ?? 0);
        $max = (float) ($action['Max'] ?? 100);
        $new = $mode === 'up' ? (float) $current + $value : ($mode === 'down' ? (float) $current - $value : $value);
        $new = max($min, min($max, $new));
        return $type === VARIABLETYPE_INTEGER ? (int) round($new) : $new;
    }

    // ---------------------------------------------------------- Klartext

    /** Aktion als Klartext mit Name und ID des Ziels, z. B. „Licht Wohnzimmer“ (12345) umschalten. */
    private function ActionText(array $action): string
    {
        $target = (int) ($action['Target'] ?? 0);
        switch ($action['Type'] ?? '') {
            case 'script':
                return IPS_ScriptExists($target) ? $this->T('run script %s', self::TargetLabel($target)) : $this->T('script %d is missing', $target);
            case 'macro':
                return self::IsMacro($target) ? $this->T('start macro %s', self::TargetLabel($target)) : $this->T('macro %d is missing', $target);
            case 'pause':
                return $this->T('wait %s s', number_format((float) ($action['Seconds'] ?? 0), 1, ',', ''));
            case 'ir':
                $remote = (int) ($action['Remote'] ?? 0);
                if (!self::IsRemote($remote)) {
                    return $this->T('remote %d is missing', $remote);
                }
                $keys = json_decode(SIRF_GetKeys($remote), true);
                $key = is_array($keys) && isset($keys[(string) $target]) ? (string) $keys[(string) $target] : $this->T('code %d', $target);
                return $this->T('send „%s“ (%s)', $key, self::TargetLabel($remote));
            case 'variable':
                break;
            default:
                return $this->Translate('unknown action');
        }
        if (!IPS_VariableExists($target)) {
            return $this->T('variable %d is missing', $target);
        }
        $label = self::TargetLabel($target);
        $type = IPS_GetVariable($target)['VariableType'];
        $digits = $type === VARIABLETYPE_FLOAT ? 2 : 0;
        $number = fn ($v) => number_format((float) $v, $digits, ',', '');
        switch ($action['Mode'] ?? '') {
            case 'on':
                return $this->T('switch %s on', $label);
            case 'off':
                return $this->T('switch %s off', $label);
            case 'toggle':
                return $this->T('toggle %s', $label);
            case 'up':
                return $this->T('raise %s by %s (up to %s)', $label, $number($action['Value'] ?? 0), $number($action['Max'] ?? 0));
            case 'down':
                return $this->T('lower %s by %s (down to %s)', $label, $number($action['Value'] ?? 0), $number($action['Min'] ?? 0));
        }
        return $type === VARIABLETYPE_STRING
            ? $this->T('set %s to „%s“', $label, (string) ($action['Text'] ?? ''))
            : $this->T('set %s to %s', $label, $number($action['Value'] ?? 0));
    }

    /** Ziel mit Name und ID, z. B. „Licht Wohnzimmer“ (12345) – damit eindeutig ist, wohin die Aktion geht. */
    private static function TargetLabel(int $id): string
    {
        return '„' . IPS_GetName($id) . '“ (' . $id . ')';
    }

    private function ModeCaption(string $mode): string
    {
        switch ($mode) {
            case 'toggle':
                return $this->Translate('Toggle');
            case 'on':
                return $this->Translate('Switch on');
            case 'off':
                return $this->Translate('Switch off');
            case 'up':
                return $this->Translate('Up by step');
            case 'down':
                return $this->Translate('Down by step');
        }
        return $this->Translate('Set value');
    }

    // ---------------------------------------------------------- Assistenten-Bausteine

    /**
     * Felder für „Was soll mit der Variable passieren?“ – je nach Typ. Alle Felder stehen immer im Formular
     * (nicht passende unsichtbar), damit das Speicher-Skript jedes Feld kennt. $prefix: „Link“ oder „Step“.
     */
    private function VariableActionItems(string $prefix, int $variable, array $current, string $header): array
    {
        $type = IPS_VariableExists($variable) ? IPS_GetVariable($variable)['VariableType'] : VARIABLETYPE_BOOLEAN;
        $same = ($current['Type'] ?? '') === 'variable' && (int) ($current['Target'] ?? 0) === $variable;
        $modes = self::$ACTION_MODES[$type];
        $mode = $same && in_array($current['Mode'] ?? '', $modes, true) ? $current['Mode'] : $modes[0];
        $number = $type === VARIABLETYPE_INTEGER || $type === VARIABLETYPE_FLOAT;
        $digits = $type === VARIABLETYPE_FLOAT ? 2 : 0;
        $options = [];
        foreach ($modes as $m) {
            $options[] = ['caption' => $this->ModeCaption($m), 'value' => $m];
        }
        return [
            ['type' => 'Label', 'caption' => $header],
            ['type' => 'RadioButtonGroup', 'name' => $prefix . 'Mode', 'caption' => $this->Translate('What should happen?'), 'width' => '100%',
                'value' => $mode, 'options' => $options, 'visible' => $type !== VARIABLETYPE_STRING],
            ['type' => 'Label', 'caption' => $this->Translate('Up/down: the value changes by the step, but stays within the limits.'), 'visible' => $number],
            ['type' => 'RowLayout', 'items' => [
                ['type' => 'NumberSpinner', 'name' => $prefix . 'Value', 'caption' => $this->Translate('Value or step'), 'digits' => $digits, 'width' => '180px',
                    'value' => (float) ($same ? ($current['Value'] ?? 1) : 1), 'visible' => $number],
                ['type' => 'NumberSpinner', 'name' => $prefix . 'Min', 'caption' => $this->Translate('Lower limit'), 'digits' => $digits, 'width' => '180px',
                    'value' => (float) ($same ? ($current['Min'] ?? 0) : 0), 'visible' => $number],
                ['type' => 'NumberSpinner', 'name' => $prefix . 'Max', 'caption' => $this->Translate('Upper limit'), 'digits' => $digits, 'width' => '180px',
                    'value' => (float) ($same ? ($current['Max'] ?? 100) : 100), 'visible' => $number]
            ]],
            ['type' => 'ValidationTextBox', 'name' => $prefix . 'Text', 'caption' => $this->Translate('Text'), 'width' => '100%',
                'value' => (string) ($same ? ($current['Text'] ?? '') : ''), 'visible' => $type === VARIABLETYPE_STRING]
        ];
    }

    /** Eingaben zur Variable prüfen. Ergebnis: die Aktion – oder ein Text mit dem Fehler. */
    private function VariableAction(int $variable, string $mode, float $value, float $min, float $max, string $text)
    {
        if (!IPS_VariableExists($variable)) {
            return $this->Translate('Please choose a variable.');
        }
        $type = IPS_GetVariable($variable)['VariableType'];
        if ($type === VARIABLETYPE_STRING) {
            $mode = 'set';
        }
        if (!in_array($mode, self::$ACTION_MODES[$type], true)) {
            return $this->Translate('Please choose what should happen.');
        }
        $action = ['Type' => 'variable', 'Target' => $variable, 'Mode' => $mode];
        if ($type === VARIABLETYPE_INTEGER || $type === VARIABLETYPE_FLOAT) {
            if ($min > $max) {
                return $this->Translate('The lower limit must not be above the upper limit.');
            }
            if ($mode !== 'set' && $value <= 0) {
                return $this->Translate('The step must be greater than 0.');
            }
            $action += ['Value' => $value, 'Min' => $min, 'Max' => $max];
        } elseif ($type === VARIABLETYPE_STRING) {
            $action['Text'] = $text;
        }
        return $action;
    }

    /** Auswahl aller ShellyIR-Makros (ohne die eigene Instanz), z. B. „Kino“ (12345). */
    private function MacroOptions(): array
    {
        $options = [];
        foreach (IPS_GetInstanceListByModuleID(ShellyIRGuid::MACRO) as $id) {
            if ($id !== $this->InstanceID) {
                $options[] = ['caption' => self::TargetLabel($id), 'value' => $id];
            }
        }
        usort($options, fn ($a, $b) => strcasecmp($a['caption'], $b['caption']));
        return $options;
    }

    /** IDs, die eine Aktion benutzt – als Referenz anmelden, damit Symcon beim Löschen warnt. */
    private static function ActionReferences(array $action): array
    {
        $ids = [];
        foreach (['Target', 'Remote'] as $field) {
            $id = (int) ($action[$field] ?? 0);
            // bei „ir“ ist Target eine Code-ID im Shelly, kein Symcon-Objekt
            if ($id >= 10000 && !($field === 'Target' && ($action['Type'] ?? '') === 'ir')) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** Referenzen auf genau diese IDs bringen (überzählige abmelden, fehlende anmelden). */
    private function SyncReferences(array $ids): void
    {
        $wanted = array_flip($ids);
        foreach ($this->GetReferenceList() as $id) {
            if (!isset($wanted[$id])) {
                $this->UnregisterReference($id);
            }
        }
        foreach (array_keys($wanted) as $id) {
            if (!in_array($id, $this->GetReferenceList(), true)) {
                $this->RegisterReference($id);
            }
        }
    }

    private static function IsMacro(int $id): bool
    {
        return $id > 0 && IPS_InstanceExists($id) && in_array($id, IPS_GetInstanceListByModuleID(ShellyIRGuid::MACRO), true);
    }

    private static function IsRemote(int $id): bool
    {
        return $id > 0 && IPS_InstanceExists($id) && in_array($id, IPS_GetInstanceListByModuleID(ShellyIRGuid::REMOTE), true);
    }
}
