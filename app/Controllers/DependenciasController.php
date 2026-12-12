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
