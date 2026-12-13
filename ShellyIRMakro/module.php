<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/ShellyIRCommon.php';
require_once __DIR__ . '/../libs/ShellyIRActions.php';

/*
 * ShellyIR Makro – ein Ablauf aus mehreren Schritten: IR-Tasten (aus beliebigen Fernbedienungen und Controllern),
 * Variablen ändern, Skripte starten, Pausen.
 * Autor: Peter Chrisben · Lizenz: CC BY-NC-SA 4.0
 *
 * Gestartet wird über die Variable „Ausführen“, SIRM_Run oder eine Verknüpfung einer Fernbedienung („Makro starten“).
 * Die Schritte laufen über einen Timer nacheinander ab – der Aufrufer wartet nicht, Symcon wird nicht blockiert.
 * Läuft das Makro schon, wird ein weiterer Start ignoriert.
 *
 * Schritte stehen in der Eigenschaft „Steps“ (Liste im Formular) und gelten wie alle Einstellungen erst mit
 * „Änderungen übernehmen“. Nach jedem Schritt wartet das Makro die Pause des Schritts („Pause danach“, Vorgabe aus
 * „Pause zwischen Schritten“). In der Liste: Reihenfolge per Drag & Drop, Bearbeiten (Dialog je Schritttyp), Papierkorb.
 * Der Assistent „Schritt hinzufügen“ arbeitet auf einem Entwurf (Buffer StepDraft), den Bearbeiten und Papierkorb
 * nachziehen. Nur das Verschieben meldet Symcon ohne neue Position – danach erst „Änderungen übernehmen“, dann weitere
 * Schritte hinzufügen (Buffer StepsMoved). Die Skripte des Assistenten sehen nur die Felder der eigenen Seite.
 */
class ShellyIRMakro extends IPSModule
{
    use ShellyIRActions;

    private const IR_GAP_SECONDS = 0.3;     // Mindestabstand zwischen zwei IR-Tasten direkt hintereinander, damit der Shelly mitkommt
    private const START_DELAY_MS = 10;      // Start im eigenen Timer-Durchlauf
    private const RUNNING_STALE = 3600;     // ein „läuft“ älter als das gilt als hängen geblieben
    private const PAUSE_MAX = 3600;
    private const DELAY_DEFAULT = 0.5;
    private const STEP_FIELDS = ['Id', 'Type', 'Target', 'Remote', 'Mode', 'Value', 'Min', 'Max', 'Text', 'Seconds', 'Delay'];

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('Steps', '[]');
        $this->RegisterPropertyFloat('DefaultDelay', self::DELAY_DEFAULT);
        $this->RegisterTimer('Step', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Step\', 0);');
        $this->RegisterVariableInteger('Run', $this->Translate('Run'), [
            'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
            'OPTIONS'      => json_encode([['Value' => 1, 'Caption' => $this->Translate('Run'), 'IconActive' => false, 'IconValue' => '', 'Color' => -1]])
        ], 1);
        $this->EnableAction('Run');
        $this->RegisterVariableString('Status', $this->Translate('Status'), '', 2);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetBuffer('StepDraft', '');   // Entwurf verworfen bzw. gespeichert
        $this->SetBuffer('StepsMoved', '');
        $ids = [];
        foreach ($this->Steps() as $step) {
            $ids = array_merge($ids, self::ActionReferences($step));
        }
        $this->SyncReferences($ids);
        if ($this->GetBuffer('Running') === '') {
            $this->SetValue('Status', $this->Translate('Ready'));
        }
        $this->SetStatus(IS_ACTIVE);
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Run':
                $this->SetValue('Run', 1);
                $this->Run();
                return;
            case 'Step':
                $this->NextSteps();
                return;
            case 'OpenStepWizard':
                // erst schließen, dann öffnen – sonst öffnet er nach dem ersten Mal nicht erneut
                $this->UpdateFormField('StepWizard', 'visible', false);
                $this->UpdateFormField('StepWizard', 'visible', true);
                return;
            case 'Rename':
                $this->Rename((string) $Value);
                return;
        }
        throw new Exception('Invalid ident: ' . $Ident);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $this->SetBuffer('StepDraft', '');   // frisch geöffnet (auch nach „Verwerfen“): Entwurf = gespeicherter Stand
        $this->SetBuffer('StepsMoved', '');
        $form['elements'][0]['caption'] = $this->OverviewText();
        foreach ($form['elements'] as &$item) {
            if (($item['name'] ?? '') === 'Steps') {
                $item['values'] = $this->StepRows();
            }
        }
        unset($item);
        foreach ($form['actions'] as &$action) {
            if (($action['name'] ?? '') === 'NameRow') {
                $action['items'][0]['value'] = IPS_GetName($this->InstanceID);
            }
        }
        unset($action);
        return json_encode(ShellyIRVersion::Append($form));
    }

    // ------------------------------------------------------------ öffentlich

    /** Makro starten. false, wenn es schon läuft oder keine Schritte hat. Die Schritte laufen im Hintergrund ab. */
    public function Run(): bool
    {
        $running = (int) $this->GetBuffer('Running');
        if ($running > 0 && time() - $running < self::RUNNING_STALE) {
            $this->SendDebug('Start', 'Läuft schon – ignoriert', 0);
            return false;
        }
        if ($this->Steps() === []) {
            $this->SetValue('Status', $this->Translate('No steps'));
            return false;
        }
        $this->SetBuffer('Running', (string) time());
        $this->SetBuffer('Index', '0');
        $this->SetValue('Status', $this->Translate('Running'));
        $this->SetTimerInterval('Step', self::START_DELAY_MS);
        return true;
    }

    // ------------------------------------------------ Assistent „Schritt hinzufügen“

    /** Seite „Art“: was der Schritt tun soll und an welcher Stelle er eingefügt wird. */
    public function WizardStepKindItems(): string
    {
        if ($this->GetBuffer('StepsMoved') !== '') {
            return (string) json_encode([
                ['type' => 'Label', 'caption' => $this->Translate('The order was changed – please click „Apply changes“ first, then add further steps.')],
                ['type' => 'RadioButtonGroup', 'name' => 'StepKind', 'caption' => '', 'visible' => false, 'value' => 'moved', 'options' => [['caption' => '', 'value' => 'moved']]],
                ['type' => 'Select', 'name' => 'StepPosition', 'caption' => '', 'visible' => false, 'value' => -1, 'options' => [['caption' => '', 'value' => -1]]]
            ]);
        }
        $positions = [['caption' => $this->Translate('At the end'), 'value' => -1]];
        foreach (array_values($this->DraftSteps()) as $i => $step) {
            $positions[] = ['caption' => $this->T('Before step %d: %s', $i + 1, $this->ActionText($step)), 'value' => $i];
        }
        return (string) json_encode([
            ['type' => 'RadioButtonGroup', 'name' => 'StepKind', 'caption' => $this->Translate('What should the step do?'), 'width' => '100%',
                'value' => $this->GetBuffer('StepKind') !== '' ? $this->GetBuffer('StepKind') : 'ir', 'options' => [
                    ['caption' => $this->Translate('Send an IR key'), 'value' => 'ir'],
                    ['caption' => $this->Translate('Change a variable (e.g. switch light, set scene)'), 'value' => 'variable'],
                    ['caption' => $this->Translate('Run a script'), 'value' => 'script']
                ]],
            ['type' => 'Select', 'name' => 'StepPosition', 'caption' => $this->Translate('Position'), 'width' => '100%', 'value' => -1, 'options' => $positions]
        ]);
    }

    public function WizardStepKind(string $Kind, int $Position): string
    {
        if ($this->GetBuffer('StepsMoved') !== '') {
            return $this->Translate('The order was changed – please click „Apply changes“ first, then add further steps.');
        }
        if (!in_array($Kind, ['ir', 'variable', 'script'], true)) {
            return $this->Translate('Please choose what should happen.');
        }
        $this->SetBuffer('StepKind', $Kind);
        $this->SetBuffer('StepPosition', (string) $Position);
        return '';
    }

    /** Seite „IR-Taste“: alle Tasten aller ShellyIR-Fernbedienungen, z. B. „LG TV“ (12345): Power. */
    public function WizardStepIrItems(): string
    {
        $options = $this->IrKeyOptions();
        if ($options === []) {
            return (string) json_encode([
                ['type' => 'Label', 'caption' => $this->Translate('No remote with keys found – create remotes in the configurator first.')],
                ['type' => 'Select', 'name' => 'StepKey', 'caption' => $this->Translate('Key'), 'visible' => false, 'value' => '', 'options' => [['caption' => '', 'value' => '']]]
            ]);
        }
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->Translate('Keys of all remotes – also of different Shelly IR Controllers.')],
            ['type' => 'Select', 'name' => 'StepKey', 'caption' => $this->Translate('Key'), 'width' => '100%', 'value' => $options[0]['value'], 'options' => $options]
        ]);
    }

    public function WizardStepSaveIr(string $Key): string
    {
        [$remote, $code] = array_map('intval', explode(':', $Key) + [0, 0]);
        if (!self::IsRemote($remote) || !isset(json_decode(SIRF_GetKeys($remote), true)[(string) $code])) {
            return $this->Translate('Please choose a key.');
        }
        return $this->AddStep(['Type' => 'ir', 'Remote' => $remote, 'Target' => $code]);
    }

    public function WizardStepVariableItems(): string
    {
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->Translate('If the variable has an action (e.g. a KNX light), the device is switched.')],
            ['type' => 'SelectVariable', 'name' => 'StepVariable', 'caption' => $this->Translate('Variable'), 'width' => '100%', 'value' => 0]
        ]);
    }

    public function WizardStepCheckVariable(int $Variable): string
    {
        if (!IPS_VariableExists($Variable)) {
            return $this->Translate('Please choose a variable.');
        }
        $this->SetBuffer('StepVariable', (string) $Variable);
        return '';
    }

    public function WizardStepHowItems(): string
    {
        $variable = (int) $this->GetBuffer('StepVariable');
        $header = IPS_VariableExists($variable) ? self::TargetLabel($variable) : '';
        return (string) json_encode($this->VariableActionItems('Step', $variable, [], $header));
    }

    public function WizardStepSaveVariable(string $Mode, float $Value, float $Min, float $Max, string $Text): string
    {
        $action = $this->VariableAction((int) $this->GetBuffer('StepVariable'), $Mode, $Value, $Min, $Max, $Text);
        return is_string($action) ? $action : $this->AddStep($action);
    }

    public function WizardStepScriptItems(): string
    {
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->Translate('The script receives MACRO and INSTANCE in $_IPS.')],
            ['type' => 'SelectScript', 'name' => 'StepScript', 'caption' => $this->Translate('Script'), 'width' => '100%', 'value' => 0]
        ]);
    }

    public function WizardStepSaveScript(int $Script): string
    {
        if (!IPS_ScriptExists($Script)) {
            return $this->Translate('Please choose a script.');
        }
        return $this->AddStep(['Type' => 'script', 'Target' => $Script]);
    }

    /** Seite „Gespeichert“ – „Weiter“ fügt den nächsten Schritt hinzu. */
    public function WizardStepDoneItems(): string
    {
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->GetBuffer('StepDone')],
            ['type' => 'Label', 'caption' => $this->Translate('It takes effect with „Apply changes“ at the bottom of the form.')],
            ['type' => 'Label', 'caption' => $this->Translate('Click „Next“ to add another step, otherwise „Done“.')]
        ]);
    }

    /** Papierkorb in der Schrittliste: nur den Entwurf nachziehen – gespeichert wird mit „Änderungen übernehmen“. */
    public function RemoveStep(string $Id): bool
    {
        $steps = $this->DraftSteps();
        $left = array_values(array_filter($steps, fn ($s) => (string) $s['Id'] !== $Id));
        if (count($left) === count($steps)) {
            return false;
        }
        $this->SetBuffer('StepDraft', (string) json_encode($left));
        $this->RefreshStepList();
        return true;
    }

    /** Verschieben in der Liste (Drag & Drop): Symcon nennt nur die verschobene Zeile, nicht die neue Stelle. */
    public function StepsReordered(): void
    {
        $this->SetBuffer('StepsMoved', '1');
    }

    /** Dialog „Bearbeiten“ eines Schritts – passend zum Typ. $Row: die Zeile als JSON. */
    public function StepEditForm(string $Row): string
    {
        $step = json_decode($Row, true) ?: [];
        $digits = 2;
        $items = [];
        switch ($step['Type'] ?? '') {
            case 'ir':
                // Fernbedienung und Taste in einem Feld – die Felder im Dialog können nicht aufeinander reagieren
                $current = (int) ($step['Remote'] ?? 0) . ':' . (int) ($step['Target'] ?? 0);
                $options = $this->IrKeyOptions();
                if (!in_array($current, array_column($options, 'value'), true)) {
                    array_unshift($options, ['caption' => $this->ActionText($step), 'value' => $current]);
                }
                $items[] = ['type' => 'Select', 'name' => 'IrKey', 'caption' => $this->Translate('Remote and key'), 'width' => '100%', 'options' => $options, 'value' => $current];
                break;
            case 'variable':
                $variable = (int) ($step['Target'] ?? 0);
                $type = IPS_VariableExists($variable) ? IPS_GetVariable($variable)['VariableType'] : VARIABLETYPE_BOOLEAN;
                $modes = [];
                foreach (self::$ACTION_MODES[$type] as $mode) {
                    $modes[] = ['caption' => $this->ModeCaption($mode), 'value' => $mode];
                }
                $number = $type === VARIABLETYPE_INTEGER || $type === VARIABLETYPE_FLOAT;
                $items[] = ['type' => 'SelectVariable', 'name' => 'Target', 'caption' => $this->Translate('Variable'), 'width' => '100%', 'value' => $variable];
                $items[] = ['type' => 'Select', 'name' => 'Mode', 'caption' => $this->Translate('What should happen?'), 'width' => '100%', 'options' => $modes,
                    'value' => (string) ($step['Mode'] ?? $modes[0]['value']), 'visible' => $type !== VARIABLETYPE_STRING];
                $items[] = ['type' => 'RowLayout', 'items' => [
                    ['type' => 'NumberSpinner', 'name' => 'Value', 'caption' => $this->Translate('Value or step'), 'digits' => $digits, 'width' => '250px', 'value' => (float) ($step['Value'] ?? 0), 'visible' => $number],
                    ['type' => 'NumberSpinner', 'name' => 'Min', 'caption' => $this->Translate('Lower limit'), 'digits' => $digits, 'width' => '250px', 'value' => (float) ($step['Min'] ?? 0), 'visible' => $number],
                    ['type' => 'NumberSpinner', 'name' => 'Max', 'caption' => $this->Translate('Upper limit'), 'digits' => $digits, 'width' => '250px', 'value' => (float) ($step['Max'] ?? 100), 'visible' => $number]
                ]];
                $items[] = ['type' => 'ValidationTextBox', 'name' => 'Text', 'caption' => $this->Translate('Text'), 'width' => '100%', 'value' => (string) ($step['Text'] ?? ''), 'visible' => $type === VARIABLETYPE_STRING];
                $items[] = ['type' => 'Label', 'caption' => $this->Translate('Another variable of a different type: remove the step and add it again.')];
                break;
            case 'script':
                $items[] = ['type' => 'SelectScript', 'name' => 'Target', 'caption' => $this->Translate('Script'), 'width' => '100%', 'value' => (int) ($step['Target'] ?? 0)];
                break;
            case 'pause':
                $items[] = ['type' => 'NumberSpinner', 'name' => 'Seconds', 'caption' => $this->Translate('Wait (seconds)'), 'digits' => 1, 'width' => '300px', 'value' => (float) ($step['Seconds'] ?? 1)];
                break;
        }
        $items[] = ['type' => 'NumberSpinner', 'name' => 'Delay', 'caption' => $this->Translate('Pause afterwards (seconds)'), 'digits' => 1, 'minimum' => 0,
            'maximum' => self::PAUSE_MAX, 'width' => '300px', 'value' => (float) ($step['Delay'] ?? $this->ReadPropertyFloat('DefaultDelay'))];
        return (string) json_encode($items);
    }

    /** Nach „Bearbeiten“: Entwurf nachziehen (über die Id des Schritts) und den Text in der Liste erneuern. */
    public function StepEdited(string $Row): bool
    {
        $row = json_decode($Row, true) ?: [];
        $steps = $this->DraftSteps();
        foreach ($steps as $i => $step) {
            if ((string) $step['Id'] === (string) ($row['Id'] ?? '')) {
                $steps[$i] = self::ApplyIrKey(array_intersect_key($row, array_flip(self::STEP_FIELDS)) + $step + ['IrKey' => $row['IrKey'] ?? '']);
                $this->SetBuffer('StepDraft', (string) json_encode($steps));
                $this->RefreshStepList();
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------ Ablauf

    /** Schritte ausführen bis zur nächsten Pause (dann weiter über den Timer) oder bis zum Ende. */
    private function NextSteps(): void
    {
        $this->SetTimerInterval('Step', 0);
        if ($this->GetBuffer('Running') === '') {
            return;
        }
        $steps = $this->Steps();
        $count = count($steps);
        $index = (int) $this->GetBuffer('Index');
        while ($index < $count) {
            $step = $steps[$index];
            $index++;
            $this->SetBuffer('Index', (string) $index);
            $text = $this->ActionText($step);
            $this->SetValue('Status', $this->T('Step %d of %d: %s', $index, $count, $text));
            $this->SendDebug('Schritt ' . $index, $text, 0);
            $wait = 0.0;
            if ($step['Type'] === 'pause') {
                $wait = (float) ($step['Seconds'] ?? 0);   // Warte-Schritt aus Build 17
            } else {
                try {
                    $this->ExecuteAction($step, ['MACRO' => IPS_GetName($this->InstanceID), 'INSTANCE' => $this->InstanceID]);
                } catch (Throwable $e) {
                    $this->LogMessage($this->T('Macro „%s“, step %d failed: %s', IPS_GetName($this->InstanceID), $index, $e->getMessage()), KL_WARNING);
                }
            }
            if ($index < $count) {
                $wait += $this->StepDelay($step);
                if ($step['Type'] === 'ir' && $steps[$index]['Type'] === 'ir') {
                    $wait = max($wait, self::IR_GAP_SECONDS);
                }
            }
            if ($wait > 0) {
                $this->SetTimerInterval('Step', max(50, (int) round($wait * 1000)));
                return;
            }
        }
        $this->SetBuffer('Running', '');
        $this->SetValue('Status', $this->T('Ready – last run %s', date('d.m. H:i:s')));
    }

    /** Pause nach einem Schritt; ohne eigene Angabe (Schritte aus Build 17) die Vorgabe des Makros. */
    private function StepDelay(array $step): float
    {
        $delay = $step['Delay'] ?? '';
        return $delay === '' || $delay === null ? $this->ReadPropertyFloat('DefaultDelay') : max(0.0, (float) $delay);
    }

    // ------------------------------------------------------------ Hilfen

    /** Gespeicherte Schritte in ihrer Reihenfolge. */
    private function Steps(): array
    {
        $steps = [];
        foreach (json_decode($this->ReadPropertyString('Steps'), true) ?: [] as $row) {
            if (isset($row['Type'])) {
                $steps[] = array_intersect_key(self::ApplyIrKey($row), array_flip(self::STEP_FIELDS));
            }
        }
        return $steps;
    }

    /** Auswahl „Fernbedienung (ID): Taste“ über alle ShellyIR-Fernbedienungen, Wert „Fernbedienung:Code“. */
    private function IrKeyOptions(): array
    {
        $options = [];
        foreach (IPS_GetInstanceListByModuleID(ShellyIRGuid::REMOTE) as $remote) {
            $keys = json_decode(SIRF_GetKeys($remote), true);
            foreach (is_array($keys) ? $keys : [] as $code => $name) {
                $options[] = ['caption' => IPS_GetName($remote) . ' (' . $remote . '): ' . $name, 'value' => $remote . ':' . $code];
            }
        }
        return $options;
    }

    /** Im Dialog „Bearbeiten“ gewählte Fernbedienung und Taste („Fernbedienung:Code“) in Remote/Target übernehmen. */
    private static function ApplyIrKey(array $step): array
    {
        if (($step['Type'] ?? '') === 'ir' && preg_match('/^(\d+):(\d+)$/', (string) ($step['IrKey'] ?? ''), $m)) {
            $step['Remote'] = (int) $m[1];
            $step['Target'] = (int) $m[2];
        }
        unset($step['IrKey']);
        return $step;
    }

    private function DraftSteps(): array
    {
        $draft = json_decode($this->GetBuffer('StepDraft'), true);
        return is_array($draft) ? $draft : $this->Steps();
    }

    /** Schritt in den Entwurf einfügen (an der gewählten Stelle) und die Liste im offenen Formular nachziehen. */
    private function AddStep(array $step): string
    {
        $steps = $this->DraftSteps();
        $step['Id'] = bin2hex(random_bytes(4));
        $step['Delay'] = $this->ReadPropertyFloat('DefaultDelay');
        $position = (int) $this->GetBuffer('StepPosition');
        if ($position < 0 || $position >= count($steps)) {
            $steps[] = $step;
            $number = count($steps);
        } else {
            array_splice($steps, $position, 0, [$step]);
            $number = $position + 1;
            $this->SetBuffer('StepPosition', (string) ($position + 1));   // nächster Schritt dahinter
        }
        $this->SetBuffer('StepDraft', (string) json_encode($steps));
        $this->SetBuffer('StepDone', $this->T('Step %d: %s', $number, $this->ActionText($step)));
        $this->RefreshStepList();
        return '';
    }

    /** Liste im offenen Formular aus dem Entwurf neu füllen – nicht nach einem Verschieben (das würde es zurücknehmen). */
    private function RefreshStepList(): void
    {
        if ($this->GetBuffer('StepsMoved') === '') {
            $this->UpdateFormField('Steps', 'values', (string) json_encode($this->StepRows()));
        }
        $this->UpdateFormField('Overview', 'caption', $this->OverviewText());
    }

    /** Umbenennen auf Knopfdruck (der Name gehört dem Benutzer – das Modul ändert ihn nur auf ausdrücklichen Wunsch). */
    private function Rename(string $name): void
    {
        $name = trim($name);
        if ($name === '') {
            $this->UpdateFormField('NameResult', 'caption', $this->Translate('Please enter a name.'));
            return;
        }
        IPS_SetName($this->InstanceID, $name);
        $this->UpdateFormField('NameResult', 'caption', $this->T('Renamed to „%s“.', $name));
    }

    /** Ungefähre Dauer eines Durchlaufs: Pausen zwischen den Schritten (mit Mindestabstand IR → IR), ohne die Pause nach dem letzten. */
    private function Duration(array $steps): float
    {
        $steps = array_values($steps);
        $total = 0.0;
        foreach ($steps as $i => $step) {
            if ($step['Type'] === 'pause') {
                $total += (float) ($step['Seconds'] ?? 0);
            }
            if (isset($steps[$i + 1])) {
                $wait = $this->StepDelay($step);
                if ($step['Type'] === 'ir' && $steps[$i + 1]['Type'] === 'ir') {
                    $wait = max($wait, self::IR_GAP_SECONDS);
                }
                $total += $wait;
            }
        }
        return $total;
    }

    private static function Seconds(float $seconds): string
    {
        return number_format($seconds, 1, ',', '.') . ' s';
    }

    /** Zeilen der Schrittliste (Entwurf): Nr und Text zur Anzeige, dazu die gespeicherten Felder. */
    private function StepRows(): array
    {
        $rows = [];
        foreach (array_values($this->DraftSteps()) as $i => $step) {
            $step['Delay'] = $this->StepDelay($step);
            $rows[] = ['Nr' => $i + 1, 'Step' => $this->ActionText($step), 'DelayText' => self::Seconds((float) $step['Delay'])] + $step + array_fill_keys(self::STEP_FIELDS, '')
                + ['IrKey' => $step['Type'] === 'ir' ? (int) $step['Remote'] . ':' . (int) $step['Target'] : ''];
        }
        return $rows;
    }

    /** Überblick aus dem Entwurf – zeigt Änderungen sofort, auch vor „Änderungen übernehmen“. */
    private function OverviewText(): string
    {
        $steps = $this->DraftSteps();
        return $steps === []
            ? $this->Translate('No steps yet – add them with „Add step“ below.')
            : $this->T('%d steps · duration approx. %s · start with the variable „Run“, SIRM_Run or a key of a remote („Start a macro“).', count($steps), self::Seconds($this->Duration($steps)));
    }

    private function T(string $text, ...$args): string
    {
        $text = $this->Translate($text);
        return count($args) > 0 ? vsprintf($text, $args) : $text;
    }
}
