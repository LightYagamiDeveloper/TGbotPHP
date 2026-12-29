---
repo: LightYagamiDeveloper/TGbotPHP
tags: [roadmap]
---
# Roadmap

## Obiettivo

Libreria PHP per la Telegram Bot API, con routing, middleware e
conversazioni per costruire bot.

## Fatto recente

- Copertura della Telegram Bot API 10.5 con 194 metodi e wrapper dedicati,
  test di conformità inclusi.
- Suite PHPUnit con 599 test e 1997 asserzioni, tutti superati (4 test
  saltati in ambienti senza estensioni opzionali); PHPStan livello 10 con
  `phpstan-strict-rules` e `phpstan-phpunit` a zero errori; `composer audit`
  senza vulnerabilità.
- Protezioni verificate nel codice: secret token del webhook obbligatorio e
  confronto a tempo costante, validazione del token e URL API solo HTTPS,
  verifica TLS e nessun redirect in `CurlTransport`, file locali solo con
  `InputFile`, controllo IP dei webhook, verifica HMAC/Ed25519 dei Mini App,
  redazione dei segreti nei log, rate limiting per utente e configurazione
  immutabile.

## In corso

- PR #95 aperta: compatibilità PHP 8.6 (target PHPStan e documentazione).
- Riscrittura dei sorgenti PHP con validazione esplicita degli input, errori
  tipizzati e nessuna soppressione.

## Prossimi passi

1. Completare la riscrittura dei sorgenti PHP con validazione esplicita degli
   input, errori tipizzati e nessuna soppressione.
2. Aggiungere header HTTP sicuri (CSP, HSTS, `X-Content-Type-Options`,
   `X-Frame-Options`, `Referrer-Policy`) negli esempi di deployment e nel
   manifest Kubernetes.
3. Eliminare i 4 test saltati rendendo disponibili le estensioni opzionali
   nell'ambiente CI.
4. Documentare le migrazioni alle nuove major delle dipendenze di sviluppo
   nel `CHANGELOG.md`.
5. Valutare un adapter di cache Redis/DB.
6. Major arretrate: PHP 8.6 è ora la linea corrente; da definire con un
   controllo aggiornato di Composer.

## Problemi noti

- 4 test saltati senza le estensioni opzionali.
- GitLab del progetto inaccessibile (piano di manutenzione del 22/12).

## Blocchi

- Token e accesso a GitLab.
- Estensioni PHP opzionali nell'ambiente CI.
- Decisione di Light su cache Redis/DB.

## Obiettivi di qualità

- 0 errori e 0 warning in PHPUnit, PHPStan e nelle analisi di sicurezza.
- `composer.lock` con checksum e zero dipendenze vulnerabili o deprecate.
- GitHub Action pinnate a SHA-256, aggiornate con Dependabot.
- Documentazione (`docs/` e `wiki/`) allineata alle API effettive, verificata
  da `DocumentationTest`.
