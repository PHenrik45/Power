# Power – dashboard til Vølund S735-7

Henter data fra varmepumpen via **myUplink API**, gemmer dem i MySQL og viser
temperaturer, energi/effekt, drift & alarmer og ventilation med grafer.

## Filer

| Fil | Formål |
|---|---|
| `index.php` | Dashboard (oversigt, temperaturer, ventilation, energilog, varmekreds, elpris, alle parametre, indstillinger) |
| `api.php` | JSON til graferne |
| `dashboard.php` | Fliser til det fælles dashboard (`Web/admin/dashboard.php`): nøgletal, elpris i dag og alarmer. Kræver adgang; viser brugerens eget nummer |
| `collect.php` | Henter data fra myUplink → databasen for alle forbundne numre (kun cron, 404 via web) |
| `myuplink.php` | Forbinder et nummer med brugerens egen myUplink-konto (OAuth) |
| `lib/` | Fælles kode (DB, adgang, myUplink-klient) – giver 404 ved direkte kald |
| `assets/` | CSS, JS og Chart.js (lokalt, ingen CDN) |
| `config.example.php` | Skabelon til `config.php` (som **ikke** ligger i git) |

## Opsætning

1. **myUplink-app:** Log ind på <https://dev.myuplink.com> → *Applications* → opret en app.
   *Callback URL* skal være `https://maybe.dk/Web/Power/myuplink.php` (præcis sådan).
   Notér *Client Identifier* og *Client Secret*.
2. **config.php:** Udvid `config.php` på webhotellet med sektionerne fra `config.example.php`:
   `tables`, `elpris`, `Token` (`myuplinkIdentifier`/`myuplinkSecret`), `ejer_nummer`, evt. `myuplink`,
   `raa_dage` og `visning`. Siden opretter **aldrig** selv tabeller: opret dem med `schema.sql`
   (ret navnene, så de matcher `'tables'`). Mangler en tabel eller kolonnen `nummer`, siger siden hvilken.
   Databasebrugeren skal kun have SELECT, INSERT, UPDATE og DELETE.
3. **Cron** (cPanel → Cron Jobs) hvert 10. minut: `php ~/public_html/Web/Power/collect.php`
   (collect.php kan ikke kaldes via URL).
4. Åbn siden. Under **Alle parametre** ses alle værdier fra pumpen med id.

## Brugere og adgang

**Adgang kræves overalt:** Siderne og `api.php` bruger `adgang_kraev()`. En ukendt enhed sendes til
tilmeldingen, og en tilmeldt enhed uden adgang til projektet får adgangssystemets 403-side. Der er ingen
offentlig visning. En tilmeldt bruger (ikke admin) ser kun data, når brugerens nummer er forbundet med myUplink.

**Delingslink:** Under Indstillinger kan en bruger med data lave et link (`?del=…`), der viser brugerens
nummer i 30 minutter for en, der ikke er tilmeldt – kun til læsning. Modtageren kan som brugeren selv vælge de andre
aktive husstande ("Vis data fra") og sammenligne; den delende husstands indstillinger bruges, og gulvvarme vises kun for den delende husstand.
Meta gemmer kun nøglens SHA-256 og udløbstiden under nummeret; "Stop deling nu" sletter alle aktive links.

**Dataudtræk (CSV):** `api.php?mode=csv&dage=30` giver time for time for alle husstande, man kan se (el, varme,
COP – også opdelt på varme og varmtvand pr. time og løbende for dagen –, kompressor, driftsprioritering, temperaturer, GP1, flow, gradminutter, ventilation, rumføler BT50 og – kun for egen
husstand – rumtemperatur, setpunkt og varme-% pr. gulvvarmerum i kolonnerne `rum_<rum>_…` – se `lib/Eksport.php`).
Med `&del=…` – eller den korte form `api.php?csv=<nøgle>` (30 dage, uden `&`) – kan det hentes uden login, så en AI selv kan hente filen. Gulvvarmen følger samme regel som siden: kun husstandens egne rum.

Med adgang gælder: **alt skrives kun for brugerens eget nummer** (én husstand/varmepumpe pr. nummer).

**Vis data fra en anden husstand:** Øverst på datasiderne kan man vælge en anden aktiv husstand
(`?hus=N`, gemt i sessionen og kontrolleret mod listen over aktive husstande hver gang). Data hentes så
fra den husstand (`Nummer::get()`), mens indstillinger, parametervalg og nøgletal altid er brugerens egne
(`Nummer::egen()`) og kun kan ændres af husstanden selv. Indstillinger og Administration viser altid eget
nummer. Gulvvarme er privat og vises kun for husstanden selv og via husstandens egne delingslinks (ikke for andre husstande eller admin).
Første gang et nummer bruges, kopieres ejerens indstillinger (undtagen alarmmail) og nøgletal som udgangspunkt (`profil_opret()`); derefter er de uafhængige.
Brugere, hvis egen pumpe ikke er forbundet, ser ingen data – heller ikke andres. Admin uden eget
nummer vælger husstanden i listen.

**Menu:** Den fælles menu fra adgangssystemet (`adgang_dropdown()`) står øverst til højre på alle sider:
hvem der er logget ind, valg af nummer, projekter, Admin og Enhed. Ukendte enheder ser ingen menu.
Projektet bestemmer kun ikonet og placeringen (`.projekt-menu` i `assets/style.css`).

**Giv en bruger adgang:** admin-siden → projektet → fanen **Adgang** → vælg bruger og nummer.

Menunavnet sættes i admin under projektets **Indstillinger → Beskrivelse**.

**Forbind varmepumpen:** brugeren åbner **Indstillinger** → *Forbind med myUplink*, logger ind hos
myUplink og giver siden læseadgang (READSYSTEM). Siden gemmer kun et krypteret refresh-token –
aldrig brugerens kodeord – og henter derefter data automatisk hvert 10. minut. Forbindelsen kan
fjernes på siden (eller på myuplink.com). Ejerens nummer (`ejer_nummer`) bruger appens egen konto,
hvis det ikke er forbundet.

**Personlige indstillinger** (prisområde, netselskab, tillæg, alarm-mail og parameter-id'er) sættes
under **Indstillinger** og gælder kun for det nummer. Tomme felter = find automatisk / standard fra
`config.php` (parameter-id'er fra `config.php` gælder kun for `ejer_nummer`).

## Data

- `vp_points` – seneste værdi af hvert parameter
- `vp_readings` – rå målinger (slettes efter `raa_dage`, standard 180)
- `vp_hourly` – timegennemsnit/min/max, gemmes permanent (bruges til 30 dage/1 år)
- `vp_alarms` – alarmer; nye alarmer mailes til adressen under Indstillinger (ejeren: også `mail.til`, hvis `mail.aktiv`)
- Alle tabeller har kolonnen `nummer`. Fælles cache (tariffer) ligger på nummer 0.
- `vp_prices` – elpris pr. time: spot + nettarif + Energinets tariffer + elafgift + tillæg (+ moms)

## Elpris

Siden **Elpris** sammenholder varmepumpens forbrug med den samlede elpris pr. time,
og summerer pr. time, dag, uge og måned. Priser og tariffer hentes gratis fra
Energi Data Service (`DayAheadPrices` + `DatahubPricelist`) af `collect.php`, højst én gang i timen.
Indstilles under **Indstillinger** (prisområde, netselskab, leverandørtillæg og evt. pumpens
kWh-forbrugstæller); standard fra `'elpris'` i `config.php`.

Parametre med enheden kWh vises desuden som døgnforbrug (søjlediagram).

## Deploy

Push til `main` uploader filerne via FTPS til `public_html/Web/Power/`
(se `.github/workflows/deploy.yml`). `config.php` uploades aldrig.

## Nøgletal

Øverst på oversigten. Vælg parametre og beregnede tal (eltilskud, COP, forbrug/produktion,
pris – alle for seneste døgn) samt rækkefølge under **Alle parametre → Nøgletal på oversigten**.
Valget gemmes pr. nummer i databasen (Meta-tabellen, nøgle `noegletal_valg`). Er der ikke gemt noget,
vises et standardvalg. Hvilke parametre der ligger bag de beregnede tal (fx eltilskud), vælges under **Indstillinger**.


## Afrimninger

"Afrimninger seneste døgn" kan vælges som nøgletal på oversigten (klik for graf pr. døgn).
Kilden findes automatisk, i denne rækkefølge: en tæller for antal
afrimninger, en driftstilstand med værdien "Afrimning", en status-parameter for afrimning,
"tid siden afrimning" (hver nulstilling tælles) eller info-meddelelser "Afrimning" fra myUplink.
Den anvendte kilde står under grafen. Vælg selv parameter og evt. tekst
(teksten for afrimning i en driftstilstand, fx `Afrimer`; store/små bogstaver er ligegyldige)
under **Indstillinger**. Data hentes hvert 10. minut, så meget
korte afrimninger kan blive overset, hvis kilden er en status og ikke en tæller.

Parametre der kun har en tekstværdi (fx en status "Afrimer") får automatisk faste talkoder, så de
logges og kan vises over tid. Koblingen kode → tekst gemmes i Meta-tabellen (`tekst:<id>`).
Historikken starter, første gang collect.php ser parameteren efter denne ændring.

### Hurtig opsamling (anbefales til afrimninger)

En afrimning varer ofte kortere end de 10 minutter mellem de almindelige kørsler og bliver så
overset. Opret et ekstra cron-job i cPanel, der kører **hvert minut** (`* * * * *`):

    php /home/<bruger>/public_html/Web/Power/collect.php hurtig

Det henter kun afrimningens parameter (+ evt. *Hurtig opsamling* under Indstillinger) for
alle forbundne numre og gemmer kun, når værdien skifter.
Det almindelige cron-job hvert 10. minut skal stadig køre.

## Energilog

Menupunktet **Energilog** viser de samme tal som energiloggen i appen: forbrug nu (kW) og
forbrug/produktion i dag, denne uge, denne måned, i år og i alt – plus COP og pris for el.
Tallene er tællernes værdi nu minus værdien før periodens start. Er der ikke målt før periodens
start, regnes fra 0 (som appen gør for en ny varmepumpe), markeret med *. Effekten kan vælges under **Indstillinger**.

## Internt tilskud

Beregnet nøgletal **"Internt tilskud seneste døgn"**: effekten af det interne tilskud (fx
"Effekt internt tilskud", kW) lagt sammen over tid til kWh. Hver måling gælder frem til den næste
(huller over 30 min tælles ikke med). Klik på feltet for kWh pr. time/døgn/uge.
Vælg parameteren under **Indstillinger**.

## Varmekreds

Menupunktet **Varmekreds** hjælper med at opdage en tilstoppet varmekreds: en kurve for
cirkulationspumpen GP1 (50 % og derunder er normalt, over 70 % unormalt) og en graf, der skifter mellem
BT12 − BT3 (under 2 °C er unormalt) og de to temperaturer. Parametrene findes efter navn og kan
vælges under **Indstillinger**.

