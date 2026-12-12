<?php

declare(strict_types=1);

/*
 * ShellyIR – Verknüpfungen: Was beim Druck auf eine Taste direkt passieren soll (Skript starten oder Variable ändern).
 * Autor: Peter Chrisben · Lizenz: CC BY-NC-SA 4.0
 *
 * Gespeichert in der Eigenschaft „LinkList“ (Liste „Verknüpfungen“ im Formular), je Zeile Code, Type ("script"|
 * "variable"), Target, Mode, Value, Min, Max, Text. Wie alle Einstellungen gilt eine neue, geänderte oder gelöschte
 * Verknüpfung erst mit „Änderungen übernehmen“ (Chris: Löschen muss sich verwerfen lassen). Bis dahin arbeitet der
 * Assistent auf einem Entwurf (Buffer LinkDraft), der beim Öffnen des Formulars aus den gespeicherten Werten entsteht.
 * Ältere Builds (9–15) speicherten im Attribut „Links“ – das wird gelesen, bis die Liste einmal gespeichert ist.
 *
 * Die Skripte des Assistenten sehen nur die Felder der eigenen Seite zuverlässig (an der Anlage: Taste aus Seite 1
 * kam auf Seite 5 nicht an). Deshalb merkt sich das Modul Taste und Variable selbst (Buffer LinkKey, LinkVariable).
 */
trait ShellyIRLinks
{
    // Modi je Variablentyp
    private const LINK_FIELDS = ['Type', 'Target', 'Mode', 'Value', 'Min', 'Max', 'Text'];

    private static array $LINK_MODES = [
        VARIABLETYPE_BOOLEAN => ['toggle', 'on', 'off'],
        VARIABLETYPE_INTEGER => ['set', 'up', 'down'],
        VARIABLETYPE_FLOAT   => ['set', 'up', 'down'],
        VARIABLETYPE_STRING  => ['set']
    ];

    // ---------------------------------------------------------- Assistent

    /** Seite „Taste“: Auswahl der Taste, je Taste die bestehende Verknüpfung; vorgewählt ist die nächste nach der letzten. */
    public function WizardLinkKeyItems(): string
    {
        $keys = $this->Remote()['keys'] ?? [];
        if ($keys === []) {
            return (string) json_encode([
                ['type' => 'Label', 'caption' => $this->Translate('This remote has no keys yet – learn keys first.')],
                ['type' => 'Select', 'name' => 'LinkKey', 'caption' => $this->Translate('Key'), 'visible' => false, 'value' => 0, 'options' => [['caption' => '', 'value' => 0]]]
            ]);
        }
        $codes = array_map('intval', array_keys($keys));
        $last = (int) $this->GetBuffer('LinkLast');
        $index = array_search($last, $codes, true);
        $selected = ($index === false || !isset($codes[$index + 1])) ? $codes[0] : $codes[$index + 1];
        $options = [];
        foreach ($keys as $code => $key) {
            $link = $this->DraftLinks()[(string) $code] ?? null;
            $options[] = ['caption' => (string) $key['name'] . ($link !== null ? ' → ' . $this->LinkText($link) : ''), 'value' => (int) $code];
        }
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->Translate('Which key should do something directly when pressed?')],
            ['type' => 'Select', 'name' => 'LinkKey', 'caption' => $this->Translate('Key'), 'width' => '100%', 'value' => $selected, 'options' => $options]
        ]);
    }

    public function WizardLinkCheckKey(int $Key): string
    {
        if (!isset($this->Remote()['keys'][(string) $Key])) {
            return $this->Translate('Please choose a key.');
        }
        $this->SetBuffer('LinkKey', (string) $Key);
        return '';
    }

    /** Seite „Was soll passieren?“ – vorgewählt ist die bestehende Art der Verknüpfung. */
    public function WizardLinkKindItems(): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        $link = $this->DraftLinks()[(string) $Key] ?? null;
        $options = [
            ['caption' => $this->Translate('Change a variable (e.g. switch light, set scene)'), 'value' => 'variable'],
            ['caption' => $this->Translate('Run a script'), 'value' => 'script']
        ];
        $items = [];
        if ($link !== null) {
            $items[] = ['type' => 'Label', 'caption' => $this->T('Currently: %s', $this->LinkText($link))];
            $options[] = ['caption' => $this->Translate('Remove the link'), 'value' => 'remove'];
        }
        $items[] = ['type' => 'RadioButtonGroup', 'name' => 'LinkKind', 'caption' => $this->T('What should „%s“ do?', $this->KeyName($Key)),
            'width' => '100%', 'value' => $link['Type'] ?? 'variable', 'options' => $options];
        return (string) json_encode($items);
    }

    /** „Verknüpfung entfernen“ wird sofort ausgeführt; sonst nur prüfen. */
    public function WizardLinkKind(string $Kind): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        if ($Kind !== 'remove') {
            return in_array($Kind, ['variable', 'script'], true) ? '' : $this->Translate('Please choose what should happen.');
        }
        $links = $this->DraftLinks();
        unset($links[(string) $Key]);
        $this->SaveLinks($links, $Key, $this->T('The link of „%s“ is removed.', $this->KeyName($Key)));
        return '';
    }

    public function WizardLinkScriptItems(): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        $link = $this->DraftLinks()[(string) $Key] ?? [];
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->Translate('The script receives REMOTE, KEY, CODE and INSTANCE in $_IPS.')],
            ['type' => 'SelectScript', 'name' => 'LinkScript', 'caption' => $this->Translate('Script'), 'width' => '100%',
                'value' => ($link['Type'] ?? '') === 'script' ? (int) $link['Target'] : 0]
        ]);
    }

    public function WizardLinkSaveScript(int $Script): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        if (!IPS_ScriptExists($Script)) {
            return $this->Translate('Please choose a script.');
        }
        $link = ['Type' => 'script', 'Target' => $Script];
        $links = $this->DraftLinks();
        $links[(string) $Key] = $link;
        $this->SaveLinks($links, $Key, $this->T('„%s“ → %s', $this->KeyName($Key), $this->LinkText($link)));
        return '';
    }

    public function WizardLinkVariableItems(): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        $link = $this->DraftLinks()[(string) $Key] ?? [];
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->Translate('If the variable has an action (e.g. a KNX light), the device is switched.')],
            ['type' => 'SelectVariable', 'name' => 'LinkVariable', 'caption' => $this->Translate('Variable'), 'width' => '100%',
                'value' => ($link['Type'] ?? '') === 'variable' ? (int) $link['Target'] : 0]
        ]);
    }

    public function WizardLinkCheckVariable(int $Variable): string
    {
        if (!IPS_VariableExists($Variable)) {
            return $this->Translate('Please choose a variable.');
        }
        $this->SetBuffer('LinkVariable', (string) $Variable);
        return '';
    }

    /**
     * Seite „Wie?“ – je nach Typ der Variable. Alle Felder stehen immer im Formular (nicht passende unsichtbar),
     * damit das Speicher-Skript jedes Feld kennt.
     */
    public function WizardLinkHowItems(): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        $Variable = (int) $this->GetBuffer('LinkVariable');
        $type = IPS_VariableExists($Variable) ? IPS_GetVariable($Variable)['VariableType'] : VARIABLETYPE_BOOLEAN;
        $link = $this->DraftLinks()[(string) $Key] ?? [];
        $same = ($link['Type'] ?? '') === 'variable' && (int) $link['Target'] === $Variable;
        $modes = self::$LINK_MODES[$type];
        $mode = $same && in_array($link['Mode'] ?? '', $modes, true) ? $link['Mode'] : $modes[0];
        $number = $type === VARIABLETYPE_INTEGER || $type === VARIABLETYPE_FLOAT;
        $digits = $type === VARIABLETYPE_FLOAT ? 2 : 0;
        $options = [];
        foreach ($modes as $m) {
            $options[] = ['caption' => $this->ModeCaption($m), 'value' => $m];
        }
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->T('„%s“ → %s', $this->KeyName($Key), IPS_VariableExists($Variable) ? self::TargetLabel($Variable) : '')],
            ['type' => 'RadioButtonGroup', 'name' => 'LinkMode', 'caption' => $this->Translate('What should happen?'), 'width' => '100%',
                'value' => $mode, 'options' => $options, 'visible' => $type !== VARIABLETYPE_STRING],
            ['type' => 'Label', 'caption' => $this->Translate('Up/down: the value changes by the step, but stays within the limits.'), 'visible' => $number],
            ['type' => 'RowLayout', 'items' => [
                ['type' => 'NumberSpinner', 'name' => 'LinkValue', 'caption' => $this->Translate('Value or step'), 'digits' => $digits, 'width' => '180px',
                    'value' => (float) ($same ? ($link['Value'] ?? 1) : 1), 'visible' => $number],
                ['type' => 'NumberSpinner', 'name' => 'LinkMin', 'caption' => $this->Translate('Lower limit'), 'digits' => $digits, 'width' => '180px',
                    'value' => (float) ($same ? ($link['Min'] ?? 0) : 0), 'visible' => $number],
                ['type' => 'NumberSpinner', 'name' => 'LinkMax', 'caption' => $this->Translate('Upper limit'), 'digits' => $digits, 'width' => '180px',
                    'value' => (float) ($same ? ($link['Max'] ?? 100) : 100), 'visible' => $number]
            ]],
            ['type' => 'ValidationTextBox', 'name' => 'LinkText', 'caption' => $this->Translate('Text'), 'width' => '100%',
                'value' => (string) ($same ? ($link['Text'] ?? '') : ''), 'visible' => $type === VARIABLETYPE_STRING]
        ]);
    }

    public function WizardLinkSaveVariable(string $Mode, float $Value, float $Min, float $Max, string $Text): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        $Variable = (int) $this->GetBuffer('LinkVariable');
        if (!IPS_VariableExists($Variable)) {
            return $this->Translate('Please choose a variable.');
        }
        $type = IPS_GetVariable($Variable)['VariableType'];
        if ($type === VARIABLETYPE_STRING) {
            $Mode = 'set';
        }
        if (!in_array($Mode, self::$LINK_MODES[$type], true)) {
            return $this->Translate('Please choose what should happen.');
        }
        $link = ['Type' => 'variable', 'Target' => $Variable, 'Mode' => $Mode];
        if ($type === VARIABLETYPE_INTEGER || $type === VARIABLETYPE_FLOAT) {
            if ($Min > $Max) {
                return $this->Translate('The lower limit must not be above the upper limit.');
            }
            if ($Mode !== 'set' && $Value <= 0) {
                return $this->Translate('The step must be greater than 0.');
            }
            $link += ['Value' => $Value, 'Min' => $Min, 'Max' => $Max];
        } elseif ($type === VARIABLETYPE_STRING) {
            $link['Text'] = $Text;
        }
        $links = $this->DraftLinks();
        $links[(string) $Key] = $link;
        $this->SaveLinks($links, $Key, $this->T('„%s“ → %s', $this->KeyName($Key), $this->LinkText($link)));
        return '';
    }

    /** Seite „Gespeichert“ – „Weiter“ führt zur nächsten Taste. */
    public function WizardLinkDoneItems(): string
    {
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->GetBuffer('LinkDone')],
            ['type' => 'Label', 'caption' => $this->Translate('It takes effect with „Apply changes“ at the bottom of the form.')],
            ['type' => 'Label', 'caption' => $this->Translate('Click „Next“ to link another key, otherwise „Done“.')]
        ]);
    }

    // ---------------------------------------------------------- Übersicht im Formular

    /**
     * Papierkorb in der Liste „Verknüpfungen“: Symcon nimmt die Zeile aus der Liste, gespeichert wird mit
     * „Änderungen übernehmen“ („Verwerfen“ holt sie zurück). Hier nur den Entwurf des Assistenten nachziehen.
     */
    public function RemoveLink(int $Code): bool
    {
        $links = $this->DraftLinks();
        if (!isset($links[(string) $Code])) {
            return false;
        }
        unset($links[(string) $Code]);
        $this->SetBuffer('LinkDraft', (string) json_encode($links));
        $this->UpdateFormField('LinkPanel', 'caption', $this->LinkPanelCaption());
        return true;
    }

    /** Zeilen der Liste „Verknüpfungen“ (Entwurf), in der Reihenfolge der Tasten; Key/Link nur zur Anzeige. */
    private function LinkRows(): array
    {
        $links = $this->DraftLinks();
        $rows = [];
        foreach (array_keys($this->Remote()['keys'] ?? []) as $code) {
            $link = $links[(string) $code] ?? null;
            if ($link !== null) {
                $rows[] = ['Key' => $this->KeyName((int) $code), 'Link' => $this->LinkText($link), 'Code' => (int) $code]
                    + $link + array_fill_keys(self::LINK_FIELDS, '');
            }
        }
        // Verknüpfungen von Tasten, die es nicht mehr gibt, bleiben erhalten (Taste kann wieder angelernt werden)
        foreach ($links as $code => $link) {
            if (!isset($this->Remote()['keys'][(string) $code])) {
                $rows[] = ['Key' => $this->T('Key %d (missing)', (int) $code), 'Link' => $this->LinkText($link), 'Code' => (int) $code]
                    + $link + array_fill_keys(self::LINK_FIELDS, '');
            }
        }
        return $rows;
    }

    private function LinkPanelCaption(): string
    {
        return $this->T('Links (%d)', count($this->DraftLinks()));
    }

    // ---------------------------------------------------------- Ausführen

    /** Beim Druck auf die Taste: verknüpftes Skript starten bzw. Variable ändern. Fehler landen als Warnung im Log. */
    private function RunLink(int $code): void
    {
        $link = $this->Links()[(string) $code] ?? null;
        if ($link === null) {
            return;
        }
        $target = (int) $link['Target'];
        try {
            if ($link['Type'] === 'script') {
                if (!IPS_ScriptExists($target)) {
                    throw new Exception($this->T('script %d does not exist', $target));
                }
                IPS_RunScriptEx($target, ['REMOTE' => $this->RemoteName(), 'KEY' => $this->KeyName($code), 'CODE' => $code, 'INSTANCE' => $this->InstanceID]);
                $this->SendDebug('Verknüpfung', 'Skript ' . $target . ' gestartet', 0);
                return;
            }
            if (!IPS_VariableExists($target)) {
                throw new Exception($this->T('variable %d does not exist', $target));
            }
            $value = $this->LinkValue($link, IPS_GetVariable($target)['VariableType'], GetValue($target));
            if (HasAction($target)) {
                RequestAction($target, $value);
            } else {
                SetValue($target, $value);
            }
            $this->SendDebug('Verknüpfung', IPS_GetName($target) . ' (' . $target . ') = ' . json_encode($value), 0);
        } catch (Throwable $e) {
            $this->LogMessage($this->T('Link of key „%s“ failed: %s', $this->KeyName($code), $e->getMessage()), KL_WARNING);
        }
    }

    /** Neuer Wert der Ziel-Variable aus Modus und aktuellem Wert. */
    private static function LinkValue(array $link, int $type, $current)
    {
        $mode = (string) ($link['Mode'] ?? '');
        switch ($type) {
            case VARIABLETYPE_BOOLEAN:
                return $mode === 'on' ? true : ($mode === 'off' ? false : !$current);
            case VARIABLETYPE_STRING:
                return (string) ($link['Text'] ?? '');
        }
        $value = (float) ($link['Value'] ?? 0);
        $min = (float) ($link['Min'] ?? 0);
        $max = (float) ($link['Max'] ?? 100);
        $new = $mode === 'up' ? (float) $current + $value : ($mode === 'down' ? (float) $current - $value : $value);
        $new = max($min, min($max, $new));
        return $type === VARIABLETYPE_INTEGER ? (int) round($new) : $new;
    }

    // ---------------------------------------------------------- Hilfen

    /** Gespeicherte Verknüpfungen (gelten beim Drücken): Code => [Type, Target, Mode, Value, Min, Max, Text]. */
    private function Links(): array
    {
        $saved = $this->ReadPropertyString('LinkList');
        if ($saved === '') {
            // noch nie gespeichert: Verknüpfungen aus Build 9–15 (Attribut) übernehmen
            $links = json_decode($this->ReadAttributeString('Links'), true);
            return is_array($links) ? $links : [];
        }
        $links = [];
        foreach (json_decode($saved, true) ?: [] as $row) {
            if (isset($row['Code'], $row['Type'], $row['Target'])) {
                $links[(string) (int) $row['Code']] = array_intersect_key($row, array_flip(self::LINK_FIELDS));
            }
        }
        return $links;
    }

    /** Entwurf im offenen Formular (Assistent, Papierkorb) – ohne Entwurf die gespeicherten Verknüpfungen. */
    private function DraftLinks(): array
    {
        $draft = json_decode($this->GetBuffer('LinkDraft'), true);
        return is_array($draft) ? $draft : $this->Links();
    }

    /** Entwurf merken, Text für die Seite „Gespeichert“, Liste im offenen Formular nachziehen (gespeichert wird mit „Änderungen übernehmen“). */
    private function SaveLinks(array $links, int $code, string $doneText): void
    {
        $this->SetBuffer('LinkDraft', (string) json_encode($links));
        $this->SetBuffer('LinkLast', (string) $code);
        $this->SetBuffer('LinkDone', $doneText);
        $this->UpdateFormField('LinkList', 'values', (string) json_encode($this->LinkRows()));
        $this->UpdateFormField('LinkPanel', 'caption', $this->LinkPanelCaption());
    }

    /** Ziele aller Verknüpfungen als Referenz anmelden – Symcon warnt dann beim Löschen eines Ziels. */
    private function SyncLinkReferences(): void
    {
        $wanted = [];
        foreach ($this->Links() as $link) {
            if ((int) ($link['Target'] ?? 0) >= 10000) {
                $wanted[(int) $link['Target']] = true;
            }
        }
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

    /** Verknüpfung als Klartext, z. B. „Licht Wohnzimmer umschalten“. */
    private function LinkText(array $link): string
    {
        $target = (int) ($link['Target'] ?? 0);
        if ($link['Type'] === 'script') {
            return IPS_ScriptExists($target) ? $this->T('run script %s', self::TargetLabel($target)) : $this->T('script %d is missing', $target);
        }
        if (!IPS_VariableExists($target)) {
            return $this->T('variable %d is missing', $target);
        }
        $label = self::TargetLabel($target);
        $type = IPS_GetVariable($target)['VariableType'];
        $digits = $type === VARIABLETYPE_FLOAT ? 2 : 0;
        $number = fn ($v) => number_format((float) $v, $digits, ',', '');
        switch ($link['Mode'] ?? '') {
            case 'on':
                return $this->T('switch %s on', $label);
            case 'off':
                return $this->T('switch %s off', $label);
            case 'toggle':
                return $this->T('toggle %s', $label);
            case 'up':
                return $this->T('raise %s by %s (up to %s)', $label, $number($link['Value']), $number($link['Max']));
            case 'down':
                return $this->T('lower %s by %s (down to %s)', $label, $number($link['Value']), $number($link['Min']));
        }
        return $type === VARIABLETYPE_STRING
            ? $this->T('set %s to „%s“', $label, (string) ($link['Text'] ?? ''))
            : $this->T('set %s to %s', $label, $number($link['Value']));
    }

    /** Ziel mit Name und ID, z. B. „Licht Wohnzimmer“ (12345) – damit eindeutig ist, wohin die Verknüpfung geht. */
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
}
