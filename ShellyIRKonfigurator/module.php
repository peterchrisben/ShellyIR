<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/ShellyIRCommon.php';

/*
 * ShellyIR Konfigurator – listet die im Shelly IR Controller gespeicherten Fernbedienungen und legt per Klick
 * eine Fernbedienungs-Instanz an.
 * Autor: Peter Chrisben · Lizenz: CC BY-NC-SA 4.0
 */
class ShellyIRKonfigurator extends IPSModule
{
    public function Create()
    {
        parent::Create();
        $this->ConnectParent(ShellyIRGuid::CONTROLLER);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        // Keine Tastendrücke – nur die Meldung, dass der Controller die Fernbedienungen (neu) gelesen hat
        $this->SetReceiveDataFilter('.*"Event":"loaded".*');
    }

    /** Controller hat die Fernbedienungen gelesen → offenes Formular neu laden, die Liste erscheint ohne „Aktualisieren“. */
    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (($data['Event'] ?? '') === 'loaded') {
            $this->ReloadForm();
        }
        return '';
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $inventory = $this->Inventory();
        if ($inventory === null) {
            $form['elements'][0]['caption'] = $this->Translate('No list of remotes yet. It appears as soon as the ShellyIR Controller is connected (status green) – if not, click „Refresh“ at the top right of the list.');
            $form['actions'][0]['values'] = $this->Rows([], []);
            foreach ($form['actions'] as &$action) {
                if (($action['name'] ?? '') === 'NewMacro') {
                    $action['popup']['items'][1]['caption'] = $this->MacroListText();
                }
            }
            unset($action);
            return json_encode(ShellyIRVersion::Append($form));
        }
        $form['elements'][0]['caption'] = count($inventory['devices']) === 0
            ? $this->Translate('No remotes stored in the device yet – learn or import them in the web interface of the device.')
            : $this->T('%d remotes in the device', count($inventory['devices']));
        $form['actions'][0]['values'] = $this->Rows($inventory['devices'], $inventory['codes'] ?? []);
        foreach ($form['actions'] as &$action) {
            if (($action['name'] ?? '') === 'NewMacro') {
                $action['popup']['items'][1]['caption'] = $this->MacroListText();
            }
        }
        unset($action);
        return json_encode(ShellyIRVersion::Append($form));
    }

    /** Neue, leere Fernbedienung im Gerät anlegen (danach Tasten in der Fernbedienung über „Tasten anlernen“). */
    public function AddRemote(string $Name): bool
    {
        $name = trim($Name);
        if ($name === '') {
            $this->UpdateFormField('NewRemoteResult', 'caption', $this->Translate('Please enter a name.'));
            return false;
        }
        if (!$this->HasActiveParent()) {
            $this->UpdateFormField('NewRemoteResult', 'caption', $this->Translate('No connection to the ShellyIR Controller'));
            return false;
        }
        $answer = json_decode((string) $this->SendDataToParent(json_encode([
            'DataID'   => ShellyIRGuid::TO_CONTROLLER,
            'Function' => 'AddDevice',
            'Name'     => $name
        ])), true);
        if (($answer['OK'] ?? false) !== true) {
            $this->UpdateFormField('NewRemoteResult', 'caption', $this->T('Creating failed: %s', (string) ($answer['Message'] ?? '')));
            return false;
        }
        $this->UpdateFormField('NewRemoteResult', 'caption', $this->T('„%s“ created – create the instance in the list and learn its keys there.', $name));
        $this->ReloadForm();
        return true;
    }

    /**
     * Neues ShellyIR-Makro anlegen – auf ausdrücklichen Knopfdruck, neben dem Konfigurator im Objektbaum.
     * Die Schritte kommen danach im Makro über „Schritt hinzufügen“.
     */
    public function AddMacro(string $Name): bool
    {
        $name = trim($Name);
        if ($name === '') {
            $this->UpdateFormField('NewMacroResult', 'caption', $this->Translate('Please enter a name.'));
            return false;
        }
        $id = IPS_CreateInstance(ShellyIRGuid::MACRO);
        IPS_SetName($id, $name);
        IPS_SetParent($id, IPS_GetParent($this->InstanceID));
        $this->UpdateFormField('NewMacroResult', 'caption', $this->T('Macro „%s“ (%d) created next to this configurator – open it and add steps with „Add step“.', $name, $id));
        $this->UpdateFormField('MacroList', 'caption', $this->MacroListText());
        $inventory = $this->Inventory();
        $this->UpdateFormField('Remotes', 'values', (string) json_encode($this->Rows($inventory['devices'] ?? [], $inventory['codes'] ?? [])));
        return true;
    }

    /** Liste der Fernbedienungen und Tasten vom Controller – null ohne Verbindung bzw. ohne gelesene Liste. */
    private function Inventory(): ?array
    {
        if (!$this->HasActiveParent()) {
            return null;
        }
        $answer = json_decode((string) $this->SendDataToParent(json_encode([
            'DataID'   => ShellyIRGuid::TO_CONTROLLER,
            'Function' => 'GetInventory'
        ])), true);
        $inventory = $answer['Inventory'] ?? null;
        return is_array($inventory) && isset($inventory['devices']) ? $inventory : null;
    }

    /** Vorhandene Makros als Text für das Fenster „Neues Makro“. */
    private function MacroListText(): string
    {
        $names = [];
        foreach (IPS_GetInstanceListByModuleID(ShellyIRGuid::MACRO) as $id) {
            $names[] = '„' . IPS_GetName($id) . '“ (' . $id . ')';
        }
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        return $names === [] ? $this->Translate('No macros yet.') : $this->T('Existing macros: %s', implode(', ', $names));
    }

    private function Rows(array $devices, array $codes): array
    {
        $count = [];
        foreach ($codes as $code) {
            $device = (string) $code['device'];
            $count[$device] = ($count[$device] ?? 0) + 1;
        }
        $existing = $this->ExistingInstances();
        $rows = [];
        foreach ($devices as $id => $device) {
            $name = (string) $device['name'] !== '' ? (string) $device['name'] : $this->T('Remote %d', (int) $id);
            $rows[] = [
                'name'       => $name,
                'type'       => $this->TypeText((string) $device['type']),
                'keys'       => $count[(string) $id] ?? 0,
                'remote'     => (int) $id,
                'instanceID' => $existing[(int) $id] ?? 0,
                'create'     => [
                    'moduleID'      => ShellyIRGuid::REMOTE,
                    'configuration' => ['RemoteID' => (int) $id],
                    'name'          => $name
                ]
            ];
            unset($existing[(int) $id]);
        }
        // Instanzen, deren Fernbedienung im Gerät gelöscht wurde
        foreach ($existing as $id => $instanceID) {
            $rows[] = [
                'name'       => IPS_GetName($instanceID) . ' ' . $this->Translate('(no longer in the device)'),
                'type'       => '',
                'keys'       => '',
                'remote'     => $id,
                'instanceID' => $instanceID
            ];
        }
        // ShellyIR-Makros (unabhängig vom Gerät) – zum Öffnen und Löschen
        foreach (IPS_GetInstanceListByModuleID(ShellyIRGuid::MACRO) as $macro) {
            $steps = json_decode((string) IPS_GetProperty($macro, 'Steps'), true);
            $rows[] = [
                'name'       => IPS_GetName($macro),
                'type'       => $this->Translate('Macro'),
                'keys'       => is_array($steps) ? count($steps) : 0,
                'remote'     => '',
                'instanceID' => $macro,
                // ohne Anlege-Angaben zeigt der Konfigurator die Zeile rot (wie eine verwaiste Instanz)
                'create'     => [
                    'moduleID'      => ShellyIRGuid::MACRO,
                    'configuration' => new stdClass(),
                    'name'          => IPS_GetName($macro)
                ]
            ];
        }
        return $rows;
    }

    /** Fernbedienungs-ID => Instanz-ID aller Fernbedienungen am selben Controller */
    private function ExistingInstances(): array
    {
        $parent = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $result = [];
        foreach (IPS_GetInstanceListByModuleID(ShellyIRGuid::REMOTE) as $instanceID) {
            if (IPS_GetInstance($instanceID)['ConnectionID'] === $parent) {
                $result[(int) IPS_GetProperty($instanceID, 'RemoteID')] = $instanceID;
            }
        }
        return $result;
    }

    private function TypeText(string $type): string
    {
        $types = [
            ''             => $this->Translate('Any remote'),
            'tv'           => $this->Translate('TV'),
            'ac'           => $this->Translate('Air conditioner'),
            'audio'        => $this->Translate('Audio system'),
            'dvd'          => $this->Translate('DVD player'),
            'projector'    => $this->Translate('Projector'),
            'fan'          => $this->Translate('Fan'),
            'light'        => $this->Translate('Light'),
            'media_player' => $this->Translate('Media player'),
            'heater'       => $this->Translate('Heater')
        ];
        return $types[$type] ?? $type;
    }

    /** Text in der Sprache von Symcon (Übersetzungen in locale.json), Platzhalter wie bei sprintf. */
    private function T(string $text, ...$args): string
    {
        $text = $this->Translate($text);
        return count($args) > 0 ? vsprintf($text, $args) : $text;
    }
}
