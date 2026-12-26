<?php

declare(strict_types=1);

/** Starts fake_smtp_server.php and points Mail at it until stop(). */
final class FakeSmtp
{
    /** @var resource */
    private $process;
    private string $log;
    private string $port;

    public function __construct()
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'ork-smtp');
        $process = proc_open([PHP_BINARY, __DIR__ . '/fake_smtp_server.php', $this->log], [1 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('Could not start the fake SMTP server.');
        }
        $this->process = $process;
        $this->port = trim((string) fgets($pipes[1]));
        $this->use();
    }

    /** @param array<string, string> $changes */
    public function use(array $changes = []): void
    {
        Mail::useConfig($changes + [
            'host' => '127.0.0.1', 'port' => $this->port, 'username' => 'u', 'password' => 'p',
            'from' => 'ork3@amtgard.com', 'encryption' => 'none',
        ]);
    }

    /** Everything clients have sent so far. */
    public function received(): string
    {
        return (string) file_get_contents($this->log);
    }

    public function stop(): void
    {
        Mail::useConfig(null);
        proc_terminate($this->process);
        proc_close($this->process);
        unlink($this->log);
    }
}
