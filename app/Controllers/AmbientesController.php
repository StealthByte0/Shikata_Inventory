<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{Ambientes, Gcp};

/** Administración → Ambientes: qué vCenter, cluster, proyecto o servidor es Producción, Calidad, Performance, Desarrollo o Sandbox */
class AmbientesController extends Controller
{
    private const TABS = ['resumen', 'vmware', 'gcp', 'nombres', 'servidores', 'catalogo'];

    public function index(): void
    {
        $id = Cuenta::id();
        $tab = in_array($this->input('tab'), self::TABS, true) ? $this->input('tab') : 'resumen';
        $cat = Ambientes::catalogo($id);
        $srv = Ambientes::servidores($id);
        $reglas = DB::all('SELECT * FROM ambiente_reglas WHERE cuenta_id = ? ORDER BY tipo, orden, id', [$id]);
        $porTipo = []; foreach ($reglas as $g) $porTipo[$g['tipo']][$g['vcenter_id'] . '|' . mb_strtolower($g['valor'])] = $g;
        $d = ['titulo' => 'Ambientes', 'tab' => $tab, 'cat' => $cat, 'srv' => $srv, 'reglas' => $porTipo, 'pend' => $_SESSION['amb_pendiente'] ?? null];
        unset($_SESSION['amb_pendiente']);
        // VMware: vCenter → datacenter → cluster con cuántas VMs y cuántos servidores del inventario
        $d['vcenters'] = DB::all('SELECT id, nombre, host FROM vcenters WHERE cuenta_id = ? ORDER BY nombre', [$id]);
        $d['arbol'] = DB::all("SELECT v.vcenter_id, COALESCE(v.datacenter,'') datacenter, COALESCE(v.cluster,'') cluster, COUNT(*) vms, COUNT(s.id) srv
            FROM vm_vmware v LEFT JOIN servidores s ON s.vm_id = v.id WHERE v.cuenta_id = ? AND v.desaparecida_en IS NULL GROUP BY 1, 2, 3 ORDER BY 1, 2, 4 DESC", [$id]);
        $d['proyectos'] = DB::all("SELECT proyecto, MAX(ambiente) ambiente, COUNT(*) vms, COUNT(servidor_id) srv FROM vm_gcp WHERE cuenta_id = ? AND desaparecida_en IS NULL GROUP BY proyecto ORDER BY 2, 1", [$id]);
        $d['gcpAmb'] = DB::all("SELECT ambiente, COUNT(*) vms, COUNT(servidor_id) srv, COUNT(DISTINCT proyecto) proyectos FROM vm_gcp WHERE cuenta_id = ? AND desaparecida_en IS NULL GROUP BY 1 ORDER BY 1", [$id]);
        $d['prefijos'] = self::prefijos($srv);
        $this->render('ambientes/index', $d);
    }

    /** Prefijos de nombre más comunes (sugerencias para patrones): primeras 5 letras */
    private static function prefijos(array $srv): array
    {
        $c = [];
        foreach ($srv as $s) if (preg_match('/^[A-Za-z]{5}/', (string) $s['hostname'], $m)) { $k = strtoupper($m[0]); $c[$k] ??= ['n' => 0, 'amb' => []]; $c[$k]['n']++; $c[$k]['amb'][$s['amb']['clave'] ?? '—'] = ($c[$k]['amb'][$s['amb']['clave'] ?? '—'] ?? 0) + 1; }
        uasort($c, fn($a, $b) => $b['n'] <=> $a['n']);
        return array_slice(array_filter($c, fn($x) => $x['n'] >= 3), 0, 24, true);
    }

    /**
     * Aplica un cambio dentro de una transacción y compara antes/después. Si algún servidor deja de estar protegido (producción)
     * y no viene «confirmo», deshace y pide confirmación con la lista.
     */
    private function aplicar(string $tab, string $que, callable $cambio): void
    {
        $id = Cuenta::id();
        $antes = Ambientes::servidores($id, true);
        $res = null;
        try {
            DB::transaccion(function () use ($id, $antes, $cambio, &$res) {
                $cambio($id);
                Ambientes::olvidar();
                $res = Ambientes::diferencia($antes, Ambientes::servidores($id, true));
                if ($res['pierden'] && !$this->input('confirmo')) throw new \DomainException('confirmar');
            });
        } catch (\DomainException $e) {
            Ambientes::olvidar();
            $post = $_POST; unset($post['_csrf'], $post['confirmo']);
            $_SESSION['amb_pendiente'] = ['accion' => strtok($_SERVER['REQUEST_URI'], '?'), 'post' => $post, 'que' => $que, 'pierden' => $res['pierden'], 'cambian' => $res['cambian'], 'ganan' => count($res['ganan'])];
            $this->redirect('/admin/ambientes', ['tab' => $tab]);
        } catch (\InvalidArgumentException $e) {
            flash($e->getMessage(), 'error'); $this->redirect('/admin/ambientes', ['tab' => $tab]);
        }
        Ambientes::olvidar();
        $txt = "$que: {$res['cambian']} servidor(es) cambiaron de ambiente"
            . ($res['ganan'] ? ', ' . count($res['ganan']) . ' quedan protegidos' : '') . ($res['pierden'] ? ', ' . count($res['pierden']) . ' dejaron de estar protegidos' : '') . '.';
        Auth::evento('ambientes', $txt . ($res['pierden'] ? ' Sin protección: ' . implode(', ', array_slice($res['pierden'], 0, 40)) : ''));
        flash($txt, $res['pierden'] ? 'warning' : 'success');
        $this->redirect('/admin/ambientes', ['tab' => $tab]);
    }

    private function claveValida(int $cuenta, string $k, bool $vacia = true): string
    {
        if ($k === '' && $vacia) return '';
        if (!DB::val('SELECT 1 FROM ambientes WHERE cuenta_id = ? AND clave = ?', [$cuenta, $k])) throw new \InvalidArgumentException('Ese ambiente no existe.');
        return $k;
    }

    /** Una regla de vCenter, datacenter, cluster, proyecto o ambiente GCP. ambiente vacío = quitarla (hereda) */
    public function regla(): void
    {
        $tipo = (string) $this->input('tipo');
        if (!in_array($tipo, ['vcenter', 'datacenter', 'cluster', 'gcp_proyecto', 'gcp_ambiente'], true)) { flash('Tipo de regla no válido.', 'error'); $this->redirect('/admin/ambientes'); }
        $vc = in_array($tipo, ['vcenter', 'datacenter', 'cluster'], true) ? (int) $this->input('vcenter_id') : 0;
        $valor = $tipo === 'vcenter' ? (string) $vc : trim((string) $this->input('valor'));
        $tab = str_starts_with($tipo, 'gcp') ? 'gcp' : 'vmware';
        $amb = (string) $this->input('ambiente');
        $nom = ['vcenter' => 'vCenter', 'datacenter' => 'Datacenter', 'cluster' => 'Cluster', 'gcp_proyecto' => 'Proyecto', 'gcp_ambiente' => 'Ambiente GCP'][$tipo];
        $this->aplicar($tab, "$nom «" . ($tipo === 'vcenter' ? DB::val('SELECT nombre FROM vcenters WHERE id = ?', [$vc]) : $valor) . '» → ' . ($amb ?: 'hereda'), function ($id) use ($tipo, $vc, $valor, $amb) {
            $amb = $this->claveValida($id, $amb);
            if ($vc && !DB::val('SELECT 1 FROM vcenters WHERE id = ? AND cuenta_id = ?', [$vc, $id])) throw new \InvalidArgumentException('Ese vCenter no es de esta cuenta.');
            if ($valor === '') throw new \InvalidArgumentException('Falta el valor.');
            DB::run('DELETE FROM ambiente_reglas WHERE cuenta_id = ? AND tipo = ? AND vcenter_id = ? AND valor = ?', [$id, $tipo, $vc, $valor]);
            if ($amb !== '') DB::run('INSERT INTO ambiente_reglas (cuenta_id, tipo, vcenter_id, valor, ambiente, actualizado_por) VALUES (?,?,?,?,?,?)', [$id, $tipo, $vc, $valor, $amb, Auth::usuario()['usuario'] ?? '']);
        });
    }

    /** Patrón de nombre: agregar (valor + ambiente), quitar (borrar=id) o subir de prioridad (subir=id) */
    public function patron(): void
    {
        if ($b = (int) $this->input('borrar')) {
            $p = DB::one('SELECT * FROM ambiente_reglas WHERE id = ? AND cuenta_id = ? AND tipo = ?', [$b, Cuenta::id(), 'patron']);
            $this->aplicar('nombres', 'Patrón «' . ($p['valor'] ?? '') . '» quitado', fn($id) => DB::run("DELETE FROM ambiente_reglas WHERE id = ? AND cuenta_id = ? AND tipo = 'patron'", [$b, $id]));
        }
        if ($u = (int) $this->input('subir')) {
            $this->aplicar('nombres', 'Prioridad de patrones', function ($id) use ($u) {
                $l = array_column(DB::all("SELECT id FROM ambiente_reglas WHERE cuenta_id = ? AND tipo = 'patron' ORDER BY orden, id", [$id]), 'id');
                $i = array_search($u, $l); if ($i) { [$l[$i - 1], $l[$i]] = [$l[$i], $l[$i - 1]]; }
                foreach ($l as $o => $x) DB::run('UPDATE ambiente_reglas SET orden = ? WHERE id = ?', [$o, $x]);
            });
        }
        $valor = trim((string) $this->input('valor')); $amb = (string) $this->input('ambiente');
        $this->aplicar('nombres', "Patrón «{$valor}» → {$amb}", function ($id) use ($valor, $amb) {
            $amb = $this->claveValida($id, $amb, false);
            if ($valor === '' || @preg_match('~' . str_replace('~', '\~', $valor) . '~i', '') === false) throw new \InvalidArgumentException('La expresión regular no es válida (ejemplo: -perf\\d*$ o ^sbx-).');
            DB::run('DELETE FROM ambiente_reglas WHERE cuenta_id = ? AND tipo = ? AND valor = ?', [$id, 'patron', $valor]);
            DB::run('INSERT INTO ambiente_reglas (cuenta_id, tipo, vcenter_id, valor, ambiente, orden, nota, actualizado_por) VALUES (?,?,0,?,?,?,?,?)',
                [$id, 'patron', $valor, $amb, (int) DB::val("SELECT COALESCE(MAX(orden),0) + 1 FROM ambiente_reglas WHERE cuenta_id = ? AND tipo = 'patron'", [$id]), trim((string) $this->input('nota')), Auth::usuario()['usuario'] ?? '']);
        });
    }

    /** Ajuste manual de varios servidores. ambiente vacío = quitar el ajuste (vuelve a la regla) */
    public function servidores(): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['servidores'] ?? [])))));
        if (!$ids) { flash('Marca al menos un servidor.', 'error'); $this->redirect('/admin/ambientes', ['tab' => 'servidores']); }
        $amb = (string) $this->input('ambiente');
        $this->aplicar('servidores', count($ids) . ' servidor(es) → ' . ($amb ?: 'según sus reglas'), function ($id) use ($ids, $amb) {
            $amb = $this->claveValida($id, $amb);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            DB::run("UPDATE servidores SET ambiente = ?, ambiente_por = ?, ambiente_en = ? WHERE cuenta_id = ? AND id IN ($ph)",
                [$amb ?: null, $amb ? (Auth::usuario()['usuario'] ?? '') : null, $amb ? date('Y-m-d H:i') : null, $id, ...$ids]);
        });
    }

    /** Catálogo: nombre, color y «protegido» de cada ambiente; o agregar uno nuevo */
    public function catalogo(): void
    {
        $this->aplicar('catalogo', 'Catálogo de ambientes', function ($id) {
            foreach ((array) ($_POST['amb'] ?? []) as $k => $a) {
                $nombre = trim((string) ($a['nombre'] ?? ''));
                if ($nombre === '') continue;
                DB::run('UPDATE ambientes SET nombre = ?, color = ?, protegido = ?, orden = ? WHERE cuenta_id = ? AND clave = ?',
                    [mb_substr($nombre, 0, 40), isset(Ambientes::COLORES[$a['color'] ?? '']) ? $a['color'] : 'secondary', !empty($a['protegido']) ? 1 : 0, (int) ($a['orden'] ?? 0), $id, (string) $k]);
            }
            $nk = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string) $this->input('nueva_clave')));
            if ($nk !== '') {
                $nn = trim((string) $this->input('nuevo_nombre')) ?: $nk;
                DB::run('INSERT INTO ambientes (cuenta_id, clave, nombre, color, protegido, orden) VALUES (?,?,?,?,?,?) ON CONFLICT (cuenta_id, clave) DO NOTHING',
                    [$id, mb_substr($nk, 0, 12), mb_substr($nn, 0, 40), isset(Ambientes::COLORES[$this->input('nuevo_color')]) ? $this->input('nuevo_color') : 'secondary', $this->input('nuevo_protegido') ? 1 : 0, 99]);
            }
            if (!DB::val('SELECT COUNT(*) FROM ambientes WHERE cuenta_id = ? AND protegido = 1', [$id])) throw new \InvalidArgumentException('Al menos un ambiente debe quedar protegido (producción).');
        });
    }

    /** Quitar un ambiente del catálogo (solo si nada lo usa) */
    public function quitar(): void
    {
        $k = (string) $this->input('clave');
        $this->aplicar('catalogo', "Ambiente «{$k}» quitado", function ($id) use ($k) {
            if (DB::val('SELECT COUNT(*) FROM ambiente_reglas WHERE cuenta_id = ? AND ambiente = ?', [$id, $k]) || DB::val('SELECT COUNT(*) FROM servidores WHERE cuenta_id = ? AND ambiente = ?', [$id, $k]))
                throw new \InvalidArgumentException('Ese ambiente lo usan reglas o servidores: cámbialos primero.');
            DB::run('DELETE FROM ambientes WHERE cuenta_id = ? AND clave = ?', [$id, $k]);
            if (!DB::val('SELECT COUNT(*) FROM ambientes WHERE cuenta_id = ? AND protegido = 1', [$id])) throw new \InvalidArgumentException('Al menos un ambiente debe quedar protegido (producción).');
        });
    }
}
