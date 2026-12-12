<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{CisAplicar, Csd, Oscap, Progreso, Trabajos};

/** Aplicar CIS Nivel 1 / 2 con OpenSCAP: perfiles editables desde la web, simular → canario → aplicar en bloques */
class CisController extends Controller
{
    public function index(): void
    {
        $id = Cuenta::id();
        Csd::usar(DB::one("SELECT * FROM estandares WHERE clave = 'cis-l1'"));
        $srv = Csd::medibles($id);
        $vers = CisAplicar::versiones();
        // Último % CIS (Nivel 1 o 2) por servidor
        $cis = [];
        foreach (DB::all("SELECT m.servidor_id, m.pct, m.fecha, e.clave FROM csd_mediciones m JOIN estandares e ON e.id = m.estandar_id
                          WHERE m.cuenta_id = ? AND m.estado = 'ok' AND e.motor = 'openscap' ORDER BY m.id", [$id]) as $m) $cis[$m['servidor_id']][$m['clave']] = $m;
        foreach ($srv as &$s) { $s['sk'] = Csd::sitioClave($s); $s['sitio_n'] = Csd::sitioNombre($s['sk'], $s); $s['cubierto'] = in_array((int) $s['ver'], $vers, true); } unset($s);
        $creds = DB::all("SELECT id, nombre, usuario, auth, become, bastion_id FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, nombre", [$id]);
        $this->render('cis/index', ['titulo' => 'Aplicar CIS', 'srv' => array_values(array_filter($srv, fn($s) => !$s['motivo'])), 'cis' => $cis, 'ult' => CisAplicar::ultimas($id),
            'perfiles' => CisAplicar::perfiles($id), 'creds' => $creds, 'vers' => $vers,
            // Para avisar en pantalla (el servidor vuelve a revisar al lanzar): simulaciones vigentes por servidor y perfiles ya aplicados en un canario
            'simOk' => array_reduce(DB::all("SELECT DISTINCT servidor_id, firma FROM cis_aplicaciones WHERE cuenta_id = ? AND modo = 'simular' AND estado = 'ok' AND fecha >= datetime('now','localtime', ?)",
                [$id, '-' . CisAplicar::VIGENCIA_SIM . ' days']), function ($c, $r) { $c[$r['servidor_id']][] = $r['firma']; return $c; }, []),
            'canarios' => array_column(DB::all("SELECT DISTINCT firma FROM cis_aplicaciones WHERE cuenta_id = ? AND modo = 'aplicar' AND estado = 'ok'", [$id]), 'firma'),
            'enCurso' => DB::one("SELECT id FROM corridas WHERE cuenta_id = ? AND tipo = 'cis' AND estado IN ('en_cola','corriendo') ORDER BY id DESC", [$id]),
            'corridas' => DB::all("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.cuenta_id = ? AND c.tipo = 'cis' ORDER BY c.id DESC LIMIT 10", [$id])]);
    }

    public function lanzar(): void
    {
        $cuenta = Cuenta::id();
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['servidores'] ?? [])))));
        $p = CisAplicar::perfil($cuenta, (string) $this->input('perfil'));
        $aplicar = $this->input('modo') === 'aplicar';
        $prod = (bool) $this->input('prod'); $crq = trim((string) $this->input('crq'));
        $cred = (int) $this->input('credencial_id');
        $volver = fn($m) => [flash($m, 'error'), $this->redirect('/cis')];
        if (!$ids) $volver('Marca al menos un servidor.');
        if (!$p) $volver('Escoge un perfil.');
        if ($aplicar && !puede('admin')) $volver('Aplicar CIS cambia los servidores: solo un administrador puede hacerlo. Tú puedes simular.');
        if ($cred && !DB::one("SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ? AND activo = 1 AND become <> 'ninguno'", [$cred, $cuenta])) $volver('Esa credencial no existe, está inactiva o no tiene sudo.');
        Csd::usar(DB::one('SELECT * FROM estandares WHERE clave = ?', [CisAplicar::BASES[$p['base']]['estandar']]));
        $medibles = array_column(Csd::medibles($cuenta), null, 'id');
        $hayProd = array_filter($ids, fn($i) => !empty($medibles[$i]['prod']));
        if ($hayProd && !$prod) $volver(count($hayProd) . ' servidor(es) de producción: confirma la autorización o quítalos.');
        if ($hayProd && $aplicar && !preg_match('/^[A-Za-z]{0,6}\d{3,}/', $crq)) $volver('Para aplicar en producción escribe el número de CRQ (cambio aprobado).');
        if ($aplicar && ($no = CisAplicar::candados($cuenta, $ids, $p))) $volver('No se aplica todavía: ' . implode(' · ', array_slice($no, 0, 6)) . (count($no) > 6 ? ' …' : ''));
        if ($aplicar && !in_array(strtoupper(trim((string) $this->input('confirmar'))), ['APLICAR', 'APPLY'], true))   // «APPLY» en la interfaz en inglés $volver('Para aplicar escribe APLICAR en la confirmación.');
        try {
            $c = Trabajos::lanzar($cuenta, 'cis', ['servidores' => $ids, 'perfil' => $p['clave'], 'modo' => $aplicar ? 'aplicar' : 'simular', 'prod' => $prod ? 1 : 0,
                'credencial_id' => $cred ?: null, 'crq' => $crq ?: null, 'bloque' => max(1, min(20, (int) $this->input('bloque', 5)))]);
        } catch (\RuntimeException $e) { $volver($e->getMessage()); }
        if ($hayProd) Auth::evento('cis_produccion', ($aplicar ? 'APLICAR' : 'simular') . " «{$p['nombre']}» en " . count($hayProd) . " servidor(es) de producción, corrida #$c" . ($crq ? " CRQ $crq" : ''));
        $this->redirect('/cis/corrida', ['id' => $c]);
    }

    public function corrida(): void
    {
        $c = DB::one("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.id = ? AND c.cuenta_id = ? AND c.tipo = 'cis'", [$this->id(), Cuenta::id()]);
        if (!$c) { flash('Esa corrida no existe en esta cuenta.', 'error'); $this->redirect('/cis'); }
        $par = json_decode((string) $c['parametros'], true) ?: [];
        $this->render('cis/corrida', ['titulo' => (($par['modo'] ?? '') === 'aplicar' ? 'Aplicar' : 'Simular') . " CIS #{$c['id']}", 'c' => $c, 'par' => $par,
            'p' => CisAplicar::perfil(Cuenta::id(), (string) ($par['perfil'] ?? '')), 'cat' => CisAplicar::catalogo(),
            'apl' => DB::all('SELECT * FROM cis_aplicaciones WHERE corrida_id = ? ORDER BY host', [$c['id']])]);
    }

    public function progreso(): void
    {
        Trabajos::limpiarHuerfanas();
        $c = DB::one("SELECT * FROM corridas WHERE id = ? AND cuenta_id = ? AND tipo = 'cis'", [$this->id(), Cuenta::id()]);
        if (!$c) $this->json(['ok' => false], 404);
        $this->json(['ok' => true, 'estado' => $c['estado'], 'resumen' => error_humano($c['resumen']), 'p' => Progreso::leer($c),
            'apl' => DB::all('SELECT id, servidor_id, estado, modo, pct_antes, pct_despues, error, por_corregir, corregidas, fallidas FROM cis_aplicaciones WHERE corrida_id = ?', [$c['id']]),
            'log' => (string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")]);
    }

    // ------------------------------------------------------------------ perfiles

    public function perfiles(): void
    {
        $this->render('cis/perfiles', ['titulo' => 'Perfiles CIS', 'perfiles' => CisAplicar::perfiles(Cuenta::id())]);
    }

    public function perfil(): void
    {
        $cuenta = Cuenta::id(); $clave = (string) $this->input('c');
        $p = $clave !== '' ? CisAplicar::perfil($cuenta, $clave) : null;
        if ($clave !== '' && !$p) { flash('Ese perfil no existe.', 'error'); $this->redirect('/cis/perfiles'); }
        $base = $p['base'] ?? (in_array($this->input('base'), ['l1', 'l2'], true) ? $this->input('base') : 'l1');
        // «Nuevo» parte de la base sin las riesgosas; los de base no se editan: se guardan como copia
        $p ??= ['clave' => '', 'id' => null, 'nombre' => '', 'base' => $base, 'excluidas' => CisAplicar::porDefecto($base), 'notas' => ''];
        $this->render('cis/perfil', ['titulo' => $p['id'] ? 'Perfil CIS · ' . $p['nombre'] : 'Nuevo perfil CIS', 'p' => $p, 'cat' => CisAplicar::catalogo(), 'vers' => CisAplicar::versiones()]);
    }

    public function guardarPerfil(): void
    {
        $cuenta = Cuenta::id();
        $id = (int) $this->input('id'); $nombre = trim((string) $this->input('nombre')); $base = (string) $this->input('base');
        if (!isset(CisAplicar::BASES[$base])) $base = 'l1';
        $cat = CisAplicar::catalogo();
        $ex = array_values(array_unique(array_filter((array) json_decode((string) $this->input('excluidas'), true), fn($r) => is_string($r) && isset($cat[$r]) && $cat[$r][$base])));
        sort($ex);
        if ($nombre === '') { flash('Ponle nombre al perfil.', 'error'); $this->redirect('/cis/perfil', array_filter(['c' => $id ? "p$id" : null, 'base' => $base])); }
        if (DB::val('SELECT id FROM cis_perfiles WHERE cuenta_id = ? AND nombre = ? AND id <> ?', [$cuenta, $nombre, $id])) { flash('Ya hay un perfil con ese nombre.', 'error'); $this->redirect('/cis/perfil', array_filter(['c' => $id ? "p$id" : null, 'base' => $base])); }
        $d = ['nombre' => mb_substr($nombre, 0, 120), 'base' => $base, 'excluidas' => json_encode($ex), 'notas' => mb_substr(trim((string) $this->input('notas')), 0, 2000) ?: null];
        if ($id && DB::val('SELECT id FROM cis_perfiles WHERE id = ? AND cuenta_id = ?', [$id, $cuenta])) DB::update('cis_perfiles', $id, $d + ['actualizado_en' => date('Y-m-d H:i:s')]);
        else $id = DB::insert('cis_perfiles', $d + ['cuenta_id' => $cuenta, 'creado_por' => Auth::usuario()['usuario'] ?? null]);
        $p = CisAplicar::perfil($cuenta, "p$id");
        Auth::evento('cis_perfil', "«{$p['nombre']}»: aplica {$p['aplica']} de {$p['total']} reglas ({$p['base']})");
        flash("Perfil guardado: aplica {$p['aplica']} de {$p['total']} reglas de " . CisAplicar::BASES[$base]['nombre'] . '. Si ya lo habías simulado, simúlalo de nuevo antes de aplicar.');
        $this->redirect('/cis/perfil', ['c' => "p$id"]);
    }

    public function borrarPerfil(): void
    {
        $p = DB::one('SELECT * FROM cis_perfiles WHERE id = ? AND cuenta_id = ?', [$this->id(), Cuenta::id()]);
        if ($p) { DB::run('DELETE FROM cis_perfiles WHERE id = ?', [$p['id']]); Auth::evento('cis_perfil', "Borró «{$p['nombre']}»"); flash("Perfil «{$p['nombre']}» eliminado."); }
        $this->redirect('/cis/perfiles');
    }

    /** Descarga el tailoring XCCDF del perfil (para revisarlo o usarlo con oscap a mano) */
    public function tailoring(): void
    {
        $p = CisAplicar::perfil(Cuenta::id(), (string) $this->input('c'));
        $v = (int) $this->input('v', 9);
        if (!$p || !in_array($v, CisAplicar::versiones(), true)) { flash('Perfil o versión inválidos.', 'error'); $this->redirect('/cis/perfiles'); }
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="tailoring_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $p['nombre']) . "_rhel$v.xml\"");
        echo CisAplicar::tailoring($p, $v); exit;
    }

    /** Respaldo de /etc tomado antes de aplicar (solo admin) */
    public function respaldo(): void
    {
        $a = DB::one('SELECT * FROM cis_aplicaciones WHERE id = ? AND cuenta_id = ?', [$this->id(), Cuenta::id()]);
        $f = $a['respaldo'] ?? null;
        if (!$f || !is_file($f) || !str_starts_with(realpath($f), realpath(BASE_PATH . '/storage/cis/respaldos'))) { flash('No hay respaldo para esa aplicación.', 'error'); $this->redirect('/cis'); }
        Auth::evento('cis_respaldo', "Descargó el respaldo de /etc de {$a['host']} (aplicación {$a['id']})");
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $a['host']) . '_etc_antes_cis_' . date('Ymd_Hi', strtotime($a['fecha'])) . '.tgz"');
        header('Content-Length: ' . filesize($f));
        readfile($f); exit;
    }
}
