<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB};
use App\Services\{EquiposIp, Recoleccion, Trabajos};

/** Equipos por IP: servidores que no vienen de VMware (físicos…) y se recolectan con la misma credencial y playbook */
class EquiposController extends Controller
{
    public function index(?array $reporte = null): void
    {
        $id = Cuenta::id();
        $equipos = DB::all("SELECT e.*, c.nombre cred, c.usuario cred_usuario, s.hostname, s.so, s.serie, s.modelo, s.fabricante, s.ultima_recoleccion
            FROM equipos_ip e LEFT JOIN credenciales c ON c.id = e.credencial_id LEFT JOIN servidores s ON s.id = e.servidor_id
            WHERE e.cuenta_id = ? ORDER BY e.servidor_id IS NOT NULL, e.nombre COLLATE NOCASE, e.ip", [$id]);
        $this->render('equipos/index', ['titulo' => 'Equipos por IP', 'equipos' => $equipos, 'reporte' => $reporte,
            'creds' => DB::all('SELECT id, nombre, usuario, activo FROM credenciales WHERE cuenta_id = ? ORDER BY prioridad, id', [$id]),
            'ansible' => Recoleccion::disponible(),
            'sitios' => self::sitios($id)]);
    }

    /** Sitios conocidos de la cuenta (datacenters de VMware + capturados) para sugerir */
    public static function sitios(int $id): array
    {
        return array_values(array_unique(array_filter(array_merge(['GCP'],
            array_column(DB::all('SELECT DISTINCT datacenter s FROM vm_vmware WHERE cuenta_id = ? UNION SELECT DISTINCT sitio FROM servidores WHERE cuenta_id = ? UNION SELECT DISTINCT sitio FROM equipos_ip WHERE cuenta_id = ?', [$id, $id, $id]), 's')))));
    }

    private function credElegida(): ?int
    {
        $c = (int) $this->input('credencial_id');
        return $c && DB::val('SELECT 1 FROM credenciales WHERE id = ? AND cuenta_id = ?', [$c, Cuenta::id()]) ? $c : null;
    }

    private function sitio(): ?string { return mb_substr(trim((string) $this->input('sitio', '')), 0, 40) ?: null; }

    /** Alta pegando IPs (una por línea) */
    public function agregar(): void
    {
        [$lista, $malas] = EquiposIp::desdeTexto((string) $this->input('lineas', ''));
        if (!$lista && !$malas) { flash('Pega al menos una IP.', 'error'); $this->redirect('/equipos'); }
        $r = EquiposIp::agregar(Cuenta::id(), $lista, $this->credElegida(), trim((string) $this->input('nota', '')) ?: null, 'manual', $this->sitio());
        $this->index($r + ['malas' => $malas, 'fuente' => 'lo que pegaste']);
    }

    /** Alta desde un inventario de Ansible (YAML o INI) */
    public function importar(): void
    {
        $f = $_FILES['archivo'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > 2 * 1024 * 1024) { flash('Sube un inventario de Ansible (YAML o INI, máximo 2 MB).', 'error'); $this->redirect('/equipos'); }
        $txt = (string) file_get_contents($f['tmp_name']);
        if (!mb_check_encoding($txt, 'UTF-8') || str_contains($txt, "\0")) { flash('El archivo no es texto (¿es un Excel?). Sube el .yml o .ini del inventario.', 'error'); $this->redirect('/equipos'); }
        [$lista, $sin] = EquiposIp::desdeInventario($txt);
        if (!$lista) { flash('No encontré hosts con ansible_host en ' . basename((string) $f['name']) . '.', 'error'); $this->redirect('/equipos'); }
        $r = EquiposIp::agregar(Cuenta::id(), $lista, $this->credElegida(), null, 'inventario Ansible', $this->sitio());
        $this->index($r + ['malas' => array_map(fn($h) => "$h: sin ansible_host", $sin), 'fuente' => basename((string) $f['name'])]);
    }

    /** Acciones sobre los marcados: escanear, cambiar credencial, quitar */
    public function accion(): void
    {
        $id = Cuenta::id();
        $ids = array_values(array_filter(array_map('intval', (array) ($_POST['equipos'] ?? []))));
        if ($ids) $ids = array_map('intval', array_column(DB::all('SELECT id FROM equipos_ip WHERE cuenta_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', [$id, ...$ids]), 'id'));
        if (!$ids) { flash('Marca al menos un equipo.', 'error'); $this->redirect('/equipos'); }
        $in = implode(',', $ids);
        switch ((string) $this->input('accion')) {
            case 'escanear':
                try { $c = Trabajos::lanzar($id, 'equipos', ['equipos' => $ids]); flash('Escaneo de ' . count($ids) . " equipo(s) lanzado (corrida #$c)."); $this->redirect('/corridas/ver', ['id' => $c]); }
                catch (\RuntimeException $e) { flash($e->getMessage(), 'error'); $this->redirect('/equipos'); }
            case 'credencial':
                $c = $this->credElegida();
                DB::run("UPDATE equipos_ip SET credencial_id = ? WHERE id IN ($in)", [$c]);
                $nom = $c ? DB::val('SELECT nombre FROM credenciales WHERE id = ?', [$c]) : 'todas por prioridad';
                Auth::evento('equipos_ip_credencial', count($ids) . " equipo(s) → $nom");
                flash(count($ids) . " equipo(s) ahora se escanean con «{$nom}».");
                $this->redirect('/equipos');
            case 'quitar':
                $noms = array_column(DB::all("SELECT COALESCE(nombre, ip) n FROM equipos_ip WHERE id IN ($in)"), 'n');
                DB::run("DELETE FROM equipos_ip WHERE id IN ($in)");
                Auth::evento('equipos_ip_baja', count($ids) . ': ' . implode(', ', array_slice($noms, 0, 20)));
                flash(count($ids) . ' equipo(s) quitados de la lista. Si ya estaban en el inventario, ahí siguen, pero ya no se vuelven a escanear.');
                $this->redirect('/equipos');
        }
        $this->redirect('/equipos');
    }
}
