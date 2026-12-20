<?php

declare(strict_types=1);

namespace Supabase\Tests\Realtime;

use PHPUnit\Framework\Assert;
use Supabase\Exception\RealtimeException;
use Supabase\Realtime\PhrityWebSocketConnection;
use Supabase\Realtime\RealtimeClient;
use Supabase\Realtime\WebSocketConnection;
use Supabase\Realtime\WebSocketConnectionFactory;
use Supabase\Tests\Support\LoopbackWebSocketServer;
use WebSocket\Client;
use WebSocket\Exception\ConnectionClosedException;

// These exercise the installed phrity library and a real OS socket. The existing
// WebSocketClientSpy overrides receive(), so it cannot detect stream timeouts.
beforeEach(function (): void {
    if (! function_exists('proc_open') || ! function_exists('stream_socket_server')) {
        Assert::markTestSkipped('Loopback transport tests require proc_open and stream_socket_server.');
    }
});

/** @param array<string, string> $headers */
function preconnectedTimeoutRegressionClient(string $url, array $headers): Client
{
    $client = new Client($url);
    foreach ($headers as $name => $value) {
        $client->addHeader($name, $value);
    }
    $client->connect();

    return $client;
}

test('a connected socket honours a fractional receive timeout', function (bool $injected): void {
    $server = new LoopbackWebSocketServer();
    $conn = new PhrityWebSocketConnection($injected ? preconnectedTimeoutRegressionClient(...) : null);

    try {
        $conn->connect($server->url());
        $start = hrtime(true);
        $result = $conn->receive(0.05);
        $elapsed = (hrtime(true) - $start) / 1_000_000_000;

        expect($result)->toBeNull()
            ->and($elapsed)->toBeGreaterThanOrEqual(0.01)->toBeLessThan(0.75)
            ->and($conn->isConnected())->toBeTrue();
    } finally {
        $conn->close();
        $server->stop();
    }
})->with(['production client' => false, 'preconnected factory client' => true]);

test('an idle timeout preserves the socket and the next text message', function (): void {
    $server = new LoopbackWebSocketServer('delayed_text');
    $conn = new PhrityWebSocketConnection();

    try {
        $conn->connect($server->url());
        expect($conn->receive(0.05))->toBeNull()
            ->and($conn->isConnected())->toBeTrue();
        $server->sendText('{"message":"after-timeout"}');
        expect($conn->receive(0.75))->toBe('{"message":"after-timeout"}');
    } finally {
        $conn->close();
        $server->stop();
    }
});

test('pings do not restart the receive deadline', function (): void {
    $server = new LoopbackWebSocketServer('pings');
    $conn = new PhrityWebSocketConnection();

    try {
        $conn->connect($server->url());
        $start = hrtime(true);
        expect($conn->receive(0.08))->toBeNull();
        $elapsed = (hrtime(true) - $start) / 1_000_000_000;
        expect($elapsed)->toBeGreaterThanOrEqual(0.02)->toBeLessThan(0.75)
            ->and($conn->isConnected())->toBeTrue();
        $pong = $server->nextEvent();
        expect($pong['opcode'])->toBe(10)
            ->and($pong['payload'])->toBe('probe');
    } finally {
        $conn->close();
        $server->stop();
    }
});

test('the timeout middleware preserves ping responses and text delivery', function (): void {
    $server = new LoopbackWebSocketServer('ping_text');
    $conn = new PhrityWebSocketConnection();

    try {
        $conn->connect($server->url());
        expect($conn->receive(0.75))->toBe('{"message":"after-ping"}');
        $pong = $server->nextEvent();
        expect($pong['opcode'])->toBe(10)
            ->and($pong['payload'])->toBe('probe');
    } finally {
        $conn->close();
        $server->stop();
    }
});

test('an unexpected remote EOF remains an error with its original cause', function (): void {
    $server = new LoopbackWebSocketServer('eof');
    $conn = new PhrityWebSocketConnection();

    try {
        $conn->connect($server->url());
        try {
            $conn->receive(0.75);
            Assert::fail('A remote EOF must not be treated as an idle timeout.');
        } catch (RealtimeException $e) {
            expect($e->getPrevious())->toBeInstanceOf(ConnectionClosedException::class);
        }
    } finally {
        $conn->close();
        $server->stop();
    }
});

test('a remote Close frame remains an error with its reason', function (): void {
    $server = new LoopbackWebSocketServer('close');
    $conn = new PhrityWebSocketConnection();

    try {
        $conn->connect($server->url());
        expect(fn () => $conn->receive(0.75))
            ->toThrow(RealtimeException::class, 'going away');
    } finally {
        $conn->close();
        $server->stop();
    }
});

test('poll sends a due heartbeat after an idle receive timeout', function (): void {
    $server = new LoopbackWebSocketServer();
    $conn = new PhrityWebSocketConnection();
    $factory = new class ($conn) implements WebSocketConnectionFactory
    {
        public function __construct(private readonly WebSocketConnection $conn)
        {
        }

        public function create(): WebSocketConnection
        {
            return $this->conn;
        }
    };
    $now = 10.0;
    $rt = new RealtimeClient(
        $factory,
        $server->url(),
        'test-key',
        heartbeatInterval: 1.0,
        clock: function () use (&$now): float {
            return $now;
        },
    );

    try {
        $rt->connect();
        $now = 12.0;
        $start = hrtime(true);
        $rt->poll(0.05);
        expect((hrtime(true) - $start) / 1_000_000_000)->toBeLessThan(0.75)
            ->and($conn->isConnected())->toBeTrue();

        $frame = $server->nextEvent();
        expect($frame['opcode'])->toBe(1);
        $payload = $frame['payload'] ?? null;
        if (! is_string($payload)) {
            Assert::fail('Expected a text payload from the loopback peer.');
        }
        $heartbeat = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($heartbeat)) {
            Assert::fail('Expected a heartbeat object in the text payload.');
        }
        expect($heartbeat['topic'])->toBe('phoenix')
            ->and($heartbeat['event'])->toBe('heartbeat');
    } finally {
        $rt->disconnect();
        $server->stop();
    }
});

test('run respects maxSeconds while a real socket is idle', function (): void {
    $server = new LoopbackWebSocketServer();
    $rt = new RealtimeClient(
        new \Supabase\Realtime\PhrityWebSocketConnectionFactory(),
        $server->url(),
        'test-key',
    );

    try {
        $rt->connect();
        $start = hrtime(true);
        $rt->run(0.10);
        $elapsed = (hrtime(true) - $start) / 1_000_000_000;
        expect($elapsed)->toBeGreaterThanOrEqual(0.02)->toBeLessThan(0.75);
    } finally {
        $rt->disconnect();
        $server->stop();
    }
});
