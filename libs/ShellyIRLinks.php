<?php

declare(strict_types=1);

/*
 * ShellyIR – Verknüpfungen: Was beim Druck auf eine Taste direkt passieren soll (Skript, Variable oder Makro).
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
    use ShellyIRActions;

    // gespeicherte Felder je Verknüpfung (Typen script, variable, macro – siehe ShellyIRActions)
    private const LINK_FIELDS = ['Type', 'Target', 'Mode', 'Value', 'Min', 'Max', 'Text'];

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
            $options[] = ['caption' => (string) $key['name'] . ($link !== null ? ' → ' . $this->ActionText($link) : ''), 'value' => (int) $code];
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
            ['caption' => $this->Translate('Run a script'), 'value' => 'script'],
            ['caption' => $this->Translate('Start a macro (sequence of several steps)'), 'value' => 'macro']
        ];
        $items = [];
        if ($link !== null) {
            $items[] = ['type' => 'Label', 'caption' => $this->T('Currently: %s', $this->ActionText($link))];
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
            return in_array($Kind, ['variable', 'script', 'macro'], true) ? '' : $this->Translate('Please choose what should happen.');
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
        $this->SaveLinks($links, $Key, $this->T('„%s“ → %s', $this->KeyName($Key), $this->ActionText($link)));
        return '';
    }

    /** Seite „Makro“: alle ShellyIR-Makros zur Auswahl. */
    public function WizardLinkMacroItems(): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        $link = $this->DraftLinks()[(string) $Key] ?? [];
        $options = $this->MacroOptions();
        if ($options === []) {
            return (string) json_encode([
                ['type' => 'Label', 'caption' => $this->Translate('There are no macros yet – create one in the configurator with „New macro“.')],
                ['type' => 'Select', 'name' => 'LinkMacro', 'caption' => $this->Translate('Macro'), 'visible' => false, 'value' => 0, 'options' => [['caption' => '', 'value' => 0]]]
            ]);
        }
        $current = ($link['Type'] ?? '') === 'macro' ? (int) $link['Target'] : 0;
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->Translate('A macro runs several steps one after the other – IR keys, variables, scripts and pauses.')],
            ['type' => 'Select', 'name' => 'LinkMacro', 'caption' => $this->Translate('Macro'), 'width' => '100%',
                'value' => in_array($current, array_column($options, 'value'), true) ? $current : $options[0]['value'], 'options' => $options]
        ]);
    }

    public function WizardLinkSaveMacro(int $Macro): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        if (!self::IsMacro($Macro)) {
            return $this->Translate('Please choose a macro.');
        }
        $link = ['Type' => 'macro', 'Target' => $Macro];
        $links = $this->DraftLinks();
        $links[(string) $Key] = $link;
        $this->SaveLinks($links, $Key, $this->T('„%s“ → %s', $this->KeyName($Key), $this->ActionText($link)));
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
    /** Seite „Aktion“ – was mit der Variable passieren soll, je nach Typ. */
    public function WizardLinkHowItems(): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        $Variable = (int) $this->GetBuffer('LinkVariable');
        $header = $this->T('„%s“ → %s', $this->KeyName($Key), IPS_VariableExists($Variable) ? self::TargetLabel($Variable) : '');
        return (string) json_encode($this->VariableActionItems('Link', $Variable, $this->DraftLinks()[(string) $Key] ?? [], $header));
    }

    public function WizardLinkSaveVariable(string $Mode, float $Value, float $Min, float $Max, string $Text): string
    {
        $Key = (int) $this->GetBuffer('LinkKey');
        $link = $this->VariableAction((int) $this->GetBuffer('LinkVariable'), $Mode, $Value, $Min, $Max, $Text);
        if (is_string($link)) {
            return $link;
        }
        $links = $this->DraftLinks();
        $links[(string) $Key] = $link;
        $this->SaveLinks($links, $Key, $this->T('„%s“ → %s', $this->KeyName($Key), $this->ActionText($link)));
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
                $rows[] = ['Key' => $this->KeyName((int) $code), 'Link' => $this->ActionText($link), 'Code' => (int) $code]
                    + $link + array_fill_keys(self::LINK_FIELDS, '');
            }
        }
        // Verknüpfungen von Tasten, die es nicht mehr gibt, bleiben erhalten (Taste kann wieder angelernt werden)
        foreach ($links as $code => $link) {
            if (!isset($this->Remote()['keys'][(string) $code])) {
                $rows[] = ['Key' => $this->T('Key %d (missing)', (int) $code), 'Link' => $this->ActionText($link), 'Code' => (int) $code]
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

    /** Beim Druck auf die Taste: Verknüpfung ausführen. Fehler landen als Warnung im Log. */
    private function RunLink(int $code): void
    {
        $link = $this->Links()[(string) $code] ?? null;
        if ($link === null) {
            return;
        }
        try {
            $this->ExecuteAction($link, ['REMOTE' => $this->RemoteName(), 'KEY' => $this->KeyName($code), 'CODE' => $code, 'INSTANCE' => $this->InstanceID]);
            $this->SendDebug('Verknüpfung', $this->KeyName($code) . ': ' . $this->ActionText($link), 0);
        } catch (Throwable $e) {
            $this->LogMessage($this->T('Link of key „%s“ failed: %s', $this->KeyName($code), $e->getMessage()), KL_WARNING);
        }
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
        $ids = [];
        foreach ($this->Links() as $link) {
            $ids = array_merge($ids, self::ActionReferences($link));
        }
        $this->SyncReferences($ids);
    }
}
