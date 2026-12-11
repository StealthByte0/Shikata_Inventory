<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Csd, Cve, Progreso, Trabajos};

/** Vulnerabilidades (CVE) por servidor: escaneo de solo lectura + comparación contra las fuentes oficiales */
class CveController extends Controller
{
    public function index(): void
    {
        $id = Cuenta::id();
        $srv = Cve::escaneables($id);
        foreach ($srv as &$s) { $s['sk'] = Csd::sitioClave($s); $s['sitio_n'] = Csd::sitioNombre($s['sk'], $s); } unset($s);
        $ult = Cve::ultimos($id);
        // Primero lo más riesgoso de lo escaneado; luego lo que falta escanear
        $peso = fn($s) => ($u = $ult[$s['id']] ?? null) && $u['estado'] === 'ok' ? [0, -$u['criticos'], -$u['importantes'], -$u['cves']] : [$u ? 1 : 2, 0, 0, 0];
        usort($srv, fn($a, $b) => [...$peso($a), strtolower($a['hostname'])] <=> [...$peso($b), strtolower($b['hostname'])]);
        $creds = DB::all('SELECT id, nombre, usuario, auth, become FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, nombre', [$id]);
        $this->render('cve/index', ['titulo' => 'Vulnerabilidades (CVE)', 'srv' => array_values(array_filter($srv, fn($s) => !$s['motivo'] || isset($ult[$s['id']]))),
            'ult' => $ult, 'creds' => $creds, 'kpi' => self::kpi($id, $ult), 'fuentes' => Cve::fuentes(),
            'enCurso' => DB::one("SELECT id FROM corridas WHERE cuenta_id = ? AND tipo = 'cve' AND estado IN ('en_cola','corriendo') ORDER BY id DESC", [$id]),
            'corridas' => DB::all("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.cuenta_id = ? AND c.tipo = 'cve' ORDER BY c.id DESC LIMIT 8", [$id])]);
    }

    /** Números de arriba: servidores por peor severidad, CVE únicos, reinicios pendientes */
    private static function kpi(int $cuenta, array $ult): array
    {
        $ok = array_filter($ult, fn($e) => $e['estado'] === 'ok');
        // con_*: servidores que tienen al menos un aviso de esa severidad; peor: cada servidor una sola vez, por su aviso más grave (gráfica)
        $k = ['escaneados' => count($ok), 'con_criticos' => 0, 'con_importantes' => 0, 'reinicio' => 0, 'cves' => 0, 'avisos' => 0, 'peor' => ['crit' => 0, 'imp' => 0, 'mod' => 0, 'limpio' => 0]];
        foreach ($ok as $e) {
            $k['con_criticos'] += $e['criticos'] ? 1 : 0; $k['con_importantes'] += $e['importantes'] ? 1 : 0;
            $k['peor'][$e['criticos'] ? 'crit' : ($e['importantes'] ? 'imp' : ($e['moderados'] || $e['bajos'] ? 'mod' : 'limpio'))]++;
            if ($e['reinicio']) $k['reinicio']++;
        }
        if ($ok) {
            $ids = implode(',', array_map('intval', array_column($ok, 'id')));
            $k['avisos'] = (int) DB::val("SELECT COUNT(DISTINCT aviso) FROM cve_hallazgos WHERE escaneo_id IN ($ids)");
            $cv = []; foreach (DB::all("SELECT DISTINCT cves FROM cve_hallazgos WHERE escaneo_id IN ($ids)") as $h) foreach (json_decode($h['cves'], true) ?: [] as $c) $cv[$c[0]] = 1;
            $k['cves'] = count($cv);
        }
        return $k;
    }

    public function lanzar(): void
    {
        $cuenta = Cuenta::id();
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['servidores'] ?? [])))));
        $prod = (bool) $this->input('prod');
        $cred = (int) $this->input('credencial_id');
        $volver = fn($m) => [flash($m, 'error'), $this->redirect('/cve')];
        if (!$ids) $volver('Marca al menos un servidor.');
        if ($cred && !DB::one('SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ? AND activo = 1', [$cred, $cuenta])) $volver('Esa credencial no existe o está inactiva.');
        $esc = array_column(Cve::escaneables($cuenta), null, 'id');
        $hayProd = array_filter($ids, fn($i) => !empty($esc[$i]['prod']));
        if ($hayProd && !$prod) $volver(count($hayProd) . ' servidor(es) de producción: confirma que tienes autorización (aunque sea solo lectura) o quítalos.');
        try { $c = Trabajos::lanzar($cuenta, 'cve', ['servidores' => $ids, 'prod' => $prod ? 1 : 0, 'credencial_id' => $cred ?: null]); }
        catch (\RuntimeException $e) { $volver($e->getMessage()); }
        if ($hayProd) Auth::evento('cve_produccion', 'Escaneo de CVE (solo lectura) en ' . count($hayProd) . " servidor(es) de producción, corrida #$c");
        $this->redirect('/cve/corrida', ['id' => $c]);
    }

    public function corrida(): void
    {
        $c = DB::one("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.id = ? AND c.cuenta_id = ? AND c.tipo = 'cve'", [$this->id(), Cuenta::id()]);
        if (!$c) { flash('Esa corrida no existe en esta cuenta.', 'error'); $this->redirect('/cve'); }
        $par = json_decode((string) $c['parametros'], true) ?: [];
        $cred = !empty($par['credencial_id']) ? DB::one('SELECT nombre, usuario FROM credenciales WHERE id = ?', [(int) $par['credencial_id']]) : null;
        $this->render('cve/corrida', ['titulo' => "Escaneo de CVE #{$c['id']}", 'c' => $c, 'par' => $par, 'cred' => $cred,
            'esc' => DB::all('SELECT id, servidor_id, host, estado, error, paquetes, criticos, importantes, moderados, bajos, avisos, cves, cvss_max, reinicio, kernel_corre, fuente, fuente_fecha
                              FROM cve_escaneos WHERE corrida_id = ? ORDER BY criticos DESC, importantes DESC, host', [$c['id']])]);
    }

    public function progreso(): void
    {
        Trabajos::limpiarHuerfanas();
        $c = DB::one("SELECT * FROM corridas WHERE id = ? AND cuenta_id = ? AND tipo = 'cve'", [$this->id(), Cuenta::id()]);
        if (!$c) $this->json(['ok' => false]);
        $this->json(['ok' => true, 'estado' => $c['estado'], 'resumen' => error_humano($c['resumen']), 'p' => Progreso::leer($c),
            'log' => (string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")]);
    }

    /** Detalle de un servidor: avisos pendientes con paquetes y CVE. ?e= otro escaneo; ?csv=1 descarga */
    public function servidor(): void
    {
        $cuenta = Cuenta::id(); $sid = $this->id();
        $s = DB::one('SELECT * FROM servidores WHERE id = ? AND cuenta_id = ?', [$sid, $cuenta]);
        if (!$s) { flash('Ese servidor no existe en esta cuenta.', 'error'); $this->redirect('/cve'); }
        $hist = DB::all('SELECT id, fecha, estado, criticos, importantes, moderados, bajos, avisos, cves, reinicio, fuente_fecha FROM cve_escaneos WHERE cuenta_id = ? AND servidor_id = ? ORDER BY id DESC LIMIT 20', [$cuenta, $sid]);
        $eid = (int) $this->input('e') ?: (int) ($hist[0]['id'] ?? 0);
        $e = DB::one('SELECT id, servidor_id, host, ip, familia, ver, fuente, fuente_fecha, estado, error, paquetes, kernel_corre, kernel_instalado, reinicio, criticos, importantes, moderados, bajos, avisos, cves, cvss_max, fecha, corrida_id
                      FROM cve_escaneos WHERE id = ? AND cuenta_id = ? AND servidor_id = ?', [$eid, $cuenta, $sid]);
        $h = $e ? DB::all('SELECT * FROM cve_hallazgos WHERE escaneo_id = ?', [$e['id']]) : [];
        usort($h, fn($a, $b) => [Cve::SEV[$b['severidad']][2] ?? 0, $b['cvss_max'] ?? 0, $b['fecha_aviso']] <=> [Cve::SEV[$a['severidad']][2] ?? 0, $a['cvss_max'] ?? 0, $a['fecha_aviso']]);
        if ($this->input('csv') && $e) {
            $filas = [];
            foreach ($h as $x) foreach (json_decode($x['cves'], true) ?: [] as $c)
                $filas[] = [$s['hostname'], $x['aviso'], Cve::SEV[$x['severidad']][0] ?? $x['severidad'], $c[0], $c[1], $c[2], $x['titulo'], $x['fecha_aviso'],
                    implode(' ', array_map(fn($p) => "{$p[0]} {$p[1]} → {$p[2]}", json_decode($x['paquetes'], true) ?: [])), $x['reinicio'] ? 'sí' : 'no', $x['url']];
            $this->csv('cve_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $s['hostname']) . '_' . date('Ymd', strtotime($e['fecha'])) . '.csv',
                ['Servidor', 'Aviso', 'Severidad', 'CVE', 'CVSS3', 'Impacto CVE', 'Título', 'Fecha del aviso', 'Paquetes (instalado → corrige)', 'Solo falta reiniciar', 'URL'], $filas);
        }
        $this->render('cve/servidor', ['titulo' => 'CVE · ' . $s['hostname'], 's' => $s, 'e' => $e, 'h' => $h, 'hist' => $hist]);
    }

    /** Toda la flota por aviso (último escaneo de cada servidor). ?q= busca CVE, aviso, paquete o título */
    public function avisos(): void
    {
        $cuenta = Cuenta::id(); $q = trim((string) $this->input('q'));
        $ult = array_filter(Cve::ultimos($cuenta), fn($e) => $e['estado'] === 'ok');
        $rows = [];
        if ($ult) {
            $ids = implode(',', array_map('intval', array_column($ult, 'id')));
            $w = ''; $p = [];
            if ($q !== '') { $w = ' AND (h.aviso LIKE ? OR h.cves LIKE ? OR h.paquetes LIKE ? OR h.titulo LIKE ?)'; $like = '%' . $q . '%'; $p = [$like, $like, '%"' . $q . '%', $like]; }
            $rows = DB::all("SELECT h.aviso, h.severidad, h.titulo, h.fecha_aviso, h.url, MAX(h.n_cves) n_cves, MAX(h.cvss_max) cvss_max, COUNT(DISTINCT e.servidor_id) servidores, SUM(h.reinicio) solo_reinicio,
                    MAX(h.cves) cves FROM cve_hallazgos h JOIN cve_escaneos e ON e.id = h.escaneo_id WHERE h.escaneo_id IN ($ids) $w GROUP BY h.aviso", $p);
            usort($rows, fn($a, $b) => [Cve::SEV[$b['severidad']][2] ?? 0, $b['servidores'], $b['cvss_max'] ?? 0] <=> [Cve::SEV[$a['severidad']][2] ?? 0, $a['servidores'], $a['cvss_max'] ?? 0]);
        }
        if ($this->input('csv')) $this->csv('cve_avisos_' . date('Ymd') . '.csv', ['Aviso', 'Severidad', 'Título', 'Fecha', 'CVE', 'CVSS3 máx', 'Servidores', 'URL'],
            array_map(fn($r) => [$r['aviso'], Cve::SEV[$r['severidad']][0] ?? $r['severidad'], $r['titulo'], $r['fecha_aviso'], implode(' ', array_column(json_decode($r['cves'], true) ?: [], 0)), $r['cvss_max'], $r['servidores'], $r['url']], $rows));
        $this->render('cve/avisos', ['titulo' => 'CVE · Avisos en la flota', 'rows' => $rows, 'q' => $q, 'escaneados' => count($ult)]);
    }

    /** Un aviso: qué servidores lo tienen pendiente */
    public function aviso(): void
    {
        $cuenta = Cuenta::id(); $a = (string) $this->input('a');
        $ult = array_filter(Cve::ultimos($cuenta), fn($e) => $e['estado'] === 'ok');
        $ids = implode(',', array_map('intval', array_column($ult, 'id')) ?: [0]);
        $rows = DB::all("SELECT h.*, e.servidor_id, e.host, e.ip, e.fecha, e.kernel_corre FROM cve_hallazgos h JOIN cve_escaneos e ON e.id = h.escaneo_id WHERE h.escaneo_id IN ($ids) AND h.aviso = ? ORDER BY e.host", [$a]);
        if (!$rows) { flash('Ningún servidor tiene pendiente ese aviso en su último escaneo.', 'info'); $this->redirect('/cve/avisos'); }
        $esc = array_column(Cve::escaneables($cuenta), null, 'id');
        foreach ($rows as &$r) { $r['prod'] = !empty($esc[$r['servidor_id']]['prod']); } unset($r);
        $this->render('cve/aviso', ['titulo' => $a, 'rows' => $rows, 'x' => $rows[0]]);
    }

    public function fuentes(): void
    {
        $this->render('cve/fuentes', ['titulo' => 'CVE · Fuentes', 'fuentes' => Cve::fuentes()]);
    }

    public function actualizarFuentes(): void
    {
        soltar_sesion();
        set_time_limit(600);
        $ok = []; $mal = [];
        foreach (Cve::fuentes() as $f) {
            try { $ok[] = Cve::actualizarFuente($f['familia'], $f['ver']); } catch (\Throwable $t) { $mal[] = $f['nombre'] . ': ' . $t->getMessage(); }
        }
        session_start();
        Auth::evento('cve_fuentes', 'Actualizó las fuentes de CVE: ' . count($ok) . ' bien, ' . count($mal) . ' con error');
        if ($ok) flash('Fuentes actualizadas: ' . implode(' · ', $ok) . '. Usa «Re-evaluar» para comparar los escaneos guardados contra lo nuevo sin volver a entrar a los servidores.');
        if ($mal) flash('No se pudieron bajar: ' . implode(' · ', $mal) . '. Si Shikata no tiene salida a internet, baja el archivo en otra máquina y súbelo aquí.', 'error');
        $this->redirect('/cve/fuentes');
    }

    public function subirFuente(): void
    {
        $f = $_FILES['oval'] ?? null; $v = (string) $this->input('ver');
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || !isset(Cve::FUENTES['rhel']['versiones'][$v])) { flash('Escoge la versión y el archivo rhel-N.oval.xml.bz2 (para RHEL 7, rhel-7-els.oval.xml.bz2).', 'error'); $this->redirect('/cve/fuentes'); }
        try { $r = Cve::actualizarFuente('rhel', $v, $f['tmp_name']); Auth::evento('cve_fuentes', "Subió la fuente de RHEL $v"); flash("Fuente cargada. $r"); }
        catch (\Throwable $t) { flash($t->getMessage(), 'error'); }
        $this->redirect('/cve/fuentes');
    }

    public function reevaluar(): void
    {
        soltar_sesion();
        set_time_limit(600);
        [$n, $err] = Cve::reevaluar(Cuenta::id());
        session_start();
        Auth::evento('cve_reevaluar', "Re-evaluó $n escaneo(s) contra las fuentes actuales");
        flash("Se re-evaluaron $n servidor(es) contra las fuentes actuales (sin entrar a los servidores)" . ($err ? "; $err no se pudieron leer" : '') . '.');
        $this->redirect((string) $this->input('volver') === 'fuentes' ? '/cve/fuentes' : '/cve');
    }
}
