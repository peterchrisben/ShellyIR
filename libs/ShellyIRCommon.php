<?php

declare(strict_types=1);

/*
 * ShellyIR – gemeinsame Bausteine aller Module
 * Autor: Peter Chrisben · Lizenz: CC BY-NC-SA 4.0
 */

/** GUIDs der Module und des Datenflusses */
class ShellyIRGuid
{
    public const LIBRARY = '{F34633AA-00DF-4FA2-93A1-D52B08F9A609}';
    public const CONTROLLER = '{03927C20-5AE2-4E28-AE34-05AEDF3DA641}';
    public const CONFIGURATOR = '{38EEF147-24BA-4167-A36D-4FB1F7039AEE}';
    public const REMOTE = '{7722166F-53AE-404C-9BB3-9C46B37301DF}';
    public const MACRO = '{C07B4469-47C8-4D9B-93B1-8BBF1ED7B83A}';

    /** Controller → Konfigurator/Fernbedienungen */
    public const TO_DEVICE = '{91DFE388-4C9E-42E1-8FC0-B2CE233F1321}';
    /** Konfigurator/Fernbedienungen → Controller */
    public const TO_CONTROLLER = '{17ED47BE-2814-4A30-907B-E53E1FAB1C77}';

    /** Symcon Client Socket (I/O) und sein Datenfluss */
    public const CLIENT_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';
    public const IO_TX = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';

    /** Archiv-Steuerung (nur lesend: archivierte Variablen nicht löschen) */
    public const ARCHIVE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
}

/** Installierte Version für die letzte Zeile jedes Formulars, z. B. „ShellyIR 1.0 (Build 1) · 12.12.2026“. */
class ShellyIRVersion
{
    public static function Text(): string
    {
        $lib = json_decode((string) @file_get_contents(__DIR__ . '/../library.json'), true);
        if (!is_array($lib)) {
            return 'ShellyIR';
        }
        $text = sprintf('%s %s (Build %d)', $lib['name'] ?? 'ShellyIR', $lib['version'] ?? '', (int) ($lib['build'] ?? 0));
        if ((int) ($lib['date'] ?? 0) > 0) {
            $text .= ' · ' . date('d.m.Y', (int) $lib['date']);
        }
        return $text;
    }

    public static function Append(array $form): array
    {
        $form['actions'] = array_values($form['actions'] ?? []);
        $form['actions'][] = ['type' => 'Label', 'caption' => self::Text(), 'italic' => true, 'color' => 0x808080];
        return $form;
    }
}

/** WebSocket nach RFC 6455 (Client-Seite) über den Symcon Client Socket. */
class ShellyIRWebSocket
{
    public const OP_CONT = 0x0;
    public const OP_TEXT = 0x1;
    public const OP_BINARY = 0x2;
    public const OP_CLOSE = 0x8;
    public const OP_PING = 0x9;
    public const OP_PONG = 0xA;

    public static function HandshakeRequest(string $host, string $path, string $secKey): string
    {
        return 'GET ' . $path . " HTTP/1.1\r\n"
            . 'Host: ' . $host . "\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . 'Sec-WebSocket-Key: ' . $secKey . "\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";
    }

    /** Ein Frame vom Client – Client-Frames müssen maskiert sein. */
    public static function Encode(string $payload, int $opcode = self::OP_TEXT): string
    {
        $len = strlen($payload);
        $frame = chr(0x80 | $opcode);
        if ($len < 126) {
            $frame .= chr(0x80 | $len);
        } elseif ($len < 65536) {
            $frame .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $frame .= chr(0x80 | 127) . pack('J', $len);
        }
        $mask = random_bytes(4);
        $masked = $payload ^ str_repeat($mask, intdiv($len, 4) + 1);
        return $frame . $mask . substr($masked, 0, $len);
    }

    /**
     * Zerlegt so viele vollständige Frames wie möglich.
     * @return array{0: array<int,array{fin:bool,opcode:int,payload:string}>, 1: string} Frames und unvollständiger Rest
     */
    public static function Decode(string $buffer): array
    {
        $frames = [];
        $pos = 0;
        $total = strlen($buffer);
        while ($total - $pos >= 2) {
            $b0 = ord($buffer[$pos]);
            $b1 = ord($buffer[$pos + 1]);
            $masked = ($b1 & 0x80) !== 0;
            $len = $b1 & 0x7F;
            $head = 2;
            if ($len === 126) {
                if ($total - $pos < 4) {
                    break;
                }
                $len = unpack('n', substr($buffer, $pos + 2, 2))[1];
                $head = 4;
            } elseif ($len === 127) {
                if ($total - $pos < 10) {
                    break;
                }
                $len = unpack('J', substr($buffer, $pos + 2, 8))[1];
                $head = 10;
            }
            $maskKey = '';
            if ($masked) {
                if ($total - $pos < $head + 4) {
                    break;
                }
                $maskKey = substr($buffer, $pos + $head, 4);
                $head += 4;
            }
            if ($total - $pos < $head + $len) {
                break;   // Frame noch nicht vollständig
            }
            $payload = (string) substr($buffer, $pos + $head, $len);
            if ($masked) {
                $payload = substr($payload ^ str_repeat($maskKey, intdiv($len, 4) + 1), 0, $len);
            }
            $frames[] = ['fin' => ($b0 & 0x80) !== 0, 'opcode' => $b0 & 0x0F, 'payload' => $payload];
            $pos += $head + $len;
        }
        return [$frames, (string) substr($buffer, $pos)];
    }
}

/**
 * Erkennt das IR-Protokoll aus den Pulszeiten des Shelly (Mikrosekunden, positiv = Träger an, negativ = aus).
 * Bisher NEC (auch mit erweiterter Adresse) – andere Protokolle liefern einen leeren Text.
 */
class ShellyIRCodec
{
    private const NEC_LEAD_MARK = 9000;
    private const NEC_LEAD_SPACE = 4500;
    private const NEC_BIT_MARK = 560;
    private const NEC_ZERO_SPACE = 560;
    private const NEC_ONE_SPACE = 1690;

    /** Kurzbeschreibung, z. B. „NEC 04 / 08“ oder „NEC 00BF / 0D“; leer, wenn nicht erkannt. */
    public static function Describe(array $timings): string
    {
        $nec = self::DecodeNec($timings);
        if ($nec === null) {
            return '';
        }
        [$a0, $a1, $c0, $c1] = $nec;
        $address = $a1 === (~$a0 & 0xFF) ? sprintf('%02X', $a0) : sprintf('%02X%02X', $a0, $a1);
        $command = $c1 === (~$c0 & 0xFF) ? sprintf('%02X', $c0) : sprintf('%02X%02X', $c0, $c1);
        return 'NEC ' . $address . ' / ' . $command;
    }

    /** @return array{0:int,1:int,2:int,3:int}|null die vier NEC-Bytes in Senderichtung */
    public static function DecodeNec(array $timings): ?array
    {
        $t = array_values(array_map('intval', $timings));
        if (count($t) < 66
            || !self::Near($t[0], self::NEC_LEAD_MARK, 0.25)
            || !self::Near(-$t[1], self::NEC_LEAD_SPACE, 0.25)) {
            return null;
        }
        $bytes = [0, 0, 0, 0];
        for ($i = 0; $i < 32; $i++) {
            $mark = $t[2 + 2 * $i];
            $space = -$t[3 + 2 * $i];
            if (!self::Near($mark, self::NEC_BIT_MARK, 0.5)) {
                return null;
            }
            if (self::Near($space, self::NEC_ZERO_SPACE, 0.5)) {
                continue;   // Bit 0
            }
            if (!self::Near($space, self::NEC_ONE_SPACE, 0.35)) {
                return null;
            }
            $bytes[intdiv($i, 8)] |= 1 << ($i % 8);   // LSB zuerst
        }
        return $bytes;
    }

    private static function Near(int $value, int $nominal, float $tolerance): bool
    {
        return abs($value - $nominal) <= $nominal * $tolerance;
    }
}
