<?php

declare(strict_types=1);

namespace Supabase\Tests\Support;

/** A bounded, loopback-only WebSocket peer; never contacts Supabase. */
final class LoopbackWebSocketServer
{
    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $output = '';

    private string $url;

    public function __construct(string $scenario = 'idle')
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/websocket-peer.php', $scenario],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
        );
        if (! is_resource($process)) {
            throw new \RuntimeException('Could not start the loopback WebSocket peer.');
        }
        $this->process = $process;
        stream_set_blocking($this->pipes[1], false);
        stream_set_blocking($this->pipes[2], false);

        try {
            $ready = $this->nextEvent(3.0);
            if (($ready['event'] ?? null) !== 'ready' || ! is_int($ready['port'] ?? null)) {
                throw new \RuntimeException('The loopback peer did not report its listening port.');
            }
            $this->url = 'ws://127.0.0.1:' . $ready['port'];
        } catch (\Throwable $e) {
            $this->stop();
            throw $e;
        }
    }

    public function url(): string
    {
        return $this->url;
    }

    public function sendText(string $payload): void
    {
        $command = json_encode(['event' => 'send_text', 'payload' => $payload], JSON_THROW_ON_ERROR) . "\n";
        if (fwrite($this->pipes[0], $command) !== strlen($command)) {
            throw new \RuntimeException('Could not command the loopback peer.');
        }
        fflush($this->pipes[0]);
    }

    /** @return array<string, mixed> */
    public function nextEvent(float $timeout = 1.0): array
    {
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);
        while (hrtime(true) < $deadline) {
            $newline = strpos($this->output, "\n");
            if ($newline !== false) {
                $line = substr($this->output, 0, $newline);
                $this->output = substr($this->output, $newline + 1);
                $decoded = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) {
                    throw new \RuntimeException('Invalid peer event.');
                }
                $event = [];
                foreach ($decoded as $key => $value) {
                    if (! is_string($key)) {
                        throw new \RuntimeException('Peer event keys must be strings.');
                    }
                    $event[$key] = $value;
                }

                return $event;
            }

            $read = [$this->pipes[1]];
            $write = $except = [];
            if (stream_select($read, $write, $except, 0, 20_000) > 0) {
                $chunk = fread($this->pipes[1], 8192);
                if ($chunk === false || ($chunk === '' && feof($this->pipes[1]))) {
                    $error = stream_get_contents($this->pipes[2]);
                    throw new \RuntimeException('Loopback peer exited: ' . $error);
                }
                $this->output .= $chunk;
            }
        }

        throw new \RuntimeException('Timed out waiting for a loopback peer event.');
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
        }
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];
        if (is_resource($this->process)) {
            proc_close($this->process);
        }
        $this->process = null;
    }

    public function __destruct()
    {
        $this->stop();
    }
}
