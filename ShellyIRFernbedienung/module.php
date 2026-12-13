<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/ShellyIRCommon.php';
require_once __DIR__ . '/../libs/ShellyIRActions.php';
require_once __DIR__ . '/../libs/ShellyIRLinks.php';

/*
 * ShellyIR Fernbedienung – eine im Shelly IR Controller gespeicherte Fernbedienung mit ihren Tasten
 * Autor: Peter Chrisben · Lizenz: CC BY-NC-SA 4.0
 *
 * Jede ausgewählte Taste bekommt eine Variable. Bei jedem Druck auf die echte Fernbedienung wird sie
 * aktualisiert (auch wenn dieselbe Taste mehrmals hintereinander kommt) – daran hängen Ereignisse in Symcon.
 * Mit „Senden erlauben“ wird jede Tasten-Variable zum Knopf, der den Code über den Controller sendet.
 */
class ShellyIRFernbedienung extends IPSModule
{
    use ShellyIRLinks;

    private const STATUS_NOT_IN_DEVICE = 201;
    private const KEY_PREFIX = 'Key';
    private const POSITION_FIRST_KEY = 10;
    private const SENT_ECHO_SECONDS = 3;   // so lange gilt die Meldung „gesendet“ des Geräts als Echo des eigenen Sendens
    private const LEARN_SECONDS = 15;      // Anlernen: so lange wird nach „Weiter“ auf die Taste gewartet

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyInteger('RemoteID', 0);
        $this->RegisterPropertyBoolean('AllowSend', false);
        // Auswahl der Tasten-Variablen: [{Show, Code}] – Tasten ohne Eintrag werden angelegt
        $this->RegisterPropertyString('KeySelection', '[]');
        // Verknüpfungen (Liste „Verknüpfungen“) – leer = noch nie gespeichert, dann gilt das Attribut aus Build 9–15
        $this->RegisterPropertyString('LinkList', '');

        // Zuletzt bekannte Fernbedienung und Tasten (auch ohne Verbindung zum Controller verfügbar)
        $this->RegisterAttributeString('Remote', '{}');
        // Verknüpfungen je Taste (Assistent „Tasten verknüpfen“) – gelten sofort, ohne „Änderungen übernehmen“
        $this->RegisterAttributeString('Links', '{}');

        // Fernbedienung nachladen, sobald der Controller verbunden bzw. aktiv ist (eigener Thread, nicht aus MessageSink)
        $this->RegisterTimer('Load', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'LoadRemote\', 0);');

        $this->ConnectParent(ShellyIRGuid::CONTROLLER);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        // Beim Anlegen aus dem Konfigurator ist die Instanz in ApplyChanges oft noch nicht mit dem Controller verbunden
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $this->WatchParentStatus();
        $this->SetBuffer('LinkDraft', '');   // Entwurf verworfen bzw. gespeichert – ab jetzt gelten die gespeicherten
        $this->SyncLinkReferences();
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $remoteID = $this->ReadPropertyInteger('RemoteID');
        $this->SetReceiveDataFilter('.*"Device":' . $remoteID . '[,}].*');

        $this->RegisterVariableString('LastKey', $this->Translate('Last key'), '', 1);
        // Gesendete Tasten getrennt von den empfangenen: Ereignisse auf den Tasten-Variablen reagieren nur auf die echte Fernbedienung
        $this->RegisterVariableString('LastSent', $this->Translate('Last sent'), '', 2);

        if ($remoteID === 0) {
            $this->SetStatus(IS_INACTIVE);
            return;
        }
        $this->LoadRemote();
        $this->UpdateVariables();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
                $this->ApplyChanges();
                break;
            case FM_CONNECT:
            case FM_DISCONNECT:
                $this->WatchParentStatus();
                $this->SetTimerInterval('Load', 1000);
                break;
            case IM_CHANGESTATUS:
                if ($SenderID === (int) $this->GetBuffer('Parent') && ($Data[0] ?? 0) === IS_ACTIVE) {
                    $this->SetTimerInterval('Load', 1000);
                }
                break;
        }
    }

    /** Status des Controllers beobachten: Wird er aktiv, Fernbedienung und Tasten (neu) laden. */
    private function WatchParentStatus(): void
    {
        $old = (int) $this->GetBuffer('Parent');
        $new = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($old === $new) {
            return;
        }
        if ($old > 0) {
            $this->UnregisterMessage($old, IM_CHANGESTATUS);
        }
        if ($new > 0) {
            $this->RegisterMessage($new, IM_CHANGESTATUS);
        }
        $this->SetBuffer('Parent', (string) $new);
    }

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if ((int) ($data['Device'] ?? -1) !== $this->ReadPropertyInteger('RemoteID')) {
            return '';
        }
        switch ($data['Event'] ?? '') {
            case 'receive':
                $this->KeyPressed((int) $data['Code']);
                break;
            case 'emit':
                $this->KeySent((int) $data['Code']);
                break;
            case 'inventory':
                // Fernbedienung im Gerät geändert (Taste angelernt, umbenannt, gelöscht)
                $this->LoadRemote();
                $this->UpdateVariables();
                $this->RefreshForm();
                break;
        }
        return '';
    }

    public function RequestAction($Ident, $Value)
    {
        if (str_starts_with($Ident, self::KEY_PREFIX)) {
            if (!$this->ReadPropertyBoolean('AllowSend')) {
                throw new Exception($this->Translate('Sending is not allowed for this remote'));
            }
            $this->Emit((int) substr($Ident, strlen(self::KEY_PREFIX)), true);
            return;
        }
        switch ($Ident) {
            case 'LoadRemote':
                $this->SetTimerInterval('Load', 0);
                if ($this->ReadPropertyInteger('RemoteID') > 0) {
                    $this->LoadRemote();
                    $this->UpdateVariables();
                }
                return;
            case 'TestSend':
                $code = (int) $Value;
                if ($code <= 0) {
                    $this->UpdateFormField('TestResult', 'caption', $this->Translate('Please choose a key first.'));
                    return;
                }
                $ok = $this->Emit($code, false);
                $this->UpdateFormField('TestResult', 'caption', $ok
                    ? $this->T('„%s“ sent.', $this->KeyName($code))
                    : $this->T('Sending „%s“ failed – see messages.', $this->KeyName($code)));
                return;
            case 'OpenLearnWizard':
            case 'OpenLinkWizard':
                // erst schließen, dann öffnen – sonst öffnet das Fenster nach dem ersten Mal nicht erneut
                $popup = $Ident === 'OpenLearnWizard' ? 'LearnWizard' : 'LinkWizard';
                $this->UpdateFormField($popup, 'visible', false);
                $this->UpdateFormField($popup, 'visible', true);
                return;
            case 'Rename':
                // der Name gehört dem Benutzer – nur auf ausdrücklichen Knopfdruck ändern
                $name = trim((string) $Value);
                if ($name === '') {
                    $this->UpdateFormField('NameResult', 'caption', $this->Translate('Please enter a name.'));
                    return;
                }
                IPS_SetName($this->InstanceID, $name);
                $this->UpdateFormField('NameResult', 'caption', $this->T('Renamed to „%s“.', $name));
                return;
            case 'SelectAll':
                $this->UpdateFormField('KeySelection', 'values', json_encode($this->SelectionRows((bool) $Value)));
                return;
        }
        throw new Exception('Invalid ident: ' . $Ident);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $this->SetBuffer('LinkDraft', '');   // frisch geöffnet (auch nach „Verwerfen“): Entwurf = gespeicherter Stand
        $remote = $this->Remote();
        $fill = [
            'Overview'     => ['caption' => $this->OverviewText($remote)],
            'KeySelection' => ['values' => $this->SelectionRows(null)],
            'TestKey'      => ['options' => $this->KeyOptions($remote)],
            'LinkList'     => ['values' => $this->LinkRows()],
            'LinkPanel'    => ['caption' => $this->LinkPanelCaption()],
            'InstanceName' => ['value' => IPS_GetName($this->InstanceID)]
        ];
        $form['elements'] = self::FillForm($form['elements'], $fill);
        $form['actions'] = self::FillForm($form['actions'], $fill);
        return json_encode(ShellyIRVersion::Append($form));
    }

    /** Offenes Formular nachziehen (Überblick, Tastenliste, Test senden) – ohne Neuladen, damit ein offener Assistent bleibt. */
    private function RefreshForm(): void
    {
        $remote = $this->Remote();
        $this->UpdateFormField('Overview', 'caption', $this->OverviewText($remote));
        $this->UpdateFormField('KeySelection', 'values', json_encode($this->SelectionRows(null)));
        $this->UpdateFormField('TestKey', 'options', json_encode($this->KeyOptions($remote)));
        $this->UpdateFormField('LinkList', 'values', json_encode($this->LinkRows()));
        $this->UpdateFormField('LinkPanel', 'caption', $this->LinkPanelCaption());
    }

    /** Felder per Name füllen – auch in ExpansionPanel und RowLayout. */
    private static function FillForm(array $items, array $fill): array
    {
        foreach ($items as &$item) {
            if (isset($item['name'], $fill[$item['name']])) {
                $item = array_merge($item, $fill[$item['name']]);
            }
            if (isset($item['items']) && is_array($item['items'])) {
                $item['items'] = self::FillForm($item['items'], $fill);
            }
        }
        unset($item);
        return $items;
    }

    // ------------------------------------------------------------ öffentlich

    /** Taste senden – Name wie im Gerät (z. B. „Power“), Groß-/Kleinschreibung egal. Unabhängig von „Senden erlauben“. */
    public function SendKey(string $Name): bool
    {
        foreach ($this->Remote()['keys'] ?? [] as $code => $key) {
            if (strcasecmp((string) $key['name'], trim($Name)) === 0) {
                return $this->Emit((int) $code, false);
            }
        }
        $this->LogMessage($this->T('Key „%s“ not found on remote %s', $Name, $this->RemoteName()), KL_WARNING);
        return false;
    }

    /** Taste über ihre Code-ID senden (z. B. aus einem ShellyIR-Makro). Unabhängig von „Senden erlauben“. */
    public function SendCode(int $Code): bool
    {
        if (!isset($this->Remote()['keys'][(string) $Code])) {
            $this->LogMessage($this->T('Key %d not found on remote %s', $Code, $this->RemoteName()), KL_WARNING);
            return false;
        }
        return $this->Emit($Code, false);
    }

    /** Tasten dieser Fernbedienung als JSON: {"<Code-ID>": "<Name>"} – z. B. für die Auswahl im Makro. */
    public function GetKeys(): string
    {
        $keys = [];
        foreach ($this->Remote()['keys'] ?? [] as $code => $key) {
            $keys[(string) $code] = (string) $key['name'];
        }
        return (string) json_encode($keys);
    }

    /** Fernbedienung und Tasten neu vom Controller holen und die Variablen anpassen. */
    public function Refresh(): bool
    {
        $ok = $this->LoadRemote(true);
        $this->UpdateVariables();
        $this->RefreshForm();
        return $ok;
    }

    // ------------------------------------------------- Anlern-Assistent
    // Die Skripte des Assistenten (Symcon 9.1) laufen außerhalb des Moduls und rufen diese Funktionen auf.

    /** Seite „Taste drücken“: bis zu 15 s auf ein Signal warten. Leer = erkannt, sonst Meldung für den Assistenten. */
    public function WizardListen(): string
    {
        if ($this->ReadPropertyInteger('RemoteID') === 0) {
            return $this->Translate('Please create this instance with the ShellyIR Konfigurator.');
        }
        if (!$this->HasActiveParent()) {
            return $this->Translate('No connection to the ShellyIR Controller');
        }
        $answer = json_decode((string) $this->SendDataToParent(json_encode([
            'DataID'   => ShellyIRGuid::TO_CONTROLLER,
            'Function' => 'WaitRaw',
            'Timeout'  => self::LEARN_SECONDS
        ])), true);
        if (($answer['OK'] ?? false) !== true) {
            $message = (string) ($answer['Message'] ?? '');
            return $this->T('%s Press „Next“ again and then the key within %d seconds.', $message, self::LEARN_SECONDS);
        }
        $this->SetBuffer('Learned', (string) json_encode($answer));
        $this->SendDebug('Anlernen', 'Signal: ' . count($answer['Timings']) . ' Werte, ' . ($answer['Protocol'] ?: 'unbekanntes Protokoll'), 0);
        return '';
    }

    /** Seite „Name“: was erkannt wurde und das Namensfeld (als JSON-Liste von Formularfeldern). */
    public function WizardLearnedItems(): string
    {
        $learned = json_decode($this->GetBuffer('Learned'), true);
        $items = [];
        if (!is_array($learned)) {
            $items[] = ['type' => 'Label', 'caption' => $this->Translate('No signal received.')];
            return (string) json_encode($items);
        }
        $items[] = ['type' => 'Label', 'caption' => (string) $learned['Protocol'] !== ''
            ? $this->T('Received: %s', $learned['Protocol'])
            : $this->T('Received: signal with %d values (protocol not recognised – it is stored as it is).', count($learned['Timings']))];
        if (is_array($learned['Known'] ?? null)) {
            $items[] = ['type' => 'Label', 'caption' => $this->T('This key is already stored as „%s“ (remote %s). You can store it here under its own name anyway.', $learned['Known']['Name'], $learned['Known']['Remote'])];
        }
        $items[] = ['type' => 'ValidationTextBox', 'name' => 'WizardKeyName', 'caption' => $this->Translate('Name of the key'), 'value' => ''];
        return (string) json_encode($items);
    }

    /** Seite „Name“ bestätigt: Taste im Gerät speichern. Leer = gespeichert, sonst Meldung für den Assistenten. */
    public function WizardStore(string $Name): string
    {
        $name = trim($Name);
        if ($name === '') {
            return $this->Translate('Please enter a name for the key.');
        }
        foreach ($this->Remote()['keys'] ?? [] as $key) {
            if (strcasecmp((string) $key['name'], $name) === 0) {
                return $this->T('A key „%s“ already exists on this remote.', $name);
            }
        }
        $learned = json_decode($this->GetBuffer('Learned'), true);
        if (!is_array($learned)) {
            return $this->Translate('No signal received.');
        }
        $answer = json_decode((string) $this->SendDataToParent(json_encode([
            'DataID'   => ShellyIRGuid::TO_CONTROLLER,
            'Function' => 'StoreCode',
            'Device'   => $this->ReadPropertyInteger('RemoteID'),
            'Name'     => $name,
            'Timings'  => $learned['Timings']
        ])), true);
        if (($answer['OK'] ?? false) !== true) {
            return $this->T('Storing failed: %s', (string) ($answer['Message'] ?? ''));
        }
        $this->SetBuffer('Learned', '');
        $this->SetBuffer('Stored', $name);
        $this->SendDebug('Anlernen', 'Gespeichert: ' . $name . ' (' . (int) ($answer['Code'] ?? 0) . ')', 0);
        $this->LoadRemote();
        $this->UpdateVariables();
        $this->RefreshForm();
        return '';
    }

    /** Seite „Gespeichert“: Bestätigung; „Weiter“ führt zur nächsten Taste, „Fertig“ (Schließen-Knopf) beendet. */
    public function WizardStoredItems(): string
    {
        return (string) json_encode([
            ['type' => 'Label', 'caption' => $this->T('„%s“ is stored in the device – the variable is created.', $this->GetBuffer('Stored'))],
            ['type' => 'Label', 'caption' => $this->Translate('Click „Next“ to learn another key, otherwise „Done“.')]
        ]);
    }

    // ------------------------------------------------------------- Empfang

    private function KeyPressed(int $code): void
    {
        $name = $this->KeyName($code);
        $this->SendDebug('Taste', $name . ' (' . $code . ')', 0);
        $ident = self::KEY_PREFIX . $code;
        if (@$this->GetIDForIdent($ident)) {
            $this->SetValue($ident, 1);   // jeder Druck aktualisiert – auch dieselbe Taste mehrmals hintereinander
        }
        $this->SetValue('LastKey', $name);
        $this->RunLink($code);
    }

    // ------------------------------------------------------------- Senden

    /** Gesendete Taste anzeigen. Kommt die Meldung des Geräts zu einer gerade von hier gesendeten Taste, nicht doppelt. */
    private function KeySent(int $code): void
    {
        [$lastCode, $lastTime] = array_pad(explode('|', $this->GetBuffer('JustSent')), 2, '0');
        if ((int) $lastCode === $code && microtime(true) - (float) $lastTime < self::SENT_ECHO_SECONDS) {
            $this->SetBuffer('JustSent', '');
            return;
        }
        $this->SendDebug('Gesendet (Gerät)', $this->KeyName($code) . ' (' . $code . ')', 0);
        $this->SetValue('LastSent', $this->KeyName($code));
    }

    private function Emit(int $code, bool $throw): bool
    {
        if (!$this->HasActiveParent()) {
            $message = $this->Translate('No connection to the ShellyIR Controller');
        } else {
            // vorab merken: die Meldung „gesendet“ des Geräts (KeySent) kann vor oder nach der Antwort kommen –
            // sie wird übersprungen, „Zuletzt gesendet“ setzt dieser Aufruf genau einmal
            $this->SetBuffer('JustSent', $code . '|' . microtime(true));
            $answer = json_decode((string) $this->SendDataToParent(json_encode([
                'DataID'   => ShellyIRGuid::TO_CONTROLLER,
                'Function' => 'Emit',
                'Code'     => $code
            ])), true);
            if (($answer['OK'] ?? false) === true) {
                $this->SendDebug('Gesendet', $this->KeyName($code) . ' (' . $code . ')', 0);
                $this->SetValue('LastSent', $this->KeyName($code));
                return true;
            }
            $this->SetBuffer('JustSent', '');
            $message = (string) ($answer['Message'] ?? '');
        }
        $text = $this->T('Sending „%s“ failed: %s', $this->KeyName($code), $message);
        $this->LogMessage($text, KL_WARNING);
        if ($throw) {
            throw new Exception($text);
        }
        return false;
    }

    // ----------------------------------------- Fernbedienung und Variablen

    /** Fernbedienung und Tasten vom Controller holen; ohne Verbindung bleibt der zuletzt bekannte Stand. */
    private function LoadRemote(bool $reload = false): bool
    {
        if (!$this->HasActiveParent()) {
            $this->SetStatusIfChanged($this->Remote() === [] ? IS_INACTIVE : IS_ACTIVE);
            return false;
        }
        $answer = json_decode((string) $this->SendDataToParent(json_encode([
            'DataID'   => ShellyIRGuid::TO_CONTROLLER,
            'Function' => $reload ? 'Reload' : 'GetInventory'
        ])), true);
        $inventory = $answer['Inventory'] ?? null;
        if (!is_array($inventory) || !isset($inventory['devices'])) {
            return false;
        }
        $id = (string) $this->ReadPropertyInteger('RemoteID');
        $device = $inventory['devices'][$id] ?? null;
        if ($device === null) {
            // Fernbedienung gibt es im Gerät nicht (mehr) – Variablen bleiben, bis sie von Hand gelöscht werden
            $this->SetStatusIfChanged(self::STATUS_NOT_IN_DEVICE);
            return false;
        }
        $keys = [];
        foreach ($inventory['codes'] ?? [] as $code => $c) {
            if ((string) $c['device'] === $id) {
                $keys[(string) $code] = ['name' => $c['name'], 'function' => $c['function'], 'protocol' => $c['protocol']];
            }
        }
        $remote = $device + ['keys' => $keys];
        if (json_encode($remote) !== $this->ReadAttributeString('Remote')) {
            $this->WriteAttributeString('Remote', (string) json_encode($remote));
        }
        $this->SetStatusIfChanged(IS_ACTIVE);
        return true;
    }

    /**
     * Tasten-Variablen anlegen, anpassen und entfernen. Entfernt wird eine Variable, wenn ihr Haken fehlt oder die
     * Taste im Gerät gelöscht wurde – außer sie wird archiviert: dann bleibt sie mit ID und Verlauf erhalten.
     */
    private function UpdateVariables(): void
    {
        if ($this->Remote() === []) {
            return;
        }
        $show = $this->ShownIdents();
        $allowSend = $this->ReadPropertyBoolean('AllowSend');
        $position = self::POSITION_FIRST_KEY;
        $wanted = [];
        foreach ($this->Remote()['keys'] ?? [] as $code => $key) {
            $ident = self::KEY_PREFIX . $code;
            $position++;
            if (!($show[$ident] ?? true)) {
                continue;
            }
            $wanted[$ident] = true;
            $this->MaintainVariable($ident, (string) $key['name'], VARIABLETYPE_INTEGER, $this->KeyPresentation($allowSend), $position, true);
            $this->MaintainAction($ident, $allowSend);
        }
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            $ident = (string) IPS_GetObject($child)['ObjectIdent'];
            if (!str_starts_with($ident, self::KEY_PREFIX) || isset($wanted[$ident]) || !IPS_VariableExists($child)) {
                continue;
            }
            if ($this->IsArchived($child)) {
                $this->SendDebug('Variablen', $ident . ' wird archiviert – bleibt erhalten', 0);
                continue;
            }
            $this->UnregisterVariable($ident);
        }
    }

    /** Taste als Knopf (Senden erlaubt) oder als reine Anzeige „gedrückt“. */
    private function KeyPresentation(bool $allowSend): array
    {
        if ($allowSend) {
            return [
                'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
                'OPTIONS'      => json_encode([
                    ['Value' => 1, 'Caption' => $this->Translate('Send'), 'IconActive' => false, 'IconValue' => '', 'Color' => -1]
                ])
            ];
        }
        $intervals = [];
        foreach ([0 => '–', 1 => $this->Translate('pressed')] as $value => $text) {
            $intervals[] = [
                'IntervalMinValue' => $value, 'IntervalMaxValue' => $value,
                'ConstantActive'   => true, 'ConstantValue' => $text,
                'ConversionFactor' => 1,
                'PrefixActive'     => false, 'PrefixValue' => '', 'SuffixActive' => false, 'SuffixValue' => '',
                'DigitsActive'     => false, 'DigitsValue' => 0,
                'IconActive'       => false, 'IconValue' => '',
                'ColorActive'      => false, 'ColorValue' => -1
            ];
        }
        return [
            'PRESENTATION'     => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'INTERVALS_ACTIVE' => true,
            'INTERVALS'        => json_encode($intervals)
        ];
    }

    private function IsArchived(int $variableID): bool
    {
        foreach (IPS_GetInstanceListByModuleID(ShellyIRGuid::ARCHIVE) as $archive) {
            if (@AC_GetLoggingStatus($archive, $variableID)) {
                return true;
            }
        }
        return false;
    }

    /** Gespeicherte Auswahl: Ident => angehakt */
    private function ShownIdents(): array
    {
        $show = [];
        $rows = json_decode($this->ReadPropertyString('KeySelection'), true);
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (isset($row['Code'])) {
                $show[self::KEY_PREFIX . (int) $row['Code']] = (bool) ($row['Show'] ?? true);
            }
        }
        return $show;
    }

    /**
     * Zeilen der Tasten-Auswahl: aus den Tasten der Fernbedienung, darüber die gespeicherte Auswahl (per Tasten-ID).
     * $all = true/false setzt alle Haken (Knöpfe „Alle“/„Keine“), null nimmt die gespeicherte Auswahl.
     */
    private function SelectionRows(?bool $all): array
    {
        $show = $this->ShownIdents();
        $rows = [];
        foreach ($this->Remote()['keys'] ?? [] as $code => $key) {
            $ident = self::KEY_PREFIX . $code;
            $variable = @$this->GetIDForIdent($ident);
            $rows[] = [
                'Show'     => $all ?? ($show[$ident] ?? true),
                'Name'     => (string) $key['name'],
                'Function' => (string) $key['function'],
                'Protocol' => (string) $key['protocol'],
                'Code'     => (int) $code,
                'Archive'  => $variable && $this->IsArchived($variable) ? $this->Translate('archived – is kept') : ''
            ];
        }
        return $rows;
    }

    private function KeyOptions(array $remote): array
    {
        $options = [['caption' => $this->Translate('– choose key –'), 'value' => 0]];
        foreach ($remote['keys'] ?? [] as $code => $key) {
            $options[] = ['caption' => (string) $key['name'], 'value' => (int) $code];
        }
        return $options;
    }

    private function OverviewText(array $remote): string
    {
        if ($this->ReadPropertyInteger('RemoteID') === 0) {
            return $this->Translate('Please create this instance with the ShellyIR Konfigurator.');
        }
        if ($remote === []) {
            return $this->Translate('Remote not known yet – is the ShellyIR Controller connected?');
        }
        $text = $this->T('%s · %d keys', (string) $remote['name'], count($remote['keys'] ?? []));
        if ($this->GetStatus() === self::STATUS_NOT_IN_DEVICE) {
            $text .= ' · ' . $this->Translate('no longer stored in the device');
        }
        return $text;
    }

    private function Remote(): array
    {
        $remote = json_decode($this->ReadAttributeString('Remote'), true);
        return is_array($remote) ? $remote : [];
    }

    private function RemoteName(): string
    {
        return (string) ($this->Remote()['name'] ?? $this->ReadPropertyInteger('RemoteID'));
    }

    private function KeyName(int $code): string
    {
        return (string) ($this->Remote()['keys'][(string) $code]['name'] ?? $code);
    }

    /** Text in der Sprache von Symcon (Übersetzungen in locale.json), Platzhalter wie bei sprintf. */
    private function T(string $text, ...$args): string
    {
        $text = $this->Translate($text);
        return count($args) > 0 ? vsprintf($text, $args) : $text;
    }

    private function SetStatusIfChanged(int $status): void
    {
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
    }
}
