---
title: "Changelog"
description: "The changes of every release, with the migration notes."
icon: clock-rotate-left
---

The complete history, with migration notes, is in
[CHANGELOG.md](https://github.com/LightYagamiDeveloper/TGbotPHP/blob/main/CHANGELOG.md).
Releases are published on the [releases
page](https://github.com/LightYagamiDeveloper/TGbotPHP/releases).

## Unreleased

- **Telegram Bot API 10.5**: 194 methods and 29 update types, including HTML
  Widgets (`sendWidget`, `answerWidgetQuery`, `editMessageWidgetData`,
  `editSharedWidgetData`) and new business account gifts and chat share backdrop
  methods. Added `setMySettings()` for the bot settings.
- **10.5 changes**: the `chat_id` of the `send*` methods accepts `null` for
  ephemeral replies (`ephemeral_message_parameters`);
  `stopMessageLiveLocation()` returns the edited message or `true`;
  `getChatShareThemeBackdrops()` returns an object with a `backdrops` list;
  `getMe()` returns `BotFullInfo`.
- **Hardening**: CRLF log sanitization in webhook and long polling runners
  (`LogRedactor::safeExceptionMessage`); Windows NTFS path resolution and
  permission compatibility fixes.
- **PHP 8.6** or later. PHP 8.5 is no longer supported.
- **Security**: `handle()` answers 403 unless a webhook secret is configured
  (`TELEGRAM_SECRET_TOKEN`, `openssl rand -hex 32`). Call
  `Config::withUnauthenticatedWebhook()` to keep the previous behavior. See
[CHANGELOG.md](https://github.com/LightYagamiDeveloper/TGbotPHP/blob/main/CHANGELOG.md).

## 3.0.0

- **PHP 8.4** or later (current releases require PHP 8.6; see Unreleased).
- **All of Bot API 10.3**: 185 methods and 27 update types, checked against the
  official documentation.
- **Fixed**: methods returning `True` or integers threw a `TypeError`; uploads
  were broken; commands did not match; Telegram's error descriptions were lost;
  `answerCallbackQuery` was missing; numeric callback data broke routing;
  concurrent webhook requests lost conversation data; `reply()` failed in
  business chats and channel direct messages.
- **New**: webhook handling with secret token and long polling with backoff;
  routing for text patterns, callbacks, inline queries and any update type;
  conversations; middleware that can wrap handlers; `InputFile`; streamed
  downloads; `BotTester` for testing bots offline; Ed25519 validation of Mini
  App data; the `tgbot` CLI commands.
- **Quality**: PHPStan level 10 with strict rules, 100% line coverage,
  end-to-end tests against the real API. Current CI runs on PHP 8.6.
- **Breaking changes**: see [Upgrading from 2.x](Upgrading-from-2.x).

## 2.0.0

Rewrote the single-file `botTG` class as a Composer package, with one trait per
API area. Many methods did not work: upgrade to 3.0.

## 1.0.0

The original single-file `botTG` class.
