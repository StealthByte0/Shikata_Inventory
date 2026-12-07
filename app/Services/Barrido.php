<?php
namespace App\Services;

use App\Core\Database as DB;

/** Barrido VMware: corre bin/vmware_barrido.py, deja vm_vmware al día y registra qué cambió desde el barrido anterior. */
class Barrido
{
    public const TIPOS = [
        'nueva' => ['Nueva', 'plus-circle-fill', 'success'], 'desaparecio' => ['Ya no existe (borrada)', 'trash3-fill', 'danger'],
        'reaparecio' => ['Reapareció', 'arrow-counterclockwise', 'info'], 'apagada' => ['Se apagó', 'power', 'danger'],
        'encendida' => ['Se encendió', 'lightning-charge-fill', 'success'], 'suspendida' => ['Se suspendió', 'pause-circle-fill', 'warning'],
        'renombrada' => ['Cambió de nombre', 'pencil-square', 'primary'], 'ip' => ['Cambió de IP', 'diagram-2', 'warning'],
        'dns' => ['Cambió de DNS Name', 'globe2', 'secondary'], 'os' => ['Cambió el SO según VMware', 'windows', 'secondary'],
        'cpu' => ['Cambió vCPU', 'cpu', 'secondary'], 'ram' => ['Cambió RAM', 'memory', 'secondary'],
        'ubicacion' => ['Cambió de cluster/datacenter', 'geo-alt', 'secondary'], 'plantilla' => ['Se convirtió en plantilla', 'files', 'secondary'],
        'maquina' => ['Cambió tipo de máquina (GCP)', 'cpu-fill', 'warning'],
    ];

    /** @return array ['ok'=>bool, 'error'=>?, 'version'=>?, 'vms'=>[]] */
    public static function consultar(array $vcenter, bool $soloProbar = false): array
    {
        $cx = new Conexion();
        $cfg = $cx->vcenter($vcenter, $soloProbar);
        $p = proc_open([Conexion::python(), '-I', BASE_PATH . '/bin/vmware_barrido.py'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) return ['ok' => false, 'error' => 'No se pudo ejecutar Python'];
        fwrite($pipes[0], json_encode($cfg)); fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
        unset($cx, $cfg);
        $r = json_decode((string) $out, true);
        return is_array($r) ? $r : ['ok' => false, 'error' => 'Respuesta inválida del barrido: ' . substr(trim($err ?: (string) $out), 0, 300)];
    }

    /** Barre un vCenter y guarda. Devuelve resumen de texto. */
    public static function ejecutar(array $vc, callable $log, ?int $corrida = null): string
    {
        $log("Conectando a {$vc['nombre']} ({$vc['host']})" . ($vc['bastion_id'] ? ' por bastión' : '') . '…');
        $r = self::consultar($vc);
        if (!$r['ok']) {
            DB::update('vcenters', (int) $vc['id'], ['ultimo_estado' => 'error', 'ultimo_error' => $r['error'], 'ultimo_barrido' => date('Y-m-d H:i:s')]);
            throw new \RuntimeException($r['error']);
        }
        $log("{$r['version']}: " . count($r['vms']) . ' VMs');
        $ahora = date('Y-m-d H:i:s');
        $primerBarrido = !DB::val('SELECT 1 FROM vm_vmware WHERE vcenter_id = ? LIMIT 1', [$vc['id']]);
        $cuenta = (int) $vc['cuenta_id'];
        $cambios = [];
        $anota = function (?int $vmId, string $nombre, string $tipo, $antes = null, $despues = null) use (&$cambios, $cuenta, $vc, $corrida, $ahora) {
            $cambios[] = ['cuenta_id' => $cuenta, 'vcenter_id' => $vc['id'], 'corrida_id' => $corrida, 'vm_id' => $vmId, 'vm_nombre' => $nombre,
                          'tipo' => $tipo, 'antes' => $antes, 'despues' => $despues, 'fecha' => $ahora];
        };
        DB::transaccion(function () use ($r, $vc, $ahora, $anota, $primerBarrido, &$cambios) {
            $vistos = [];
            foreach ($r['vms'] as $m) {
                $d = ['nombre' => $m['nombre'], 'power' => $m['power'], 'dns_name' => $m['dns_name'], 'ip_primaria' => $m['ip_primaria'],
                      'ips' => json_encode($m['ips']), 'datacenter' => $m['datacenter'], 'cluster' => $m['cluster'], 'host_esx' => $m['host_esx'],
                      'os_vmware' => $m['os_vmware'], 'os_config' => $m['os_config'], 'bios_uuid' => $m['bios_uuid'], 'instance_uuid' => $m['instance_uuid'],
                      'tools' => $m['tools'], 'es_template' => $m['es_template'], 'cpu' => $m['cpu'], 'ram_mb' => $m['ram_mb'], 'hw_version' => $m['hw_version'] ?? null,
                      'visto_en' => $ahora, 'desaparecida_en' => null];
                $a = DB::one('SELECT * FROM vm_vmware WHERE vcenter_id = ? AND moref = ?', [$vc['id'], $m['moref']]);
                // Una VM re-registrada cambia de moref pero conserva su instanceUuid: se trata como la misma
                if (!$a && $m['instance_uuid']) $a = DB::one('SELECT * FROM vm_vmware WHERE vcenter_id = ? AND instance_uuid = ?', [$vc['id'], $m['instance_uuid']]);
                if ($a) {
                    $id = (int) $a['id'];
                    DB::update('vm_vmware', $id, $d + ['moref' => $m['moref']]);
                    self::comparar($a, $d, $id, $anota);
                } else {
                    $id = DB::insert('vm_vmware', $d + ['cuenta_id' => $vc['cuenta_id'], 'vcenter_id' => $vc['id'], 'moref' => $m['moref']]);
                    if (!$primerBarrido) $anota($id, (string) $m['nombre'], 'nueva', null, trim(($m['ip_primaria'] ?? '') . ' · ' . mb_substr((string) ($m['os_config'] ?: $m['os_vmware']), 0, 60), ' ·'));
                }
                $vistos[$id] = true;
            }
            foreach (DB::all('SELECT id, nombre, power FROM vm_vmware WHERE vcenter_id = ? AND desaparecida_en IS NULL', [$vc['id']]) as $v)
                if (!isset($vistos[$v['id']])) {
                    DB::update('vm_vmware', (int) $v['id'], ['desaparecida_en' => $ahora]);
                    $anota((int) $v['id'], (string) $v['nombre'], 'desaparecio', $v['power'], null);
                }
            foreach ($cambios as $c) DB::insert('cambios_vmware', $c);
            DB::update('vcenters', (int) $vc['id'], ['ultimo_estado' => 'ok', 'ultimo_error' => null, 'ultimo_barrido' => $ahora, 'version' => $r['version']]);
        });
        $ligadas = self::ligar($cuenta);
        $cuenta_t = array_count_values(array_column($cambios, 'tipo'));
        foreach ($cuenta_t as $t => $n) $log('  · ' . (self::TIPOS[$t][0] ?? $t) . ": $n");
        $txt = $primerBarrido ? 'primer barrido (sin comparación)' : ($cambios ? count($cambios) . ' cambios: ' . implode(', ', array_map(fn($t, $n) => mb_strtolower(self::TIPOS[$t][0] ?? $t) . " $n", array_keys($cuenta_t), $cuenta_t)) : 'sin cambios desde el barrido anterior');
        return count($r['vms']) . " VMs; $txt; $ligadas ligadas a servidores por UUID";
    }

    /** Compara el estado anterior ($a, fila de la base) con el nuevo ($d) y anota cada diferencia */
    private static function comparar(array $a, array $d, int $id, callable $anota): void
    {
        $nom = (string) $d['nombre'];
        if ($a['desaparecida_en']) $anota($id, $nom, 'reaparecio', fecha($a['desaparecida_en'], true), null);
        if ($a['nombre'] !== $d['nombre']) $anota($id, $nom, 'renombrada', $a['nombre'], $d['nombre']);
        if ($a['power'] !== $d['power']) {
            $t = ['poweredOff' => 'apagada', 'poweredOn' => 'encendida', 'suspended' => 'suspendida'][$d['power']] ?? null;
            if ($t) $anota($id, $nom, $t, $a['power'], $d['power']);
        }
        // IPs: solo si VMware reporta alguna (una VM apagada o sin Tools no "pierde" la IP)
        $ipsA = json_decode((string) $a['ips'], true) ?: []; $ipsD = json_decode((string) $d['ips'], true) ?: [];
        sort($ipsA); sort($ipsD);
        if ($ipsD && $ipsA && $ipsA !== $ipsD) $anota($id, $nom, 'ip', implode(' ', $ipsA), implode(' ', $ipsD));
        if ($d['dns_name'] && $a['dns_name'] && strcasecmp($a['dns_name'], $d['dns_name']) !== 0) $anota($id, $nom, 'dns', $a['dns_name'], $d['dns_name']);
        if ($a['os_config'] && $d['os_config'] && $a['os_config'] !== $d['os_config']) $anota($id, $nom, 'os', $a['os_config'], $d['os_config']);
        if ($a['cpu'] && $d['cpu'] && (int) $a['cpu'] !== (int) $d['cpu']) $anota($id, $nom, 'cpu', $a['cpu'], $d['cpu']);
        if ($a['ram_mb'] && $d['ram_mb'] && (int) $a['ram_mb'] !== (int) $d['ram_mb']) $anota($id, $nom, 'ram', round($a['ram_mb'] / 1024, 1) . ' GB', round($d['ram_mb'] / 1024, 1) . ' GB');
        if ($a['cluster'] !== $d['cluster'] || $a['datacenter'] !== $d['datacenter'])
            if ($a['cluster'] || $a['datacenter']) $anota($id, $nom, 'ubicacion', trim($a['datacenter'] . ' / ' . $a['cluster'], ' /'), trim($d['datacenter'] . ' / ' . $d['cluster'], ' /'));
        if (!(int) $a['es_template'] && (int) $d['es_template']) $anota($id, $nom, 'plantilla');
    }

    /** Liga servidores (UUID del SO) con su VM (UUID de VMware, en cualquiera de sus dos formas) */
    public static function ligar(int $cuenta): int
    {
        $n = 0;
        foreach (DB::all('SELECT id, uuid FROM servidores WHERE cuenta_id = ?', [$cuenta]) as $s) {
            $f = Uuid::formas($s['uuid']); if (!$f) continue;
            $vm = DB::val('SELECT id FROM vm_vmware WHERE cuenta_id = ? AND bios_uuid IN (' . implode(',', array_fill(0, count($f), '?')) . ') AND desaparecida_en IS NULL ORDER BY visto_en DESC LIMIT 1', [$cuenta, ...$f]);
            DB::run('UPDATE servidores SET vm_id = ? WHERE id = ?', [$vm ?: null, $s['id']]);
            if ($vm) $n++;
        }
        return $n;
    }
}
