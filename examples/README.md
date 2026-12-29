# Examples

Runnable examples for this library. All of them read the bot token from the
`TELEGRAM_BOT_TOKEN` environment variable (the same name as in
[`.env.example`](../.env.example)); the library does not read `.env` files by
itself, so export the variable in your shell or process manager.

## Try it with a real bot

1. Create your own bot: open [@BotFather](https://t.me/botfather) in Telegram,
   send `/newbot`, choose a name and a username ending in `bot`, then copy the
   token (`123456789:AA...`). Anyone with the token controls the bot: never
   commit it or paste it into public code.
2. Export it in your shell:
    - Linux/macOS: `export TELEGRAM_BOT_TOKEN='123456789:AA...'`
    - PowerShell: `$env:TELEGRAM_BOT_TOKEN = '123456789:AA...'`
3. Run an example:

```bash
php examples/echobot.php   # the smallest useful bot: it repeats your text
php examples/polling.php   # commands, deep links, keyboards, pagination, dice
```

Open your bot in Telegram and send it a message.

Long polling does not work while a webhook is set: remove one with
`vendor/bin/tgbot webhook:delete`.

## What each example shows

| File | Description |
| ---- | ----------- |
| `echobot.php` | Echo bot: answers every text message with the same text |
| `polling.php` | Long polling with commands, deep-link payload, inline keyboards, pagination and dice |
| `webhook.php` | The same style of bot behind a webhook, with conversations, rate limiting and update deduplication. Needs `TELEGRAM_SECRET_TOKEN` and a public HTTPS URL |

More complete bots (feedback form, group moderation, inline search, Stars,
streaming answers) are in [`wiki/Examples.md`](../wiki/Examples.md).
