---
title: "FAQ"
description: "System requirements, tests, static analysis and token redaction in the logs."
---

<!-- markdownlint-disable-next-line MD025 -->
# Domande frequenti

Per le domande più comuni sul progetto consulta la [FAQ del sito](wiki/FAQ.md).

## Quali sono i requisiti di sistema?

- PHP 8.6 o successivo.
- Estensioni PHP: `curl`, `json`. `sodium` è opzionale e serve a verificare la
  firma dei Mini App senza token.

## Come si eseguono i test e l'analisi statica?

```bash
composer test      # Esegue PHPUnit
composer phpstan   # Esegue analisi statica livello 10
composer check     # Esegue entrambi
```

Lo stile del codice è verificato con PHP-CS-Fixer (PER-CS 2.0):
`php-cs-fixer check --diff`.

## Come vengono protetti i token nei log?

La libreria include la classe `LogRedactor` che anonimizza automaticamente i
token Telegram e i dati sensibili prima di qualsiasi output.
