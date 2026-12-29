<?php

/**
 * Minimal echo bot: repeats every text message back to the sender.
 *
 * Try it: create your own bot with @BotFather (/newbot), then run
 *   TELEGRAM_BOT_TOKEN='123456789:AA...' php examples/echobot.php
 * (PowerShell: $env:TELEGRAM_BOT_TOKEN = '123456789:AA...'; php examples/echobot.php).
 * Full instructions in examples/README.md. Long polling needs no webhook and
 * no public URL.
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use TGbotPHP\Core\Config;
use TGbotPHP\Framework\Bot;
use TGbotPHP\Support\Value;
use TGbotPHP\Utilities\Formatter;

$token = Value::env('TELEGRAM_BOT_TOKEN');
if ($token === null) {
    fwrite(STDERR, "TELEGRAM_BOT_TOKEN is not set. Create a bot with @BotFather (/newbot) and export the token.\n");
    exit(1);
}

$bot = new Bot(new Config(token: $token));

// The fallback route receives every text message no other route handled.
// Messages use HTML formatting by default: escape what users write.
$bot->fallback(function (stdClass $message, Bot $bot): void {
    $text = Value::string(Value::path($message, 'text'));

    if ($text !== '') {
        $bot->reply($message, Formatter::escape($text));
    }
});

$bot->onError(function (Throwable $e): void {
    fwrite(STDERR, '[error] ' . $e->getMessage() . PHP_EOL);
});

// Stop cleanly on Ctrl+C when the pcntl extension is available
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, fn() => $bot->stop());
    pcntl_signal(SIGTERM, fn() => $bot->stop());
}

echo "Echo bot running... press Ctrl+C to stop\n";
$bot->poll();
