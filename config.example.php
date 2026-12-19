<?php
// config.php – læses af index.php, api.php, myuplink.php og collect.php
// Personlige værdier (elpris, parametre, alarm-mail) sætter hver bruger på siden Indstillinger;
// værdierne her er standard for ejer_nummer (prisområde, netselskab og moms også for alle andre).
// Kopiér denne fil til config.php på webhotellet og udfyld værdierne.
return [
    'db' => [
        'host'     => '127.0.0.1',
        'user'     => 'user',
        'password' => 'password',
        'database' => 'db',
        'charset'  => 'utf8mb4',
    ],

    'mail' => [
        'aktiv' => true,
        'til'   => 'info@maybe.dk',       // flere: 'a@x.dk, b@y.dk'
        'fra'   => 'template@maybe.dk',   // bør være en adresse på jeres eget domæne
        'emne'  => 'Varmepumpe: alarm',
    ],

    // Synonym (bruges i koden) => faktisk tabelnavn i databasen.
    // Tabellerne oprettes manuelt (se schema.sql) – siden opretter dem aldrig selv.
    'tables' => [
        'Points'   => 'vp_points',    // seneste værdi for hvert parameter
        'Readings' => 'vp_readings',  // rå målinger (ryddes efter 'raa_dage')
        'Hourly'   => 'vp_hourly',    // timegennemsnit (gemmes permanent)
        'Alarms'   => 'vp_alarms',    // alarmer fra myUplink
        'Meta'     => 'vp_meta',      // token, device-id m.m.
        'Prices'   => 'vp_prices',    // elpris pr. time
        'Gulvvarme' => 'vp_gulvvarme', // gulvvarme fra Uponor via Raspberry Pi (gulvvarme_ind.php)
    ],

    // Elpris: spotpris + tariffer + afgifter hentes fra Energi Data Service
    'elpris' => [
        'omraade'    => 'DK2',       // DK1 (Vest) eller DK2 (Øst)
        'netselskab' => 'radius',    // radius, cerius, trefor, flow – eller ['navn' => '..', 'gln' => '..', 'kode' => '..']
        'tillaeg'    => 0.00,        // elleverandørens tillæg i kr/kWh ekskl. moms (se elregningen)
        'moms'       => 0.25,
        'forbrug_id' => null,        // id på pumpens kWh-forbrugstæller (null = find automatisk), evt. liste [id1, id2]
    ],

    // myUplink: opret en gratis app på https://dev.myuplink.com
    // Callback URL i appen skal være: https://maybe.dk/Web/Power/myuplink.php
    'Token' => [
        'myuplinkIdentifier' => '',   // Client Identifier
        'myuplinkSecret'     => '',   // Client Secret
        // Valgfri: egen nøgle til kryptering af brugernes myUplink-forbindelse i databasen.
        // Skiftes den (eller myuplinkSecret, hvis denne er tom), skal alle forbinde igen.
        'krypteringsnoegle'  => '',
    ],

    // Dit nummer i adgangssystemet. Det nummer bruger appens egen myUplink-konto
    // (client credentials), hvis det ikke er forbundet på siden Indstillinger,
    // og indstillingerne i config.php gælder som standard for det.
    'ejer_nummer' => 1,

    // Offentlig visning uden login: dette nummer vises skrivebeskyttet for alle, der ikke er logget ind.
    // 0 = slået fra (siden kræver altid login).
    'offentligt_nummer' => 1,

    // Valgfrie myUplink-indstillinger
    'myuplink' => [
        'device_id'     => '',   // kun ejer_nummer: tom = find automatisk (første enhed på kontoen)
        'sprog'         => 'da-DK', // sprog på parameternavne fra myUplink
    ],

    // Samlet forbrug og produktion (vises under Drift). null = find automatisk.
    // Id'er findes under Elpris → Opsætning → kWh-parametre. Flere tællere lægges sammen: [id1, id2]
    'energi' => [
        'forbrug_id'    => null,   // pumpens elforbrug (kWh)
        'produktion_id' => null,   // pumpens afgivne varme (kWh), fx [varme, varmt vand]
    ],

    // Hvilke nøgletal der vises og i hvilken rækkefølge, vælges på siden "Alle parametre".
    // Her kan du (valgfrit) bestemme, hvilke parametre der bruges til standardvalget og til
    // de beregnede tal (eltilskud). null/udeladt = find automatisk ud fra navn.
    'noegletal' => [
        'ude_id'         => null,   // udetemperatur (BT1)
        'fremloeb_id'    => null,   // fremløbstemperatur (BT2)
        'kompressor_id'  => null,   // kompressorfrekvens (Hz)
        'tilskud_kwh_id' => null,   // kWh-tæller for eltilskud (foretrækkes)
        'tilskud_id'     => null,   // ellers: effekt for eltilskud (kW/W)
        'internt_tilskud_id' => null, // effekt for internt tilskud (kW) – lægges sammen til kWh pr. døgn
        'afrimning_id'     => null, // parameter der viser afrimning (tæller, status eller driftstilstand)
        'afrimning_vaerdi' => null, // ved driftstilstand: teksten der betyder afrimning, fx 'Afrimning'
    ],

    // Hvor mange dage rå målinger gemmes (timegennemsnit gemmes altid)
    'raa_dage' => 35,

    // Valgfrit (kun ejer_nummer): bestem selv hvilke parametre der vises i hver sektion.
    // Find parameter-id'erne under "Alle parametre" på siden.
    // Udelades en sektion, vælges parametre automatisk ud fra navn/enhed.
    'visning' => [
        // 'temperaturer' => [40004, 40008, 40012, 40013, 40033],
        // 'energi'       => [41778, 43084],
        // 'drift'        => [43416, 43420],
        // 'ventilation'  => [40025, 40026],
    ],
];
