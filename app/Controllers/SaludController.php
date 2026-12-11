<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Accesos, Descubrimiento, Progreso, Salud, Trabajos};

/** Healthcheck general y de clusters (solo lectura) */
class SaludController extends Controller
{
    private function creds(int $id): array
    {
        return DB::all('SELECT id, nombre, usuario, auth, become FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, nombre', [$id]);
    }

    public function index(): void
    {
        $id = Cuenta::id();
        $srv = Salud::revisables($id);
        $ult = Salud::ultimos($id);
        $ok = array_filter($ult, fn($e) => $e['estado'] === 'ok');
        $res = Salud::resultados(array_column($ok, 'id'), false);
        // revisiones con más servidores en crítico / advertencia (para la gráfica y el filtro)
        $porRev = []; $malos = [];
        foreach ($res as $eid => $l) foreach ($l as $x) {
            if (!in_array($x['estado'], ['CRIT', 'WARN'], true)) continue;
            $f = Salud::familia($x['clave'], $x['revision']);
            $porRev[$f][$x['estado']][$x['servidor_id']] = 1;
            $malos[$x['servidor_id']][] = $x + ['familia' => $f];
        }
        $porRev = array_map(fn($x) => ['CRIT' => count($x['CRIT'] ?? []), 'WARN' => count($x['WARN'] ?? [])], $porRev);
        uasort($porRev, fn($a, $b) => [$b['CRIT'] + $b['WARN'], $b['CRIT']] <=> [$a['CRIT'] + $a['WARN'], $a['CRIT']]);
        // críticos que no estaban en el healthcheck anterior del mismo servidor
        $nuevos = [];
        $prev = DB::all("SELECT servidor_id, id FROM (SELECT servidor_id, id, ROW_NUMBER() OVER (PARTITION BY servidor_id ORDER BY id DESC) n FROM sal_escaneos
                         WHERE cuenta_id = ? AND estado = 'ok' AND modo IN ('todo','general')) WHERE n = 2", [$id]);
        if ($prev) {
            $antes = [];
            foreach (DB::all("SELECT servidor_id, clave FROM sal_resultados WHERE estado = 'CRIT' AND escaneo_id IN (" . implode(',', array_map('intval', array_column($prev, 'id'))) . ')') as $x) $antes[$x['servidor_id']][$x['clave']] = 1;
            $conPrev = array_flip(array_column($prev, 'servidor_id'));
            foreach ($malos as $sid => $l) foreach ($l as $x) if ($x['estado'] === 'CRIT' && isset($conPrev[$sid]) && empty($antes[$sid][$x['clave']])) $nuevos[] = $x + ['host' => $ult[$sid]['host']];
        }
        // tendencia: por corrida, cuántos servidores quedaron en cada estado
        $tend = DB::all("SELECT c.id, c.inicio, SUM(e.peor = 'CRIT') crit, SUM(e.peor = 'WARN') warn, SUM(e.peor IN ('OK','INFO')) ok, SUM(e.estado <> 'ok') err
                         FROM corridas c JOIN sal_escaneos e ON e.corrida_id = c.id WHERE c.cuenta_id = ? AND c.tipo = 'sal' AND e.modo IN ('todo','general')
                         GROUP BY c.id ORDER BY c.id DESC LIMIT 15", [$id]);
        $f = (string) $this->input('f'); $rev = (string) $this->input('rev');
        usort($srv, fn($a, $b) => [-Salud::peso($ult[$a['id']]['peor'] ?? null) , isset($ult[$a['id']]) ? 0 : 1, strtolower($a['hostname'])] <=> [-Salud::peso($ult[$b['id']]['peor'] ?? null), isset($ult[$b['id']]) ? 0 : 1, strtolower($b['hostname'])]);
        $srv = array_values(array_filter($srv, function ($s) use ($ult, $f, $rev, $malos) {
            if ($s['motivo'] && !isset($ult[$s['id']])) return false;
            $e = $ult[$s['id']] ?? null;
            if ($f && (!$e || ($f === 'ERROR' ? $e['estado'] === 'ok' : $e['peor'] !== $f))) return false;
            if ($rev && !array_filter($malos[$s['id']] ?? [], fn($x) => $x['familia'] === $rev)) return false;
            return true;
        }));
        $this->render('salud/index', ['titulo' => 'Healthcheck', 'srv' => $srv, 'ult' => $ult, 'malos' => $malos, 'porRev' => $porRev, 'nuevos' => $nuevos,
            'tend' => array_reverse($tend), 'creds' => $this->creds($id), 'f' => $f, 'rev' => $rev,
            'enCurso' => DB::one("SELECT id FROM corridas WHERE cuenta_id = ? AND tipo = 'sal' AND estado IN ('en_cola','corriendo') ORDER BY id DESC", [$id]),
            'corridas' => DB::all("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.cuenta_id = ? AND c.tipo = 'sal' ORDER BY c.id DESC LIMIT 8", [$id])]);
    }

    public function clusters(): void
    {
        $id = Cuenta::id();
        $cl = Salud::clusters($id);
        $this->render('salud/clusters', ['titulo' => 'Healthcheck de clusters', 'cl' => $cl, 'creds' => $this->creds($id),
            'revisables' => array_column(Salud::revisables($id), null, 'id'),
            'enCurso' => DB::one("SELECT id FROM corridas WHERE cuenta_id = ? AND tipo = 'sal' AND estado IN ('en_cola','corriendo') ORDER BY id DESC", [$id])]);
    }

    public function servidor(): void
    {
        $cuenta = Cuenta::id(); $sid = $this->id();
        $s = DB::one('SELECT * FROM servidores WHERE id = ? AND cuenta_id = ?', [$sid, $cuenta]);
        if (!$s) { flash('Ese servidor no existe en esta cuenta.', 'error'); $this->redirect('/salud'); }
        $hist = DB::all('SELECT id, fecha, modo, estado, error, crit, warn, peor, root FROM sal_escaneos WHERE cuenta_id = ? AND servidor_id = ? ORDER BY id DESC LIMIT 30', [$cuenta, $sid]);
        $eid = (int) $this->input('e') ?: (int) ($hist[0]['id'] ?? 0);
        $e = DB::one('SELECT id, servidor_id, host, fecha, modo, estado, error, root, so, kernel, uptime, crit, warn, na, peor, cluster, cluster_info, corrida_id FROM sal_escaneos WHERE id = ? AND cuenta_id = ? AND servidor_id = ?', [$eid, $cuenta, $sid]);
        $r = $e && $e['estado'] === 'ok' ? (Salud::resultados([$e['id']])[$e['id']] ?? []) : [];
        $prev = $e && $e['estado'] === 'ok' ? Salud::anterior($e) : null;
        $antes = $prev ? array_column(Salud::resultados([$prev['id']])[$prev['id']] ?? [], 'estado', 'clave') : [];
        $this->render('salud/servidor', ['titulo' => 'Healthcheck · ' . $s['hostname'], 's' => $s, 'e' => $e, 'r' => $r, 'hist' => $hist, 'prev' => $prev, 'antes' => $antes,
            'amb' => Descubrimiento::mapa($cuenta)[$sid] ?? null]);
    }

    public function lanzar(): void
    {
        $cuenta = Cuenta::id();
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['servidores'] ?? [])))));
        $modo = (string) $this->input('modo'); if (!isset(Salud::MODOS[$modo])) $modo = 'todo';
        $volverA = $modo === 'cluster' ? '/salud/clusters' : '/salud';
        $prod = (bool) $this->input('prod');
        $cred = (int) $this->input('credencial_id');
        $volver = fn($m) => [flash($m, 'error'), $this->redirect($volverA)];
        if (!$ids) $volver('Marca al menos un servidor.');
        if ($cred && !DB::one('SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ? AND activo = 1', [$cred, $cuenta])) $volver('Esa credencial no existe o está inactiva.');
        $esc = array_column(Salud::revisables($cuenta), null, 'id');
        $hayProd = array_filter($ids, fn($i) => !empty($esc[$i]['prod']));
        if ($hayProd && !$prod) $volver(count($hayProd) . ' servidor(es) de producción: confirma que tienes autorización (aunque sea solo lectura) o quítalos.');
        try { $c = Trabajos::lanzar($cuenta, 'sal', ['servidores' => $ids, 'modo' => $modo, 'sudo' => $this->input('sudo') ? 1 : 0, 'prod' => $prod ? 1 : 0, 'credencial_id' => $cred ?: null]); }
        catch (\RuntimeException $e) { $volver($e->getMessage()); }
        if ($hayProd) Auth::evento('sal_produccion', Salud::MODOS[$modo] . ' (solo lectura) en ' . count($hayProd) . " servidor(es) de producción, corrida #$c");
        $this->redirect('/salud/corrida', ['id' => $c]);
    }

    public function corrida(): void
    {
        $c = DB::one("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.id = ? AND c.cuenta_id = ? AND c.tipo = 'sal'", [$this->id(), Cuenta::id()]);
        if (!$c) { flash('Esa corrida no existe en esta cuenta.', 'error'); $this->redirect('/salud'); }
        $par = json_decode((string) $c['parametros'], true) ?: [];
        $cred = !empty($par['credencial_id']) ? DB::one('SELECT nombre, usuario FROM credenciales WHERE id = ?', [(int) $par['credencial_id']]) : null;
        $esc = DB::all('SELECT id, servidor_id, host, estado, error, so, crit, warn, na, peor, root FROM sal_escaneos WHERE corrida_id = ? ORDER BY host COLLATE NOCASE', [$c['id']]);
        usort($esc, fn($a, $b) => -Salud::peso($a['peor']) <=> -Salud::peso($b['peor']));
        $mal = [];
        if ($esc) foreach (DB::all("SELECT escaneo_id, revision, valor, estado FROM sal_resultados WHERE estado IN ('CRIT','WARN') AND escaneo_id IN (" . implode(',', array_map('intval', array_column($esc, 'id'))) . ") ORDER BY estado, id") as $x) $mal[$x['escaneo_id']][] = $x;
        $this->render('salud/corrida', ['titulo' => "Healthcheck #{$c['id']}", 'c' => $c, 'par' => $par, 'cred' => $cred, 'esc' => $esc, 'mal' => $mal]);
    }

    public function progreso(): void
    {
        Trabajos::limpiarHuerfanas();
        $c = DB::one("SELECT * FROM corridas WHERE id = ? AND cuenta_id = ? AND tipo = 'sal'", [$this->id(), Cuenta::id()]);
        if (!$c) $this->json(['ok' => false]);
        $this->json(['ok' => true, 'estado' => $c['estado'], 'resumen' => error_humano($c['resumen']), 'p' => Progreso::leer($c),
            'log' => (string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")]);
    }

    public function reporte(): void
    {
        $cuenta = Cuenta::id();
        $tipo = $this->input('tipo') === 'clusters' ? 'clusters' : 'general';
        $f = $this->input('f') === 'pdf' ? 'pdf' : 'xlsx';
        $srv = (int) $this->input('id') ?: null;
        $nombreCta = (string) DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]);
        soltar_sesion();
        $rep = Salud::reporte($tipo, $cuenta, $srv);
        $slug = fn($t) => trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $t))), '_');
        $nombre = 'shikata_' . $slug($nombreCta) . '_healthcheck_' . $tipo . ($srv ? '_' . $slug((string) DB::val('SELECT hostname FROM servidores WHERE id = ? AND cuenta_id = ?', [$srv, $cuenta])) : '') . '_' . date('Ymd_Hi');
        Auth::evento('sal_reporte', "$tipo $f" . ($srv ? " servidor $srv" : ''));
        if ($f === 'xlsx') Accesos::xlsx($rep, $nombreCta)->descargar("$nombre.xlsx");
        try { $pdf = Accesos::pdf($rep, $nombreCta); }
        catch (\RuntimeException $e) { session_start(); flash($e->getMessage(), 'error'); $this->redirect($tipo === 'clusters' ? '/salud/clusters' : '/salud'); }
        \App\Services\Firmas::registrar($pdf, "$nombre.pdf");   // firma híbrida ML-DSA-65 + Ed25519
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $nombre . '.pdf"');
        header('Content-Length: ' . filesize($pdf));
        readfile($pdf); @unlink($pdf);
        exit;
    }
}
