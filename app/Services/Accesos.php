<?php
namespace App\Services;

use App\Core\{Auth, Database as DB};

/**
 * Accesos: cuentas privilegiadas (quién llega a root o puede escalar), vigencias (contraseñas/cuentas por vencer) y
 * lineamientos de sudo según SFIT. Todo de SOLO LECTURA (ansible/accesos/site.yml).
 * La clasificación es la del procesar_auditoria.py de la auditoría de root (oct-2026), con los roles esperados por cuenta.
 */
class Accesos
{
    /** nivel real de escalamiento: [etiqueta, color, orden de gravedad] */
    public const NIVELES = [
        'UID0' => ['UID 0 (es root)', 'danger', 9], 'TOTAL' => ['Llega a root', 'danger', 8], 'PARCIAL_REVISAR' => ['Puede escalar a root', 'warning', 7],
        'PARCIAL' => ['Comandos acotados como root', 'info', 6], 'OTRO_USUARIO' => ['Sudo a otros usuarios', 'secondary', 5], 'ERROR_SUDO' => ['Sin evaluar (sudo -l falló)', 'secondary', 4],
        'SIN_SUDO_INSTALADO' => ['Sudo no instalado', 'light', 2], 'NINGUNO' => ['Sin sudo', 'light', 1],
    ];
    public const SEVERIDADES = [
        'CRITICO' => ['Crítico', 'danger', 0], 'ALTO' => ['Alto', 'warning', 1], 'MEDIO' => ['Medio', 'info', 2], 'REVISAR' => ['Revisar', 'primary', 3],
        'FALTA_ACCESO' => ['Le falta acceso', 'secondary', 4], 'BAJO' => ['Bajo', 'light', 5], 'OK' => ['OK', 'success', 6],
    ];
    public const NIVELES_ESPERADOS = ['TOTAL' => 'Llega a root', 'PARCIAL' => 'Solo comandos acotados', 'NINGUNO' => 'Sin sudo a root', 'REVISAR' => 'Por definir'];
    public const SFIT = [
        'cumple' => ['Cumple', 'success', 'check-circle-fill'], 'warnings' => ['Cumple con avisos', 'warning', 'exclamation-circle-fill'],
        'no_cumple' => ['No cumple', 'danger', 'x-circle-fill'], 'error' => ['No se pudo correr', 'secondary', 'question-circle-fill'], 'no_corrido' => ['Sin SFIT', 'light', 'dash-circle'],
    ];
    /** Estados de sudo-auditor (mismas llaves que SFIT para reusar colores y gráficas) */
    public const AUDITOR = [
        'cumple' => ['Cumple', 'success', 'check-circle-fill'], 'warnings' => ['Cumple con avisos', 'warning', 'exclamation-circle-fill'],
        'no_cumple' => ['No cumple', 'danger', 'x-circle-fill'], 'error' => ['No se pudo correr', 'secondary', 'question-circle-fill'], 'no_corrido' => ['Sin revisar', 'light', 'dash-circle'],
    ];
    public const SA_SCRIPT = '/herramientas/sudo-auditor/sudo_shikata_auditor.py';
    public const SA_POLITICA = '/storage/accesos/sudo_auditor_politica.json';

    /** Días hacia adelante para «por vencer» (se puede cambiar en la pantalla y en el reporte) */
    public const DIAS_AVISO = 30;

    // Comandos que, permitidos como root, sirven para abrir una shell o escribir cualquier archivo (heurística, no exhaustiva)
    private const CMD_REVISAR = ['vi', 'vim', 'view', 'vimdiff', 'rvim', 'nano', 'emacs', 'ed', 'ex', 'less', 'more', 'pg', 'man', 'find', 'awk', 'gawk', 'nawk', 'mawk',
        'perl', 'python', 'python2', 'python3', 'ruby', 'lua', 'php', 'tclsh', 'expect', 'node', 'tar', 'zip', 'unzip', 'rsync', 'cp', 'mv', 'tee', 'dd', 'chmod', 'chown',
        'chattr', 'install', 'ln', 'rpm', 'yum', 'dnf', 'pip', 'pip3', 'env', 'nice', 'nohup', 'timeout', 'stdbuf', 'script', 'strace', 'gdb', 'git', 'ssh', 'scp', 'sftp',
        'crontab', 'at', 'mount', 'umount', 'docker', 'podman', 'kubectl', 'ansible', 'ansible-playbook', 'nmap', 'sed', 'journalctl', 'systemctl', 'visudo', 'passwd',
        'useradd', 'usermod', 'userdel', 'groupadd', 'groupmod', 'gpasswd', 'chpasswd', 'openssl', 'wget', 'curl', 'socat', 'nc', 'ncat', 'busybox', 'xargs', 'taskset',
        'ionice', 'setarch', 'flock', 'watch', 'make', 'gcc', 'runuser', 'chroot', 'unshare', 'nsenter', 'setfacl', 'tcpdump'];
    private const SHELLS = ['sh', 'bash', 'ksh', 'zsh', 'csh', 'tcsh', 'dash', 'ash', 'fish', 'sudo'];
    private const TAGS = '/^(NOPASSWD|PASSWD|NOEXEC|EXEC|SETENV|NOSETENV|LOG_INPUT|NOLOG_INPUT|LOG_OUTPUT|NOLOG_OUTPUT|MAIL|NOMAIL|FOLLOW|NOFOLLOW|INTERCEPT|NOINTERCEPT):\s*/';
    private const OPCIONES = '/^(ROLE|TYPE|PRIVS|LIMITPRIVS|TIMEOUT|CWD|CHROOT|NOTBEFORE|NOTAFTER)=\S+\s+/';

    // ------------------------------------------------------------------ roles esperados

    /** ['cuentas' => [usuario => fila], 'patrones' => [fila…], 'uid_sistema_max' => int] */
    public static function roles(int $cuenta): array
    {
        $r = ['cuentas' => [], 'patrones' => [], 'uid_sistema_max' => 999];
        foreach (DB::all('SELECT * FROM acc_roles WHERE cuenta_id = ? ORDER BY orden, clave', [$cuenta]) as $x) {
            if ($x['tipo'] === 'cuenta') $r['cuentas'][$x['clave']] = $x;
            elseif ($x['tipo'] === 'patron') $r['patrones'][] = $x;
            elseif ($x['tipo'] === 'ajuste' && $x['clave'] === 'uid_sistema_max') $r['uid_sistema_max'] = (int) $x['rol'];
        }
        if (!isset($r['cuentas']['root'])) $r['cuentas']['root'] = ['rol' => 'Root del sistema', 'nivel' => 'TOTAL', 'plantilla' => '-'];
        return $r;
    }

    private static function esperado(string $usuario, string $uid, string $shellValida, array $roles): array
    {
        if ($c = $roles['cuentas'][$usuario] ?? null) return [$c['rol'], $c['nivel'], $c['plantilla']];
        foreach ($roles['patrones'] as $p) if (@preg_match('~' . str_replace('~', '\~', $p['clave']) . '~', $usuario)) return [$p['rol'], $p['nivel'], $p['plantilla']];
        if (is_numeric($uid) && (int) $uid <= $roles['uid_sistema_max'] && $shellValida !== 'si') return ['Cuenta de sistema', 'NINGUNO', '-'];
        return ['Sin definir', 'SIN_DEFINIR', ''];
    }

    // ------------------------------------------------------------------ clasificación

    private static function comandoTotal(string $cmd): bool
    {
        if ($cmd === 'ALL') return true;
        $p = preg_split('/\s+/', trim($cmd));
        $base = basename($p[0]);
        if (in_array($base, self::SHELLS, true)) return true;
        if ($base === 'su') {
            $args = array_values(array_filter(array_slice($p, 1), fn($a) => !in_array($a, ['-', '-l', '--login'], true)));
            return !$args || in_array($args[0], ['root', '*'], true);
        }
        return false;
    }

    private static function quitarEtiquetas(string $s, bool &$nopasswd): string
    {
        while (preg_match(self::TAGS, $s, $m) || preg_match(self::OPCIONES, $s, $m)) {
            if (str_starts_with($m[0], 'NOPASSWD')) $nopasswd = true;
            $s = substr($s, strlen($m[0]));
        }
        return $s;
    }

    private static function aRoot(string $runas): bool
    {
        $u = trim(explode(':', $runas)[0]);
        $l = array_filter(array_map('trim', explode(',', $u)), 'strlen') ?: ['root'];
        return (bool) array_intersect($l, ['ALL', 'root']);
    }

    /** reglas («(runas) TAGS: cmd, cmd») → [nivel, nopasswd, comandos a revisar, sudo a otros usuarios] */
    public static function clasificarReglas(array $reglas): array
    {
        if (!$reglas || $reglas === ['__NO__']) return ['NINGUNO', false, [], []];
        foreach ($reglas as $r) if (str_starts_with($r, '__ERROR__')) return ['ERROR_SUDO', false, [], []];
        $total = false; $parcial = []; $revisar = []; $otros = []; $nopw = false;
        foreach ($reglas as $r) {
            if (!preg_match('/^\(([^)]*)\)\s*(.*)$/s', $r, $m)) continue;
            $runas = $m[1]; $aRoot = self::aRoot($runas);
            $resto = self::quitarEtiquetas($m[2], $nopw);
            foreach (preg_split('/(?<!\\\\),\s*/', $resto) as $cmd) {
                $cmd = trim($cmd);
                // sudo 1.8 repite «(runas) TAG:» dentro de la lista: «ALL, (root) !X, (root) /bin/su -»
                if (preg_match('/^\(([^)]*)\)\s*/', $cmd, $m2)) { $runas = $m2[1]; $aRoot = self::aRoot($runas); $cmd = substr($cmd, strlen($m2[0])); }
                $cmd = trim(self::quitarEtiquetas($cmd, $nopw));
                if ($cmd === '' || $cmd[0] === '!') continue;
                if (!$aRoot) $otros[] = trim(explode(':', $runas)[0]) . ": $cmd";
                elseif (self::comandoTotal($cmd)) $total = true;
                else { $parcial[] = $cmd; if (in_array(basename(preg_split('/\s+/', $cmd)[0]), self::CMD_REVISAR, true)) $revisar[] = $cmd; }
            }
        }
        $nivel = $total ? 'TOTAL' : ($revisar ? 'PARCIAL_REVISAR' : ($parcial ? 'PARCIAL' : ($otros ? 'OTRO_USUARIO' : 'NINGUNO')));
        return [$nivel, $nopw, array_values(array_unique($revisar)), array_values(array_unique($otros))];
    }

    private static function severidad(array $u): array
    {
        [$real, $esp] = [$u['nivel'], $u['nivel_esperado']];
        if ($u['uid'] === '0' && $u['usuario'] !== 'root') return ['CRITICO', 'UID 0 en una cuenta distinta de root'];
        if ($u['contrasena'] === 'VACIA' && $u['shell_valida'] === 'si') return ['CRITICO', 'Cuenta con shell válida y SIN contraseña'];
        if ($u['origen'] === 'NO_EXISTE') return ['BAJO', 'Nombrada en sudoers pero la cuenta no existe (regla huérfana)'];
        if ($real === 'ERROR_SUDO') return ['REVISAR', 'sudo -l falló y no se pudo evaluar desde los sudoers'];
        if ($esp === 'NINGUNO') {
            if ($real === 'TOTAL') return ['CRITICO', 'Escala a root y no debería'];
            if ($real === 'PARCIAL_REVISAR') return ['ALTO', 'Comandos como root con escape conocido y no debería tener sudo'];
            if ($real === 'PARCIAL') return ['MEDIO', 'Tiene comandos como root y no debería tener sudo'];
        }
        if ($esp === 'PARCIAL' && $real === 'TOTAL') return ['ALTO', 'Escala a root completo; solo debería tener comandos acotados'];
        if (in_array($esp, ['SIN_DEFINIR', 'REVISAR'], true) && in_array($real, ['TOTAL', 'PARCIAL', 'PARCIAL_REVISAR'], true)) return ['REVISAR', 'Tiene sudo hacia root y su rol no está definido'];
        if ($esp === 'TOTAL' && $real !== 'TOTAL') return ['FALTA_ACCESO', 'Debería escalar a root (' . ($u['plantilla'] ?: '-') . ') y hoy no puede'];
        if ($esp === 'PARCIAL' && $real === 'NINGUNO') return ['FALTA_ACCESO', 'Debería tener su plantilla (' . ($u['plantilla'] ?: '-') . ')'];
        if ($real === 'PARCIAL_REVISAR' && $esp === 'PARCIAL') return ['MEDIO', 'Revisar comandos con escape'];
        return ['OK', ''];
    }

    // ------------------------------------------------------------------ sudoers crudos (cuando sudo -l falla)

    /**
     * Reglas que aplican a un usuario leyendo los sudoers activos (líneas R). Expande User_Alias y Cmnd_Alias; los hosts se toman
     * como «todos» (lo conservador). Devuelve cadenas «(runas) TAGS: cmds» como las de sudo -l.
     */
    public static function reglasDesdeSudoers(array $lineas, string $usuario, array $grupos): array
    {
        $alias = ['User_Alias' => [], 'Cmnd_Alias' => [], 'Runas_Alias' => []]; $reglas = [];
        foreach ($lineas as $l) {
            $l = trim(preg_replace('/(?<!\\\\)#.*$/', '', $l));
            if ($l === '' || preg_match('/^(Defaults|Host_Alias|[#@]include)/', $l)) continue;
            if (preg_match('/^(User_Alias|Cmnd_Alias|Cmd_Alias|Runas_Alias)\s+(.*)$/', $l, $m)) {
                $t = $m[1] === 'Cmd_Alias' ? 'Cmnd_Alias' : $m[1];
                foreach (preg_split('/\s*:\s*(?=[A-Z][A-Z0-9_]*\s*=)/', $m[2]) as $def)
                    if (preg_match('/^([A-Z][A-Z0-9_]*)\s*=\s*(.*)$/s', trim($def), $d)) $alias[$t][$d[1]] = array_map('trim', preg_split('/(?<!\\\\),/', $d[2]));
                continue;
            }
            if (($p = strpos($l, '=')) === false) continue;
            $izq = rtrim(substr($l, 0, $p)); $der = trim(substr($l, $p + 1));
            $usr = trim(preg_replace('/[^\s,]+$/', '', $izq));   // quita el host
            if (!self::coincideUsuario(array_map('trim', explode(',', $usr)), $usuario, $grupos, $alias['User_Alias'])) continue;
            // runas al inicio; si no trae, es root
            $runas = preg_match('/^\(([^)]*)\)\s*/', $der, $m) ? $m[1] : 'root';
            if (isset($m[0])) $der = substr($der, strlen($m[0]));
            $runas = implode(',', array_map(fn($x) => implode(',', $alias['Runas_Alias'][trim($x)] ?? [trim($x)]), explode(',', explode(':', $runas)[0])));
            $cmds = array_map(fn($c) => self::expandirCmd(trim($c), $alias['Cmnd_Alias']), preg_split('/(?<!\\\\),/', $der));
            $reglas[] = "($runas) " . implode(', ', $cmds);
            unset($m);
        }
        return $reglas ?: ['__NO__'];
    }

    private static function coincideUsuario(array $lista, string $u, array $grupos, array $ua, int $prof = 0): bool
    {
        $si = false;
        foreach ($lista as $t) {
            if ($t === '') continue;
            $neg = $t[0] === '!'; $t = ltrim($t, '!');
            $ok = $t === 'ALL' || $t === $u || (preg_match('/^%:?(.+)$/', $t, $m) && in_array($m[1], $grupos, true))
                || ($prof < 5 && isset($ua[$t]) && self::coincideUsuario($ua[$t], $u, $grupos, $ua, $prof + 1));
            if ($ok) { if ($neg) return false; $si = true; }
        }
        return $si;
    }

    private static function expandirCmd(string $c, array $ca, int $prof = 0): string
    {
        $neg = str_starts_with($c, '!'); $tags = '';
        $base = ltrim($c, '!');
        if (preg_match('/^((?:[A-Z_]+:\s*)+)(.*)$/', $base, $m) && preg_match(self::TAGS, $m[1])) { $tags = $m[1]; $base = $m[2]; }
        if ($prof < 5 && isset($ca[$base])) return $tags . implode(', ', array_map(fn($x) => ($neg ? '!' : '') . self::expandirCmd($x, $ca, $prof + 1), $ca[$base]));
        return $c;
    }

    // ------------------------------------------------------------------ lectura

    public static function parsear(string $t): array
    {
        $r = ['info' => [], 'archivos' => [], 'grupos' => [], 'usuarios' => [], 'reglas' => [], 'crudas' => [], 'versiones' => []];
        $en = false;
        foreach (preg_split('/\r?\n/', $t) as $l) {
            if ($l === '##INICIO##') { $en = true; continue; }
            if ($l === '##FIN##') break;
            if (!$en || $l === '') continue;
            $c = explode("\t", $l);
            switch ($c[0]) {
                case 'H': $r['info'][$c[1] ?? ''] = $c[2] ?? ''; break;
                case 'F': $r['archivos'][] = ['archivo' => $c[1] ?? '', 'permisos' => $c[2] ?? '', 'dueno' => $c[3] ?? '', 'activo' => $c[4] ?? '', 'md5' => $c[5] ?? '']; break;
                case 'G': $r['grupos'][$c[1] ?? ''] = ['gid' => $c[2] ?? '', 'miembros' => $c[3] ?? '']; break;
                case 'S': $r['reglas'][$c[1] ?? ''][] = $c[2] ?? ''; break;
                case 'R': $r['crudas'][] = [$c[1] ?? '', $c[2] ?? '']; break;
                case 'V': $r['versiones'][$c[1] ?? ''] = $c[2] ?? ''; break;
                case 'U':
                    $c = array_pad($c, 19, '');
                    $r['usuarios'][$c[1]] = ['usuario' => $c[1], 'uid' => $c[2], 'gid' => $c[3], 'shell' => $c[4], 'shell_valida' => $c[5], 'origen' => $c[6], 'contrasena' => $c[7],
                        'ult_cambio' => $c[8], 'max_dias' => $c[9], 'expira' => $c[10], 'grupos' => $c[11], 'llaves' => $c[12], 'ultimo_login' => $c[13], 'via' => $c[14],
                        'gecos' => $c[15], 'inactivo' => $c[16], 'aviso_dias' => $c[17], 'min_dias' => $c[18]];
                    if ($c[6] === 'NO_EXISTE') $r['usuarios'][$c[1]] = ['usuario' => $c[1], 'origen' => 'NO_EXISTE', 'via' => $c[14]] + array_fill_keys(['uid', 'gid', 'shell', 'shell_valida', 'contrasena', 'ult_cambio', 'max_dias', 'expira', 'grupos', 'llaves', 'ultimo_login', 'gecos', 'inactivo', 'aviso_dias', 'min_dias'], '');
                    break;
            }
        }
        return $r;
    }

    /** Vigencia de una cuenta: fechas de vencimiento de la contraseña y de la cuenta (días desde 1970 → Y-m-d) */
    public static function vigencia(array $u): array
    {
        $num = fn($v) => is_numeric($v) ? (int) $v : null;
        $lc = $num($u['ult_cambio']); $mx = $num($u['max_dias']); $ex = $num($u['expira']);
        $pass = null; $debe = false;
        if ($u['contrasena'] === 'ACTIVA') {
            if ($lc === 0) $debe = true;   // «debe cambiarla en el siguiente login»
            elseif ($lc !== null && $mx !== null && $mx < 99999 && $mx >= 0) $pass = gmdate('Y-m-d', ($lc + $mx) * 86400);
        }
        return ['pass_vence' => $pass, 'cuenta_vence' => $ex !== null && $ex > 0 ? gmdate('Y-m-d', $ex * 86400) : null, 'debe_cambiar' => $debe];
    }

    /** Estado de vigencia respecto a hoy */
    public static function estadoVigencia(?string $pass, ?string $cuenta, bool $debe, int $dias = self::DIAS_AVISO): array
    {
        $hoy = strtotime(date('Y-m-d'));
        $dp = $pass ? (int) round((strtotime($pass) - $hoy) / 86400) : null;
        $dc = $cuenta ? (int) round((strtotime($cuenta) - $hoy) / 86400) : null;
        $min = min(array_filter([$dp, $dc], fn($x) => $x !== null) ?: [PHP_INT_MAX]);
        $estado = match (true) {
            $dc !== null && $dc < 0 => 'cuenta_vencida',
            $dp !== null && $dp < 0 => 'pass_vencida',
            $debe => 'debe_cambiar',
            $min <= $dias => 'por_vencer',
            $dp === null && $dc === null => 'sin_vencimiento',
            default => 'ok',
        };
        return [$estado, $dp, $dc];
    }
    public const VIGENCIAS = [
        'cuenta_vencida' => ['Cuenta vencida', 'danger'], 'pass_vencida' => ['Contraseña vencida', 'danger'], 'debe_cambiar' => ['Debe cambiar la contraseña', 'warning'],
        'por_vencer' => ['Por vencer', 'warning'], 'ok' => ['Vigente', 'success'], 'sin_vencimiento' => ['Sin vencimiento', 'secondary'],
    ];

    /**
     * CSV de SFIT (HOST,RUNDATE,SEVERIDAD,ENTRY,LINE,VALUE,DESCRIPTION,FILE TYPE,FILE,SOURCE + bloque METADATA).
     * El veredicto sale del SUMMARY de SFIT: «Remaining Number of Errors/Warnings» (lo que queda tras el filtro GLB).
     * CUST = entradas del cliente (SFIT las degrada); ATTENTION = para revisar. Ninguna de las dos tumba el cumplimiento.
     */
    public static function parsearSfit(?string $t): array
    {
        $vacio = ['error' => null, 'warning' => null, 'attention' => null, 'version' => null, 'filtros' => null, 'filas' => [], 'detalle' => null, 'meta' => []];
        if ($t === null) return ['estado' => 'no_corrido'] + $vacio;
        $r = ['estado' => 'error'] + $vacio;
        if (preg_match('/^##SFITINFO\|.*filtros=(\w+)/m', $t, $m)) $r['filtros'] = $m[1];
        if (preg_match('/^##SFITERR\|(.*)$/m', $t, $m)) { $r['detalle'] = trim($m[1]); return $r; }
        if (!preg_match('/^##CSV\r?\n(.*?)^##FINCSV/ms', $t, $m)) { $r['detalle'] = 'Salida de SFIT incompleta'; return $r; }
        $meta = []; $cnt = ['ERROR' => 0, 'WARNING' => 0, 'ATTENTION' => 0, 'CUST' => 0]; $cab = false;
        foreach (preg_split('/\r?\n/', $m[1]) as $l) {
            if (trim($l, ", \t") === '') continue;
            $c = array_map('trim', str_getcsv($l, ',', '"', ''));
            if (!$cab && ($c[0] ?? '') === 'HOST') { $cab = true; continue; }
            if (($c[2] ?? '') === 'METADATA') {
                $k = rtrim($c[0], ' :');
                if ($k === 'WITH HEADER') $meta[isset($meta['filtro_archivo']) && !isset($meta['versiones_archivo']) ? 'filtro_cabecera' : 'versiones_cabecera'] = $c[1];
                elseif ($k === 'FILTER_FILE_USED') $meta['filtro_archivo'] = $c[1];
                elseif ($k === 'Template version file used') $meta['versiones_archivo'] = $c[1];
                elseif ($k === 'PROGRAM NAME') $r['version'] = preg_replace('/^\S+\s+/', '', $c[1]);
                elseif (in_array($k, ['Number of Errors', 'Number of Warnings', 'Remaining Number of Errors', 'Remaining Number of Warnings', 'FILTERING RULES', 'FILTERING RESULTS', 'RUNDATE/TIME'], true)) $meta[$k] = $c[1];
                continue;
            }
            $sev = strtoupper($c[2] ?? '');
            if (!isset($cnt[$sev])) continue;
            $cnt[$sev]++;
            $r['filas'][] = ['severidad' => $sev, 'codigo' => $c[9] ?? '', 'archivo' => $c[8] ?? '', 'linea' => $c[4] ?? '', 'mensaje' => mb_substr($c[6] ?? '', 0, 600),
                'entrada' => mb_substr(trim(($c[3] ?? '') . (($c[5] ?? '') !== '' ? ' → ' . $c[5] : '')), 0, 600)];
        }
        if (!$cab && !$meta) { $r['detalle'] = 'El CSV de SFIT no trae el formato esperado'; return $r; }
        $num = fn($k, $def) => isset($meta[$k]) && is_numeric($meta[$k]) ? (int) $meta[$k] : $def;
        $r['error'] = $num('Remaining Number of Errors', $cnt['ERROR']);
        $r['warning'] = $num('Remaining Number of Warnings', $cnt['WARNING']);
        $r['attention'] = $cnt['ATTENTION'] + $cnt['CUST'];
        $r['meta'] = $meta + ['cust' => $cnt['CUST'], 'attention' => $cnt['ATTENTION']];
        $r['estado'] = $r['error'] ? 'no_cumple' : ($r['warning'] ? 'warnings' : 'cumple');
        return $r;
    }

    /** Resultado de sudo-auditor (JSON en la salida; null = no se corrió) */
    public static function parsearSa(?string $t): array
    {
        $r = ['estado' => 'no_corrido', 'error' => null, 'warning' => null, 'info' => null, 'excepciones' => null, 'version' => null, 'detalle' => null, 'hallazgos' => null, 'privilegiados' => null];
        if ($t === null) return $r;
        $i = strpos($t, '{'); $j = strrpos($t, '}');
        $j2 = $i !== false && $j !== false ? json_decode(substr($t, $i, $j - $i + 1), true) : null;
        if (!is_array($j2) || isset($j2['error']) || !isset($j2['resumen'])) {
            $msg = is_array($j2) && isset($j2['error']) ? $j2['error'] : trim(preg_replace('/\s+/', ' ', strip_tags($t)));
            return ['estado' => 'error', 'detalle' => mb_substr($msg !== '' ? $msg : 'sudo-auditor no respondió', 0, 500)] + $r;
        }
        $res = $j2['resumen'];
        return ['estado' => !$j2['cumple'] ? 'no_cumple' : ($res['advertencias'] ? 'warnings' : 'cumple'), 'error' => (int) $res['errores'], 'warning' => (int) $res['advertencias'],
                'info' => (int) $res['informativos'], 'excepciones' => (int) $res['excepciones'], 'version' => (string) ($j2['version'] ?? ''), 'detalle' => $j2['politica'] ?? null,
                'hallazgos' => json_encode($j2['hallazgos'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'privilegiados' => json_encode($j2['privilegiados'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    // ------------------------------------------------------------------ guardar

    public static function guardar(int $cuenta, ?int $corrida, array $s, ?string $aud, ?string $sfit, ?string $error = null, ?string $sa = null): int
    {
        $base = ['corrida_id' => $corrida, 'cuenta_id' => $cuenta, 'servidor_id' => $s['id'], 'host' => $s['hostname'], 'ip' => $s['ip_acceso'] ?? null];
        $p = $aud !== null ? self::parsear($aud) : null;
        if (!$p || isset($p['info']['error']) || !$p['usuarios']) {
            return DB::insert('acc_escaneos', $base + ['estado' => 'error', 'error' => mb_substr((string) ($error ?? $p['info']['error'] ?? 'La auditoría no trajo usuarios'), 0, 1000)]);
        }
        $roles = self::roles($cuenta);
        $sf = self::parsearSfit($sfit);
        $sx = self::parsearSa($sa);
        $crudas = array_column($p['crudas'], 1);
        $filas = []; $cnt = ['root_total' => 0, 'criticos' => 0, 'altos' => 0, 'revisar' => 0, 'vencidas' => 0, 'por_vencer' => 0];
        foreach ($p['usuarios'] as $u) {
            $reglas = $p['reglas'][$u['usuario']] ?? [];
            $fuente = $reglas ? 'sudo_l' : 'ninguna';
            [$nivel, $nopw, $rev, $otros] = self::clasificarReglas($reglas);
            // sudo -l se cuelga o falla (root con contraseña vencida, sudo viejo…): se evalúa desde los sudoers crudos
            if ($nivel === 'ERROR_SUDO' && $crudas && $u['origen'] !== 'NO_EXISTE') {
                $reglas = self::reglasDesdeSudoers($crudas, $u['usuario'], array_filter(explode(',', (string) $u['grupos'])));
                [$nivel, $nopw, $rev, $otros] = self::clasificarReglas($reglas);
                $fuente = 'sudoers';
            }
            if (($p['info']['sudo'] ?? '') === 'NO_INSTALADO') $nivel = 'SIN_SUDO_INSTALADO';
            if ($u['uid'] === '0' && $nivel !== 'TOTAL') $nivel = $u['usuario'] === 'root' ? 'TOTAL' : 'UID0';
            [$rol, $nEsp, $tpl] = self::esperado($u['usuario'], (string) $u['uid'], (string) $u['shell_valida'], $roles);
            $x = $u + ['nivel' => $nivel, 'nivel_esperado' => $nEsp, 'plantilla' => $tpl];
            [$sev, $hall] = self::severidad($x);
            $v = self::vigencia($u);
            [$ve] = self::estadoVigencia($v['pass_vence'], $v['cuenta_vence'], $v['debe_cambiar']);
            $num = fn($k) => is_numeric($u[$k] ?? null) ? (int) $u[$k] : null;
            $filas[] = ['usuario' => $u['usuario'], 'uid' => $u['uid'], 'gid' => $u['gid'], 'shell' => $u['shell'], 'shell_valida' => $u['shell_valida'], 'origen' => $u['origen'],
                'contrasena' => $u['contrasena'], 'ult_cambio' => $num('ult_cambio'), 'max_dias' => $num('max_dias'), 'min_dias' => $num('min_dias'), 'aviso_dias' => $num('aviso_dias'),
                'inactivo' => $num('inactivo'), 'expira' => $num('expira'), 'pass_vence' => $v['pass_vence'], 'cuenta_vence' => $v['cuenta_vence'],
                'vigencia' => $v['debe_cambiar'] ? 'debe_cambiar' : null, 'grupos' => $u['grupos'], 'llaves' => $num('llaves'), 'ultimo_login' => $u['ultimo_login'], 'via' => $u['via'],
                'gecos' => $u['gecos'], 'reglas' => json_encode($reglas, JSON_UNESCAPED_UNICODE), 'fuente_reglas' => $fuente, 'nivel' => $nivel, 'nopasswd' => $nopw ? 1 : 0,
                'revisar_cmds' => json_encode($rev, JSON_UNESCAPED_UNICODE), 'otros' => json_encode($otros, JSON_UNESCAPED_UNICODE), 'rol_esperado' => $rol, 'nivel_esperado' => $nEsp,
                'plantilla' => $tpl, 'severidad' => $sev, 'hallazgo' => $hall];
            if (in_array($nivel, ['TOTAL', 'UID0'], true) && $u['usuario'] !== 'root') $cnt['root_total']++;
            if ($sev === 'CRITICO') $cnt['criticos']++; elseif ($sev === 'ALTO') $cnt['altos']++; elseif ($sev === 'REVISAR') $cnt['revisar']++;
            if (in_array($ve, ['cuenta_vencida', 'pass_vencida'], true)) $cnt['vencidas']++; elseif ($ve === 'por_vencer' || $ve === 'debe_cambiar') $cnt['por_vencer']++;
        }
        return DB::transaccion(function () use ($base, $p, $sf, $sx, $filas, $cnt) {
            $id = DB::insert('acc_escaneos', $base + $cnt + ['estado' => 'ok', 'hoy_dias' => is_numeric($p['info']['hoy_dias'] ?? null) ? (int) $p['info']['hoy_dias'] : null,
                'info' => json_encode($p['info'], JSON_UNESCAPED_UNICODE), 'archivos' => json_encode($p['archivos'], JSON_UNESCAPED_UNICODE),
                'versiones' => json_encode($p['versiones'], JSON_UNESCAPED_UNICODE), 'reglas' => json_encode($p['crudas'], JSON_UNESCAPED_UNICODE), 'cuentas' => count($filas),
                'sfit_estado' => $sf['estado'], 'sfit_error' => $sf['error'], 'sfit_warning' => $sf['warning'], 'sfit_attention' => $sf['attention'],
                'sfit_version' => $sf['version'], 'sfit_filtros' => $sf['filtros'], 'sfit_detalle' => $sf['detalle'], 'sfit_meta' => json_encode($sf['meta'], JSON_UNESCAPED_UNICODE)]
                + array_combine(array_map(fn($k) => "sa_$k", array_keys($sx)), array_values($sx)));
            foreach ($filas as $f) DB::insert('acc_cuentas', $f + ['escaneo_id' => $id]);
            foreach ($sf['filas'] as $f) DB::insert('acc_sfit', $f + ['escaneo_id' => $id]);
            return $id;
        });
    }

    /** Recalcula rol esperado y severidad de los últimos escaneos con los roles actuales (sin entrar a los servidores) */
    public static function reclasificar(int $cuenta): int
    {
        $roles = self::roles($cuenta); $n = 0;
        foreach (array_filter(self::ultimos($cuenta), fn($e) => $e['estado'] === 'ok') as $e) {
            $cnt = ['criticos' => 0, 'altos' => 0, 'revisar' => 0];
            DB::transaccion(function () use ($e, $roles, &$cnt, &$n) {
                foreach (DB::all('SELECT * FROM acc_cuentas WHERE escaneo_id = ?', [$e['id']]) as $u) {
                    [$rol, $nEsp, $tpl] = self::esperado($u['usuario'], (string) $u['uid'], (string) $u['shell_valida'], $roles);
                    [$sev, $hall] = self::severidad(['nivel_esperado' => $nEsp, 'plantilla' => $tpl] + $u);
                    if ([$rol, $nEsp, $tpl, $sev, $hall] !== [$u['rol_esperado'], $u['nivel_esperado'], $u['plantilla'], $u['severidad'], $u['hallazgo']]) {
                        DB::update('acc_cuentas', (int) $u['id'], ['rol_esperado' => $rol, 'nivel_esperado' => $nEsp, 'plantilla' => $tpl, 'severidad' => $sev, 'hallazgo' => $hall]); $n++;
                    }
                    if ($sev === 'CRITICO') $cnt['criticos']++; elseif ($sev === 'ALTO') $cnt['altos']++; elseif ($sev === 'REVISAR') $cnt['revisar']++;
                }
                DB::update('acc_escaneos', (int) $e['id'], $cnt);
            });
        }
        return $n;
    }

    /** Historial: deja el detalle (cuentas y SFIT) de los últimos 5 escaneos por servidor */
    public static function podar(int $cuenta): void
    {
        $viejos = 'SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY servidor_id ORDER BY id DESC) n FROM acc_escaneos WHERE cuenta_id = ?) WHERE n > 5';
        DB::run("DELETE FROM acc_cuentas WHERE escaneo_id IN ($viejos)", [$cuenta]);
        DB::run("DELETE FROM acc_sfit WHERE escaneo_id IN ($viejos)", [$cuenta]);
    }

    /** Último escaneo de cada servidor */
    public static function ultimos(int $cuenta): array
    {
        return array_column(DB::all('SELECT e.id, e.servidor_id, e.host, e.ip, e.estado, e.error, e.fecha, e.corrida_id, e.cuentas, e.root_total, e.criticos, e.altos, e.revisar,
                e.vencidas, e.por_vencer, e.sfit_estado, e.sfit_error, e.sfit_warning, e.sfit_attention, e.sfit_version, e.sfit_detalle, e.info, e.sa_estado, e.sa_error, e.sa_warning, e.sa_info, e.sa_excepciones, e.sa_detalle
                FROM acc_escaneos e JOIN (SELECT servidor_id, MAX(id) id FROM acc_escaneos WHERE cuenta_id = ? GROUP BY servidor_id) u ON u.id = e.id', [$cuenta]), null, 'servidor_id');
    }

    /** Ids de los últimos escaneos OK (para las vistas de flota) */
    public static function idsUltimos(int $cuenta): string
    {
        $ids = array_map('intval', array_column(array_filter(self::ultimos($cuenta), fn($e) => $e['estado'] === 'ok'), 'id'));
        return $ids ? implode(',', $ids) : '0';
    }

    // ------------------------------------------------------------------ corrida

    public static function ejecutar(int $corrida, int $cuenta, array $par, callable $log): string
    {
        $cred = !empty($par['credencial_id']) ? (int) $par['credencial_id'] : null;
        $todos = array_column(Csd::medibles($cuenta), null, 'id');
        $sel = []; $saltados = [];
        foreach (array_unique(array_map('intval', $par['servidores'] ?? [])) as $id) {
            $s = $todos[$id] ?? null; if (!$s) continue;
            $mot = $s['motivo'] && !str_starts_with($s['motivo'], 'SO no soportado') && !preg_match('/^RHEL \d+: no soportado/', $s['motivo']) ? $s['motivo'] : null;
            if ($mot) { $saltados[] = "{$s['hostname']}: $mot"; continue; }
            if ($s['prod'] && empty($par['prod'])) { $saltados[] = "{$s['hostname']}: producción sin autorización"; continue; }
            if (!$cred && $s['sin_cred']) { $saltados[] = "{$s['hostname']}: ninguna credencial ha entrado; escoge una al escanear"; continue; }
            if ((!$cred || $cred === (int) $s['credencial_id']) && $s['sudo_sin_shell']) { $saltados[] = "{$s['hostname']}: el sudo de «{$s['cred']}» no permite shell; escoge una credencial con root real"; continue; }
            $sel[$id] = $s;
        }
        foreach ($saltados as $x) $log("  · se salta $x");
        if (!$sel) return 'Accesos: ningún servidor' . ($saltados ? ' (' . count($saltados) . ' saltados)' : '');
        $conSfit = !empty($par['sfit']);
        if ($conSfit && !is_file(BASE_PATH . '/storage/accesos/sfit/sfit.pl')) { $log('  · SFIT no está instalado en Shikata (storage/accesos/sfit/sfit.pl): se usa solo sudo-auditor'); $conSfit = false; }
        // Apagado por defecto (2026-12-06): en 4 servidores el SSH dejó de responder tras correrlo por stdin (posible control de seguridad). Solo si se pide.
        $conAud = !empty($par['auditor']);
        if ($conAud) Descubrimiento::scriptRemoto(BASE_PATH . self::SA_SCRIPT);
        $log('Auditoría de accesos en ' . count($sel) . ' servidor(es)' . ($conAud ? ' + sudo-auditor' : '') . ($conSfit ? ' + SFIT' : '') . ' · solo lectura (no cambia cuentas ni sudo, no deja archivos)');
        $dir = BASE_PATH . "/storage/corridas/{$corrida}_acc"; @mkdir("$dir/rep", 0700, true);
        $hostsProg = []; foreach ($sel as $id => $s) $hostsProg["s$id"] = ['id' => $id, 'nombre' => $s['hostname'], 'ip' => $s['g_id'] ? "IAP {$s['g_nombre']}" : $s['ip_acceso']];
        $tareas = ($conSfit ? 8 : 3) + ($conAud ? 2 : 0);
        $escribir = function (string $fase) use ($corrida, $hostsProg, $dir, $tareas) {
            if ($fase === 'Revisando controles…') $fase = 'Revisando cuentas, sudo y SFIT…';
            Progreso::escribir($corrida, ['tipo' => 'acc', 'fase' => $fase, 'tareas' => $tareas, 'hosts' => $hostsProg, 'archivo' => "$dir/prog.tsv", 'total' => count($hostsProg)]);
        };
        $escribir('Conectando…');
        $ok = 0; $tot = ['root' => 0, 'crit' => 0, 'venc' => 0, 'nocumple' => 0];
        try {
            $extra = json_encode(['report_dir' => "$dir/rep", 'sfit_dir' => BASE_PATH . '/storage/accesos/sfit', 'sfit' => $conSfit, 'auditor' => $conAud,
                'sa_script' => BASE_PATH . preg_replace('/\.py$/', '.run.py', self::SA_SCRIPT),
                'sa_politica' => is_file(BASE_PATH . self::SA_POLITICA) ? (string) file_get_contents(BASE_PATH . self::SA_POLITICA) : '']) . "\n";
            $fallos = Csd::ejecutarAnsible($sel, $cuenta, $cred, BASE_PATH . '/ansible/accesos/site.yml', BASE_PATH . '/ansible/accesos', $dir, $extra, $log, $escribir);
            $escribir('Clasificando cuentas…');
            foreach ($sel as $id => $s) {
                $fa = "$dir/rep/s{$id}_aud.txt"; $fs = "$dir/rep/s{$id}_sfit.txt"; $fx = "$dir/rep/s{$id}_sa.txt";
                $aud = is_file($fa) ? (string) file_get_contents($fa) : null;
                $sft = $conSfit ? (is_file($fs) ? (string) file_get_contents($fs) : '##SFITERR|' . ($fallos[$id] ?? 'SFIT no corrió')) : null;
                $sax = $conAud ? (is_file($fx) ? (string) file_get_contents($fx) : '{"error": ' . json_encode($fallos[$id] ?? 'sudo-auditor no corrió') . '}') : null;
                $eid = self::guardar($cuenta, $corrida, $s, $aud, $sft, $aud === null ? ($fallos[$id] ?? 'No se trajo la auditoría (revisa el log de Ansible)') : null, $sax);
                $e = DB::one('SELECT * FROM acc_escaneos WHERE id = ?', [$eid]);
                if ($e['estado'] !== 'ok') { $log("  ✖ {$s['hostname']}: " . mb_substr((string) $e['error'], 0, 300)); continue; }
                $ok++; $tot['root'] += $e['root_total']; $tot['crit'] += $e['criticos']; $tot['venc'] += $e['vencidas']; $tot['nocumple'] += $e['sfit_estado'] === 'no_cumple' ? 1 : 0;
                $log("  ✔ {$s['hostname']}: {$e['cuentas']} cuentas · {$e['root_total']} llegan a root · {$e['criticos']} críticos · {$e['vencidas']} vencidas, {$e['por_vencer']} por vencer"
                    . ($conAud ? ' · sudo-auditor ' . self::AUDITOR[$e['sa_estado']][0] . ($e['sa_error'] !== null ? " ({$e['sa_error']} E / {$e['sa_warning']} W)" : '') . ($e['sa_estado'] === 'error' ? ": {$e['sa_detalle']}" : '') : '')
                    . ($conSfit ? ' · SFIT ' . self::SFIT[$e['sfit_estado']][0] . ($e['sfit_error'] !== null ? " ({$e['sfit_error']} E / {$e['sfit_warning']} W)" : '') . ($e['sfit_detalle'] ? ": {$e['sfit_detalle']}" : '') : ''));
            }
        } finally {
            @rename("$dir/ansible.out", BASE_PATH . "/storage/corridas/{$corrida}_ansible.log");
            Csd::borrarDir($dir);
        }
        self::podar($cuenta);
        if (array_filter($sel, fn($s) => $s['prod'])) Auth::evento('acc_produccion', 'Auditoría de accesos (solo lectura) en ' . count(array_filter($sel, fn($s) => $s['prod'])) . " servidor(es) de producción, corrida #$corrida");
        return "Accesos: $ok de " . count($sel) . " servidor(es) · {$tot['root']} cuentas que llegan a root (sin contar root) · {$tot['crit']} críticos · {$tot['venc']} vencidas"
            . ($conSfit ? " · SFIT no cumple en {$tot['nocumple']}" : '') . (count($sel) - $ok ? ', ' . (count($sel) - $ok) . ' con error' : '') . ($saltados ? ', ' . count($saltados) . ' saltados' : '');
    }

    // ------------------------------------------------------------------ flota y reportes

    /** servidor_id → hostname, ip, sitio, prod (de la lista de medibles: misma regla de producción que el resto de Shikata) */
    public static function mapaServidores(int $cuenta): array
    {
        $m = [];
        foreach (Csd::medibles($cuenta) as $s) $m[$s['id']] = ['hostname' => $s['hostname'], 'ip' => $s['g_id'] ? $s['g_nombre'] : $s['ip_acceso'], 'sitio' => Csd::sitioNombre(Csd::sitioClave($s), $s), 'prod' => (bool) $s['prod']];
        return $m;
    }

    /** Cuentas del último escaneo OK de cada servidor (o de uno), con su vigencia calculada a hoy */
    public static function cuentasFlota(int $cuenta, int $dias = self::DIAS_AVISO, ?int $servidor = null, ?int $escaneo = null): array
    {
        if ($escaneo) $rows = DB::all('SELECT c.*, e.servidor_id, e.host, e.ip, e.fecha FROM acc_cuentas c JOIN acc_escaneos e ON e.id = c.escaneo_id WHERE e.id = ? AND e.cuenta_id = ?', [$escaneo, $cuenta]);
        else {
            $ids = self::idsUltimos($cuenta);
            $rows = DB::all("SELECT c.*, e.servidor_id, e.host, e.ip, e.fecha FROM acc_cuentas c JOIN acc_escaneos e ON e.id = c.escaneo_id WHERE e.id IN ($ids)" . ($servidor ? ' AND e.servidor_id = ' . (int) $servidor : ''));
        }
        foreach ($rows as &$r) {
            [$r['vig'], $r['dias_pass'], $r['dias_cuenta']] = self::estadoVigencia($r['pass_vence'], $r['cuenta_vence'], $r['vigencia'] === 'debe_cambiar', $dias);
            if ($r['contrasena'] === 'BLOQUEADA' && in_array($r['vig'], ['pass_vencida', 'por_vencer', 'debe_cambiar'], true) && $r['dias_cuenta'] === null) $r['vig_nota'] = 'contraseña bloqueada (entra con llave o no entra)';
        }
        unset($r);
        $ordSev = fn($x) => self::SEVERIDADES[$x['severidad']][2] ?? 9;
        $ordNiv = fn($x) => -(self::NIVELES[$x['nivel']][2] ?? 0);
        usort($rows, fn($a, $b) => [$ordSev($a), $ordNiv($a), strtolower($a['host']), $a['usuario']] <=> [$ordSev($b), $ordNiv($b), strtolower($b['host']), $b['usuario']]);
        return $rows;
    }

    /** ¿Cuenta privilegiada? llega a root o puede escalar (root mismo se cuenta aparte) */
    public static function esPrivilegiada(array $r): bool
    {
        return in_array($r['nivel'], ['TOTAL', 'UID0', 'PARCIAL_REVISAR', 'PARCIAL', 'ERROR_SUDO'], true) && $r['usuario'] !== 'root';
    }

    public const REPORTES = [
        'privilegiadas' => ['Cuentas privilegiadas', 'Cuentas que llegan a root o pueden escalar a root, con su severidad contra el rol esperado'],
        'vigencias' => ['Vigencia de cuentas', 'Contraseñas y cuentas vencidas o por vencer, y las que deben cambiar la contraseña'],
        'sfit' => ['Lineamientos de sudo (SFIT)', 'Veredicto de SFIT por servidor, hallazgos y plantillas instaladas'],
        'completo' => ['Accesos y sudo', 'Cuentas privilegiadas, vigencias y lineamientos de sudo (SFIT)'],
    ];

    private static function c(string $t, ?string $color): array { return ['t' => $t, 'c' => $color]; }
    private static function colorSev(string $s): string { return ['CRITICO' => 'danger', 'ALTO' => 'serio', 'MEDIO' => 'warning', 'REVISAR' => 'primary', 'OK' => 'success'][$s] ?? 'secondary'; }
    private static function colorNivel(string $n): string { return ['UID0' => 'danger', 'TOTAL' => 'danger', 'PARCIAL_REVISAR' => 'serio', 'PARCIAL' => 'info'][$n] ?? 'secondary'; }

    /**
     * Arma un reporte (mismo contenido para Excel y PDF): ['titulo', 'subtitulo', 'resumen' => [[etiqueta, valor, color]],
     * 'secciones' => [['titulo', 'nota', 'columnas' => [[nombre, ancho]], 'filas' => [[celda|['t','c']]]]]]
     */
    public static function reporte(string $tipo, int $cuenta, int $dias = self::DIAS_AVISO, ?int $servidor = null): array
    {
        $map = self::mapaServidores($cuenta);
        $ult = array_filter(self::ultimos($cuenta), fn($e) => $e['estado'] === 'ok' && (!$servidor || (int) $e['servidor_id'] === $servidor));
        $rows = self::cuentasFlota($cuenta, $dias, $servidor);
        $sitio = fn($sid) => $map[$sid]['sitio'] ?? '';
        $prod = fn($sid) => !empty($map[$sid]['prod']) ? 'PROD' : '';
        $fechaMin = $ult ? min(array_column($ult, 'fecha')) : null; $fechaMax = $ult ? max(array_column($ult, 'fecha')) : null;
        [$titulo] = self::REPORTES[$tipo];
        $r = ['titulo' => $titulo . ($servidor && $ult ? ' · ' . reset($ult)['host'] : ''),
            'subtitulo' => count($ult) . ' servidor(es) · escaneos del ' . ($fechaMin ? substr($fechaMin, 0, 10) . ($fechaMax && substr($fechaMax, 0, 10) !== substr($fechaMin, 0, 10) ? ' al ' . substr($fechaMax, 0, 10) : '') : '—'),
            'resumen' => [], 'secciones' => []];
        $priv = array_values(array_filter($rows, [self::class, 'esPrivilegiada']));
        $vig = array_values(array_filter($rows, fn($x) => in_array($x['vig'], ['cuenta_vencida', 'pass_vencida', 'debe_cambiar', 'por_vencer'], true) && $x['origen'] !== 'NO_EXISTE'));
        $hosts = fn($l) => count(array_unique(array_column($l, 'servidor_id')));

        if ($tipo === 'privilegiadas' || $tipo === 'completo') {
            $root = array_filter($priv, fn($x) => in_array($x['nivel'], ['TOTAL', 'UID0'], true));
            $r['resumen'] = array_merge($r['resumen'], [
                ['Servidores revisados', count($ult), null], ['Cuentas que llegan a root', count($root), count($root) ? 'danger' : 'success'],
                ['Pueden escalar a root', count(array_filter($priv, fn($x) => $x['nivel'] === 'PARCIAL_REVISAR')), 'serio'],
                ['Hallazgos críticos', count(array_filter($rows, fn($x) => $x['severidad'] === 'CRITICO')), 'danger'],
                ['Hallazgos altos', count(array_filter($rows, fn($x) => $x['severidad'] === 'ALTO')), 'warning'],
                ['Por definir rol', count(array_filter($rows, fn($x) => $x['severidad'] === 'REVISAR')), 'primary']]);
            // resumen por cuenta: en cuántos servidores llega a root
            $porCta = [];
            foreach ($priv as $x) { $k = $x['usuario']; $porCta[$k] ??= ['n' => 0, 'root' => 0, 'nopw' => 0, 'peor' => 'OK', 'rol' => $x['rol_esperado'], 'esp' => $x['nivel_esperado']];
                $porCta[$k]['n']++; $porCta[$k]['root'] += in_array($x['nivel'], ['TOTAL', 'UID0'], true) ? 1 : 0; $porCta[$k]['nopw'] += $x['nopasswd'] ? 1 : 0;
                if ((self::SEVERIDADES[$x['severidad']][2] ?? 9) < (self::SEVERIDADES[$porCta[$k]['peor']][2] ?? 9)) $porCta[$k]['peor'] = $x['severidad']; }
            uksort($porCta, fn($a, $b) => [self::SEVERIDADES[$porCta[$a]['peor']][2], -$porCta[$a]['root'], $a] <=> [self::SEVERIDADES[$porCta[$b]['peor']][2], -$porCta[$b]['root'], $b]);
            $r['secciones'][] = ['titulo' => 'Cuentas privilegiadas por cuenta', 'nota' => 'Cada cuenta una vez: en cuántos servidores llega a root, cuántos sin contraseña (NOPASSWD) y el peor hallazgo contra su rol esperado.',
                'columnas' => [['Cuenta', 14], ['Rol esperado', 22], ['Nivel esperado', 12], ['Servidores con sudo a root', 10], ['Llega a root en (servidores)', 10], ['Sin contraseña (NOPASSWD)', 10], ['Peor hallazgo', 10]],
                'filas' => array_map(fn($k, $v) => [$k, $v['rol'] ?: 'Sin definir', self::NIVELES_ESPERADOS[$v['esp']] ?? 'Sin definir', $v['n'], $v['root'], $v['nopw'],
                    self::c(self::SEVERIDADES[$v['peor']][0], self::colorSev($v['peor']))], array_keys($porCta), $porCta)];
            $r['secciones'][] = ['titulo' => 'Detalle por servidor', 'pagina_nueva' => true, 'nota' => 'Llega a root = ALL, shells o «su» a root. Comandos con escape = comandos como root que permiten abrir una shell o escribir cualquier archivo (editores, intérpretes, systemctl, etc.).',
                'columnas' => [['Servidor', 13], ['Sitio', 9], ['Cuenta', 11], ['UID', 5], ['Nivel real', 13], ['NOPASSWD', 7], ['Vía', 8], ['Rol esperado', 14], ['Severidad', 8], ['Hallazgo / comandos a revisar', 29]],
                'filas' => array_map(fn($x) => [$x['host'] . ($prod($x['servidor_id']) ? ' (PROD)' : ''), $sitio($x['servidor_id']), $x['usuario'], $x['uid'],
                    self::c(self::NIVELES[$x['nivel']][0] ?? $x['nivel'], self::colorNivel($x['nivel'])), $x['nopasswd'] ? 'sí' : '', $x['via'] === 'no' ? 'shell / UID' : $x['via'],
                    ($x['rol_esperado'] ?: 'Sin definir') . ($x['plantilla'] && $x['plantilla'] !== '-' ? " · {$x['plantilla']}" : ''), self::c(self::SEVERIDADES[$x['severidad']][0] ?? $x['severidad'], self::colorSev($x['severidad'])),
                    trim($x['hallazgo'] . ($x['nivel'] === 'PARCIAL_REVISAR' && ($rc = json_decode((string) $x['revisar_cmds'], true)) ? ' · ' . implode(', ', array_slice($rc, 0, 6)) . (count($rc) > 6 ? ' …' : '') : ''), ' ·')], $priv)];
        }

        if ($tipo === 'vigencias' || $tipo === 'completo') {
            $cnt = array_count_values(array_column($vig, 'vig'));
            $r['resumen'] = array_merge($r['resumen'], [
                ['Cuentas vencidas', ($cnt['cuenta_vencida'] ?? 0), 'danger'], ['Contraseñas vencidas', ($cnt['pass_vencida'] ?? 0), 'danger'],
                ["Por vencer (≤ $dias días)", ($cnt['por_vencer'] ?? 0), 'warning'], ['Deben cambiar contraseña', ($cnt['debe_cambiar'] ?? 0), 'warning']]);
            if ($tipo === 'vigencias') array_unshift($r['resumen'], ['Servidores revisados', count($ult), null], ['Cuentas revisadas', count($rows), null]);
            usort($vig, fn($a, $b) => [min($a['dias_pass'] ?? PHP_INT_MAX, $a['dias_cuenta'] ?? PHP_INT_MAX), strtolower($a['host'])] <=> [min($b['dias_pass'] ?? PHP_INT_MAX, $b['dias_cuenta'] ?? PHP_INT_MAX), strtolower($b['host'])]);
            $dd = fn($d) => $d === null ? '' : ($d < 0 ? 'hace ' . -$d . ' d' : ($d === 0 ? 'hoy' : "en $d d"));
            $r['secciones'][] = ['titulo' => "Cuentas vencidas o por vencer (próximos $dias días)", 'pagina_nueva' => $tipo === 'completo',
                'nota' => 'Solo cuentas con shell válida, UID 0 o nombradas en sudoers. Las fechas salen de /etc/shadow (último cambio + días máximos, y la caducidad de la cuenta). Shikata no lee ni guarda contraseñas.',
                'columnas' => [['Servidor', 13], ['Sitio', 9], ['Cuenta', 11], ['Estado', 12], ['Contraseña vence', 10], ['', 7], ['Cuenta vence', 10], ['', 7], ['Contraseña', 9], ['Privilegio', 12]],
                'filas' => array_map(fn($x) => [$x['host'] . ($prod($x['servidor_id']) ? ' (PROD)' : ''), $sitio($x['servidor_id']), $x['usuario'],
                    self::c(self::VIGENCIAS[$x['vig']][0], self::VIGENCIAS[$x['vig']][1]), (string) $x['pass_vence'], $dd($x['dias_pass']), (string) $x['cuenta_vence'], $dd($x['dias_cuenta']),
                    $x['contrasena'] === 'BLOQUEADA' ? 'bloqueada' : strtolower((string) $x['contrasena']), self::NIVELES[$x['nivel']][0] ?? $x['nivel']], $vig)];
        }

        if ($tipo === 'sfit' || $tipo === 'completo') {
            $est = array_count_values(array_map(fn($e) => $e['sfit_estado'] ?: 'no_corrido', $ult));
            $r['resumen'] = array_merge($r['resumen'], [
                ['SFIT: cumplen', ($est['cumple'] ?? 0), 'success'], ['SFIT: cumplen con avisos', ($est['warnings'] ?? 0), 'warning'], ['SFIT: no cumplen', ($est['no_cumple'] ?? 0), 'danger'],
                ['SFIT: no se pudo correr', ($est['error'] ?? 0) + ($est['no_corrido'] ?? 0), 'secondary']]);
            $ord = ['no_cumple' => 0, 'warnings' => 1, 'error' => 2, 'no_corrido' => 3, 'cumple' => 4];
            $l = array_values($ult); usort($l, fn($a, $b) => [$ord[$a['sfit_estado'] ?: 'no_corrido'] ?? 9, -(int) $a['sfit_error'], strtolower($a['host'])] <=> [$ord[$b['sfit_estado'] ?: 'no_corrido'] ?? 9, -(int) $b['sfit_error'], strtolower($b['host'])]);
            $r['secciones'][] = ['titulo' => 'Lineamientos de sudo por servidor (veredicto SFIT)', 'pagina_nueva' => $tipo === 'completo',
                'nota' => 'El veredicto es el de SFIT con el filtro global: errores y warnings que quedan después del filtro. Las entradas del cliente (CUST) se listan aparte y no tumban el cumplimiento.',
                'columnas' => [['Servidor', 13], ['Sitio', 9], ['SFIT', 11], ['Errores', 6], ['Warnings', 7], ['Cliente / atención', 7], ['Versión SFIT', 7], ['Plantillas instaladas', 39]],
                'filas' => array_map(function ($e) use ($sitio, $prod) { $i = json_decode((string) $e['info'], true) ?: []; $st = $e['sfit_estado'] ?: 'no_corrido';
                    return [$e['host'] . ($prod($e['servidor_id']) ? ' (PROD)' : ''), $sitio($e['servidor_id']), self::c(self::SFIT[$st][0], self::SFIT[$st][1] === 'light' ? 'secondary' : self::SFIT[$st][1]),
                        $e['sfit_error'] ?? '', $e['sfit_warning'] ?? '', $e['sfit_attention'] ?? '', (string) $e['sfit_version'],
                        trim(str_replace(' ', ', ', trim((string) ($i['plantillas'] ?? '')))) . ($e['sfit_detalle'] ? ' — ' . $e['sfit_detalle'] : '') . (($i['epm'] ?? '') === 'si' ? ' — CyberArk EPM' : '')]; }, $l)];
            $ids = implode(',', array_map('intval', array_column($ult, 'id')) ?: [0]);
            $hall = DB::all("SELECT f.severidad, f.codigo, f.mensaje, f.archivo, f.linea, f.entrada, e.host, e.servidor_id FROM acc_sfit f JOIN acc_escaneos e ON e.id = f.escaneo_id WHERE f.escaneo_id IN ($ids)
                ORDER BY CASE f.severidad WHEN 'ERROR' THEN 0 WHEN 'WARNING' THEN 1 WHEN 'ATTENTION' THEN 2 ELSE 3 END, e.host, f.archivo, f.linea + 0");
            $r['secciones'][] = ['titulo' => 'Hallazgos de SFIT', 'nota' => 'ERROR y WARNING cuentan para el veredicto; ATTENTION es para revisar; CUST son entradas del cliente que SFIT degrada.',
                'columnas' => [['Servidor', 12], ['Severidad', 8], ['Código', 9], ['Archivo', 18], ['Línea', 5], ['Entrada', 18], ['Mensaje', 30]],
                'filas' => array_map(fn($h) => [$h['host'], self::c($h['severidad'], ['ERROR' => 'danger', 'WARNING' => 'warning', 'ATTENTION' => 'info'][$h['severidad']] ?? 'secondary'),
                    $h['codigo'], $h['archivo'], $h['linea'], $h['entrada'], $h['mensaje']], $hall)];
        }
        return $r;
    }

    /** Reporte → Xlsx (una hoja por sección; las celdas de color salen como texto) */
    public static function xlsx(array $rep, string $cuentaNombre): Xlsx
    {
        $x = new Xlsx($rep['titulo'] . ' · ' . $cuentaNombre);
        $plano = fn($c) => is_array($c) ? (string) $c['t'] : $c;
        $x->resumen('Resumen', array_merge([['Cuenta', $cuentaNombre], ['Reporte', $rep['titulo']], ['Alcance', $rep['subtitulo']], ['Generado', date('Y-m-d H:i')]],
            array_map(fn($p) => [$p[0], $p[1]], $rep['resumen'])));
        foreach ($rep['secciones'] as $s) {
            $enc = array_map(fn($c) => $c[0] !== '' ? $c[0] : 'Días', $s['columnas']);
            $x->hoja($s['titulo'], $enc, array_map(fn($f) => array_map($plano, $f), $s['filas']));
        }
        return $x;
    }

    /** Reporte → PDF (bin/pdf_reporte.py con fpdf2 del .venv de Shikata). Devuelve la ruta del PDF temporal. */
    public static function pdf(array $rep, string $cuentaNombre): string
    {
        $dir = BASE_PATH . '/storage/tmp'; @mkdir($dir, 0700, true);
        $base = $dir . '/rep_' . bin2hex(random_bytes(6));
        file_put_contents("$base.json", json_encode($rep + ['cuenta' => $cuentaNombre, 'generado' => date('Y-m-d H:i'), 'logo' => BASE_PATH . '/public/assets/shikata-logo.png'], JSON_UNESCAPED_UNICODE));
        $py = is_executable(BASE_PATH . '/.venv/bin/python') ? BASE_PATH . '/.venv/bin/python' : 'python3';
        exec(escapeshellarg($py) . ' ' . escapeshellarg(BASE_PATH . '/bin/pdf_reporte.py') . ' ' . escapeshellarg("$base.json") . ' ' . escapeshellarg("$base.pdf") . ' 2>&1', $out, $rc);
        @unlink("$base.json");
        if ($rc !== 0 || !is_file("$base.pdf")) throw new \RuntimeException('No se pudo generar el PDF: ' . mb_substr(implode(' ', array_slice($out, -3)), 0, 400));
        return "$base.pdf";
    }
}
