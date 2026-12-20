<?php

declare(strict_types=1);

namespace Supabase\Realtime;

use Phrity\Net\SocketStream;
use Supabase\Exception\RealtimeException;
use WebSocket\Client;
use WebSocket\Connection;
use WebSocket\Exception\ConnectionTimeoutException;
use WebSocket\Message\Close;
use WebSocket\Message\Message;
use WebSocket\Message\Text;
use WebSocket\Middleware\Callback;
use WebSocket\Middleware\PingResponder;
use WebSocket\Middleware\ProcessStack;

/**
 * WebSocketConnection adapter backed by phrity/websocket.
 *
 * Install the backing library with:
 *     composer require 'phrity/websocket:^3.5 || ^4.0'
 *
 * Usage with RealtimeClient:
 *     new RealtimeClient(new PhrityWebSocketConnectionFactory(), ...);
 *
 * Requires phrity/websocket ^3.5 || ^4.0 for fractional read timeouts.
 * A middleware applies each read budget to the active socket. In v4, changing
 * Client's configuration alone does not update an already-connected stream.
 * ConnectionTimeoutException means no message yet; connection errors propagate.
 */
final class PhrityWebSocketConnection implements WebSocketConnection
{
    /**
     * When provided, connect() invokes this closure with ($url, $headers)
     * instead of building the real phrity Client. Useful for testing.
     *
     * @var (\Closure(string, array<string, string>): Client)|null
     */
    private readonly ?\Closure $clientFactory;

    private ?Client $client = null;

    /** Monotonic deadline, set only while receive() is in progress. */
    private ?float $receiveDeadline = null;

    /**
     * @param (\Closure(string, array<string, string>): Client)|null $clientFactory
     *     Optional factory for the phrity Client. When null (the default), a
     *     real Client is constructed and connected on the first connect() call.
     *     Pass a closure to inject a test double or a pre-configured client.
     */
    public function __construct(?\Closure $clientFactory = null)
    {
        $this->clientFactory = $clientFactory;
    }

    /**
     * @param array<string, string> $headers
     */
    public function connect(string $url, array $headers = []): void
    {
        if ($this->clientFactory !== null) {
            $client = ($this->clientFactory)($url, $headers);
            $this->installReadTimeout($client);
            $this->client = $client;

            return;
        }

        if (!class_exists(Client::class)) {
            throw new RealtimeException(
                'phrity/websocket is not installed. Run: composer require phrity/websocket'
            );
        }

        $client = new Client($url);
        $this->installReadTimeout($client);
        $client->addMiddleware(new PingResponder());

        foreach ($headers as $name => $value) {
            $client->addHeader($name, $value);
        }

        $client->connect();
        $this->client = $client;
    }

    public function send(string $data): void
    {
        $this->resolvedClient()->text($data);
    }

    /**
     * Returns the next text frame, or null when $timeoutSeconds elapses with
     * no message. Non-text control frames (ping/pong — handled by PingResponder
     * middleware) are skipped; only text payloads are surfaced. A Close frame
     * from the remote throws a RealtimeException.
     */
    public function receive(float $timeoutSeconds): ?string
    {
        $client = $this->resolvedClient();
        $deadline = hrtime(true) / 1_000_000_000 + $timeoutSeconds;

        while (true) {
            $remaining = $deadline - hrtime(true) / 1_000_000_000;

            if ($remaining <= 0.0) {
                return null;
            }

            $this->receiveDeadline = $deadline;

            try {
                $message = $client->receive();
            } catch (ConnectionTimeoutException) {
                return null;
            } catch (\Throwable $e) {
                throw new RealtimeException(
                    'WebSocket receive error: ' . $e->getMessage(),
                    previous: $e
                );
            } finally {
                $this->receiveDeadline = null;
            }

            if ($message instanceof Text) {
                return $message->getContent();
            }

            if ($message instanceof Close) {
                $detail = $message->getContent();
                throw new RealtimeException(
                    'WebSocket connection closed by remote' .
                    ($detail !== '' ? ': ' . $detail : '')
                );
            }

            // Ping/Pong/Binary: PingResponder auto-responds to pings; non-text
            // frames are ignored here — loop back and await the next frame.
        }
    }

    public function close(int $code = 1000, string $reason = ''): void
    {
        if ($this->client === null) {
            return;
        }

        // RFC 6455 §7.4 only allows close codes the library types as
        // int<0, 4999>; anything else cannot go on the wire, so fall back to a
        // normal closure.
        $status = $code >= 0 && $code <= 4999 ? $code : 1000;

        try {
            $this->client->close($status, $reason);
        } catch (\Throwable) {
            // best-effort: send the close frame if possible
        } finally {
            try {
                $this->client->disconnect();
            } catch (\Throwable) {
                // best-effort: tear down the socket even if close() failed
            }
            $this->client = null;
        }
    }

    public function isConnected(): bool
    {
        return $this->client !== null && $this->client->isConnected();
    }

    private function installReadTimeout(Client $client): void
    {
        // addMiddleware() also attaches to an existing connection, including
        // clients supplied through the optional factory.
        $client->addMiddleware(new Callback(
            incoming: function (ProcessStack $stack, Connection $connection): Message {
                if ($this->receiveDeadline !== null) {
                    $remaining = $this->receiveDeadline - hrtime(true) / 1_000_000_000;
                    if ($remaining <= 0.0) {
                        throw new ConnectionTimeoutException();
                    }

                    $this->applyReadTimeout($connection, $remaining);
                }

                return $stack->handleIncoming();
            },
        ));
    }

    /**
     * Phrity exposes different timeout APIs across the supported versions.
     * Accept object here so analysis against one installed version does not
     * discard the capability check needed by another supported version.
     */
    private function applyReadTimeout(object $connection, float $timeoutSeconds): void
    {
        if (method_exists($connection, 'getStream')) {
            // Public stream accessor in v3.7+ and v4.
            $stream = $connection->getStream();
            if (!$stream instanceof SocketStream) {
                throw new RealtimeException('Unsupported phrity/websocket stream.');
            }
            $stream->setTimeout($timeoutSeconds);
            return;
        }

        if (method_exists($connection, 'setTimeout')) {
            // v3.5-v3.6 propagate this setter to their live stream.
            $connection->setTimeout($timeoutSeconds);
            return;
        }

        throw new RealtimeException('Unsupported phrity/websocket timeout API.');
    }

    private function resolvedClient(): Client
    {
        if ($this->client === null || !$this->client->isConnected()) {
            throw new RealtimeException('Not connected. Call connect() first.');
        }

        return $this->client;
    }
}
