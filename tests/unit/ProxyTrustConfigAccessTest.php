<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * #1362 — `proxy_trust` is an optional, deprecated config.php key (superseded by
 * security.proxy_trust_cidrs, #876). v1.19.0 dropped the `?? false` guard at
 * init.php:107, so every request on an install without the key logged
 * "Undefined array key "proxy_trust"". Reads must go through ipam_config()
 * (ADR-003), which returns the default instead of warning.
 */
final class ProxyTrustConfigAccessTest extends TestCase
{
    public function testIpamConfigReturnsNullWithoutWarningWhenKeyAbsent(): void
    {
        $saved = $GLOBALS['config'] ?? null;
        $GLOBALS['config'] = ['db_driver' => 'sqlite'];          // no proxy_trust
        $GLOBALS['__ipam_config_cache_gen'] = ($GLOBALS['__ipam_config_cache_gen'] ?? 0) + 1;
        set_error_handler(static function (int $no, string $msg): never {
            throw new ErrorException($msg, 0, $no);
        });
        try {
            $this->assertNull(ipam_config('proxy_trust'));
            $this->assertFalse((bool) ipam_config('proxy_trust'));
        } finally {
            restore_error_handler();
            if ($saved === null) {
                unset($GLOBALS['config']);
            } else {
                $GLOBALS['config'] = $saved;
            }
            $GLOBALS['__ipam_config_cache_gen'] = ($GLOBALS['__ipam_config_cache_gen'] ?? 0) + 1;
        }
    }

    public function testNoUnguardedProxyTrustArrayReads(): void
    {
        $root = dirname(dirname(__DIR__)) . '/Simple-PHP-IPAM';
        $offenders = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/vendor/')) {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $n => $line) {
                if (!str_contains($line, "\$config['proxy_trust']")) {
                    continue;
                }
                // allowed: guarded reads (empty()/isset()/??) and comments; migrations.php only writes a stub
                if (preg_match('/empty\(\s*\$config\[\'proxy_trust\'\]|isset\(\s*\$config\[\'proxy_trust\'\]|\$config\[\'proxy_trust\'\]\s*\?\?/', $line)
                    || preg_match('#^\s*(//|\*|/\*)#', $line)) {
                    continue;
                }
                $offenders[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($n + 1);
            }
        }
        $this->assertSame([], $offenders, "Unguarded \$config['proxy_trust'] reads (use ipam_config('proxy_trust')): " . implode(', ', $offenders));
    }
}
