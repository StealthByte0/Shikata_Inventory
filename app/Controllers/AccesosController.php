<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Accesos, Csd, Progreso, Trabajos};

/** Accesos: cuentas privilegiadas, vigencias y lineamientos de sudo (SFIT). Escaneo de solo lectura. */
class AccesosController extends Controller
{
    private function dias(): int { return max(1, min(3650, (int) ($this->input('dias') ?: Accesos::DIAS_AVISO))); }

    public function index(): void
    {
        $id = Cuenta::id();
        $srv = Csd::medibles($id);
        foreach ($srv as &$s) { $s['sk'] = Csd::sitioClave($s); $s['sitio_n'] = Csd::sitioNombre($s['sk'], $s); } unset($s);
        $ult = Accesos::ultimos($id);
        $ordSfit = ['no_cumple' => 0, 'warnings' => 1, 'error' => 2, 'no_corrido' => 3, 'cumple' => 4];
        $peso = fn($s) => ($u = $ult[$s['id']] ?? null) && $u['estado'] === 'ok' ? [0, -$u['criticos'], -$u['altos'], $ordSfit[$u['sfit_estado'] ?: 'no_corrido'] ?? 9, -$u['vencidas']] : [$u ? 1 : 2, 0, 0, 0, 0];
        usort($srv, fn($a, $b) => [...$peso($a), strtolower($a['hostname'])] <=> [...$peso($b), strtolower($b['hostname'])]);
        $ok = array_filter($ult, fn($e) => $e['estado'] === 'ok');
        $rows = Accesos::cuentasFlota($id);
        $vig = array_count_values(array_column($rows, 'vig'));
        $kpi = ['escaneados' => count($ok), 'root' => count(array_filter($rows, fn($x) => Accesos::esPrivilegiada($x) && in_array($x['nivel'], ['TOTAL', 'UID0'], true))),
            'escalan' => count(array_filter($rows, fn($x) => $x['nivel'] === 'PARCIAL_REVISAR')), 'criticos' => array_sum(array_column($ok, 'criticos')), 'altos' => array_sum(array_column($ok, 'altos')),
            'vencidas' => ($vig['cuenta_vencida'] ?? 0) + ($vig['pass_vencida'] ?? 0), 'por_vencer' => ($vig['por_vencer'] ?? 0) + ($vig['debe_cambiar'] ?? 0),
            'sfit' => array_count_values(array_map(fn($e) => $e['sfit_estado'] ?: 'no_corrido', $ok)),
            'sa' => array_count_values(array_map(fn($e) => $e['sa_estado'] ?: 'no_corrido', $ok))];
        $creds = DB::all('SELECT id, nombre, usuario, auth, become FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, nombre', [$id]);
        $this->render('accesos/index', ['titulo' => 'Cuentas y sudo', 'srv' => array_values(array_filter($srv, fn($s) => !$s['motivo'] || isset($ult[$s['id']]))),
            'ult' => $ult, 'creds' => $creds, 'kpi' => $kpi,
            'enCurso' => DB::one("SELECT id FROM corridas WHERE cuenta_id = ? AND tipo = 'acc' AND estado IN ('en_cola','corriendo') ORDER BY id DESC", [$id]),
            'corridas' => DB::all("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.cuenta_id = ? AND c.tipo = 'acc' ORDER BY c.id DESC LIMIT 8", [$id])]);
    }

    public function lanzar(): void
    {
        $cuenta = Cuenta::id();
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['servidores'] ?? [])))));
        $prod = (bool) $this->input('prod');
        $cred = (int) $this->input('credencial_id');
        $volver = fn($m) => [flash($m, 'error'), $this->redirect('/accesos')];
        if (!$ids) $volver('Marca al menos un servidor.');
        if ($cred && !DB::one('SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ? AND activo = 1', [$cred, $cuenta])) $volver('Esa credencial no existe o está inactiva.');
        $med = array_column(Csd::medibles($cuenta), null, 'id');
        $hayProd = array_filter($ids, fn($i) => !empty($med[$i]['prod']));
        if ($hayProd && !$prod) $volver(count($hayProd) . ' servidor(es) de producción: confirma que tienes autorización (aunque sea solo lectura) o quítalos.');
        try { $c = Trabajos::lanzar($cuenta, 'acc', ['servidores' => $ids, 'prod' => $prod ? 1 : 0, 'credencial_id' => $cred ?: null, 'sfit' => $this->input('sfit') ? 1 : 0, 'auditor' => $this->input('auditor') ? 1 : 0]); }
        catch (\RuntimeException $e) { $volver($e->getMessage()); }
        if ($hayProd) Auth::evento('acc_produccion', 'Auditoría de accesos (solo lectura) en ' . count($hayProd) . " servidor(es) de producción, corrida #$c");
        $this->redirect('/accesos/corrida', ['id' => $c]);
    }

    public function corrida(): void
    {
        $c = DB::one("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.id = ? AND c.cuenta_id = ? AND c.tipo = 'acc'", [$this->id(), Cuenta::id()]);
        if (!$c) { flash('Esa corrida no existe en esta cuenta.', 'error'); $this->redirect('/accesos'); }
        $par = json_decode((string) $c['parametros'], true) ?: [];
        $cred = !empty($par['credencial_id']) ? DB::one('SELECT nombre, usuario FROM credenciales WHERE id = ?', [(int) $par['credencial_id']]) : null;
        $this->render('accesos/corrida', ['titulo' => "Auditoría de accesos #{$c['id']}", 'c' => $c, 'par' => $par, 'cred' => $cred,
            'esc' => DB::all('SELECT id, servidor_id, host, estado, error, cuentas, root_total, criticos, altos, revisar, vencidas, por_vencer, sa_estado, sa_error, sa_warning, sa_detalle, sfit_estado, sfit_error, sfit_warning, sfit_detalle
                              FROM acc_escaneos WHERE corrida_id = ? ORDER BY criticos DESC, altos DESC, host', [$c['id']])]);
    }

    public function progreso(): void
    {
        Trabajos::limpiarHuerfanas();
        $c = DB::one("SELECT * FROM corridas WHERE id = ? AND cuenta_id = ? AND tipo = 'acc'", [$this->id(), Cuenta::id()]);
        if (!$c) $this->json(['ok' => false]);
        $this->json(['ok' => true, 'estado' => $c['estado'], 'resumen' => error_humano($c['resumen']), 'p' => Progreso::leer($c),
            'log' => (string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")]);
    }

    /** Un servidor: cuentas, SFIT, plantillas. ?e= otro escaneo */
    public function servidor(): void
    {
        $cuenta = Cuenta::id(); $sid = $this->id();
        $s = DB::one('SELECT * FROM servidores WHERE id = ? AND cuenta_id = ?', [$sid, $cuenta]);
        if (!$s) { flash('Ese servidor no existe en esta cuenta.', 'error'); $this->redirect('/accesos'); }
        $hist = DB::all('SELECT id, fecha, estado, cuentas, root_total, criticos, altos, vencidas, por_vencer, sfit_estado, sa_estado FROM acc_escaneos WHERE cuenta_id = ? AND servidor_id = ? ORDER BY id DESC LIMIT 20', [$cuenta, $sid]);
        $eid = (int) $this->input('e') ?: (int) ($hist[0]['id'] ?? 0);
        $e = DB::one('SELECT * FROM acc_escaneos WHERE id = ? AND cuenta_id = ? AND servidor_id = ?', [$eid, $cuenta, $sid]);
        $dias = $this->dias();
        $this->render('accesos/servidor', ['titulo' => 'Accesos · ' . $s['hostname'], 's' => $s, 'e' => $e, 'hist' => $hist, 'dias' => $dias,
            'cuentas' => $e ? Accesos::cuentasFlota($cuenta, $dias, null, (int) $e['id']) : [],
            'sfit' => $e ? DB::all("SELECT * FROM acc_sfit WHERE escaneo_id = ? ORDER BY CASE severidad WHEN 'ERROR' THEN 0 WHEN 'WARNING' THEN 1 WHEN 'ATTENTION' THEN 2 ELSE 3 END, archivo, linea + 0", [$e['id']]) : []]);
    }

    /** Flota: cuentas privilegiadas (o todas con ?todas=1) */
    public function cuentas(): void
    {
        $id = Cuenta::id(); $todas = (bool) $this->input('todas');
        $rows = Accesos::cuentasFlota($id);
        if (!$todas) $rows = array_values(array_filter($rows, [Accesos::class, 'esPrivilegiada']));
        $this->render('accesos/cuentas', ['titulo' => 'Cuentas privilegiadas', 'rows' => $rows, 'todas' => $todas, 'map' => Accesos::mapaServidores($id), 'escaneados' => count(array_filter(Accesos::ultimos($id), fn($e) => $e['estado'] === 'ok'))]);
    }

    /** Flota: vencidas y por vencer en los próximos ?dias= */
    public function vigencias(): void
    {
        $id = Cuenta::id(); $dias = $this->dias();
        $rows = array_values(array_filter(Accesos::cuentasFlota($id, $dias), fn($x) => in_array($x['vig'], ['cuenta_vencida', 'pass_vencida', 'debe_cambiar', 'por_vencer'], true) && $x['origen'] !== 'NO_EXISTE'));
        usort($rows, fn($a, $b) => [min($a['dias_pass'] ?? PHP_INT_MAX, $a['dias_cuenta'] ?? PHP_INT_MAX), strtolower($a['host'])] <=> [min($b['dias_pass'] ?? PHP_INT_MAX, $b['dias_cuenta'] ?? PHP_INT_MAX), strtolower($b['host'])]);
        $this->render('accesos/vigencias', ['titulo' => 'Vigencia de cuentas', 'rows' => $rows, 'dias' => $dias, 'map' => Accesos::mapaServidores($id)]);
    }

    /** Flota: veredicto SFIT por servidor y hallazgos más comunes */
    public function sfit(): void
    {
        $id = Cuenta::id();
        $ult = array_filter(Accesos::ultimos($id), fn($e) => $e['estado'] === 'ok');
        $ids = implode(',', array_map('intval', array_column($ult, 'id')) ?: [0]);
        $codigos = DB::all("SELECT codigo, severidad, MIN(mensaje) mensaje, COUNT(*) n, COUNT(DISTINCT escaneo_id) servidores FROM acc_sfit WHERE escaneo_id IN ($ids)
            GROUP BY codigo, severidad ORDER BY CASE severidad WHEN 'ERROR' THEN 0 WHEN 'WARNING' THEN 1 WHEN 'ATTENTION' THEN 2 ELSE 3 END, servidores DESC");
        $this->render('accesos/sfit', ['titulo' => 'Lineamientos de sudo (SFIT)', 'ult' => $ult, 'codigos' => $codigos, 'map' => Accesos::mapaServidores($id)]);
    }

    /** Roles esperados: qué nivel de acceso a root debería tener cada cuenta */
    public function roles(): void
    {
        $id = Cuenta::id();
        $this->render('accesos/roles', ['titulo' => 'Roles esperados', 'roles' => DB::all("SELECT * FROM acc_roles WHERE cuenta_id = ? AND tipo IN ('cuenta','patron') ORDER BY tipo, orden, clave", [$id]),
            'uidMax' => Accesos::roles($id)['uid_sistema_max'],
            'sinDefinir' => array_values(array_unique(array_column(array_filter(Accesos::cuentasFlota($id), fn($x) => in_array($x['nivel_esperado'], ['SIN_DEFINIR', 'REVISAR'], true) && Accesos::esPrivilegiada($x)), 'usuario')))]);
    }

    public function guardarRol(): void
    {
        $id = Cuenta::id();
        $tipo = $this->input('tipo') === 'patron' ? 'patron' : 'cuenta';
        $clave = trim((string) $this->input('clave'));
        $nivel = (string) $this->input('nivel');
        if ($clave === '' || !isset(Accesos::NIVELES_ESPERADOS[$nivel])) { flash('Falta la cuenta o el nivel.', 'error'); $this->redirect('/accesos/roles'); }
        if ($tipo === 'patron' && @preg_match('~' . str_replace('~', '\~', $clave) . '~', '') === false) { flash('La expresión regular no es válida.', 'error'); $this->redirect('/accesos/roles'); }
        $d = ['rol' => trim((string) $this->input('rol')), 'nivel' => $nivel, 'plantilla' => trim((string) $this->input('plantilla')), 'actualizado_por' => Auth::usuario()['usuario'] ?? '', 'actualizado_en' => date('Y-m-d H:i:s')];
        if ($rid = (int) $this->input('id')) DB::run('UPDATE acc_roles SET clave = ?, tipo = ?, rol = ?, nivel = ?, plantilla = ?, actualizado_por = ?, actualizado_en = ? WHERE id = ? AND cuenta_id = ?',
            [$clave, $tipo, $d['rol'], $d['nivel'], $d['plantilla'], $d['actualizado_por'], $d['actualizado_en'], $rid, $id]);
        else DB::run('INSERT INTO acc_roles (cuenta_id, tipo, clave, rol, nivel, plantilla, orden, actualizado_por, actualizado_en) VALUES (?,?,?,?,?,?,?,?,?)
            ON CONFLICT (cuenta_id, tipo, clave) DO UPDATE SET rol = excluded.rol, nivel = excluded.nivel, plantilla = excluded.plantilla, actualizado_por = excluded.actualizado_por, actualizado_en = excluded.actualizado_en',
            [$id, $tipo, $clave, $d['rol'], $d['nivel'], $d['plantilla'], (int) DB::val('SELECT COALESCE(MAX(orden),0) + 1 FROM acc_roles WHERE cuenta_id = ?', [$id]), $d['actualizado_por'], $d['actualizado_en']]);
        Auth::evento('acc_rol', "$tipo $clave → $nivel");
        $n = Accesos::reclasificar($id);
        flash("Guardado. Se reclasificaron $n cuenta(s) de los últimos escaneos.", 'success');
        $this->redirect('/accesos/roles');
    }

    public function borrarRol(): void
    {
        $id = Cuenta::id();
        $r = DB::one('SELECT * FROM acc_roles WHERE id = ? AND cuenta_id = ?', [(int) $this->input('id'), $id]);
        if ($r) { DB::run('DELETE FROM acc_roles WHERE id = ?', [$r['id']]); Auth::evento('acc_rol', "borrado {$r['tipo']} {$r['clave']}"); Accesos::reclasificar($id); flash("Se quitó «{$r['clave']}».", 'success'); }
        $this->redirect('/accesos/roles');
    }

    /** Reporte en Excel o PDF: ?tipo=privilegiadas|vigencias|sfit|completo &f=xlsx|pdf &dias= &id=servidor */
    public function reporte(): void
    {
        $cuenta = Cuenta::id();
        $tipo = (string) $this->input('tipo'); if (!isset(Accesos::REPORTES[$tipo])) $tipo = 'completo';
        $f = $this->input('f') === 'pdf' ? 'pdf' : 'xlsx';
        $srv = (int) $this->input('id') ?: null;
        $nombreCta = (string) DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]);
        soltar_sesion();
        $rep = Accesos::reporte($tipo, $cuenta, $this->dias(), $srv);
        $slug = fn($t) => trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $t))), '_');
        $nombre = 'shikata_' . $slug($nombreCta) . '_accesos_' . $tipo . ($srv ? '_' . $slug((string) DB::val('SELECT hostname FROM servidores WHERE id = ? AND cuenta_id = ?', [$srv, $cuenta])) : '') . '_' . date('Ymd_Hi');
        Auth::evento('acc_reporte', "$tipo $f" . ($srv ? " servidor $srv" : ''));
        if ($f === 'xlsx') Accesos::xlsx($rep, $nombreCta)->descargar("$nombre.xlsx");
        try { $pdf = Accesos::pdf($rep, $nombreCta); }
        catch (\RuntimeException $e) { session_start(); flash($e->getMessage(), 'error'); $this->redirect('/accesos'); }
        \App\Services\Firmas::registrar($pdf, "$nombre.pdf");   // firma híbrida ML-DSA-65 + Ed25519
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $nombre . '.pdf"');
        header('Content-Length: ' . filesize($pdf));
        readfile($pdf); @unlink($pdf);
        exit;
    }
}
