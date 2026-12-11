<?php
namespace App\Services;

use App\Core\Database as DB;

/** Progreso en vivo de una corrida: el trabajador escribe storage/corridas/<id>.prog; la vista lo lee. */
class Progreso
{
    private static function archivo(int $id): string { return BASE_PATH . "/storage/corridas/$id.prog"; }

    public static function escribir(int $id, array $d): void
    {
        $f = self::archivo($id);
        file_put_contents("$f.tmp", json_encode($d + ['en' => date('Y-m-d H:i:s')])); rename("$f.tmp", $f);
    }

    /** @return array{pct:?int, ok:int, total:int, procesadas:int, fase:string, lote:?array, segundos:int, eta:?int} */
    public static function leer(array $c): array
    {
        $id = (int) $c['id'];
        $seg = max(1, time() - (int) strtotime($c['inicio']));
        $p = is_file(self::archivo($id)) ? (json_decode((string) file_get_contents(self::archivo($id)), true) ?: []) : null;
        $log = (string) @file_get_contents(BASE_PATH . "/storage/corridas/$id.log");
        $okBd = (int) DB::val("SELECT COUNT(*) FROM intentos WHERE corrida_id = ? AND resultado = 'ok'", [$id]);
        $procBd = (int) DB::val('SELECT COUNT(DISTINCT vm_id) FROM intentos WHERE corrida_id = ?', [$id]);

        if ($c['tipo'] === 'pqc') {   // revisión postcuántica: un renglón por servidor en pqc_escaneos
            $total = (int) ($p['total'] ?? 0);
            $hechos = (int) DB::val('SELECT COUNT(*) FROM pqc_escaneos WHERE corrida_id = ?', [$id]);
            $okP = (int) DB::val("SELECT COUNT(*) FROM pqc_escaneos WHERE corrida_id = ? AND estado = 'ok'", [$id]);
            $pct = $c['estado'] === 'terminada' ? 100 : ($total ? min(99, (int) floor($hechos * 100 / $total)) : null);
            return ['pct' => $pct, 'ok' => $okP, 'total' => $total, 'procesadas' => $hechos, 'fase' => (string) ($p['fase'] ?? ''), 'lote' => null, 'segundos' => $seg,
                    'eta' => ($pct && $pct < 100 && $c['estado'] === 'corriendo') ? (int) round($seg * (100 - $pct) / $pct) : null];
        }
        if (in_array($c['tipo'], ['csd', 'cis', 'cve', 'acc', 'dsc', 'sal', 'dep'], true)) {   // medición CSD / aplicar CIS: avance por servidor (callback atalaya_csd)
            $hs = $p ? Csd::progreso($p) : [];
            $total = count($hs) ?: (int) ($p['total'] ?? 0);
            $hechos = count(array_filter($hs, fn($h) => in_array($h['estado'], ['listo', 'error'], true)));
            $pct = $c['estado'] === 'terminada' ? 100 : ($hs ? (int) floor(array_sum(array_column($hs, 'pct')) / count($hs)) : null);
            $okM = (int) DB::val(match ($c['tipo']) { 'cis' => "SELECT COUNT(*) FROM cis_aplicaciones WHERE corrida_id = ? AND estado <> 'error'",
                'cve' => "SELECT COUNT(*) FROM cve_escaneos WHERE corrida_id = ? AND estado <> 'error'",
                'acc' => "SELECT COUNT(*) FROM acc_escaneos WHERE corrida_id = ? AND estado = 'ok'",
                'dsc' => "SELECT COUNT(*) FROM dsc_escaneos WHERE corrida_id = ? AND estado = 'ok'",
                'dep' => "SELECT COUNT(*) FROM dep_escaneos WHERE corrida_id = ? AND estado = 'ok'",
                'sal' => "SELECT COUNT(*) FROM sal_escaneos WHERE corrida_id = ? AND estado = 'ok'", default => "SELECT COUNT(*) FROM csd_mediciones WHERE corrida_id = ? AND estado = 'ok'" }, [$id]);
            return ['pct' => $pct, 'ok' => $okM, 'total' => $total, 'procesadas' => $c['estado'] === 'corriendo' ? $hechos : $total, 'fase' => (string) ($p['fase'] ?? ''),
                    'lote' => null, 'segundos' => $seg, 'eta' => ($pct && $pct < 100 && $c['estado'] === 'corriendo') ? (int) round($seg * (100 - $pct) / $pct) : null, 'hosts' => $hs];
        }
        if ($c['tipo'] === 'vmware') {
            $tot = max(1, (int) DB::val('SELECT COUNT(*) FROM vcenters WHERE cuenta_id = ? AND activo = 1', [$c['cuenta_id']]));
            $hechos = preg_match_all('/^\[[^\]]+\] [✔✖] /mu', $log);
            return ['pct' => $c['estado'] === 'terminada' ? 100 : null, 'ok' => $hechos, 'total' => $tot, 'procesadas' => $hechos,
                    'fase' => $c['estado'] === 'corriendo' ? 'Leyendo VMs del vCenter…' : '', 'lote' => null, 'segundos' => $seg, 'eta' => null];
        }

        $lote = null; $total = 0; $fase = '';
        if ($p) {
            $total = (int) $p['total']; $fase = (string) $p['fase'];
            if (!empty($p['lote'])) {
                $hl = is_file($p['lote']['hechos']) ? array_unique(array_map(fn($l) => strtok($l, ' '), file($p['lote']['hechos'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))) : [];
                $lote = ['total' => (int) $p['lote']['total'], 'hechos' => count($hl), 'ok' => count(glob($p['lote']['dir'] . '/*.json') ?: [])];
                $lote['ok'] = max($lote['ok'], count(array_filter(file($p['lote']['hechos'] ?? '', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], fn($l) => str_ends_with($l, ' ok'))));
            }
        } else {
            // Corridas lanzadas antes de que existiera el progreso: se deduce de la bitácora y de lo que hay en disco
            if (preg_match('/(\d+) VMs Linux encendidas/', $log, $m)) $total = (int) $m[1];
            if (preg_match_all('/(Credencial «[^»]+»[^\n]*?)(?:: (\d+) VMs…|\(canario\)…)/u', $log, $mm, PREG_SET_ORDER)) {
                $u = end($mm); $fase = preg_replace('/^Credencial /', '', $u[1]);
                $dirs = glob(BASE_PATH . "/storage/corridas/$id/*", GLOB_ONLYDIR) ?: [];
                $okDisco = 0; foreach ($dirs as $d) $okDisco += count(glob("$d/*.json") ?: []);
                if (!empty($u[2])) $lote = ['total' => (int) $u[2], 'hechos' => null, 'ok' => $okDisco];
            }
        }
        $ok = $okBd + ($lote['ok'] ?? 0);
        $procesadas = $c['estado'] === 'corriendo' ? $procBd + ($lote['hechos'] ?? $lote['ok'] ?? 0) : $total;
        if ($c['estado'] !== 'corriendo') { $ok = $okBd; $lote = null; }
        $pct = $total ? min(100, (int) floor($procesadas * 100 / $total)) : null;
        if ($c['estado'] === 'terminada') $pct = 100;
        $eta = ($pct && $pct < 100 && $c['estado'] === 'corriendo') ? (int) round($seg * (100 - $pct) / $pct) : null;
        return ['pct' => $pct, 'ok' => $ok, 'total' => $total, 'procesadas' => min($procesadas, $total ?: $procesadas), 'fase' => $fase, 'lote' => $lote, 'segundos' => $seg, 'eta' => $eta];
    }
}
