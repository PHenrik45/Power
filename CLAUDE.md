# Instruktioner til Claude

- Når en ændring er færdig og pushet til arbejdsbranchen: opret automatisk en pull request til `main` og merge den (squash) uden at spørge først.
- Push til `main` deployer via FTPS til `public_html/Web/Power/` (se `.github/workflows/deploy.yml`).
- `config.php` ligger kun på webhotellet og må aldrig committes. Tabelnavne hentes via synonymerne i `'tables'` (`Points`, `Readings`, `Hourly`, `Alarms`, `Meta`, `Prices`) med `t('Synonym')`; `cron_key`, `myuplinkIdentifier` og `myuplinkSecret` findes med `cfg_find()` i enhver sektion (på serveren ligger de under `'Token'`).
