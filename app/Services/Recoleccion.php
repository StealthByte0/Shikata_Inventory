<?php
namespace App\Services;

use App\Core\Config;
use App\Core\Database as DB;
use App\Core\Secreto;

/**
 * Recolección del SO con Ansible sobre las VMs que VMware reporta.
 * Por cada VM pendiente se prueba cada credencial (por prioridad) y, con cada una, cada IP de la VM en orden.
 */
class Recoleccion
{
    public const CAMPOS_SO = ['hostname', 'fqdn', 'ips', 'so', 'so_version', 'kernel', 'arquitectura', 'cpu', 'ram_mb', 'swap_mb',
                              'ultimo_reinicio', 'ultimo_parche', 'python', 'selinux', 'zona_horaria', 'fabricante', 'modelo', 'serie'];
    public const LINUX = '/linux|red ?hat|rhel|centos|rocky|alma|oracle|suse|sles|ubuntu|debian|fedora|photon/i';

    public static function disponible(): ?string
    {
        $ap = Config::get('ansible_playbook');
        return is_executable($ap) ? null : 'Ansible no está instalado en el servidor de Shikata (falta ' . $ap . ').';
    }

    /** VMs candidatas: encendidas, Linux según VMware, con IP y no plantillas */
    public static function candidatas(int $cuenta, array $soloVm = []): array
    {
        // Las clasificadas a mano (appliance, template…: ver Marcas) nunca se intentan; así tampoco gastan intentos de faillock
        $w = "cuenta_id = ? AND desaparecida_en IS NULL AND es_template = 0 AND power = 'poweredOn' AND marca IS NULL"; $p = [$cuenta];
        if ($soloVm) { $w .= ' AND id IN (' . implode(',', array_fill(0, count($soloVm), '?')) . ')'; array_push($p, ...$soloVm); }
        return array_values(array_filter(DB::all("SELECT * FROM vm_vmware WHERE $w ORDER BY nombre", $p),
            fn($v) => preg_match(self::LINUX, (string) $v['os_vmware'] . ' ' . (string) $v['os_config']) && json_decode((string) $v['ips'], true)));
    }

    /** Por qué una credencial no se puede usar (o null si está completa) */
    public static function incompleta(array $c): ?string
    {
        if ($c['auth'] === 'llave' && empty($c['llave'])) return "«{$c['nombre']}» es por llave pero no tiene llave cargada.";
        if ($c['auth'] === 'password' && empty($c['secreto'])) return "«{$c['nombre']}» es por contraseña pero no tiene contraseña guardada.";
        return null;
    }

    public static function ejecutar(int $corrida, int $cuenta, array $soloVm, callable $log, ?int $soloCred = null): string
    {
        if ($e = self::disponible()) throw new \RuntimeException($e);
        $vms = self::candidatas($cuenta, $soloVm);
        $creds = DB::all('SELECT * FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, id', [$cuenta]);
        if (!$creds) throw new \RuntimeException('La cuenta no tiene credenciales SSH activas.');
        // Usuario elegido al reintentar: solo esa credencial
        if ($soloCred) {
            $creds = array_values(array_filter($creds, fn($c) => (int) $c['id'] === $soloCred));
            if (!$creds) throw new \RuntimeException('La credencial elegida no existe o está inactiva.');
            $log("Usuario elegido: «{$creds[0]['nombre']}» ({$creds[0]['usuario']}); no se prueban las demás credenciales.");
        }
        $log(count($vms) . ' VMs Linux encendidas con IP; ' . count($creds) . ' credencial(es).');
        $pend = []; foreach ($vms as $v) $pend[$v['id']] = ['vm' => $v, 'ips' => json_decode($v['ips'], true)];
        $ok = 0; $dir = BASE_PATH . "/storage/corridas/$corrida"; @mkdir($dir, 0700, true);
        $total = count($vms);
        $prog = function (string $fase, ?string $tag = null, int $loteN = 0) use ($corrida, &$ok, &$pend, $total, $dir) {
            Progreso::escribir($corrida, ['tipo' => 'recoleccion', 'total' => $total, 'ok' => $ok, 'pendientes' => count($pend), 'fase' => $fase,
                'lote' => $tag ? ['dir' => "$dir/$tag", 'hechos' => "$dir/$tag.hechos", 'total' => $loteN] : null]);
        };
        $prog('Preparando');
        foreach ($creds as $c) {
            if (!$pend) break;
            if ($falta = self::incompleta($c)) { $log("✖ Se salta: $falta"); continue; }
            // Canario: antes de usar la credencial en todas, se prueba en 3. Si las 3 la rechazan, no se usa:
            // así una contraseña equivocada no suma intentos fallidos (faillock) en toda la flota.
            $muestra = count($pend) > 3 ? array_slice($pend, 0, 3, true) : [];
            if ($muestra) {
                $log("Credencial «{$c['nombre']}»: probando primero en " . count($muestra) . ' VMs (canario)…');
                $prog("Canario de «{$c['nombre']}»", "c{$c['id']}_canario", count($muestra));
                $res = self::correrLote($dir, "c{$c['id']}_canario", $muestra, 0, $c, $log);
                foreach ($muestra as $vmId => $x) self::anotar($corrida, $cuenta, $vmId, $x, 0, $c, $res, $pend, $ok);
                $tipos = array_intersect_key($res['tipo'], $muestra);
                if (!$res['ok'] && count($tipos) === count($muestra) && count(array_filter($tipos, fn($t) => $t === 'auth')) === count($muestra)) {
                    $log("✖ «{$c['nombre']}» fue rechazada en las " . count($muestra) . ' VMs del canario: NO se usa en las demás para no bloquear la cuenta (faillock). Revisa usuario/contraseña/llave.');
                    continue;
                }
            }
            $maxIps = max(array_map(fn($x) => count($x['ips']), $pend) ?: [0]);
            for ($i = 0; $i < $maxIps && $pend; $i++) {
                $lote = array_filter($pend, fn($x) => isset($x['ips'][$i]));
                if ($i === 0) $lote = array_diff_key($lote, $muestra);
                if (!$lote) continue;
                $log("Credencial «{$c['nombre']}» ({$c['usuario']}), IP #" . ($i + 1) . ': ' . count($lote) . ' VMs…');
                $prog("«{$c['nombre']}» · IP #" . ($i + 1), "c{$c['id']}_ip$i", count($lote));
                $res = self::correrLote($dir, "c{$c['id']}_ip$i", $lote, $i, $c, $log);
                foreach ($lote as $vmId => $x) self::anotar($corrida, $cuenta, $vmId, $x, $i, $c, $res, $pend, $ok);
            }
        }
        $prog('Terminado');
        Barrido::ligar($cuenta);
        $ncl = Clusters::reconstruir($cuenta);
        if ($ncl) $log("Clusters detectados: $ncl");
        foreach (glob("$dir/*") ?: [] as $f) @unlink($f); @rmdir($dir);
        return "$ok de " . count($vms) . ' VMs recolectadas' . ($pend ? '; ' . count($pend) . ' sin acceso (ver «Sin acceso»)' : '');
    }

    /** Equipos dados de alta por IP (físicos u otros) de la cuenta; $solo filtra por id */
    public static function equipos(int $cuenta, array $solo = []): array
    {
        $w = 'cuenta_id = ?'; $p = [$cuenta];
        if ($solo) { $w .= ' AND id IN (' . implode(',', array_fill(0, count($solo), '?')) . ')'; array_push($p, ...$solo); }
        return DB::all("SELECT * FROM equipos_ip WHERE $w ORDER BY ip", $p);
    }

    /**
     * Recolección de los equipos por IP. Igual que las VMs (canario de 3, solo lectura), pero cada equipo
     * puede pedir una credencial concreta (credencial_id) o probar todas por prioridad (NULL).
     */
    public static function ejecutarEquipos(int $corrida, int $cuenta, array $solo, callable $log): string
    {
        if ($e = self::disponible()) throw new \RuntimeException($e);
        $eqs = self::equipos($cuenta, $solo);
        if (!$eqs) return 'Sin equipos por IP';
        $creds = DB::all('SELECT * FROM credenciales WHERE cuenta_id = ? AND activo = 1 ORDER BY prioridad, id', [$cuenta]);
        if (!$creds) throw new \RuntimeException('La cuenta no tiene credenciales SSH activas.');
        $log(count($eqs) . ' equipo(s) por IP; ' . count($creds) . ' credencial(es).');
        $pend = []; foreach ($eqs as $q) $pend[(int) $q['id']] = ['vm' => ['id' => null, 'nombre' => $q['nombre'] ?: $q['ip'], 'bios_uuid' => null], 'ips' => [$q['ip']], 'eq' => $q];
        $ok = 0; $total = count($pend); $dir = BASE_PATH . "/storage/corridas/{$corrida}_eq"; @mkdir($dir, 0700, true);
        $prog = function (string $fase, ?string $tag = null, int $n = 0) use ($corrida, &$ok, &$pend, $total, $dir) {
            Progreso::escribir($corrida, ['tipo' => 'recoleccion', 'total' => $total, 'ok' => $ok, 'pendientes' => count($pend), 'fase' => $fase,
                'lote' => $tag ? ['dir' => "$dir/$tag", 'hechos' => "$dir/$tag.hechos", 'total' => $n] : null]);
        };
        $prog('Equipos por IP');
        try {
            foreach ($creds as $c) {
                $lote = array_filter($pend, fn($x) => !$x['eq']['credencial_id'] || (int) $x['eq']['credencial_id'] === (int) $c['id']);
                if (!$lote) continue;
                if ($falta = self::incompleta($c)) { $log("✖ Se salta: $falta"); continue; }
                $muestra = count($lote) > 3 ? array_slice($lote, 0, 3, true) : [];
                if ($muestra) {
                    $log("Credencial «{$c['nombre']}»: probando primero en 3 equipos (canario)…");
                    $prog("Canario de «{$c['nombre']}»", "e{$c['id']}_canario", 3);
                    $res = self::correrLote($dir, "e{$c['id']}_canario", $muestra, 0, $c, $log, 'eq');
                    foreach ($muestra as $id => $x) self::anotarEquipo($corrida, $cuenta, $id, $x, $c, $res, $pend, $ok);
                    $tipos = array_intersect_key($res['tipo'], $muestra);
                    if (!$res['ok'] && count($tipos) === 3 && count(array_filter($tipos, fn($t) => $t === 'auth')) === 3) {
                        $log("✖ «{$c['nombre']}» fue rechazada en los 3 equipos del canario: NO se usa en los demás (faillock).");
                        continue;
                    }
                    $lote = array_diff_key($lote, $muestra);
                }
                if (!$lote) continue;
                $log("Credencial «{$c['nombre']}» ({$c['usuario']}): " . count($lote) . ' equipo(s)…');
                $prog("«{$c['nombre']}» · equipos", "e{$c['id']}", count($lote));
                $res = self::correrLote($dir, "e{$c['id']}", $lote, 0, $c, $log, 'eq');
                foreach ($lote as $id => $x) self::anotarEquipo($corrida, $cuenta, $id, $x, $c, $res, $pend, $ok);
            }
            // Pidieron una credencial que ya no está activa
            $activas = array_map('intval', array_column($creds, 'id'));
            foreach ($pend as $id => $x) if ($x['eq']['credencial_id'] && !in_array((int) $x['eq']['credencial_id'], $activas, true))
                DB::update('equipos_ip', $id, ['ultimo_resultado' => 'config', 'ultimo_detalle' => 'La credencial elegida no está activa: elige otra o «todas por prioridad».', 'ultimo_intento' => date('Y-m-d H:i:s')]);
        } finally {
            foreach (glob("$dir/*") ?: [] as $f) is_dir($f) ? @rmdir($f) : @unlink($f); @rmdir($dir);
        }
        $prog('Terminado');
        Barrido::ligar($cuenta);
        if ($ncl = Clusters::reconstruir($cuenta)) $log("Clusters detectados: $ncl");
        return "$ok de $total equipos por IP recolectados" . ($pend ? '; ' . count($pend) . ' sin acceso (ver «Equipos por IP»)' : '');
    }

    /**
     * Escaneo de las Linux de GCP por túnel IAP con la credencial del SO que eligió la conexión. Solo lectura.
     * Sin canario que corte (la contraseña se va desplegando VM por VM): 1 intento por VM, y una VM que rechazó
     * la contraseña no se vuelve a intentar en 24 h (máximo 1 fallo de faillock por día), salvo $reintentar.
     */
    public static function ejecutarGcp(int $corrida, array $con, callable $log, bool $reintentar = false, array $solo = []): string
    {
        if ($e = self::disponible()) throw new \RuntimeException($e);
        if (empty($con['credencial_id'])) return "{$con['nombre']}: sin credencial del SO para escanear (edita la conexión)";
        $cuenta = (int) $con['cuenta_id'];
        $c = DB::one('SELECT * FROM credenciales WHERE id = ? AND cuenta_id = ?', [$con['credencial_id'], $cuenta]);
        if (!$c) throw new \RuntimeException('La credencial elegida para GCP ya no existe.');
        if ($falta = self::incompleta($c)) throw new \RuntimeException($falta);
        // Sin sesión válida, cada túnel falla igual que «sin red»: mejor detenerse y decirlo
        $est = GcloudSesion::estado($con);
        if (!$est['valida']) throw new \RuntimeException("Identidad de Google de «{$con['nombre']}» ({$est['cuenta']}): {$est['error']}");
        // VMs elegidas a mano (botón «Escanear» de una VM): decisión explícita, no depende de los ambientes habilitados ni de la espera de 24 h
        if ($solo) {
            $amb = ['elegidas a mano']; $reintentar = true;
            $vms = DB::all("SELECT * FROM vm_gcp WHERE conexion_id = ? AND desaparecida_en IS NULL AND familia = 'linux' AND gke = 0 AND estado = 'RUNNING' AND marca IS NULL AND id IN ("
                           . implode(',', array_fill(0, count($solo), '?')) . ') ORDER BY proyecto, nombre', [$con['id'], ...$solo]);
        } else {
            $amb = Gcp::ambientesEscaneo($con);
            if (!$amb) return "{$con['nombre']}: ningún ambiente habilitado para escanear";
            $vms = DB::all("SELECT * FROM vm_gcp WHERE conexion_id = ? AND desaparecida_en IS NULL AND familia = 'linux' AND gke = 0 AND estado = 'RUNNING' AND marca IS NULL AND ambiente IN ("
                           . implode(',', array_fill(0, count($amb), '?')) . ') ORDER BY proyecto, nombre', [$con['id'], ...$amb]);
        }
        $limite = date('Y-m-d H:i:s', time() - 86400);
        $saltadas = 0; $pend = [];
        foreach ($vms as $v) {
            if (!$reintentar && $v['escaneo_res'] === 'auth' && $v['escaneo_en'] > $limite) { $saltadas++; continue; }
            $pend[(int) $v['id']] = ['vm' => ['id' => null, 'nombre' => $v['nombre'], 'bios_uuid' => null], 'ips' => [$v['nombre']], 'g' => $v,
                'proxy' => Gcp::gcloud() . " compute start-iap-tunnel {$v['nombre']} 22 --listen-on-stdin --project {$v['proyecto']} --zone {$v['zona']} --verbosity=warning"];
        }
        $log("Escaneo GCP por IAP con «{$c['nombre']}» ({$c['usuario']}): " . count($pend) . ' Linux RUNNING en ' . implode(', ', $amb)
             . ($saltadas ? "; $saltadas se saltan (rechazaron la contraseña hace menos de 24 h)" : ''));
        if (!$pend) return "GCP: nada que escanear" . ($saltadas ? " ($saltadas en espera por contraseña rechazada)" : '');
        [$env, $limpiarId, $errId] = GcloudSesion::abrir($con);   // los túneles IAP van con la identidad de la conexión
        if ($errId) throw new \RuntimeException($errId);
        foreach ($pend as &$x) $x['proxy'] = GcloudSesion::prefijo($env) . $x['proxy']; unset($x);
        $total = count($pend); $ok = 0; $dir = BASE_PATH . "/storage/corridas/{$corrida}_gcp"; @mkdir($dir, 0700, true);
        $c['_forks'] = (int) Config::get('forks_gcp', 10);   // cada host abre su túnel IAP (un proceso gcloud): menos en paralelo
        $tipos = [];
        try {
            foreach (array_chunk($pend, 40, true) as $n => $lote) {
                Progreso::escribir($corrida, ['tipo' => 'recoleccion', 'total' => $total, 'ok' => $ok, 'pendientes' => $total - $ok, 'fase' => 'GCP por IAP',
                    'lote' => ['dir' => "$dir/g$n", 'hechos' => "$dir/g$n.hechos", 'total' => count($lote)]]);
                $res = self::correrLote($dir, "g$n", $lote, 0, $c, $log, 'gcp');
                $ahora = date('Y-m-d H:i:s');
                foreach ($lote as $id => $x) {
                    $g = $x['g']; $t = 'ok'; $det = "Entró con «{$c['nombre']}»"; $sid = null;
                    if (isset($res['ok'][$id])) {
                        try { $sid = self::guardar($cuenta, $x['vm'], $res['ok'][$id], (int) $c['id'], (string) $g['ip_primaria'],
                                  ['entorno' => Gcp::ENTORNO[$g['ambiente']] ?? null, 'sitio' => 'GCP']); $ok++; }
                        catch (\RuntimeException $e) { $t = 'error'; $det = $e->getMessage(); }
                    } else {
                        $t = $res['tipo'][$id] ?? 'fallo';
                        $crudo = mb_substr(trim(preg_replace('/\s+/', ' ', $res['msg'][$id] ?? '')), -300);
                        $det = $t === 'auth' ? (preg_match('/Permission denied \((publickey[^)]*)\)/', $crudo, $mm) && !str_contains($mm[1], 'password')
                                ? "La VM no acepta contraseña por SSH (solo {$mm[1]})." : "«{$c['nombre']}» rechazada (¿falta el password nuevo en esta VM?). Se reintenta en 24 h.") . " [ssh: $crudo]"
                             : $crudo;
                    }
                    $tipos[$t] = ($tipos[$t] ?? 0) + 1;
                    DB::update('vm_gcp', $id, array_filter(['servidor_id' => $sid], fn($v) => $v !== null) + ['escaneo_res' => $t, 'escaneo_detalle' => $det, 'escaneo_en' => $ahora]);
                    DB::insert('intentos', ['corrida_id' => $corrida, 'cuenta_id' => $cuenta, 'ip' => $g['ip_primaria'], 'credencial_id' => $c['id'], 'resultado' => $t,
                        'detalle' => "GCP {$g['proyecto']}/{$g['nombre']}: " . mb_substr($det, 0, 500)]);
                }
            }
        } finally {
            foreach (glob("$dir/*") ?: [] as $f) is_dir($f) ? @rmdir($f) : @unlink($f); @rmdir($dir);
            $limpiarId();
        }
        $nombres = ['ok' => 'recolectadas', 'auth' => 'contraseña rechazada', 'red' => 'sin conexión por IAP', 'error' => 'con error'];
        $txt = "GCP: $ok de $total Linux recolectadas por IAP" . (($r = array_diff_key($tipos, ['ok' => 1])) ? ' (' . implode(', ', array_map(fn($k, $v) => "$v " . ($nombres[$k] ?? $k), array_keys($r), $r)) . ')' : '')
             . ($saltadas ? "; $saltadas en espera 24 h" : '');
        return $txt;
    }

    private static function anotarEquipo(int $corrida, int $cuenta, int $id, array $x, array $c, array $res, array &$pend, int &$ok): void
    {
        $ip = $x['ips'][0]; $ahora = date('Y-m-d H:i:s');
        if (isset($res['ok'][$id])) {
            try {
                $sid = self::guardar($cuenta, $x['vm'], $res['ok'][$id], (int) $c['id'], $ip, $x['eq']);
                DB::update('equipos_ip', $id, ['servidor_id' => $sid, 'ultimo_resultado' => 'ok', 'ultimo_detalle' => "Entró con «{$c['nombre']}»", 'ultimo_intento' => $ahora]);
                DB::insert('intentos', ['corrida_id' => $corrida, 'cuenta_id' => $cuenta, 'equipo_id' => $id, 'ip' => $ip, 'credencial_id' => $c['id'], 'resultado' => 'ok', 'detalle' => "servidor $sid"]);
                unset($pend[$id]); $ok++; return;
            } catch (\RuntimeException $e) { $res['tipo'][$id] = 'error'; $res['msg'][$id] = $e->getMessage(); }
        }
        $t = $res['tipo'][$id] ?? 'fallo'; $m = mb_substr($res['msg'][$id] ?? '', -600);
        DB::update('equipos_ip', $id, ['ultimo_resultado' => $t, 'ultimo_detalle' => "«{$c['nombre']}»: " . mb_substr(trim($m), -300), 'ultimo_intento' => $ahora]);
        DB::insert('intentos', ['corrida_id' => $corrida, 'cuenta_id' => $cuenta, 'equipo_id' => $id, 'ip' => $ip, 'credencial_id' => $c['id'], 'resultado' => $t, 'detalle' => $m]);
    }

    /**
     * Prueba UNA credencial contra UNA VM (todas sus IPs, en orden, hasta que una entre). Solo lectura.
     * Si entra, el servidor se guarda en el inventario igual que en una corrida.
     * @return array{ok:bool, ip:?string, tipo:?string, msg:string, servidor:?array, intentos:array}
     */
    public static function probar(int $cuenta, int $credId, int $vmId): array
    {
        if ($e = self::disponible()) return ['ok' => false, 'msg' => $e, 'intentos' => []];
        $c = DB::one('SELECT * FROM credenciales WHERE id = ? AND cuenta_id = ?', [$credId, $cuenta]);
        $vm = DB::one('SELECT * FROM vm_vmware WHERE id = ? AND cuenta_id = ?', [$vmId, $cuenta]);
        if (!$c || !$vm) return ['ok' => false, 'msg' => 'No existe la credencial o la VM en esta cuenta.', 'intentos' => []];
        if ($falta = self::incompleta($c)) return ['ok' => false, 'tipo' => 'config', 'msg' => $falta . ' Edítala antes de probar.', 'intentos' => []];
        $ips = json_decode((string) $vm['ips'], true) ?: [];
        if (!$ips) return ['ok' => false, 'msg' => 'VMware no reporta IP para esa VM.', 'intentos' => []];
        $dir = BASE_PATH . '/storage/corridas/prueba_' . bin2hex(random_bytes(4)); @mkdir($dir, 0700, true);
        $intentos = []; $r = ['ok' => false, 'ip' => null, 'tipo' => null, 'msg' => '', 'servidor' => null];
        try {
            foreach ($ips as $i => $ip) {
                $res = self::correrLote($dir, "p$i", [$vmId => ['vm' => $vm, 'ips' => $ips]], $i, $c, fn() => null);
                if (isset($res['ok'][$vmId])) {
                    $sid = self::guardar($cuenta, $vm, $res['ok'][$vmId], (int) $c['id'], $ip);
                    Clusters::reconstruir($cuenta);
                    DB::insert('intentos', ['cuenta_id' => $cuenta, 'vm_id' => $vmId, 'ip' => $ip, 'credencial_id' => $c['id'], 'resultado' => 'ok', 'detalle' => "prueba manual, servidor $sid"]);
                    $intentos[] = ['ip' => $ip, 'resultado' => 'ok', 'detalle' => 'Entró'];
                    $s = DB::one('SELECT id, hostname, so, kernel, uuid, uuid_fuente, ultimo_error FROM servidores WHERE id = ?', [$sid]);
                    return ['ok' => true, 'ip' => $ip, 'tipo' => 'ok', 'msg' => 'Entró', 'servidor' => $s, 'intentos' => $intentos];
                }
                $t = $res['tipo'][$vmId] ?? 'fallo'; $m = trim(mb_substr($res['msg'][$vmId] ?? '', -300));
                DB::insert('intentos', ['cuenta_id' => $cuenta, 'vm_id' => $vmId, 'ip' => $ip, 'credencial_id' => $c['id'], 'resultado' => $t, 'detalle' => "prueba manual: $m"]);
                $intentos[] = ['ip' => $ip, 'resultado' => $t, 'detalle' => $m];
                $r = ['ok' => false, 'ip' => $ip, 'tipo' => $t, 'msg' => $m, 'servidor' => null];
                if ($t === 'auth') break;   // la credencial fue rechazada: no gastar más intentos (faillock)
            }
        } catch (\RuntimeException $e) {
            $r['msg'] = $e->getMessage();
        } finally {
            foreach (glob("$dir/*/*") ?: [] as $f) @unlink($f); foreach (glob("$dir/*") ?: [] as $f) is_dir($f) ? @rmdir($f) : @unlink($f); @rmdir($dir);
        }
        return $r + ['intentos' => $intentos];
    }

    private static function anotar(int $corrida, int $cuenta, int $vmId, array $x, int $i, array $c, array $res, array &$pend, int &$ok): void
    {
        $ip = $x['ips'][$i];
        if (isset($res['ok'][$vmId])) {
            try {
                $sid = self::guardar($cuenta, $x['vm'], $res['ok'][$vmId], (int) $c['id'], $ip);
                DB::insert('intentos', ['corrida_id' => $corrida, 'cuenta_id' => $cuenta, 'vm_id' => $vmId, 'ip' => $ip, 'credencial_id' => $c['id'], 'resultado' => 'ok', 'detalle' => "servidor $sid"]);
                unset($pend[$vmId]); $ok++; return;
            } catch (\RuntimeException $e) { $res['tipo'][$vmId] = 'error'; $res['msg'][$vmId] = $e->getMessage(); }
        }
        DB::insert('intentos', ['corrida_id' => $corrida, 'cuenta_id' => $cuenta, 'vm_id' => $vmId, 'ip' => $ip, 'credencial_id' => $c['id'],
            'resultado' => $res['tipo'][$vmId] ?? 'fallo', 'detalle' => mb_substr($res['msg'][$vmId] ?? '', -600)]);
    }

    /**
     * Variables y entorno de Ansible para entrar con una credencial (usuario, contraseña o llave, sudo, bastión).
     * Lo comparten la recolección y la medición CSD. $extraEnv se suma al entorno base.
     * $cx debe vivir mientras corre Ansible: al destruirse borra la llave temporal.
     */
    public static function conexionAnsible(array $c, Conexion $cx, array $extraEnv = []): array
    {
        $vars = ['ansible_user' => $c['usuario'],
                 'ansible_ssh_common_args' => '-o StrictHostKeyChecking=accept-new -o UserKnownHostsFile=' . BASE_PATH . '/storage/known_hosts -o ConnectTimeout=' . (int) Config::get('timeout_ssh', 15)];
        $env = ['ANSIBLE_STDOUT_CALLBACK' => 'ansible.builtin.minimal', 'ANSIBLE_CALLBACK_PLUGINS' => BASE_PATH . '/ansible/callback_plugins',
                'ANSIBLE_CALLBACKS_ENABLED' => 'atalaya', 'ANSIBLE_NOCOLOR' => '1', 'ANSIBLE_HOST_KEY_CHECKING' => 'False', 'ANSIBLE_RETRY_FILES_ENABLED' => 'False',
                'ANSIBLE_FORKS' => (string) ($c['_forks'] ?? Config::get('forks', 25)), 'ANSIBLE_TIMEOUT' => (string) Config::get('timeout_ssh', 15),
                'ANSIBLE_LOCAL_TEMP' => Conexion::tmp(), 'ANSIBLE_REMOTE_TMP' => '/tmp/.ansible-atalaya-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $c['usuario']), 'ANSIBLE_SSH_CONTROL_PATH_DIR' => Conexion::tmp() . '/cp',
                'ANSIBLE_CONFIG' => BASE_PATH . '/ansible/ansible.cfg', 'HOME' => getenv('HOME') ?: '/tmp', 'PATH' => getenv('PATH')];
        if ($c['auth'] === 'llave') {
            $vars['ansible_ssh_private_key_file'] = $cx->archivoLlave(Secreto::descifrar($c['llave']));
            if ($pp = Secreto::descifrar($c['passphrase'])) $env += ['SSH_ASKPASS' => self::askpass(), 'SSH_ASKPASS_REQUIRE' => 'force', 'ATL_ASKPASS' => $pp, 'DISPLAY' => ':0'];
        } else {
            $vars['ansible_password'] = Secreto::descifrar($c['secreto']);
            $vars['ansible_ssh_password_mechanism'] = 'ssh_askpass';
        }
        if ($c['become'] !== 'ninguno') {
            $vars['atalaya_become'] = true; $vars['ansible_become_method'] = $c['become'];
            $bp = Secreto::descifrar($c['become_pass']) ?: ($c['auth'] === 'password' ? Secreto::descifrar($c['secreto']) : null);
            if ($bp) $vars['ansible_become_password'] = $bp;
        }
        if ($c['bastion_id']) {
            $b = $cx->bastion((int) $c['bastion_id']);
            if ($b['modo'] === 'alias') $vars['ansible_ssh_common_args'] .= ' -o ProxyJump=' . $b['alias'];
            elseif ($b['auth'] === 'llave' && empty($b['passphrase']))
                $vars['ansible_ssh_common_args'] .= " -o ProxyCommand=\"ssh -F /dev/null -i {$b['llave_path']} -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile=" . BASE_PATH . "/storage/known_hosts -p {$b['puerto']} -W %h:%p {$b['usuario']}@{$b['host']}\"";
            else throw new \RuntimeException('Bastión manual con contraseña o passphrase: por ahora solo se soporta para el barrido de VMware. Usa un bastión con llave sin passphrase o un alias.');
        }
        return [$vars, $extraEnv + $env];
    }

    /** Un ansible-playbook para un lote con una credencial y la IP #i de cada VM */
    public static function correrLote(string $dir, string $tag, array $lote, int $i, array $c, callable $log, string $pref = 'vm'): array
    {
        $out = "$dir/$tag"; @mkdir($out, 0700, true);
        $resf = "$dir/$tag.res.json";
        $cx = new Conexion();
        [$vars, $env] = self::conexionAnsible($c, $cx, ['ATALAYA_RESULTADO' => $resf, 'ATALAYA_PROGRESO' => "$dir/$tag.hechos"]);
        $vars['atalaya_salida'] = $out;
        $hosts = [];
        foreach ($lote as $vmId => $x) {
            $hosts["$pref$vmId"] = ['ansible_host' => $x['ips'][$i]];
            // GCP: cada host llega por su propio túnel IAP (ProxyCommand), en lugar del bastión de la credencial.
            // Un solo intento de contraseña por conexión (ssh reintenta 3 por defecto: cuidaría mal el faillock).
            if (!empty($x['proxy'])) $hosts["$pref$vmId"]['ansible_ssh_common_args'] = preg_replace('/ -o Proxy(Jump|Command)=.*$/', '', $vars['ansible_ssh_common_args'])
                . ' -o NumberOfPasswordPrompts=1 -o ProxyCommand="' . str_replace('"', '', $x['proxy']) . '"';
        }
        $inv = "$dir/$tag.inv.json";
        $old = umask(0077);
        file_put_contents($inv, Conexion::inventario(['all' => ['hosts' => $hosts, 'vars' => $vars]]));
        umask($old);
        $cmd = [Config::get('ansible_playbook'), '-i', $inv, BASE_PATH . '/ansible/recolectar.yml'];
        $dbg = getenv('ATALAYA_DEBUG');   // ruta de un archivo: guarda la salida de Ansible con -vvvv (diagnóstico)
        if ($dbg) $env['ANSIBLE_VERBOSITY'] = '4';
        $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dbg ?: '/dev/null', 'a'], 2 => ['pipe', 'w']], $pipes, BASE_PATH, $env);
        $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]); $rc = proc_close($p);
        @unlink($inv); @unlink("$dir/$tag.hechos");
        // Si Ansible no llegó a correr (error de configuración), no es culpa de los servidores: se detiene la corrida
        if (!is_file($resf)) {
            foreach (glob("$out/*") ?: [] as $f) @unlink($f); @rmdir($out);
            throw new \RuntimeException("Ansible no pudo ejecutarse (rc $rc): " . mb_substr(trim(preg_replace('/\s+/', ' ', $stderr)), 0, 400));
        }
        $j = json_decode((string) file_get_contents($resf), true) ?: []; @unlink($resf);
        $r = ['ok' => [], 'tipo' => [], 'msg' => []];
        foreach ($lote as $vmId => $x) {
            $f = "$out/$pref$vmId.json";
            if (is_file($f)) { if ($dbg) file_put_contents($dbg, "\n=== $f\n" . file_get_contents($f) . "\n", FILE_APPEND); $r['ok'][$vmId] = json_decode(file_get_contents($f), true); @unlink($f); }
        }
        @rmdir($out);
        foreach ($j as $h => $hr) {
            if (!str_starts_with($h, $pref)) continue;
            $vmId = (int) substr($h, strlen($pref));
            if (isset($r['ok'][$vmId])) continue;
            $m = (string) ($hr['msg'] ?? '');
            $r['tipo'][$vmId] = $hr['tipo'] === 'unreachable' ? (preg_match('/Permission denied|Authentication|password|Invalid\/incorrect/i', $m) ? 'auth' : 'red') : 'error';
            $r['msg'][$vmId] = $m;
        }
        $log('  → ' . count($r['ok']) . ' ok, ' . count(array_filter($r['tipo'], fn($t) => $t === 'red')) . ' sin red, ' . count(array_filter($r['tipo'], fn($t) => $t === 'auth')) . ' credencial rechazada');
        return $r;
    }

    public static function askpass(): string
    {
        $f = BASE_PATH . '/bin/askpass.sh';
        if (!is_file($f)) { file_put_contents($f, "#!/bin/sh\nprintf '%s\\n' \"\$ATL_ASKPASS\"\n"); chmod($f, 0700); }
        return $f;
    }

    private static function motivoSudo(array $d): string
    {
        $t = ($d['become_salida'] ?? '') . ' ' . ($d['become_error'] ?? '');
        $base = ' Los datos se leyeron sin privilegio; el UUID se tomó de VMware.';
        if (str_contains($t, 'is not allowed to execute') || str_contains($t, "' as root on ")) return 'sudo no permite ejecutar un shell con este usuario (sudo «ALL salvo shells»).' . $base;
        if (preg_match('/not in the sudoers|may not run sudo/i', $t)) return 'El usuario no tiene sudo en este servidor.' . $base;
        if (preg_match('/incorrect password|Sorry, try again|password is required|a password is required/i', $t)) return 'sudo rechazó la contraseña (revisa «Contraseña de sudo» de la credencial).' . $base;
        if (preg_match('/timeout|Timeout/', $t)) return 'sudo no contestó a tiempo.' . $base;
        return 'sudo falló: ' . mb_substr(trim(preg_replace('/\s+/', ' ', $t)), 0, 160) . '.' . $base;
    }

    /** Alta o actualización del servidor por UUID; respeta los campos editados a mano */
    private static function guardar(int $cuenta, array $vm, array $d, int $cred, string $ip, ?array $eq = null): int
    {
        $h = [];
        foreach (preg_split('/\r?\n/', (string) ($d['salida'] ?? '')) as $l)
            if (preg_match('/^ATL_([a-z_]+)=(.*)$/', trim($l), $m)) $h[$m[1]] = trim($m[2]);
        if (empty($h['fin'])) throw new \RuntimeException('Salida incompleta de ' . $vm['nombre']);
        $sudoFallo = !empty($d['become_error']);
        $uuid = Uuid::normal($h['uuid'] ?? null); $fuente = 'so';
        if (!$uuid && !empty($vm['bios_uuid'])) { $uuid = Uuid::invertido($vm['bios_uuid']); $fuente = 'vmware'; }
        // Equipo por IP sin sudo: no hay product_uuid ni VMware; se usa /etc/machine-id (estable y legible por cualquiera)
        if (!$uuid && preg_match('/^[0-9a-f]{32}$/', $mid = strtolower(trim($h['machine_id'] ?? '')))) {
            $uuid = substr($mid, 0, 8) . '-' . substr($mid, 8, 4) . '-' . substr($mid, 12, 4) . '-' . substr($mid, 16, 4) . '-' . substr($mid, 20); $fuente = 'machine-id';
        }
        if (!$uuid) throw new \RuntimeException("Sin UUID para {$vm['nombre']} (sin sudo no se lee product_uuid y no hay /etc/machine-id)");
        $n = fn($k) => isset($h[$k]) && $h[$k] !== '' ? $h[$k] : null;
        $so = $n('redhat_release') ?: $n('so');
        $parche = $n('ultimo_parche');
        $datos = ['hostname' => $n('hostname'), 'fqdn' => $n('fqdn'), 'ips' => json_encode(array_values(array_filter(explode(' ', (string) $n('ips'))))),
                  'so' => $so, 'so_version' => $n('version'), 'kernel' => $n('kernel'), 'arquitectura' => $n('arquitectura'),
                  'cpu' => (int) $n('cpu') ?: null, 'ram_mb' => (int) $n('ram_mb') ?: null, 'swap_mb' => $n('swap_mb') !== null ? (int) $n('swap_mb') : null,
                  'ultimo_reinicio' => $n('arranque'), 'ultimo_parche' => $parche && ctype_digit($parche) ? date('Y-m-d H:i:s', (int) $parche) : null,
                  'python' => $n('python'), 'selinux' => $n('selinux'), 'zona_horaria' => $n('zona_horaria'),
                  'fabricante' => $n('fabricante'), 'modelo' => $n('modelo'), 'serie' => $n('serie'),
                  'cluster_info' => ($ci = array_filter($h, fn($v, $k) => preg_match('/^(svc|pcs|ora|vcs|ip_sec)/', $k) && $v !== '', ARRAY_FILTER_USE_BOTH)) ? json_encode($ci) : null];
        $comun = ['vm_id' => $vm['id'] ?? null, 'ip_acceso' => $ip, 'credencial_id' => $cred, 'conexion' => 'ok',
                  'ultimo_error' => $sudoFallo ? self::motivoSudo($d) : null,
                  'ultima_recoleccion' => date('Y-m-d H:i:s'), 'uuid_fuente' => $fuente, 'actualizado_en' => date('Y-m-d H:i:s')];
        $ex = DB::one('SELECT id, manual, entorno, sitio FROM servidores WHERE cuenta_id = ? AND uuid IN (?, ?)', [$cuenta, $uuid, Uuid::invertido($uuid)]);
        if ($ex) {
            $manual = json_decode((string) $ex['manual'], true) ?: [];
            foreach ($manual as $campo) unset($datos[$campo]);
            if ($fuente === 'so') $comun['uuid'] = $uuid;
            if ($comun['vm_id'] === null) unset($comun['vm_id']);
            foreach (['entorno', 'sitio'] as $k) if (empty($ex[$k]) && !empty($eq[$k])) $comun[$k] = $eq[$k];
            DB::update('servidores', (int) $ex['id'], $datos + $comun);
            return (int) $ex['id'];
        }
        if ($comun['vm_id'] === null) unset($comun['vm_id']);   // equipo por IP: Barrido::ligar lo liga si resulta ser VM
        return DB::insert('servidores', $datos + $comun + ['cuenta_id' => $cuenta, 'uuid' => $uuid, 'entorno' => $eq['entorno'] ?? null, 'sitio' => $eq['sitio'] ?? null]);
    }
}
