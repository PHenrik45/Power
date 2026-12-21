<?php
declare(strict_types=1);
// Kun til include: direkte kald giver 404
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * Administration (kun admin): overblik over data pr. nummer og sletning af en husstands data.
 * Sletter kun i projektets egne tabeller – aldrig i adgangssystemets tabeller (Bruger, BrugerEnhed, BrugerAdgang).
 */
final class Admin
{
    /** Tabeller med data pr. nummer: synonym => [visningsnavn, hører til historikken]. */
    private const TABELLER = [
        'Readings'  => ['Målinger', true],
        'Hourly'    => ['Timer', true],
        'Alarms'    => ['Alarmer', true],
        'Gulvvarme' => ['Gulvvarme', true],
        'Points'    => ['Parametre', false],
        'Prices'    => ['Elpriser', false],
        'Meta'      => ['Indstillinger', false],
    ];

    public static function kraevAdmin(): void
    {
        if (!er_admin()) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            exit('Kun for administratorer');
        }
    }

    /** Tabeller der findes i databasen. */
    private static function tabeller(): array
    {
        $ud = [];
        foreach (self::TABELLER as $syn => $info) {
            try {
                db()->query('SELECT 1 FROM ' . t($syn) . ' LIMIT 0');
                $ud[$syn] = $info;
            } catch (Throwable $e) {
                // tabellen findes ikke (fx gulvvarme ikke sat op)
            }
        }
        return $ud;
    }

    public static function tabelNavne(): array
    {
        return array_map(fn($i) => $i[0], self::tabeller());
    }

    /**
     * Alle numre med data: [nummer => ['raekker' => [synonym => antal], 'opdateret' => ts|null, 'forbundet' => bool]].
     * Nummer 0 er fælles cache (tariffer) og kan ikke slettes.
     */
    public static function oversigt(): array
    {
        $ud = [];
        foreach (self::tabeller() as $syn => $info) {
            foreach (db()->query('SELECT nummer, COUNT(*) n FROM ' . t($syn) . ' GROUP BY nummer') as $r) {
                $ud[(int)$r['nummer']]['raekker'][$syn] = (int)$r['n'];
            }
        }
        foreach (db()->query('SELECT nummer, MAX(updated) u FROM ' . t('Points') . ' GROUP BY nummer') as $r) {
            $ud[(int)$r['nummer']]['opdateret'] = (int)$r['u'];
        }
        $st = db()->prepare('SELECT DISTINCT nummer FROM ' . t('Meta') . ' WHERE k = ?');
        $st->execute(['mu_auth']);
        foreach ($st as $r) {
            $ud[(int)$r['nummer']]['forbundet'] = true;
        }
        foreach ($ud as &$u) {
            $u += ['raekker' => [], 'opdateret' => null, 'forbundet' => false];
        }
        unset($u);
        ksort($ud);
        return $ud;
    }

    /**
     * Sletter et nummers data. $omfang 'historik': målinger, timegennemsnit, alarmer og gulvvarme
     * (forbindelse og indstillinger bevares, så opsamlingen fortsætter). 'alt': også parametre,
     * elpriser, indstillinger og myUplink-forbindelsen – opsamlingen stopper.
     * Returnerer [synonym => slettede rækker].
     */
    public static function slet(int $nr, string $omfang): array
    {
        if ($nr <= 0) {
            throw new InvalidArgumentException('Nummer 0 er fælles data og kan ikke slettes.');
        }
        if (!in_array($omfang, ['historik', 'alt'], true)) {
            throw new InvalidArgumentException('Ukendt omfang.');
        }
        $ud = [];
        $pdo = db();
        $pdo->beginTransaction();
        try {
            foreach (self::tabeller() as $syn => [$navn, $historik]) {
                if ($omfang === 'historik' && !$historik) {
                    continue;
                }
                $st = $pdo->prepare('DELETE FROM ' . t($syn) . ' WHERE nummer = ?');
                $st->execute([$nr]);
                $ud[$syn] = $st->rowCount();
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $ud;
    }
}
