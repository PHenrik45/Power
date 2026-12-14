# Power – dashboard til Vølund S735-7

Henter data fra varmepumpen via **myUplink API**, gemmer dem i MySQL og viser
temperaturer, energi/effekt, drift & alarmer og ventilation med grafer.

## Filer

| Fil | Formål |
|---|---|
| `index.php` | Dashboard (oversigt + "Alle parametre") |
| `api.php` | JSON til graferne |
| `collect.php` | Henter data fra myUplink → databasen (køres af cron) |
| `lib/` | Fælles kode (DB, myUplink-klient) – blokeret for web via `.htaccess` |
| `assets/` | CSS, JS og Chart.js (lokalt, ingen CDN) |
| `config.example.php` | Skabelon til `config.php` (som **ikke** ligger i git) |

## Opsætning

1. **myUplink-app:** Log ind på <https://dev.myuplink.com> med den konto, pumpen
   er registreret på → *Applications* → opret en app (callback URL er ligegyldig,
   fx `https://localhost`). Notér *Client Identifier* og *Client Secret*.
2. **config.php:** Udvid den eksisterende `config.php` på webhotellet med
   sektionerne `tables` (inkl. `Prices`), `elpris`, `Tokens` (Client Identifier/Secret i `myuplinkIdentifier`/`myuplinkSecret`), evt. `myuplink`, `cron_key`, `raa_dage`, `adgang` og
   `visning` fra `config.example.php`. Siden opretter **aldrig** selv tabeller: opret dem med
   `schema.sql` (ret navnene, så de matcher `'tables'`). Mangler en tabel, siger siden hvilken.
   Databasebrugeren skal kun have SELECT, INSERT, UPDATE og DELETE.
3. **Cron:** Kør `collect.php` hvert 5.–10. minut, enten
   - på webhotellet: `php ~/public_html/Web/Power/collect.php`, eller
   - via URL: `https://<domæne>/Web/Power/collect.php?key=<cron_key>`
4. Åbn siden. Under **Alle parametre** ses alle værdier fra pumpen med id.
   Er den automatiske sortering i sektioner ikke god, så angiv selv id'erne
   under `'visning'` i `config.php`.

## Data

- `vp_points` – seneste værdi af hvert parameter
- `vp_readings` – rå målinger (slettes efter `raa_dage`, standard 35)
- `vp_hourly` – timegennemsnit/min/max, gemmes permanent (bruges til 30 dage/1 år)
- `vp_alarms` – alarmer; nye alarmer sendes på mail hvis `mail.aktiv` er `true`
- `vp_prices` – elpris pr. time: spot + nettarif + Energinets tariffer + elafgift + tillæg (+ moms)

## Elpris

Siden **Elpris** sammenholder varmepumpens forbrug med den samlede elpris pr. time,
og summerer pr. time, dag, uge og måned. Priser og tariffer hentes gratis fra
Energi Data Service (`DayAheadPrices` + `DatahubPricelist`) af `collect.php`, højst én gang i timen.
Indstilles under `'elpris'` i `config.php` (prisområde, netselskab, leverandørtillæg,
og evt. `forbrug_id` = pumpens kWh-forbrugstæller).

Parametre med enheden kWh vises desuden som døgnforbrug (søjlediagram).

## Deploy

Push til `main` uploader filerne via FTPS til `public_html/Web/Power/`
(se `.github/workflows/deploy.yml`). `config.php` uploades aldrig.

## Nøgletal

Øverst på oversigten. Vælg parametre og beregnede tal (eltilskud, COP, forbrug/produktion,
pris – alle for seneste døgn) samt rækkefølge under **Alle parametre → Nøgletal på oversigten**.
Valget gemmes i databasen (Meta-tabellen, nøgle `noegletal_valg`). Er der ikke gemt noget,
vises et standardvalg. `'noegletal'` i `config.php` bruges kun til at vælge, hvilke parametre
der ligger bag de beregnede tal (fx eltilskud).


## Afrimninger

Under **Drift** vises antal afrimninger pr. døgn (seneste 30 døgn), og "Afrimninger seneste døgn"
kan vælges som nøgletal. Kilden findes automatisk, i denne rækkefølge: en tæller for antal
afrimninger, en driftstilstand med værdien "Afrimning", en status-parameter for afrimning,
"tid siden afrimning" (hver nulstilling tælles) eller info-meddelelser "Afrimning" fra myUplink.
Den anvendte kilde står under grafen. Vælg selv med `'afrimning_id'` og evt. `'afrimning_vaerdi'`
(teksten for afrimning i en driftstilstand, fx `'Afrimning'`; store/små bogstaver er ligegyldige)
under `'noegletal'` i `config.php`. Data hentes hvert 10. minut, så meget
korte afrimninger kan blive overset, hvis kilden er en status og ikke en tæller.

Parametre der kun har en tekstværdi (fx en status "Afrimer") får automatisk faste talkoder, så de
logges og kan vises over tid. Koblingen kode → tekst gemmes i Meta-tabellen (`tekst:<id>`).
Historikken starter, første gang collect.php ser parameteren efter denne ændring.

### Hurtig opsamling (anbefales til afrimninger)

En afrimning varer ofte kortere end de 10 minutter mellem de almindelige kørsler og bliver så
overset. Opret et ekstra cron-job i cPanel, der kører **hvert minut** (`* * * * *`):

    php /home/<bruger>/public_html/Web/Power/collect.php hurtig

(eller URL: `collect.php?key=<cron_key>&hurtig=1`). Det henter kun afrimningens parameter
(+ evt. `'hurtig_ids' => '1965,1959'` i config.php) og gemmer kun, når værdien skifter.
Det almindelige cron-job hvert 10. minut skal stadig køre.

## Energilog

Menupunktet **Energilog** viser de samme tal som energiloggen i appen: forbrug nu (kW) og
forbrug/produktion i dag, denne uge, denne måned, i år og i alt – plus COP og pris for el.
Tallene er tællernes værdi nu minus værdien før periodens start. Er der ikke målt før periodens
start, regnes fra 0 (som appen gør for en ny varmepumpe), markeret med *. Effekten kan vælges med
`'effekt_id'` under `'noegletal'` i `config.php`.

## Internt tilskud

Beregnet nøgletal **"Internt tilskud seneste døgn"**: effekten af det interne tilskud (fx
"Effekt internt tilskud", kW) lagt sammen over tid til kWh. Hver måling gælder frem til den næste
(huller over 30 min tælles ikke med). Klik på feltet for kWh pr. time/døgn/uge.
Vælg parameteren med `'internt_tilskud_id'` under `'noegletal'` i `config.php`.

## Varmekreds

Menupunktet **Varmekreds** hjælper med at opdage en tilstoppet varmekreds: en kurve for
cirkulationspumpen GP1 (50 % og derunder er normalt, over 70 % unormalt) og en graf, der skifter mellem
BT12 − BT3 (under 2 °C er unormalt) og de to temperaturer. Parametrene findes efter navn og kan
vælges med `'gp1_id'`, `'bt12_id'` og `'bt3_id'` i `config.php`.

