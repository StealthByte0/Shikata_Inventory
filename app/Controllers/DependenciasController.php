<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Dependencias, Descubrimiento, Mapa, Progreso, Trabajos};

/** Dependencias de aplicaciones: quién se comunica con quién, por qué puerto y con qué servicio (ss, solo lectura) */
class DependenciasController extends Controller
{
    private function filtros(): array
    {
        return ['gestion' => (bool) $this->input('gestion'), 'sitio' => (string) $this->input('sitio', ''), 'min' => max(1, (int) $this->input('min', 1)),
                'srv' => (int) $this->input('srv') ?: null, 'saltos' => max(1, min(3, (int) $this->input('saltos', 1)))];
    }

    /** Mapa de comunicación */
    public function index(): void
    {
        $cuenta = Cuenta::id(); $f = $this->filtros();
        $g = Dependencias::grafo($cuenta, $f);
        $ult = Dependencias::ultimos($cuenta);
        $this->render('dependencias/index', ['titulo' => 'Dependencias de aplicaciones', 'f' => $f, 'g' => $g, 'pan' => Dependencias::panorama($cuenta, $g['fl']),
            'activos' => (int) DB::val("SELECT COUNT(*) FROM servidores WHERE cuenta_id = ? AND estado = 'activo'", [$cuenta]),
            'srvF' => $f['srv'] ? DB::one('SELECT id, hostname FROM servidores WHERE id = ? AND cuenta_id = ?', [$f['srv'], $cuenta]) : null,
            'sitios' => array_values(array_unique(array_column(Mapa::servidoresBase($cuenta), 'sitio'))),
            'kpi' => ['escaneados' => count(array_filter($ult, fn($e) => $e['estado'] === 'ok')), 'flujos' => (int) DB::val('SELECT COUNT(*) FROM dep_flujos WHERE cuenta_id = ?', [$cuenta]),
                      'fotos' => array_sum(Dependencias::fotos($cuenta)), 'desde' => DB::val('SELECT MIN(primera) FROM dep_flujos WHERE cuenta_id = ?', [$cuenta])]]);
    }

    /** Tabla de flujos (y CSV) */
    public function flujos(): void
    {
        $cuenta = Cuenta::id(); $f = $this->filtros();
        $rows = array_values(array_filter(Dependencias::flujos($cuenta), fn($x) => ($f['gestion'] || !$x['gestion']) && $x['vistas'] >= $f['min']
            && (!$f['srv'] || $x['o'] === 's' . $f['srv'] || $x['d'] === 's' . $f['srv'])));
        if ($this->input('csv')) {
            Auth::evento('dep_reporte', 'flujos csv');
            $this->csv('shikata_dependencias_' . date('Ymd_Hi') . '.csv', ['Origen', 'Proceso origen', 'Destino', 'Puerto', 'Servicio', 'Proceso destino', 'Fotos', 'Primera vez', 'Última vez', 'Gestión/monitoreo', 'Visto desde'],
                array_map(fn($x) => [$x['o_nombre'], $x['proc_cli'], $x['d_nombre'], $x['puerto'], $x['servicio'], $x['proc_srv'], $x['vistas'], $x['primera'], $x['ultima'], $x['gestion'] ? 'sí' : 'no', implode(' y ', $x['desde'])], $rows));
        }
        $this->render('dependencias/flujos', ['titulo' => 'Dependencias · flujos', 'f' => $f, 'rows' => $rows, 'fn' => Dependencias::funciones($cuenta, $rows), 'fotos' => Dependencias::fotos($cuenta)]);
    }

    /** Servidores para escanear y corridas */
    public function servidores(): void
    {
        $id = Cuenta::id();
        $srv = Descubrimiento::escaneables($id); $ult = Dependencias::ultimos($id);
        usort($srv, fn($a, $b) => [isset($ult[$a['id']]) ? 0 : 1, strtolower($a['hostname'])] <=> [isset($ult[$b['id']]) ? 0 : 1, strtolower($b['hostname'])]);
        $this->render('dependencias/servidores', ['titulo' => 'Dependencias · servidores', 'srv' => array_values(array_filter($srv, fn($s) => !$s['motivo'] || isset($ult[$s['id']]))),
            'ult' => $ult, 'fotos' => Dependencias::fotos($id),
            'creds' => DB::all('SELECT id, nombre, usuario, auth, become FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, nombre', [$id]),
            'enCurso' => DB::one("SELECT id FROM corridas WHERE cuenta_id = ? AND tipo = 'dep' AND estado IN ('en_cola','corriendo') ORDER BY id DESC", [$id]),
            'corridas' => DB::all("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.cuenta_id = ? AND c.tipo = 'dep' ORDER BY c.id DESC LIMIT 8", [$id])]);
    }

    /** Impacto de un servidor: de qué depende y quién depende de él */
    public function servidor(): void
    {
        $cuenta = Cuenta::id(); $sid = $this->id();
        $s = DB::one('SELECT * FROM servidores WHERE id = ? AND cuenta_id = ?', [$sid, $cuenta]);
        if (!$s) { flash('Ese servidor no existe en esta cuenta.', 'error'); $this->redirect('/dependencias'); }
        $gest = (bool) $this->input('gestion');
        $this->render('dependencias/servidor', ['titulo' => 'Dependencias · ' . $s['hostname'], 's' => $s, 'gest' => $gest,
            'imp' => ($imp = Dependencias::impacto($cuenta, $sid, $gest)), 'mono' => Dependencias::mono($cuenta, $sid, $imp, $s['hostname']), 'g' => Dependencias::grafo($cuenta, ['srv' => $sid, 'saltos' => 1, 'gestion' => $gest]),
            'ult' => Dependencias::ultimos($cuenta)[$sid] ?? null, 'fotos' => Dependencias::fotos($cuenta)[$sid] ?? 0,
            'hist' => DB::all('SELECT * FROM dep_escaneos WHERE cuenta_id = ? AND servidor_id = ? ORDER BY id DESC LIMIT 10', [$cuenta, $sid])]);
    }

    /** Hallazgos: cruces PROD ↔ no PROD, protocolos en claro, fuera del inventario, puertos sin identificar y lo nuevo */
    public function hallazgos(): void
    {
        $cuenta = Cuenta::id(); $gest = (bool) $this->input('gestion');
        $this->render('dependencias/hallazgos', ['titulo' => 'Dependencias · hallazgos', 'h' => Dependencias::hallazgos($cuenta, $gest), 'gest' => $gest]);
    }

    /** Nombrar un puerto (catálogo de la cuenta) o quitarle el nombre */
    public function puerto(): void
    {
        $cuenta = Cuenta::id(); $p = (int) $this->input('puerto');
        if ($p < 1 || $p > 65535) { flash('Puerto inválido.', 'error'); $this->redirect('/dependencias/hallazgos'); }
        if ($this->input('quitar')) {
            DB::run('DELETE FROM dep_puertos WHERE cuenta_id = ? AND puerto = ?', [$cuenta, $p]);
            Auth::evento('dep_puerto', "Quitó el nombre del puerto $p");
            flash("El puerto $p vuelve a nombrarse solo.", 'success');
        } else {
            $nom = trim(mb_substr((string) $this->input('nombre', ''), 0, 80));
            if ($nom === '') { flash('Escribe el nombre del servicio.', 'error'); $this->redirect('/dependencias/hallazgos#puertos'); }
            $g = $this->input('gestion_p') ? 1 : 0; $nota = trim(mb_substr((string) $this->input('nota', ''), 0, 300)) ?: null;
            DB::run('INSERT INTO dep_puertos (cuenta_id, puerto, nombre, gestion, nota, usuario) VALUES (?,?,?,?,?,?)
                     ON CONFLICT (cuenta_id, puerto) DO UPDATE SET nombre = excluded.nombre, gestion = excluded.gestion, nota = excluded.nota, usuario = excluded.usuario, fecha = datetime(\'now\',\'localtime\')',
                [$cuenta, $p, $nom, $g, $nota, Auth::usuario()['usuario'] ?? null]);
            Auth::evento('dep_puerto', "Puerto $p = «{$nom}»" . ($g ? ' (gestión)' : ''));
            flash("Listo: el puerto $p ahora se llama «{$nom}».", 'success');
        }
        $this->redirect('/dependencias/hallazgos#puertos');
    }

    /** Aceptar un hallazgo con su motivo, o quitar la aceptación */
    public function aceptar(): void
    {
        $cuenta = Cuenta::id(); $clave = (string) $this->input('clave', '');
        $tipo = strtok($clave, ':');
        if (!in_array($tipo, ['cruce', 'claro', 'ext'], true) || strlen($clave) > 200) { flash('Hallazgo inválido.', 'error'); $this->redirect('/dependencias/hallazgos'); }
        $ancla = ['cruce' => 'cruces', 'claro' => 'claro', 'ext' => 'ext'][$tipo];
        if ($this->input('quitar')) {
            DB::run('DELETE FROM dep_aceptados WHERE cuenta_id = ? AND clave = ?', [$cuenta, $clave]);
            Auth::evento('dep_aceptado', "Quitó la aceptación de $clave");
            flash('Se quitó la aceptación: vuelve a contar como hallazgo.', 'success');
        } else {
            $motivo = trim(mb_substr((string) $this->input('motivo', ''), 0, 500));
            if (mb_strlen($motivo) < 5) { flash('Escribe el motivo (por qué es aceptable): queda en la bitácora.', 'error'); $this->redirect("/dependencias/hallazgos#$ancla"); }
            $titulo = trim(mb_substr((string) $this->input('titulo', ''), 0, 200)) ?: null;
            DB::run('INSERT INTO dep_aceptados (cuenta_id, clave, tipo, titulo, motivo, usuario) VALUES (?,?,?,?,?,?)
                     ON CONFLICT (cuenta_id, clave) DO UPDATE SET motivo = excluded.motivo, titulo = excluded.titulo, usuario = excluded.usuario, fecha = datetime(\'now\',\'localtime\')',
                [$cuenta, $clave, $tipo, $titulo, $motivo, Auth::usuario()['usuario'] ?? null]);
            Auth::evento('dep_aceptado', "Aceptó " . ($titulo ?? $clave) . ": $motivo");
            flash('Aceptado: ya no cuenta como hallazgo abierto.', 'success');
        }
        $this->redirect("/dependencias/hallazgos#$ancla");
    }

    public function lanzar(): void
    {
        $cuenta = Cuenta::id();
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['servidores'] ?? [])))));
        $prod = (bool) $this->input('prod'); $cred = (int) $this->input('credencial_id');
        $muestras = array_key_exists((int) $this->input('muestras'), Dependencias::MUESTRAS) ? (int) $this->input('muestras') : 6;
        $volver = fn($m) => [flash($m, 'error'), $this->redirect('/dependencias/servidores')];
        if (!$ids) $volver('Marca al menos un servidor.');
        if ($cred && !DB::one('SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ? AND activo = 1', [$cred, $cuenta])) $volver('Esa credencial no existe o está inactiva.');
        $esc = array_column(Descubrimiento::escaneables($cuenta), null, 'id');
        $hayProd = array_filter($ids, fn($i) => !empty($esc[$i]['prod']));
        if ($hayProd && !$prod) $volver(count($hayProd) . ' servidor(es) de producción: confirma que tienes autorización (aunque sea solo lectura) o quítalos.');
        try { $c = Trabajos::lanzar($cuenta, 'dep', ['servidores' => $ids, 'prod' => $prod ? 1 : 0, 'credencial_id' => $cred ?: null, 'muestras' => $muestras, 'sudo' => $this->input('sudo') ? 1 : 0]); }
        catch (\RuntimeException $e) { $volver($e->getMessage()); }
        if ($hayProd) Auth::evento('dep_produccion', 'Dependencias (solo lectura) en ' . count($hayProd) . " servidor(es) de producción, corrida #$c");
        $this->redirect('/dependencias/corrida', ['id' => $c]);
    }

    public function corrida(): void
    {
        $c = DB::one("SELECT c.*, u.usuario FROM corridas c LEFT JOIN app_usuarios u ON u.id = c.usuario_id WHERE c.id = ? AND c.cuenta_id = ? AND c.tipo = 'dep'", [$this->id(), Cuenta::id()]);
        if (!$c) { flash('Esa corrida no existe en esta cuenta.', 'error'); $this->redirect('/dependencias/servidores'); }
        $par = json_decode((string) $c['parametros'], true) ?: [];
        $cred = !empty($par['credencial_id']) ? DB::one('SELECT nombre, usuario FROM credenciales WHERE id = ?', [(int) $par['credencial_id']]) : null;
        $esc = DB::all('SELECT * FROM dep_escaneos WHERE corrida_id = ? ORDER BY estado DESC, host COLLATE NOCASE', [$c['id']]);
        $this->render('dependencias/corrida', ['titulo' => "Dependencias #{$c['id']}", 'c' => $c, 'par' => $par, 'cred' => $cred, 'esc' => $esc]);
    }

    public function progreso(): void
    {
        Trabajos::limpiarHuerfanas();
        $c = DB::one("SELECT * FROM corridas WHERE id = ? AND cuenta_id = ? AND tipo = 'dep'", [$this->id(), Cuenta::id()]);
        if (!$c) $this->json(['ok' => false]);
        $this->json(['ok' => true, 'estado' => $c['estado'], 'resumen' => error_humano($c['resumen']), 'p' => Progreso::leer($c),
            'log' => (string) @file_get_contents(BASE_PATH . "/storage/corridas/{$c['id']}.log")]);
    }
}
