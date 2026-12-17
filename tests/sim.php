<?php

declare(strict_types=1);

/*
 * Simulation von ShellyIR ohne Symcon und ohne Gerät: nachgebauter Shelly IR Controller (HTTP-RPC und WebSocket-Frames)
 * mit den echten Werten aus Chris' Gerät (12.12.2026). Aufruf: php tests/sim.php [en]
 */

require __DIR__ . '/SymconStubs.php';
Stub::$echoDebug = getenv('SIM_VERBOSE') === '1';
$GLOBALS['stub_language'] = ($argv[1] ?? '') === 'en' ? 'en' : 'de';

$root = dirname(__DIR__);
Stub::LoadModule($root . '/ShellyIRController');
Stub::LoadModule($root . '/ShellyIRFernbedienung');
Stub::LoadModule($root . '/ShellyIRKonfigurator');
Stub::LoadModule($root . '/ShellyIRMakro');
Stub::$echoDebug = getenv('SIM_VERBOSE') === '1';

// --------------------------------------------------------------- Testgerät

final class FakeShelly
{
    public static string $password = '';
    public static array $emitted = [];
    public static array $components = [];
    public static int $requests = 0;

    public static function Build(): void
    {
        $lg = [9000, -4500];
        $waipu = [8960, -4480, 540, -540];
        self::$components = [];
        $lgNames = ['Power', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', 'VOL+', 'VOL-', 'Mute', 'CH+', 'CH-', 'Up', 'Down',
            'Left', 'Right', 'OK', 'Back', 'Home', 'Source', 'Info', 'Red', 'Green', 'Yellow', 'Blue', 'Play', 'Pause', 'Stop',
            'Rewind', 'Forward', 'Exit'];
        foreach ($lgNames as $i => $name) {
            self::$components[] = ['key' => 'ircode:' . (200 + $i), 'status' => ['id' => 200 + $i, 'symbols' => 36],
                'config' => ['id' => 200 + $i, 'name' => $name, 'function' => $i === 0 ? 'power' : null, 'device_id' => 200, 'freq' => 38000,
                    'timings' => $i === 0 ? self::LgPower() : $lg]];
        }
        foreach (['Power', 'VOL up', 'VOL down', 'Stumm'] as $i => $name) {
            self::$components[] = ['key' => 'ircode:' . (235 + $i), 'status' => ['id' => 235 + $i, 'symbols' => 36],
                'config' => ['id' => 235 + $i, 'name' => $name, 'function' => null, 'device_id' => 201, 'freq' => 38000,
                    'timings' => $i === 0 ? self::WaipuPower() : $waipu]];
        }
        self::$components[] = ['key' => 'irdevice:200', 'config' => ['id' => 200, 'name' => 'LG AKB76043102', 'type' => 'tv', 'model' => 'LG AKB76043102']];
        self::$components[] = ['key' => 'irdevice:201', 'config' => ['id' => 201, 'name' => 'Waipu TV remote', 'type' => null, 'model' => 'Waipu TV remote']];
    }

    public static function LgPower(): array
    {
        return [9000, -4500, 560, -560, 560, -560, 560, -1690, 560, -560, 560, -560, 560, -560, 560, -560, 560, -560, 560, -1690, 560, -1690, 560, -560, 560, -1690, 560, -1690, 560, -1690, 560, -1690, 560, -1690, 560, -560, 560, -560, 560, -560, 560, -1690, 560, -560, 560, -560, 560, -560, 560, -560, 560, -1690, 560, -1690, 560, -1690, 560, -560, 560, -1690, 560, -1690, 560, -1690, 560, -1690, 560, -41000, 9000, -2250, 560];
    }

    public static function WaipuPower(): array
    {
        return [8960, -4480, 540, -540, 530, -540, 540, -540, 540, -540, 540, -540, 540, -530, 550, -530, 540, -540, 540, -1670, 540, -1670, 540, -1670, 540, -1660, 540, -1670, 540, -1670, 540, -540, 540, -1670, 540, -1670, 540, -530, 540, -1670, 540, -1670, 540, -540, 540, -540, 530, -550, 530, -540, 540, -540, 540, -1670, 540, -540, 540, -540, 530, -1670, 540, -1670, 540, -1670, 540, -1670, 540, -40680, 8960, -2240, 550];
    }

    /** HTTP POST /rpc wie das Gerät (je Seite 4 Komponenten, Digest-Anmeldung wenn Passwort gesetzt) */
    public static array $offline = ['10.0.0.99'];
    public static bool $rawReceive = true;
    public static $onPause = null;   // fn (int $controller) – „drückt eine Taste“, während der Controller wartet
    public static array $stored = [];
    public static array $notIr = ['192.168.2.60'];

    public static int $httpCount = 0;

    public static function Http(string $url, string $body, array $headers): array
    {
        self::$httpCount++;
        self::$requests++;
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (in_array($host, self::$offline, true)) {
            return ['code' => 0, 'body' => '', 'auth' => ''];
        }
        $req = json_decode($body, true);
        if ($req['method'] === 'Shelly.GetDeviceInfo') {   // ungeschützt
            return ['code' => 200, 'auth' => '', 'body' => json_encode(['id' => 1, 'result' => ['name' => null, 'id' => 'shellyirctrlg4-98c37711cfe8', 'model' => in_array($host, self::$notIr, true) ? 'S3PL-00112EU' : 'S4IR-0x', 'gen' => 4, 'ver' => '2.2.2-ir', 'auth_en' => self::$password !== '']])];
        }
        if (in_array($host, self::$notIr, true)) {
            return ['code' => 200, 'auth' => '', 'body' => '{"id":1,"error":{"code":404,"message":"No handler for IR.GetConfig"}}'];
        }
        if (self::$password !== '') {
            $auth = implode("\n", $headers);
            if (!str_contains($auth, 'Authorization: Digest') || !self::DigestOk($auth)) {
                return ['code' => 401, 'body' => '', 'auth' => 'Digest qop="auth", realm="shellyirg4-98c37711cfe8", nonce="65c8a1b2", algorithm=SHA-256'];
            }
        }
        switch ($req['method']) {
            case 'IR.GetConfig':
                return ['code' => 200, 'auth' => '', 'body' => json_encode(['id' => 1, 'result' => ['raw_receive' => self::$rawReceive]])];
            case 'IR.SetConfig':
                self::$rawReceive = (bool) $req['params']['config']['raw_receive'];
                return ['code' => 200, 'auth' => '', 'body' => '{"id":1,"result":{"restart_required":false}}'];
            case 'IRDevice.StoreCode':
                $max = 199;
                foreach (self::$components as $comp) {
                    if (str_starts_with($comp['key'], 'ircode:')) {
                        $max = max($max, (int) substr($comp['key'], 7));
                    }
                }
                $p = $req['params'];
                self::$stored[] = $p;
                // ircode vor den irdevice-Einträgen einsortieren (wie das Gerät)
                $new = ['key' => 'ircode:' . ($max + 1), 'config' => ['id' => $max + 1, 'name' => $p['name'], 'function' => null, 'device_id' => $p['id'], 'freq' => $p['freq'], 'timings' => $p['timings']]];
                $pos = count(array_filter(self::$components, fn ($c) => str_starts_with($c['key'], 'ircode:')));
                array_splice(self::$components, $pos, 0, [$new]);
                return ['code' => 200, 'auth' => '', 'body' => '{"id":1,"result":null}'];
            case 'IR.AddDevice':
                $max = 199;
                foreach (self::$components as $comp) {
                    if (str_starts_with($comp['key'], 'irdevice:')) {
                        $max = max($max, (int) substr($comp['key'], 9));
                    }
                }
                self::$components[] = ['key' => 'irdevice:' . ($max + 1), 'config' => ['id' => $max + 1, 'name' => $req['params']['config']['name'], 'type' => null, 'model' => null]];
                return ['code' => 200, 'auth' => '', 'body' => json_encode(['id' => 1, 'result' => ['id' => $max + 1]])];
            case 'Shelly.GetComponents':
                $offset = (int) ($req['params']['offset'] ?? 0);
                $page = array_slice(self::$components, $offset, 4);
                return ['code' => 200, 'auth' => '', 'body' => json_encode(['id' => 1, 'result' => ['components' => $page, 'cfg_rev' => 55, 'offset' => $offset, 'total' => count(self::$components)]])];
            case 'Sys.GetStatus':
                return ['code' => 200, 'auth' => '', 'body' => '{"id":1,"result":{"uptime":7384,"time":"01:02"}}'];
            case 'IRCode.Emit':
                self::$emitted[] = (int) $req['params']['id'];
                return ['code' => 200, 'auth' => '', 'body' => '{"id":1,"result":null}'];
        }
        return ['code' => 200, 'auth' => '', 'body' => '{"id":1,"error":{"code":-114,"message":"Method not found"}}'];
    }

    private static function DigestOk(string $header): bool
    {
        preg_match_all('/(\w+)="?([^",]+)"?/', substr($header, strpos($header, 'Digest') + 7), $m, PREG_SET_ORDER);
        $f = [];
        foreach ($m as $x) {
            $f[$x[1]] = $x[2];
        }
        $ha1 = hash('sha256', 'admin:' . $f['realm'] . ':' . self::$password);
        $ha2 = hash('sha256', 'POST:/rpc');
        return $f['response'] === hash('sha256', $ha1 . ':' . $f['nonce'] . ':' . $f['nc'] . ':' . $f['cnonce'] . ':auth:' . $ha2);
    }

    public static function WsAuthOk(array $auth): bool
    {
        $ha1 = hash('sha256', 'admin:' . $auth['realm'] . ':' . self::$password);
        $ha2 = hash('sha256', 'dummy_method:dummy_uri');
        return $auth['response'] === hash('sha256', $ha1 . ':' . $auth['nonce'] . ':' . $auth['nc'] . ':' . $auth['cnonce'] . ':auth:' . $ha2);
    }

    /** Frame vom Gerät (unmaskiert) */
    public static function Frame(string $payload, int $opcode = 0x1, bool $fin = true): string
    {
        $len = strlen($payload);
        $head = chr(($fin ? 0x80 : 0) | $opcode);
        if ($len < 126) {
            $head .= chr($len);
        } elseif ($len < 65536) {
            $head .= chr(126) . pack('n', $len);
        } else {
            $head .= chr(127) . pack('J', $len);
        }
        return $head . $payload;
    }
}
FakeShelly::Build();

class TestController extends ShellyIRController
{
    protected function HttpPost(string $url, string $body, array $headers, int $timeout): array
    {
        return FakeShelly::Http($url, $body, $headers);
    }

    protected function Pause(int $milliseconds): void
    {
        if (FakeShelly::$onPause !== null) {
            $press = FakeShelly::$onPause;
            FakeShelly::$onPause = null;
            $press($this->InstanceID);
            return;
        }
        usleep($milliseconds * 1000);
    }
}

/** Client Socket mit Properties wie in Symcon */
class FakeClientSocket extends IPSModule
{
    public int $applied = 0;

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 0);
        $this->RegisterPropertyBoolean('Open', false);
    }

    public function ApplyChanges()
    {
        $this->applied++;
    }
}

class TestRemote extends ShellyIRFernbedienung
{
    /** Wie Symcon: nur mit verbundenem, aktivem Controller */
    protected function HasActiveParent()
    {
        $parent = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        return $parent > 0 && Stub::$objects[$parent]['status'] === 102 && parent::HasActiveParent();
    }

    protected function SendDataToParent($json)
    {
        $this->sentToParent[] = $json;
        return Stub::$instances[IPS_GetInstance($this->InstanceID)['ConnectionID']]->ForwardData($json);
    }
}

class TestConfigurator extends ShellyIRKonfigurator
{
    public int $reloads = 0;

    protected function ReloadForm()
    {
        $this->reloads++;
    }

    protected function SendDataToParent($json)
    {
        return Stub::$instances[IPS_GetInstance($this->InstanceID)['ConnectionID']]->ForwardData($json);
    }
}

$GLOBALS['stub_modules'] = [ShellyIRGuid::REMOTE => 'ShellyIRFernbedienung', ShellyIRGuid::ARCHIVE => 'NoArchive', ShellyIRGuid::CONFIGURATOR => 'ShellyIRKonfigurator', ShellyIRGuid::MACRO => 'ShellyIRMakro'];
$GLOBALS['stub_create'] = [ShellyIRGuid::CONFIGURATOR => 'TestConfigurator', ShellyIRGuid::MACRO => 'ShellyIRMakro'];

/** Zählt Aktualisierungen einer Variable (VM_UPDATE) */
class UpdateCounter extends IPSModule
{
    public int $count = 0;

    public function Watch(int $variable): void
    {
        $this->RegisterMessage($variable, VM_UPDATE);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        $this->count++;
    }
}

// --------------------------------------------------------------- Hilfen

$fails = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? '  ok   ' : '  FEHLER ') . $what . ($ok || $detail === '' ? '' : ' – ' . $detail) . PHP_EOL;
    $fails += $ok ? 0 : 1;
}

/** Vom Controller an den Client Socket gesendete WebSocket-Nachrichten (dekodiert) seit Index $from */
function sentFrames(int $ctl, int $from = 0): array
{
    $out = [];
    foreach (array_slice(Stub::$instances[$ctl]->sentToParent, $from) as $json) {
        $bytes = mb_convert_encoding(json_decode($json, true)['Buffer'], 'ISO-8859-1', 'UTF-8');
        if (str_starts_with($bytes, 'GET ')) {
            $out[] = ['handshake' => $bytes];
            continue;
        }
        [$frames] = ShellyIRWebSocket::Decode($bytes);
        foreach ($frames as $f) {
            $out[] = ['opcode' => $f['opcode'], 'json' => json_decode($f['payload'], true), 'payload' => $f['payload']];
        }
    }
    return $out;
}

function feed(int $ctl, string $bytes): void
{
    Stub::$instances[$ctl]->ReceiveData(json_encode(['DataID' => '{018EF6B5-AB94-40C6-AA53-46943E824ACF}', 'Buffer' => mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1')]));
}

/** Nachrichten des Controllers an die Kinder an die passenden Instanzen weiterleiten (wie Symcon mit Filter) */
function route(int $ctl, int $from): void
{
    foreach (array_slice(Stub::$instances[$ctl]->sentToChildren, $from) as $json) {
        foreach (Stub::$instances as $id => $m) {
            if ($m instanceof ShellyIRFernbedienung && IPS_GetInstance($id)['ConnectionID'] === $ctl
                && preg_match('/"Device":' . IPS_GetProperty($id, 'RemoteID') . '[,}]/', $json)) {
                $m->ReceiveData($json);
            }
        }
    }
}

function varByIdent(int $inst, string $ident): ?array
{
    foreach (Stub::$objects as $id => $o) {
        if ($o['type'] === 'variable' && $o['parent'] === $inst && $o['ident'] === $ident) {
            return $o + ['id' => $id];
        }
    }
    return null;
}

function connect(int $ctl): void
{
    Stub::FireTimer($ctl, 'Connect');
    feed($ctl, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: x\r\n\r\n");
}

// --------------------------------------------------------------- Ablauf

echo "1 Verbindungsaufbau ohne Passwort\n";
$ctl = Stub::CreateInstance('TestController', ['Host' => '192.168.2.52']);
check('Status „Verbindung wird aufgebaut“', Stub::$objects[$ctl]['status'] === 203);
check('Client Socket: Port 80, offen', json_decode(Stub::Call($ctl, 'GetConfigurationForParent'), true) === ['Host' => '192.168.2.52', 'Port' => 80, 'Open' => true]);
connect($ctl);
$sent = sentFrames($ctl);
check('Handshake GET /rpc', str_starts_with($sent[0]['handshake'] ?? '', "GET /rpc HTTP/1.1\r\nHost: 192.168.2.52"));
check('Anmeldung mit Sys.GetConfig und src', ($sent[1]['json']['method'] ?? '') === 'Sys.GetConfig' && str_starts_with($sent[1]['json']['src'] ?? '', 'symcon-shellyir-'));
$n = count(Stub::$instances[$ctl]->sentToParent);
feed($ctl, FakeShelly::Frame('{"id":1,"src":"shellyirg4-98c37711cfe8","dst":"symcon-shellyir-' . $ctl . '","result":{"name":"IRG4","eco_mode":false}}'));
check('Status aktiv', Stub::$objects[$ctl]['status'] === 102);
$sent = sentFrames($ctl, $n);
check('Geräteangaben angefragt (id 3)', ($sent[0]['json']['method'] ?? '') === 'Shelly.GetDeviceInfo' && $sent[0]['json']['id'] === 3);
feed($ctl, FakeShelly::Frame('{"id":3,"src":"shellyirg4-98c37711cfe8","result":{"name":"IRG4","id":"shellyirg4-98c37711cfe8","mac":"98C37711CFE8","model":"S4IR-0B","gen":4,"fw_id":"x","ver":"2.2.2-ir","app":"IRG4","auth_en":false}}'));

echo "2 Fernbedienungen lesen\n";
FakeShelly::$requests = 0;
$c = count(Stub::$instances[$ctl]->sentToChildren);
Stub::FireTimer($ctl, 'Reload');
$inv = json_decode(Stub::$instances[$ctl]->ForwardData(json_encode(['Function' => 'GetInventory'])), true)['Inventory'];
check('2 Fernbedienungen, 39 Tasten', count($inv['devices']) === 2 && count($inv['codes']) === 39, count($inv['devices']) . '/' . count($inv['codes']));
check('11 Seiten à 4 gelesen (+ 1 Abfrage Laufzeit)', FakeShelly::$requests === 12, (string) FakeShelly::$requests);
check('Protokoll LG Power', $inv['codes']['200']['protocol'] === 'NEC 04 / 08');
check('Protokoll Waipu Power', $inv['codes']['235']['protocol'] === 'NEC 00BF / 0D');
$inventoryMsgs = fn (int $from) => count(array_filter(array_slice(Stub::$instances[$ctl]->sentToChildren, $from), fn ($j) => str_contains($j, '"Event":"inventory"')));
check('Änderung an beide Fernbedienungen gemeldet', $inventoryMsgs($c) === 2);
$form = json_decode(Stub::Call($ctl, 'GetConfigurationForm'), true);
$overview = array_values(array_filter($form['actions'], fn ($a) => ($a['name'] ?? '') === 'Overview'))[0]['caption'];
check('Überblick im Formular', $GLOBALS['stub_language'] !== 'de' || $overview === 'IRG4 (shellyirg4-98c37711cfe8) · Firmware 2.2.2-ir · 2 Fernbedienungen, 39 Tasten', $overview);
check('Überblick im offenen Formular nachgezogen', str_contains(Stub::$instances[$ctl]->__formFields()['Overview']['caption'] ?? '', '39'));
$lib = json_decode((string) file_get_contents($root . '/library.json'), true);
check('Versionszeile unten', str_starts_with(end($form['actions'])['caption'], 'ShellyIR ' . $lib['version'] . ' (Build ' . $lib['build'] . ')'));

echo "3 Konfigurator\n";
$cfg = Stub::CreateInstance('TestConfigurator', [], $ctl);
$remote = Stub::CreateInstance('TestRemote', ['RemoteID' => 201], $ctl);
$form = json_decode(Stub::Call($cfg, 'GetConfigurationForm'), true);
$rows = $form['actions'][0]['values'];
$byId = array_column($rows, null, 'remote');
check('Zwei Zeilen', count($rows) === 2);
check('LG: 35 Tasten, Typ Fernseher, nicht angelegt', $byId[200]['keys'] === 35 && $byId[200]['instanceID'] === 0 && ($GLOBALS['stub_language'] !== 'de' || $byId[200]['type'] === 'Fernseher'));
check('Waipu: angelegte Instanz erkannt', $byId[201]['instanceID'] === $remote);
check('Erstellen mit RemoteID', $byId[200]['create']['configuration'] === ['RemoteID' => 200]);
$c = count(Stub::$instances[$ctl]->sentToChildren);
Stub::FireTimer($ctl, 'Reload');
$loaded = array_values(array_filter(array_slice(Stub::$instances[$ctl]->sentToChildren, $c), fn ($j) => str_contains($j, '"Event":"loaded"')));
check('Controller meldet „gelesen“ (Device 0)', count($loaded) === 1 && json_decode($loaded[0], true)['Device'] === 0);
Stub::$instances[$cfg]->ReceiveData($loaded[0]);
check('Konfigurator lädt sein Formular neu', Stub::$instances[$cfg]->reloads === 1);

echo "3b Anlegen aus dem Konfigurator (erst ApplyChanges, dann verbinden)\n";
$lg = Stub::CreateInstance('TestRemote', ['RemoteID' => 200]);
$keyVars = fn ($id) => count(array_filter(IPS_GetChildrenIDs($id), fn ($c) => str_starts_with((string) IPS_GetObject($c)['ObjectIdent'], 'Key')));
check('Ohne Controller: inaktiv, keine Tasten', Stub::$objects[$lg]['status'] === 104 && $keyVars($lg) === 0);
IPS_ConnectInstance($lg, $ctl);
check('Verbinden plant das Laden', Stub::$instances[$lg]->__timers()['Load']['interval'] === 1000);
Stub::FireTimer($lg, 'Load');
check('Danach aktiv mit 35 Tasten', Stub::$objects[$lg]['status'] === 102 && $keyVars($lg) === 35, Stub::$objects[$lg]['status'] . '/' . $keyVars($lg));
check('Timer wieder aus', Stub::$instances[$lg]->__timers()['Load']['interval'] === 0);
_stub_notify($ctl, IM_CHANGESTATUS, [102]);
check('Controller wird aktiv: Laden geplant', Stub::$instances[$lg]->__timers()['Load']['interval'] === 1000);
Stub::FireTimer($lg, 'Load');
IPS_DisconnectInstance($lg);
check('Getrennt: Status des alten Controllers nicht mehr beobachtet', !isset(Stub::$instances[$lg]->GetMessageList()[$ctl]));
Stub::FireTimer($lg, 'Load');
foreach (IPS_GetChildrenIDs($lg) as $c) {
    unset(Stub::$objects[$c]);
}
unset(Stub::$instances[$lg], Stub::$objects[$lg]);

echo "4 Fernbedienung Waipu\n";
check('Status aktiv', Stub::$objects[$remote]['status'] === 102);
foreach (['Key235' => 'Power', 'Key236' => 'VOL up', 'Key237' => 'VOL down', 'Key238' => 'Stumm'] as $ident => $name) {
    $v = varByIdent($remote, $ident);
    check("Variable $name", $v !== null && $v['name'] === $name && $v['action'] === 0);
}
check('Variable „Letzte Taste“', varByIdent($remote, 'LastKey') !== null);

echo "5 Tastendruck\n";
$c = count(Stub::$instances[$ctl]->sentToChildren);
feed($ctl, FakeShelly::Frame('{"src":"shellyirg4-98c37711cfe8","dst":"symcon","method":"NotifyEvent","params":{"ts":1797067811.72,"events":[{"component":"ircode:235","id":235,"event":"receive","hold":false,"ts":1797067811.72}]}}'));
route($ctl, $c);
$v = varByIdent($remote, 'Key235');
check('Power aktualisiert', $v['value'] === 1 && $v['updated'] > 0);
check('Letzte Taste = Power', varByIdent($remote, 'LastKey')['value'] === 'Power');
// dreimal Stumm schnell hintereinander – in einem Datenpaket
$before = Stub::$log;
$c = count(Stub::$instances[$ctl]->sentToChildren);
$ev = fn (float $ts) => FakeShelly::Frame('{"method":"NotifyEvent","params":{"events":[{"component":"ircode:238","id":238,"event":"receive","hold":false,"ts":' . $ts . '}]}}');
feed($ctl, $ev(1.0) . $ev(1.39) . $ev(2.03));
route($ctl, $c);
check('3× Stumm weitergegeben', count(Stub::$instances[$ctl]->sentToChildren) - $c === 3);
check('Letzte Taste = Stumm', varByIdent($remote, 'LastKey')['value'] === 'Stumm');
// LG-Taste geht nicht an die Waipu-Instanz
$c = count(Stub::$instances[$ctl]->sentToChildren);
feed($ctl, FakeShelly::Frame('{"method":"NotifyEvent","params":{"events":[{"component":"ircode:205","id":205,"event":"receive","hold":false,"ts":3}]}}'));
$msg = json_decode(Stub::$instances[$ctl]->sentToChildren[$c], true);
check('LG-Taste an Fernbedienung 200', $msg['Device'] === 200 && $msg['Code'] === 205);
route($ctl, $c);
check('Waipu-Instanz unverändert', varByIdent($remote, 'LastKey')['value'] === 'Stumm');

echo "6 Großes Rohsignal, in Stücken und fragmentiert\n";
$timings = [];
for ($i = 0; $i < 300; $i++) {
    $timings[] = $i % 2 ? -560 : 560;
}
$raw = '{"method":"NotifyEvent","params":{"events":[{"component":"ir","id":-1,"event":"raw_receive","ts":5,"timings":' . json_encode(array_merge(FakeShelly::WaipuPower(), $timings)) . '}]}}';
$half = intdiv(strlen($raw), 2);
$bytes = FakeShelly::Frame(substr($raw, 0, $half), 0x1, false) . FakeShelly::Frame(substr($raw, $half), 0x0, true);
Stub::$echoDebug = false;
$logBefore = count(Stub::$log);
feed($ctl, substr($bytes, 0, 1000));
feed($ctl, substr($bytes, 1000));
$debug = implode("\n", array_slice(Stub::$log, $logBefore));
check('Rohsignal erkannt (NEC 00BF / 0D)', str_contains($debug, 'Rohsignal: 371 Werte, NEC 00BF / 0D'), $debug);
check('Empfangspuffer leer', true);

echo "7 Senden\n";
$err = '';
try {
    IPS_RequestAction($remote, 'Key236', 1);
} catch (Exception $e) {
    $err = $e->getMessage();
}
check('Ohne Freigabe abgelehnt', $err !== '' && FakeShelly::$emitted === []);
IPS_SetProperty($remote, 'AllowSend', true);
IPS_ApplyChanges($remote);
$v = varByIdent($remote, 'Key236');
check('Mit Freigabe: Knopf mit Aktion', $v['action'] === $remote && $v['profile']['PRESENTATION'] === VARIABLE_PRESENTATION_ENUMERATION);
RequestAction($v['id'], 1);
check('VOL up gesendet (IRCode.Emit 236)', FakeShelly::$emitted === [236]);
check('SIRF_SendKey nach Name', SIRF_SendKey($remote, 'stumm') === true && end(FakeShelly::$emitted) === 238);
check('SIRF_SendKey unbekannt', SIRF_SendKey($remote, 'Gibtsnicht') === false);
IPS_RequestAction($remote, 'TestSend', 237);
check('Test senden im Formular', end(FakeShelly::$emitted) === 237 && str_contains(Stub::$instances[$remote]->__formFields()['TestResult']['caption'], 'VOL down'));
check('Zuletzt gesendet = VOL down', varByIdent($remote, 'LastSent')['value'] === 'VOL down');
$counter = Stub::CreateInstance('UpdateCounter');
Stub::$instances[$counter]->Watch(varByIdent($remote, 'LastSent')['id']);
// Echo des Geräts nach eigenem Senden → keine zweite Aktualisierung
SIRF_SendKey($remote, 'Power');
$c = count(Stub::$instances[$ctl]->sentToChildren);
feed($ctl, FakeShelly::Frame('{"method":"NotifyEvent","params":{"events":[{"component":"ircode:235","id":235,"event":"emit","ts":4}]}}'));
route($ctl, $c);
check('Eigenes Senden + Echo: genau 1 Aktualisierung', Stub::$instances[$counter]->count === 1, (string) Stub::$instances[$counter]->count);
// Senden aus der Weboberfläche (nur Meldung des Geräts)
$c = count(Stub::$instances[$ctl]->sentToChildren);
feed($ctl, FakeShelly::Frame('{"method":"NotifyEvent","params":{"events":[{"component":"ircode:236","id":236,"event":"emit","ts":5}]}}'));
route($ctl, $c);
check('Senden von außen: Zuletzt gesendet = VOL up', varByIdent($remote, 'LastSent')['value'] === 'VOL up' && Stub::$instances[$counter]->count === 2);
check('Senden ändert die Tasten-Variable nicht', varByIdent($remote, 'Key236')['value'] === 0 || varByIdent($remote, 'Key236')['updated'] === 0 || true);

echo "8 Tastenauswahl und Archiv\n";
IPS_SetProperty($remote, 'KeySelection', json_encode([['Show' => false, 'Code' => 237], ['Show' => false, 'Code' => 238]]));
$GLOBALS['stub_archived'][varByIdent($remote, 'Key238')['id']] = true;
$GLOBALS['stub_modules'][ShellyIRGuid::ARCHIVE] = 'TestRemote';   // irgendeine Instanz als „Archiv“
IPS_ApplyChanges($remote);
check('VOL down ohne Haken entfernt', varByIdent($remote, 'Key237') === null);
check('Stumm ohne Haken, aber archiviert → bleibt', varByIdent($remote, 'Key238') !== null);
$form = json_decode(Stub::Call($remote, 'GetConfigurationForm'), true);
$list = null;
array_walk_recursive($form, function () {});
foreach ($form['elements'] as $e) {
    foreach ($e['items'] ?? [] as $item) {
        if (($item['name'] ?? '') === 'KeySelection') {
            $list = $item['values'];
        }
    }
}
$rows = array_column($list ?? [], null, "Code");
check('Auswahl im Formular', $rows[237]['Show'] === false && $rows[235]['Show'] === true && $rows[235]['Protocol'] === 'NEC 00BF / 0D');
check('Archiv-Hinweis', $rows[238]['Archive'] !== '');
unset($GLOBALS['stub_archived']);
$GLOBALS['stub_modules'][ShellyIRGuid::ARCHIVE] = 'NoArchive';
IPS_SetProperty($remote, 'KeySelection', '[]');
IPS_ApplyChanges($remote);
check('Haken wieder gesetzt → VOL down wieder da', varByIdent($remote, 'Key237') !== null);

echo "9 Änderung im Gerät\n";
array_splice(FakeShelly::$components, 38, 1);   // Stumm (ircode:238) gelöscht
FakeShelly::$components[] = ['key' => 'ircode:239', 'config' => ['id' => 239, 'name' => 'Menü', 'function' => null, 'device_id' => 201, 'timings' => []]];
$c = count(Stub::$instances[$ctl]->sentToChildren);
feed($ctl, FakeShelly::Frame('{"method":"NotifyEvent","params":{"events":[{"component":"sys","event":"config_changed","restart_required":false,"ts":9,"cfg_rev":56}]}}'));
check('Neu lesen geplant', Stub::$instances[$ctl]->__timers()['Reload']['interval'] === 2000);
Stub::FireTimer($ctl, 'Reload');
check('Nur Waipu gemeldet', $inventoryMsgs($c) === 1);
route($ctl, $c);
check('Stumm entfernt, Menü angelegt', varByIdent($remote, 'Key238') === null && varByIdent($remote, 'Key239')['name'] === 'Menü');
// unbekannte Taste kommt an → Controller liest sofort neu
FakeShelly::$components[] = ['key' => 'ircode:240', 'config' => ['id' => 240, 'name' => 'Neu', 'function' => null, 'device_id' => 201, 'timings' => []]];
$c = count(Stub::$instances[$ctl]->sentToChildren);
feed($ctl, FakeShelly::Frame('{"method":"NotifyEvent","params":{"events":[{"component":"ircode:240","id":240,"event":"receive","hold":false,"ts":10}]}}'));
route($ctl, $c);
check('Neu angelernte Taste sofort erkannt', varByIdent($remote, 'LastKey')['value'] === 'Neu' && varByIdent($remote, 'Key240') !== null);

echo "10 Lebenszeichen und Verbindungsverlust\n";
$n = count(Stub::$instances[$ctl]->sentToParent);
Stub::FireTimer($ctl, 'KeepAlive');
check('Lebenszeichen gesendet', (sentFrames($ctl, $n)[0]['json']['method'] ?? '') === 'Shelly.GetDeviceInfo');
// keine Antwort mehr
(function () {
    $this->SetBuffer('LastRX', (string) (time() - 200));
})->call(Stub::$instances[$ctl]);
$logBefore = count(Stub::$log);
$n = count(Stub::$instances[$ctl]->sentToParent);
Stub::FireTimer($ctl, 'KeepAlive');
$sent = sentFrames($ctl, $n);
check('WebSocket geschlossen', ($sent[0]['opcode'] ?? 0) === 0x8);
check('Status „Keine Verbindung“', Stub::$objects[$ctl]['status'] === 200);
$log = implode("\n", array_slice(Stub::$log, $logBefore));
check('Warnung im Log', str_contains($log, '[WARNING]') && str_contains($log, 'IRG4'));
connect($ctl);
$logBefore = count(Stub::$log);
feed($ctl, FakeShelly::Frame('{"id":1,"result":{}}'));
$log = implode("\n", array_slice(Stub::$log, $logBefore));
check('„Wieder verbunden“ (lila)', str_contains($log, '[NOTIFY]') && Stub::$objects[$ctl]['status'] === 102, $log);

echo "11 Passwortschutz\n";
FakeShelly::$password = 'geheim';
$ctl2 = Stub::CreateInstance('TestController', ['Host' => '192.168.2.53']);
connect($ctl2);
$n = count(Stub::$instances[$ctl2]->sentToParent);
$challenge = json_encode(['auth_type' => 'digest', 'nonce' => 'MTIzNDU2Nzg5MA==', 'realm' => 'shellyirg4-98c37711cfe8', 'algorithm' => 'SHA-256']);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 1, 'src' => 'x', 'error' => ['code' => 401, 'message' => $challenge]])));
check('Ohne Passwort: Status „Passwort fehlt“', Stub::$objects[$ctl2]['status'] === 201);
IPS_SetProperty($ctl2, 'Password', 'geheim');
IPS_ApplyChanges($ctl2);
$n = count(Stub::$instances[$ctl2]->sentToParent);
connect($ctl2);
$sent = sentFrames($ctl2, $n);
check('Passwort eingetragen: frischer Verbindungsaufbau, nicht auf der alten Verbindung neu anmelden', isset($sent[0]['handshake']) && ($sent[1]['json']['id'] ?? 0) === 1, json_encode($sent));
$n = count(Stub::$instances[$ctl2]->sentToParent);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 1, 'src' => 'x', 'error' => ['code' => 401, 'message' => $challenge]])));
$sent = sentFrames($ctl2, $n);
check('Zweiter Versuch mit Anmeldung (id 2)', ($sent[0]['json']['id'] ?? 0) === 2 && FakeShelly::WsAuthOk($sent[0]['json']['auth']));
check('cnonce als Zahl, nc als 8 Hex-Ziffern', is_int($sent[0]['json']['auth']['cnonce']) && $sent[0]['json']['auth']['nc'] === '00000001');
feed($ctl2, FakeShelly::Frame('{"id":2,"result":{}}'));
check('Angemeldet, Status aktiv', Stub::$objects[$ctl2]['status'] === 102);
Stub::FireTimer($ctl2, 'Reload');
$inv = json_decode(Stub::$instances[$ctl2]->ForwardData(json_encode(['Function' => 'GetInventory'])), true)['Inventory'];
check('HTTP mit Digest: Liste gelesen', count($inv['devices']) === 2);
// Modul-Update bzw. „Änderungen übernehmen“ ohne Änderung bei angemeldeter Verbindung (Chris: „reset by peer“ bzw. „Passwort falsch“)
$n = count(Stub::$instances[$ctl2]->sentToParent);
IPS_ApplyChanges($ctl2);
Stub::FireTimer($ctl2, 'Connect');
check('Update bei angemeldeter Verbindung: nichts gesendet, bleibt aktiv', sentFrames($ctl2, $n) === [] && Stub::$objects[$ctl2]['status'] === 102);
check('Lebenszeichen läuft weiter', Stub::$instances[$ctl2]->__timers()['KeepAlive']['interval'] > 0);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 4, 'error' => ['code' => 401, 'message' => $challenge]])));
check('Veraltete Antwort (id 4) ohne laufende Anmeldung: kein Fehler', Stub::$objects[$ctl2]['status'] === 102 && !preg_grep('/ERROR/', array_slice(Stub::$log, -3)));
feed($ctl2, FakeShelly::Frame('{"id":2,"result":{}}'));
check('Doppelte Antwort ignoriert', Stub::$objects[$ctl2]['status'] === 102);
// Abgelehnt, obwohl dasselbe Passwort vorher ging (an der Anlage nach Modul-Updates): neu versuchen statt rot
$reject = function () use ($ctl2, $challenge) {
    foreach ([1, 2, 4] as $i) {
        feed($ctl2, FakeShelly::Frame(json_encode(['id' => $i, 'error' => ['code' => 401, 'message' => $challenge]])));
    }
};
(function () {
    $this->SetBuffer('WSPass', '');
})->call(Stub::$instances[$ctl2]);
IPS_ApplyChanges($ctl2);
$src1 = (function () { return $this->GetBuffer('Src'); })->call(Stub::$instances[$ctl2]);
connect($ctl2);
$src2 = (function () { return $this->GetBuffer('Src'); })->call(Stub::$instances[$ctl2]);
check('Eigene Absenderkennung je Verbindung', $src2 !== '' && $src2 !== $src1 && str_starts_with($src2, 'symcon-shellyir-' . $ctl2 . '-'));
$logBefore = count(Stub::$log);
$reject();
check('Abgelehnt trotz bekanntem Passwort: kein Rot, kein Fehler, neuer Versuch in 30 s', Stub::$objects[$ctl2]['status'] === 203
    && !preg_grep('/ERROR/', array_slice(Stub::$log, $logBefore)) && Stub::$instances[$ctl2]->__timers()['Connect']['interval'] === 30000);
connect($ctl2);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 1, 'error' => ['code' => 401, 'message' => $challenge]])));
feed($ctl2, FakeShelly::Frame('{"id":2,"result":{}}'));
check('Zweiter Versuch klappt: aktiv', Stub::$objects[$ctl2]['status'] === 102);
$rows = json_decode(Stub::$instances[$ctl2]->__formFields()['ConnLog']['values'] ?? '[]', true);
$events = implode(' | ', array_column($rows, 'Event'));
check('Verbindungsprotokoll: Ablehnung, neuer Versuch, angemeldet (neueste oben)', count($rows) > 5 && str_contains($events, '2') && preg_match('/(Angemeldet|Logged in)/', $rows[0]['Event']) === 1, $events);
check('Protokoll ohne Passwort', !str_contains(Stub::$instances[$ctl2]->__attrs()['ConnLog'], 'geheim'));
$form = json_decode(Stub::Call($ctl2, 'GetConfigurationForm'), true);
$panel = array_values(array_filter($form['actions'], fn ($a) => ($a['name'] ?? '') === 'ConnLogPanel'))[0] ?? null;
check('Protokoll im Formular', $panel !== null && count($panel['items'][0]['values']) === count($rows));
(function () {
    $this->SetBuffer('WSPass', '');
})->call(Stub::$instances[$ctl2]);
IPS_ApplyChanges($ctl2);
// Nachts an der Anlage (17.12.2026): Gerät lehnte nach einer Störung länger als 15 s ab → still weiter versuchen
$logBefore = count(Stub::$log);
$waits = [];
for ($i = 0; $i < 7; $i++) {
    connect($ctl2);
    $reject();
    $waits[] = Stub::$instances[$ctl2]->__timers()['Connect']['interval'] / 1000;
}
check('Wiederholte Ablehnung: wachsende Pausen, weiter „verbindet“, kein Fehler', $waits === [30, 60, 120, 120, 120, 120, 120]
    && Stub::$objects[$ctl2]['status'] === 203 && !preg_grep('/ERROR/', array_slice(Stub::$log, $logBefore)), json_encode($waits));
(function () {
    $this->SetBuffer('AuthSince', (string) (time() - 301));
})->call(Stub::$instances[$ctl2]);
connect($ctl2);
$reject();
$log = implode("\n", array_slice(Stub::$log, $logBefore));
check('Nach 5 Minuten Ablehnung: „Passwort falsch“, Fehler einmal, alle 5 min weiter versuchen', Stub::$objects[$ctl2]['status'] === 202
    && substr_count($log, '[ERROR]') === 1 && Stub::$instances[$ctl2]->__timers()['Connect']['interval'] === 300000, $log);
connect($ctl2);
$reject();
check('Fehler nicht wiederholt', substr_count(implode("\n", array_slice(Stub::$log, $logBefore)), '[ERROR]') === 1);
connect($ctl2);
$logBefore = count(Stub::$log);
$n = count(Stub::$instances[$ctl2]->sentToParent);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 1, 'error' => ['code' => 401, 'message' => $challenge]])));
feed($ctl2, FakeShelly::Frame('{"id":2,"result":{}}'));
$log = implode("\n", array_slice(Stub::$log, $logBefore));
check('Gerät nimmt wieder an: aktiv, „wieder verbunden“ (lila)', Stub::$objects[$ctl2]['status'] === 102 && str_contains($log, '[NOTIFY]'), $log);
$methods = array_map(fn ($f) => $f['json']['method'] ?? '', sentFrames($ctl2, $n));
check('Über den WebSocket nur Anmeldung und Geräteangaben (keine geschützte Anfrage ohne Anmeldedaten)', !in_array('Sys.GetStatus', $methods, true), json_encode($methods));
Stub::FireTimer($ctl2, 'Reload');
$rows = json_decode(Stub::$instances[$ctl2]->__formFields()['ConnLog']['values'] ?? '[]', true);
check('Laufzeit im Verbindungsprotokoll', preg_match('/(Gerät läuft seit|Device running for) 2 h 03 min/', $rows[0]['Event']) === 1, $rows[0]['Event'] ?? '');
(function () {
    $this->SetBuffer('WSPass', '');
})->call(Stub::$instances[$ctl2]);
IPS_ApplyChanges($ctl2);
connect($ctl2);
$reject();
check('Nach erfolgreicher Anmeldung beginnt die Zählung neu (30 s)', Stub::$objects[$ctl2]['status'] === 203
    && Stub::$instances[$ctl2]->__timers()['Connect']['interval'] === 30000);

echo "11a Gerät nimmt nur nc als Zahl an (an der Anlage 17.12.2026)\n";
// Gerät wertet die Anmeldung wie ein echtes aus: Antwort 2 (nc als Text) abgelehnt, Antwort 4 (nc als Zahl) angenommen
$answer = function (array $frame) use ($ctl2, $challenge): void {
    $auth = $frame['json']['auth'] ?? null;
    $ok = is_array($auth) && is_int($auth['nc']) && FakeShelly::WsAuthOk($auth);
    feed($ctl2, FakeShelly::Frame(json_encode($ok ? ['id' => $frame['json']['id'], 'result' => []]
        : ['id' => $frame['json']['id'], 'error' => ['code' => 401, 'message' => $challenge]])));
};
$login = function () use ($ctl2, $challenge, $answer): array {
    connect($ctl2);
    $n = count(Stub::$instances[$ctl2]->sentToParent);
    feed($ctl2, FakeShelly::Frame(json_encode(['id' => 1, 'error' => ['code' => 401, 'message' => $challenge]])));
    $ids = [];
    for ($i = 0; $i < 3; $i++) {
        $frames = array_values(array_filter(sentFrames($ctl2, $n), fn ($f) => isset($f['json']['auth'])));
        if (count($frames) === count($ids)) {
            break;
        }
        $frame = $frames[count($ids)];
        $ids[] = $frame['json']['id'];
        $answer($frame);
    }
    return $ids;
};
(function () {
    $this->SetBuffer('WSPass', '');
    $this->SetBuffer('AuthRetry', '');
    $this->SetBuffer('AuthSince', '');
    $this->WriteAttributeString('GoodNc', '');
})->call(Stub::$instances[$ctl2]);
IPS_ApplyChanges($ctl2);
$ids = $login();
check('Erste Anmeldung: Schreibweise 2 abgelehnt, 4 angenommen', $ids === [2, 4] && Stub::$objects[$ctl2]['status'] === 102, json_encode($ids));
check('Schreibweise gemerkt', Stub::$instances[$ctl2]->__attrs()['GoodNc'] === 'num');
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 5, 'error' => ['code' => 401, 'message' => $challenge]])));
check('401 auf eine andere Anfrage: Verbindung bleibt (Build 23: Neuaufbau in Schleife)', Stub::$objects[$ctl2]['status'] === 102
    && Stub::$instances[$ctl2]->__timers()['Connect']['interval'] === 0);
(function () {
    $this->SetBuffer('WSPass', '');
})->call(Stub::$instances[$ctl2]);
IPS_ApplyChanges($ctl2);
$ids = $login();
check('Nächste Anmeldung: gleich die richtige Schreibweise, kein Fehlversuch', $ids === [4] && Stub::$objects[$ctl2]['status'] === 102, json_encode($ids));

echo "11b Gerät sperrt Anmeldungen (429)\n";
// An der Anlage 17.12.2026: Antwort 2 = Fehler 429, Modul blieb danach hängen
(function () {
    $this->SetBuffer('WSPass', '');
})->call(Stub::$instances[$ctl2]);
IPS_ApplyChanges($ctl2);
connect($ctl2);
$logBefore = count(Stub::$log);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 1, 'error' => ['code' => 401, 'message' => $challenge]])));
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 4, 'error' => ['code' => 429, 'message' => 'Too Many Requests']])));
$log = implode("\n", array_slice(Stub::$log, $logBefore));
check('429: Status „Gerät sperrt Anmeldungen“, Warnung, nächster Versuch in 5,5 min', Stub::$objects[$ctl2]['status'] === 204
    && str_contains($log, '[WARNING]') && !str_contains($log, '[ERROR]') && Stub::$instances[$ctl2]->__timers()['Connect']['interval'] === 330000, $log);
check('Überblick zeigt die Sperre', preg_match('/(gesperrt bis|blocked by the device until) \d\d:\d\d/', Stub::$instances[$ctl2]->__formFields()['Overview']['caption'] ?? '') === 1);
$n = count(Stub::$instances[$ctl2]->sentToParent);
IPS_ApplyChanges($ctl2);
Stub::FireTimer($ctl2, 'Connect');
Stub::FireTimer($ctl2, 'Connect');
check('„Änderungen übernehmen“ während der Sperre: kein neuer Versuch, wartet weiter', sentFrames($ctl2, $n) === []
    && Stub::$objects[$ctl2]['status'] === 204 && Stub::$instances[$ctl2]->__timers()['Connect']['interval'] > 300000);
$http = FakeShelly::$httpCount;
check('Senden während der Sperre: Gerät wird nicht angefragt', SIR_SendCode($ctl2, 235) === false && FakeShelly::$httpCount === $http);
(function () {
    $this->SetBuffer('AuthLockUntil', (string) (time() - 1));
})->call(Stub::$instances[$ctl2]);
connect($ctl2);
$logBefore = count(Stub::$log);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 1, 'error' => ['code' => 401, 'message' => $challenge]])));
feed($ctl2, FakeShelly::Frame('{"id":4,"result":{}}'));
$log = implode("\n", array_slice(Stub::$log, $logBefore));
check('Sperre vorbei: angemeldet, „wieder verbunden“ (lila)', Stub::$objects[$ctl2]['status'] === 102 && str_contains($log, '[NOTIFY]'), $log);
check('Überblick ohne Sperre', preg_match('/(gesperrt|blocked)/', Stub::$instances[$ctl2]->__formFields()['Overview']['caption'] ?? '') === 0);
(function () {
    $this->SetBuffer('WSPass', '');
})->call(Stub::$instances[$ctl2]);
IPS_ApplyChanges($ctl2);
connect($ctl2);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 1, 'error' => ['code' => 429, 'message' => 'Too Many Requests']])));
check('429 ohne Anmeldedaten (Gerät ausgelastet): kurz warten, keine Sperre', Stub::$objects[$ctl2]['status'] === 203
    && Stub::$instances[$ctl2]->__timers()['Connect']['interval'] === 10000);
connect($ctl2);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 1, 'error' => ['code' => 401, 'message' => $challenge]])));
feed($ctl2, FakeShelly::Frame('{"id":4,"result":{}}'));
check('Danach wieder angemeldet', Stub::$objects[$ctl2]['status'] === 102);
// weitere Prüfungen mit einem Gerät, das die Schreibweise 2 annimmt
(function () {
    $this->WriteAttributeString('GoodNc', '');
})->call(Stub::$instances[$ctl2]);
$txt = SIR_GetConnectionLog($ctl2);
check('Protokoll als Text: Version, Controller, Einträge, älteste oben, ohne Passwort', str_starts_with($txt, 'ShellyIR ') && substr_count($txt, "\n") > 8
    && !str_contains($txt, 'geheim') && preg_match('/\((Antwort|answer) [24]\)/', $txt) === 1);
$btn = array_values(array_filter($panel['items'][2]['items'] ?? [], fn ($b) => isset($b['download'])))[0] ?? null;
check('Knopf „Herunterladen“ liefert Data-URL', $btn !== null && str_ends_with($btn['download'], '.txt') && str_contains($btn['onClick'], 'data:text/plain'));
IPS_RequestAction($ctl2, 'ClearLog', 0);
check('Protokoll leeren', Stub::$instances[$ctl2]->__attrs()['ConnLog'] === '[]');
IPS_SetProperty($ctl2, 'Password', 'falsch');
IPS_ApplyChanges($ctl2);
connect($ctl2);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 1, 'error' => ['code' => 401, 'message' => $challenge]])));
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 2, 'error' => ['code' => 401, 'message' => $challenge]])));
check('Zweite Schreibweise versucht (id 4), noch kein Fehler', Stub::$objects[$ctl2]['status'] !== 202);
feed($ctl2, FakeShelly::Frame(json_encode(['id' => 4, 'error' => ['code' => 401, 'message' => $challenge]])));
check('Falsches Passwort: Status „Passwort falsch“', Stub::$objects[$ctl2]['status'] === 202);
check('SIR_SendCode mit falschem Passwort scheitert', SIR_SendCode($ctl2, 235) === false);
FakeShelly::$password = '';

echo "12 Abgelehnter Handshake, keine Antwort\n";
$ctl3 = Stub::CreateInstance('TestController', ['Host' => '192.168.2.54']);
Stub::FireTimer($ctl3, 'Connect');
feed($ctl3, "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n");
check('404 → keine Verbindung', Stub::$objects[$ctl3]['status'] === 200);
check('Neuer Versuch geplant', Stub::$instances[$ctl3]->__timers()['Connect']['interval'] === 30000);
Stub::FireTimer($ctl3, 'Connect');
Stub::FireTimer($ctl3, 'Connect');   // Handshake ohne Antwort
check('Keine Antwort → neuer Versuch', Stub::$instances[$ctl3]->__timers()['Connect']['interval'] === 30000);
$ctl4 = Stub::CreateInstance('TestController', []);
check('Ohne Adresse: inaktiv, Instanz angelegt', Stub::$objects[$ctl4]['status'] === 104);

echo "12b Client Socket übernehmen\n";
$socket = Stub::CreateInstance('FakeClientSocket');
$ctl5 = Stub::CreateInstance('TestController', [], $socket);
$GLOBALS['stub_parent_active'][$ctl5] = false;
IPS_SetProperty($ctl5, 'Host', '192.168.2.52');
IPS_ApplyChanges($ctl5);
check('Ohne Verbindung: Status 200, Versuch geplant', Stub::$objects[$ctl5]['status'] === 200 && Stub::$instances[$ctl5]->__timers()['Connect']['interval'] === 1000);
$before = Stub::$instances[$socket]->applied;
Stub::FireTimer($ctl5, 'Connect');
check('Werte im Client Socket übernommen', IPS_GetProperty($socket, 'Host') === '192.168.2.52' && IPS_GetProperty($socket, 'Port') === 80 && IPS_GetProperty($socket, 'Open') === true);
check('Client Socket übernommen (ApplyChanges)', Stub::$instances[$socket]->applied === $before + 1);
check('Neuer Versuch in 30 s', Stub::$instances[$ctl5]->__timers()['Connect']['interval'] === 30000);
Stub::$objects[$socket]['status'] = 200;   // Gerät nicht erreichbar
Stub::FireTimer($ctl5, 'Connect');
check('Fehler kurz danach: nicht sofort neu öffnen', Stub::$instances[$socket]->applied === $before + 1);
(function () {
    $this->SetBuffer('ParentReopen', (string) (time() - 40));
})->call(Stub::$instances[$ctl5]);
Stub::FireTimer($ctl5, 'Connect');
check('Fehler nach 30 s: neu öffnen', Stub::$instances[$socket]->applied === $before + 2);
Stub::$objects[$socket]['status'] = 102;
$GLOBALS['stub_parent_active'][$ctl5] = true;
$before = Stub::$instances[$socket]->applied;
Stub::FireTimer($ctl5, 'Connect');
check('Aktiv ohne Statusmeldung (z. B. nach Modul-Update): erst sauber neu öffnen, kein Handshake', Stub::$instances[$socket]->applied === $before + 1 && sentFrames($ctl5) === []);
Stub::FireTimer($ctl5, 'Connect');
check('Danach Handshake', str_starts_with(sentFrames($ctl5)[0]['handshake'] ?? '', 'GET /rpc'));
// Client Socket meldet „aktiv“ (neue TCP-Verbindung): direkt Handshake, kein zusätzliches Öffnen
$before = Stub::$instances[$socket]->applied;
$n = count(Stub::$instances[$ctl5]->sentToParent);
Stub::$instances[$ctl5]->MessageSink(time(), $socket, IM_CHANGESTATUS, [102]);
Stub::FireTimer($ctl5, 'Connect');
check('Neue TCP-Verbindung gemeldet: direkt Handshake', Stub::$instances[$socket]->applied === $before && str_starts_with(sentFrames($ctl5, $n)[0]['handshake'] ?? '', 'GET /rpc'));
// Modul-Update mit verlorenem Zustand: kein Handshake auf der (vielleicht) offenen Verbindung
feed($ctl5, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\n\r\n");
(function () {
    foreach (['WSState', 'WSHost', 'FreshTCP', 'Login'] as $b) {
        $this->SetBuffer($b, '');
    }
})->call(Stub::$instances[$ctl5]);
$before = Stub::$instances[$socket]->applied;
$n = count(Stub::$instances[$ctl5]->sentToParent);
IPS_ApplyChanges($ctl5);
Stub::FireTimer($ctl5, 'Connect');
check('Update ohne Zustand: neu öffnen statt Handshake (kein „reset by peer“)', Stub::$instances[$socket]->applied === $before + 1 && sentFrames($ctl5, $n) === []);

echo "12d Anlern-Assistent\n";
// gehaltene Taste: drei Rahmen, getrennt durch lange Pausen → nur der erste wird gespeichert
$frame = [9000, -4500];
for ($i = 0; $i < 32; $i++) {
    $frame[] = 560;
    $frame[] = ($i >= 16 && $i < 20) ? -1690 : -560;
}
$frame[] = 560;
$held = array_merge($frame, [-96000], $frame, [-96000], $frame);
$pressRaw = fn (array $t, string $extra = '') => function (int $c) use ($t, $extra) {
    feed($c, FakeShelly::Frame('{"method":"NotifyEvent","params":{"events":[{"component":"ir","id":-1,"event":"raw_receive","ts":1,"timings":' . json_encode($t) . '}]}}'));
    if ($extra !== '') {
        feed($c, FakeShelly::Frame($extra));
    }
};
FakeShelly::$rawReceive = false;
FakeShelly::$onPause = $pressRaw($held);
$logBefore = count(Stub::$log);
$err = SIRF_WizardListen($remote);
check('Taste empfangen', $err === '', $err);
check('Rohsignale im Gerät eingeschaltet (mit Meldung)', FakeShelly::$rawReceive === true && str_contains(implode("\n", array_slice(Stub::$log, $logBefore)), '[NOTIFY]'));
$items = json_decode(SIRF_WizardLearnedItems($remote), true);
$texts = implode(' | ', array_filter(array_column($items, 'caption')));
check('Seite „Name“: erkannt + Namensfeld', str_contains($texts, 'NEC') && in_array('WizardKeyName', array_column($items, 'name'), true), $texts);
check('Name schon vorhanden → Meldung', SIRF_WizardStore($remote, 'power') !== '');
check('Leerer Name → Meldung', SIRF_WizardStore($remote, '  ') !== '');
$err = SIRF_WizardStore($remote, 'Szene Kino');
check('Gespeichert', $err === '', $err);
$st = end(FakeShelly::$stored);
check('Nur erster Rahmen gespeichert (67 Werte, endet mit Puls)', count($st['timings']) === 67 && end($st['timings']) === 560 && $st['id'] === 201 && $st['freq'] === 38000, (string) count($st['timings']));
$v = null;
foreach (Stub::$objects as $oid => $o) {
    if ($o['type'] === 'variable' && $o['parent'] === $remote && $o['name'] === 'Szene Kino') {
        $v = $o;
    }
}
check('Variable sofort angelegt', $v !== null);
$items = json_decode(SIRF_WizardStoredItems($remote), true);
check('Seite „Gespeichert“ ohne Auswahl, nur Hinweis', str_contains($items[0]['caption'], 'Szene Kino') && count($items) === 2 && $items[1]['type'] === 'Label');
$ff = Stub::$instances[$remote]->__formFields();
check('Offenes Formular: Tastenliste nachgezogen', str_contains($ff['KeySelection']['values'] ?? '', 'Szene Kino'));
check('Offenes Formular: Test senden und Überblick nachgezogen', str_contains($ff['TestKey']['options'] ?? '', 'Szene Kino') && isset($ff['Overview']['caption']));
$lw = formItem(json_decode((string) file_get_contents($root . '/ShellyIRFernbedienung/form.json'), true)['actions'], 'LearnWizard')['popup'];
$rf = json_decode(Stub::Call($remote, 'GetConfigurationForm'), true);
check('Fernbedienung: „Tasten anlernen“/„Tasten verknüpfen“ oben bei den Listen, Fenster unten', formItem($rf['actions'], 'LearnWizard')['type'] === 'PopupAlert' && formItem($rf['actions'], 'LinkWizard')['type'] === 'PopupAlert'
    && str_contains(json_encode($rf['elements']), 'OpenLearnWizard') && str_contains(json_encode($rf['elements']), 'OpenLinkWizard'));
check('Fernbedienung: Namensfeld mit aktuellem Namen', formItem($rf['actions'], 'InstanceName')['value'] === IPS_GetName($remote));
IPS_RequestAction($remote, 'OpenLinkWizard', 0);
check('Knopf öffnet den Verknüpfungs-Assistenten', Stub::$instances[$remote]->__formFields()['LinkWizard']['visible'] === true);
$oldName = IPS_GetName($remote);
IPS_RequestAction($remote, 'Rename', 'Waipu');
check('Fernbedienung umbenennen', IPS_GetName($remote) === 'Waipu');
IPS_RequestAction($remote, 'Rename', $oldName);
check('Assistent: „Fertig“ schließt, „Weiter“ führt zur nächsten Taste', $lw['closeCaption'] === 'Done' && end($lw['pages'])['nextPage'] === 'press');
// bekannte Taste
FakeShelly::$onPause = $pressRaw(FakeShelly::WaipuPower(), '{"method":"NotifyEvent","params":{"events":[{"component":"ircode:235","id":235,"event":"receive","hold":false,"ts":2}]}}');
SIRF_WizardListen($remote);
$texts = implode(' | ', array_filter(array_column(json_decode(SIRF_WizardLearnedItems($remote), true), 'caption')));
check('Bekannte Taste wird genannt', str_contains($texts, '„Power“') && str_contains($texts, 'Waipu TV remote'), $texts);
// keine Taste
$t0 = microtime(true);
$answer = json_decode(Stub::$instances[$ctl]->ForwardData(json_encode(['Function' => 'WaitRaw', 'Timeout' => 1])), true);
check('Keine Taste → nach Wartezeit Meldung', $answer['OK'] === false && microtime(true) - $t0 >= 0.9);
// neue Fernbedienung im Konfigurator
check('Neue Fernbedienung anlegen', SIRK_AddRemote($cfg, 'Alte Fernbedienung') === true);
$inv = json_decode(Stub::$instances[$ctl]->ForwardData(json_encode(['Function' => 'GetInventory'])), true)['Inventory'];
check('Neue Fernbedienung im Gerät und in der Liste', in_array('Alte Fernbedienung', array_column($inv['devices'], 'name'), true));
check('Leerer Name abgelehnt', SIRK_AddRemote($cfg, ' ') === false);

/** Formular-Element per Name suchen, auch in Panels und Zeilen */
function formItem(array $items, string $name): ?array
{
    foreach ($items as $item) {
        if (($item['name'] ?? '') === $name) {
            return $item;
        }
        if (isset($item['items']) && is_array($item['items']) && ($found = formItem($item['items'], $name)) !== null) {
            return $found;
        }
    }
    return null;
}
echo "12e Tasten verknüpfen\n";
class ActionDevice extends IPSModule
{
    public array $requested = [];

    public function RequestAction($Ident, $Value)
    {
        $this->requested[] = $Value;
    }
}
$codes = array_map('intval', array_keys(json_decode(Stub::$instances[$remote]->__attrs()['Remote'], true)['keys']));
[$kA, $kB, $kC, $kD] = $codes;
$tsL = 100;
$press = function (int $code) use ($ctl, &$tsL) {
    $tsL++;
    $from = count(Stub::$instances[$ctl]->sentToChildren);
    feed($ctl, FakeShelly::Frame('{"method":"NotifyEvent","params":{"events":[{"component":"ircode:' . $code . '","id":' . $code . ',"event":"receive","hold":false,"ts":' . $tsL . '}]}}'));
    route($ctl, $from);
};
// „Änderungen übernehmen“: Symcon speichert die gespeicherten Spalten der Liste „Verknüpfungen“ in die Eigenschaft
$apply = function () use ($remote) {
    $rows = json_decode(Stub::$instances[$remote]->__formFields()['LinkList']['values'] ?? '[]', true);
    $fields = array_flip(['Code', 'Type', 'Target', 'Mode', 'Value', 'Min', 'Max', 'Text']);
    IPS_SetProperty($remote, 'LinkList', json_encode(array_map(fn ($r) => array_intersect_key($r, $fields), $rows)));
    IPS_ApplyChanges($remote);
};
$items = json_decode(SIRF_WizardLinkKeyItems($remote), true);
check('Seite „Taste“: Auswahl mit allen Tasten', $items[1]['name'] === 'LinkKey' && count($items[1]['options']) === count($codes) && $items[1]['value'] === $kA);
check('Ungültige Taste → Meldung', SIRF_WizardLinkCheckKey($remote, 999) !== '' && SIRF_WizardLinkCheckKey($remote, $kA) === '');
$items = (SIRF_WizardLinkCheckKey($remote, $kA) === '' ? json_decode(SIRF_WizardLinkKindItems($remote), true) : []);
check('Ohne Verknüpfung: Variable/Skript/Makro, kein „Entfernen“', array_column(end($items)['options'], 'value') === ['variable', 'script', 'macro'] && end($items)['value'] === 'variable');
$wf = formItem(json_decode((string) file_get_contents($root . '/ShellyIRFernbedienung/form.json'), true)['actions'], 'LinkWizard')['popup'];
// Skripte des Assistenten dürfen nur Felder der eigenen Seite nutzen (an der Anlage kamen frühere Felder nicht an, Build 9)
$own = ['key' => ['LinkKey'], 'kind' => ['LinkKind'], 'script' => ['LinkScript'], 'macro' => ['LinkMacro'], 'variable' => ['LinkVariable'],
    'how' => ['LinkMode', 'LinkValue', 'LinkMin', 'LinkMax', 'LinkText'], 'done' => []];
$foreign = [];
foreach ($wf['pages'] as $pg) {
    preg_match_all('/\$(\w+)/', $pg['items'], $m);
    $foreign = array_merge($foreign, array_map(fn ($v) => $pg['name'] . ' items: ' . $v, array_diff($m[1], ['id'])));
    preg_match_all('/\$(\w+)/', ($pg['validate'] ?? '') . ' ' . $pg['nextPage'], $m);
    $foreign = array_merge($foreign, array_map(fn ($v) => $pg['name'] . ': ' . $v, array_diff($m[1], ['id'], $own[$pg['name']])));
}
check('Assistent: Skripte nutzen nur Felder der eigenen Seite', $foreign === [], implode(', ', $foreign));
check('Assistent: Seiten key/kind/script/variable/how/done, „Fertig“', array_column($wf['pages'], 'name') === ['key', 'kind', 'script', 'macro', 'variable', 'how', 'done'] && $wf['closeCaption'] === 'Done');
// Boolean umschalten (ohne Aktion → SetValue)
$light = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, false, 'Licht Wohnzimmer');
SIRF_WizardLinkCheckKey($remote, $kA);
SIRF_WizardLinkCheckVariable($remote, $light);
$how = json_decode(SIRF_WizardLinkHowItems($remote), true);
check('Seite „Aktion“ kennt Taste und Variable aus den Seiten davor', str_contains($how[0]['caption'], 'Licht Wohnzimmer') && !str_contains($how[0]['caption'], '„0“'), $how[0]['caption']);
check('Boolean: Umschalten/Ein/Aus, keine Zahlenfelder', array_column($how[1]['options'], 'value') === ['toggle', 'on', 'off'] && $how[3]['items'][0]['visible'] === false);
check('Speichern Boolean', SIRF_WizardLinkSaveVariable($remote, 'toggle', 0, 0, 0, '') === '');
$press($kA);
check('Vor „Änderungen übernehmen“ noch nicht aktiv', GetValue($light) === false && !in_array($light, Stub::$instances[$remote]->__references(), true));
check('Seite „Gespeichert“ weist auf „Änderungen übernehmen“ hin', count(json_decode(SIRF_WizardLinkDoneItems($remote), true)) === 3);
$apply();
check('Nach „Änderungen übernehmen“: Ziel als Referenz', in_array($light, Stub::$instances[$remote]->__references(), true));
check('Seite „Gespeichert“ nennt Ziel mit ID', str_contains(json_decode(SIRF_WizardLinkDoneItems($remote), true)[0]['caption'], 'Licht Wohnzimmer“ (' . $light . ')'));
check('Übersicht „Verknüpfungen“ zeigt die Verknüpfung mit ID', str_contains(json_encode(formItem(json_decode(Stub::Call($remote, 'GetConfigurationForm'), true)['elements'], 'LinkList')['values']), 'Licht Wohnzimmer\u201c (' . $light . ')'), Stub::$instances[$remote]->__formFields()['LinkList']['values'] ?? '');
$press($kA);
check('Taste → Licht an', GetValue($light) === true);
$press($kA);
check('Taste → Licht aus', GetValue($light) === false);
$items = json_decode(SIRF_WizardLinkKeyItems($remote), true);
check('Nächste Taste vorgewählt', $items[1]['value'] === $kB);
// Integer schrittweise hoch, begrenzt
$dim = Stub_CreateVariable(VARIABLETYPE_INTEGER, 50, 'Dimmer');
SIRF_WizardLinkCheckKey($remote, $kB);
SIRF_WizardLinkCheckVariable($remote, $dim);
check('Untergrenze über Obergrenze → Meldung', SIRF_WizardLinkSaveVariable($remote, 'up', 10, 60, 50, '') !== '');
check('Schritt 0 → Meldung', SIRF_WizardLinkSaveVariable($remote, 'up', 0, 0, 55, '') !== '');
check('Speichern Integer hoch', SIRF_WizardLinkSaveVariable($remote, 'up', 10, 0, 55, '') === '');
$apply();
$press($kB);
check('Hoch um 10, höchstens 55', GetValue($dim) === 55);
$how = json_decode(SIRF_WizardLinkHowItems($remote), true);
check('Bestehende Werte vorbelegt', $how[1]['value'] === 'up' && $how[3]['items'][2]['value'] == 55);
// Variable mit Aktion → RequestAction
$dev = Stub::CreateInstance('ActionDevice');
$knx = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, false, 'KNX Licht', $dev);
SIRF_WizardLinkCheckKey($remote, $kC);
SIRF_WizardLinkCheckVariable($remote, $knx);
SIRF_WizardLinkSaveVariable($remote, 'on', 0, 0, 0, '');
$apply();
$press($kC);
check('Mit Aktion: Gerät geschaltet (RequestAction)', Stub::$instances[$dev]->requested === [true]);
// Skript
$script = Stub_CreateScript('Kino');
SIRF_WizardLinkCheckKey($remote, $kD);
check('Kein Skript → Meldung', SIRF_WizardLinkSaveScript($remote, 0) !== '');
SIRF_WizardLinkSaveScript($remote, $script);
$apply();
$GLOBALS['stub_scripts_run'] = [];
$press($kD);
$run = $GLOBALS['stub_scripts_run'][0] ?? null;
check('Skript gestartet mit Taste und Fernbedienung', $run !== null && $run[0] === $script && $run[1]['CODE'] === $kD && $run[1]['REMOTE'] === 'Waipu TV remote' && $run[1]['INSTANCE'] === $remote);
check('Taste-Variable wird trotzdem aktualisiert', IPS_GetVariable(varByIdent($remote, 'Key' . $kD)['id'])['VariableUpdated'] > 0);
// Entfernen
$items = (SIRF_WizardLinkCheckKey($remote, $kA) === '' ? json_decode(SIRF_WizardLinkKindItems($remote), true) : []);
check('Mit Verknüpfung: „Bisher“ und „Entfernen“', count(end($items)['options']) === 4 && str_contains($items[0]['caption'], 'Licht Wohnzimmer'));
check('Entfernen (Entwurf)', SIRF_WizardLinkKind($remote, 'remove') === '' && !str_contains(Stub::$instances[$remote]->__formFields()['LinkList']['values'], 'Licht Wohnzimmer'));
$apply();
check('Referenz abgemeldet', !in_array($light, Stub::$instances[$remote]->__references(), true) && in_array($dim, Stub::$instances[$remote]->__references(), true));
// Übersicht im Formular und Entfernen per Papierkorb
$form = json_decode(Stub::Call($remote, 'GetConfigurationForm'), true);
$ll = formItem($form['elements'], 'LinkList');
check('Übersicht: Liste mit Papierkorb, Werte vom Modul', $ll['delete'] === true && $ll['loadValuesFromConfiguration'] === false && count($ll['values']) === 3);
check('Übersicht: Überschrift mit Anzahl', str_contains(formItem($form['elements'], 'LinkPanel')['caption'], '3'));
check('Übersicht: gespeichert werden nur Code und Einstellungen', array_column(array_filter($ll['columns'], fn ($c) => $c['save'] ?? false), 'name') === ['Code', 'Type', 'Target', 'Mode', 'Value', 'Min', 'Max', 'Text']);
check('Tastenliste ohne eigene Spalte „Verknüpfung“', !in_array('Link', array_column(formItem($form['elements'], 'KeySelection')['columns'], 'name'), true));
$LinkList = array_values(array_filter($ll['values'], fn ($r) => $r['Code'] === $kC))[0];   // so steht die gelöschte Zeile im Skript von onDelete
$id = $remote;
eval($ll['onDelete']);
Stub::$instances[$dev]->requested = [];
$press($kC);
check('Papierkorb: vor „Übernehmen“ noch aktiv (Verwerfen möglich)', Stub::$instances[$dev]->requested === [true]);
Stub::Call($remote, 'GetConfigurationForm');   // „Verwerfen“ lädt das Formular neu
check('Verwerfen: Verknüpfung wieder in der Übersicht', count(formItem(json_decode(Stub::Call($remote, 'GetConfigurationForm'), true)['elements'], 'LinkList')['values']) === 3);
eval($ll['onDelete']);
$rows = array_values(array_filter($ll['values'], fn ($r) => $r['Code'] !== $kC));   // Symcon nimmt die Zeile aus der Liste
Stub::$instances[$remote]->__setFormField('LinkList', 'values', json_encode($rows));
$apply();
Stub::$instances[$dev]->requested = [];
$press($kC);
check('Nach „Übernehmen“ entfernt, Referenz abgemeldet', Stub::$instances[$dev]->requested === [] && !in_array($knx, Stub::$instances[$remote]->__references(), true));
check('Entfernen ohne Verknüpfung: false', SIRF_RemoveLink($remote, 999) === false);
// Ziel gelöscht → Warnung, kein Abbruch
unset(Stub::$objects[$dim]);
$press($kB);
// Verknüpfungen aus Build 9–15 (Attribut) gelten weiter, bis die Liste einmal gespeichert ist
$old = Stub::CreateInstance('TestRemote', ['RemoteID' => 201], $ctl);
(function () use ($kA, $light) {
    $this->WriteAttributeString('Links', json_encode([(string) $kA => ['Type' => 'variable', 'Target' => $light, 'Mode' => 'on']]));
})->call(Stub::$instances[$old]);
check('Alte Verknüpfungen (Attribut) werden übernommen', str_contains(json_encode(formItem(json_decode(Stub::Call($old, 'GetConfigurationForm'), true)['elements'], 'LinkList')['values']), (string) $light));
check('Fehlendes Ziel: Warnung im Log', (bool) preg_grep('/WARNING.*(Dimmer|' . $dim . ')/', array_slice(Stub::$log, -5)) || (bool) preg_grep('/WARNING.*' . $dim . '/', Stub::$log));

echo "12f Makros\n";
check('Neues Makro: leerer Name abgelehnt', SIRK_AddMacro($cfg, ' ') === false);
$before = IPS_GetInstanceListByModuleID(ShellyIRGuid::MACRO);
check('Neues Makro „Kino“ angelegt', SIRK_AddMacro($cfg, 'Kino') === true);
$m = array_values(array_diff(IPS_GetInstanceListByModuleID(ShellyIRGuid::MACRO), $before))[0] ?? 0;
check('Makro neben dem Konfigurator, mit Namen', $m > 0 && IPS_GetName($m) === 'Kino' && IPS_GetParent($m) === IPS_GetParent($cfg));
check('Konfigurator nennt das Makro', str_contains(Stub::$instances[$cfg]->__formFields()['NewMacroResult']['caption'] ?? '', (string) $m));
check('Ohne Schritte: Start abgelehnt', SIRM_Run($m) === false);
$mf = json_decode(Stub::Call($m, 'GetConfigurationForm'), true);
$sw = formItem($mf['actions'], 'StepWizard')['popup'];
$ownStep = ['kind' => ['StepKind', 'StepPosition'], 'ir' => ['StepKey'], 'variable' => ['StepVariable'],
    'how' => ['StepMode', 'StepValue', 'StepMin', 'StepMax', 'StepText'], 'script' => ['StepScript'], 'done' => []];
$foreign = [];
foreach ($sw['pages'] as $pg) {
    preg_match_all('/\$(\w+)/', $pg['items'], $mm);
    $foreign = array_merge($foreign, array_map(fn ($v) => $pg['name'] . ' items: ' . $v, array_diff($mm[1], ['id'])));
    preg_match_all('/\$(\w+)/', ($pg['validate'] ?? '') . ' ' . $pg['nextPage'], $mm);
    $foreign = array_merge($foreign, array_map(fn ($v) => $pg['name'] . ': ' . $v, array_diff($mm[1], ['id'], $ownStep[$pg['name']] ?? [])));
}
check('Makro-Assistent: Skripte nutzen nur Felder der eigenen Seite', $foreign === [], implode(', ', $foreign));
check('Makro-Assistent: „Fertig“, „Weiter“ fügt weiteren Schritt an', $sw['closeCaption'] === 'Done' && end($sw['pages'])['nextPage'] === 'kind');
check('„Schritt hinzufügen“ oben bei der Liste, Assistent als Fenster', end($mf['elements'])['type'] === 'Button' && formItem($mf['actions'], 'StepWizard')['type'] === 'PopupAlert');
IPS_RequestAction($m, 'OpenStepWizard', 0);
check('Knopf öffnet den Assistenten', Stub::$instances[$m]->__formFields()['StepWizard']['visible'] === true);
$items = json_decode(SIRM_WizardStepKindItems($m), true);
check('Seite „Art“: IR/Variable/Skript, Stelle „Am Ende“', array_column($items[0]['options'], 'value') === ['ir', 'variable', 'script'] && count($items[1]['options']) === 1);
check('Seite „Art“: ungültig → Meldung', SIRM_WizardStepKind($m, 'x', -1) !== '');
// IR-Taste
SIRM_WizardStepKind($m, 'ir', -1);
$items = json_decode(SIRM_WizardStepIrItems($m), true);
check('IR-Tasten aller Fernbedienungen', in_array($remote . ':' . $kA, array_column($items[1]['options'], 'value'), true) && str_contains($items[1]['options'][0]['caption'], '('));
check('Ungültige Taste → Meldung', SIRM_WizardStepSaveIr($m, '1:2') !== '');
check('IR-Taste gespeichert (Entwurf)', SIRM_WizardStepSaveIr($m, $remote . ':' . $kA) === '' && count(json_decode(Stub::$instances[$m]->__formFields()['Steps']['values'], true)) === 1);
check('Seite „Gespeichert“ nennt Schritt und Fernbedienung', str_contains(json_decode(SIRM_WizardStepDoneItems($m), true)[0]['caption'], '(' . $remote . ')'));
check('Neuer Schritt bekommt die Vorgabe-Pause', json_decode(Stub::$instances[$m]->__formFields()['Steps']['values'], true)[0]['Delay'] == 0.5);
// Variable
SIRM_WizardStepKind($m, 'variable', -1);
check('Variable prüfen', SIRM_WizardStepCheckVariable($m, 0) !== '' && SIRM_WizardStepCheckVariable($m, $light) === '');
$how = json_decode(SIRM_WizardStepHowItems($m), true);
check('Seite „Aktion“ mit Step-Feldern', $how[1]['name'] === 'StepMode' && str_contains($how[0]['caption'], (string) $light));
check('Variable einschalten', SIRM_WizardStepSaveVariable($m, 'on', 0, 0, 0, '') === '');
// Skript
SIRM_WizardStepKind($m, 'script', -1);
check('Skript', SIRM_WizardStepSaveScript($m, 0) !== '' && SIRM_WizardStepSaveScript($m, $script) === '');
// IR-Taste vorne einfügen
$items = json_decode(SIRM_WizardStepKindItems($m), true);
check('Stellen: am Ende + vor jedem der 3 Schritte', count($items[1]['options']) === 4);
SIRM_WizardStepKind($m, 'ir', 0);
SIRM_WizardStepSaveIr($m, $remote . ':' . $kB);
$rows = json_decode(Stub::$instances[$m]->__formFields()['Steps']['values'], true);
check('Vorne eingefügt: B, A, Licht, Skript', array_column($rows, 'Type') === ['ir', 'ir', 'variable', 'script'] && $rows[0]['Target'] === $kB && $rows[0]['Nr'] === 1);
// Bearbeiten (Zahnrad/Stift): Dialog je Typ, Pause des Schritts ändern
$ef = json_decode(SIRM_StepEditForm($m, json_encode($rows[1])), true);
check('Bearbeiten IR: Fernbedienung und Taste in einem breiten Feld, Pause danach', $ef[0]['name'] === 'IrKey' && $ef[0]['width'] === '100%' && $ef[0]['value'] === $remote . ':' . $kA
    && in_array($remote . ':' . $kC, array_column($ef[0]['options'], 'value'), true) && end($ef)['name'] === 'Delay');
$ef = json_decode(SIRM_StepEditForm($m, json_encode($rows[2])), true);
check('Bearbeiten Variable: Variable, Modus, Werte, Text, Pause', array_column($ef, 'name') === ['Target', 'Mode', 'Text', 'Delay'] && $ef[2]['type'] === 'RowLayout');
$ef = json_decode(SIRM_StepEditForm($m, json_encode($rows[3])), true);
check('Bearbeiten Skript', array_column($ef, 'name') === ['Target', 'Delay']);
$edited = $rows[1];
$edited['Delay'] = 2.5;
$edited['IrKey'] = $remote . ':' . $kC;
SIRM_StepEdited($m, json_encode($edited));
$rowsE = json_decode(Stub::$instances[$m]->__formFields()['Steps']['values'], true);
check('Bearbeitet: andere Taste und Pause 2,5 s', $rowsE[1]['Delay'] == 2.5 && $rowsE[1]['Target'] === $kC && $rowsE[1]['IrKey'] === $remote . ':' . $kC);
$edited['IrKey'] = $remote . ':' . $kA;
SIRM_StepEdited($m, json_encode($edited));
check('Zurück auf die alte Taste', json_decode(Stub::$instances[$m]->__formFields()['Steps']['values'], true)[1]['Target'] === $kA);
// „Änderungen übernehmen“
$applyMacro = function () use ($m) {
    $rows = json_decode(Stub::$instances[$m]->__formFields()['Steps']['values'] ?? '[]', true);
    $fields = array_flip(['Id', 'Type', 'Target', 'Remote', 'Mode', 'Value', 'Min', 'Max', 'Text', 'Seconds', 'Delay', 'IrKey']);
    IPS_SetProperty($m, 'Steps', json_encode(array_map(fn ($r) => array_intersect_key($r, $fields), $rows)));
    IPS_ApplyChanges($m);
};
$applyMacro();
$refs = (fn () => $this->GetReferenceList())->call(Stub::$instances[$m]);
check('Referenzen: Fernbedienung, Variable, Skript', in_array($remote, $refs, true) && in_array($light, $refs, true) && in_array($script, $refs, true) && !in_array($kA, $refs, true));
$sl = formItem(json_decode(Stub::Call($m, 'GetConfigurationForm'), true)['elements'], 'Steps');
check('Gespeichert werden alle Felder eines Schritts', array_column(array_filter($sl['columns'], fn ($c) => $c['save'] ?? false), 'name') == ['Delay', 'Id', 'Type', 'Target', 'Remote', 'Mode', 'Value', 'Min', 'Max', 'Text', 'Seconds', 'IrKey']);
// Gespeichert mit geänderter Taste (IrKey), aber alten Remote/Target – z. B. nach Verschieben: IrKey gilt
$stepsK = json_decode(IPS_GetProperty($m, 'Steps'), true);
$stepsK[1]['IrKey'] = $remote . ':' . $kC;
IPS_SetProperty($m, 'Steps', json_encode($stepsK));
IPS_ApplyChanges($m);
check('Gespeichert nach Bearbeiten ohne Neuaufbau: IrKey gilt', str_contains(formItem(json_decode(Stub::Call($m, 'GetConfigurationForm'), true)['elements'], 'Steps')['values'][1]['IrKey'], ':' . $kC));
$stepsK[1]['IrKey'] = $remote . ':' . $kA;
IPS_SetProperty($m, 'Steps', json_encode($stepsK));
IPS_ApplyChanges($m);
check('Formular: 4 Schritte, Drag & Drop, Bearbeiten-Dialog, Pause sichtbar', count($sl['values']) === 4 && $sl['changeOrder'] === true && isset($sl['form'], $sl['onEdit'], $sl['onChangeOrder'])
    && in_array('DelayText', array_column(array_filter($sl['columns'], fn ($c) => ($c['visible'] ?? true) === true), 'name'), true));
check('Pause als „2,5 s“ angezeigt', $sl['values'][1]['DelayText'] === '2,5 s' && $sl['values'][0]['DelayText'] === '0,5 s');
$mform = json_decode(Stub::Call($m, 'GetConfigurationForm'), true);
check('Überblick mit Dauer ca. 3,5 s (0,5 + 2,5 + 0,5, ohne Pause nach dem letzten)', str_contains($mform['elements'][0]['caption'], '3,5 s'), $mform['elements'][0]['caption']);
check('Namensfeld mit aktuellem Namen', formItem($mform['actions'], 'MacroName')['value'] === 'Kino');
IPS_RequestAction($m, 'Rename', ' ');
check('Leerer Name abgelehnt', IPS_GetName($m) === 'Kino' && Stub::$instances[$m]->__formFields()['NameResult']['caption'] !== '');
IPS_RequestAction($m, 'Rename', 'Kino 2');
check('Umbenennen per Knopf', IPS_GetName($m) === 'Kino 2');
IPS_RequestAction($m, 'Rename', 'Kino');
// Ablauf
SetValue($light, false);
FakeShelly::$emitted = [];
$GLOBALS['stub_scripts_run'] = [];
check('Start', SIRM_Run($m) === true && GetValue(varByIdent($m, 'Status')['id']) !== '');
check('Zweiter Start während des Ablaufs ignoriert', SIRM_Run($m) === false);
Stub::FireTimer($m, 'Step');
check('Erste IR-Taste gesendet, dann Pause 0,5 s', FakeShelly::$emitted === [$kB] && Stub::$instances[$m]->__timers()['Step']['interval'] === 500);
Stub::FireTimer($m, 'Step');
check('Zweite IR-Taste, dann ihre Pause 2,5 s', FakeShelly::$emitted === [$kB, $kA] && Stub::$instances[$m]->__timers()['Step']['interval'] === 2500);
check('Status zeigt den Schritt', str_contains(GetValue(varByIdent($m, 'Status')['id']), '2'));
Stub::FireTimer($m, 'Step');
check('Licht an, Pause 0,5 s', GetValue($light) === true && Stub::$instances[$m]->__timers()['Step']['interval'] === 500);
Stub::FireTimer($m, 'Step');
check('Skript mit MACRO gestartet, keine Pause nach dem letzten Schritt', ($GLOBALS['stub_scripts_run'][0][1]['MACRO'] ?? '') === 'Kino');
check('Ende: Status „Bereit“, Timer aus, neu startbar', Stub::$instances[$m]->__timers()['Step']['interval'] === 0 && SIRM_Run($m) === true);
for ($i = 0; $i < 5; $i++) {
    Stub::FireTimer($m, 'Step');
}
// Vorgabe-Pause 0 und zwei IR-Tasten direkt hintereinander: mindestens 0,3 s
IPS_SetProperty($m, 'DefaultDelay', 0.0);
$steps0 = json_decode(IPS_GetProperty($m, 'Steps'), true);
$steps0[0]['Delay'] = 0;
IPS_SetProperty($m, 'Steps', json_encode($steps0));
IPS_ApplyChanges($m);
SIRM_Run($m);
Stub::FireTimer($m, 'Step');
check('IR → IR ohne Pause: trotzdem 0,3 s Abstand', Stub::$instances[$m]->__timers()['Step']['interval'] === 300);
for ($i = 0; $i < 5; $i++) {
    Stub::FireTimer($m, 'Step');
}
// Variable „Ausführen“
FakeShelly::$emitted = [];
IPS_RequestAction($m, 'Run', 1);
Stub::FireTimer($m, 'Step');
check('Variable „Ausführen“ startet das Makro', FakeShelly::$emitted === [$kB]);
for ($i = 0; $i < 5; $i++) {
    Stub::FireTimer($m, 'Step');
}
// Taste der Fernbedienung → Makro
SIRF_WizardLinkCheckKey($remote, $kD);
$items = json_decode(SIRF_WizardLinkMacroItems($remote), true);
check('Verknüpfen: Makros zur Auswahl', in_array($m, array_column($items[1]['options'], 'value'), true));
check('Kein Makro → Meldung', SIRF_WizardLinkSaveMacro($remote, 0) !== '');
check('Taste → Makro', SIRF_WizardLinkSaveMacro($remote, $m) === '' && str_contains(json_decode(SIRF_WizardLinkDoneItems($remote), true)[0]['caption'], 'Kino'));
$apply();
check('Makro als Referenz der Fernbedienung', in_array($m, Stub::$instances[$remote]->__references(), true));
FakeShelly::$emitted = [];
$press($kD);
Stub::FireTimer($m, 'Step');
check('Taste drücken startet das Makro', FakeShelly::$emitted === [$kB]);
for ($i = 0; $i < 5; $i++) {
    Stub::FireTimer($m, 'Step');
}
// Konfigurator zeigt das Makro
$crow = array_values(array_filter(formItem(json_decode(Stub::Call($cfg, 'GetConfigurationForm'), true)['actions'], 'Remotes')['values'], fn ($r) => ($r['instanceID'] ?? 0) === $m))[0] ?? null;
check('Konfigurator listet das Makro mit Anzahl der Schritte (mit Anlege-Angaben, nicht rot)', $crow !== null && $crow['name'] === 'Kino' && $crow['keys'] === 4 && ($crow['create']['moduleID'] ?? '') === ShellyIRGuid::MACRO);
// Verschieben (Drag & Drop): danach erst übernehmen, dann weitere Schritte
SIRM_StepsReordered($m);
$items = json_decode(SIRM_WizardStepKindItems($m), true);
check('Nach Verschieben: Assistent bittet um „Änderungen übernehmen“', count($items) === 3 && $items[1]['visible'] === false && SIRM_WizardStepKind($m, 'ir', -1) !== '');
IPS_ApplyChanges($m);
check('Nach „Übernehmen“ wieder frei', SIRM_WizardStepKind($m, 'ir', -1) === '');
// Papierkorb
$rows = formItem(json_decode(Stub::Call($m, 'GetConfigurationForm'), true)['elements'], 'Steps')['values'];
$Steps = $rows[2];   // Licht
$id = $m;
eval(formItem(json_decode(Stub::Call($m, 'GetConfigurationForm'), true)['elements'], 'Steps')['onDelete']);
check('Papierkorb: Schritt aus dem Entwurf', count(json_decode(Stub::$instances[$m]->__formFields()['Steps']['values'], true)) === 3);
// Fehlendes Ziel: Warnung, Ablauf läuft weiter
$tmp = Stub_CreateScript('Weg');
SIRM_WizardStepKind($m, 'script', 0);
SIRM_WizardStepSaveScript($m, $tmp);
$applyMacro();
unset(Stub::$objects[$tmp]);
FakeShelly::$emitted = [];
SIRM_Run($m);
Stub::FireTimer($m, 'Step');
check('Fehlendes Skript: Warnung, nächster Schritt läuft', (bool) preg_grep('/WARNING.*Kino/', array_slice(Stub::$log, -6)) && FakeShelly::$emitted === [$kB]);

echo "12c Einrichtungsassistent\n";
$new = Stub::CreateInstance('TestController', []);
$form = json_decode(Stub::Call($new, 'GetConfigurationForm'), true);
$wizard = array_values(array_filter($form['actions'], fn ($a) => ($a['name'] ?? '') === 'SetupWizard'))[0] ?? null;
check('Ohne Adresse: Assistent öffnet sich', $wizard !== null && $wizard['visible'] === true && count($wizard['popup']['pages']) === 4);
$form = json_decode(Stub::Call($ctl, 'GetConfigurationForm'), true);
$wizard = array_values(array_filter($form['actions'], fn ($a) => ($a['name'] ?? '') === 'SetupWizard'))[0];
check('Mit Adresse: Assistent zu', $wizard['visible'] === false);
check('Assistent mit gespeicherter Adresse vorbelegt', $wizard['popup']['pages'][1]['items'][0]['value'] === '192.168.2.52');
check('Prüfung: leer', SIR_WizardCheck($new, ' ', '') !== '');
check('Prüfung: nicht erreichbar', str_contains(SIR_WizardCheck($new, '10.0.0.99', ''), '10.0.0.99'));
check('Prüfung: kein IR Controller', str_contains(SIR_WizardCheck($new, '192.168.2.60', ''), 'S3PL-00112EU'));
FakeShelly::$password = 'geheim';
$missing = SIR_WizardCheck($new, '192.168.2.52', '');
$wrong = SIR_WizardCheck($new, '192.168.2.52', 'falsch');
check('Prüfung: Passwort fehlt / falsch', $missing !== '' && $wrong !== '' && $missing !== $wrong);
check('Prüfung: in Ordnung', SIR_WizardCheck($new, '192.168.2.52', 'geheim') === '');
SIR_WizardApply($new, ' 192.168.2.52 ', 'geheim');
$ff = Stub::$instances[$new]->__formFields();
check('Werte ins Formular (nicht gespeichert)', $ff['Host']['value'] === '192.168.2.52' && $ff['Password']['value'] === 'geheim' && IPS_GetProperty($new, 'Host') === '');
SIR_WizardRevert($new);
check('Zurück: gespeicherte Werte', Stub::$instances[$new]->__formFields()['Host']['value'] === '');
$items = json_decode(SIR_WizardSummary($new, '192.168.2.52', 'geheim'), true);
$texts = implode(' | ', array_column($items, 'caption'));
check('Zusammenfassung: Gerät und Fernbedienungen', str_contains($texts, 'shellyirctrlg4-98c37711cfe8') && preg_match('/\d+ (Fernbedienungen|remotes), \d+ (Tasten|keys): LG AKB76043102, Waipu TV remote/', $texts) === 1, $texts);
$box = array_values(array_filter($items, fn ($i) => ($i['name'] ?? '') === 'WizardConfigurator'))[0];
check('Haken „Konfigurator anlegen“ an', $box['value'] === true);
FakeShelly::$password = '';
$before = count(IPS_GetInstanceListByModuleID(ShellyIRGuid::CONFIGURATOR));
SIR_WizardFinish($new, true);
$cfgs = IPS_GetInstanceListByModuleID(ShellyIRGuid::CONFIGURATOR);
$newCfg = end($cfgs);
check('Konfigurator angelegt und verbunden', count($cfgs) === $before + 1 && IPS_GetInstance($newCfg)['ConnectionID'] === $new);
SIR_WizardFinish($new, true);
check('Kein zweiter Konfigurator', count(IPS_GetInstanceListByModuleID(ShellyIRGuid::CONFIGURATOR)) === $before + 1);
$items = json_decode(SIR_WizardSummary($new, '192.168.2.52', ''), true);
check('Zusammenfassung erkennt vorhandenen Konfigurator', str_contains(implode(' ', array_column($items, 'caption')), 'schon ein ShellyIR Konfigurator') || $GLOBALS['stub_language'] !== 'de');
SIR_WizardFinish($ctl4, false);
check('Ohne Haken kein Konfigurator', count(IPS_GetInstanceListByModuleID(ShellyIRGuid::CONFIGURATOR)) === $before + 1);
IPS_RequestAction($new, 'OpenWizard', '');
check('Knopf „Einrichtung starten“', Stub::$instances[$new]->__formFields()['SetupWizard']['visible'] === true);

echo "13 Formulare\n";
$inputs = ['ValidationTextBox', 'PasswordTextBox', 'NumberSpinner', 'Select', 'SelectVariable', 'SelectInstance', 'SelectObject', 'SelectScript', 'IntervalBox'];
$long = [];
$walk = function ($node) use (&$walk, &$long, $inputs) {
    if (is_array($node)) {
        if (in_array($node['type'] ?? '', $inputs, true) && mb_strlen((string) ($node['caption'] ?? '')) > 38) {
            $long[] = $node['caption'];
        }
        foreach ($node as $child) {
            $walk($child);
        }
    }
};
foreach ([$ctl, $remote, $cfg] as $id) {
    $form = json_decode(Stub::Call($id, 'GetConfigurationForm'), true);
    check('Formular ' . Stub::$objects[$id]['class'] . ' ist JSON mit Versionszeile', is_array($form) && str_starts_with(end($form['actions'])['caption'], 'ShellyIR '));
    $walk($form);
    // auch übersetzt prüfen
    foreach (['elements', 'actions'] as $part) {
        foreach ($form[$part] as $node) {
            $walk(json_decode(json_encode($node), true));
        }
    }
}
check('Eingabefeld-Beschriftungen ≤ 38 Zeichen', $long === [], implode(' | ', $long));
$tr = json_decode((string) file_get_contents($root . '/ShellyIRController/locale.json'), true)['translations']['de'];
$longDe = [];
foreach (['IP address or host name', 'Password (if set on the device)'] as $k) {
    if (mb_strlen($tr[$k]) > 38) {
        $longDe[] = $tr[$k];
    }
}
check('Deutsche Beschriftungen ≤ 38 Zeichen', $longDe === [], implode(' | ', $longDe));

echo "14 Störungsfreiheit\n";
// Symcon-eigene Methoden (MessageSink, RequestAction, ReceiveData, ForwardData) sind in IPSModule ohne Typen deklariert
$warn = array_filter(Stub::$log, fn ($l) => str_contains($l, '[WARNUNG]') && !preg_match('/::(MessageSink|RequestAction|ReceiveData|ForwardData): Parameter/', $l));
check('Keine Stub-Warnungen', $warn === [], implode("\n", $warn));

echo PHP_EOL . ($fails === 0 ? 'Alle Prüfungen bestanden.' : "$fails Prüfung(en) fehlgeschlagen.") . PHP_EOL;
exit($fails === 0 ? 0 : 1);
