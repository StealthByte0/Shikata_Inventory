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
        'migrada' => ['Se movió de vCenter', 'arrow-left-right', 'info'], 'efimera' => ['Creada y borrada entre barridos', 'hourglass-split', 'danger'],
    ];

    /** Qué eventos del vCenter explican cada tipo de cambio (para saber quién lo hizo) */
    private const EVENTO_DE = [
        'nueva' => ['VmCreatedEvent', 'VmClonedEvent', 'VmDeployedEvent', 'VmRegisteredEvent'], 'desaparecio' => ['VmRemovedEvent'],
        'renombrada' => ['VmRenamedEvent'], 'apagada' => ['VmPoweredOffEvent', 'VmGuestShutdownEvent'], 'encendida' => ['VmPoweredOnEvent'],
        'suspendida' => ['VmSuspendedEvent'], 'cpu' => ['VmReconfiguredEvent'], 'ram' => ['VmReconfiguredEvent'], 'os' => ['VmReconfiguredEvent'],
        'ubicacion' => ['VmMigratedEvent', 'VmRelocatedEvent'], 'reaparecio' => ['VmRegisteredEvent'],
    ];

    /** Nombres legibles de los eventos */
    public const EVENTOS = [
        'VmCreatedEvent' => 'Creada', 'VmClonedEvent' => 'Clonada', 'VmDeployedEvent' => 'Desplegada de plantilla', 'VmRegisteredEvent' => 'Registrada',
        'VmRemovedEvent' => 'Borrada', 'VmRenamedEvent' => 'Renombrada', 'VmPoweredOnEvent' => 'Encendida', 'VmPoweredOffEvent' => 'Apagada',
        'VmSuspendedEvent' => 'Suspendida', 'VmResettingEvent' => 'Reset', 'VmGuestShutdownEvent' => 'Apagado desde el SO', 'VmGuestRebootEvent' => 'Reinicio desde el SO',
        'VmReconfiguredEvent' => 'Reconfigurada', 'VmMigratedEvent' => 'Migrada (vMotion)', 'VmRelocatedEvent' => 'Reubicada (storage)', 'VmUuidChangedEvent' => 'Cambió UUID',
    ];
    private const EVENTOS_DIAS_MAX = 7;   // la primera vez (o tras mucho sin barrer) no se leen más de 7 días de eventos

    /** @return array ['ok'=>bool, 'error'=>?, 'version'=>?, 'vms'=>[]] */
    public static function consultar(array $vcenter, bool $soloProbar = false): array
    {
        $cx = new Conexion();
        $cfg = $cx->vcenter($vcenter, $soloProbar);
        if (!$soloProbar) {
            $min = time() - self::EVENTOS_DIAS_MAX * 86400;
            $desde = $vcenter['eventos_hasta'] ?? null ? strtotime($vcenter['eventos_hasta']) : ($vcenter['ultimo_barrido'] ? strtotime($vcenter['ultimo_barrido']) : time() - 86400);
            $cfg['eventos_desde'] = gmdate('Y-m-d\TH:i:s\Z', max($min, (int) $desde - 300));   // 5 min de traslape: los repetidos se ignoran por la llave única
        }
        $p = proc_open([Conexion::python(), '-I', BASE_PATH . '/bin/vmware_barrido.py'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) return ['ok' => false, 'error' => 'No se pudo ejecutar Python'];
        fwrite($pipes[0], json_encode($cfg)); fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
        unset($cx, $cfg);
        $r = json_decode((string) $out, true);
        return is_array($r) ? $r : ['ok' => false, 'error' => 'Respuesta inválida del barrido: ' . substr(trim($err ?: (string) $out), 0, 300)];
    }

    /**
     * Fija la huella del certificado la primera vez que la conexión sale bien (confianza en el primer uso).
     * Desde ahí, si otro equipo contesta en ese puerto (p. ej. un socket local caído y ocupado por alguien más), el barrido se detiene.
     * Devuelve la huella si la acaba de fijar.
     */
    public static function fijarHuella(array $vc, array $r): ?string
    {
        $h = strtolower((string) ($r['huella'] ?? ''));
        if (!$r['ok'] || !preg_match('/^[0-9a-f]{64}$/', $h) || !empty($vc['huella_tls'])) return null;
        DB::update('vcenters', (int) $vc['id'], ['huella_tls' => $h, 'huella_en' => date('Y-m-d H:i:s')]);
        return implode(':', str_split(strtoupper(substr($h, 0, 16)), 2)) . '…';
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
        if ($h = self::fijarHuella($vc, $r)) $log("Huella SHA-256 del certificado fijada: $h (si cambia, el barrido se detiene)");
        $ahora = date('Y-m-d H:i:s');
        $consultaUtc = gmdate('Y-m-d H:i:s', time() - 60);
        $eventos = is_array($r['eventos'] ?? null) ? $r['eventos'] : [];
        if (!empty($r['eventos_error'])) $log('⚠ No se pudieron leer los eventos del vCenter: ' . $r['eventos_error']);
        elseif ($eventos) $log(count($eventos) . ' eventos de VMs en el vCenter desde el barrido anterior');
        $perm = $r['permisos'] ?? null;
        if ($perm && !$perm['error'] && $perm['extra']) $log('⚠ La cuenta del barrido tiene ' . count($perm['extra']) . ' privilegios que NO son de solo lectura (recomendado: rol «Read-only»).');
        $primerBarrido = !DB::val('SELECT 1 FROM vm_vmware WHERE vcenter_id = ? LIMIT 1', [$vc['id']]);
        $cuenta = (int) $vc['cuenta_id'];
        $cambios = [];
        $anota = function (?int $vmId, string $nombre, string $tipo, $antes = null, $despues = null) use (&$cambios, $cuenta, $vc, $corrida, $ahora) {
            $cambios[] = ['cuenta_id' => $cuenta, 'vcenter_id' => $vc['id'], 'corrida_id' => $corrida, 'vm_id' => $vmId, 'vm_nombre' => $nombre,
                          'tipo' => $tipo, 'antes' => $antes, 'despues' => $despues, 'fecha' => $ahora];
        };
        DB::transaccion(function () use ($r, $vc, $ahora, $anota, $primerBarrido, &$cambios, $eventos, $cuenta, $corrida, $perm, $consultaUtc) {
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
                    $otro = !$primerBarrido ? self::enOtroVcenter($cuenta, (int) $vc['id'], $m['bios_uuid'], $m['instance_uuid'], false) : null;
                    if ($otro) $anota($id, (string) $m['nombre'], 'migrada', $otro['vc'] . ($otro['nombre'] !== $m['nombre'] ? " ({$otro['nombre']})" : ''), $vc['nombre']);
                    elseif (!$primerBarrido) $anota($id, (string) $m['nombre'], 'nueva', null, trim(($m['ip_primaria'] ?? '') . ' · ' . mb_substr((string) ($m['os_config'] ?: $m['os_vmware']), 0, 60), ' ·'));
                }
                $vistos[$id] = true;
            }
            foreach (DB::all('SELECT id, nombre, power FROM vm_vmware WHERE vcenter_id = ? AND desaparecida_en IS NULL', [$vc['id']]) as $v)
                if (!isset($vistos[$v['id']])) {
                    DB::update('vm_vmware', (int) $v['id'], ['desaparecida_en' => $ahora]);
                    // ¿Ya apareció en otro vCenter de la cuenta (mismo BIOS UUID o instanceUuid)? Entonces se movió, no se borró
                    $u = DB::one('SELECT bios_uuid, instance_uuid FROM vm_vmware WHERE id = ?', [$v['id']]);
                    $otro = self::enOtroVcenter($cuenta, (int) $vc['id'], $u['bios_uuid'] ?? null, $u['instance_uuid'] ?? null, true);
                    if ($otro) $anota((int) $v['id'], (string) $v['nombre'], 'migrada', $vc['nombre'], $otro['vc'] . ($otro['nombre'] !== $v['nombre'] ? " ({$otro['nombre']})" : ''));
                    else $anota((int) $v['id'], (string) $v['nombre'], 'desaparecio', $v['power'], null);
                }
            // Eventos del vCenter: se guardan todos (quién hizo qué, también lo que pasó entre dos barridos)
            $morefId = array_column(DB::all('SELECT id, moref FROM vm_vmware WHERE vcenter_id = ?', [$vc['id']]), 'id', 'moref');
            $idMoref = array_flip($morefId);
            $porVm = [];
            // Solo se insertan los que no estén ya guardados: con AUTOINCREMENT, un INSERT OR IGNORE descartado gasta un id
            // y dejaba huecos en la numeración que la verificación de integridad reportaba como «borrados».
            $yaEstan = [];
            $keys = array_values(array_unique(array_map(fn($e) => (int) $e['key'], $eventos)));
            foreach (array_chunk($keys, 500) as $lote)
                foreach (DB::all('SELECT evento_key FROM eventos_vmware WHERE vcenter_id = ? AND evento_key IN (' . implode(',', array_fill(0, count($lote), '?')) . ')',
                                 array_merge([$vc['id']], $lote)) as $x) $yaEstan[(int) $x['evento_key']] = true;
            foreach ($eventos as $e) {
                $fl = date('Y-m-d H:i:s', strtotime((string) $e['fecha']) ?: time());
                $porVm[(string) $e['vm_moref']][] = $e + ['fecha_local' => $fl];
                if (isset($yaEstan[(int) $e['key']])) continue;
                $yaEstan[(int) $e['key']] = true;   // por si el vCenter manda el mismo evento dos veces
                DB::run('INSERT OR IGNORE INTO eventos_vmware (cuenta_id, vcenter_id, corrida_id, evento_key, tipo, fecha, usuario, vm_moref, vm_id, vm_nombre, antes, despues, mensaje)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', [$cuenta, $vc['id'], $corrida, $e['key'], $e['tipo'], $fl, $e['usuario'], $e['vm_moref'],
                         $morefId[$e['vm_moref']] ?? null, $e['vm_nombre'], $e['antes'], $e['despues'], $e['mensaje']]);
            }
            // A cada cambio, el usuario del evento más reciente que lo explica
            foreach ($cambios as &$c) {
                $evs = $porVm[$idMoref[$c['vm_id']] ?? ''] ?? [];
                $ok = self::EVENTO_DE[$c['tipo']] ?? [];
                $u = null;
                foreach ($evs as $e) if (in_array($e['tipo'], $ok, true)) $u = $e['usuario'] ?: 'vCenter (automático)';
                $c['usuario_vc'] = $u;
            }
            unset($c);
            // VMs que se crearon y se borraron entre dos barridos: solo las delata el evento de borrado
            if (!$primerBarrido) foreach ($eventos as $e)
                if ($e['tipo'] === 'VmRemovedEvent' && $e['vm_moref'] && !isset($morefId[$e['vm_moref']])) {
                    $cre = array_values(array_filter($porVm[$e['vm_moref']] ?? [], fn($x) => in_array($x['tipo'], self::EVENTO_DE['nueva'], true)));
                    $cambios[] = ['cuenta_id' => $cuenta, 'vcenter_id' => $vc['id'], 'corrida_id' => $corrida, 'vm_id' => null, 'vm_nombre' => (string) $e['vm_nombre'], 'tipo' => 'efimera',
                                  'antes' => $cre ? 'creada ' . date('d/m H:i', strtotime($cre[0]['fecha_local'])) . ($cre[0]['usuario'] ? ' por ' . $cre[0]['usuario'] : '') : null,
                                  'despues' => 'borrada ' . date('d/m H:i', strtotime(date('Y-m-d H:i:s', strtotime((string) $e['fecha'])))), 'fecha' => $ahora,
                                  'usuario_vc' => $e['usuario'] ?: 'vCenter (automático)'];
                }
            foreach ($cambios as $c) DB::insert('cambios_vmware', $c);
            $upd = ['ultimo_estado' => 'ok', 'ultimo_error' => null, 'ultimo_barrido' => $ahora, 'version' => $r['version']];
            if (array_key_exists('eventos', $r)) $upd += empty($r['eventos_error']) ? ['eventos_hasta' => $consultaUtc . 'Z', 'eventos_error' => null] : ['eventos_error' => $r['eventos_error']];
            if ($perm && !$perm['error']) $upd += ['permisos_total' => $perm['total'], 'permisos_extra' => json_encode($perm['extra']), 'permisos_en' => $ahora];
            DB::update('vcenters', (int) $vc['id'], $upd);
        });
        $ligadas = self::ligar($cuenta);
        $cuenta_t = array_count_values(array_column($cambios, 'tipo'));
        foreach ($cuenta_t as $t => $n) $log('  · ' . (self::TIPOS[$t][0] ?? $t) . ": $n");
        $txt = $primerBarrido ? 'primer barrido (sin comparación)' : ($cambios ? count($cambios) . ' cambios: ' . implode(', ', array_map(fn($t, $n) => mb_strtolower(self::TIPOS[$t][0] ?? $t) . " $n", array_keys($cuenta_t), $cuenta_t)) : 'sin cambios desde el barrido anterior');
        return count($r['vms']) . " VMs; $txt; $ligadas ligadas a servidores por UUID";
    }

    /** ¿Esta VM (por BIOS UUID o instanceUuid) está en otro vCenter de la cuenta? $activa: viva allá (salió de aquí) o recién desaparecida allá (llegó aquí) */
    private static function enOtroVcenter(int $cuenta, int $vcId, ?string $bios, ?string $inst, bool $activa): ?array
    {
        if (!$bios && !$inst) return null;
        $w = $activa ? 'v.desaparecida_en IS NULL' : "v.desaparecida_en >= datetime('now','localtime','-7 days')";
        return DB::one("SELECT v.nombre, c.nombre vc FROM vm_vmware v JOIN vcenters c ON c.id = v.vcenter_id
                        WHERE v.cuenta_id = ? AND v.vcenter_id <> ? AND $w AND ((? IS NOT NULL AND v.bios_uuid = ?) OR (? IS NOT NULL AND v.instance_uuid = ?))
                        ORDER BY v.visto_en DESC LIMIT 1", [$cuenta, $vcId, $bios, $bios, $inst, $inst]);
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
