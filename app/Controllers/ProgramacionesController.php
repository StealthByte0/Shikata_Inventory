<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Ambientes, Estandar, Programador, Salud};

/** Programaciones: corridas de solo lectura que Shikata lanza sola (inventario, healthcheck, descubrimiento, CSD, cuentas, CVE) */
class ProgramacionesController extends Controller
{
    public function index(): void
    {
        $id = Cuenta::id();
        $cand = Programador::candidatos($id);
        $sitios = []; $porSitio = []; $porAmb = [];
        foreach ($cand as $s) {
            $sitios[$s['sk']] = $s['sitio_n'];
            $porSitio[$s['sk']] = ($porSitio[$s['sk']] ?? 0) + 1;
            $a = (string) ($s['amb']['clave'] ?? '') ?: '-'; $porAmb[$a] = ($porAmb[$a] ?? 0) + 1;
        }
        $amb = Ambientes::catalogo($id);
        $progs = DB::all('SELECT p.*, c.nombre cred_nombre, c.usuario cred_usuario, co.estado corrida_estado, u.usuario autor
                          FROM programaciones p LEFT JOIN credenciales c ON c.id = p.credencial_id LEFT JOIN corridas co ON co.id = p.ultima_corrida_id
                          LEFT JOIN app_usuarios u ON u.id = p.creado_por WHERE p.cuenta_id = ? ORDER BY p.activo DESC, p.proxima, p.nombre', [$id]);
        foreach ($progs as &$p) {
            [$ids, $fuera] = Programador::objetivo($p, $cand);
            $p['n_obj'] = Programador::TIPOS[$p['tipo']][3] ?? false ? count($ids) : null; $p['n_fuera'] = $fuera;
            $p['alcance_txt'] = Programador::alcanceTexto($p, $sitios, $amb);
            $p['horario'] = Programador::describir($p['cron']);
        }
        unset($p);
        $this->render('programaciones/index', ['titulo' => 'Programaciones', 'progs' => $progs, 'sitios' => $sitios, 'porSitio' => $porSitio, 'porAmb' => $porAmb, 'amb' => $amb,
            'cand' => array_map(fn($s) => ['id' => (int) $s['id'], 'n' => $s['hostname'] ?: $s['vm'], 'p' => (int) (bool) $s['prod']], array_values(array_filter($cand, fn($s) => !$s['motivo']))),
            'creds' => DB::all('SELECT id, nombre, usuario, become FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, nombre', [$id]),
            'estandares' => Estandar::lista($id), 'latido' => Programador::latido(),
            'corridas' => DB::all("SELECT c.id, c.tipo, c.estado, c.inicio, c.fin, c.resumen, p.nombre prog FROM corridas c JOIN programaciones p ON p.id = json_extract(c.parametros, '$.programacion_id')
                                   WHERE c.cuenta_id = ? ORDER BY c.id DESC LIMIT 15", [$id])]);
    }

    /** Vista previa del horario (AJAX desde el formulario) */
    public function horario(): void
    {
        try { $this->json(['ok' => true, 'texto' => Programador::describir((string) $this->input('cron')), 'proximas' => Programador::proximas((string) $this->input('cron'))]); }
        catch (\InvalidArgumentException $e) { $this->json(['ok' => false, 'error' => $e->getMessage()]); }
    }

    public function guardar(): void
    {
        $cuenta = Cuenta::id(); $pid = $this->id();
        $volver = fn($m) => [flash($m, 'error'), $this->redirect('/programaciones')];
        $antes = $pid ? DB::one('SELECT * FROM programaciones WHERE id = ? AND cuenta_id = ?', [$pid, $cuenta]) : null;
        if ($pid && !$antes) $volver('Esa programación no existe en esta cuenta.');
        $tipo = (string) $this->input('tipo');
        if (!isset(Programador::TIPOS[$tipo])) $volver('Escoge qué se va a correr.');
        $nombre = mb_substr((string) $this->input('nombre'), 0, 80) ?: Programador::TIPOS[$tipo][0];
        $cron = preg_replace('/\s+/', ' ', (string) $this->input('cron'));
        try { if (!Programador::siguiente($cron)) $volver('Ese horario nunca se cumple.'); } catch (\InvalidArgumentException $e) { $volver('Horario: ' . $e->getMessage()); }
        $cred = (int) $this->input('credencial_id');
        if ($cred && !DB::one('SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ? AND activo = 1', [$cred, $cuenta])) $volver('Esa credencial no existe o está inactiva.');
        // alcance
        $modo = (string) $this->input('alcance'); if (!isset(Programador::ALCANCES[$modo]) || !Programador::TIPOS[$tipo][3]) $modo = 'todos';
        $val = array_values(array_unique(array_filter(array_map('strval', (array) ($_POST['valores_' . $modo] ?? [])), 'strlen')));
        if ($modo === 'lista') $val = array_map('strval', array_map('intval', $val));
        if ($modo !== 'todos' && !$val) $volver('Marca al menos un ' . ['sitios' => 'sitio', 'ambientes' => 'ambiente', 'lista' => 'servidor'][$modo] . '.');
        $prod = (int) (bool) $this->input('incluir_prod');
        if ($prod && !$this->input('prod_ok')) $volver('Para incluir producción confirma que tienes autorización para entrar (aunque sea solo lectura) cada vez que corra.');
        $par = match ($tipo) {
            'sal' => ['modo' => isset(Salud::MODOS[$m = (string) $this->input('sal_modo')]) ? $m : 'todo', 'sudo' => (int) (bool) $this->input('sal_sudo')],
            'csd' => ['estandar_id' => (int) $this->input('estandar_id') ?: null],
            'dep' => ['muestras' => isset(\App\Services\Dependencias::MUESTRAS[$m = (int) $this->input('dep_muestras')]) ? $m : 6, 'sudo' => (int) (bool) $this->input('dep_sudo')],
            default => [],
        };
        $d = ['nombre' => $nombre, 'tipo' => $tipo, 'parametros' => json_encode($par), 'alcance' => json_encode(['modo' => $modo, 'valores' => $val]),
              'incluir_prod' => $prod, 'credencial_id' => $cred ?: null, 'cron' => $cron, 'notas' => mb_substr((string) $this->input('notas'), 0, 500) ?: null,
              'proxima' => Programador::siguiente($cron)->format('Y-m-d H:i:s'), 'pendiente_desde' => null, 'actualizado_en' => date('Y-m-d H:i:s')];
        if ($antes) DB::update('programaciones', $pid, $d);
        else $pid = DB::insert('programaciones', $d + ['cuenta_id' => $cuenta, 'activo' => 1, 'creado_por' => Auth::usuario()['id'] ?? null]);
        Auth::evento('programacion', ($antes ? 'editó' : 'creó') . " «{$nombre}» (" . Programador::describir($cron) . ')' . ($prod ? ' · INCLUYE PRODUCCIÓN' : ''));
        flash("Programación «{$nombre}» guardada: " . Programador::describir($cron) . '. Próxima: ' . fecha($d['proxima'], true) . '.');
        $this->redirect('/programaciones');
    }

    private function una(): array
    {
        $p = DB::one('SELECT * FROM programaciones WHERE id = ? AND cuenta_id = ?', [$this->id(), Cuenta::id()]);
        if (!$p) { flash('Esa programación no existe en esta cuenta.', 'error'); $this->redirect('/programaciones'); }
        return $p;
    }

    public function activar(): void
    {
        $p = $this->una(); $on = $p['activo'] ? 0 : 1;
        DB::update('programaciones', (int) $p['id'], ['activo' => $on, 'pendiente_desde' => null, 'actualizado_en' => date('Y-m-d H:i:s'),
            'proxima' => $on ? Programador::siguiente($p['cron'])?->format('Y-m-d H:i:s') : $p['proxima']]);
        Auth::evento('programacion', ($on ? 'activó' : 'pausó') . " «{$p['nombre']}»");
        flash("«{$p['nombre']}» " . ($on ? 'activada' : 'en pausa') . '.');
        $this->redirect('/programaciones');
    }

    public function borrar(): void
    {
        $p = $this->una();
        DB::run('DELETE FROM programaciones WHERE id = ?', [$p['id']]);
        Auth::evento('programacion', "borró «{$p['nombre']}»");
        flash("Programación «{$p['nombre']}» borrada (sus corridas anteriores se quedan en el historial).");
        $this->redirect('/programaciones');
    }

    /** Correr ahora, sin esperar al horario (no mueve la próxima) */
    public function ahora(): void
    {
        $p = $this->una();
        try { [$c, $msg] = Programador::lanzar($p, true); }
        catch (\RuntimeException $e) { flash($e->getMessage(), 'error'); $this->redirect('/programaciones'); }
        DB::update('programaciones', (int) $p['id'], ['ultima_ejecucion' => date('Y-m-d H:i:s'), 'ultima_corrida_id' => $c, 'ultimo_resultado' => $c ? "$msg (a mano)" : "no se lanzó: $msg"]);
        if (!$c) { flash("No se lanzó: $msg", 'error'); $this->redirect('/programaciones'); }
        flash("«{$p['nombre']}» lanzada: $msg.");
        $this->redirect(strtok(Programador::urlCorrida($p['tipo'], $c), '?'), ['id' => $c]);
    }
}
