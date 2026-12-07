<?php
namespace App\Services;

use App\Core\{Auth, Database as DB};

/**
 * Aplicar CIS Nivel 1 / Nivel 2 con OpenSCAP (remediación del scap-security-guide de cada servidor).
 * Perfil = base (l1/l2) menos las reglas excluidas (tailoring). Flujo obligatorio: simular → canario → aplicar en bloques.
 * Las reglas riesgosas (montajes, firewall, sudo, cuentas existentes, auditd, quitar paquetes…) vienen excluidas por omisión.
 */
class CisAplicar
{
    public const BASES = [
        'l1' => ['perfil' => 'xccdf_org.ssgproject.content_profile_cis_server_l1', 'estandar' => 'cis-l1', 'nombre' => 'CIS Nivel 1 (Server)'],
        'l2' => ['perfil' => 'xccdf_org.ssgproject.content_profile_cis', 'estandar' => 'cis-l2', 'nombre' => 'CIS Nivel 2 (Server)'],
    ];
    public const PREFIJO = 'xccdf_org.ssgproject.content_rule_';
    /** Días que vale una simulación para poder aplicar */
    public const VIGENCIA_SIM = 7;

    /**
     * Reglas riesgosas: [patrón del id corto, nivel, motivo]. «alto» = excluida por omisión; «medio» = se aplica pero con aviso.
     * Salen de casos reales: /dev/shm noexec rompe SAP ABAP, firewalld + rp_filter tumban RAC, yum remove borró 87 paquetes,
     * bajar num_logs hace que auditd borre logs, sudo con NOPASSWD lo usan las cuentas de automatización…
     */
    public const RIESGOS = [
        ['/^mount_option_/', 'alto', 'Cambia /etc/fstab y remonta en caliente (noexec/nosuid/nodev). noexec en /dev/shm o /tmp rompe SAP ABAP, Oracle e instaladores.'],
        ['/^(service_firewalld_enabled|firewalld|firewalld_loopback|package_nftables_installed|service_nftables)/', 'alto', 'Prende o cambia el firewall: puede cortar tráfico de aplicaciones, clústeres y RAC (heartbeat de red).'],
        ['/rp_filter$/', 'alto', 'rp_filter estricto tira el tráfico asimétrico: RAC, clústeres y servidores con varias tarjetas de red.'],
        ['/(ip_forward|_forwarding)$/', 'alto', 'Apaga el reenvío de IP: rompe Kubernetes, Docker, VPN y equipos que enrutan.'],
        ['/^kernel_module_(overlayfs|squashfs)_disabled$/', 'alto', 'Bloquea overlayfs/squashfs: los usan contenedores (Docker/Podman/k8s) y snaps.'],
        ['/^kernel_module_(sctp|tipc|rds|dccp|can|atm)_disabled$/', 'medio', 'Bloquea un protocolo de red del kernel: revisa que ninguna aplicación lo use (p. ej. SCTP en telecom, RDS en Oracle RAC).'],
        ['/^sshd_disable_root_login$/', 'alto', 'Prohíbe root por SSH: rompe automatizaciones y equipos (p. ej. Basis) que entran como root.'],
        ['/^sshd_limit_user_access$/', 'alto', 'Agrega AllowUsers/AllowGroups: si la lista no incluye a tus cuentas, nadie entra por SSH.'],
        ['/^sshd_disable_forwarding$/', 'alto', 'Apaga los túneles SSH: rompe bastiones, ProxyJump y túneles de administración.'],
        ['/^(sshd_set_idle_timeout|sshd_set_keepalive|accounts_tmout)$/', 'medio', 'Corta sesiones inactivas (SSH o shell).'],
        ['/^sshd_set_(maxstartups|max_sessions)$/', 'medio', 'Limita sesiones SSH simultáneas: herramientas que abren muchas conexiones pueden fallar.'],
        ['/crypto_policy/', 'alto', 'Cambia la política criptográfica: clientes y aplicaciones viejas dejan de conectar.'],
        ['/^sudo_(remove_nopasswd|remove_no_authenticate|require_reauthentication)$/', 'alto', 'Quita NOPASSWD / exige password en sudo: rompe las cuentas de automatización, monitoreo y CyberArk.'],
        ['/^sudo_(add_use_pty|custom_logfile)$/', 'medio', 'Cambia /etc/sudoers: revisa antes si el servidor tiene CyberArk EPM u otra herramienta que administre sudo.'],
        ['/^(use_pam_wheel_group_for_su|ensure_pam_wheel_group_empty)$/', 'alto', 'Restringe «su» al grupo wheel: rompe las plantillas sudo y los procedimientos que usan «su - usuario».'],
        ['/^(accounts_password_set_(max|min)_life_existing|accounts_password_set_warn_age_existing|accounts_set_post_pw_existing|account_disable_post_pw_expiration)$/', 'alto', 'Cambia la vigencia de las cuentas que YA existen: cuentas de servicio pueden vencer o bloquearse.'],
        ['/faillock/', 'medio', 'Bloqueo por intentos fallidos: una cuenta de servicio o monitoreo con password viejo se puede bloquear.'],
        ['/faillock_even_deny_root/', 'alto', 'También bloquea a root por intentos fallidos.'],
        ['/^(no_shelllogin_for_systemaccounts|no_password_auth_for_systemaccounts|no_invalid_shell_accounts_unlocked)$/', 'alto', 'Cambia shell o password de cuentas de sistema: puede romper cuentas de aplicación con UID bajo.'],
        ['/^accounts_umask_/', 'medio', 'Cambia el umask: aplicaciones que comparten archivos entre usuarios pueden fallar.'],
        ['/^grub2_(uefi_)?password$/', 'alto', 'Contraseña de GRUB: reiniciar desde consola pedirá contraseña.'],
        ['/^(selinux_state|selinux_policytype|grub2_enable_selinux)$/', 'alto', 'SELinux en enforcing: puede bloquear aplicaciones y requiere reinicio (y relabel).'],
        ['/^audit_rules_immutable$/', 'alto', 'Reglas de auditoría inmutables: cambiarlas después exige reiniciar.'],
        ['/^auditd_data_(retention|disk)/', 'alto', 'Cambia la retención y las acciones de auditd: bajar num_logs borra logs; keep_logs llena el disco; halt/single detiene el servidor si se llena.'],
        ['/^aide_(build_database|periodic_cron_checking)$/', 'alto', 'Crea la base de AIDE recorriendo todo el disco: horas de CPU/IO en servidores grandes.'],
        ['/_removed$/', 'alto', 'Desinstala paquetes con yum/dnf remove: puede arrastrar dependencias (en un caso real borró 87 paquetes).'],
        ['/_installed$/', 'medio', 'Instala un paquete: necesita acceso a los repositorios.'],
        ['/^service_(nfs|rpcbind|autofs)_disabled$/', 'alto', 'Apaga NFS/rpcbind/autofs: rompe montajes NFS (p. ej. /sapmnt, /usr/sap/trans).'],
        ['/^service_cockpit_disabled$/', 'medio', 'Apaga Cockpit.'],
        ['/^xwindows_runlevel_target$/', 'medio', 'Cambia el arranque a modo texto (multi-user.target).'],
        ['/^(journald_disable_forward_to_syslog|ensure_journald_and_rsyslog_not_active_together)$/', 'alto', 'Cambia el reenvío journald → rsyslog: puede cortar el envío de logs al SIEM.'],
        ['/^rsyslog_nolisten$/', 'alto', 'Apaga la recepción de logs remotos: rompe servidores que concentran logs.'],
        ['/^(service_systemd-journal-upload_enabled|socket_systemd-journal-remote_disabled)$/', 'medio', 'Cambia el envío remoto de journald.'],
        ['/^file_permissions_unauthorized_world_writable$/', 'alto', 'Quita la escritura de «otros» a TODOS los archivos del sistema: aplicaciones que dependen de eso fallan.'],
        ['/^(dir_perms_world_writable_sticky_bits|file_permissions_ungroupowned)$/', 'medio', 'Recorre todo el disco y cambia permisos.'],
        ['/^(file_permissions_home_directories|file_ownership_home_directories|accounts_user_dot_|file_permission_user_)/', 'medio', 'Cambia permisos o dueños en los homes de los usuarios (incluidas cuentas de aplicación).'],
        ['/^chronyd_specify_remote_server$/', 'medio', 'Puede poner un servidor NTP genérico: revisa que quede el NTP de tu red.'],
        ['/^banner_/', 'medio', 'Reemplaza el banner de login con el texto CIS.'],
        ['/^(has_nonlocal_mta|postfix_network_listening_disabled)$/', 'medio', 'Postfix solo local: rompe servidores que hacen relay de correo.'],
        ['/^(enable_authselect|accounts_password_pam_modules_in_authselect_profile)$/', 'alto', 'Pone PAM bajo authselect: sobrescribe PAM personalizado (LDAP, SSSD, CyberArk, Centrify…).'],
    ];

    private static ?array $cat = null;

    /** Versiones de RHEL con catálogo (datastream SSG en storage/oscap/ds) */
    public static function versiones(): array
    {
        $v = [];
        foreach (glob(BASE_PATH . '/storage/oscap/catalogo_rhel*.json') as $f) if (preg_match('/rhel(\d+)\.json$/', $f, $m)) $v[] = (int) $m[1];
        sort($v);
        return $v;
    }

    /** Lee (o construye desde el datastream) el catálogo de reglas de una versión */
    private static function catalogoVer(int $v): ?array
    {
        $j = BASE_PATH . "/storage/oscap/catalogo_rhel$v.json"; $ds = BASE_PATH . "/storage/oscap/ds/ssg-rhel$v-ds.xml";
        if (is_file($ds) && (!is_file($j) || filemtime($ds) > filemtime($j))) {
            $out = []; exec('python3 -I ' . escapeshellarg(BASE_PATH . '/bin/oscap_catalogo.py') . ' ' . escapeshellarg($ds) . ' 2>/dev/null', $out, $rc);
            if ($rc === 0 && $out) file_put_contents($j, implode("\n", $out));
        }
        return is_file($j) ? json_decode((string) file_get_contents($j), true) : null;
    }

    /** Catálogo unido de todas las versiones: [id corto => {titulo, cis, sev, fix, reinicio, desc, bash, vers, l1, l2, riesgo}] */
    public static function catalogo(): array
    {
        if (self::$cat !== null) return self::$cat;
        $r = [];
        foreach (self::versiones() as $v) {
            $c = self::catalogoVer($v); if (!$c) continue;
            $en = []; foreach (self::BASES as $b => $x) $en[$b] = array_flip($c['perfiles'][$x['perfil']]['reglas'] ?? []);
            foreach ($c['reglas'] as $id => $x) {
                $k = str_replace(self::PREFIJO, '', $id);
                $r[$k] ??= ['id' => $k, 'titulo' => $x['titulo'], 'cis' => [], 'sev' => $x['sev'], 'fix' => false, 'reinicio' => false, 'desc' => $x['desc'], 'bash' => $x['bash'], 'vers' => [], 'l1' => [], 'l2' => [], 'riesgo' => self::riesgo($k)];
                $r[$k]['vers'][] = $v; $r[$k]['cis'][$v] = $x['cis']; $r[$k]['fix'] = $r[$k]['fix'] || $x['fix']; $r[$k]['reinicio'] = $r[$k]['reinicio'] || $x['reinicio'];
                foreach ($en as $b => $set) if (isset($set[$id])) $r[$k][$b][] = $v;
            }
        }
        // Orden por número CIS (el de la versión más nueva)
        $num = fn($x) => array_map('intval', explode('.', (string) (end($x['cis'])[0] ?? '99')));
        uasort($r, fn($a, $b) => [$num($a), $a['id']] <=> [$num($b), $b['id']]);
        return self::$cat = $r;
    }

    /** null o [nivel, motivo] */
    public static function riesgo(string $id): ?array
    {
        $hit = null;
        foreach (self::RIESGOS as [$p, $n, $m]) if (preg_match($p, $id)) { if (!$hit || ($n === 'alto' && $hit[0] !== 'alto')) $hit = [$n, $m]; }
        return $hit;
    }

    /** Reglas que la base excluye por omisión (las de riesgo alto) */
    public static function porDefecto(string $base): array
    {
        return array_values(array_keys(array_filter(self::catalogo(), fn($r) => $r[$base] && ($r['riesgo'][0] ?? '') === 'alto')));
    }

    /** Perfiles para escoger: los dos de base (sin las riesgosas) y los personalizados de la cuenta */
    public static function perfiles(int $cuenta): array
    {
        $l = [];
        foreach (self::BASES as $b => $x) $l[] = self::perfil($cuenta, $b);
        foreach (DB::all('SELECT id FROM cis_perfiles WHERE cuenta_id = ? ORDER BY nombre', [$cuenta]) as $p) $l[] = self::perfil($cuenta, 'p' . $p['id']);
        return array_values(array_filter($l));
    }

    public static function perfil(int $cuenta, string $clave): ?array
    {
        if (isset(self::BASES[$clave])) {
            $p = ['clave' => $clave, 'id' => null, 'nombre' => self::BASES[$clave]['nombre'] . ' · sin las riesgosas', 'base' => $clave, 'excluidas' => self::porDefecto($clave), 'notas' => 'Perfil base: excluye las reglas de riesgo alto.'];
        } elseif (preg_match('/^p(\d+)$/', $clave, $m) && ($r = DB::one('SELECT * FROM cis_perfiles WHERE id = ? AND cuenta_id = ?', [(int) $m[1], $cuenta]))) {
            $p = ['clave' => $clave, 'id' => (int) $r['id'], 'nombre' => $r['nombre'], 'base' => $r['base'], 'excluidas' => json_decode($r['excluidas'], true) ?: [], 'notas' => $r['notas'],
                  'actualizado_en' => $r['actualizado_en'] ?? $r['creado_en']];
        } else return null;
        sort($p['excluidas']);
        $p['firma'] = substr(hash('sha256', $p['base'] . '|' . implode(',', $p['excluidas'])), 0, 16);
        $cat = self::catalogo(); $ex = array_flip($p['excluidas']);
        $p['total'] = count(array_filter($cat, fn($r) => $r[$p['base']]));
        $p['aplica'] = count(array_filter($cat, fn($r) => $r[$p['base']] && !isset($ex[$r['id']])));
        return $p;
    }

    /** Tailoring XCCDF 1.2: el perfil base con las reglas excluidas en selected="false" (solo las que existen en esa versión) */
    public static function tailoring(array $p, int $ver): string
    {
        $cat = self::catalogo(); $x = fn($t) => htmlspecialchars($t, ENT_XML1 | ENT_QUOTES);
        $sel = '';
        foreach ($p['excluidas'] as $id) if (in_array($ver, $cat[$id]['vers'] ?? [], true)) $sel .= '    <xccdf:select idref="' . $x(self::PREFIJO . $id) . '" selected="false"/>' . "\n";
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<xccdf:Tailoring xmlns:xccdf="http://checklists.nist.gov/xccdf/1.2" id="xccdf_local.shikata_tailoring_aplicar">' . "\n"
            . '  <xccdf:benchmark href="/usr/share/xml/scap/ssg/content/ssg-rhel' . $ver . '-ds.xml"/>' . "\n"
            . '  <xccdf:version time="' . date('Y-m-d\TH:i:s') . '">1</xccdf:version>' . "\n"
            . '  <xccdf:Profile id="xccdf_local.shikata_profile_aplicar" extends="' . self::BASES[$p['base']]['perfil'] . '">' . "\n"
            . '    <xccdf:title>Shikata: ' . $x($p['nombre']) . '</xccdf:title>' . "\n" . $sel
            . "  </xccdf:Profile>\n</xccdf:Tailoring>\n";
    }

    /**
     * Candados para aplicar: cada servidor necesita una simulación OK con la misma firma en los últimos 7 días, y si son varios,
     * el perfil ya debe haberse aplicado bien en al menos un servidor (canario). @return string[] motivos por los que NO se puede
     */
    public static function candados(int $cuenta, array $ids, array $p): array
    {
        $no = [];
        foreach ($ids as $id) {
            $ok = DB::val("SELECT id FROM cis_aplicaciones WHERE cuenta_id = ? AND servidor_id = ? AND firma = ? AND modo = 'simular' AND estado = 'ok' AND fecha >= datetime('now','localtime', ?)",
                [$cuenta, $id, $p['firma'], '-' . self::VIGENCIA_SIM . ' days']);
            if (!$ok) $no[] = (DB::val('SELECT hostname FROM servidores WHERE id = ?', [$id]) ?: "#$id") . ': no tiene una simulación de este perfil (tal como está ahora) en los últimos ' . self::VIGENCIA_SIM . ' días';
        }
        if (count($ids) > 1 && !DB::val("SELECT id FROM cis_aplicaciones WHERE cuenta_id = ? AND firma = ? AND modo = 'aplicar' AND estado = 'ok'", [$cuenta, $p['firma']]))
            $no[] = 'Este perfil todavía no se aplica en ningún servidor: primero aplícalo en UNO (canario), revisa que todo funcione y luego en bloques.';
        return $no;
    }

    /** Última simulación/aplicación por servidor */
    public static function ultimas(int $cuenta): array
    {
        $r = [];
        foreach (DB::all("SELECT a.* FROM cis_aplicaciones a JOIN (SELECT servidor_id, modo, MAX(id) id FROM cis_aplicaciones WHERE cuenta_id = ? GROUP BY servidor_id, modo) u ON u.id = a.id", [$cuenta]) as $a)
            $r[$a['servidor_id']][$a['modo']] = $a;
        return $r;
    }

    /** Corrida «cis»: simula o aplica el perfil en los servidores */
    public static function ejecutar(int $corrida, int $cuenta, array $par, callable $log): string
    {
        $p = self::perfil($cuenta, (string) ($par['perfil'] ?? ''));
        if (!$p) throw new \RuntimeException('El perfil ya no existe.');
        $aplicar = ($par['modo'] ?? '') === 'aplicar';
        $est = Csd::usar(DB::one('SELECT * FROM estandares WHERE clave = ?', [self::BASES[$p['base']]['estandar']]));
        $cred = !empty($par['credencial_id']) ? (int) $par['credencial_id'] : null;
        [$sel, $saltados] = Csd::seleccionar($cuenta, $par['servidores'] ?? [], !empty($par['prod']), $cred);
        $vers = self::versiones();
        foreach ($sel as $id => $s) if (!in_array((int) $s['ver'], $vers, true)) { $saltados[] = "{$s['hostname']}: Shikata no tiene el catálogo SSG de RHEL {$s['ver']}"; unset($sel[$id]); }
        if ($aplicar && ($no = self::candados($cuenta, array_keys($sel), $p))) throw new \RuntimeException('No se aplica: ' . implode(' · ', $no));
        foreach ($saltados as $x) $log("  · se salta $x");
        if (!$sel) return 'CIS: ningún servidor' . ($saltados ? ' (' . count($saltados) . ' saltados)' : '');

        $log(($aplicar ? 'APLICAR' : 'Simular') . " «{$p['nombre']}» ({$p['aplica']} de {$p['total']} reglas; " . count($p['excluidas']) . ' excluidas) en ' . count($sel) . ' servidor(es)'
            . ($aplicar ? ', en bloques de ' . (int) ($par['bloque'] ?? 5) . (!empty($par['crq']) ? " · CRQ {$par['crq']}" : '') : ' (solo lectura: no cambia nada)'));
        $dir = BASE_PATH . "/storage/corridas/{$corrida}_cis"; @mkdir("$dir/rep", 0700, true);
        $resp = BASE_PATH . "/storage/cis/respaldos/$corrida"; if ($aplicar) @mkdir($resp, 0700, true);
        $tailor = []; foreach ($vers as $v) $tailor[(string) $v] = self::tailoring($p, $v);
        $vh = []; foreach ($sel as $id => $s) $vh["s$id"] = (int) $s['ver'];
        $extra = json_encode(['modo' => $aplicar ? 'aplicar' : 'simular', 'perfil' => self::BASES[$p['base']]['perfil'], 'tailoring' => $tailor, 'vers' => $vh,
            'report_dir' => "$dir/rep", 'respaldo_dir' => $resp, 'bloque' => max(1, min(20, (int) ($par['bloque'] ?? 5)))]) . "\n";
        $tareas = $aplicar ? 14 : 8;
        $hostsProg = []; foreach ($sel as $id => $s) $hostsProg["s$id"] = ['id' => $id, 'nombre' => $s['hostname'], 'ip' => $s['g_id'] ? "IAP {$s['g_nombre']}" : $s['ip_acceso']];
        $escribir = function (string $fase) use ($corrida, $hostsProg, $tareas, $dir) {
            Progreso::escribir($corrida, ['tipo' => 'cis', 'fase' => $fase, 'tareas' => $tareas, 'hosts' => $hostsProg, 'archivo' => "$dir/prog.tsv", 'total' => count($hostsProg)]);
        };
        $escribir('Conectando…');
        $cat = self::catalogo(); $ok = 0;
        try {
            $fallos = Csd::ejecutarAnsible($sel, $cuenta, $cred, BASE_PATH . '/ansible/oscap/aplicar.yml', BASE_PATH . '/ansible/oscap', $dir, $extra, $log, $escribir);
            $escribir('Guardando resultados…');
            foreach ($sel as $id => $s) {
                if (is_file("$resp/s{$id}_etc.tgz")) @chmod("$resp/s{$id}_etc.tgz", 0600);   // trae /etc/shadow: solo el dueño de Shikata
                $reg = is_file($f = "$dir/rep/s{$id}_res.xml.gz") ? Oscap::reglas($f) : [];
                $a = ['corrida_id' => $corrida, 'cuenta_id' => $cuenta, 'servidor_id' => $id, 'host' => $s['hostname'], 'ver' => $s['ver'], 'perfil' => $p['clave'], 'perfil_nombre' => $p['nombre'],
                      'base' => $p['base'], 'firma' => $p['firma'], 'modo' => $aplicar ? 'aplicar' : 'simular', 'crq' => $par['crq'] ?? null];
                if (!$reg) {
                    $msg = $fallos[$id] ?? 'OpenSCAP no generó resultados (revisa el log de Ansible)';
                    DB::insert('cis_aplicaciones', $a + ['estado' => 'error', 'error' => mb_substr($msg, 0, 1000),
                        'respaldo' => is_file("$resp/s{$id}_etc.tgz") ? "$resp/s{$id}_etc.tgz" : null]);
                    $log("  ✖ {$s['hostname']}: " . mb_substr($msg, 0, 300));
                    continue;
                }
                $cnt = array_count_values($reg);
                $sinFix = array_values(array_filter(array_keys($reg, 'fail', true), fn($r) => !($cat[$r]['fix'] ?? false)));
                if (!$aplicar) {
                    $por = array_values(array_filter(array_keys($reg, 'fail', true), fn($r) => $cat[$r]['fix'] ?? false));
                    $base = ($cnt['pass'] ?? 0) + ($cnt['fail'] ?? 0);
                    DB::insert('cis_aplicaciones', $a + ['estado' => 'ok', 'por_corregir' => json_encode($por), 'fallidas' => json_encode($sinFix),
                        'pct_antes' => $base ? round(($cnt['pass'] ?? 0) * 100 / $base, 1) : null,
                        'avisos' => json_encode(array_filter([$sinFix ? count($sinFix) . ' regla(s) que fallan no tienen remediación automática (se corrigen a mano)' : null,
                            ($cnt['error'] ?? 0) ? "{$cnt['error']} regla(s) con error de OpenSCAP" : null]), JSON_UNESCAPED_UNICODE)]);
                    $ok++; $log("  ✔ {$s['hostname']}: se corregirían " . count($por) . ' regla(s); ' . ($cnt['pass'] ?? 0) . ' ya cumplen' . ($sinFix ? '; ' . count($sinFix) . ' sin remediación automática' : ''));
                    continue;
                }
                $val = trim((string) @file_get_contents("$dir/rep/s{$id}_val.txt"));
                $restaurado = trim(preg_replace('/^restaurado:/', '', $val));
                $mid = Oscap::guardar($est, $cuenta, $corrida, $s, is_file($f = "$dir/rep/s{$id}_des.xml.gz") ? $f : null, is_file($f = "$dir/rep/s{$id}_des.html.gz") ? $f : null, 'No se pudo medir después de aplicar');
                $pct = DB::val("SELECT pct FROM csd_mediciones WHERE id = ? AND estado = 'ok'", [$mid]);
                $fallidas = array_values(array_merge(array_keys($reg, 'error', true), array_keys($reg, 'fail', true)));
                DB::insert('cis_aplicaciones', $a + ['estado' => $restaurado ? 'restaurado' : 'ok', 'corregidas' => json_encode(array_keys($reg, 'fixed', true)), 'fallidas' => json_encode($fallidas),
                    'pct_despues' => $pct, 'medicion_id' => $mid, 'respaldo' => is_file("$resp/s{$id}_etc.tgz") ? "$resp/s{$id}_etc.tgz" : null,
                    'avisos' => json_encode(array_values(array_filter([$restaurado ? "La remediación dejó mal: $restaurado. Se regresaron esos archivos desde la copia previa." : null,
                        'No se reinició nada: algunos cambios (sshd, montajes, módulos, GRUB, SELinux) toman efecto al reiniciar el servicio o el servidor.'])), JSON_UNESCAPED_UNICODE)]);
                $ok++;
                $log(($restaurado ? '  ⚠ ' : '  ✔ ') . "{$s['hostname']}: " . ($cnt['fixed'] ?? 0) . ' regla(s) corregidas, ' . count($fallidas) . ' sin corregir' . ($pct !== null ? " · ahora $pct %" : '') . ($restaurado ? " · RESTAURADO: $restaurado" : ''));
            }
        } finally {
            @rename("$dir/ansible.out", BASE_PATH . "/storage/corridas/{$corrida}_ansible.log");
            Csd::borrarDir($dir);
        }
        if ($aplicar) Auth::evento('cis_aplicado', "«{$p['nombre']}» en $ok servidor(es), corrida #$corrida" . (!empty($par['crq']) ? " CRQ {$par['crq']}" : ''));
        return 'CIS ' . ($aplicar ? 'aplicado' : 'simulado') . ": $ok de " . count($sel) . ' servidor(es)' . (count($sel) - $ok ? ', ' . (count($sel) - $ok) . ' con error' : '') . ($saltados ? ', ' . count($saltados) . ' saltados' : '');
    }
}
