<?php
declare(strict_types=1);
// Kun til include: direkte kald giver 404
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/**
 * Gulvvarme (Uponor Smatrix Pulse) – målinger sendt fra en Raspberry Pi til gulvvarme_ind.php.
 * Nøglen gemmes kun som SHA-256 i Meta ('gulv_noegle') for nummeret.
 */
final class Gulvvarme
{
    /** Ny nøgle for det aktuelle nummer. Den gamle holder op med at virke. */
    public static function nyNoegle(): string
    {
        $noegle = 'uv1_' . bin2hex(random_bytes(24));
        meta_set('gulv_noegle', hash('sha256', $noegle));
        return $noegle;
    }

    public static function harNoegle(): bool
    {
        return (string)meta_get('gulv_noegle') !== '';
    }

    public static function sletNoegle(): void
    {
        meta_delete('gulv_noegle');
    }

    /** Nummeret, som nøglen hører til – eller null. */
    public static function nummerFraNoegle(string $noegle): ?int
    {
        if (!preg_match('/^uv1_[0-9a-f]{48}$/', $noegle)) {
            return null;
        }
        $st = db()->prepare('SELECT nummer FROM ' . t('Meta') . ' WHERE k = ? AND v = ?');
        $st->execute(['gulv_noegle', hash('sha256', $noegle)]);
        $nr = $st->fetchColumn();
        return $nr === false ? null : (int)$nr;
    }

    public static function tabelFindes(): bool
    {
        try {
            db()->query('SELECT 1 FROM ' . t('Gulvvarme') . ' LIMIT 0');
            return true;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Gemmer målinger. Ugyldige rækker springes over.
     * @return array{0:int,1:int} [gemt, afvist]
     */
    public static function gem(array $rows): array
    {
        $st = db()->prepare('INSERT IGNORE INTO ' . t('Gulvvarme') . '
            (nummer, termostat, ts, navn, rum, setpunkt, gulv, fugt, varme) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $num = function ($v, float $min, float $max): ?float {
            if ($v === null || $v === '' || !is_numeric($v)) {
                return null;
            }
            $v = (float)$v;
            return $v >= $min && $v <= $max ? $v : null;
        };
        $gemt = $afvist = 0;
        $nu = time();
        foreach ($rows as $r) {
            $term = is_array($r) ? (string)($r['termostat'] ?? '') : '';
            $ts = is_array($r) && is_numeric($r['ts'] ?? null) ? (int)$r['ts'] : 0;
            if (!preg_match('/^C[1-4]T([1-9]|1[0-2])$/', $term) || $ts < $nu - 400 * 86400 || $ts > $nu + 600) {
                $afvist++;
                continue;
            }
            $navn = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($r['navn'] ?? '')) ?? '');
            $navn = mb_substr($navn !== '' ? $navn : $term, 0, 64);
            $st->execute([nummer(), $term, $ts, $navn,
                $num($r['rum'] ?? null, -30, 60), $num($r['setpunkt'] ?? null, 0, 40),
                $num($r['gulv'] ?? null, -30, 60), $num($r['fugt'] ?? null, 0, 100),
                empty($r['varme']) ? 0 : 1]);
            $gemt += $st->rowCount();
        }
        return [$gemt, $afvist];
    }

    /** Seneste måling pr. termostat. */
    /**
     * Gulvvarme er privat: kun husstanden selv ser sine rum – og den, husstanden selv har givet et
     * delingslink. Ikke andre husstande eller admin, der ser en anden husstand.
     */
    public static function maaSes(): bool
    {
        if (delt() !== null) {
            return Nummer::get() === (int)delt()['nummer']; // husstandens eget link
        }
        return Nummer::egen() !== null && Nummer::get() === Nummer::egen();
    }

    /**
     * Sammenhæng mellem udgang på Uponor-styringen og fordelerrørets nummer, fx 1a → 5.
     * Gemmes i Meta ('gulv_udgange') for husstanden: [['udgang', 'fordeler', 'note'], ...].
     */
    public static function udgange(): array
    {
        if (!self::maaSes()) {
            return [];
        }
        $v = json_decode((string)meta_get('gulv_udgange'), true);
        return is_array($v) ? $v : [];
    }

    /** Gemmer listen for brugerens eget nummer. Tomme rækker fjernes; sorteres efter udgang. */
    public static function gemUdgange(array $raekker): int
    {
        $ud = [];
        foreach (array_slice($raekker, 0, 60) as $r) {
            $rens = fn($k) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($r[$k] ?? ''))), 0, 40);
            $row = ['udgang' => $rens('udgang'), 'fordeler' => $rens('fordeler'), 'note' => $rens('note')];
            if ($row['udgang'] !== '' || $row['fordeler'] !== '') {
                $ud[] = $row;
            }
        }
        usort($ud, fn($a, $b) => strnatcasecmp($a['udgang'], $b['udgang']));
        $egen = Nummer::egen();
        if ($egen === null) {
            throw new LogicException('Intet eget nummer');
        }
        meta_set('gulv_udgange', json_encode($ud, JSON_UNESCAPED_UNICODE), $egen);
        return count($ud);
    }

    /** Fordelerrør for en termostat, hvis navnet slutter på "udgang N" (matcher N, Na, Nb …). */
    public static function fordelerFor(string $navn, array $udgange): array
    {
        if (!preg_match('/udgang\s+(\d+)\s*$/iu', $navn, $m)) {
            return [];
        }
        $ud = [];
        foreach ($udgange as $r) {
            if (preg_match('/^' . $m[1] . '\s*[a-z]?$/iu', (string)$r['udgang']) && $r['fordeler'] !== '') {
                $ud[] = $r['fordeler'];
            }
        }
        return $ud;
    }

    /** Er der gulvvarmedata, som må ses (til menupunktet)? */
    public static function harData(): bool
    {
        static $svar = null;
        if ($svar === null) {
            try {
                $svar = Nummer::get() !== null && self::maaSes() && self::tabelFindes()
                    && (bool)db()->query('SELECT 1 FROM ' . t('Gulvvarme') . ' WHERE nummer = ' . (int)nummer() . ' LIMIT 1')->fetchColumn();
            } catch (Throwable $e) {
                $svar = false;
            }
        }
        return $svar;
    }

    public static function seneste(?int $tid = null): array
    {
        if (!self::maaSes()) {
            return [];
        }
        // $tid: seneste måling pr. termostat på det tidspunkt (højst 2 timer gammel)
        $hvor = $tid === null ? '' : ' AND ts <= ' . (int)$tid . ' AND ts > ' . ((int)$tid - 7200);
        $st = db()->prepare('SELECT g.* FROM ' . t('Gulvvarme') . ' g
            JOIN (SELECT termostat, MAX(ts) AS ts FROM ' . t('Gulvvarme') . ' WHERE nummer = ?' . $hvor . ' GROUP BY termostat) m
              ON m.termostat = g.termostat AND m.ts = g.ts
            WHERE g.nummer = ? ORDER BY LENGTH(g.termostat), g.termostat');
        $st->execute([nummer(), nummer()]);
        return $st->fetchAll();
    }

    /**
     * Rumtemperatur pr. termostat i [from, to), samlet i spand af $spand sekunder,
     * og andelen af tiden med varme til.
     */
    public static function serie(int $from, int $to, int $spand): array
    {
        if (!self::maaSes()) {
            return [];
        }
        $st = db()->prepare('SELECT termostat, ts - MOD(ts, ?) AS t, AVG(rum) AS rum, AVG(setpunkt) AS sp, AVG(varme) AS varme, COUNT(*) AS n
            FROM ' . t('Gulvvarme') . ' WHERE nummer = ? AND ts >= ? AND ts < ? GROUP BY termostat, t ORDER BY t');
        $st->execute([$spand, nummer(), $from, $to]);
        $out = [];
        foreach ($st as $r) {
            $k = $r['termostat'];
            $out[$k]['punkter'][] = [(int)$r['t'] * 1000, $r['rum'] === null ? null : round((float)$r['rum'], 2)];
            $out[$k]['sp'][] = [(int)$r['t'] * 1000, $r['sp'] === null ? null : round((float)$r['sp'], 1)];
            $out[$k]['varme_sum'] = ($out[$k]['varme_sum'] ?? 0) + (float)$r['varme'] * (int)$r['n'];
            $out[$k]['n'] = ($out[$k]['n'] ?? 0) + (int)$r['n'];
        }
        foreach ($out as &$o) {
            $o['varme_pct'] = $o['n'] ? round($o['varme_sum'] / $o['n'] * 100) : null;
            unset($o['varme_sum']);
        }
        unset($o);
        return $out;
    }
}
