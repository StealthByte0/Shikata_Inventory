<?php
namespace App\Services;

use App\Core\Database as DB;

/**
 * Agrupa los servidores en clusters con lo que cada uno reportó en la recolección:
 * Pacemaker/Corosync (corosync.conf + crm_mon + VIPs IPaddr2 del CIB), Oracle RAC (Grid: olsnodes, srvctl) y Veritas VCS (llthosts).
 * Por nodo calcula estado, función (ASCS, ERS, HANA primaria…), IP propia, VIPs que tiene y servicios que corre.
 * Se recalcula completo después de cada recolección (es información derivada).
 */
class Clusters
{
    public const TIPOS = ['pacemaker' => ['Pacemaker / Corosync', 'diagram-3'], 'rac' => ['Oracle RAC', 'database'], 'vcs' => ['Veritas VCS', 'hdd-network']];

    public static function reconstruir(int $cuenta): int
    {
        $srv = DB::all('SELECT s.id, s.hostname, s.fqdn, s.ips, s.ip_acceso, s.cluster_info, v.nombre vm FROM servidores s LEFT JOIN vm_vmware v ON v.id = s.vm_id WHERE s.cuenta_id = ?', [$cuenta]);
        $idx = []; $porId = [];
        foreach ($srv as $s) {
            $porId[(int) $s['id']] = $s;
            foreach ([$s['hostname'], $s['fqdn']] as $n) if ($n) { $idx[self::corto($n)] ??= (int) $s['id']; }
            foreach (array_merge(json_decode((string) $s['ips'], true) ?: [], [$s['ip_acceso']]) as $ip) if ($ip) $idx[$ip] ??= (int) $s['id'];
        }
        // Las VMs "originales" primero; las que parecen copia (HIST, clon, test, copia) al final
        usort($srv, fn($a, $b) => [self::pareceClon($a), $a['id']] <=> [self::pareceClon($b), $b['id']]);
        $grupos = [];
        foreach ($srv as $s) {
            $ci = json_decode((string) $s['cluster_info'], true) ?: [];
            $lista = fn($k) => array_values(array_filter(preg_split('/\s+/', trim((string) ($ci[$k] ?? '')))));
            $activo = fn($svc) => ($ci["svc_$svc"] ?? '') === 'active';
            $base = ['ip_sec' => $lista('ip_sec')];
            if (!empty($ci['pcs_conf']) || $activo('corosync') || $activo('pacemaker')) {
                // Partición = quién ve a quién en línea. Un clon de VM corre pacemaker aislado: se ve solo a sí mismo.
                $on = array_map([self::class, 'corto'], $lista('pcs_online')); sort($on);
                $part = !empty($ci['pcs_estado']) && $on ? implode(',', $on) : ($activo('pacemaker') ? '' : 'detenido');
                self::sumar($grupos, 'pacemaker', $ci['pcs_nombre'] ?? '', $lista('pcs_nodos'), $s, $part, $base + [
                    'corosync' => $ci['svc_corosync'] ?? '?', 'pacemaker' => $ci['svc_pacemaker'] ?? '?',
                    'online' => $lista('pcs_online'), 'offline' => $lista('pcs_offline'), 'estado_visible' => !empty($ci['pcs_estado']),
                    'nodest' => self::pares($ci['pcs_nodest'] ?? ''), 'rsc' => self::recursos($ci['pcs_rsc'] ?? ''), 'vips' => self::pares($ci['pcs_vips'] ?? ''),
                    'unclean' => (int) ($ci['pcs_unclean'] ?? 0), 'fallas' => (int) ($ci['pcs_fallas'] ?? 0), 'detenidos' => (int) ($ci['pcs_detenidos'] ?? 0),
                    'mant' => (int) ($ci['pcs_mant'] ?? 0), 'standby' => (int) ($ci['pcs_standby'] ?? 0)]);
            }
            // Oracle Grid: local_only=TRUE es Oracle Restart (un solo nodo), no es cluster
            if (!empty($ci['ora_home']) && strtoupper((string) ($ci['ora_local'] ?? '')) !== 'TRUE')
                self::sumar($grupos, 'rac', $ci['ora_nombre'] ?? '', $lista('ora_nodos'), $s, '', $base + ['scan' => $lista('ora_scan'), 'vip' => $lista('ora_vip')]);
            if (!empty($ci['vcs_nodos'])) self::sumar($grupos, 'vcs', $ci['vcs_nombre'] ?? '', $lista('vcs_nodos'), $s, '', $base);
        }
        // Mismo cluster partido en varias vistas: la que ve más nodos en línea es el cluster; las demás, particiones aisladas
        // (normalmente clones de VM). Una partición "detenido" junto a una viva es un nodo/clon con pacemaker apagado.
        $porBase = [];
        foreach ($grupos as $k => $g) $porBase[$g['base']][] = $k;
        foreach ($porBase as $claves) {
            if (count($claves) < 2) continue;
            usort($claves, fn($a, $b) => [$grupos[$b]['part'] !== 'duplicado', $grupos[$b]['part'] !== 'detenido', count(explode(',', $grupos[$b]['part']))] <=> [$grupos[$a]['part'] !== 'duplicado', $grupos[$a]['part'] !== 'detenido', count(explode(',', $grupos[$a]['part']))]);
            foreach (array_slice($claves, 1) as $k) $grupos[$k]['aislado'] = true;
        }
        DB::transaccion(function () use ($cuenta, $grupos, $idx, $porId) {
            DB::run('DELETE FROM clusters WHERE cuenta_id = ?', [$cuenta]);
            foreach ($grupos as $clave => $g) {
                [$estado, $alertas, $servicios] = self::evaluar($g);
                $vips = self::vipsCluster($g);
                if (!empty($g['aislado'])) {
                    $estado = 'aislado';
                    $alertas = ['partición aislada: ' . match ($g['part']) { 'detenido' => 'pacemaker detenido', 'duplicado' => 'mismo hostname que otro nodo del cluster', default => 'solo ve en línea a ' . str_replace(',', ' ', $g['part']) }
                        . '. Si es un clon de VM (_HIST, _test, _clon), corre pacemaker con el nombre del cluster original.'];
                }
                $cid = DB::insert('clusters', ['cuenta_id' => $cuenta, 'clave' => $clave, 'tipo' => $g['tipo'], 'nombre' => ($g['nombre'] ?: null),
                    'estado' => $estado, 'alertas' => json_encode($alertas, JSON_UNESCAPED_UNICODE), 'servicios' => json_encode($servicios), 'vips' => json_encode($vips)]);
                // Nodo → servidor: primero los miembros de este grupo (un clon comparte hostname con el original)
                $mio = []; foreach ($g['miembros'] as $sid => $h) $mio[self::corto($h)] = $sid;
                $filas = [];
                if (empty($g['aislado'])) foreach ($g['nodos'] as $n) $filas[] = [$n, $mio[self::corto($n)] ?? $idx[self::corto($n)] ?? $idx[$n] ?? null];
                foreach ($g['miembros'] as $sid => $h) if (!in_array($sid, array_column($filas, 1), true)) $filas[] = [$porId[$sid]['vm'] ?: $h, $sid];
                $ipsVip = array_column($vips, 'ip');
                foreach ($filas as [$n, $sid]) {
                    $d = self::nodo($g, $porId[$sid]['hostname'] ?? $n, $sid ? ($g['reportes'][$sid] ?? null) : null, $estado, $vips);
                    // IP del nodo: la de acceso, salvo que sea una VIP del cluster (entonces otra IP propia)
                    $ip = null;
                    if ($sid) {
                        $s = $porId[$sid];
                        $cand = array_merge([$s['ip_acceso']], json_decode((string) $s['ips'], true) ?: []);
                        foreach ($cand as $c) if ($c && !in_array($c, $ipsVip, true) && !in_array($c, $g['reportes'][$sid]['ip_sec'] ?? [], true)) { $ip = $c; break; }
                        $ip ??= $s['ip_acceso'];
                    }
                    DB::run('INSERT OR IGNORE INTO cluster_nodos (cluster_id, nodo, servidor_id, reporta, en_linea, estado_nodo, funcion, ip, vips, servicios) VALUES (?,?,?,?,?,?,?,?,?,?)',
                        [$cid, $n, $sid, $sid && isset($g['miembros'][$sid]) ? 1 : 0, $d['en_linea'], $d['estado'], $d['funcion'], $ip, implode(' ', $d['vips']) ?: null, $d['servicios'] ?: null]);
                }
            }
        });
        return count($grupos);
    }

    private static function pareceClon(array $s): int
    {
        return (int) (bool) preg_match('/hist|clon|_test|testnfs|copia|copy|_p\d{4,}/i', (string) $s['vm']);
    }

    private static function corto(string $n): string { return strtolower(explode('.', trim($n))[0]); }

    /** "a=b;c=d;" → ['a' => 'b', …] */
    private static function pares(string $t): array
    {
        $r = [];
        foreach (array_filter(explode(';', $t)) as $p) { [$k, $v] = array_pad(explode('=', $p, 2), 2, ''); if ($k !== '') $r[trim($k)] = trim($v); }
        return $r;
    }

    /** "grupo|recurso|tipo|estado|nodos;…" → lista de recursos */
    private static function recursos(string $t): array
    {
        $r = [];
        foreach (array_filter(explode(';', $t)) as $l) {
            [$g, $n, $ti, $e, $no] = array_pad(explode('|', $l, 5), 5, '');
            $r[] = ['grupo' => $g, 'nombre' => $n, 'tipo' => $ti, 'estado' => $e, 'nodos' => array_map([self::class, 'corto'], array_filter(preg_split('/\s+/', trim($no))))];
        }
        return $r;
    }

    private static function sumar(array &$grupos, string $tipo, string $nombre, array $nodos, array $s, string $part, array $reporte): void
    {
        $lista = array_map([self::class, 'corto'], $nodos); sort($lista);
        $base = $tipo . ':' . strtolower($nombre) . ':' . md5(implode(',', $lista) ?: self::corto((string) $s['hostname']));
        $clave = $base . ':' . $part;
        // Mismo hostname que un miembro ya visto = clon de VM: va en su propio renglón
        if (isset($grupos[$clave]) && in_array(self::corto((string) $s['hostname']), array_map([self::class, 'corto'], $grupos[$clave]['miembros']), true)) {
            $clave = $base . ':dup' . $s['id'];
            $part = 'duplicado';
        }
        // Mismo nombre, mismos nodos y misma partición = mismo cluster.
        $grupos[$clave] ??= ['tipo' => $tipo, 'nombre' => $nombre, 'nodos' => $nodos, 'miembros' => [], 'reportes' => [], 'base' => $base, 'part' => $part];
        $grupos[$clave]['miembros'][(int) $s['id']] = (string) $s['hostname'];
        $grupos[$clave]['reportes'][(int) $s['id']] = $reporte;
    }

    /** Lo más completo que reportó algún nodo (todos ven el mismo CIB) */
    private static function mejor(array $g, string $k): array
    {
        $m = [];
        foreach ($g['reportes'] as $r) if (count($r[$k] ?? []) > count($m)) $m = $r[$k];
        return $m;
    }

    /** VIPs del cluster: [['nombre', 'ip', 'nodo'], …] */
    private static function vipsCluster(array $g): array
    {
        $v = [];
        if ($g['tipo'] === 'pacemaker') {
            $rsc = self::mejor($g, 'rsc');
            foreach (self::mejor($g, 'vips') as $nom => $ip) {
                $donde = null;
                foreach ($rsc as $r) if ($r['nombre'] === $nom && in_array($r['estado'], ['Started', 'Promoted', 'Master'], true)) $donde = $r['nodos'][0] ?? null;
                $v[] = ['nombre' => $nom, 'ip' => $ip, 'nodo' => $donde];
            }
        } elseif ($g['tipo'] === 'rac') {
            foreach (self::mejor($g, 'scan') as $ip) $v[] = ['nombre' => 'SCAN', 'ip' => $ip, 'nodo' => null];
            foreach ($g['reportes'] as $sid => $r) foreach ($r['vip'] ?? [] as $ip) $v[] = ['nombre' => 'VIP ' . $g['miembros'][$sid], 'ip' => $ip, 'nodo' => self::corto($g['miembros'][$sid])];
        }
        // VIPs sin recurso conocido (alias/secundarias vistas en el nodo)
        $ya = array_column($v, 'ip');
        foreach ($g['reportes'] as $sid => $r) foreach ($r['ip_sec'] ?? [] as $ip) if (!in_array($ip, $ya, true)) { $v[] = ['nombre' => 'IP secundaria', 'ip' => $ip, 'nodo' => self::corto($g['miembros'][$sid])]; $ya[] = $ip; }
        return $v;
    }

    /** Estado, función, VIPs y servicios de un nodo */
    private static function nodo(array $g, string $nodo, ?array $rep, string $estCluster, array $vips): array
    {
        $c = self::corto($nodo);
        $misVips = array_values(array_map(fn($v) => $v['ip'], array_filter($vips, fn($v) => $v['nodo'] === $c)));
        if ($g['tipo'] === 'rac') return ['en_linea' => null, 'estado' => $rep ? 'miembro' : null, 'funcion' => 'Nodo RAC (activo-activo)', 'vips' => $misVips, 'servicios' => $rep ? 'Oracle Grid / CRS' : ''];
        if ($g['tipo'] === 'vcs') return ['en_linea' => null, 'estado' => $rep ? 'miembro' : null, 'funcion' => 'Nodo VCS', 'vips' => $misVips, 'servicios' => ''];

        $online = []; $offline = []; $nodest = [];
        foreach ($g['reportes'] as $r) {
            foreach ($r['online'] ?? [] as $o) $online[self::corto($o)] = true;
            foreach ($r['offline'] ?? [] as $o) $offline[self::corto($o)] = true;
            foreach ($r['nodest'] ?? [] as $k => $v) $nodest[self::corto($k)] = $v;
        }
        $enLinea = isset($online[$c]) ? 'online' : (isset($offline[$c]) ? 'offline' : null);
        $estado = $nodest[$c] ?? $enLinea;
        if ($estCluster === 'desarmado') $estado = 'cluster detenido';
        elseif (!$estado && $rep && !$rep['estado_visible']) $estado = $rep['pacemaker'] === 'active' ? 'activo (sin detalle: sin root)' : 'pacemaker ' . $rep['pacemaker'];

        $fun = []; $svc = []; $fs = 0; $clones = [];
        foreach (self::mejor($g, 'rsc') as $r) {
            if (!in_array($c, $r['nodos'], true)) continue;
            if (!in_array($r['estado'], ['Started', 'Promoted', 'Unpromoted', 'Master', 'Slave'], true)) continue;
            $txt = $r['grupo'] . ' ' . $r['nombre'];
            if ($r['tipo'] === 'clone') {
                if (preg_match('/hana/i', $txt) && in_array($r['estado'], ['Promoted', 'Master'], true)) $fun[] = 'HANA primaria';
                elseif (preg_match('/hana/i', $txt)) $fun[] = 'HANA secundaria';
                $clones[] = preg_replace('/-clone$/', '', $r['nombre']);
                continue;
            }
            if (preg_match('/^IP(addr2|srcaddr)$/', $r['tipo'])) continue;
            if (preg_match('/^fence_|stonith/i', $r['tipo'] . $r['nombre'])) continue;
            if ($r['tipo'] === 'Filesystem') { $fs++; continue; }
            if (preg_match('/ERS/i', $txt)) $fun[] = 'ERS';
            elseif (preg_match('/A?SCS/i', $txt)) $fun[] = 'ASCS';
            elseif (preg_match('/db2/i', $txt . $r['tipo'])) $fun[] = 'DB2';
            elseif (preg_match('/oracle/i', $r['tipo'])) $fun[] = 'Oracle';
            elseif (preg_match('/nfsserver/i', $r['tipo'])) $fun[] = 'NFS';
            elseif (preg_match('/WD_|WebDisp|_W[A-Z0-9]{2}$|^W[A-Z0-9]{2}$/', $txt)) $fun[] = 'Web Dispatcher';
            elseif ($r['tipo'] === 'SAPInstance') $fun[] = 'SAP ' . $r['nombre'];
            $svc[] = $r['nombre'] . ($r['tipo'] && $r['tipo'] !== 'SAPInstance' ? " ({$r['tipo']})" : '');
        }
        $fun = array_values(array_unique($fun));
        if (!$fun) $fun[] = $misVips ? 'Tiene VIP' : (!self::mejor($g, 'rsc') ? 'sin detalle (recolecta de nuevo)' : ($estado === 'online' ? 'Pasivo (respaldo)' : '—'));
        if ($fs) $svc[] = "$fs filesystem" . ($fs > 1 ? 's' : '');
        if ($clones) $svc[] = 'clones: ' . implode(', ', $clones);
        return ['en_linea' => $enLinea, 'estado' => $estado, 'funcion' => implode(' + ', $fun), 'vips' => $misVips, 'servicios' => implode(' · ', $svc)];
    }

    /** Estado del cluster: ok / alerta / desarmado / incompleto, con la lista de motivos */
    private static function evaluar(array $g): array
    {
        $al = []; $svc = [];
        if ($g['tipo'] === 'pacemaker') {
            $act = 0;
            foreach ($g['reportes'] as $r) { $svc[] = $r['corosync'] . '/' . $r['pacemaker']; if ($r['corosync'] === 'active' && $r['pacemaker'] === 'active') $act++; }
            if (!$act) return ['desarmado', ['corosync y pacemaker detenidos en todos los nodos que reportan (solo queda corosync.conf)'], $svc];
            if ($act < count($g['reportes'])) $al[] = 'pacemaker/corosync detenido en ' . (count($g['reportes']) - $act) . ' nodo(s)';
            $max = fn($k) => max(array_map(fn($r) => (int) ($r[$k] ?? 0), $g['reportes']) ?: [0]);
            if ($max('unclean')) $al[] = 'nodo UNCLEAN';
            if ($off = array_unique(array_merge(...array_map(fn($r) => $r['offline'] ?? [], array_values($g['reportes']))))) $al[] = 'OFFLINE: ' . implode(' ', $off);
            $caidos = array_filter(self::mejor($g, 'rsc'), fn($r) => in_array($r['estado'], ['Stopped', 'FAILED'], true));
            if ($caidos) $al[] = 'recursos detenidos: ' . implode(', ', array_unique(array_column($caidos, 'nombre')));
            elseif ($max('fallas')) $al[] = 'acciones fallidas recientes';
            if ($max('mant')) $al[] = 'modo mantenimiento';
            if ($max('standby')) $al[] = 'nodo en standby';
            if (!array_filter($g['reportes'], fn($r) => $r['estado_visible'])) $al[] = 'estado no visible sin root (crm_mon)';
        }
        $faltan = count(array_unique(array_map([self::class, 'corto'], $g['nodos']))) - count($g['miembros']);
        if ($faltan > 0) $al[] = "$faltan nodo(s) no están en el inventario o no se pudo entrar";
        if (count($g['nodos']) === 1 || (!$g['nodos'] && count($g['miembros']) === 1)) $al[] = 'un solo nodo';
        $graves = array_filter($al, fn($a) => !str_contains($a, 'no visible') && !str_contains($a, 'no están en el inventario'));
        return [$graves ? 'alerta' : ($al ? 'incompleto' : 'ok'), $al, $svc];
    }
}
