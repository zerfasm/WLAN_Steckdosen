<?php

declare(strict_types=1);

/*
 * Tuya-Local-Protokoll (Protokollversionen 3.1, 3.3, 3.4, 3.5) für IP-Symcon.
 * Eightree-WLAN-Steckdosen sind Tuya-Geräte ("Smart Life"/"Tuya Smart"-App).
 * Ablauf orientiert sich an der Open-Source-Bibliothek tinytuya (MIT).
 */

if (!class_exists('TuyaLocalException')) {
    class TuyaLocalException extends Exception
    {
        public const UNREACHABLE = 1;
        public const BAD_KEY = 2;
        public const PROTOCOL = 3;
    }
}

if (!class_exists('TuyaLocalDevice')) {
    class TuyaLocalDevice
    {
        // Kommandos
        public const CMD_SESS_KEY_NEG_START = 3;
        public const CMD_SESS_KEY_NEG_RESP = 4;
        public const CMD_SESS_KEY_NEG_FINISH = 5;
        public const CMD_CONTROL = 7;
        public const CMD_STATUS = 8;
        public const CMD_HEART_BEAT = 9;
        public const CMD_DP_QUERY = 10;
        public const CMD_CONTROL_NEW = 13;
        public const CMD_DP_QUERY_NEW = 16;
        public const CMD_UPDATEDPS = 18;
        public const CMD_LAN_EXT_STREAM = 64;

        private const NO_HEADER_CMDS = [10, 16, 18, 9, 3, 4, 5, 64];

        private $devId;
        private $realKey;
        private $key;
        private $host;
        private $version;
        private $timeout;
        private $socket = null;
        private $seq = 1;
        private $buffer = '';
        private $device22 = false;
        private $logger;
        private $port = 6668;
        private $keyProven = false;

        public function __construct(string $devId, string $localKey, string $host, string $version = '3.3', float $timeout = 3.0, ?callable $logger = null, int $port = 6668)
        {
            if (strlen($localKey) !== 16) {
                throw new TuyaLocalException('Der Local Key muss genau 16 Zeichen lang sein.', TuyaLocalException::BAD_KEY);
            }
            $this->devId = $devId;
            $this->realKey = $localKey;
            $this->key = $localKey;
            $this->host = $host;
            $this->version = $version;
            $this->timeout = $timeout;
            $this->logger = $logger;
            $this->port = $port;
            $this->device22 = (strlen($devId) === 22);
        }

        public function __destruct()
        {
            $this->close();
        }

        /** Liefert die aktuellen Datenpunkte (dps), z. B. ['1' => true, '19' => 123]. */
        public function getStatus(): array
        {
            $this->connect();
            try {
                [$cmd, $payload] = $this->buildStatusQuery();
                $this->send($cmd, $payload);
                $dps = $this->collectDps(true);
                if ($dps === null && !$this->device22 && $this->version !== '3.4' && $this->version !== '3.5') {
                    // Manche Geräte antworten mit "data unvalid" -> device22-Variante
                    $this->device22 = true;
                    [$cmd, $payload] = $this->buildStatusQuery();
                    $this->send($cmd, $payload);
                    $dps = $this->collectDps(true);
                }
                if ($dps === null) {
                    throw new TuyaLocalException('Keine Statusantwort vom Gerät erhalten.', TuyaLocalException::PROTOCOL);
                }
                return $dps;
            } finally {
                $this->close();
            }
        }

        /**
         * Fragt den Status ab und liefert nur true, wenn die Antwort nachweislich mit dem Local Key
         * erzeugt wurde. Unverschlüsselte Antworten (z. B. Protokoll 3.1) gelten nicht als Nachweis.
         */
        public function verifyKey(): bool
        {
            $this->keyProven = false;
            $this->getStatus();
            return $this->keyProven;
        }

        /** Setzt Datenpunkte, z. B. ['1' => true]. Gibt die vom Gerät gemeldeten dps zurück (ggf. leer). */
        public function setDps(array $dps): array
        {
            $this->connect();
            try {
                $t = time();
                if ($this->isV34plus()) {
                    $cmd = self::CMD_CONTROL_NEW;
                    $json = ['protocol' => 5, 't' => $t, 'data' => ['dps' => (object) $dps]];
                } else {
                    $cmd = self::CMD_CONTROL;
                    $json = ['devId' => $this->devId, 'uid' => $this->devId, 't' => (string) $t, 'dps' => (object) $dps];
                }
                $this->send($cmd, json_encode($json));
                $result = $this->collectDps(false);
                return $result ?? [];
            } finally {
                $this->close();
            }
        }

        // ------------------------------------------------------------------
        // Verbindung
        // ------------------------------------------------------------------

        private function connect(): void
        {
            $this->close();
            $errno = 0;
            $errstr = '';
            $sock = @stream_socket_client('tcp://' . $this->host . ':' . $this->port, $errno, $errstr, $this->timeout);
            if ($sock === false) {
                throw new TuyaLocalException(sprintf('Verbindung zu %s:%d fehlgeschlagen (%s)', $this->host, $this->port, $errstr), TuyaLocalException::UNREACHABLE);
            }
            stream_set_blocking($sock, true);
            $this->socket = $sock;
            $this->buffer = '';
            $this->seq = 1;
            $this->key = $this->realKey;
            if ($this->isV34plus()) {
                $this->negotiateSessionKey();
            }
        }

        private function close(): void
        {
            if (is_resource($this->socket)) {
                @fclose($this->socket);
            }
            $this->socket = null;
        }

        private function isV34plus(): bool
        {
            return $this->version === '3.4' || $this->version === '3.5';
        }

        private function negotiateSessionKey(): void
        {
            $localNonce = random_bytes(16);
            $this->send(self::CMD_SESS_KEY_NEG_START, $localNonce);
            $frame = $this->readFrame($this->timeout);
            if ($frame === null) {
                throw new TuyaLocalException('Keine Antwort beim Schlüsselaustausch (falsche Protokollversion?).', TuyaLocalException::PROTOCOL);
            }
            if ($frame['cmd'] !== self::CMD_SESS_KEY_NEG_RESP) {
                throw new TuyaLocalException('Unerwartete Antwort beim Schlüsselaustausch.', TuyaLocalException::PROTOCOL);
            }
            $payload = $frame['payload'];
            if ($this->version === '3.4') {
                $payload = self::ecbDecrypt($payload, $this->realKey);
                if ($payload === null) {
                    throw new TuyaLocalException('Schlüsselaustausch nicht entschlüsselbar - Local Key falsch?', TuyaLocalException::BAD_KEY);
                }
            }
            if (strlen($payload) < 48) {
                throw new TuyaLocalException('Schlüsselaustausch: Antwort zu kurz - Local Key falsch?', TuyaLocalException::BAD_KEY);
            }
            $remoteNonce = substr($payload, 0, 16);
            $check = hash_hmac('sha256', $localNonce, $this->realKey, true);
            if (!hash_equals($check, substr($payload, 16, 32))) {
                throw new TuyaLocalException('Schlüsselaustausch: HMAC ungültig - Local Key falsch.', TuyaLocalException::BAD_KEY);
            }
            $this->send(self::CMD_SESS_KEY_NEG_FINISH, hash_hmac('sha256', $remoteNonce, $this->realKey, true));

            $xor = $localNonce ^ $remoteNonce;
            if ($this->version === '3.4') {
                $session = openssl_encrypt($xor, 'aes-128-ecb', $this->realKey, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
            } else {
                $tag = '';
                $session = openssl_encrypt($xor, 'aes-128-gcm', $this->realKey, OPENSSL_RAW_DATA, substr($localNonce, 0, 12), $tag, '', 16);
            }
            if ($session === false || strlen($session) !== 16) {
                throw new TuyaLocalException('Sitzungsschlüssel konnte nicht berechnet werden.', TuyaLocalException::PROTOCOL);
            }
            $this->key = $session;
            $this->keyProven = true; // HMAC der Gegenstelle wurde oben geprüft
        }

        // ------------------------------------------------------------------
        // Senden
        // ------------------------------------------------------------------

        private function buildStatusQuery(): array
        {
            if ($this->isV34plus()) {
                return [self::CMD_DP_QUERY_NEW, '{}'];
            }
            $t = (string) time();
            if ($this->device22) {
                return [self::CMD_CONTROL_NEW, json_encode(['devId' => $this->devId, 'uid' => $this->devId, 't' => $t, 'dps' => (object) ['1' => null]])];
            }
            return [self::CMD_DP_QUERY, json_encode(['gwId' => $this->devId, 'devId' => $this->devId, 'uid' => $this->devId, 't' => $t])];
        }

        private function send(int $cmd, string $payload): void
        {
            $this->log('Senden', sprintf('cmd=%d payload=%s', $cmd, self::printable($payload)));
            $frame = $this->encode($cmd, $payload);
            $written = @fwrite($this->socket, $frame);
            if ($written !== strlen($frame)) {
                throw new TuyaLocalException('Senden an das Gerät fehlgeschlagen.', TuyaLocalException::UNREACHABLE);
            }
        }

        private function encode(int $cmd, string $payload): string
        {
            $header = $this->version . str_repeat("\0", 12);
            $noHeader = in_array($cmd, self::NO_HEADER_CMDS, true);
            if ($this->version === '3.5') {
                if (!$noHeader) {
                    $payload = $header . $payload;
                }
                return self::pack6699($this->seq++, $cmd, $payload, $this->key);
            }
            if ($this->version === '3.4') {
                if (!$noHeader) {
                    $payload = $header . $payload;
                }
                $payload = openssl_encrypt($payload, 'aes-128-ecb', $this->key, OPENSSL_RAW_DATA);
                return self::pack55AA($this->seq++, $cmd, $payload, $this->key);
            }
            if ($this->version === '3.1') {
                if ($cmd === self::CMD_CONTROL) {
                    $enc = base64_encode(openssl_encrypt($payload, 'aes-128-ecb', $this->key, OPENSSL_RAW_DATA));
                    $md5 = md5('data=' . $enc . '||lpv=3.1||' . $this->key);
                    $payload = '3.1' . substr($md5, 8, 16) . $enc;
                }
                return self::pack55AA($this->seq++, $cmd, $payload, null);
            }
            // 3.2 / 3.3
            $payload = openssl_encrypt($payload, 'aes-128-ecb', $this->key, OPENSSL_RAW_DATA);
            if (!$noHeader) {
                $payload = $header . $payload;
            }
            return self::pack55AA($this->seq++, $cmd, $payload, null);
        }

        // ------------------------------------------------------------------
        // Empfangen
        // ------------------------------------------------------------------

        /** Liest Frames, bis dps gefunden wurden oder die Zeit abläuft. */
        private function collectDps(bool $waitForDps): ?array
        {
            $deadline = microtime(true) + $this->timeout;
            $dps = null;
            $gotAck = false;
            while (($remaining = $deadline - microtime(true)) > 0) {
                $frame = $this->readFrame($remaining);
                if ($frame === null) {
                    break;
                }
                $json = $this->decodePayload($frame['payload']);
                if ($json === 'DATA_UNVALID') {
                    return null;
                }
                if (is_array($json)) {
                    $found = $json['dps'] ?? ($json['data']['dps'] ?? null);
                    if (is_array($found)) {
                        $dps = array_replace($dps ?? [], $found);
                        if ($waitForDps || $gotAck) {
                            break;
                        }
                        // Nach Schaltbefehl kurz auf weitere Statusmeldungen warten
                        $deadline = min($deadline, microtime(true) + 0.3);
                    }
                }
                if (!$waitForDps && ($frame['cmd'] === self::CMD_CONTROL || $frame['cmd'] === self::CMD_CONTROL_NEW)) {
                    $gotAck = true;
                    if ($dps !== null) {
                        break;
                    }
                    $deadline = min($deadline, microtime(true) + 1.0);
                }
            }
            if (!$waitForDps && !$gotAck && $dps === null) {
                throw new TuyaLocalException('Gerät hat den Schaltbefehl nicht bestätigt.', TuyaLocalException::PROTOCOL);
            }
            return $dps;
        }

        private function readFrame(float $timeout): ?array
        {
            $deadline = microtime(true) + $timeout;
            while (true) {
                $frame = self::parseFrameFor($this->buffer, $this->key, $this->version);
                if ($frame !== null) {
                    $this->log('Empfangen', sprintf('cmd=%d retcode=%s payload=%s', $frame['cmd'], (string) $frame['retcode'], self::printable($frame['payload'])));
                    if ($frame['valid'] === false) {
                        throw new TuyaLocalException('Antwort konnte nicht entschlüsselt werden - Local Key falsch?', TuyaLocalException::BAD_KEY);
                    }
                    return $frame;
                }
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    return null;
                }
                $read = [$this->socket];
                $w = $e = null;
                $sec = (int) floor($remaining);
                $usec = (int) (($remaining - $sec) * 1000000);
                $n = @stream_select($read, $w, $e, $sec, $usec);
                if ($n === false) {
                    return null;
                }
                if ($n === 0) {
                    continue;
                }
                $chunk = fread($this->socket, 8192);
                if ($chunk === false || $chunk === '') {
                    if (feof($this->socket)) {
                        // Gerät hat die Verbindung geschlossen (typisch bei falschem Key/Version)
                        throw new TuyaLocalException('Gerät hat die Verbindung geschlossen - Local Key oder Protokollversion falsch?', TuyaLocalException::BAD_KEY);
                    }
                    continue;
                }
                $this->buffer .= $chunk;
            }
        }

        /**
         * Zerlegt einen Frame aus $buffer (wird gekürzt). Gibt null zurück, wenn noch nicht genug Daten da sind.
         * $hmacKey: Schlüssel für 3.4 (HMAC) bzw. 3.5 (GCM). Für 3.1/3.3 wird $hmacKey ignoriert, wenn $useHmac false.
         */
        public static function parseFrame(string &$buffer, ?string $key, bool $isV34 = false, bool $stripRetcode = true): ?array
        {
            // Bis zum nächsten Präfix synchronisieren
            $p1 = strpos($buffer, "\x00\x00\x55\xaa");
            $p2 = strpos($buffer, "\x00\x00\x66\x99");
            $positions = array_filter([$p1, $p2], function ($p) {
                return $p !== false;
            });
            if (count($positions) === 0) {
                if (strlen($buffer) > 3) {
                    $buffer = substr($buffer, -3);
                }
                return null;
            }
            $start = min($positions);
            if ($start > 0) {
                $buffer = substr($buffer, $start);
            }

            if (substr($buffer, 0, 4) === "\x00\x00\x55\xaa") {
                if (strlen($buffer) < 16) {
                    return null;
                }
                $h = unpack('Nprefix/Nseq/Ncmd/Nlen', substr($buffer, 0, 16));
                if ($h['len'] > 65536) {
                    $buffer = substr($buffer, 4);
                    return null;
                }
                $total = 16 + $h['len'];
                if (strlen($buffer) < $total) {
                    return null;
                }
                $data = substr($buffer, 0, $total);
                $buffer = substr($buffer, $total);
                // 3.4-Frames enden mit 32 Byte HMAC, sonst 4 Byte CRC
                $hmacLen = 32 + 4;
                $crcLen = 4 + 4;
                $valid = true;
                if ($key !== null && $isV34) {
                    $endLen = $hmacLen;
                    $mac = substr($data, -36, 32);
                    $valid = hash_equals(hash_hmac('sha256', substr($data, 0, $total - 36), $key, true), $mac);
                } else {
                    $endLen = $crcLen;
                }
                $retLen = $stripRetcode ? 4 : 0;
                $retcode = $stripRetcode && strlen($data) >= 20 ? unpack('N', substr($data, 16, 4))[1] : null;
                $payload = (string) substr($data, 16 + $retLen, $total - 16 - $retLen - $endLen);
                return ['cmd' => $h['cmd'], 'seq' => $h['seq'], 'retcode' => $retcode, 'payload' => $payload, 'valid' => $valid];
            }

            // 0x6699 (Protokoll 3.5)
            if (strlen($buffer) < 18) {
                return null;
            }
            $h = unpack('Nprefix/nunknown/Nseq/Ncmd/Nlen', substr($buffer, 0, 18));
            if ($h['len'] > 65536) {
                $buffer = substr($buffer, 4);
                return null;
            }
            $total = 18 + $h['len'] + 4;
            if (strlen($buffer) < $total) {
                return null;
            }
            $data = substr($buffer, 0, $total);
            $buffer = substr($buffer, $total);
            if ($key === null) {
                return ['cmd' => $h['cmd'], 'seq' => $h['seq'], 'retcode' => null, 'payload' => '', 'valid' => false];
            }
            $body = substr($data, 18, $h['len']);
            $iv = substr($body, 0, 12);
            $tag = substr($body, -16);
            $ct = substr($body, 12, -16);
            $plain = openssl_decrypt($ct, 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, substr($data, 4, 14));
            if ($plain === false) {
                return ['cmd' => $h['cmd'], 'seq' => $h['seq'], 'retcode' => null, 'payload' => '', 'valid' => false];
            }
            $retcode = null;
            if ($stripRetcode) {
                $first = substr($plain, 0, 1);
                if ($first !== '{' && strlen($plain) >= 4 && !self::startsWithVersion($plain)) {
                    $retcode = unpack('N', substr($plain, 0, 4))[1];
                    $plain = (string) substr($plain, 4);
                }
            }
            return ['cmd' => $h['cmd'], 'seq' => $h['seq'], 'retcode' => $retcode, 'payload' => $plain, 'valid' => true];
        }

        private static function startsWithVersion(string $s): bool
        {
            return (bool) preg_match('/^3\.[1-5]/', $s);
        }

        /** @return array|string|null  Array = JSON, 'DATA_UNVALID', null = leer/ACK */
        private function decodePayload(string $payload)
        {
            if ($payload === '') {
                return null;
            }
            if ($this->version === '3.4') {
                $dec = self::ecbDecrypt($payload, $this->key);
                if ($dec === null) {
                    throw new TuyaLocalException('Antwort nicht entschlüsselbar - Local Key falsch?', TuyaLocalException::BAD_KEY);
                }
                $payload = $dec;
            }
            if (substr($payload, 0, 3) === '3.1' && $this->version === '3.1') {
                $dec = self::ecbDecrypt(base64_decode(substr($payload, 19)), $this->key);
                $payload = $dec ?? '';
            } elseif ($this->version !== '3.1') {
                if (self::startsWithVersion($payload)) {
                    $payload = substr($payload, 15);
                }
                if ($this->version !== '3.4' && $this->version !== '3.5' && $payload !== '' && $payload[0] !== '{') {
                    $dec = self::ecbDecrypt($payload, $this->key);
                    if ($dec === null) {
                        throw new TuyaLocalException('Antwort nicht entschlüsselbar - Local Key falsch?', TuyaLocalException::BAD_KEY);
                    }
                    $payload = $dec;
                }
            }
            $payload = rtrim($payload, "\0");
            if ($payload === '') {
                return null;
            }
            $decrypted = isset($dec);
            if (stripos($payload, 'data unvalid') !== false) {
                return 'DATA_UNVALID';
            }
            $json = json_decode($payload, true);
            if ($decrypted && is_array($json)) {
                $this->keyProven = true;
            }
            return is_array($json) ? $json : null;
        }

        // ------------------------------------------------------------------
        // Helfer (auch von Discovery genutzt)
        // ------------------------------------------------------------------

        public static function pack55AA(int $seq, int $cmd, string $payload, ?string $hmacKey): string
        {
            $endLen = $hmacKey !== null ? 36 : 8;
            $data = pack('NNNN', 0x55AA, $seq, $cmd, strlen($payload) + $endLen) . $payload;
            if ($hmacKey !== null) {
                $data .= hash_hmac('sha256', $data, $hmacKey, true);
            } else {
                $data .= pack('N', crc32($data) & 0xFFFFFFFF);
            }
            return $data . pack('N', 0xAA55);
        }

        public static function pack6699(int $seq, int $cmd, string $payload, string $key): string
        {
            $header = pack('NnNNN', 0x6699, 0, $seq, $cmd, strlen($payload) + 12 + 16);
            $iv = random_bytes(12);
            $tag = '';
            $ct = openssl_encrypt($payload, 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, substr($header, 4), 16);
            return $header . $iv . $ct . $tag . pack('N', 0x9966);
        }

        public static function ecbDecrypt(string $data, string $key): ?string
        {
            if ($data === '' || strlen($data) % 16 !== 0) {
                return null;
            }
            $raw = openssl_decrypt($data, 'aes-128-ecb', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
            if ($raw === false) {
                return null;
            }
            $pad = ord(substr($raw, -1));
            if ($pad >= 1 && $pad <= 16) {
                $raw = substr($raw, 0, -$pad);
            }
            return $raw;
        }

        private static function printable(string $s): string
        {
            if (preg_match('/^[\x20-\x7e]*$/', $s)) {
                return $s;
            }
            return 'hex:' . bin2hex($s);
        }

        private function log(string $tag, string $msg): void
        {
            if ($this->logger) {
                call_user_func($this->logger, $tag, $msg);
            }
        }

        /** parseFrame mit den passenden Einstellungen dieser Verbindung. */
        private static function parseFrameFor(string &$buffer, string $key, string $version): ?array
        {
            return self::parseFrame($buffer, $key, $version === '3.4', true);
        }
    }
}

if (!class_exists('TuyaDiscovery')) {
    class TuyaDiscovery
    {
        public const PORTS = [6666, 6667, 7000];

        public static function udpKey(): string
        {
            return md5('yGAdlopoPVldABfn', true);
        }

        /**
         * Lauscht $seconds Sekunden auf Tuya-Broadcasts. Liefert Array gwId => Info.
         * $errors erhält Hinweise (z. B. Port belegt).
         */
        public static function scan(int $seconds, array &$errors = [], string $bindAddress = '0.0.0.0', string $broadcastAddress = '255.255.255.255'): array
        {
            $sockets = [];
            foreach (self::PORTS as $port) {
                $ctx = stream_context_create(['socket' => ['so_reuseport' => true, 'so_broadcast' => true]]);
                $errno = 0;
                $errstr = '';
                $s = @stream_socket_server(sprintf('udp://%s:%d', $bindAddress, $port), $errno, $errstr, STREAM_SERVER_BIND, $ctx);
                if ($s === false) {
                    $errors[] = sprintf('UDP-Port %d konnte nicht geöffnet werden (%s).', $port, $errstr);
                    continue;
                }
                stream_set_blocking($s, false);
                $sockets[$port] = $s;
            }
            if (count($sockets) === 0) {
                return [];
            }

            $found = [];
            $end = microtime(true) + $seconds;
            $nextRequest = 0.0;
            while (($remaining = $end - microtime(true)) > 0) {
                if (microtime(true) >= $nextRequest) {
                    self::sendDiscoveryRequest($broadcastAddress);
                    $nextRequest = microtime(true) + 2.0;
                }
                $read = array_values($sockets);
                $w = $e = null;
                $wait = min($remaining, 0.5);
                $n = @stream_select($read, $w, $e, 0, (int) ($wait * 1000000));
                if (!$n) {
                    continue;
                }
                foreach ($read as $s) {
                    $peer = '';
                    $msg = stream_socket_recvfrom($s, 4096, 0, $peer);
                    if ($msg === false || $msg === '') {
                        continue;
                    }
                    $info = self::decodeBroadcast($msg);
                    if (!is_array($info) || !isset($info['gwId'])) {
                        continue;
                    }
                    if (($info['from'] ?? '') === 'app') {
                        continue; // eigene Anfrage
                    }
                    if (!isset($info['ip']) || $info['ip'] === '') {
                        $info['ip'] = explode(':', $peer)[0];
                    }
                    $found[$info['gwId']] = $info;
                }
            }
            foreach ($sockets as $s) {
                fclose($s);
            }
            return $found;
        }

        /** Weckt 3.5-Geräte auf, damit sie ihre Infos senden (Broadcast an Port 7000). */
        public static function sendDiscoveryRequest(string $broadcastAddress = '255.255.255.255'): void
        {
            $localIp = self::localIp();
            $payload = json_encode(['from' => 'app', 'ip' => $localIp]);
            $frame = TuyaLocalDevice::pack6699(0, 0x25, $payload, self::udpKey());
            if (function_exists('socket_create')) {
                $sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
                if ($sock !== false) {
                    @socket_set_option($sock, SOL_SOCKET, SO_BROADCAST, 1);
                    @socket_sendto($sock, $frame, strlen($frame), 0, $broadcastAddress, 7000);
                    @socket_close($sock);
                    return;
                }
            }
            $ctx = stream_context_create(['socket' => ['so_broadcast' => true]]);
            $s = @stream_socket_client('udp://' . $broadcastAddress . ':7000', $errno, $errstr, 1, STREAM_CLIENT_CONNECT, $ctx);
            if ($s !== false) {
                @fwrite($s, $frame);
                fclose($s);
            }
        }

        public static function decodeBroadcast(string $msg): ?array
        {
            $key = self::udpKey();
            $buf = $msg;
            $payload = null;
            if (substr($msg, 0, 4) === "\x00\x00\x55\xaa") {
                $frame = TuyaLocalDevice::parseFrame($buf, null, false, true);
                if ($frame === null) {
                    return null;
                }
                $p = $frame['payload'];
                if (substr($p, 0, 1) === '{') {
                    $payload = $p;
                } else {
                    $payload = TuyaLocalDevice::ecbDecrypt($p, $key);
                }
            } elseif (substr($msg, 0, 4) === "\x00\x00\x66\x99") {
                $frame = TuyaLocalDevice::parseFrame($buf, $key, false, true);
                if ($frame === null || !$frame['valid']) {
                    return null;
                }
                $payload = $frame['payload'];
            } else {
                $payload = TuyaLocalDevice::ecbDecrypt($msg, $key);
            }
            if ($payload === null) {
                return null;
            }
            $json = json_decode(rtrim($payload, "\0"), true);
            return is_array($json) ? $json : null;
        }

        public static function localIp(): string
        {
            $s = @stream_socket_client('udp://192.0.2.1:9', $errno, $errstr, 1);
            if ($s === false) {
                return '';
            }
            $name = stream_socket_get_name($s, false);
            fclose($s);
            return $name ? explode(':', $name)[0] : '';
        }
    }
}

if (!class_exists('TuyaCloud')) {
    /** Minimaler Tuya-OpenAPI-Client, nur um Gerätenamen und Local Keys abzurufen. */
    class TuyaCloud
    {
        public const REGIONS = [
            'eu'   => 'openapi.tuyaeu.com',
            'weu'  => 'openapi-weaz.tuyaeu.com',
            'us'   => 'openapi.tuyaus.com',
            'ueaz' => 'openapi-ueaz.tuyaus.com',
            'cn'   => 'openapi.tuyacn.com',
            'in'   => 'openapi.tuyain.com',
            'sg'   => 'openapi-sg.iotbing.com',
        ];

        private $host;
        private $clientId;
        private $secret;
        private $token = null;

        public function __construct(string $region, string $clientId, string $secret)
        {
            $this->host = self::REGIONS[$region] ?? self::REGIONS['eu'];
            $this->clientId = trim($clientId);
            $this->secret = trim($secret);
        }

        /** @return array id => ['name','local_key','product_name','category','online','ip'] */
        public function getDevices(): array
        {
            $this->token = null;
            $r = $this->request('/v1.0/token', ['grant_type' => '1']);
            if (empty($r['success'])) {
                throw new Exception('Tuya-Cloud-Anmeldung fehlgeschlagen: ' . ($r['msg'] ?? 'keine Antwort'));
            }
            $this->token = $r['result']['access_token'];

            $devices = [];
            $query = ['size' => '50'];
            for ($i = 0; $i < 20; $i++) {
                $r = $this->request('/v1.0/iot-01/associated-users/devices', $query);
                if (empty($r['success'])) {
                    throw new Exception('Geräteliste konnte nicht geladen werden: ' . ($r['msg'] ?? 'keine Antwort'));
                }
                foreach ($r['result']['devices'] ?? [] as $d) {
                    $devices[$d['id']] = [
                        'name'         => $d['name'] ?? '',
                        'local_key'    => $d['local_key'] ?? '',
                        'product_name' => $d['product_name'] ?? '',
                        'category'     => $d['category'] ?? '',
                        'online'       => $d['online'] ?? null,
                    ];
                }
                if (empty($r['result']['has_more']) || empty($r['result']['last_row_key'])) {
                    break;
                }
                $query['last_row_key'] = $r['result']['last_row_key'];
            }
            return $devices;
        }

        public static function buildSignature(string $clientId, string $secret, ?string $token, string $t, string $method, string $pathWithQuery, string $body = ''): string
        {
            $stringToSign = $method . "\n" . hash('sha256', $body) . "\n" . "\n" . $pathWithQuery;
            $str = $clientId . ($token ?? '') . $t . $stringToSign;
            return strtoupper(hash_hmac('sha256', $str, $secret));
        }

        private function request(string $path, array $query): array
        {
            ksort($query);
            $qs = [];
            foreach ($query as $k => $v) {
                $qs[] = $k . '=' . $v;
            }
            $signPath = $path . (count($qs) ? '?' . implode('&', $qs) : '');
            $url = 'https://' . $this->host . $path . (count($query) ? '?' . http_build_query($query) : '');
            $t = (string) round(microtime(true) * 1000);
            $headers = [
                'client_id: ' . $this->clientId,
                'sign: ' . self::buildSignature($this->clientId, $this->secret, $this->token, $t, 'GET', $signPath),
                't: ' . $t,
                'sign_method: HMAC-SHA256',
            ];
            if ($this->token !== null) {
                $headers[] = 'access_token: ' . $this->token;
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_TIMEOUT        => 10,
            ]);
            $res = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($res === false) {
                throw new Exception('Tuya-Cloud nicht erreichbar: ' . $err);
            }
            $json = json_decode($res, true);
            return is_array($json) ? $json : [];
        }
    }
}
