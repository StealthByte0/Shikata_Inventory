<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database as DB;

/** Alta de equipos por IP (físicos y lo que no viene de VMware): desde texto pegado o un inventario de Ansible */
class EquiposIp
{
    public static function ipValida(string $ip): bool { return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4); }

    /**
     * Texto pegado: una línea por equipo. Acepta «IP», «IP nombre» o «nombre IP» (separados por espacio, coma, ; o tab).
     * @return array{0: array<int,array>, 1: array<int,string>}  [equipos, líneas que no se entendieron]
     */
    public static function desdeTexto(string $txt): array
    {
        $ok = []; $malas = [];
        foreach (preg_split('/\r?\n/', $txt) as $n => $l) {
            $l = trim(preg_replace('/#.*$/', '', $l));
            if ($l === '') continue;
            $t = preg_split('/[\s,;]+/', $l, -1, PREG_SPLIT_NO_EMPTY);
            $ips = array_values(array_filter($t, [self::class, 'ipValida']));
            if (count($ips) !== 1) { $malas[] = 'Línea ' . ($n + 1) . ": «{$l}»" . ($ips ? ' (trae más de una IP)' : ' (sin IP válida)'); continue; }
            $resto = array_values(array_diff($t, $ips));
            $ok[] = ['ip' => $ips[0], 'nombre' => $resto[0] ?? null, 'entorno' => null, 'sitio' => null, 'nota' => null];
        }
        return [$ok, $malas];
    }

    /**
     * Inventario de Ansible en YAML (hosts con ansible_host, en bloque o en línea {ansible_host: …}) o INI (host ansible_host=…).
     * De las variables se aprovechan entorno, sitio, grupo_inventario y proyecto.
     * @return array{0: array<int,array>, 1: array<int,string>}  [equipos, hosts sin ansible_host]
     */
    public static function desdeInventario(string $txt): array
    {
        $h = []; $cur = null; $ind = -1;
        foreach (preg_split('/\r?\n/', $txt) as $l) {
            if (preg_match('/^\s*(#|;|$)/', $l) || preg_match('/^\s*\[/', $l)) continue;
            if (preg_match('/^([A-Za-z0-9_.\-]+)\s+(\S+=.*)$/', $l, $m)) {                       // INI
                preg_match_all('/(\w+)=("[^"]*"|\'[^\']*\'|\S+)/', $m[2], $kv, PREG_SET_ORDER);
                foreach ($kv as $p) $h[$m[1]][$p[1]] = trim($p[2], '"\'');
                $cur = null; continue;
            }
            if (preg_match('/^(\s*)([A-Za-z0-9_.\-]+):\s*\{(.*)\}\s*$/', $l, $m)) {             // YAML en línea
                foreach (explode(',', $m[3]) as $p) if (str_contains($p, ':')) { [$k, $v] = array_map('trim', explode(':', $p, 2)); $h[$m[2]][$k] = trim($v, '"\''); }
                $cur = null; continue;
            }
            if (preg_match('/^(\s*)([A-Za-z0-9_.\-]+):\s*(null|~)?\s*$/', $l, $m)) { $cur = $m[2]; $ind = strlen($m[1]); continue; }   // clave (grupo u host)
            if ($cur !== null && preg_match('/^(\s*)([A-Za-z_][A-Za-z0-9_]*):\s*(.+?)\s*$/', $l, $m) && strlen($m[1]) > $ind)
                $h[$cur][$m[2]] = trim($m[3], '"\'');
        }
        $ok = []; $sin = [];
        foreach ($h as $nombre => $v) {
            if (!isset($v['ansible_host'])) { if (in_array($nombre, ['all', 'vars', 'children', 'hosts'], true)) continue; if (isset($v['ansible_user']) || isset($v['entorno'])) $sin[] = $nombre; continue; }
            if (!self::ipValida($v['ansible_host'])) { $sin[] = "$nombre ({$v['ansible_host']} no es una IP)"; continue; }
            $nota = implode(' · ', array_filter([$v['grupo_inventario'] ?? null, $v['proyecto'] ?? null]));
            $ok[] = ['ip' => $v['ansible_host'], 'nombre' => $nombre, 'entorno' => $v['entorno'] ?? null, 'sitio' => $v['sitio'] ?? null, 'nota' => $nota ?: null];
        }
        return [$ok, $sin];
    }

    /**
     * Da de alta los que no estén ya. No agrega una IP que ya es de una VM de VMware (esa se recolecta por el barrido).
     * @return array{agregados: array, omitidos: array<int,string>}
     */
    public static function agregar(int $cuenta, array $lista, ?int $cred, ?string $notaGeneral, string $origen, ?string $sitioGeneral = null): array
    {
        $u = Auth::usuario()['usuario'] ?? null;
        $agregados = []; $omitidos = []; $vistos = [];
        foreach ($lista as $q) {
            $ip = $q['ip'];
            if (isset($vistos[$ip])) { $omitidos[] = "$ip: repetida en lo que cargaste"; continue; }
            $vistos[$ip] = 1;
            if ($e = DB::one('SELECT nombre FROM equipos_ip WHERE cuenta_id = ? AND ip = ?', [$cuenta, $ip])) { $omitidos[] = "$ip: ya está en Equipos por IP" . ($e['nombre'] ? " ({$e['nombre']})" : ''); continue; }
            $like = '%"' . $ip . '"%';
            if ($vm = DB::one('SELECT nombre, marca FROM vm_vmware WHERE cuenta_id = ? AND desaparecida_en IS NULL AND ips LIKE ?', [$cuenta, $like])) {
                $omitidos[] = "$ip: es la VM «{$vm['nombre']}» de VMware" . ($vm['marca'] ? " (clasificada como {$vm['marca']})" : '; ya se recolecta con el barrido'); continue;
            }
            if ($s = DB::one('SELECT hostname FROM servidores WHERE cuenta_id = ? AND (ip_acceso = ? OR ips LIKE ?)', [$cuenta, $ip, $like])) {
                $omitidos[] = "$ip: ya está en el inventario como «{$s['hostname']}»"; continue;
            }
            $nota = implode(' · ', array_filter([$q['nota'] ?? null, $notaGeneral]));
            $id = DB::insert('equipos_ip', ['cuenta_id' => $cuenta, 'ip' => $ip, 'nombre' => $q['nombre'] ? mb_substr($q['nombre'], 0, 80) : null,
                'entorno' => $q['entorno'] ? mb_substr($q['entorno'], 0, 40) : null,
                'sitio' => ($s = $q['sitio'] ?? null ?: $sitioGeneral) ? mb_substr($s, 0, 40) : null, 'nota' => $nota ? mb_substr($nota, 0, 300) : null,
                'credencial_id' => $cred, 'origen' => $origen, 'creado_por' => $u]);
            $agregados[] = ['id' => $id] + $q;
        }
        if ($agregados) Auth::evento('equipos_ip_alta', count($agregados) . " por $origen: " . implode(', ', array_slice(array_map(fn($a) => $a['nombre'] ?: $a['ip'], $agregados), 0, 20)));
        return ['agregados' => $agregados, 'omitidos' => $omitidos];
    }
}
