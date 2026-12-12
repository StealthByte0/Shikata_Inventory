<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Csd, Estandar, Progreso, Trabajos};

/** Cumplimiento CSD: medición con ReporteCsd v5 (editable), resultados, cobertura del catálogo y playbook */
class CumplimientoController extends Controller
{
    /** Estándar escogido en Cumplimiento (se recuerda en la sesión); el motor trabaja sobre él */
    private function est(): array { return Csd::usar(Estandar::actual(Cuenta::id())); }
    /** Páginas que solo aplican a un CSD con playbook (catálogo Excel, cobertura, playbook) */
    private function soloPlaybook(): array
    {
        $e = $this->est();
        if ($e['motor'] !== 'playbook') { flash("{$e['nombre']} se evalúa con OpenSCAP: no tiene catálogo Excel ni playbook propio. Escoge un CSD importado para esta página.", 'info'); $this->redirect('/csd/estandares'); }
        return $e;
    }

    /** Resultados por servidor + selección para medir */
    public function index(): void
    {
        $id = Cuenta::id(); $est = $this->est();
        $srv = Csd::medibles($id);
        $vig = Csd::parametros();
        $ult = [];
        foreach (DB::all("SELECT m.* FROM csd_mediciones m JOIN (SELECT servidor_id, MAX(id) id FROM csd_mediciones WHERE cuenta_id = ? AND estandar_id = ? GROUP BY servidor_id) u ON u.id = m.id", [$id, $est['id']]) as $m)
            $ult[$m['servidor_id']] = $m + ['viejos' => $m['estado'] === 'ok' ? Csd::umbralesViejos($m, $vig) : []];
        // Por sitio, como la app anterior: promedio, evaluados, ≥90, 75–90, <75 y sin evaluación (solo los medibles)
        $porSitio = []; $sitios = []; $sp = Csd::sitiosProd($id);
        foreach ($srv as &$s) {
            $s['sk'] = Csd::sitioClave($s);
            $sitios[$s['sk']] ??= ['nombre' => Csd::sitioNombre($s['sk'], $s), 'prod' => $s['sk'] !== 'gcp' && $s['sk'] !== 'fisicos' && in_array(Csd::normal($s['sitio_ef']), $sp, true)];
            if ($s['motivo']) continue;
            $p = &$porSitio[$s['sk']]; $p ??= ['total' => 0, 'evaluados' => 0, 'alto' => 0, 'medio' => 0, 'bajo' => 0, 'suma' => 0];
            $p['total']++;
            $m = $ult[$s['id']] ?? null;
            if ($m && $m['estado'] === 'ok' && $m['pct'] !== null) { $p['evaluados']++; $p['suma'] += $m['pct']; $p[$m['pct'] >= 90 ? 'alto' : ($m['pct'] >= 75 ? 'medio' : 'bajo')]++; }
            unset($p);
        }
        unset($s);
        // Orden: sitios por nombre; al final Físicos, GCP y Sin sitio
        uksort($porSitio, fn($a, $b) => [isset(Csd::SITIOS_FIJOS[$a]) ? array_search($a, array_keys(Csd::SITIOS_FIJOS)) + 1 : 0, $sitios[$a]['nombre']] <=> [isset(Csd::SITIOS_FIJOS[$b]) ? array_search($b, array_keys(Csd::SITIOS_FIJOS)) + 1 : 0, $sitios[$b]['nombre']]);
        foreach ($porSitio as &$p) { $p['promedio'] = $p['evaluados'] ? round($p['suma'] / $p['evaluados'], 1) : null; $p['sin'] = $p['total'] - $p['evaluados']; } unset($p);
        // Para «Volver a medir»: cuántos de los ya medidos son de producción (piden autorización)
        $medidosProd = count(array_filter($srv, fn($s) => !$s['motivo'] && $s['prod'] && ($ult[$s['id']]['estado'] ?? '') === 'ok'));
        $sitio = isset($porSitio[$this->input('sitio')]) ? $this->input('sitio') : '';
        if ($sitio) $srv = array_values(array_filter($srv, fn($s) => $s['sk'] === $sitio));
        // Orden de la app anterior: del % más bajo al más alto; luego los que no tienen medición
        usort($srv, fn($a, $b) => [($ult[$a['id']]['pct'] ?? null) === null, $ult[$a['id']]['pct'] ?? 0, $a['hostname']] <=> [($ult[$b['id']]['pct'] ?? null) === null, $ult[$b['id']]['pct'] ?? 0, $b['hostname']]);
        $ids = array_flip(array_column($srv, 'id'));
        $okM = array_filter($ult, fn($m) => $m['estado'] === 'ok' && $m['pct'] !== null && isset($ids[$m['servidor_id']]));
        $kpi = ['medidos' => count($okM), 'medibles' => count(array_filter($srv, fn($s) => !$s['motivo'])),
                'prom' => $okM ? round(array_sum(array_column($okM, 'pct')) / count($okM), 1) : null,
                'ge90' => count(array_filter($okM, fn($m) => $m['pct'] >= 90)), 'lt75' => count(array_filter($okM, fn($m) => $m['pct'] < 75)),
                'error' => count(array_filter($ult, fn($m) => $m['estado'] !== 'ok' && isset($ids[$m['servidor_id']]))),
                'ultima' => $okM ? max(array_column($okM, 'fecha')) : null, 'viejos' => count(array_filter($okM, fn($m) => $m['viejos'])),
                'exclusiones' => (int) DB::val('SELECT COUNT(*) FROM csd_exclusiones WHERE cuenta_id = ? AND estandar_id = ?', [$id, $est['id']])];
        $kpi['sin'] = $kpi['medibles'] - $kpi['medidos'];
        $enCurso = DB::one("SELECT id FROM corridas WHERE cuenta_id = ? AND tipo = 'csd' AND estado IN ('en_cola','corriendo') AND COALESCE(parametros, '') NOT LIKE '%\"segundo_plano\":1%' ORDER BY id DESC", [$id]);
        // Permisos de archivos en segundo plano: la corrida que va (si hay) y los servidores cuya última medición los dejó sin evaluar
        $enFondo = DB::one("SELECT id, inicio FROM corridas WHERE cuenta_id = ? AND tipo = 'csd' AND estado IN ('en_cola','corriendo') AND COALESCE(parametros, '') LIKE '%\"segundo_plano\":1%' ORDER BY id DESC", [$id]);
        $permPend = [];
        if ($est['motor'] === 'playbook') { $porId = array_column($srv, null, 'id'); foreach (\App\Services\CsdPermisos::pendientes($id) as $sid => $m) if (isset($porId[$sid])) $permPend[$sid] = ['nombre' => $porId[$sid]['hostname'], 'prod' => !empty($porId[$sid]['prod'])]; }
        $creds = DB::all("SELECT id, nombre, usuario, auth, become, bastion_id FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, nombre", [$id]);
        $this->render('cumplimiento/index', ['titulo' => 'Cumplimiento', 'est' => $est, 'enFondo' => $enFondo, 'permPend' => $permPend, 'estandares' => Estandar::lista($id), 'oscap' => \App\Services\Oscap::resumen($id), 'srv' => $srv, 'creds' => $creds, 'porSitio' => $porSitio, 'sitios' => $sitios, 'medidosProd' => $medidosProd, 'sitio' => $sitio, 'tramo' => (string) $this->input('t'), 'ult' => $ult, 'kpi' => $kpi, 'enCurso' => $enCurso,
            'corridas' => DB::all("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.cuenta_id = ? AND c.tipo = 'csd' ORDER BY c.id DESC LIMIT 8", [$id])]);
    }

    public function medir(): void
    {
        $ids = array_values(array_filter(array_map('intval', (array) ($_POST['servidores'] ?? []))));
        if (!$ids) { flash('Marca al menos un servidor.', 'error'); $this->redirect('/csd'); }
        $this->lanzarMedicion($ids);
    }

    /** Termina en segundo plano los permisos de archivos que la medición normal dejó sin evaluar (servidores grandes) */
    public function permisos(): void
    {
        $cta = Cuenta::id();
        $est = Csd::usar(Estandar::actual($cta));
        $ids = array_values(array_filter(array_map('intval', (array) ($_POST['servidores'] ?? []))));
        $pend = \App\Services\CsdPermisos::pendientes($cta, $ids ?: null);
        if (!$pend) { flash('No hay servidores con permisos de archivos pendientes.', 'error'); $this->redirect('/csd'); }
        $medibles = array_column(Csd::medibles($cta), null, 'id');
        $hayProd = array_filter(array_keys($pend), fn($i) => !empty($medibles[$i]['prod']));
        if ($hayProd && !$this->input('prod')) { flash(count($hayProd) . ' servidor(es) de producción: confirma la autorización.', 'error'); $this->redirect('/csd'); }
        try { $c = \App\Services\CsdPermisos::lanzar($cta, array_keys($pend), (bool) $hayProd, null, (int) $est['id']); }
        catch (\RuntimeException $e) { flash($e->getMessage(), 'error'); $this->redirect('/csd'); }
        if ($hayProd) Auth::evento('csd_produccion', count($hayProd) . ' servidor(es) de producción autorizados (permisos en segundo plano) en la corrida #' . $c);
        flash("Permisos de archivos en segundo plano: corrida #$c con " . count($pend) . ' servidor(es). Puedes seguir usando Shikata; el % se actualiza solo al terminar.');
        $this->redirect('/csd/corrida', ['id' => $c]);
    }

    /** Lanza la medición de $ids con la credencial elegida en el modal (o la que ya entró a cada uno) y la autorización de producción */
    private function lanzarMedicion(array $ids): void
    {
        $prod = (bool) $this->input('prod');
        $cred = (int) $this->input('credencial_id');
        // Estándar escogido en el modal (si no, el de la página)
        $est = ($e = (int) $this->input('estandar_id')) ? Estandar::escoger(Cuenta::id(), $e) : null;
        if ($e && !$est) { flash('Ese estándar no existe en esta cuenta.', 'error'); $this->redirect('/csd'); }
        $est = Csd::usar($est ?? Estandar::actual(Cuenta::id()));
        if ($cred && !DB::one("SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ? AND activo = 1 AND become <> 'ninguno'", [$cred, Cuenta::id()])) { flash('Esa credencial no existe, está inactiva o no tiene sudo.', 'error'); $this->redirect('/csd'); }
        $medibles = array_column(Csd::medibles(Cuenta::id()), null, 'id');
        $hayProd = array_filter($ids, fn($i) => !empty($medibles[$i]['prod']));
        if ($hayProd && !$prod) { flash(count($hayProd) . ' servidor(es) de producción en la selección: confirma la autorización o quítalos.', 'error'); $this->redirect('/csd'); }
        $param = ['servidores' => $ids, 'prod' => $prod ? 1 : 0, 'credencial_id' => $cred ?: null, 'estandar_id' => (int) $est['id']];
        if ($est['motor'] === 'playbook' && $this->input('permisos_fondo')) $param['permisos_fondo'] = 1;
        // Con OpenSCAP se puede pedir solo la validación de requisitos (no mide)
        if ($est['motor'] === 'openscap' && $this->input('accion') === 'oscap_req') $param['accion'] = 'oscap_req';
        elseif ($est['motor'] === 'playbook' && !Csd::versionPlaybook()) { flash("{$est['nombre']} no tiene playbooks cargados: vuelve a importar su zip.", 'error'); $this->redirect('/csd'); }
        try { $c = Trabajos::lanzar(Cuenta::id(), 'csd', $param); }
        catch (\RuntimeException $e) { flash($e->getMessage(), 'error'); $this->redirect('/csd'); }
        if ($hayProd) Auth::evento('csd_produccion', count($hayProd) . ' servidor(es) de producción autorizados por el usuario en la corrida #' . $c);
        $this->redirect('/csd/corrida', ['id' => $c]);
    }

    // ------------------------------------------------------------------ Exclusiones (parámetros excluidos), igual que la app anterior
    public function exclusiones(): void
    {
        $id = Cuenta::id(); $est = $this->est();
        $this->render('cumplimiento/exclusiones', ['titulo' => 'Parámetros excluidos · ' . $est['nombre'], 'est' => $est,
            'lista' => DB::all("SELECT x.*, s.hostname srv FROM csd_exclusiones x LEFT JOIN servidores s ON s.id = x.servidor_id WHERE x.cuenta_id = ? AND x.estandar_id = ? ORDER BY x.control, s.hostname", [$id, $est['id']]),
            'servidores' => DB::all('SELECT id, hostname, ip_acceso FROM servidores WHERE cuenta_id = ? ORDER BY hostname COLLATE NOCASE', [$id]),
            'pre' => ['control' => (string) $this->input('control'), 'servidor_id' => (int) $this->input('servidor_id'), 'hostname' => (string) $this->input('hostname')],
            'origen' => self::dbAnterior()]);
    }

    public function guardarExclusion(): void
    {
        $id = Cuenta::id(); $est = $this->est();
        $control = trim((string) $this->input('control')); $motivo = trim((string) $this->input('motivo'));
        $sid = (int) $this->input('servidor_id') ?: null;
        if ($sid && !DB::val('SELECT id FROM servidores WHERE id = ? AND cuenta_id = ?', [$sid, $id])) { flash('Ese servidor no existe en esta cuenta.', 'error'); $this->redirect('/csd/exclusiones'); }
        if ($control === '' || $motivo === '') { flash('Control y motivo son obligatorios.', 'error'); $this->redirect('/csd/exclusiones', ['control' => $control, 'servidor_id' => $sid]); }
        $vig = (string) $this->input('vigencia');
        if ($vig !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $vig)) $vig = '';
        DB::insert('csd_exclusiones', ['estandar_id' => $est['id'], 'cuenta_id' => $id, 'control' => $control, 'servidor_id' => $sid,
            'hostname' => $sid ? DB::val('SELECT hostname FROM servidores WHERE id = ?', [$sid]) : null, 'motivo' => $motivo,
            'aprobado_por' => trim((string) $this->input('aprobado_por')) ?: null, 'wo' => trim((string) $this->input('wo')) ?: null, 'vigencia' => $vig ?: null,
            'origen' => 'manual', 'creado_por' => Auth::usuario()['usuario'] ?? null]);
        Csd::recalcular($id);
        Auth::evento('csd_exclusion', "Exclusión de $control" . ($sid ? ' en servidor ' . $sid : ' para toda la flota'));
        flash("Exclusión de $control registrada; porcentajes recalculados.", 'ok');
        $this->redirect('/csd/exclusiones');
    }

    public function borrarExclusion(): void
    {
        $id = Cuenta::id(); $est = $this->est();
        $x = DB::one('SELECT * FROM csd_exclusiones WHERE id = ? AND cuenta_id = ? AND estandar_id = ?', [$this->id(), $id, $est['id']]);
        if ($x) {
            DB::run('DELETE FROM csd_exclusiones WHERE id = ?', [$x['id']]);
            Csd::recalcular($id);
            Auth::evento('csd_exclusion', "Quitó la exclusión de {$x['control']}" . ($x['hostname'] ? " ({$x['hostname']})" : ' (toda la flota)'));
            flash("Exclusión de {$x['control']} eliminada; porcentajes recalculados.", 'ok');
        }
        $this->redirect('/csd/exclusiones');
    }

    /** Copia las exclusiones de la app anterior (inventario-servidores); las que ya existen no se duplican */
    public function importarExclusiones(): void
    {
        $db = self::dbAnterior(); $this->est();
        if (!$db) { flash('No encontré la base de la app anterior.', 'error'); $this->redirect('/csd/exclusiones'); }
        $r = Csd::importarExclusiones(Cuenta::id(), $db, Auth::usuario()['usuario'] ?? 'admin');
        Csd::recalcular(Cuenta::id());
        Auth::evento('csd_exclusion', "Importó {$r['nuevas']} exclusiones de la app anterior");
        flash("Importadas {$r['nuevas']} exclusiones ({$r['repetidas']} ya estaban" . ($r['otro_estandar'] ? "; {$r['otro_estandar']} son de controles que no existen en este estándar y no se importaron" : '') . ')' . ($r['sin_servidor'] ? '; sin servidor en Shikata: ' . implode(', ', $r['sin_servidor']) : '') . '. Porcentajes recalculados.', 'ok');
        $this->redirect('/csd/exclusiones');
    }

    /** Base SQLite de la app anterior: config «csd_exclusiones_origen» o ~/inventario-servidores/storage/*.db */
    private static function dbAnterior(): ?string
    {
        $f = \App\Core\Config::get('csd_exclusiones_origen') ?: (glob((getenv('HOME') ?: '/root') . '/inventario-servidores/storage/*.db')[0] ?? null);
        return $f && is_file($f) ? $f : null;
    }

    /** Pantalla de avance de una medición */
    public function corrida(): void
    {
        $c = DB::one("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.id = ? AND c.cuenta_id = ? AND c.tipo = 'csd'", [$this->id(), Cuenta::id()]);
        if (!$c) { flash('Esa medición no existe en esta cuenta.', 'error'); $this->redirect('/csd'); }
        $pc = json_decode((string) $c['parametros'], true) ?: [];
        $estC = Estandar::uno((int) ($pc['estandar_id'] ?? 0));
        $que = ($pc['accion'] ?? '') === 'oscap_req' ? 'Validación de requisitos OpenSCAP' : 'Medición';
        $this->render('cumplimiento/corrida', ['titulo' => "$que #{$c['id']}", 'c' => $c, 'que' => $que, 'estC' => $estC]);
    }

    /** JSON del avance: barra general, una por servidor, bitácora y resultados */
    public function progreso(): void
    {
        \App\Services\Trabajos::limpiarHuerfanas();
        $c = DB::one("SELECT * FROM corridas WHERE id = ? AND cuenta_id = ? AND tipo = 'csd'", [$this->id(), Cuenta::id()]);
        if (!$c) $this->json(['ok' => false], 404);
        $p = Progreso::leer($c);
        $med = DB::all('SELECT id, servidor_id, host, estado, pct, pass, fail, evaluables, error FROM csd_mediciones WHERE corrida_id = ?', [$c['id']]);
        $this->json(['ok' => true, 'estado' => $c['estado'], 'resumen' => error_humano($c['resumen']), 'p' => $p, 'mediciones' => $med,
            'log' => (string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")]);
    }

    /** Detalle de un servidor: última medición (o la elegida) y su historial */
    public function servidor(): void
    {
        $id = Cuenta::id(); $sid = $this->id(); $act = $this->est();
        // Historial del estándar en uso (o de la medición pedida, que puede ser de otro)
        $mid = (int) $this->input('m', 0);
        $eid = $mid ? (int) DB::val('SELECT estandar_id FROM csd_mediciones WHERE id = ? AND cuenta_id = ?', [$mid, $id]) : (int) $act['id'];
        $hist = DB::all('SELECT * FROM csd_mediciones WHERE cuenta_id = ? AND servidor_id = ? AND estandar_id = ? ORDER BY id DESC', [$id, $sid, $eid ?: $act['id']]);
        if (!$hist) { flash('Ese servidor no tiene mediciones CSD.', 'error'); $this->redirect('/csd'); }
        $est = Csd::usar((int) $hist[0]['estandar_id']);
        $m = $mid ? (array_values(array_filter($hist, fn($h) => (int) $h['id'] === $mid))[0] ?? $hist[0]) : (array_values(array_filter($hist, fn($h) => $h['estado'] === 'ok'))[0] ?? $hist[0]);
        $filas = DB::all('SELECT * FROM csd_resultados WHERE medicion_id = ? ORDER BY csd DESC, id', [$m['id']]);
        // Un renglón por control, como la app anterior; los excluidos vigentes salen como EXCLUIDO
        $exc = Csd::excluidos($id, $sid);
        $os = 'RHEL' . (Csd::SUSTITUTA[(int) $m['ver']] ?? (int) $m['ver']);
        $cat = array_column(DB::all('SELECT section_id, tipo, acordado, recomendado FROM csd_catalogo WHERE estandar_id = ? AND os = ?', [$est['id'], $os]), null, 'section_id');
        $ctl = [];
        foreach (Csd::porControl($filas) as $cid => $x) {
            $c = $cat[$cid] ?? null;
            $esp = $c ? ($c['acordado'] !== '' && !in_array(strtolower((string) $c['acordado']), ['no value to be set', 'none'], true) ? $c['acordado'] : $c['recomendado']) : $x['sel']['acordado'];
            $ctl[] = ['control' => $cid, 'tipo' => $c['tipo'] ?? '', 'resultado' => isset($exc[$cid]) ? 'EXCLUIDO' : $x['resultado'], 'manual' => $x['manual'],
                      'detalle' => trim($x['sel']['titulo'] . ' — ' . $x['sel']['actual'], ' —'), 'acordado' => (string) $esp, 'remediacion' => $x['sel']['remediacion'],
                      'excl' => $exc[$cid] ?? null, 'revisiones' => count($x['filas'])];
        }
        if ($this->input('exportar')) {
            $x = new \App\Services\Xlsx("CSD {$m['host']} · " . substr($m['fecha'], 0, 16));
            $cnt = array_count_values(array_column($ctl, 'resultado'));
            $x->resumen('Resumen', [['Servidor', $m['host']], ['IP', $m['ip']], ['Sistema operativo', $m['so']], ['CSD', $m['doc']], ['Fecha', substr($m['fecha'], 0, 16)],
                ['Cumplimiento %', $m['pct']], ['Cumple', $m['pass']], ['No cumple', $m['fail']], ['Revisar', $m['revisar']], ['Excluidos', $m['excluidos']], ['N/A', $m['na']],
                ['Playbook versión', $m['playbook_version']]], ['Resultado', 'Controles'], array_map(fn($k, $v) => [Csd::RESULTADOS[$k][0] ?? $k, $v], array_keys($cnt), $cnt));
            $enc = ['Control', 'Tipo', 'Resultado', 'Detalle', 'Valor acordado (CSD)', 'Motivo de la exclusión', 'WO', 'Remediación'];
            $map = fn($c) => [$c['control'], $c['tipo'], Csd::RESULTADOS[$c['resultado']][0], $c['detalle'], $c['acordado'], $c['excl']['motivo'] ?? '', $c['excl']['wo'] ?? '', $c['remediacion']];
            $x->hoja('No cumple', $enc, array_map($map, array_filter($ctl, fn($c) => in_array($c['resultado'], ['NO_CUMPLE', 'REVISAR'], true))), ['Control' => 'texto']);
            $x->hoja('Excluidos', $enc, array_map($map, array_filter($ctl, fn($c) => $c['resultado'] === 'EXCLUIDO')), ['Control' => 'texto']);
            $x->hoja('Controles CSD', $enc, array_map($map, $ctl), ['Control' => 'texto']);
            Auth::evento('reporte_descargado', "CSD {$m['host']} medición {$m['id']}");
            $x->descargar('csd_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $m['host']) . '_' . date('Ymd_Hi', strtotime($m['fecha'])) . '.xlsx');
        }
        $this->render('cumplimiento/servidor', ['titulo' => "{$est['nombre']} · {$m['host']}", 'est' => $est, 'm' => $m, 'hist' => $hist, 'ctl' => $ctl, 'os' => $os,
            'filtro' => in_array($this->input('r'), array_keys(Csd::RESULTADOS), true) ? $this->input('r') : '',
            'viejos' => $m['estado'] === 'ok' ? Csd::umbralesViejos($m, Csd::parametros()) : []]);
    }

    /** Reporte HTML original de v5 de una medición */
    public function reporte(): void
    {
        $m = DB::one('SELECT id FROM csd_mediciones WHERE id = ? AND cuenta_id = ?', [$this->id(), Cuenta::id()]);
        $f = BASE_PATH . '/storage/csd/reportes/' . (int) ($m['id'] ?? 0) . '.html';
        if (!$m || !is_file($f)) { flash('Esa medición no tiene reporte HTML.', 'error'); $this->redirect('/csd'); }
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'self' 'unsafe-inline' data: blob:");
        readfile($f); exit;
    }

    public function reevaluar(): void
    {
        // «Volver a medir»: entra otra vez a los servidores ya medidos, con el usuario elegido
        $est = $this->est();
        if ($this->input('modo') === 'medir') {
            $ids = array_map('intval', array_column(DB::all("SELECT DISTINCT servidor_id FROM csd_mediciones WHERE cuenta_id = ? AND estandar_id = ? AND estado = 'ok'", [Cuenta::id(), $est['id']]), 'servidor_id'));
            $medibles = array_column(Csd::medibles(Cuenta::id()), null, 'id');
            $ids = array_values(array_filter($ids, fn($i) => isset($medibles[$i]) && !$medibles[$i]['motivo']));
            if (!$ids) { flash('No hay servidores medidos que volver a medir.', 'error'); $this->redirect('/csd'); }
            $this->lanzarMedicion($ids);
        }
        [$n, $err] = Csd::reevaluar(Cuenta::id());
        flash("$n medición(es) re-evaluadas con el catálogo vigente (sin entrar a los servidores)." . ($err ? ' Con error: ' . implode('; ', $err) : ''), $err ? 'error' : 'ok');
        $this->redirect('/csd');
    }

    /** Cobertura del catálogo y umbrales */
    public function cobertura(): void
    {
        $est = $this->soloPlaybook();
        $cob = Csd::cobertura();
        $ver = (int) $this->input('ver', 9); if (!isset($cob['ver'][$ver])) $ver = (int) (array_key_first($cob['ver']) ?? 9);
        $filtro = in_array($this->input('c'), ['auto', 'na', 'manual', 'recorrido'], true) ? $this->input('c') : '';
        Csd::parametros();
        $this->render('cumplimiento/cobertura', ['titulo' => 'Cobertura · ' . $est['nombre'], 'est' => $est, 'cob' => $cob, 'ver' => $ver, 'filtro' => $filtro,
            'params' => DB::all('SELECT * FROM csd_parametros WHERE estandar_id = ? ORDER BY ver DESC, id', [$est['id']]),
            'catalogo' => DB::all("SELECT os, MAX(version) version, MAX(cargado_en) cargado FROM csd_catalogo WHERE estandar_id = ? AND os LIKE 'RHEL%' GROUP BY os ORDER BY os", [$est['id']])]);
    }

    public function parametro(): void
    {
        $this->soloPlaybook();
        try { Csd::fijarParametro((int) $this->input('ver'), (string) $this->input('clave'), $this->input('valor')); flash('Umbral guardado. Las próximas mediciones lo usan.'); }
        catch (\InvalidArgumentException $e) { flash($e->getMessage(), 'error'); }
        $this->redirect('/csd/cobertura', ['ver' => (int) $this->input('ver')]);
    }

    public function sincronizar(): void
    {
        $this->soloPlaybook();
        $c = Csd::sincronizarParametros();
        flash($c ? count($c) . ' umbral(es) actualizados con el catálogo: ' . implode('; ', array_map(fn($x) => "RHEL{$x[0]} {$x[1]}: {$x[2]} → {$x[3]}", $c)) : 'Los umbrales ya coinciden con el catálogo vigente.');
        $this->redirect('/csd/cobertura');
    }

    // ----------------------------------------------------------- playbook

    public function playbook(): void
    {
        $est = $this->soloPlaybook();
        $vig = Csd::vigentes();
        $cnt = array_column(DB::all('SELECT archivo, COUNT(*) n FROM csd_playbook WHERE estandar_id = ? GROUP BY archivo', [$est['id']]), 'n', 'archivo');
        $this->render('cumplimiento/playbook', ['titulo' => 'Playbook · ' . $est['nombre'], 'est' => $est, 'vig' => $vig, 'cnt' => $cnt, 'version' => Csd::versionPlaybook(),
            'recientes' => DB::all("SELECT id, archivo, nota, autor, creado_en FROM csd_playbook WHERE estandar_id = ? AND autor <> 'v5' ORDER BY id DESC LIMIT 15", [$est['id']])]);
    }

    public function archivo(): void
    {
        $est = $this->soloPlaybook();
        $vig = Csd::vigentes(); $a = (string) $this->input('a');
        if (!isset($vig[$a])) { flash('Ese archivo no es parte del playbook.', 'error'); $this->redirect('/csd/playbook'); }
        $versiones = DB::all('SELECT id, nota, autor, creado_en, length(contenido) tam FROM csd_playbook WHERE estandar_id = ? AND archivo = ? ORDER BY id DESC', [$est['id'], $a]);
        $ver = (int) $this->input('v', 0); $sel = null; $diff = null;
        if ($ver) {
            $sel = DB::one('SELECT * FROM csd_playbook WHERE id = ? AND archivo = ? AND estandar_id = ?', [$ver, $a, $est['id']]);
            $prev = $sel ? DB::one('SELECT contenido FROM csd_playbook WHERE estandar_id = ? AND archivo = ? AND id < ? ORDER BY id DESC LIMIT 1', [$est['id'], $a, $ver]) : null;
            if ($sel) $diff = self::diff((string) ($prev['contenido'] ?? ''), $sel['contenido']);
        }
        $this->render('cumplimiento/archivo', ['titulo' => "{$est['nombre']} · $a", 'a' => $a, 'f' => $vig[$a], 'versiones' => $versiones, 'sel' => $sel, 'diff' => $diff,
            'borrador' => $_SESSION['csd_borrador'][$a] ?? null]);
        unset($_SESSION['csd_borrador'][$a]);
    }

    public function guardarArchivo(): void
    {
        $this->soloPlaybook();
        $a = (string) $this->input('a'); $txt = (string) ($_POST['contenido'] ?? '');
        try { $v = Csd::guardar($a, $txt, mb_substr(trim((string) $this->input('nota', '')), 0, 200)); flash("Guardado: $a versión $v. La siguiente medición ya la usa."); }
        catch (\InvalidArgumentException $e) { $_SESSION['csd_borrador'][$a] = $txt; flash($e->getMessage(), 'error'); }
        $this->redirect('/csd/playbook/archivo', ['a' => $a]);
    }

    public function restaurar(): void
    {
        $est = $this->soloPlaybook();
        $v = DB::one('SELECT archivo FROM csd_playbook WHERE id = ? AND estandar_id = ?', [$this->id(), $est['id']]);
        try { $n = Csd::restaurar($this->id()); flash("Restaurada como versión $n."); }
        catch (\InvalidArgumentException $e) { flash($e->getMessage(), 'error'); }
        $this->redirect('/csd/playbook/archivo', ['a' => $v['archivo'] ?? '']);
    }

    // ----------------------------------------------------------- estándares (CSD por zip, CIS con OpenSCAP)

    public function estandares(): void
    {
        $id = Cuenta::id(); $act = Estandar::actual($id);
        $this->render('cumplimiento/estandares', ['titulo' => 'Estándares de cumplimiento', 'lista' => Estandar::lista($id), 'act' => $act,
            'oscap' => \App\Services\Oscap::resumen($id)]);
    }

    /** Escoge el estándar con el que trabaja Cumplimiento */
    public function escoger(): void
    {
        $e = Estandar::escoger(Cuenta::id(), $this->id());
        if (!$e) flash('Ese estándar no existe en esta cuenta.', 'error');
        $vuelta = (string) $this->input('volver');
        $this->redirect(str_starts_with($vuelta, '/csd') && !str_contains($vuelta, '//') ? $vuelta : '/csd');
    }

    public function importarEstandar(): void
    {
        $f = $_FILES['zip'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
            flash(($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'El zip es más grande de lo que permite PHP (upload_max_filesize).' : 'No se recibió ningún zip.', 'error');
            $this->redirect('/csd/estandares');
        }
        if (!str_ends_with(strtolower((string) $f['name']), '.zip')) { flash('Sube un archivo .zip.', 'error'); $this->redirect('/csd/estandares'); }
        try {
            $r = Estandar::importarZip($f['tmp_name'], (string) $f['name'], Cuenta::id());
            Estandar::escoger(Cuenta::id(), (int) $r['estandar']['id']);
            flash("Importado «{$r['estandar']['nombre']}»: {$r['resumen']}. Ya puedes escanear con él." . ($r['avisos'] ? ' Avisos: ' . implode(' · ', $r['avisos']) : ''), $r['avisos'] ? 'info' : 'ok');
        } catch (\InvalidArgumentException $e) { flash('No se importó: ' . $e->getMessage(), 'error'); }
        $this->redirect('/csd/estandares');
    }

    public function exportarEstandar(): void
    {
        $e = DB::one('SELECT * FROM estandares WHERE id = ? AND cuenta_id = ?', [$this->id(), Cuenta::id()]);
        if (!$e) { flash('Ese estándar no es de esta cuenta.', 'error'); $this->redirect('/csd/estandares'); }
        $f = Estandar::exportarZip((int) $e['id']);
        Auth::evento('estandar_exportado', $e['nombre']);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $e['nombre']) . '.zip"');
        header('Content-Length: ' . filesize($f));
        readfile($f); @unlink($f); exit;
    }

    public function eliminarEstandar(): void
    {
        $e = DB::one('SELECT * FROM estandares WHERE id = ? AND cuenta_id = ?', [$this->id(), Cuenta::id()]);
        if (!$e) { flash('Ese estándar no es de esta cuenta (los CIS incluidos no se borran).', 'error'); $this->redirect('/csd/estandares'); }
        if (trim((string) $this->input('confirmar')) !== $e['nombre']) { flash("No se eliminó: para confirmar escribe exactamente «{$e['nombre']}».", 'error'); $this->redirect('/csd/estandares'); }
        [, $n] = Estandar::eliminar((int) $e['id'], Cuenta::id());
        flash("Se eliminó «{$e['nombre']}»: {$n['csd_catalogo']} controles, {$n['csd_mediciones']} mediciones y {$n['csd_exclusiones']} exclusiones.");
        $this->redirect('/csd/estandares');
    }

    /** Diferencias por línea (LCS); suficiente para archivos de cientos de líneas */
    private static function diff(string $a, string $b): array
    {
        $x = explode("\n", $a); $y = explode("\n", $b); $n = count($x); $m = count($y);
        // recorta lo común al inicio y al final para que el LCS sea chico
        $ini = 0; while ($ini < $n && $ini < $m && $x[$ini] === $y[$ini]) $ini++;
        $fin = 0; while ($fin < $n - $ini && $fin < $m - $ini && $x[$n - 1 - $fin] === $y[$m - 1 - $fin]) $fin++;
        $xs = array_slice($x, $ini, $n - $ini - $fin); $ys = array_slice($y, $ini, $m - $ini - $fin);
        if (count($xs) * count($ys) > 4_000_000) return [['!', 'El cambio es demasiado grande para mostrar el detalle.', 0]];
        $L = array_fill(0, count($xs) + 1, array_fill(0, count($ys) + 1, 0));
        for ($i = count($xs) - 1; $i >= 0; $i--) for ($j = count($ys) - 1; $j >= 0; $j--)
            $L[$i][$j] = $xs[$i] === $ys[$j] ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
        $out = [];
        for ($k = max(0, $ini - 3); $k < $ini; $k++) $out[] = [' ', $x[$k], $k + 1];
        $i = $j = 0;
        while ($i < count($xs) || $j < count($ys)) {
            if ($i < count($xs) && $j < count($ys) && $xs[$i] === $ys[$j]) { $out[] = [' ', $xs[$i], $ini + $j + 1]; $i++; $j++; }
            elseif ($j < count($ys) && ($i >= count($xs) || $L[$i][$j + 1] >= $L[$i + 1][$j])) { $out[] = ['+', $ys[$j], $ini + $j + 1]; $j++; }
            else { $out[] = ['-', $xs[$i], null]; $i++; }
        }
        for ($k = 0; $k < min(3, $fin); $k++) $out[] = [' ', $y[$m - $fin + $k], $m - $fin + $k + 1];
        return $out;
    }
}
