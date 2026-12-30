<?php

declare(strict_types=1);

namespace TGbotPHP\Support\Platform\Windows;

use Override;
use Symfony\Component\Process\Process;
use TGbotPHP\Support\Platform\PrivateFileGuard;

/**
 * Windows: NTFS ACLs via icacls. chmod() is a no-op on NTFS, so owner-only
 * access and read-only directories are enforced with real ACLs.
 *
 * Path and user name are validated before being passed to the command.
 */
final class WindowsPrivateFileGuard implements PrivateFileGuard
{
    private string $user;

    public function __construct()
    {
        $domain = getenv('USERDOMAIN');
        $name = getenv('USERNAME');
        $this->user = ($domain !== false && $domain !== '' ? $domain . '\\' : '') . ($name !== false ? $name : '');
    }

    #[Override]
    public function restrict(string $path): bool
    {
        if (!$this->canUse($path)) {
            return false;
        }

        $normalized = $this->normalizePath($path);
        $command = 'icacls ' . $this->arg($normalized)
            . ' /inheritance:r /grant:r ' . $this->arg($this->user . ':(F)');

        return $this->run($command) === 0;
    }

    #[Override]
    public function isRestricted(string $path): bool
    {
        if (!$this->canUse($path)) {
            return false;
        }

        $result = $this->runWithOutput('icacls ' . $this->arg($this->normalizePath($path)));
        if ($result['code'] !== 0) {
            return false;
        }

        $acl = implode("\n", $result['output']);
        $granted = str_contains($acl, $this->user . ':(F)') || str_contains($acl, $this->user . ':(M)');
        $others = preg_match(
            '/BUILTIN\\\\Users|Everyone|Authenticated Users|NT AUTHORITY\\\\Authenticated Users/i',
            $acl,
        ) === 1;

        return $granted && !$others;
    }

    #[Override]
    public function restrictDirectory(string $directory): bool
    {
        // The owner-only ACL is the same for files and directories: inherited
        // entries are removed and the current user is granted full control,
        // which keeps the directory writable and traversable for its owner.
        return $this->restrict($directory);
    }

    #[Override]
    public function makeReadOnly(string $directory): bool
    {
        if (!$this->canUse($directory)) {
            return false;
        }

        // Deny write/delete to the current user; keep read+execute.
        $command = 'icacls ' . $this->arg($this->normalizePath($directory))
            . ' /deny ' . $this->arg($this->user . ':(W,D)');

        return $this->run($command) === 0;
    }

    #[Override]
    public function restoreWritable(string $directory): bool
    {
        // /remove:d on its own is not enough: an earlier /deny made icacls
        // split the owner's allow ACE and subtract the denied rights from it,
        // and removing the deny never merges them back, so the owner would
        // stay without write access. Rebuilding the owner ACE (the same
        // command as restrict()) restores the POSIX 0700 equivalent:
        // owner-only and writable again.
        return $this->restrict($directory);
    }

    #[Override]
    public function describe(): string
    {
        return 'Windows NTFS ACL (icacls owner-only)';
    }

    private function run(string $command): int
    {
        $process = Process::fromShellCommandline($command);
        $process->run();

        return $process->getExitCode() ?? 1;
    }

    /**
     * @return array{code: int, output: list<string>}
     */
    private function runWithOutput(string $command): array
    {
        $process = Process::fromShellCommandline($command);
        $process->run();

        $output = $process->getOutput() . $process->getErrorOutput();
        $lines = preg_split('/\R/', rtrim($output, "\r\n"));

        return [
            'code' => $process->getExitCode() ?? 1,
            'output' => $lines === false ? [] : $lines,
        ];
    }

    private function arg(string $value): string
    {
        return escapeshellarg($value);
    }

    private function canUse(string $path): bool
    {
        return $this->user !== ''
            && self::isSafePath($path)
            && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*(?:\\\\[A-Za-z0-9][A-Za-z0-9._-]*)?\z/', $this->user) === 1;
    }

    private function normalizePath(string $path): string
    {
        return str_replace('/', '\\', $path);
    }

    /** Absolute path without characters the shell could reinterpret. */
    private static function isSafePath(string $path): bool
    {
        if ($path === '' || preg_match('/[\x00-\x1F\x7F"&|<>\^%!$\'`]/', $path) === 1) {
            return false;
        }

        return preg_match('/\A(?:[A-Za-z]:[\\\\\/]|\\\\\\\\|\/)/', $path) === 1;
    }
}
