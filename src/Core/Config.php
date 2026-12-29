<?php

declare(strict_types=1);

namespace TGbotPHP\Core;

use InvalidArgumentException;
use TGbotPHP\Support\Value;

/**
 * Validated, immutable configuration for a bot instance.
 *
 * All properties are readonly: the with*() methods return a modified clone,
 * so a Config can be shared safely between components.
 */
readonly class Config
{
    /** Public Bot API server; local servers can be selected with $apiBaseUrl */
    public const string DEFAULT_API_URL = 'https://api.telegram.org';

    /**
     * Defaults of the options that used to be constructor parameters.
     *
     * @var array{
     *     allowUnauthenticatedWebhook: bool,
     *     maxWebhookBodyBytes: int,
     *     acknowledgeHandlerErrors: bool,
     *     localFileRoot: null
     * }
     */
    private const array LEGACY_DEFAULTS = [
        'allowUnauthenticatedWebhook' => false,
        'maxWebhookBodyBytes' => 1024 * 1024,
        'acknowledgeHandlerErrors' => true,
        'localFileRoot' => null,
    ];

    /** Bot token issued by @BotFather, in the "<bot id>:<secret>" format */
    public string $token;

    /** Webhook secret token, or false when no secret is configured */
    public string|false $secretToken;

    /**
     * Accept webhook requests that do not present a secret token.
     *
     * The default is false: handle() answers 403 until a secret is configured.
     */
    public bool $allowUnauthenticatedWebhook;

    /** Base URL of the Bot API server; change it to use a local Bot API server */
    public string $apiBaseUrl;

    /** Require an HTTPS API base URL; disable only for a local server */
    public bool $enforceHttps;

    /** Request timeout in seconds; long polling adds its own timeout on top */
    public int $timeout;

    /** Retry behaviour for flood control and transient failures */
    public RetryPolicy $retry;

    /** Whether every request and response is logged */
    public bool $debug;

    /** Debug log file, or false for the PHP error log */
    public string|false $debugFile;

    /** Largest webhook body accepted, in bytes. Larger bodies get HTTP 413 */
    public int $maxWebhookBodyBytes;

    /**
     * When true, a handler exception still gets HTTP 200 so Telegram does not
     * redeliver the update forever. Set false to answer 500 and let Telegram retry.
     */
    public bool $acknowledgeHandlerErrors;

    /**
     * Directory a local Bot API server may read files from. Null refuses every
     * absolute file_path, including when apiBaseUrl is not the public API.
     */
    public ?string $localFileRoot;

    /**
     * Require webhook requests to come from Telegram's published IP ranges.
     *
     * The default is false: requests are authorised by the secret token alone.
     * When on, handle() answers 403 unless REMOTE_ADDR is inside the ranges
     * Telegram publishes (see WebhookValidator::telegramIpRanges()).
     */
    public bool $verifyTelegramIp;

    /**
     * @param string $token Bot token in the "<bot id>:<secret>" format
     * @param string|false $secretToken Webhook secret token (16-256 characters: A-Z a-z 0-9 _ -).
     *                                  Required for webhooks unless withUnauthenticatedWebhook() is used
     * @param string $apiBaseUrl Base URL of the Bot API server, without a trailing slash
     * @param bool $enforceHttps Reject plain HTTP base URLs
     * @param int $timeout Request timeout in seconds, at least one
     * @param RetryPolicy $retry Retry behaviour for failed requests
     * @param bool|string $debug true logs to the PHP error log, a string logs to that file
     * @param mixed ...$legacy Deprecated: allowUnauthenticatedWebhook, maxWebhookBodyBytes,
     *                         acknowledgeHandlerErrors and localFileRoot, by name or in that order.
     *                         Use the with*() methods instead
     *
     * @throws InvalidArgumentException When the token, secret or base URL is invalid
     */
    public function __construct(
        string $token,
        string|false $secretToken = false,
        string $apiBaseUrl = self::DEFAULT_API_URL,
        bool $enforceHttps = true,
        int $timeout = 10,
        RetryPolicy $retry = new RetryPolicy(),
        bool|string $debug = false,
        mixed ...$legacy,
    ) {
        self::validate($token, $secretToken, $apiBaseUrl, $enforceHttps);

        $extra = self::legacyOptions($legacy);

        $this->token = $token;
        $this->secretToken = $secretToken;
        $this->allowUnauthenticatedWebhook = $extra['allowUnauthenticatedWebhook'];
        $this->apiBaseUrl = rtrim($apiBaseUrl, '/');
        $this->enforceHttps = $enforceHttps;
        $this->timeout = max(1, $timeout);
        $this->retry = $retry;
        $this->debug = $debug !== false && $debug !== '';
        $this->debugFile = is_string($debug) && $debug !== '' ? $debug : false;
        $this->maxWebhookBodyBytes = $extra['maxWebhookBodyBytes'];
        $this->acknowledgeHandlerErrors = $extra['acknowledgeHandlerErrors'];
        $this->localFileRoot = $extra['localFileRoot'];
        $this->verifyTelegramIp = false;
    }

    /**
     * Ensure the base URL is an HTTP(S) URL without credentials or control
     * characters, and that it uses HTTPS when validation is enabled.
     *
     * @throws InvalidArgumentException When the URL is not acceptable
     */
    private static function validateUrl(string $apiBaseUrl, bool $enforceHttps): void
    {
        if (!self::isHttpUrl($apiBaseUrl)) {
            throw new InvalidArgumentException('API base URL must be an HTTP(S) URL without credentials');
        }

        if ($enforceHttps && parse_url($apiBaseUrl, PHP_URL_SCHEME) !== 'https') {
            throw new InvalidArgumentException(
                'API base URL must use HTTPS (disable enforceHttps for a local server)',
            );
        }
    }

    /**
     * Whether the string is an HTTP(S) URL with a host, no embedded
     * credentials and no characters that could forge log entries or headers.
     */
    private static function isHttpUrl(string $url): bool
    {
        $parts = parse_url($url);

        return $parts !== false
            && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && self::hasHost($parts)
            && array_intersect_key($parts, ['user' => 1, 'pass' => 1]) === []
            && preg_match('/[\x00-\x20\x7F]/', $url) !== 1;
    }

    /**
     * @param array<string, int|string> $parts Components returned by parse_url()
     */
    private static function hasHost(array $parts): bool
    {
        return isset($parts['host']) && $parts['host'] !== '';
    }

    /**
     * Validate the three values that can make a bot unusable or leak its
     * credentials before any configuration object is created.
     *
     * @throws InvalidArgumentException When a value is invalid
     */
    private static function validate(
        string $token,
        string|false $secretToken,
        string $apiBaseUrl,
        bool $enforceHttps,
    ): void {
        if (!self::isValidToken($token)) {
            throw new InvalidArgumentException('Invalid Telegram bot token');
        }

        self::validateUrl($apiBaseUrl, $enforceHttps);

        if ($secretToken !== false && preg_match('/^[\w-]{16,256}\z/', $secretToken) !== 1) {
            throw new InvalidArgumentException('Secret token must be 16-256 characters: A-Z, a-z, 0-9, _ and -');
        }
    }

    /**
     * Normalise the deprecated constructor options, warning only when at
     * least one was supplied.
     *
     * @param array<int|string, mixed> $given Deprecated options by name or position
     * @return array{
     *     allowUnauthenticatedWebhook: bool,
     *     maxWebhookBodyBytes: int,
     *     acknowledgeHandlerErrors: bool,
     *     localFileRoot: ?string
     * }
     *
     * @throws InvalidArgumentException When an option or its value is invalid
     */
    private static function legacyOptions(array $given): array
    {
        $options = self::LEGACY_DEFAULTS;

        if ($given === []) {
            return $options;
        }

        self::warnDeprecated();

        $names = array_keys($options);

        foreach ($given as $key => $value) {
            $options[self::legacyName($key, $names)] = $value;
        }

        return [
            'allowUnauthenticatedWebhook' => (bool) $options['allowUnauthenticatedWebhook'],
            'maxWebhookBodyBytes' => self::checkedLimit(Value::int($options['maxWebhookBodyBytes'])),
            'acknowledgeHandlerErrors' => (bool) $options['acknowledgeHandlerErrors'],
            'localFileRoot' => is_string($options['localFileRoot'])
                ? self::resolvedRoot($options['localFileRoot'])
                : null,
        ];
    }

    /** Tell callers which with*() methods replace the deprecated options. */
    private static function warnDeprecated(): void
    {
        trigger_error(
            'Passing webhook and local-file options to Config::__construct() is deprecated; '
            . 'use withUnauthenticatedWebhook(), withWebhookBodyLimit(), withHandlerErrorsAcknowledged() '
            . 'and withLocalFileRoot()',
            E_USER_DEPRECATED,
        );
    }

    /**
     * Resolve a positional option to its name and reject unknown options.
     *
     * @param string[] $names Option names in their legacy positional order
     *
     * @throws InvalidArgumentException When the name or position is unknown
     */
    private static function legacyName(int|string $key, array $names): string
    {
        $name = is_int($key) ? ($names[$key] ?? '') : $key;

        return in_array($name, $names, true) ? $name : throw new InvalidArgumentException('Unknown Config option');
    }

    /**
     * @throws InvalidArgumentException When the limit is not positive
     */
    private static function checkedLimit(int $bytes): int
    {
        if ($bytes < 1) {
            throw new InvalidArgumentException('Webhook body limit must be a positive number of bytes');
        }

        return $bytes;
    }

    /**
     * Resolve a trusted local file root to its canonical path.
     *
     * @throws InvalidArgumentException When the directory does not exist
     */
    private static function resolvedRoot(string $directory): string
    {
        $realRoot = realpath($directory);

        if ($realRoot === false || !is_dir($realRoot)) {
            throw new InvalidArgumentException('Local file root must be an existing directory');
        }

        return $realRoot;
    }

    /**
     * Accept webhook requests that do not present a secret token. Long polling does not use it.
     * The default is false; a configured secret token is still required when this is on.
     */
    public function withUnauthenticatedWebhook(bool $allow = true): static
    {
        return clone($this, ['allowUnauthenticatedWebhook' => $allow]);
    }

    /**
     * Largest accepted webhook body, in bytes.
     *
     * @throws InvalidArgumentException When the limit is not positive
     */
    public function withWebhookBodyLimit(int $bytes): static
    {
        return clone($this, ['maxWebhookBodyBytes' => self::checkedLimit($bytes)]);
    }

    /**
     * Answer 200 when a handler throws (default). False answers 500 so Telegram retries.
     */
    public function withHandlerErrorsAcknowledged(bool $acknowledge = true): static
    {
        return clone($this, ['acknowledgeHandlerErrors' => $acknowledge]);
    }

    /**
     * Existing directory trusted for absolute paths returned by a local Bot API server.
     *
     * @throws InvalidArgumentException When the directory does not exist
     */
    public function withLocalFileRoot(string $directory): static
    {
        return clone($this, ['localFileRoot' => self::resolvedRoot($directory)]);
    }

    /**
     * Require webhook requests to come from Telegram's published IP ranges.
     *
     * The default is false. The check uses REMOTE_ADDR, so it only holds when
     * the web server, or a trusted proxy in front of it, reports the real peer
     * address; a request without REMOTE_ADDR is refused.
     */
    public function withTelegramIpVerification(bool $verify = true): static
    {
        return clone($this, ['verifyTelegramIp' => $verify]);
    }

    /**
     * Check a token has the "<bot id>:<secret>" shape issued by @BotFather.
     *
     * The whole token must be at least ten characters and must not contain
     * whitespace or path separators that could alter a request URL.
     */
    public static function isValidToken(string $token): bool
    {
        return strlen($token) >= 10 && preg_match('/^\d+:[\w-]+\z/', $token) === 1;
    }

    /** The configured bot token. */
    public function getToken(): string
    {
        return $this->token;
    }

    /** Numeric bot id: the part of the token before the colon. */
    public function getBotId(): int
    {
        return (int) strstr($this->token, ':', true);
    }
}
