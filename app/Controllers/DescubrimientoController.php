<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Accesos, Descubrimiento, Progreso, Trabajos};

/** Software descubierto: qué corre y qué está instalado en cada servidor (solo lectura, sin sudo) */
class DescubrimientoController extends Controller
{
    public function index(): void
    {
        $id = Cuenta::id();
        $srv = Descubrimiento::escaneables($id);
        $ult = Descubrimiento::ultimos($id);
        $rows = Descubrimiento::flota($id, ['sin_otros' => 1]);
        // por servidor: los productos «aplicativos» (para la tabla)
        $porSrv = [];
        foreach ($rows as $r) if (in_array($r['categoria'], Descubrimiento::APLICATIVO, true)) $porSrv[$r['servidor_id']][$r['producto']] = ($porSrv[$r['servidor_id']][$r['producto']] ?? 0) + 1;
        usort($srv, fn($a, $b) => [isset($ult[$a['id']]) ? 0 : 1, strtolower($a['hostname'])] <=> [isset($ult[$b['id']]) ? 0 : 1, strtolower($b['hostname'])]);
        $creds = DB::all('SELECT id, nombre, usuario, auth, become FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, nombre', [$id]);
        $this->render('descubrimiento/index', ['titulo' => 'Software descubierto', 'srv' => array_values(array_filter($srv, fn($s) => !$s['motivo'] || isset($ult[$s['id']]))),
            'ult' => $ult, 'porSrv' => $porSrv, 'prods' => Descubrimiento::porProducto($rows), 'creds' => $creds,
            'enCurso' => DB::one("SELECT id FROM corridas WHERE cuenta_id = ? AND tipo = 'dsc' AND estado IN ('en_cola','corriendo') ORDER BY id DESC", [$id]),
            'corridas' => DB::all("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.cuenta_id = ? AND c.tipo = 'dsc' ORDER BY c.id DESC LIMIT 8", [$id])]);
    }

    /** Todas las instancias de la flota, con filtros por categoría, producto y estado */
    public function componentes(): void
    {
        $id = Cuenta::id();
        $cat = (string) $this->input('categoria'); $prod = (string) $this->input('producto');
        $todos = Descubrimiento::flota($id);
        $rows = array_values(array_filter($todos, fn($r) => (!$cat || $r['categoria'] === $cat) && (!$prod || $r['producto'] === $prod)));
        $cats = []; foreach ($todos as $r) $cats[$r['categoria']] = ($cats[$r['categoria']] ?? 0) + 1;
        $this->render('descubrimiento/componentes', ['titulo' => 'Software descubierto · ' . ($prod ?: ($cat ?: 'Todo')), 'rows' => $rows, 'cat' => $cat, 'prod' => $prod, 'cats' => $cats,
            'prods' => Descubrimiento::porProducto($rows)]);
    }

    public function servidor(): void
    {
        $cuenta = Cuenta::id(); $sid = $this->id();
        $s = DB::one('SELECT * FROM servidores WHERE id = ? AND cuenta_id = ?', [$sid, $cuenta]);
        if (!$s) { flash('Ese servidor no existe en esta cuenta.', 'error'); $this->redirect('/descubrimiento'); }
        $hist = DB::all('SELECT id, fecha, estado, error, componentes, sin_clasificar FROM dsc_escaneos WHERE cuenta_id = ? AND servidor_id = ? ORDER BY id DESC LIMIT 20', [$cuenta, $sid]);
        $eid = (int) $this->input('e') ?: (int) ($hist[0]['id'] ?? 0);
        $e = DB::one('SELECT id, host, fecha, estado, error, so, kernel, componentes, sin_clasificar, puertos, corrida_id FROM dsc_escaneos WHERE id = ? AND cuenta_id = ? AND servidor_id = ?', [$eid, $cuenta, $sid]);
        $c = $e ? DB::all('SELECT * FROM dsc_componentes WHERE escaneo_id = ?', [$e['id']]) : [];
        // comparar contra el escaneo anterior: qué apareció y qué desapareció
        $prev = null; foreach ($hist as $i => $h) if ((int) $h['id'] === $eid) { $prev = $hist[$i + 1] ?? null; break; }
        $cambios = ['nuevo' => [], 'quitado' => []];
        if ($e && $prev && $prev['estado'] === 'ok') {
            $k = fn($x) => $x['categoria'] . '|' . $x['producto'] . '|' . $x['instancia'] . '|' . $x['version'];
            $antes = array_column(DB::all('SELECT * FROM dsc_componentes WHERE escaneo_id = ?', [$prev['id']]), null, 'id');
            $a = []; foreach ($antes as $x) if ($x['categoria'] !== 'Sin clasificar') $a[$k($x)] = $x;
            $b = []; foreach ($c as $x) if ($x['categoria'] !== 'Sin clasificar') $b[$k($x)] = $x;
            $cambios = ['nuevo' => array_values(array_diff_key($b, $a)), 'quitado' => array_values(array_diff_key($a, $b))];
        }
        $orden = array_flip(array_keys(Descubrimiento::CATEGORIAS));
        usort($c, fn($a, $b) => [$orden[$a['categoria']] ?? 99, $a['producto'], (string) $a['instancia']] <=> [$orden[$b['categoria']] ?? 99, $b['producto'], (string) $b['instancia']]);
        $amb = Descubrimiento::mapa($cuenta)[$sid] ?? null;
        $this->render('descubrimiento/servidor', ['titulo' => 'Software · ' . $s['hostname'], 's' => $s, 'e' => $e, 'c' => $c, 'hist' => $hist, 'cambios' => $cambios, 'prev' => $prev, 'amb' => $amb]);
    }

    public function lanzar(): void
    {
        $cuenta = Cuenta::id();
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['servidores'] ?? [])))));
        $prod = (bool) $this->input('prod');
        $cred = (int) $this->input('credencial_id');
        $volver = fn($m) => [flash($m, 'error'), $this->redirect('/descubrimiento')];
        if (!$ids) $volver('Marca al menos un servidor.');
        if ($cred && !DB::one('SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ? AND activo = 1', [$cred, $cuenta])) $volver('Esa credencial no existe o está inactiva.');
        $esc = array_column(Descubrimiento::escaneables($cuenta), null, 'id');
        $hayProd = array_filter($ids, fn($i) => !empty($esc[$i]['prod']));
        if ($hayProd && !$prod) $volver(count($hayProd) . ' servidor(es) de producción: confirma que tienes autorización (aunque sea solo lectura) o quítalos.');
        try { $c = Trabajos::lanzar($cuenta, 'dsc', ['servidores' => $ids, 'prod' => $prod ? 1 : 0, 'credencial_id' => $cred ?: null]); }
        catch (\RuntimeException $e) { $volver($e->getMessage()); }
        if ($hayProd) Auth::evento('dsc_produccion', 'Descubrimiento de software (solo lectura) en ' . count($hayProd) . " servidor(es) de producción, corrida #$c");
        $this->redirect('/descubrimiento/corrida', ['id' => $c]);
    }

    public function corrida(): void
    {
        $c = DB::one("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.id = ? AND c.cuenta_id = ? AND c.tipo = 'dsc'", [$this->id(), Cuenta::id()]);
        if (!$c) { flash('Esa corrida no existe en esta cuenta.', 'error'); $this->redirect('/descubrimiento'); }
        $par = json_decode((string) $c['parametros'], true) ?: [];
        $cred = !empty($par['credencial_id']) ? DB::one('SELECT nombre, usuario FROM credenciales WHERE id = ?', [(int) $par['credencial_id']]) : null;
        $esc = DB::all('SELECT id, servidor_id, host, estado, error, so, componentes, sin_clasificar FROM dsc_escaneos WHERE corrida_id = ? ORDER BY estado DESC, host COLLATE NOCASE', [$c['id']]);
        $prin = [];
        if ($esc) foreach (DB::all("SELECT escaneo_id, producto, COUNT(*) n FROM dsc_componentes WHERE escaneo_id IN (" . implode(',', array_map('intval', array_column($esc, 'id'))) . ")
                AND categoria IN ('" . implode("','", Descubrimiento::APLICATIVO) . "') GROUP BY escaneo_id, producto ORDER BY n DESC") as $p) $prin[$p['escaneo_id']][] = $p;
        $this->render('descubrimiento/corrida', ['titulo' => "Descubrimiento #{$c['id']}", 'c' => $c, 'par' => $par, 'cred' => $cred, 'esc' => $esc, 'prin' => $prin]);
    }

    public function progreso(): void
    {
        Trabajos::limpiarHuerfanas();
        $c = DB::one("SELECT * FROM corridas WHERE id = ? AND cuenta_id = ? AND tipo = 'dsc'", [$this->id(), Cuenta::id()]);
        if (!$c) $this->json(['ok' => false]);
        $this->json(['ok' => true, 'estado' => $c['estado'], 'resumen' => error_humano($c['resumen']), 'p' => Progreso::leer($c),
            'log' => (string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")]);
    }

    /** Reporte en Excel o PDF (de la flota o de un servidor) */
    public function reporte(): void
    {
        $cuenta = Cuenta::id();
        $tipo = (string) $this->input('tipo'); if (!isset(Descubrimiento::REPORTES[$tipo])) $tipo = 'inventario';
        $f = $this->input('f') === 'pdf' ? 'pdf' : 'xlsx';
        $srv = (int) $this->input('id') ?: null;
        $nombreCta = (string) DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]);
        soltar_sesion();
        $rep = Descubrimiento::reporte($tipo, $cuenta, $srv);
        $slug = fn($t) => trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $t))), '_');
        $nombre = 'shikata_' . $slug($nombreCta) . '_software_' . $tipo . ($srv ? '_' . $slug((string) DB::val('SELECT hostname FROM servidores WHERE id = ? AND cuenta_id = ?', [$srv, $cuenta])) : '') . '_' . date('Ymd_Hi');
        Auth::evento('dsc_reporte', "$tipo $f" . ($srv ? " servidor $srv" : ''));
        if ($f === 'xlsx') Accesos::xlsx($rep, $nombreCta)->descargar("$nombre.xlsx");
        try { $pdf = Accesos::pdf($rep, $nombreCta); }
        catch (\RuntimeException $e) { session_start(); flash($e->getMessage(), 'error'); $this->redirect('/descubrimiento'); }
        \App\Services\Firmas::registrar($pdf, "$nombre.pdf");   // firma híbrida ML-DSA-65 + Ed25519
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $nombre . '.pdf"');
        header('Content-Length: ' . filesize($pdf));
        readfile($pdf); @unlink($pdf);
        exit;
    }
}
