<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/ShellyIRCommon.php';

/*
 * ShellyIR Controller – Verbindung zu einem Shelly IR Controller Gen4
 * Autor: Peter Chrisben · Lizenz: CC BY-NC-SA 4.0
 *
 * Empfang: WebSocket (ws://<Gerät>/rpc) über einen Client Socket. Das Gerät meldet jeden erkannten
 * Tastendruck als NotifyEvent („ircode:<id>“, Ereignis „receive“), der Controller verteilt ihn an die
 * Fernbedienungs-Instanzen.
 * Abfragen und Senden: HTTP-RPC (/rpc), bei Passwortschutz mit Digest-Anmeldung (SHA-256, Benutzer „admin“).
 */
class ShellyIRController extends IPSModule
{
    private const STATUS_NO_CONNECTION = 200;
    private const STATUS_PASSWORD_MISSING = 201;
    private const STATUS_PASSWORD_WRONG = 202;
    private const STATUS_CONNECTING = 203;
    private const STATUS_LOCKED = 204;

    private const ALIVE_SECONDS = 60;       // so oft fragt der Controller nach, ob das Gerät noch antwortet
    private const STALE_SECONDS = 150;      // ohne Lebenszeichen gilt die Verbindung danach als gestört
    private const HANDSHAKE_SECONDS = 15;   // so lange wird auf die Antwort zum Verbindungsaufbau gewartet
    private const PAGES_MAX = 100;          // Schutz beim seitenweisen Lesen der Fernbedienungen (je Seite nur wenige Einträge)
    private const RX_LIMIT = 262144;        // unvollständige Empfangsdaten darüber gelten als „aus dem Takt“
    private const REOPEN_SECONDS = 30;      // Client Socket im Fehlerzustand höchstens so oft neu öffnen
    private const LEARN_TIMEOUT_MAX = 30;   // Anlernen: höchstens so lange (Sekunden) auf eine Taste warten
    private const FRAME_GAP_US = 60000;     // Pause, ab der ein Rohsignal als „nächste Wiederholung“ gilt (µs)
    private const TIMINGS_MAX = 1024;       // mehr Werte nimmt IRDevice.StoreCode nicht an
    // Anmeldung abgelehnt, obwohl dasselbe Passwort vorher ging: Pausen bis zum nächsten Versuch. Jeder abgelehnte
    // Versuch zählt beim Gerät als Fehlversuch (Schutz gegen Passwort-Raten, Firmware 2.0+: ab 11 Fehlversuchen in
    // 10 Minuten nimmt es nur noch selten Versuche an und antwortet sonst mit 429) – deshalb wenige Versuche mit
    // langen Pausen. Erst nach AUTH_GRACE_SECONDS Ablehnung am Stück gilt das Passwort als falsch, danach wird
    // seltener weiter versucht (heilt sich selbst, sobald das Gerät wieder annimmt).
    private const AUTH_RETRY_STEPS = [30, 60, 120];
    private const AUTH_GRACE_SECONDS = 300;
    private const AUTH_RETRY_LATE_SECONDS = 300;
    private const AUTH_LOCK_SECONDS = 330;   // Gerät sperrt Anmeldungen (429): so lange keinen Versuch mehr (Gerät: 5 min)
    private const NONCE_BUSY_SECONDS = 10;   // Gerät hat gerade keinen Platz für eine neue Anmeldung (429 ohne Anmeldedaten)
    private const CONN_LOG_MAX = 40;        // Einträge im Verbindungsprotokoll

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('Password', '');

        // Fernbedienungen und Tasten aus dem Gerät (ohne Pulszeiten) und Angaben zum Gerät
        $this->RegisterAttributeString('Inventory', '{}');
        $this->RegisterAttributeString('DeviceInfo', '{}');
        // Verbindungsprotokoll (übersteht Modul-Updates) und Merker, mit welchem Passwort die Anmeldung zuletzt ging
        $this->RegisterAttributeString('ConnLog', '[]');
        $this->RegisterAttributeString('GoodPass', '');
        $this->RegisterAttributeString('GoodNc', '');   // Schreibweise von nc, mit der die Anmeldung zuletzt ging (hex/num)

        $this->RegisterTimer('Connect', 0, 'IPS_RequestAction($_IPS["TARGET"], "Connect", "");');
        $this->RegisterTimer('KeepAlive', 0, 'IPS_RequestAction($_IPS["TARGET"], "KeepAlive", "");');
        $this->RegisterTimer('Reload', 0, 'IPS_RequestAction($_IPS["TARGET"], "Reload", "");');
        // Den Client Socket legt der Controller erst an, wenn eine Adresse eingetragen ist (ApplyChanges) –
        // sonst zeigt Symcon beim Anlegen einen leeren Client Socket zum Wegklicken (Chris, 12.12.2026).
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        if ($this->Host() === '') {
            $this->ResetConnection();
            $this->SetStatusIfChanged(IS_INACTIVE);
            return;
        }
        $this->RequireParent(ShellyIRGuid::CLIENT_SOCKET);   // legt den Client Socket an, falls noch keiner verbunden ist
        $this->RegisterParent();

        // Besteht die angemeldete Verbindung zum selben Gerät mit demselben Passwort schon (Modul-Update, „Änderungen
        // übernehmen“ ohne Änderung), bleibt sie unangetastet. Ein neuer Verbindungsaufbau darauf wäre für das Gerät
        // ein ungültiger Rahmen (es trennt hart: „Connection reset by peer“), und ein neues Anmelden auf der schon
        // angemeldeten Verbindung lehnt es ab („Gerät lehnt das Passwort ab“, Build 8/9 an der Anlage).
        if ($this->HasActiveParent() && $this->GetBuffer('WSHost') === $this->Host()) {
            $state = $this->GetBuffer('WSState');
            if ($state === 'handshake' || ($state === 'open' && $this->GetBuffer('WSPass') === $this->PasswordHash())) {
                $this->ConnLog($this->T('Apply changes: connection is kept (%s)', $state));
                if ($state === 'open') {
                    $this->SetTimerInterval('KeepAlive', self::ALIVE_SECONDS * 1000);
                }
                return;
            }
        }
        // Sonst (Passwort/Adresse geändert, Zustand unbekannt): Verbindung sauber neu öffnen und neu aufbauen
        $this->ConnLog($this->T('Apply changes: reconnect (state „%s“)', $this->GetBuffer('WSState')));
        $this->SetBuffer('AuthRetry', '');
        $this->SetBuffer('AuthSince', '');
        $this->ResetConnection();
        $this->SetBuffer('FreshTCP', '');
        $this->ConnectSoon();
    }

    /** Merker, mit welchem Passwort die bestehende Verbindung angemeldet ist (das Passwort selbst steht nirgends). */
    private function PasswordHash(): string
    {
        return hash('sha256', 'shellyir:' . $this->ReadPropertyString('Password'));
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
                $this->ApplyChanges();
                break;
            case FM_CONNECT:
            case FM_DISCONNECT:
                $this->RegisterParent();
                $this->ResetConnection();
                $this->ConnectSoon();
                break;
            case IM_CHANGESTATUS:
                if ($SenderID !== (int) @$this->GetBuffer('ParentID')) {
                    break;
                }
                $this->ConnLog($this->T('Client socket: status %d', (int) $Data[0]));
                // Aktiv geworden = neue TCP-Verbindung, auf der noch kein WebSocket läuft
                $this->SetBuffer('FreshTCP', (int) $Data[0] === IS_ACTIVE ? '1' : '');
                $this->ResetConnection();
                $this->ConnectSoon();
                break;
        }
    }

    /** Einstellungen für den Client Socket: Gerät, Port 80, offen sobald eine Adresse eingetragen ist. */
    public function GetConfigurationForParent(): string
    {
        $host = $this->Host();
        return json_encode(['Host' => $host, 'Port' => 80, 'Open' => $host !== '']);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        foreach ($form['actions'] as &$item) {
            if (($item['name'] ?? '') === 'Overview') {
                $item['caption'] = $this->OverviewText();
            } elseif (($item['name'] ?? '') === 'ConnLogPanel') {
                $item['items'][0]['values'] = $this->ConnLogRows();
            } elseif (($item['name'] ?? '') === 'SetupWizard') {
                // Einrichtungsassistent öffnet sich von selbst, solange keine Adresse eingetragen ist;
                // bei „Einrichtung starten“ stehen die gespeicherten Werte schon drin
                $item['visible'] = $this->Host() === '';
                foreach ($item['popup']['pages'] as &$page) {
                    if (is_array($page['items'])) {
                        foreach ($page['items'] as &$field) {
                            if (($field['name'] ?? '') === 'WizardHost') {
                                $field['value'] = $this->Host();
                            } elseif (($field['name'] ?? '') === 'WizardPassword') {
                                $field['value'] = $this->ReadPropertyString('Password');
                            }
                        }
                        unset($field);
                    }
                }
                unset($page);
            }
        }
        unset($item);
        return json_encode(ShellyIRVersion::Append($form));
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Connect':
                $this->Connect();
                break;
            case 'KeepAlive':
                $this->KeepAlive();
                break;
            case 'Reload':
                $this->SetTimerInterval('Reload', 0);
                $this->LoadInventory();
                $this->LogUptime();
                break;
            case 'ClearLog':
                $this->WriteAttributeString('ConnLog', '[]');
                $this->UpdateFormField('ConnLog', 'values', '[]');
                break;
            case 'OpenWizard':
                $this->UpdateFormField('SetupWizard', 'visible', true);
                break;
            case 'ReloadButton':
                $this->UpdateFormField('Result', 'caption', $this->Translate('Reading remotes …'));
                $ok = $this->LoadInventory();
                $this->UpdateFormField('Result', 'caption', $ok ? $this->InventoryText() : $this->Translate('Reading failed – see debug output.'));
                $this->UpdateFormField('Overview', 'caption', $this->OverviewText());
                break;
            default:
                throw new Exception('Invalid ident: ' . $Ident);
        }
    }

    // ------------------------------------------------------------ öffentlich

    /** Fernbedienungen und Tasten neu aus dem Gerät lesen. */
    public function ReloadRemotes(): bool
    {
        return $this->LoadInventory();
    }

    /** Gespeicherte Taste senden (ID der Taste im Gerät, z. B. 235). */
    public function SendCode(int $CodeID): bool
    {
        $res = $this->Rpc('IRCode.Emit', ['id' => $CodeID]);
        if (!$res['ok']) {
            $this->LogMessage($this->T('Sending key %d failed: %s', $CodeID, $this->ErrorText($res)), KL_WARNING);
        }
        return $res['ok'];
    }

    // ------------------------------------------------ Einrichtungsassistent
    // Die Skripte des Assistenten laufen außerhalb des Moduls (Symcon 9.1) und rufen diese Funktionen auf.

    /** Seite „Gerät“: Adresse und Passwort prüfen. Leer = in Ordnung, sonst die Fehlermeldung für den Assistenten. */
    public function WizardCheck(string $Host, string $Password): string
    {
        $host = trim($Host);
        if ($host === '') {
            return $this->Translate('Please enter the IP address of the device.');
        }
        $info = $this->RpcTo($host, '', 'Shelly.GetDeviceInfo', [], 5);
        if (!$info['ok']) {
            return $info['err'] === 'offline'
                ? $this->T('No answer from %s – is the address correct and the device switched on?', $host)
                : $this->T('%s is not a Shelly (Gen2 or newer): %s', $host, $this->ErrorText($info));
        }
        $ir = $this->RpcTo($host, $Password, 'IR.GetConfig', [], 5);
        if (!$ir['ok']) {
            switch ($ir['err']) {
                case 'auth_missing':
                    return $this->Translate('The device is password protected – please enter the password.');
                case 'auth_wrong':
                    return $this->Translate('The device rejected the password.');
                case 'locked':
                    return $this->Translate('The device blocks logins for now (too many failed attempts). Please wait 5 minutes or restart the device.');
                case 'busy':
                    return $this->Translate('The device is busy – please try again in a few seconds.');
            }
            return $this->T('%s is a Shelly, but not an IR Controller (%s).', $host, (string) ($info['result']['model'] ?? '?'));
        }
        return '';
    }

    /** Seite „Gerät“ bestätigt: Werte in die Felder des Formulars übernehmen (gespeichert wird mit „Änderungen übernehmen“). */
    public function WizardApply(string $Host, string $Password): void
    {
        $this->UpdateFormField('Host', 'value', trim($Host));
        $this->UpdateFormField('Password', 'value', $Password);
    }

    /** „Zurück“ auf der Seite „Gerät“: gespeicherte Werte wieder ins Formular. */
    public function WizardRevert(): void
    {
        $this->UpdateFormField('Host', 'value', $this->ReadPropertyString('Host'));
        $this->UpdateFormField('Password', 'value', $this->ReadPropertyString('Password'));
    }

    /** Seite „Gefunden“: Felder der Seite als JSON (Gerät, Fernbedienungen, Haken „Konfigurator anlegen“). */
    public function WizardSummary(string $Host, string $Password): string
    {
        $host = trim($Host);
        $items = [];
        $info = $this->RpcTo($host, '', 'Shelly.GetDeviceInfo', [], 5);
        if ($info['ok'] && is_array($info['result'])) {
            $r = $info['result'];
            $name = (string) ($r['name'] ?? '') !== '' ? $r['name'] . ' (' . ($r['id'] ?? '') . ')' : (string) ($r['id'] ?? $host);
            $items[] = ['type' => 'Label', 'caption' => $this->T('Found: %s · Firmware %s', $name, (string) ($r['ver'] ?? '?'))];
        }
        $inventory = $this->ReadInventory($host, $Password);
        if ($inventory === null) {
            $items[] = ['type' => 'Label', 'caption' => $this->Translate('The list of remotes could not be read – see debug output.')];
        } elseif (count($inventory['devices']) === 0) {
            $items[] = ['type' => 'Label', 'caption' => $this->Translate('No remotes are stored in the device yet. Learn or import them in the web interface of the device – they appear in Symcon automatically.')];
        } else {
            $names = array_map(static fn ($d) => $d['name'], $inventory['devices']);
            $items[] = ['type' => 'Label', 'caption' => $this->T('%d remotes, %d keys: %s', count($inventory['devices']), count($inventory['codes']), implode(', ', $names))];
        }
        $items[] = ['type' => 'Label', 'caption' => $this->Translate('The remotes are created as instances with the ShellyIR Konfigurator.')];
        if ($this->ConfiguratorID() > 0) {
            $items[] = ['type' => 'Label', 'caption' => $this->Translate('A ShellyIR Konfigurator is already connected to this controller.')];
            $items[] = ['type' => 'CheckBox', 'name' => 'WizardConfigurator', 'caption' => $this->Translate('Create ShellyIR Konfigurator now'), 'value' => false, 'visible' => false];
        } else {
            $items[] = ['type' => 'CheckBox', 'name' => 'WizardConfigurator', 'caption' => $this->Translate('Create ShellyIR Konfigurator now'), 'value' => true];
        }
        return (string) json_encode($items);
    }

    /** Letzte Seite bestätigt: auf Wunsch den Konfigurator anlegen und mit diesem Controller verbinden. */
    public function WizardFinish(bool $CreateConfigurator): void
    {
        if (!$CreateConfigurator || $this->ConfiguratorID() > 0) {
            return;
        }
        $id = IPS_CreateInstance(ShellyIRGuid::CONFIGURATOR);
        IPS_SetName($id, 'ShellyIR Konfigurator');
        if (IPS_GetInstance($id)['ConnectionID'] !== $this->InstanceID) {
            if (IPS_GetInstance($id)['ConnectionID'] > 0) {
                IPS_DisconnectInstance($id);
            }
            IPS_ConnectInstance($id, $this->InstanceID);
        }
        $this->SendDebug('Assistent', 'Konfigurator ' . $id . ' angelegt', 0);
    }

    /** Konfigurator, der mit diesem Controller verbunden ist (0 = keiner). */
    private function ConfiguratorID(): int
    {
        foreach (IPS_GetInstanceListByModuleID(ShellyIRGuid::CONFIGURATOR) as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] === $this->InstanceID) {
                return $id;
            }
        }
        return 0;
    }

    // ---------------------------------------------- Datenfluss zu den Kindern

    /** Anfragen von Konfigurator und Fernbedienungen. */
    public function ForwardData($JSONString)
    {
        $data = json_decode($JSONString, true);
        switch ($data['Function'] ?? '') {
            case 'GetInventory':
                $inventory = $this->Inventory();
                if (count($inventory['devices'] ?? []) === 0 && $this->Host() !== '') {
                    $this->LoadInventory();
                    $inventory = $this->Inventory();
                }
                return json_encode(['Inventory' => $inventory, 'Online' => $this->GetStatus() === IS_ACTIVE]);
            case 'Reload':
                $ok = $this->LoadInventory();
                return json_encode(['OK' => $ok, 'Inventory' => $this->Inventory()]);
            case 'Emit':
                $res = $this->Rpc('IRCode.Emit', ['id' => (int) $data['Code']]);
                return json_encode(['OK' => $res['ok'], 'Message' => $res['ok'] ? '' : $this->ErrorText($res)]);
            case 'WaitRaw':
                return json_encode($this->WaitRaw((int) ($data['Timeout'] ?? 15)));
            case 'StoreCode':
                return json_encode($this->StoreCode((int) $data['Device'], (string) $data['Name'], (array) $data['Timings']));
            case 'AddDevice':
                return json_encode($this->AddDevice((string) $data['Name']));
        }
        return json_encode(['OK' => false, 'Message' => 'Unknown function']);
    }

    // ----------------------------------------------------- WebSocket-Empfang

    public function ReceiveData($JSONString)
    {
        // Beim Modul-Update wird die Instanz gerade neu geladen – Daten aus dieser Phase verwerfen.
        if (@$this->GetBuffer('WSState') === false) {
            return '';
        }
        $data = json_decode($JSONString, true);
        $bytes = self::FromIO((string) ($data['Buffer'] ?? ''));

        $key = 'SIR_RX_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($key, 5000)) {
            $this->SendDebug('Empfang', 'Semaphore belegt – Daten verworfen', 0);
            return '';
        }
        try {
            $state = $this->GetBuffer('WSState');
            if ($state === 'handshake') {
                $http = $this->GetBuffer('HTTP') . $bytes;
                $end = strpos($http, "\r\n\r\n");
                if ($end === false) {
                    $this->SetBuffer('HTTP', $http);
                    return '';
                }
                $head = substr($http, 0, $end);
                $bytes = (string) substr($http, $end + 4);
                $this->SetBuffer('HTTP', '');
                $this->SendDebug('Verbindungsaufbau', $head, 0);
                if (!preg_match('#^HTTP/1\.[01] 101#', $head)) {
                    $this->SetBuffer('WSState', '');
                    $this->ConnLog($this->T('WebSocket refused: %s', (string) strtok($head, "\r\n")));
                    $this->ConnectionLost($this->T('Device refused the WebSocket connection (%s)', (string) strtok($head, "\r\n")));
                    return '';
                }
                $this->SetBuffer('WSState', 'open');
                $this->ConnLog($this->Translate('WebSocket open'));
                $this->SetBuffer('LastRX', (string) time());
                $this->SetTimerInterval('Connect', 0);
                $this->SetTimerInterval('KeepAlive', self::ALIVE_SECONDS * 1000);
                $this->SendHello(1);
                $state = 'open';
            }
            if ($state !== 'open' || $bytes === '') {
                return '';
            }

            [$frames, $rest] = ShellyIRWebSocket::Decode(base64_decode($this->GetBuffer('RX')) . $bytes);
            if (strlen($rest) > self::RX_LIMIT) {
                $this->SetBuffer('RX', '');
                $this->SendDebug('Empfang', 'Aus dem Takt (' . strlen($rest) . ' Bytes unvollständig) – Verbindung wird neu aufgebaut', 0);
                $this->CloseWebSocket();
                return '';
            }
            $this->SetBuffer('RX', base64_encode($rest));
            foreach ($frames as $frame) {
                $this->HandleFrame($frame);
            }
        } finally {
            IPS_SemaphoreLeave($key);
        }
        return '';
    }

    private function HandleFrame(array $frame): void
    {
        $this->SetBuffer('LastRX', (string) time());
        $opcode = $frame['opcode'];

        // Lange Nachrichten (z. B. Rohsignal beim Gedrückthalten) können in Stücken kommen
        if ($opcode === ShellyIRWebSocket::OP_CONT) {
            $payload = base64_decode($this->GetBuffer('Frag')) . $frame['payload'];
            if (!$frame['fin']) {
                $this->SetBuffer('Frag', base64_encode($payload));
                return;
            }
            $opcode = (int) $this->GetBuffer('FragOp');
            $frame['payload'] = $payload;
            $this->SetBuffer('Frag', '');
        } elseif (!$frame['fin'] && $opcode < 0x8) {
            $this->SetBuffer('FragOp', (string) $opcode);
            $this->SetBuffer('Frag', base64_encode($frame['payload']));
            return;
        }

        switch ($opcode) {
            case ShellyIRWebSocket::OP_PING:
                $this->SendRaw(ShellyIRWebSocket::Encode($frame['payload'], ShellyIRWebSocket::OP_PONG));
                return;
            case ShellyIRWebSocket::OP_PONG:
                return;
            case ShellyIRWebSocket::OP_CLOSE:
                $this->SetBuffer('WSState', '');
                $this->ConnectionLost($this->Translate('Device closed the WebSocket connection'));
                return;
            case ShellyIRWebSocket::OP_TEXT:
                $message = json_decode($frame['payload'], true);
                if (is_array($message)) {
                    $this->HandleMessage($message, $frame['payload']);
                } else {
                    $this->SendDebug('Empfang', 'Kein JSON: ' . substr($frame['payload'], 0, 300), 0);
                }
                return;
        }
    }

    private function HandleMessage(array $message, string $raw): void
    {
        if (isset($message['id']) && (isset($message['result']) || isset($message['error']))) {
            $this->HandleResponse($message, $raw);
            return;
        }
        $method = (string) ($message['method'] ?? '');
        if ($method === 'NotifyEvent') {
            foreach ($message['params']['events'] ?? [] as $event) {
                if (is_array($event)) {
                    $this->HandleEvent($event);
                }
            }
            return;
        }
        // NotifyStatus (Statusänderungen) wird nicht gebraucht
        $this->SendDebug($method !== '' ? $method : 'Empfang', self::Shorten($raw), 0);
    }

    private function HandleEvent(array $event): void
    {
        $component = (string) ($event['component'] ?? '');
        $name = (string) ($event['event'] ?? '');

        if (str_starts_with($component, 'ircode:') && $name === 'receive') {
            $this->KeyReceived((int) ($event['id'] ?? substr($component, 7)), (bool) ($event['hold'] ?? false), (float) ($event['ts'] ?? 0));
            return;
        }
        if ($component === 'ir' && $name === 'raw_receive') {
            $timings = is_array($event['timings'] ?? null) ? $event['timings'] : [];
            $code = ShellyIRCodec::Describe($timings);
            $this->SendDebug('Rohsignal', count($timings) . ' Werte' . ($code !== '' ? ', ' . $code : ''), 0);
            $this->SetBuffer('LastRaw', (string) json_encode(['t' => microtime(true), 'timings' => $timings]));
            return;
        }
        if (str_starts_with($component, 'ircode:') && $name === 'emit') {
            // Gesendet – egal von wo (Symcon, Weboberfläche, App, Automation im Gerät)
            $codeID = (int) ($event['id'] ?? substr($component, 7));
            $device = (int) ($this->Inventory()['codes'][(string) $codeID]['device'] ?? 0);
            $this->SendDebug('Gesendet', $component, 0);
            $this->SendDataToChildren(json_encode(['DataID' => ShellyIRGuid::TO_DEVICE, 'Event' => 'emit', 'Device' => $device, 'Code' => $codeID]));
            return;
        }
        $this->SendDebug('Ereignis', json_encode($event), 0);
        // Fernbedienungen/Tasten im Gerät geändert (angelernt, umbenannt, gelöscht) → Liste in 2 s neu lesen
        if ($name === 'config_changed' || $name === 'component_added' || $name === 'component_removed'
            || str_starts_with($component, 'irdevice:') || str_starts_with($component, 'ircode:')) {
            $this->SetTimerInterval('Reload', 2000);
        }
    }

    /** Erkannte Taste an die Fernbedienung weitergeben. */
    private function KeyReceived(int $codeID, bool $hold, float $ts): void
    {
        $this->SetBuffer('LastKnown', $codeID . '|' . microtime(true));   // fürs Anlernen: Taste ist schon gespeichert
        $code = $this->Inventory()['codes'][(string) $codeID] ?? null;
        if ($code === null) {
            // Taste kennt der Controller noch nicht (gerade angelernt?) → Liste neu lesen
            $this->LoadInventory();
            $code = $this->Inventory()['codes'][(string) $codeID] ?? null;
        }
        $device = (int) ($code['device'] ?? 0);
        $remote = (string) ($this->Inventory()['devices'][(string) $device]['name'] ?? '?');
        $this->SendDebug('Taste', $remote . ' / ' . (string) ($code['name'] ?? $codeID) . ($hold ? ' (gehalten)' : ''), 0);
        $this->SendDataToChildren(json_encode([
            'DataID' => ShellyIRGuid::TO_DEVICE,
            'Event'  => 'receive',
            'Device' => $device,
            'Code'   => $codeID,
            'Hold'   => $hold,
            'TS'     => $ts
        ]));
    }

    // -------------------------------------------------- WebSocket-Verbindung

    /** Verbindungsaufbau in 1 s im eigenen Thread (nicht aus ApplyChanges/MessageSink senden oder den Client Socket ändern). */
    private function ConnectSoon(): void
    {
        if ($this->Host() === '') {
            return;
        }
        $this->SetStatusIfChanged($this->HasActiveParent() ? self::STATUS_CONNECTING : self::STATUS_NO_CONNECTION);
        $this->SetTimerInterval('Connect', 1000);
    }

    /** Client Socket in Ordnung bringen und – wenn er verbunden ist – den WebSocket aufbauen. */
    private function Connect(): void
    {
        $this->SetTimerInterval('Connect', 0);
        if ($this->Host() === '') {
            return;
        }
        $wait = $this->LockRemaining();
        if ($wait > 0) {
            // Gerät sperrt Anmeldungen: ein Versuch jetzt würde die Sperre nur verlängern
            $this->ConnLog($this->T('Device still blocks logins – next attempt at %s', date('H:i', time() + $wait)));
            $this->SetStatusIfChanged(self::STATUS_LOCKED);
            $this->SetTimerInterval('Connect', $wait * 1000);
            return;
        }
        if (!$this->HasActiveParent()) {
            $this->PrepareParent();
            // Ist der Client Socket danach verbunden, meldet er das (IM_CHANGESTATUS) – sonst später neu versuchen
            $this->SetStatusIfChanged(self::STATUS_NO_CONNECTION);
            $this->SetTimerInterval('Connect', 30 * 1000);
            return;
        }
        if ($this->ParentConfigDiffers()) {
            // Andere Adresse: Client Socket umstellen, er verbindet neu – erst danach den WebSocket aufbauen
            $this->ResetConnection();
            $this->PrepareParent();
            $this->SetTimerInterval('Connect', 5 * 1000);
            return;
        }
        if ($this->GetBuffer('WSState') === 'open') {
            return;   // Verbindung steht schon – nichts zu tun
        }
        if ($this->GetBuffer('FreshTCP') !== '1' && $this->ReopenParent()) {
            return;
        }
        $this->StartHandshake();
    }

    /**
     * Ist unklar, ob auf der bestehenden TCP-Verbindung schon ein WebSocket läuft (z. B. nach einem Modul-Update),
     * wird sie zuerst von Symcon-Seite sauber neu geöffnet. Ein Verbindungsaufbau auf einem offenen WebSocket wäre
     * für das Gerät ein ungültiger Rahmen – es trennt dann hart („Connection reset by peer“).
     */
    private function ReopenParent(): bool
    {
        $parent = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($parent <= 0 || !IPS_InstanceExists($parent)) {
            return false;
        }
        $this->ConnLog($this->Translate('Client socket reopened before the WebSocket is set up'));
        $this->SetBuffer('ParentReopen', (string) time());
        $this->SetBuffer('FreshTCP', '1');
        @IPS_ApplyChanges($parent);
        $this->SetTimerInterval('Connect', 1000);
        return true;
    }

    /** Weicht die Einstellung des Client Socket von den Vorgaben des Controllers ab (Adresse, Port, offen)? */
    private function ParentConfigDiffers(): bool
    {
        $parent = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($parent <= 0 || !IPS_InstanceExists($parent)) {
            return false;
        }
        $current = json_decode(IPS_GetConfiguration($parent), true);
        foreach (json_decode($this->GetConfigurationForParent(), true) as $key => $value) {
            if (!is_array($current) || !array_key_exists($key, $current) || $current[$key] !== $value) {
                return true;
            }
        }
        return false;
    }

    /**
     * Symcon trägt die Vorgaben aus GetConfigurationForParent (Adresse, Port 80, offen) zwar in den Client Socket ein,
     * übernimmt sie aber erst mit „Änderungen übernehmen“ dort (Chris' Anlage, Build 1). Deshalb übernimmt der
     * Controller sie selbst. Steht der Client Socket auf Fehler (Gerät war nicht erreichbar), wird er neu geöffnet.
     * Es werden nur die Werte gesetzt, die der Controller ohnehin vorgibt (im Client Socket gesperrt).
     */
    private function PrepareParent(): void
    {
        $parent = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($parent <= 0 || !IPS_InstanceExists($parent)) {
            return;
        }
        $wanted = json_decode($this->GetConfigurationForParent(), true);
        if ($this->ParentConfigDiffers()) {
            $this->SendDebug('Client Socket', 'Übernehme ' . json_encode($wanted), 0);
            IPS_SetConfiguration($parent, (string) json_encode($wanted));
        } elseif ((int) IPS_GetInstance($parent)['InstanceStatus'] < 200) {
            return;   // richtig eingestellt und nicht im Fehler (z. B. gerade beim Verbinden)
        } elseif (time() - (int) $this->GetBuffer('ParentReopen') < self::REOPEN_SECONDS) {
            return;   // Gerät weiter nicht erreichbar – nicht im Sekundentakt neu öffnen
        } else {
            $this->SendDebug('Client Socket', 'Fehler ' . IPS_GetInstance($parent)['InstanceStatus'] . ' – neu öffnen', 0);
        }
        $this->SetBuffer('ParentReopen', (string) time());
        @IPS_ApplyChanges($parent);
    }

    private function StartHandshake(): void
    {
        $this->SetTimerInterval('Connect', 0);
        if ($this->Host() === '' || !$this->HasActiveParent()) {
            return;
        }
        if ($this->GetBuffer('WSState') === 'handshake') {
            // Keine Antwort auf den Verbindungsaufbau → Verbindung schließen, der Client Socket baut sie neu auf
            $this->SetBuffer('WSState', '');
            $this->ConnectionLost($this->Translate('Device did not answer the WebSocket request'));
            return;
        }
        $this->ResetConnection();
        $this->SetBuffer('FreshTCP', '');   // diese TCP-Verbindung ist jetzt verbraucht
        $this->SetBuffer('WSState', 'handshake');
        $this->SetBuffer('WSHost', $this->Host());
        // eigene Absenderkennung je Verbindung: eine noch nicht abgebaute alte Verbindung kann die neue nicht stören
        $this->SetBuffer('Src', 'symcon-shellyir-' . $this->InstanceID . '-' . bin2hex(random_bytes(3)));
        $this->ConnLog($this->T('WebSocket request sent to %s', $this->Host()));
        $this->SendRaw(ShellyIRWebSocket::HandshakeRequest($this->Host(), '/rpc', base64_encode(random_bytes(16))));
        $this->SetTimerInterval('Connect', self::HANDSHAKE_SECONDS * 1000);
    }

    /**
     * Erste Anfrage über den WebSocket. Damit meldet sich Symcon beim Gerät an (Absender „src“) – danach schickt
     * das Gerät seine Ereignisse. Ist ein Passwort gesetzt, kommt zuerst 401 mit den Angaben für die Anmeldung.
     */
    private function SendHello(int $id): void
    {
        // Sys.GetConfig ist geschützt: Antwortet das Gerät, ist Symcon angemeldet (Shelly.GetDeviceInfo wäre es nicht).
        // id 1 ohne Anmeldung, id 2 und 4 mit Anmeldung (zwei Schreibweisen von nc)
        $this->SetBuffer('Login', (string) $id);   // nur die Antwort auf genau diese Anfrage zählt
        $this->ConnLog($this->T('Login request %d sent', $id));
        $request = ['id' => $id, 'src' => $this->Source(), 'method' => 'Sys.GetConfig'];
        if ($id > 1) {
            $request['auth'] = json_decode($this->GetBuffer('WSAuth'), true);
        }
        $this->SendRaw(ShellyIRWebSocket::Encode((string) json_encode($request)));
    }

    private function HandleResponse(array $message, string $raw): void
    {
        $id = (int) $message['id'];
        if (($id === 1 || $id === 2 || $id === 4) && (string) $id !== $this->GetBuffer('Login')) {
            // Antwort auf eine ältere Anmeldung (z. B. vor einem Neuaufbau) – darf die laufende nicht stören
            $this->ConnLog($this->T('Answer %d ignored (no login running)', $id));
            return;
        }
        if (isset($message['error'])) {
            $code = (int) ($message['error']['code'] ?? 0);
            $this->SendDebug('Antwort ' . $id, self::Shorten($raw), 0);
            $this->ConnLog($this->T('Answer %d: error %d', $id, $code));
            $challenge = (string) ($message['error']['message'] ?? '');
            if ($code === 429 && ($id === 1 || $id === 2 || $id === 4)) {
                $this->LoginThrottled($id === 1);
            } elseif ($code === 401 && $id === 1) {
                // Zuerst die Schreibweise, mit der es zuletzt ging (an der Anlage 17.12.2026: nur nc als Zahl) –
                // jeder abgelehnte Versuch zählt beim Gerät als Fehlversuch
                $this->SetBuffer('LoginTries', '1');
                $this->AnswerWebSocketChallenge($challenge, $this->ReadAttributeString('GoodNc') === 'num');
            } elseif ($code === 401 && ($id === 2 || $id === 4) && $this->GetBuffer('LoginTries') === '1') {
                // Andere Schreibweise versuchen, bevor die Anmeldung als abgelehnt gilt
                $this->SetBuffer('LoginTries', '2');
                $this->AnswerWebSocketChallenge($challenge, $id === 2);
            } elseif ($code === 401 && ($id === 2 || $id === 4)) {
                $this->LoginRejected();
            }
            // 401 auf andere Anfragen (z. B. geschützte Methode ohne Anmeldedaten) ist keine abgelehnte Anmeldung
            // – die Verbindung bleibt (Build 23 baute sie dann neu auf und sammelte so Fehlversuche bis zur Sperre)
            return;
        }
        if ($id === 1 || $id === 2 || $id === 4) {
            // Verbunden und angemeldet
            $this->SetBuffer('Login', '');
            $this->SetBuffer('WSPass', $this->PasswordHash());
            $this->SetBuffer('AuthRetry', '');
            $this->SetBuffer('AuthSince', '');
            $wasLocked = $this->GetBuffer('AuthLockUntil') !== '';
            $this->SetBuffer('AuthLockUntil', '');
            if ($wasLocked) {
                $this->UpdateFormField('Overview', 'caption', $this->OverviewText());
            }
            $this->ConnLog($this->T('Logged in (answer %d)', $id));
            if ($this->ReadAttributeString('GoodPass') !== $this->PasswordHash()) {
                $this->WriteAttributeString('GoodPass', $this->PasswordHash());
            }
            $goodNc = $id === 4 ? 'num' : 'hex';
            if ($id !== 1 && $this->ReadAttributeString('GoodNc') !== $goodNc) {
                $this->WriteAttributeString('GoodNc', $goodNc);
            }
            $this->SendDebug('Verbunden', self::Shorten($raw), 0);
            $this->SendDeviceInfoRequest();
            // Laufzeit des Geräts ins Protokoll (per HTTP beim Lesen der Fernbedienungen): zeigt, ob eine Störung von
            // einem Neustart des Geräts kam. Nicht über den WebSocket – dort bräuchte jede geschützte Anfrage Anmeldedaten.
            $this->SetBuffer('UptimePending', '1');
            $wasDown = $this->GetBuffer('DownLogged') !== '' || $this->GetBuffer('AuthLogged') !== '' || $this->GetBuffer('LockLogged') !== '';
            $this->SetBuffer('DownLogged', '');
            $this->SetBuffer('AuthLogged', '');
            $this->SetBuffer('LockLogged', '');
            $this->SetStatusIfChanged(IS_ACTIVE);
            if ($wasDown) {
                $this->LogMessage($this->T('Connected to %s again', $this->DeviceLabel()), KL_NOTIFY);
            }
            $this->SetTimerInterval('Reload', 500);   // Fernbedienungen lesen (eigener Thread)
        }
        if ($id === 3 && is_array($message['result'])) {
            // Geräteangaben (auch Lebenszeichen – LastRX ist schon gesetzt)
            $info = array_intersect_key($message['result'], array_flip(['name', 'id', 'model', 'app', 'ver', 'gen']));
            if (json_encode($info) !== $this->ReadAttributeString('DeviceInfo')) {
                $this->WriteAttributeString('DeviceInfo', (string) json_encode($info));
                $this->UpdateFormField('Overview', 'caption', $this->OverviewText());
            }
        }
    }

    /** Einmal nach jeder Anmeldung: Laufzeit des Geräts ins Verbindungsprotokoll. */
    private function LogUptime(): void
    {
        if ($this->GetBuffer('UptimePending') === '') {
            return;
        }
        $this->SetBuffer('UptimePending', '');
        $res = $this->Rpc('Sys.GetStatus');
        if ($res['ok'] && isset($res['result']['uptime'])) {
            $this->ConnLog($this->T('Device running for %s', self::Duration((int) $res['result']['uptime'])));
        }
    }

    /** Dauer in Sekunden als kurzer Text („45 s“, „12 min“, „3 h 05 min“, „2 d 4 h“). */
    private static function Duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' min';
        }
        if ($seconds < 86400) {
            return sprintf('%d h %02d min', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
        }
        return sprintf('%d d %d h', intdiv($seconds, 86400), intdiv($seconds % 86400, 3600));
    }

    /**
     * Beide Schreibweisen der Anmeldung abgelehnt. Ging dasselbe Passwort vorher schon, ist es meist kein falsches
     * Passwort: Nach einer Störung (Gerät neu gestartet, WLAN weg) lehnt das Gerät die Anmeldung manchmal eine Weile
     * ab (an der Anlage nachts gesehen, 17.12.2026: drei Versuche in 15 s reichten nicht). Deshalb mit wachsenden
     * Pausen still weiter versuchen und erst nach AUTH_GRACE_SECONDS Ablehnung am Stück „Passwort falsch“ melden –
     * auch danach weiter versuchen, damit die Verbindung von selbst wiederkommt.
     * Ein Passwort, mit dem die Anmeldung noch nie ging (gerade eingetragen), ist sofort „falsch“.
     */
    private function LoginRejected(): void
    {
        if (!$this->PasswordKnownGood()) {
            $this->ConnLog($this->Translate('Login rejected – password wrong?'));
            $this->SetStatusIfChanged(self::STATUS_PASSWORD_WRONG);
            $this->LogOnce('auth', $this->Translate('Device rejected the password'), KL_ERROR);
            return;
        }
        $now = time();
        $since = (int) $this->GetBuffer('AuthSince');
        if ($since <= 0) {
            $since = $now;
            $this->SetBuffer('AuthSince', (string) $since);
        }
        $retry = (int) $this->GetBuffer('AuthRetry');
        $this->SetBuffer('AuthRetry', (string) ($retry + 1));
        $this->ResetConnection();
        $this->SetBuffer('FreshTCP', '');
        $elapsed = $now - $since;
        if ($elapsed < self::AUTH_GRACE_SECONDS) {
            $wait = self::AUTH_RETRY_STEPS[min($retry, count(self::AUTH_RETRY_STEPS) - 1)];
            $this->ConnLog($this->T('Login rejected although the password worked before (for %d s now) – new attempt in %d s', $elapsed, $wait));
            $this->SetStatusIfChanged(self::STATUS_CONNECTING);
            $this->SetTimerInterval('Connect', $wait * 1000);
            return;
        }
        $this->ConnLog($this->T('Login rejected for %d min – password changed on the device? New attempt in %d min', intdiv($elapsed, 60), intdiv(self::AUTH_RETRY_LATE_SECONDS, 60)));
        $this->SetStatusIfChanged(self::STATUS_PASSWORD_WRONG);
        $this->LogOnce('auth', $this->T('Device has been rejecting the password for %d minutes – was it changed on the device?', intdiv($elapsed, 60)), KL_ERROR);
        $this->SetTimerInterval('Connect', self::AUTH_RETRY_LATE_SECONDS * 1000);
    }

    /** Ging die Anmeldung mit dem eingetragenen Passwort schon einmal? */
    private function PasswordKnownGood(): bool
    {
        return $this->ReadAttributeString('GoodPass') === $this->PasswordHash();
    }

    /**
     * Das Gerät antwortet mit 429 (Firmware 2.0+, an der Anlage 17.12.2026 gesehen):
     * - auf die Anmeldung mit Passwort: Schutz gegen Passwort-Raten nach vielen Fehlversuchen. Jeder weitere Versuch
     *   vor Ablauf der Sperre verlängert sie nur – deshalb AUTH_LOCK_SECONDS gar nichts mehr versuchen, auch nicht per
     *   HTTP oder nach „Änderungen übernehmen“. Ein Neustart des Geräts hebt die Sperre auf.
     * - auf die erste Anfrage ohne Passwort: Gerät hat gerade keinen Platz für eine neue Anmeldung, kurz warten.
     * Beides ist kein falsches Passwort.
     */
    private function LoginThrottled(bool $nonceBusy): void
    {
        $this->ResetConnection();
        $this->SetBuffer('FreshTCP', '');
        if ($nonceBusy) {
            $this->ConnLog($this->T('Device busy (too many open logins) – new attempt in %d s', self::NONCE_BUSY_SECONDS));
            $this->SetStatusIfChanged(self::STATUS_CONNECTING);
            $this->SetTimerInterval('Connect', self::NONCE_BUSY_SECONDS * 1000);
            return;
        }
        $this->LockLogins();
        $this->SetTimerInterval('Connect', self::AUTH_LOCK_SECONDS * 1000);
    }

    /** Sperre des Geräts merken, melden (einmal) und anzeigen. */
    private function LockLogins(): void
    {
        $until = time() + self::AUTH_LOCK_SECONDS;
        $this->SetBuffer('AuthLockUntil', (string) $until);
        $this->ConnLog($this->T('Device blocks logins for now (too many failed attempts) – next attempt at %s', date('H:i', $until)));
        $this->SetStatusIfChanged(self::STATUS_LOCKED);
        $this->LogOnce('lock', $this->T('%s blocks logins for now (too many failed attempts) – next attempt at %s. Restarting the device lifts the block.', $this->DeviceLabel(), date('H:i', $until)), KL_WARNING);
        $this->UpdateFormField('Overview', 'caption', $this->OverviewText());
    }

    /** Sekunden, die die Sperre des Geräts noch läuft (0 = keine Sperre). */
    private function LockRemaining(): int
    {
        return max(0, (int) $this->GetBuffer('AuthLockUntil') - time());
    }

    /** Eintrag ins Verbindungsprotokoll (Formular des Controllers) und ins Debug. Passwörter stehen nie darin. */
    private function ConnLog(string $text): void
    {
        $this->SendDebug('Verbindung', $text, 0);
        $log = json_decode($this->ReadAttributeString('ConnLog'), true);
        $log = is_array($log) ? $log : [];
        $log[] = [time(), $text];
        $log = array_slice($log, -self::CONN_LOG_MAX);
        $this->WriteAttributeString('ConnLog', (string) json_encode($log));
        $this->UpdateFormField('ConnLog', 'values', (string) json_encode($this->ConnLogRows()));
    }

    /**
     * Verbindungsprotokoll als Text (älteste Einträge oben) – für „Als Text anzeigen“/„Herunterladen“ im Formular
     * und zum Weitergeben bei Fehlermeldungen. Enthält kein Passwort.
     */
    public function GetConnectionLog(): string
    {
        $lines = [
            ShellyIRVersion::Text(),
            $this->T('Controller %d · %s · status %d', $this->InstanceID, $this->OverviewText(), $this->GetStatus()),
            ''
        ];
        $log = json_decode($this->ReadAttributeString('ConnLog'), true);
        foreach (is_array($log) ? $log : [] as $entry) {
            $lines[] = date('d.m.Y H:i:s', (int) $entry[0]) . '  ' . (string) $entry[1];
        }
        return implode("\n", $lines);
    }

    /** Protokoll fürs Formular, neueste Einträge oben. */
    private function ConnLogRows(): array
    {
        $log = json_decode($this->ReadAttributeString('ConnLog'), true);
        $rows = [];
        foreach (array_reverse(is_array($log) ? $log : []) as $entry) {
            $rows[] = ['Time' => date('d.m. H:i:s', (int) $entry[0]), 'Event' => (string) $entry[1]];
        }
        return $rows;
    }

    /** Geräteangaben (Name, Kennung, Firmware) – nicht geschützt, dient auch als Lebenszeichen. */
    private function SendDeviceInfoRequest(): void
    {
        $this->SendRaw(ShellyIRWebSocket::Encode((string) json_encode(['id' => 3, 'src' => $this->Source(), 'method' => 'Shelly.GetDeviceInfo'])));
    }

    /** 401 über den WebSocket: Anmeldung nach Shelly-Doku (ha2 = SHA256("dummy_method:dummy_uri")). */
    private function AnswerWebSocketChallenge(string $challenge, bool $numericNc): void
    {
        $password = $this->ReadPropertyString('Password');
        if ($password === '') {
            $this->SetStatusIfChanged(self::STATUS_PASSWORD_MISSING);
            $this->LogOnce('auth', $this->Translate('Device is password protected – please enter the password'), KL_WARNING);
            return;
        }
        $c = json_decode($challenge, true);
        if (!is_array($c) || !isset($c['realm'], $c['nonce'])) {
            $this->SendDebug('Anmeldung', 'Unbekannte Antwort: ' . $challenge, 0);
            $this->SetStatusIfChanged(self::STATUS_PASSWORD_WRONG);
            return;
        }
        // cnonce muss eine Zahl sein (als Text abgelehnt: Build 1, „Passwort falsch“ bei richtigem Passwort).
        // nc: ab Firmware 2.0 Text aus 8 Hex-Ziffern; ältere Firmware schickt nc als Zahl mit und erwartet sie so zurück.
        $cnonce = random_int(100000000, 999999999);
        $nc = ($numericNc || isset($c['nc'])) ? (int) ($c['nc'] ?? 1) : '00000001';
        $ha1 = hash('sha256', 'admin:' . $c['realm'] . ':' . $password);
        $ha2 = hash('sha256', 'dummy_method:dummy_uri');
        $this->SetBuffer('WSAuth', (string) json_encode([
            'realm'     => $c['realm'],
            'username'  => 'admin',
            'nonce'     => $c['nonce'],
            'cnonce'    => $cnonce,
            'nc'        => $nc,
            'response'  => hash('sha256', $ha1 . ':' . $c['nonce'] . ':' . $nc . ':' . $cnonce . ':auth:' . $ha2),
            'algorithm' => 'SHA-256'
        ]));
        $this->SendDebug('Anmeldung', 'Anmeldung mit Passwort (nc ' . json_encode($nc) . ')', 0);
        $this->SendHello($numericNc ? 4 : 2);
    }

    /** Lebenszeichen: kleine Anfrage schicken; bleibt jede Antwort aus, Verbindung neu aufbauen. */
    private function KeepAlive(): void
    {
        if ($this->GetBuffer('WSState') !== 'open') {
            $this->SetTimerInterval('KeepAlive', 0);
            return;
        }
        if (time() - (int) $this->GetBuffer('LastRX') > self::STALE_SECONDS) {
            $this->CloseWebSocket();
            $this->ConnectionLost($this->T('No answer from the device for %d seconds', self::STALE_SECONDS));
            return;
        }
        $this->SendDeviceInfoRequest();
    }

    /** Verbindung ist weg: melden (einmal), Status setzen. Neu aufgebaut wird sie, sobald der Client Socket wieder verbunden ist. */
    private function ConnectionLost(string $why): void
    {
        $this->ConnLog($this->T('Connection lost: %s', $why));
        $this->SetTimerInterval('KeepAlive', 0);
        if ($this->GetStatus() === IS_ACTIVE && $this->GetBuffer('DownLogged') === '') {
            $this->SetBuffer('DownLogged', '1');
            $this->LogMessage($this->T('Connection to %s lost: %s', $this->DeviceLabel(), $why), KL_WARNING);
        }
        $this->SetStatusIfChanged(self::STATUS_NO_CONNECTION);
        $this->SetTimerInterval('Connect', 30 * 1000);   // neuer Versuch, falls der Client Socket verbunden bleibt
    }

    /** WebSocket schließen – das Gerät trennt dann die TCP-Verbindung, der Client Socket verbindet neu. */
    private function CloseWebSocket(): void
    {
        $this->SendRaw(ShellyIRWebSocket::Encode(pack('n', 1000), ShellyIRWebSocket::OP_CLOSE));
        $this->SetBuffer('WSState', '');
    }

    private function ResetConnection(): void
    {
        foreach (['WSState', 'HTTP', 'RX', 'Frag', 'FragOp', 'WSAuth', 'Login', 'WSPass'] as $name) {
            $this->SetBuffer($name, '');
        }
        $this->SetTimerInterval('Connect', 0);
        $this->SetTimerInterval('KeepAlive', 0);
    }

    private function SendRaw(string $bytes): void
    {
        if (!$this->HasActiveParent()) {
            return;
        }
        $this->SendDataToParent(json_encode(['DataID' => ShellyIRGuid::IO_TX, 'Buffer' => self::ToIO($bytes)]));
    }

    private function RegisterParent(): void
    {
        $old = (int) $this->GetBuffer('ParentID');
        $new = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($old === $new) {
            return;
        }
        if ($old > 0 && IPS_InstanceExists($old)) {
            $this->UnregisterMessage($old, IM_CHANGESTATUS);
        }
        if ($new > 0) {
            $this->RegisterMessage($new, IM_CHANGESTATUS);
        }
        $this->SetBuffer('ParentID', (string) $new);
    }

    /** Absenderkennung für das Gerät – eindeutig je Instanz und Verbindung. */
    private function Source(): string
    {
        $src = $this->GetBuffer('Src');
        return $src !== '' ? $src : 'symcon-shellyir-' . $this->InstanceID;
    }

    /** Symcon-I/Os transportieren Bytes als UTF-8-kodiertes Latin-1. */
    private static function ToIO(string $bytes): string
    {
        return mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
    }

    private static function FromIO(string $buffer): string
    {
        return mb_convert_encoding($buffer, 'ISO-8859-1', 'UTF-8');
    }

    // ------------------------------------------ Fernbedienungen und Tasten

    /**
     * Alle Fernbedienungen (irdevice) und Tasten (ircode) aus dem Gerät lesen. Das Gerät liefert sie seitenweise
     * (nur wenige Einträge je Antwort, weil die Pulszeiten lang sind). Gespeichert wird ohne Pulszeiten,
     * stattdessen das erkannte Protokoll. Geänderte Fernbedienungen bekommen eine Nachricht.
     */
    private function LoadInventory(): bool
    {
        if ($this->Host() === '') {
            return false;
        }
        $key = 'SIR_INV_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($key, 30000)) {
            return false;
        }
        try {
            $new = $this->ReadInventory($this->Host(), $this->ReadPropertyString('Password'));
            if ($new === null) {
                return false;
            }
            $old = $this->Inventory();
            $this->WriteAttributeString('Inventory', (string) json_encode($new));
            $this->SendDebug('Fernbedienungen', count($new['devices']) . ' Fernbedienungen, ' . count($new['codes']) . ' Tasten', 0);
            $this->NotifyChanged($old, $new);
            // Konfigurator: Liste im offenen Formular neu laden (Device 0 erreicht keine Fernbedienung)
            $this->SendDataToChildren(json_encode(['DataID' => ShellyIRGuid::TO_DEVICE, 'Event' => 'loaded', 'Device' => 0]));
            $this->UpdateFormField('Overview', 'caption', $this->OverviewText());
            return true;
        } finally {
            IPS_SemaphoreLeave($key);
        }
    }

    /** @return array{devices:array,codes:array}|null */
    private function ReadInventory(string $host, string $password): ?array
    {
        $devices = [];
        $codes = [];
        $offset = 0;
        for ($page = 0; $page < self::PAGES_MAX; $page++) {
            $res = $this->RpcTo($host, $password, 'Shelly.GetComponents', ['offset' => $offset, 'dynamic_only' => true, 'include' => ['config']], 10);
            if (!$res['ok'] || !is_array($res['result'])) {
                $this->SendDebug('Fernbedienungen', 'Lesen fehlgeschlagen: ' . $this->ErrorText($res), 0);
                return null;
            }
            $components = $res['result']['components'] ?? [];
            foreach ($components as $comp) {
                $this->AddComponent($comp, $devices, $codes);
            }
            $offset += count($components);
            if (count($components) === 0 || $offset >= (int) ($res['result']['total'] ?? 0)) {
                break;
            }
        }
        ksort($devices);
        ksort($codes);
        return ['devices' => $devices, 'codes' => $codes];
    }

    private function AddComponent(array $comp, array &$devices, array &$codes): void
    {
        $key = (string) ($comp['key'] ?? '');
        $config = is_array($comp['config'] ?? null) ? $comp['config'] : [];
        if (str_starts_with($key, 'irdevice:')) {
            $id = (int) substr($key, 9);
            $devices[(string) $id] = [
                'name'  => (string) ($config['name'] ?? ''),
                'type'  => (string) ($config['type'] ?? ''),
                'model' => (string) ($config['model'] ?? '')
            ];
        } elseif (str_starts_with($key, 'ircode:')) {
            $id = (int) substr($key, 7);
            $codes[(string) $id] = [
                'name'     => (string) ($config['name'] ?? ''),
                'function' => (string) ($config['function'] ?? ''),
                'device'   => (int) ($config['device_id'] ?? 0),
                'protocol' => ShellyIRCodec::Describe(is_array($config['timings'] ?? null) ? $config['timings'] : [])
            ];
        }
    }

    /** Fernbedienungen, deren Angaben oder Tasten sich geändert haben, eine Nachricht schicken. */
    private function NotifyChanged(array $old, array $new): void
    {
        $ids = array_unique(array_merge(array_keys($old['devices'] ?? []), array_keys($new['devices'] ?? [])));
        foreach ($ids as $id) {
            if (self::DeviceSnapshot($old, (int) $id) === self::DeviceSnapshot($new, (int) $id)) {
                continue;
            }
            $this->SendDataToChildren(json_encode(['DataID' => ShellyIRGuid::TO_DEVICE, 'Event' => 'inventory', 'Device' => (int) $id]));
        }
    }

    private static function DeviceSnapshot(array $inventory, int $device): string
    {
        $codes = array_filter($inventory['codes'] ?? [], static fn ($c) => (int) $c['device'] === $device);
        return (string) json_encode([$inventory['devices'][(string) $device] ?? null, $codes]);
    }

    private function Inventory(): array
    {
        $inventory = json_decode($this->ReadAttributeString('Inventory'), true);
        return is_array($inventory) ? $inventory : [];
    }

    // ------------------------------------------------------------- Anlernen

    /**
     * Auf das nächste Rohsignal warten (läuft im Thread der anfragenden Fernbedienung, ReceiveData legt das Signal im
     * Buffer ab). Schaltet „Rohsignale melden“ im Gerät ein, falls aus. Kennt das Gerät die Taste schon, steht sie in Known.
     */
    private function WaitRaw(int $timeout): array
    {
        $timeout = max(1, min(self::LEARN_TIMEOUT_MAX, $timeout));
        $config = $this->Rpc('IR.GetConfig');
        if (!$config['ok']) {
            return ['OK' => false, 'Message' => $this->ErrorText($config)];
        }
        if (empty($config['result']['raw_receive'])) {
            $set = $this->Rpc('IR.SetConfig', ['config' => ['raw_receive' => true]]);
            if (!$set['ok']) {
                return ['OK' => false, 'Message' => $this->ErrorText($set)];
            }
            $this->LogMessage($this->Translate('Raw signals switched on in the device (needed for learning keys)'), KL_NOTIFY);
        }
        $since = microtime(true);
        $raw = null;
        while (microtime(true) - $since < $timeout) {
            $last = json_decode($this->GetBuffer('LastRaw'), true);
            if (is_array($last) && (float) $last['t'] > $since) {
                $raw = $last;
                break;
            }
            $this->Pause(100);
        }
        if ($raw === null) {
            return ['OK' => false, 'Message' => $this->Translate('No signal received.')];
        }
        $this->Pause(400);   // erkennt das Gerät die Taste, meldet es sie gleich nach dem Rohsignal
        $known = null;
        [$code, $t] = array_pad(explode('|', $this->GetBuffer('LastKnown')), 2, '0');
        if ((float) $t >= (float) $raw['t'] - 0.5 && isset($this->Inventory()['codes'][$code])) {
            $c = $this->Inventory()['codes'][$code];
            $known = ['Code' => (int) $code, 'Name' => $c['name'], 'Device' => $c['device'],
                'Remote' => (string) ($this->Inventory()['devices'][(string) $c['device']]['name'] ?? '')];
        }
        $timings = self::FirstFrame($raw['timings']);
        return ['OK' => true, 'Timings' => $timings, 'Protocol' => ShellyIRCodec::Describe($timings), 'Known' => $known];
    }

    /**
     * Beim Gedrückthalten enthält das Rohsignal viele Wiederholungen – gespeichert wird nur der erste Rahmen samt
     * kurzem Wiederholrahmen (wie das Gerät selbst anlernt). Am Ende muss ein Puls stehen, keine Pause.
     */
    private static function FirstFrame(array $timings): array
    {
        $out = [];
        foreach ($timings as $value) {
            $value = (int) $value;
            if ($value < 0 && -$value >= self::FRAME_GAP_US) {
                break;
            }
            $out[] = $value;
            if (count($out) >= self::TIMINGS_MAX) {
                break;
            }
        }
        while (count($out) > 0 && end($out) < 0) {
            array_pop($out);
        }
        return $out;
    }

    private function StoreCode(int $device, string $name, array $timings): array
    {
        $res = $this->Rpc('IRDevice.StoreCode', ['id' => $device, 'name' => $name, 'timings' => array_map('intval', $timings), 'freq' => 38000], 10);
        if (!$res['ok']) {
            return ['OK' => false, 'Message' => $this->ErrorText($res)];
        }
        $this->LoadInventory();
        foreach ($this->Inventory()['codes'] ?? [] as $code => $c) {
            if ((int) $c['device'] === $device && $c['name'] === $name) {
                return ['OK' => true, 'Code' => (int) $code];
            }
        }
        return ['OK' => true, 'Code' => 0];
    }

    private function AddDevice(string $name): array
    {
        $res = $this->Rpc('IR.AddDevice', ['config' => ['name' => $name]], 10);
        if (!$res['ok']) {
            return ['OK' => false, 'Message' => $this->ErrorText($res)];
        }
        $this->LoadInventory();
        return ['OK' => true, 'Device' => (int) ($res['result']['id'] ?? 0)];
    }

    /** Warten (im Test ersetzbar). */
    protected function Pause(int $milliseconds): void
    {
        IPS_Sleep($milliseconds);
    }

    // ------------------------------------------------------------- HTTP-RPC

    /**
     * Ein RPC-Aufruf per HTTP. Verlangt das Gerät eine Anmeldung (401), wird er mit Digest-Anmeldung wiederholt.
     * @return array{ok:bool,result:mixed,err:string,msg:string}
     */
    private function Rpc(string $method, array $params = [], int $timeout = 5): array
    {
        if ($this->LockRemaining() > 0) {
            return ['ok' => false, 'result' => null, 'err' => 'locked', 'msg' => ''];   // nicht anfragen: verlängert die Sperre
        }
        $res = $this->RpcTo($this->Host(), $this->ReadPropertyString('Password'), $method, $params, $timeout);
        if ($res['err'] === 'locked') {
            $this->LockLogins();
        }
        return $res;
    }

    /** @return array{ok:bool,result:mixed,err:string,msg:string} */
    private function RpcTo(string $host, string $password, string $method, array $params = [], int $timeout = 5): array
    {
        if ($host === '') {
            return ['ok' => false, 'result' => null, 'err' => 'config', 'msg' => ''];
        }
        $frame = ['id' => 1, 'method' => $method];
        if (count($params) > 0) {
            $frame['params'] = $params;
        }
        $url = 'http://' . $host . '/rpc';
        $body = (string) json_encode($frame);
        $res = $this->HttpPost($url, $body, [], $timeout);
        if ($res['code'] === 429) {
            return ['ok' => false, 'result' => null, 'err' => 'busy', 'msg' => ''];
        }
        if ($res['code'] === 401) {
            if ($password === '') {
                return ['ok' => false, 'result' => null, 'err' => 'auth_missing', 'msg' => ''];
            }
            $header = self::DigestHeader($res['auth'], $password);
            if ($header === '') {
                return ['ok' => false, 'result' => null, 'err' => 'rpc', 'msg' => 'unknown login method'];
            }
            $res = $this->HttpPost($url, $body, ['Authorization: ' . $header], $timeout);
            if ($res['code'] === 429) {
                return ['ok' => false, 'result' => null, 'err' => 'locked', 'msg' => ''];
            }
            if ($res['code'] === 401) {
                return ['ok' => false, 'result' => null, 'err' => 'auth_wrong', 'msg' => ''];
            }
        }
        if ($res['code'] === 0) {
            return ['ok' => false, 'result' => null, 'err' => 'offline', 'msg' => ''];
        }
        $data = json_decode($res['body'], true);
        if (!is_array($data)) {
            return ['ok' => false, 'result' => null, 'err' => 'rpc', 'msg' => 'HTTP ' . $res['code']];
        }
        if (isset($data['error'])) {
            $msg = is_array($data['error']) ? (string) ($data['error']['message'] ?? json_encode($data['error'])) : (string) $data['error'];
            return ['ok' => false, 'result' => null, 'err' => 'rpc', 'msg' => $msg];
        }
        return ['ok' => true, 'result' => $data['result'] ?? null, 'err' => '', 'msg' => ''];
    }

    /** Authorization-Kopfzeile nach RFC 7616 (Digest, SHA-256, qop=auth) aus der 401-Antwort des Geräts. */
    private static function DigestHeader(string $challenge, string $password): string
    {
        if (stripos($challenge, 'Digest') === false
            || !preg_match('/realm="?([^",]+)"?/i', $challenge, $realm)
            || !preg_match('/nonce="?([^",]+)"?/i', $challenge, $nonce)) {
            return '';
        }
        if (preg_match('/algorithm="?([^",\s]+)"?/i', $challenge, $algo) && strtoupper($algo[1]) !== 'SHA-256') {
            return '';
        }
        $nc = '00000001';
        $cnonce = bin2hex(random_bytes(8));
        $ha1 = hash('sha256', 'admin:' . $realm[1] . ':' . $password);
        $ha2 = hash('sha256', 'POST:/rpc');
        $response = hash('sha256', $ha1 . ':' . $nonce[1] . ':' . $nc . ':' . $cnonce . ':auth:' . $ha2);
        return 'Digest username="admin", realm="' . $realm[1] . '", nonce="' . $nonce[1] . '", uri="/rpc", '
            . 'cnonce="' . $cnonce . '", nc=' . $nc . ', qop=auth, response="' . $response . '", algorithm=SHA-256';
    }

    /** @return array{code:int,body:string,auth:string} */
    protected function HttpPost(string $url, string $body, array $headers, int $timeout): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_HEADER            => true,
            CURLOPT_NOSIGNAL          => true,
            CURLOPT_CONNECTTIMEOUT_MS => 3000,
            CURLOPT_TIMEOUT           => $timeout,
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => $body,
            CURLOPT_HTTPHEADER        => array_merge(['Content-Type: application/json'], $headers)
        ]);
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $error = curl_error($ch);
        curl_close($ch);
        $head = substr($raw, 0, $headerSize);
        $answer = (string) substr($raw, $headerSize);
        $auth = preg_match('/^WWW-Authenticate:\s*(.+)$/mi', $head, $m) ? trim($m[1]) : '';
        $this->SendDebug('HTTP ' . $body, 'HTTP ' . $code . ' ' . ($code === 0 ? $error : self::Shorten($answer)), 0);
        return ['code' => $code, 'body' => $answer, 'auth' => $auth];
    }

    private function ErrorText(array $res): string
    {
        switch ($res['err']) {
            case 'offline':
                return $this->Translate('device not reachable');
            case 'auth_missing':
                return $this->Translate('password missing');
            case 'auth_wrong':
                return $this->Translate('password wrong');
            case 'locked':
                return $this->Translate('device blocks logins for now (too many failed attempts)');
            case 'busy':
                return $this->Translate('device busy, please try again shortly');
            case 'config':
                return $this->Translate('no address entered');
        }
        return (string) $res['msg'];
    }

    // ------------------------------------------------------------ Anzeige

    private function OverviewText(): string
    {
        if ($this->Host() === '') {
            return $this->Translate('Enter the address of the Shelly IR Controller and apply.');
        }
        $info = json_decode($this->ReadAttributeString('DeviceInfo'), true);
        $parts = [];
        if (is_array($info) && ($info['id'] ?? '') !== '') {
            $parts[] = $this->DeviceLabel();
            $parts[] = $this->T('Firmware %s', (string) ($info['ver'] ?? '?'));
        }
        $parts[] = $this->InventoryText();
        $wait = $this->LockRemaining();
        if ($wait > 0) {
            $parts[] = $this->T('logins blocked by the device until %s', date('H:i', time() + $wait));
        }
        return implode(' · ', $parts);
    }

    private function InventoryText(): string
    {
        $inventory = $this->Inventory();
        return $this->T('%d remotes, %d keys', count($inventory['devices'] ?? []), count($inventory['codes'] ?? []));
    }

    /** „IRG4 (shellyirg4-…)“ bzw. Adresse, solange das Gerät unbekannt ist. */
    private function DeviceLabel(): string
    {
        $info = json_decode($this->ReadAttributeString('DeviceInfo'), true);
        $id = is_array($info) ? (string) ($info['id'] ?? '') : '';
        $name = is_array($info) ? (string) ($info['name'] ?? '') : '';
        if ($id === '') {
            return $this->Host();
        }
        return $name !== '' ? $name . ' (' . $id . ')' : $id;
    }

    private function LogOnce(string $key, string $text, int $type): void
    {
        $buffer = ucfirst($key) . 'Logged';
        if ($this->GetBuffer($buffer) !== '') {
            return;
        }
        $this->SetBuffer($buffer, '1');
        $this->LogMessage($text, $type);
    }

    private function Host(): string
    {
        return trim($this->ReadPropertyString('Host'));
    }

    private static function Shorten(string $text): string
    {
        return strlen($text) > 600 ? substr($text, 0, 600) . ' …' : $text;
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
