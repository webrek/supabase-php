<?php

declare(strict_types=1);

// A minimal RFC 6455 peer for transport regression tests. All socket operations
// are bounded; an unpatched v4 client fails within two seconds, not sixty.

/** @param array<string, mixed> $event */
function emitEvent(array $event): void
{
    fwrite(STDOUT, json_encode($event, JSON_THROW_ON_ERROR) . "\n");
    fflush(STDOUT);
}

/** @param resource $peer */
function sendFrame($peer, int $opcode, string $payload): void
{
    if ($opcode < 0 || $opcode > 15) {
        throw new RuntimeException('Fixture opcodes must fit the four-bit opcode field.');
    }
    if (strlen($payload) > 125) {
        throw new RuntimeException('Fixture frames must fit the short payload format.');
    }
    $bytes = chr(0x80 + $opcode) . chr(strlen($payload)) . $payload;
    while ($bytes !== '') {
        $written = fwrite($peer, $bytes);
        if ($written === false || $written === 0) {
            throw new RuntimeException('Could not write a fixture frame.');
        }
        $bytes = substr($bytes, $written);
    }
}

/** @return array{opcode: int, payload: string}|null */
function takeFrame(string &$buffer): ?array
{
    if (strlen($buffer) < 2) {
        return null;
    }
    $opcode = ord($buffer[0]) & 0x0f;
    $masked = (ord($buffer[1]) & 0x80) !== 0;
    $length = ord($buffer[1]) & 0x7f;
    $offset = 2;
    if ($length === 127) {
        throw new RuntimeException('Unexpected large frame in loopback test.');
    }
    if ($length === 126) {
        if (strlen($buffer) < 4) {
            return null;
        }
        $length = (ord($buffer[2]) << 8) | ord($buffer[3]);
        $offset = 4;
    }
    if (strlen($buffer) < $offset + ($masked ? 4 : 0) + $length) {
        return null;
    }
    $mask = $masked ? substr($buffer, $offset, 4) : '';
    $offset += $masked ? 4 : 0;
    $payload = substr($buffer, $offset, $length);
    $buffer = substr($buffer, $offset + $length);
    if ($masked) {
        for ($i = 0; $i < $length; $i++) {
            $payload[$i] = $payload[$i] ^ $mask[$i % 4];
        }
    }

    return ['opcode' => $opcode, 'payload' => $payload];
}

try {
    $scenario = $argv[1] ?? 'idle';
    if (! in_array($scenario, ['idle', 'delayed_text', 'ping_text', 'pings', 'eof', 'close'], true)) {
        throw new RuntimeException('Unknown loopback scenario.');
    }
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($listener === false) {
        throw new RuntimeException('Could not listen on loopback: ' . $error);
    }
    $address = stream_socket_get_name($listener, false);
    if ($address === false) {
        throw new RuntimeException('Could not obtain loopback address.');
    }
    $separator = strrpos($address, ':');
    if ($separator === false) {
        throw new RuntimeException('Loopback address did not contain a port.');
    }
    emitEvent(['event' => 'ready', 'port' => (int) substr($address, $separator + 1)]);
    $peer = stream_socket_accept($listener, 3.0);
    fclose($listener);
    if ($peer === false) {
        throw new RuntimeException('No loopback client connected.');
    }

    stream_set_timeout($peer, 2);
    $request = '';
    while (! str_contains($request, "\r\n\r\n")) {
        $chunk = fread($peer, 8192);
        if ($chunk === false || $chunk === '' || strlen($request) > 16384) {
            throw new RuntimeException('Invalid or incomplete fixture handshake.');
        }
        $request .= $chunk;
    }
    if (preg_match('/^Sec-WebSocket-Key:\s*(\S+)\s*$/mi', $request, $match) !== 1) {
        throw new RuntimeException('Missing WebSocket handshake key.');
    }
    // RFC 6455 handshake.
    $accept = base64_encode(sha1($match[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
    fwrite($peer, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");
    stream_set_blocking($peer, false);
    stream_set_blocking(STDIN, false);

    $start = hrtime(true);
    $sent = false;
    $nextPing = 0.01;
    $buffer = '';
    while (($elapsed = (hrtime(true) - $start) / 1_000_000_000) < 2.0) {
        $command = fgets(STDIN);
        if ($command !== false) {
            $command = json_decode($command, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($command)) {
                throw new RuntimeException('Invalid loopback peer command.');
            }
            if (($command['event'] ?? null) === 'send_text' && is_string($command['payload'] ?? null)) {
                sendFrame($peer, 1, $command['payload']);
            }
        }
        if (! $sent && $scenario === 'ping_text') {
            sendFrame($peer, 9, 'probe');
            sendFrame($peer, 1, '{"message":"after-ping"}');
            $sent = true;
        }
        if ($scenario === 'pings' && $elapsed >= $nextPing) {
            sendFrame($peer, 9, 'probe');
            $nextPing = $elapsed + 0.02;
        }
        if ($scenario === 'eof' && $elapsed >= 0.05) {
            break;
        }
        if (! $sent && $scenario === 'close') {
            sendFrame($peer, 8, pack('n', 1001) . 'going away');
            $sent = true;
        }

        $read = [$peer];
        $write = $except = [];
        if (stream_select($read, $write, $except, 0, 10_000) === 0) {
            continue;
        }
        $chunk = fread($peer, 8192);
        if ($chunk === false || ($chunk === '' && feof($peer))) {
            break;
        }
        $buffer .= $chunk;
        while (($frame = takeFrame($buffer)) !== null) {
            emitEvent(['event' => 'frame'] + $frame);
            if ($frame['opcode'] === 8) {
                break 2;
            }
        }
    }
    fclose($peer);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
