<?php
// Ejecuta una corrida en segundo plano: php bin/trabajo.php <id>
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database as DB;
use App\Services\{Barrido, Csd, Gcp, Recoleccion};

$id = (int) ($argv[1] ?? 0);
$c = DB::one('SELECT * FROM corridas WHERE id = ?', [$id]);
if (!$c || $c['estado'] !== 'en_cola') exit(1);
// Solo arranca si sigue en cola (si la cancelaron mientras esperaba, no hace nada)
if (!DB::run("UPDATE corridas SET estado = 'corriendo', pid = ? WHERE id = ? AND estado = 'en_cola'", [getmypid(), $id])) exit(1);
$logf = BASE_PATH . "/storage/corridas/$id.log";
$log = function (string $m) use ($logf) { file_put_contents($logf, '[' . date('H:i:s') . "] $m\n", FILE_APPEND); };
// Error al log: el mensaje claro y, si era técnico (SSL, Errno, HTTP…), el original debajo. Devuelve el mensaje claro.
$logError = function (string $pre, Throwable $t) use ($log): string {
    $raw = $t->getMessage(); $m = error_humano($raw);
    $log($pre . $m);
    if ($m !== $raw) $log('   ↳ detalle técnico: ' . $raw);
    return $m;
};
$p = json_decode((string) $c['parametros'], true) ?: [];
try {
    $resumen = [];
    if ($c['tipo'] === 'csd' && ($p['accion'] ?? '') === 'oscap_req') {
        // OpenSCAP: revisa si los servidores cumplen los requisitos para escanear CIS (solo lectura, no instala nada)
        Csd::usar(!empty($p['estandar_id']) ? (int) $p['estandar_id'] : 1);
        $resumen[] = \App\Services\Oscap::validar($id, (int) $c['cuenta_id'], $p['servidores'] ?? [], !empty($p['prod']), $log, !empty($p['credencial_id']) ? (int) $p['credencial_id'] : null);
    } elseif ($c['tipo'] === 'cis') $resumen[] = \App\Services\CisAplicar::ejecutar($id, (int) $c['cuenta_id'], $p, $log);
    elseif ($c['tipo'] === 'cve') $resumen[] = \App\Services\Cve::ejecutar($id, (int) $c['cuenta_id'], $p, $log);
    elseif ($c['tipo'] === 'sal') $resumen[] = \App\Services\Salud::ejecutar($id, (int) $c['cuenta_id'], $p, $log);
    elseif ($c['tipo'] === 'respaldo') $resumen[] = \App\Services\Respaldos::ejecutar($id, $log);
    elseif ($c['tipo'] === 'pqc') $resumen[] = \App\Services\Postcuantico::ejecutar($id, (int) $c['cuenta_id'], $p, $log);
    elseif ($c['tipo'] === 'dsc') $resumen[] = \App\Services\Descubrimiento::ejecutar($id, (int) $c['cuenta_id'], $p, $log);
    elseif ($c['tipo'] === 'dep') $resumen[] = \App\Services\Dependencias::ejecutar($id, (int) $c['cuenta_id'], $p, $log);
    elseif ($c['tipo'] === 'acc') $resumen[] = \App\Services\Accesos::ejecutar($id, (int) $c['cuenta_id'], $p, $log);
    elseif ($c['tipo'] === 'csd' && ($p['accion'] ?? '') === 'permisos') $resumen[] = \App\Services\CsdPermisos::ejecutar($id, (int) $c['cuenta_id'], $p, $log);
    elseif ($c['tipo'] === 'csd') $resumen[] = Csd::medir($id, (int) $c['cuenta_id'], $p['servidores'] ?? [], !empty($p['prod']), $log, !empty($p['credencial_id']) ? (int) $p['credencial_id'] : null,
        !empty($p['estandar_id']) ? (int) $p['estandar_id'] : null, !empty($p['permisos_fondo']));
    if ($c['tipo'] === 'vmware' || $c['tipo'] === 'completo' || $c['tipo'] === 'barrido') {
        $vcs = DB::all('SELECT * FROM vcenters WHERE cuenta_id = ? AND activo = 1' . (!empty($p['vcenter_id']) ? ' AND id = ' . (int) $p['vcenter_id'] : ''), [$c['cuenta_id']]);
        if (!$vcs) throw new RuntimeException('La cuenta no tiene vCenters activos.');
        foreach ($vcs as $vc) {
            try { $r = Barrido::ejecutar($vc, $log, $id); $log("✔ {$vc['nombre']}: $r"); $resumen[] = "{$vc['nombre']}: $r"; }
            catch (Throwable $t) { $m = $logError("✖ {$vc['nombre']}: ", $t); $resumen[] = "{$vc['nombre']}: ERROR $m"; }
        }
    }
    // Google Cloud (Cloud Asset Inventory, solo lectura): el barrido «gcp» y también el completo si hay conexiones
    if ($c['tipo'] === 'gcp' || $c['tipo'] === 'completo' || $c['tipo'] === 'barrido') {
        $gcs = DB::all('SELECT * FROM gcp_conexiones WHERE cuenta_id = ? AND activo = 1' . (!empty($p['gcp_id']) ? ' AND id = ' . (int) $p['gcp_id'] : ''), [$c['cuenta_id']]);
        if (!$gcs && $c['tipo'] === 'gcp') throw new RuntimeException('La cuenta no tiene conexiones activas a Google Cloud.');
        foreach ($gcs as $g) {
            try {
                // Escaneo de VMs concretas (botón «Escanear» en VMs en GCP): sin volver a traer la lista
                if (!empty($p['gcp_vms'])) {
                    if (!empty($p['credencial_id'])) $g['credencial_id'] = (int) $p['credencial_id'];   // credencial elegida en el modal, solo para este escaneo
                    if (!$g['credencial_id']) throw new RuntimeException("«{$g['nombre']}» no tiene credencial del SO para escanear (edita la conexión).");
                    $r = Recoleccion::ejecutarGcp($id, $g, $log, true, array_map('intval', $p['gcp_vms'])); $log("✔ $r"); $resumen[] = $r; continue;
                }
                $r = Gcp::ejecutar($g, $log, $id); $resumen[] = $r;
                // Después de la lista, el escaneo por IAP de las Linux (si la conexión tiene credencial del SO)
                if ($g['credencial_id'] && empty($p['sin_escaneo']) && $c['tipo'] !== 'barrido') { $r = Recoleccion::ejecutarGcp($id, $g, $log, !empty($p['reintentar'])); $log("✔ $r"); $resumen[] = $r; }
            }
            catch (Throwable $t) { $m = $logError("✖ {$g['nombre']}: ", $t); $resumen[] = "{$g['nombre']}: ERROR $m"; if ($c['tipo'] === 'gcp' && count($gcs) === 1) throw $t; }
        }
    }
    if ($c['tipo'] === 'recoleccion' || $c['tipo'] === 'completo') {
        $soloVm = array_map('intval', $p['vms'] ?? []);
        $saltarVm = ($p['solo'] ?? '') === 'equipos';
        if ($saltarVm) $log('Alcance: solo equipos por IP (no se recolectan las VMs de VMware)');
        // Un datacenter: las VMs se buscan aquí, después del barrido de «Todo», para incluir las que acaba de encontrar
        if (!$soloVm && !empty($p['dc'])) {
            $soloVm = array_map('intval', array_column(DB::all('SELECT id FROM vm_vmware WHERE cuenta_id = ? AND vcenter_id = ? AND COALESCE(datacenter, \'\') = ? AND desaparecida_en IS NULL',
                [$c['cuenta_id'], $p['dc']['vcenter_id'], $p['dc']['datacenter']]), 'id'));
            $log('Alcance: datacenter «' . ($p['dc']['datacenter'] ?: 'sin datacenter') . '» · ' . count($soloVm) . ' VMs en el inventario de VMware');
            if (!$soloVm) { $log('· ese datacenter no tiene VMs: no se recolecta nada de VMware'); $resumen[] = 'Datacenter sin VMs'; $saltarVm = true; }
        }
        if (!$saltarVm) {
            $r = Recoleccion::ejecutar($id, (int) $c['cuenta_id'], $soloVm, $log, !empty($p['credencial_id']) ? (int) $p['credencial_id'] : null);
            $log("✔ $r"); $resumen[] = $r;
        }
    }
    // Equipos por IP (físicos…): van en la recolección completa (no en «Reintentar las marcadas», que trae VMs concretas)
    $soloEq = array_map('intval', $p['equipos'] ?? []);
    if ($c['tipo'] === 'equipos' || (in_array($c['tipo'], ['recoleccion', 'completo'], true) && empty($p['vms']) && empty($p['dc']) && ($p['solo'] ?? '') !== 'vmware'
            && DB::val('SELECT COUNT(*) FROM equipos_ip WHERE cuenta_id = ?', [$c['cuenta_id']]))) {
        try { $r = Recoleccion::ejecutarEquipos($id, (int) $c['cuenta_id'], $c['tipo'] === 'equipos' ? $soloEq : [], $log); $log("✔ $r"); $resumen[] = $r; }
        catch (Throwable $t) { if ($c['tipo'] === 'equipos') throw $t; $m = $logError('✖ Equipos por IP: ', $t); $resumen[] = "Equipos por IP: ERROR $m"; }
    }
    // Alertas de cambios (Teams / webhook / correo) de lo que encontró este barrido
    if (in_array($c['tipo'], ['vmware', 'gcp', 'completo', 'barrido'], true)) \App\Services\Alertas::despachar((int) $c['cuenta_id'], $id, $log);
    // Condicional: si la cancelaron, se queda «cancelada»
    DB::run("UPDATE corridas SET estado = 'terminada', resumen = ?, fin = ? WHERE id = ? AND estado = 'corriendo'", [implode(' · ', $resumen), date('Y-m-d H:i:s'), $id]);
} catch (Throwable $t) {
    $m = $logError('✖ ', $t);
    DB::run("UPDATE corridas SET estado = 'fallida', resumen = ?, fin = ? WHERE id = ? AND estado = 'corriendo'", [$m, date('Y-m-d H:i:s'), $id]);
}
// Cadena de integridad: sella los cambios, eventos y bitácora nuevos (si falla, se reintenta en la siguiente vuelta del programador)
try { \App\Services\Cadena::sellar(); } catch (Throwable $t) {}
