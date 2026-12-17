<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Constructor-level unit tests for SftpClient.
 *
 * No real network connections are made. These tests verify that the
 * constructor accepts valid config and rejects invalid config with the
 * correct exception type and without touching the network.
 *
 * Introduced in v3.17.0 (#693).
 */
final class SftpClientTest extends TestCase
{
    /** @return array<string,mixed> */
    private function baseConfig(): array
    {
        return [
            'host'        => 'example.com',
            'username'    => 'user',
            'password'    => 'pw',
            'remote_path' => '/backups',
        ];
    }

    public function testConstructorAcceptsPasswordAuth(): void
    {
        $c = new SftpClient($this->baseConfig());
        $this->assertInstanceOf(SftpClient::class, $c);
    }

    public function testConstructorAcceptsKeyAuth(): void
    {
        $cfg = $this->baseConfig();
        unset($cfg['password']);
        $cfg['private_key'] = "-----BEGIN OPENSSH PRIVATE KEY-----\nfake\n-----END OPENSSH PRIVATE KEY-----";
        $c = new SftpClient($cfg);
        $this->assertInstanceOf(SftpClient::class, $c);
    }

    public function testConstructorRejectsMissingHost(): void
    {
        $cfg = $this->baseConfig();
        unset($cfg['host']);
        $this->expectException(InvalidArgumentException::class);
        new SftpClient($cfg);
    }

    public function testConstructorRejectsMissingUsername(): void
    {
        $cfg = $this->baseConfig();
        unset($cfg['username']);
        $this->expectException(InvalidArgumentException::class);
        new SftpClient($cfg);
    }

    public function testConstructorRejectsBothPasswordAndKeyMissing(): void
    {
        $cfg = $this->baseConfig();
        unset($cfg['password']);
        $this->expectException(InvalidArgumentException::class);
        new SftpClient($cfg);
    }

    public function testConstructorRejectsMissingRemotePath(): void
    {
        $cfg = $this->baseConfig();
        unset($cfg['remote_path']);
        $this->expectException(InvalidArgumentException::class);
        new SftpClient($cfg);
    }

    /**
     * Without Composer's autoloader the client must name the missing library,
     * not report an unreachable host. Runs in a child process because this
     * one already has the autoloader.
     */
    public function testMissingLibraryIsNotReportedAsUnreachableHost(): void
    {
        $lib  = dirname(__DIR__, 2) . '/Simple-PHP-IPAM/lib';
        $code = 'require $argv[1] . "/BackupClientInterface.php"; require $argv[1] . "/SftpClient.php";'
              . '$c = new SftpClient(["host" => "127.0.0.1", "username" => "u", "password" => "not-shown", "remote_path" => "/b"]);'
              . 'echo $c->test()["message"];';
        $proc = proc_open([PHP_BINARY, '-r', $code, '--', $lib], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($proc), $err);
        $this->assertStringContainsString('phpseclib library is not loaded', $out);
        $this->assertStringNotContainsString('not-shown', $out);
    }
}
