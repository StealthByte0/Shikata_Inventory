<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Accesos, Postcuantico, Progreso, Trabajos};

/** Preparación postcuántica del SSH de la flota (solo lectura, sin iniciar sesión) */
class PostcuanticoController extends Controller
{
    public function index(): void
    {
        $id = Cuenta::id();
        $srv = Postcuantico::candidatos($id);
        $ult = Postcuantico::ultimos($id);
        $f = (string) $this->input('f');
        $n = ['hibrido' => 0, 'clasico' => 0, 'error' => 0]; $ver = []; $deb = []; $conDeb = 0; $neg = [];
        foreach ($ult as $e) {
            $n[$e['nivel']]++;
            if ($e['estado'] !== 'ok') continue;
            $v = $e['version'] ? 'OpenSSH ' . preg_replace('/^(\d+\.\d+).*/', '$1', $e['version']) : 'Otro';
            $ver[$v][$e['nivel']] = ($ver[$v][$e['nivel']] ?? 0) + 1;
            $neg[$e['negociado'] ?: '—'] = ($neg[$e['negociado'] ?: '—'] ?? 0) + 1;
            $d = json_decode((string) $e['debiles'], true) ?: [];
            if ($d) $conDeb++;
            foreach (array_unique(array_map(fn($x) => $x[0] . '|' . $x[1], $d)) as $k) $deb[$k] = ($deb[$k] ?? 0) + 1;
        }
        uksort($ver, fn($a, $b) => version_compare(substr($b, 8), substr($a, 8)));
        arsort($deb); arsort($neg);
        $srv = array_values(array_filter($srv, function ($s) use ($ult, $f) {
            $e = $ult[$s['id']] ?? null;
            if ($f === 'debiles') return $e && $e['estado'] === 'ok' && json_decode((string) $e['debiles'], true);
            if ($f === 'sin') return !$e && !$s['motivo_pq'];
            return !$f || ($e && $e['nivel'] === $f);
        }));
        $orden = ['clasico' => 0, 'error' => 1, 'hibrido' => 2];
        usort($srv, fn($a, $b) => [isset($ult[$a['id']]) ? 0 : 1, $orden[$ult[$a['id']]['nivel'] ?? 'error'] ?? 3, strtolower((string) $a['hostname'])]
                              <=> [isset($ult[$b['id']]) ? 0 : 1, $orden[$ult[$b['id']]['nivel'] ?? 'error'] ?? 3, strtolower((string) $b['hostname'])]);
        $this->render('postcuantico/index', ['titulo' => 'Preparación postcuántica', 'srv' => $srv, 'ult' => $ult, 'n' => $n, 'ver' => $ver, 'deb' => array_slice($deb, 0, 12, true),
            'conDeb' => $conDeb, 'neg' => $neg, 'f' => $f, 'cliente' => Postcuantico::clienteKex(),
            'bastiones' => DB::all('SELECT id, nombre FROM bastiones WHERE cuenta_id = ? ORDER BY nombre', [$id]),
            'enCurso' => DB::one("SELECT id FROM corridas WHERE cuenta_id = ? AND tipo = 'pqc' AND estado IN ('en_cola','corriendo') ORDER BY id DESC", [$id])]);
    }

    public function servidor(): void
    {
        $cuenta = Cuenta::id(); $sid = $this->id();
        $s = DB::one('SELECT id, hostname, ip_acceso, so FROM servidores WHERE id = ? AND cuenta_id = ?', [$sid, $cuenta]);
        if (!$s) { flash('Ese servidor no existe en esta cuenta.', 'error'); $this->redirect('/postcuantico'); }
        $hist = DB::all('SELECT * FROM pqc_escaneos WHERE cuenta_id = ? AND servidor_id = ? ORDER BY id DESC LIMIT 20', [$cuenta, $sid]);
        $this->render('postcuantico/servidor', ['titulo' => 'Postcuántico · ' . $s['hostname'], 's' => $s, 'e' => $hist[0] ?? null, 'hist' => $hist, 'cliente' => Postcuantico::clienteKex()]);
    }

    public function lanzar(): void
    {
        $cuenta = Cuenta::id();
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['servidores'] ?? [])))));
        $prod = (bool) $this->input('prod');
        $camino = (string) $this->input('camino', 'auto');
        $volver = fn($m) => [flash($m, 'error'), $this->redirect('/postcuantico')];
        if (!$ids) $volver('Marca al menos un servidor.');
        if (!in_array($camino, ['auto', 'directo'], true) && !DB::one('SELECT id FROM bastiones WHERE id = ? AND cuenta_id = ?', [(int) $camino, $cuenta])) $volver('Ese bastión no existe en esta cuenta.');
        $cand = array_column(Postcuantico::candidatos($cuenta), null, 'id');
        $hayProd = array_filter($ids, fn($i) => !empty($cand[$i]['prod']));
        if ($hayProd && !$prod) $volver(count($hayProd) . ' servidor(es) de producción: confirma que tienes autorización o quítalos.');
        try { $c = Trabajos::lanzar($cuenta, 'pqc', ['servidores' => $ids, 'prod' => $prod ? 1 : 0, 'camino' => $camino]); }
        catch (\RuntimeException $e) { $volver($e->getMessage()); }
        if ($hayProd) Auth::evento('pqc_produccion', 'Revisión postcuántica (solo lectura, sin sesión) en ' . count($hayProd) . " servidor(es) de producción, corrida #$c");
        $this->redirect('/postcuantico/corrida', ['id' => $c]);
    }

    public function corrida(): void
    {
        $c = DB::one("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.id = ? AND c.cuenta_id = ? AND c.tipo = 'pqc'", [$this->id(), Cuenta::id()]);
        if (!$c) { flash('Esa corrida no existe en esta cuenta.', 'error'); $this->redirect('/postcuantico'); }
        $esc = DB::all('SELECT * FROM pqc_escaneos WHERE corrida_id = ? ORDER BY CASE nivel WHEN \'clasico\' THEN 0 WHEN \'error\' THEN 1 ELSE 2 END, host COLLATE NOCASE', [$c['id']]);
        $this->render('postcuantico/corrida', ['titulo' => "Postcuántico #{$c['id']}", 'c' => $c, 'esc' => $esc]);
    }

    public function progreso(): void
    {
        Trabajos::limpiarHuerfanas();
        $c = DB::one("SELECT * FROM corridas WHERE id = ? AND cuenta_id = ? AND tipo = 'pqc'", [$this->id(), Cuenta::id()]);
        if (!$c) $this->json(['ok' => false]);
        $this->json(['ok' => true, 'estado' => $c['estado'], 'resumen' => error_humano($c['resumen']), 'p' => Progreso::leer($c),
            'log' => (string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")]);
    }

    public function reporte(): void
    {
        $cuenta = Cuenta::id();
        $f = $this->input('f') === 'pdf' ? 'pdf' : 'xlsx';
        $nombreCta = (string) DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]);
        soltar_sesion();
        $rep = Postcuantico::reporte($cuenta);
        $slug = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $nombreCta))), '_');
        $nombre = "shikata_{$slug}_postcuantico_" . date('Ymd_Hi');
        Auth::evento('pqc_reporte', $f);
        if ($f === 'xlsx') Accesos::xlsx($rep, $nombreCta)->descargar("$nombre.xlsx");
        try { $pdf = Accesos::pdf($rep, $nombreCta); }
        catch (\RuntimeException $e) { session_start(); flash($e->getMessage(), 'error'); $this->redirect('/postcuantico'); }
        \App\Services\Firmas::registrar($pdf, "$nombre.pdf");   // firma híbrida ML-DSA-65 + Ed25519
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $nombre . '.pdf"');
        header('Content-Length: ' . filesize($pdf));
        readfile($pdf); @unlink($pdf);
        exit;
    }
}
