# TGbotPHP

Libreria PHP per la [Telegram Bot API](https://core.telegram.org/bots/api),
con routing, middleware e conversazioni per costruire
bot.

[![Tests](https://github.com/LightYagamiDeveloper/TGbotPHP/actions/workflows/tests.yml/badge.svg)](https://github.com/LightYagamiDeveloper/TGbotPHP/actions/workflows/tests.yml)
[![Code Analysis](https://github.com/LightYagamiDeveloper/TGbotPHP/actions/workflows/analysis.yml/badge.svg)](https://github.com/LightYagamiDeveloper/TGbotPHP/actions/workflows/analysis.yml)
[![PHP](https://img.shields.io/badge/PHP-8.6%2B-777bb4)](https://www.php.net/)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%2010-brightgreen)](https://phpstan.org/)
[![Telegram Bot API](https://img.shields.io/badge/Bot%20API-10.5-2CA5E0?logo=telegram)](https://core.telegram.org/bots/api)
[![License: Apache-2.0](https://img.shields.io/badge/License-Apache--2.0-blue)](LICENSE)

Fork di [OpenTelegramFiles/TGbotPHP](https://github.com/OpenTelegramFiles/TGbotPHP):
il progetto originale resta dell'autore upstream e dei suoi contributori. Questo
fork è mantenuto da Light Yagami e aggiunge le modifiche locali.

## Stato

Manutenuto da Light Yagami ([@LightYagamiDeveloper](https://github.com/LightYagamiDeveloper)).
Il pacchetto non è ancora pubblicato su Packagist: si installa dal repository
VCS (vedi sotto).

## Requisiti

- PHP 8.6 o successivo, con estensioni `curl` e `json`.
- Un endpoint HTTPS solo se si ricevono aggiornamenti tramite webhook.
- Dipendenza runtime: `symfony/process` (esecuzione sicura di processi).

## Installazione

Il pacchetto non è ancora pubblicato su Packagist: va aggiunto il repository VCS.

```bash
composer config repositories.tgbotphp vcs https://github.com/LightYagamiDeveloper/TGbotPHP
composer require lightyagamideveloper/tgbotphp:dev-main
```

In alternativa, da una copia locale del repository:

```bash
composer config repositories.tgbotphp path /percorso/TGbotPHP
composer require lightyagamideveloper/tgbotphp:@dev
```

## Uso rapido

```php
use TGbotPHP\Framework\Bot;

$bot = new Bot(getenv('TELEGRAM_BOT_TOKEN'));
$bot->command('start', fn ($message, $bot) => $bot->sendMessage(
    chatId: $message->chat->id,
    text: 'Ciao!',
));
$bot->poll();
```

Per i webhook passa un `TGbotPHP\Core\Config` con il secret letto da
`TELEGRAM_SECRET_TOKEN` e chiama `handle()`; senza secret `handle()` risponde
403. Per i test usa `BotTester` e `FakeTransport`. La documentazione completa
è in [`docs/`](docs/README.md) e nel [`wiki/`](wiki/Home.md).

## Sicurezza

- Token e secret webhook validati; il secret è obbligatorio per impostazione predefinita.
- Firma HMAC e firma Ed25519 dei Mini App verificati con confronto a tempo costante.
- Limiti di dimensione del body, timeout HTTP, rate limiting per utente.
- Log strutturati con redazione automatica dei segreti e prevenzione del log injection.
- Nessuna deserializzazione di oggetti dalla cache, nessun redirect HTTP, TLS verificato.

Per le segnalazioni vedi [SECURITY.md](SECURITY.md).

## Verifiche

```bash
composer install
composer check
php -l src/Core/Config.php
composer audit
```

`composer check` esegue PHPUnit e PHPStan livello 10: entrambi devono terminare
senza errori e senza warning.

## Licenza

Apache License 2.0. Vedi [LICENSE](LICENSE) e [NOTICE.md](NOTICE.md).

## Altri documenti

[ROADMAP.md](ROADMAP.md), [CONTRIBUTING.md](CONTRIBUTING.md),
[CHANGELOG.md](CHANGELOG.md), [SPEC.md](SPEC.md),
[ARCHITECTURE.md](ARCHITECTURE.md),
[FAQ.md](FAQ.md), [SUPPORT.md](SUPPORT.md),
[CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md), [CITATION.cff](CITATION.cff).
