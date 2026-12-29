<?php

declare(strict_types=1);

namespace TGbotPHP\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use TGbotPHP\Support\SafeFileRemover;
use TGbotPHP\Support\Value;

/**
 */
final class ValueEnvTest extends TestCase
{


    public function testEnv(): void
    {
        putenv('TGBOTPHP_TEST_VAR=value');
        putenv('TGBOTPHP_EMPTY_VAR=');

        try {
            self::assertSame('value', Value::env('TGBOTPHP_TEST_VAR'));
            self::assertNull(Value::env('TGBOTPHP_EMPTY_VAR'));
            self::assertNull(Value::env('TGBOTPHP_MISSING_VAR'));
        } finally {
            putenv('TGBOTPHP_TEST_VAR');
            putenv('TGBOTPHP_EMPTY_VAR');
        }
    }

    public function testEnvRejectsInvalidNamesAndUnreadableFiles(): void
    {
        $directory = sys_get_temp_dir() . '/tgbotphp-secrets-' . bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory . '/lowercase', "ignored\n");
        $unreadable = $directory . '/TGBOTPHP_UNREADABLE';
        file_put_contents($unreadable, "secret\n");
        chmod($unreadable, 0000);

        putenv('TGBOTPHP_SECRETS_DIR=' . $directory);
        putenv('lowercase');
        putenv('TGBOTPHP_UNREADABLE');

        try {
            self::assertNull(Value::env('lowercase'));

            if (PHP_OS_FAMILY !== 'Windows') {
                self::assertNull(Value::env('TGBOTPHP_UNREADABLE'));
            }
        } finally {
            chmod($unreadable, 0600);
            putenv('TGBOTPHP_SECRETS_DIR');
            SafeFileRemover::remove([$unreadable, $directory . '/lowercase'], $directory);
            rmdir($directory);
        }
    }

    public function testEnvFallsBackToAMountedSecretFile(): void
    {
        $directory = sys_get_temp_dir() . '/tgbotphp-secrets-' . bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory . '/TGBOTPHP_SECRET_FROM_FILE', "from-file\n");

        putenv('TGBOTPHP_SECRETS_DIR=' . $directory);
        putenv('TGBOTPHP_SECRET_FROM_FILE');

        try {
            self::assertSame('from-file', Value::env('TGBOTPHP_SECRET_FROM_FILE'));
            putenv('TGBOTPHP_SECRET_FROM_FILE=from-env');
            self::assertSame('from-env', Value::env('TGBOTPHP_SECRET_FROM_FILE'));
        } finally {
            putenv('TGBOTPHP_SECRET_FROM_FILE');
            putenv('TGBOTPHP_SECRETS_DIR');
            SafeFileRemover::remove([$directory . '/TGBOTPHP_SECRET_FROM_FILE'], $directory);
            rmdir($directory);
        }
    }
}
