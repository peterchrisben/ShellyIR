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
 * „Änderungen übernehmen“. Der Assistent „Schritt hinzufügen“ arbeitet bis dahin auf einem Entwurf (Buffer StepDraft).
 * Die Skripte des Assistenten sehen nur die Felder der eigenen Seite; Zwischenstände merkt sich das Modul (Buffer).
 */
class ShellyIRMakro extends IPSModule
{
    use ShellyIRActions;

    private const IR_GAP_MS = 300;          // Abstand zwischen zwei IR-Tasten direkt hintereinander, damit der Shelly mitkommt
    private const START_DELAY_MS = 10;      // Start im eigenen Timer-Durchlauf
    private const RUNNING_STALE = 3600;     // ein „läuft“ älter als das gilt als hängen geblieben
    private const PAUSE_MAX = 3600;
    private const STEP_FIELDS = ['Id', 'Type', 'Target', 'Remote', 'Mode', 'Value', 'Min', 'Max', 'Text', 'Seconds'];

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('Steps', '[]');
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
        }
        throw new Exception('Invalid ident: ' . $Ident);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $this->SetBuffer('StepDraft', '');   // frisch geöffnet (auch nach „Verwerfen“): Entwurf = gespeicherter Stand
        $form['elements'][0]['caption'] = $this->OverviewText();
        foreach ($form['elements'] as &$item) {
            if (($item['name'] ?? '') === 'Steps') {
                $item['values'] = $this->StepRows();
            }
        }
        unset($item);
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
        $positions = [['caption' => $this->Translate('At the end'), 'value' => -1]];
        foreach (array_values($this->DraftSteps()) as $i => $step) {
            $positions[] = ['caption' => $this->T('Before step %d: %s', $i + 1, $this->ActionText($step)), 'value' => $i];
        }
        return (string) json_encode([
            ['type' => 'RadioButtonGroup', 'name' => 'StepKind', 'caption' => $this->Translate('What should the step do?'), 'width' => '100%',
                'value' => $this->GetBuffer('StepKind') !== '' ? $this->GetBuffer('StepKind') : 'ir', 'options' => [
                    ['caption' => $this->Translate('Send an IR key'), 'value' => 'ir'],
                    ['caption' => $this->Translate('Change a variable (e.g. switch light, set scene)'), 'value' => 'variable'],
                    ['caption' => $this->Translate('Run a script'), 'value' => 'script'],
                    ['caption' => $this->Translate('Wait'), 'value' => 'pause']
                ]],
            ['type' => 'Select', 'name' => 'StepPosition', 'caption' => $this->Translate('Position'), 'width' => '100%', 'value' => -1, 'options' => $positions]
        ]);
    }

    public function WizardStepKind(string $Kind, int $Position): string
    {
        if (!in_array($Kind, ['ir', 'variable', 'script', 'pause'], true)) {
            return $this->Translate('Please choose what should happen.');
        }
        $this->SetBuffer('StepKind', $Kind);
        $this->SetBuffer('StepPosition', (string) $Position);
        return '';
    }

    /** Seite „IR-Taste“: alle Tasten aller ShellyIR-Fernbedienungen, z. B. „LG TV“ (12345): Power. */
    public function WizardStepIrItems(): string
    {
        $options = [];
        foreach (IPS_GetInstanceListByModuleID(ShellyIRGuid::REMOTE) as $remote) {
            $keys = json_decode(SIRF_GetKeys($remote), true);
            foreach (is_array($keys) ? $keys : [] as $code => $name) {
                $options[] = ['caption' => IPS_GetName($remote) . ' (' . $remote . '): ' . $name, 'value' => $remote . ':' . $code];
            }
        }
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

    public function WizardStepPauseItems(): string
    {
        return (string) json_encode([
            ['type' => 'NumberSpinner', 'name' => 'StepSeconds', 'caption' => $this->Translate('Seconds'), 'digits' => 1, 'minimum' => 0.1,
                'maximum' => self::PAUSE_MAX, 'width' => '180px', 'value' => 1]
        ]);
    }

    public function WizardStepSavePause(float $Seconds): string
    {
        if ($Seconds <= 0 || $Seconds > self::PAUSE_MAX) {
            return $this->T('Please enter between 0.1 and %d seconds.', self::PAUSE_MAX);
        }
        return $this->AddStep(['Type' => 'pause', 'Seconds' => round($Seconds, 1)]);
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
        $this->UpdateFormField('Steps', 'values', (string) json_encode($this->StepRows()));
        return true;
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
            if ($step['Type'] === 'pause') {
                $this->SetTimerInterval('Step', max(100, (int) round((float) $step['Seconds'] * 1000)));
                return;
            }
            try {
                $this->ExecuteAction($step, ['MACRO' => IPS_GetName($this->InstanceID), 'INSTANCE' => $this->InstanceID]);
            } catch (Throwable $e) {
                $this->LogMessage($this->T('Macro „%s“, step %d failed: %s', IPS_GetName($this->InstanceID), $index, $e->getMessage()), KL_WARNING);
            }
            if ($step['Type'] === 'ir' && ($steps[$index]['Type'] ?? '') === 'ir') {
                $this->SetTimerInterval('Step', self::IR_GAP_MS);
                return;
            }
        }
        $this->SetBuffer('Running', '');
        $this->SetValue('Status', $this->T('Ready – last run %s', date('d.m. H:i:s')));
    }

    // ------------------------------------------------------------ Hilfen

    /** Gespeicherte Schritte in ihrer Reihenfolge. */
    private function Steps(): array
    {
        $steps = [];
        foreach (json_decode($this->ReadPropertyString('Steps'), true) ?: [] as $row) {
            if (isset($row['Type'])) {
                $steps[] = array_intersect_key($row, array_flip(self::STEP_FIELDS));
            }
        }
        return $steps;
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
        $this->UpdateFormField('Steps', 'values', (string) json_encode($this->StepRows()));
        return '';
    }

    /** Zeilen der Schrittliste (Entwurf): Nr und Text zur Anzeige, dazu die gespeicherten Felder. */
    private function StepRows(): array
    {
        $rows = [];
        foreach (array_values($this->DraftSteps()) as $i => $step) {
            $rows[] = ['Nr' => $i + 1, 'Step' => $this->ActionText($step)] + $step + array_fill_keys(self::STEP_FIELDS, '');
        }
        return $rows;
    }

    private function OverviewText(): string
    {
        $count = count($this->Steps());
        return $count === 0
            ? $this->Translate('No steps yet – add them with „Add step“ below.')
            : $this->T('%d steps · start with the variable „Run“, SIRM_Run or a key of a remote („Start a macro“).', $count);
    }

    private function T(string $text, ...$args): string
    {
        $text = $this->Translate($text);
        return count($args) > 0 ? vsprintf($text, $args) : $text;
    }
}
