<?php
namespace App\Services;

use App\Core\{Auth, Config, Database as DB};

/**
 * Cumplimiento CSD con el motor ReporteCsd v5 dentro de Shikata.
 *
 *  - Playbook: los archivos de v5 viven en la base (csd_playbook) y se editan desde la app; cada guardado es una versión
 *    (con revisión de sintaxis antes de aceptarla). La semilla es csd/v5.
 *  - Lo que dice el Excel manda: csd_agreed.json (controles, valor acordado, N/A del cliente) se genera del catálogo importado y
 *    los umbrales (PASS_MAX_DAYS, MaxAuthTries…) salen del «Agreed to Value» de su control (csd_parametros; se pueden fijar a mano).
 *  - Medición: ansible-playbook local con la credencial que ya entró a cada servidor; solo lectura; los resultados crudos se guardan
 *    para re-evaluar con un catálogo nuevo sin volver a entrar a los servidores.
 */
class Csd
{
    public const SEMILLA = BASE_PATH . '/csd/v5';
    public const SUSTITUTA = [];                 // versión sin CSD => versión con la que se evalúa (PROVISIONAL)
    public const ESTADOS = ['PASS' => ['Cumple', 'success'], 'FAIL' => ['No cumple', 'danger'], 'ERROR' => ['Error', 'danger'], 'MANUAL' => ['N/A', 'info'],
                            'N/A' => ['N/A', 'info'], 'SKIP' => ['No aplica', 'light'], 'EXTRA' => ['Adicional', 'light']];

    /** Resultado por control, igual que la app anterior (inventario-servidores) */
    public const RESULTADOS = ['CUMPLE' => ['Cumple', 'success'], 'NO_CUMPLE' => ['No cumple', 'danger'], 'REVISAR' => ['Revisar', 'warning'],
                               'EXCLUIDO' => ['Excluido', 'secondary'], 'NA' => ['N/A', 'info']];

    /** Sitios para los filtros: salen de los datos (datacenter de VMware o sitio del servidor), más Físicos y GCP. Nada fijo por cliente. */
    public const SITIOS_FIJOS = ['fisicos' => 'Físicos', 'gcp' => 'GCP', 'otro' => 'Sin sitio'];

    /** Texto comparable: minúsculas, sin acentos ni símbolos */
    public static function normal(?string $t): string
    {
        $t = strtolower((string) @iconv('UTF-8', 'ASCII//TRANSLIT', (string) $t));
        return trim(preg_replace('/[^a-z0-9]+/', '-', $t), '-');
    }

    public static function sitioClave(array $s): string
    {
        if ($s['g_id']) return 'gcp';
        if (!$s['vm_id']) return 'fisicos';
        return ($k = self::normal($s['sitio_ef'])) !== '' ? 's-' . $k : 'otro';
    }

    public static function sitioNombre(string $k, array $s): string
    {
        return self::SITIOS_FIJOS[$k] ?? (string) $s['sitio_ef'];
    }

    /** Sitios de producción de la cuenta (Administración → Cuentas), normalizados */
    public static function sitiosProd(int $cuenta): array
    {
        return array_values(array_filter(array_map([self::class, 'normal'], explode(',', (string) DB::val('SELECT sitios_prod FROM cuentas WHERE id = ?', [$cuenta])))));
    }

    /** ¿Producción? GCP por su ambiente; si no, el entorno del servidor manda; si no trae, el sitio contra la lista de la cuenta */
    public static function esProd(array $s, array $sitiosProd): bool
    {
        if ($s['g_id']) return in_array($s['g_ambiente'], Gcp::PROD, true);
        $ent = self::normal($s['entorno'] ?? '');
        if ($ent !== '' && preg_match('/^(prod|prd|pro$|produccion)/', $ent)) return true;
        if ($ent !== '' && preg_match('/^(des|dev|qa|test|uat|sandbox|sbx|pre|stg|stag|lab|perf)/', $ent)) return false;
        $sit = self::normal($s['sitio_ef'] ?? ($s['sitio'] ?? ''));
        return $sit !== '' && in_array($sit, $sitiosProd, true);
    }

    /** Umbrales que usa el playbook (site.yml → csd_acordado) y de qué control del CSD salen */
    public const PARAMS = [
        'pass_max'      => ['PASS_MAX_DAYS máximo (login.defs)', 'num'],
        'pass_max_user' => ['Vigencia máxima por usuario (/etc/shadow campo 5)', 'num'],
        'inactive_max'  => ['INACTIVE máximo (días)', 'num'],
        'selinux_modos' => ['Modos de SELinux aceptados', 'lista'],
        'ssh_loglevel'  => ['SSH LogLevel aceptado', 'lista'],
        'ssh_maxauth'   => ['SSH MaxAuthTries máximo', 'num'],
        'ssh_grace'     => ['SSH LoginGraceTime máximo (segundos)', 'num'],
        'ssh_countmax'  => ['SSH ClientAliveCountMax máximo', 'num'],
        'hash'          => ['Algoritmos de hash de contraseñas aceptados', 'lista'],
    ];
    public const FUENTES_V5 = [
        10 => ['pass_max' => 'IZ2.C.5.4.1.1', 'pass_max_user' => '=pass_max', 'inactive_max' => 'IZ2.C.5.4.1.5', 'selinux_modos' => 'IZ2.C.1.3.1.4', 'ssh_loglevel' => 'IZ2.C.5.1.14',
              'ssh_maxauth' => 'IZ2.C.5.1.16', 'ssh_grace' => 'IZ2.C.5.1.13', 'hash' => 'IZ2.C.5.4.1.4'],
        9 => ['pass_max' => 'IZ1.C.5.1.7.1', 'pass_max_user' => '=pass_max', 'inactive_max' => 'IZ1.C.5.1.7.4', 'selinux_modos' => 'IZ1.C.1.6.5', 'ssh_loglevel' => 'IZ1.C.5.1.2.5',
              'ssh_maxauth' => 'IZ1.C.5.1.2.14', 'ssh_grace' => 'IZ1.C.5.1.2.17', 'hash' => 'IZ1.C.5.1.5.4'],
        8 => ['pass_max' => 'IZ.C.5.5.4', 'pass_max_user' => '=pass_max', 'inactive_max' => 'IZ.C.5.5.3', 'selinux_modos' => 'IZ.C.1.5.2', 'ssh_loglevel' => 'IZ.C.5.2.24',
              'ssh_maxauth' => 'IZ.C.5.2.26', 'ssh_grace' => 'IZ.C.5.2.23', 'ssh_countmax' => 'IZ.C.5.2.21', 'hash' => 'IZ.C.5.5.6'],
        7 => ['pass_max' => 'IZ.1.1.1.1', 'pass_max_user' => 'IZ.1.1.1.2', 'selinux_modos' => 'IZ.1.4.3.1.2'],
    ];

    // ------------------------------------------------------------------ estándar con el que se trabaja

    /** Estándar en uso (CSD importado o CIS). Todo lo de abajo trabaja sobre él. */
    private static ?array $est = null;
    public static function usar(array|int $e): array
    {
        $e = is_array($e) ? $e : Estandar::uno($e);
        if (!$e) throw new \RuntimeException('Ese estándar ya no existe.');
        return self::$est = $e;
    }
    public static function est(): array { return self::$est ?? throw new \RuntimeException('No hay estándar seleccionado.'); }
    private static function eid(): int { return (int) self::est()['id']; }
    /** Versiones de RHEL que cubre el estándar */
    public static function versiones(): array { return array_map('intval', json_decode((string) (self::est()['versiones'] ?? '[]'), true) ?: []); }
    /** {ver: {umbral: control}}: de qué control del catálogo sale cada umbral */
    public static function fuentes(): array
    {
        $r = []; foreach (json_decode((string) (self::est()['fuentes'] ?? ''), true) ?: [] as $v => $f) $r[(int) $v] = $f;
        return $r;
    }

    // ------------------------------------------------------------------ playbook (editable, con versiones)

    /** Orden de presentación: site.yml, tasks, files, templates, lo demás */
    private static function orden(string $a): array
    {
        $g = $a === 'site.yml' ? 0 : (str_starts_with($a, 'tasks/') ? 1 : (str_starts_with($a, 'files/') ? 2 : (str_starts_with($a, 'templates/') ? 3 : 4)));
        return [$g, $a];
    }

    /** archivo => fila vigente (la de id mayor) del estándar en uso */
    public static function vigentes(): array
    {
        $r = [];
        foreach (DB::all('SELECT p.* FROM csd_playbook p JOIN (SELECT archivo, MAX(id) id FROM csd_playbook WHERE estandar_id = ? GROUP BY archivo) u ON u.id = p.id', [self::eid()]) as $f) $r[$f['archivo']] = $f;
        uksort($r, fn($a, $b) => self::orden($a) <=> self::orden($b));
        return $r;
    }

    /** Número de versión del playbook completo (el último guardado de cualquier archivo) */
    public static function versionPlaybook(): int { return (int) DB::val('SELECT MAX(id) FROM csd_playbook WHERE estandar_id = ?', [self::eid()]); }

    /**
     * Revisa un archivo antes de guardarlo: YAML con ansible-playbook --syntax-check del árbol completo,
     * Python con py_compile, plantilla Jinja con el parser de jinja2. Devuelve null si está bien o el error.
     */
    public static function revisar(string $archivo, string $contenido): ?string
    {
        $dir = self::materializar([$archivo => $contenido]);
        try {
            if (str_ends_with($archivo, '.py')) [$rc, $out] = self::correr(['python3', '-m', 'py_compile', "$dir/$archivo"]);
            elseif (str_ends_with($archivo, '.j2')) [$rc, $out] = self::correr([dirname(self::ansiblePlaybook()) . '/python', '-c',
                'import sys,jinja2; jinja2.Environment(extensions=["jinja2.ext.do","jinja2.ext.loopcontrols"]).parse(open(sys.argv[1]).read())', "$dir/$archivo"]);
            else [$rc, $out] = self::correr([self::ansiblePlaybook(), '--syntax-check', '-i', 'localhost,', "$dir/site.yml"], self::envBase());
            return $rc === 0 ? null : mb_substr(trim(preg_replace('/\n{3,}/', "\n\n", str_replace("$dir/", '', $out))), 0, 1500);
        } finally { self::borrarDir($dir); }
    }

    /** Revisa un juego completo de playbooks (archivo => contenido), p. ej. el de un zip a importar. null si está bien. */
    public static function revisarArbol(array $arch): ?string
    {
        $dir = BASE_PATH . '/storage/csd/pb_' . bin2hex(random_bytes(5));
        try {
            foreach ($arch as $a => $txt) { @mkdir(dirname("$dir/$a"), 0700, true); file_put_contents("$dir/$a", $txt); }
            file_put_contents("$dir/csd_agreed.json", '[]');
            $err = [];
            foreach ($arch as $a => $_) {
                if (str_ends_with($a, '.py')) [$rc, $out] = self::correr(['python3', '-m', 'py_compile', "$dir/$a"]);
                elseif (str_ends_with($a, '.j2')) [$rc, $out] = self::correr([dirname(self::ansiblePlaybook()) . '/python', '-c',
                    'import sys,jinja2; jinja2.Environment(extensions=["jinja2.ext.do","jinja2.ext.loopcontrols"]).parse(open(sys.argv[1]).read())', "$dir/$a"]);
                elseif (str_ends_with($a, '.json')) { $rc = json_decode($arch[$a]) === null && trim($arch[$a]) !== 'null' ? 1 : 0; $out = "$a no es JSON válido"; }
                else continue;
                if ($rc !== 0) $err[] = "$a: " . mb_substr(trim(str_replace("$dir/", '', $out)), 0, 400);
            }
            [$rc, $out] = self::correr([self::ansiblePlaybook(), '--syntax-check', '-i', 'localhost,', "$dir/site.yml"], self::envBase());
            if ($rc !== 0) $err[] = mb_substr(trim(preg_replace('/\n{3,}/', "\n\n", str_replace("$dir/", '', $out))), 0, 1500);
            return $err ? implode("\n", $err) : null;
        } finally { self::borrarDir($dir); }
    }

    public static function guardar(string $archivo, string $contenido, string $nota): int
    {
        if (!isset(self::vigentes()[$archivo])) throw new \InvalidArgumentException('Ese archivo no es parte del playbook.');
        $contenido = str_replace("\r\n", "\n", $contenido);
        if ($contenido === self::vigentes()[$archivo]['contenido']) throw new \InvalidArgumentException('No hay cambios que guardar.');
        if ($e = self::revisar($archivo, $contenido)) throw new \InvalidArgumentException("No se guardó: la revisión de sintaxis falló.\n$e");
        $u = Auth::usuario();
        $id = DB::insert('csd_playbook', ['estandar_id' => self::eid(), 'archivo' => $archivo, 'contenido' => $contenido, 'nota' => $nota ?: null, 'autor' => $u['usuario'] ?? null]);
        Auth::evento('csd_playbook_editado', self::est()['nombre'] . ": $archivo (versión $id)" . ($nota ? ": $nota" : ''));
        return $id;
    }

    /** Regresa un archivo a una versión anterior (queda como versión nueva, no se borra la historia) */
    public static function restaurar(int $version): int
    {
        $v = DB::one('SELECT * FROM csd_playbook WHERE id = ? AND estandar_id = ?', [$version, self::eid()]);
        if (!$v) throw new \InvalidArgumentException('Esa versión no existe.');
        return self::guardar($v['archivo'], $v['contenido'], "Regresa a la versión {$v['id']}");
    }

    /** Escribe el playbook vigente (con reemplazos opcionales) + csd_agreed.json en un directorio nuevo */
    public static function materializar(array $reemplazos = []): string
    {
        $dir = BASE_PATH . '/storage/csd/pb_' . bin2hex(random_bytes(5));
        foreach (array_merge(array_map(fn($f) => $f['contenido'], self::vigentes()), $reemplazos) as $a => $txt) {
            @mkdir(dirname("$dir/$a"), 0700, true);
            file_put_contents("$dir/$a", $txt);
        }
        file_put_contents("$dir/csd_agreed.json", json_encode(self::acordado(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $dir;
    }

    // ------------------------------------------------------------------ catálogo → csd_agreed.json

    private static function n(?string $s): string { return trim(preg_replace('/\s+/u', ' ', (string) $s)); }

    /**
     * Controles tipo S de RHEL 7/8/9/10 del catálogo vigente, con el formato de csd_agreed.json de v5.
     * Corrige el «Agreed to Value» recorrido de las opciones de montaje (el Excel de RHEL 8 trae el texto del control siguiente):
     * si el acordado habla de otra partición que el parámetro, se usa «Recommended» (igual que tools/build_csd_agreed.py de v5).
     */
    public static function acordado(): array
    {
        $out = [];
        foreach (self::versiones() as $ver) {
            foreach (DB::all("SELECT * FROM csd_catalogo WHERE estandar_id = ? AND os = ? AND tipo = 'S' ORDER BY id", [self::eid(), "RHEL$ver"]) as $c) {
                $rec = self::n($c['recomendado']); $agr = self::n($c['acordado']); $nota = '';
                if (self::recorrido($c)) { $nota = 'Agreed recorrido en el documento; se usa Recommended'; $agr = $rec; }
                $out[] = ['ver' => $ver, 'id' => self::n($c['section_id']), 'heading' => self::n($c['heading']), 'param' => self::n($c['parametro']),
                    'recommended' => $rec, 'agreed' => $agr, 'na' => (bool) preg_match('/^N\/?A\b/i', $agr), 'nota' => $nota,
                    'doc' => self::est()['nombre'] . " RHEL $ver " . $c['version']];
            }
        }
        return $out;
    }

    /**
     * ¿La fila del Excel trae el «Agreed» de otro control? Pasa en las opciones de montaje (nodev/nosuid/noexec + partición):
     * si el acordado no menciona la misma opción y partición que el parámetro, pero «Recommended» sí, el acordado está recorrido.
     */
    public static function recorrido(array $c): bool
    {
        $part = '#(?<![\w/])/(?:var/log/audit|var/log|var/tmp|dev/shm|tmp|home|var)(?![\w/])#';
        $tiene = function (string $t, string $op, string $pa) use ($part): bool {
            if (!preg_match("/\b$op\b/i", $t) || !preg_match_all($part, $t, $m)) return false;
            return in_array($pa, $m[0], true);
        };
        if (!preg_match('/\b(nodev|nosuid|noexec)\b/i', (string) $c['parametro'], $o) || !preg_match($part, (string) $c['parametro'], $p)) return false;
        [$op, $pa] = [strtolower($o[1]), $p[0]];
        return !$tiene((string) $c['acordado'], $op, $pa) && $tiene((string) $c['recomendado'], $op, $pa);
    }

    // ------------------------------------------------------------------ parámetros (umbrales) desde el catálogo

    /** Valores de v5 (site.yml original) para lo que el Excel no trae */
    private static function defectoV5(): array
    {
        return [10 => ['pass_max' => 90, 'pass_max_user' => 90, 'inactive_max' => 90, 'selinux_modos' => ['Enforcing', 'Permissive'], 'ssh_loglevel' => ['info'], 'ssh_maxauth' => 4, 'ssh_grace' => 60, 'ssh_countmax' => 3, 'hash' => ['sha512', 'yescrypt', 'sha256']],
                9 => ['pass_max' => 90, 'pass_max_user' => 90, 'inactive_max' => 90, 'selinux_modos' => ['Enforcing', 'Permissive'], 'ssh_loglevel' => ['info'], 'ssh_maxauth' => 4, 'ssh_grace' => 60, 'ssh_countmax' => 3, 'hash' => ['sha512', 'yescrypt', 'sha256']],
                8 => ['pass_max' => 365, 'pass_max_user' => 365, 'inactive_max' => 30, 'selinux_modos' => ['Enforcing'], 'ssh_loglevel' => ['info', 'error'], 'ssh_maxauth' => 3, 'ssh_grace' => 180, 'ssh_countmax' => 5, 'hash' => ['sha512', 'yescrypt']],
                7 => ['pass_max' => 365, 'pass_max_user' => 90, 'inactive_max' => 30, 'selinux_modos' => ['Enforcing'], 'ssh_loglevel' => ['verbose', 'info'], 'ssh_maxauth' => 4, 'ssh_grace' => 60, 'ssh_countmax' => 3, 'hash' => ['sha512', 'yescrypt']]];
    }

    /** Saca el valor del texto acordado. null = el texto no lo dice claro (se queda el anterior) */
    public static function extraer(string $clave, string $t): mixed
    {
        $t = self::n($t);
        $num = fn(string $rx) => preg_match_all($rx, $t, $m) ? array_map('intval', $m[1]) : [];
        return match ($clave) {
            'pass_max' => ($x = $num('/PASS_MAX_DAYS\s*(\d+)/i')) ? max($x) : (($x = $num('/(\d+)\s*(?:days?|d[ií]as?)\b/iu')) ? $x[0] : null),
            'pass_max_user' => ($x = $num('/must be (\d+)/i')) ? $x[0] : null,
            'inactive_max' => ($x = $num('/(\d+)\s*days/i')) ? $x[0] : null,
            'ssh_maxauth' => ($x = $num('/MaxAuthTries\D{0,20}?(\d+)/i')) ? $x[0] : null,
            'ssh_countmax' => ($x = $num('/ClientAliveCountMax\D{0,20}?(\d+)/i')) ? $x[0] : null,
            'ssh_grace' => ($x = $num('/between\D{0,4}\d+\D{1,12}?(\d+)\D{0,4}seconds/i')) ? $x[0] : (($x = $num('/(\d+)\s*minut/i')) ? $x[0] * 60
                : (($x = $num('/LoginGraceTime\D{0,20}?(\d+)/i')) ? $x[0] : null)),
            'ssh_loglevel' => ($x = array_values(array_filter(['verbose', 'info', 'error'], fn($l) => preg_match("/\b$l\b/i", $t)))) ? $x : null,
            'selinux_modos' => ($x = array_values(array_filter(['Enforcing', 'Permissive'], fn($l) => preg_match("/\b$l\b/i", $t)))) ? $x : null,
            'hash' => array_values(array_unique(['sha512', 'yescrypt', ...(preg_match('/sha-?256/i', $t) ? ['sha256'] : [])])),
            default => null,
        };
    }

    /**
     * Recalcula los umbrales con el catálogo vigente. Los fijados a mano no se tocan.
     * @return array lista de cambios [ver, clave, antes, después, control]
     */
    public static function sincronizarParametros(): array
    {
        $def = self::defectoV5(); $cambios = []; $ahora = date('Y-m-d H:i:s');
        $fuentes = self::fuentes(); $e = self::eid();
        foreach (self::versiones() as $ver) {
            $vals = [];
            foreach (self::PARAMS as $k => $_) {
                $act = DB::one('SELECT * FROM csd_parametros WHERE estandar_id = ? AND ver = ? AND clave = ?', [$e, $ver, $k]);
                if ($act && $act['origen'] === 'manual') { $vals[$k] = json_decode($act['valor'], true); continue; }
                $src = $fuentes[$ver][$k] ?? null; $val = null; $texto = null; $origen = 'v5';
                if ($src && str_starts_with($src, '=')) { $val = $vals[substr($src, 1)] ?? null; $origen = 'catalogo'; $src = $fuentes[$ver][substr($src, 1)] ?? null; }
                elseif ($src && ($c = DB::one("SELECT acordado, recomendado, validar FROM csd_catalogo WHERE estandar_id = ? AND os = ? AND section_id = ? AND tipo = 'S'", [$e, "RHEL$ver", $src]))) {
                    // El valor acordado manda; si no trae el número (p. ej. «Sshd LoginGraceTime is configured»), se busca en Recommended y luego en la guía de validación
                    foreach (['acordado' => '', 'recomendado' => 'Recommended: ', 'validar' => 'Guía de validación: '] as $col => $pre) {
                        $t = self::n($c[$col]); if ($t === '') continue;
                        if (($val = self::extraer($k, $t)) !== null) { $texto = $pre . mb_substr($t, 0, 300); break; }
                    }
                    $texto ??= self::n($c['acordado']); $origen = $val === null ? 'v5' : 'catalogo';
                }
                $val ??= $def[$ver][$k] ?? $def[9][$k];   // el texto no lo dice claro: valor de v5
                $vals[$k] = $val;
                $nuevo = json_encode($val);
                if (!$act) DB::insert('csd_parametros', ['estandar_id' => $e, 'ver' => $ver, 'clave' => $k, 'valor' => $nuevo, 'section_id' => $src, 'origen' => $origen, 'texto' => $texto, 'actualizado_en' => $ahora, 'actualizado_por' => 'catálogo']);
                elseif ($act['valor'] !== $nuevo || $act['texto'] !== $texto || $act['origen'] !== $origen) {
                    if ($act['valor'] !== $nuevo) $cambios[] = [$ver, $k, $act['valor'], $nuevo, $src];
                    DB::run('UPDATE csd_parametros SET valor = ?, section_id = ?, origen = ?, texto = ?, actualizado_en = ?, actualizado_por = ? WHERE id = ?',
                        [$nuevo, $src, $origen, $texto, $ahora, 'catálogo', $act['id']]);
                }
            }
        }
        if ($cambios) Auth::evento('csd_parametros', self::est()['nombre'] . ': cambiaron con el catálogo: ' . implode('; ', array_map(fn($c) => "RHEL{$c[0]} {$c[1]} {$c[2]} → {$c[3]}", $cambios)));
        return $cambios;
    }

    public static function fijarParametro(int $ver, string $clave, ?string $valor): void
    {
        if (!isset(self::PARAMS[$clave]) || !in_array($ver, self::versiones(), true)) throw new \InvalidArgumentException('Parámetro no válido.');
        if ($valor === null || trim($valor) === '') {   // volver a lo que diga el catálogo
            DB::run("UPDATE csd_parametros SET origen = 'v5' WHERE estandar_id = ? AND ver = ? AND clave = ?", [self::eid(), $ver, $clave]);
            self::sincronizarParametros(); Auth::evento('csd_parametro', "RHEL$ver $clave vuelve al catálogo"); return;
        }
        $v = self::PARAMS[$clave][1] === 'num' ? (ctype_digit(trim($valor)) ? (int) $valor : throw new \InvalidArgumentException('Debe ser un número entero.'))
                                               : array_values(array_filter(array_map('trim', preg_split('/[,\s]+/', $valor))));
        $u = Auth::usuario();
        DB::run("UPDATE csd_parametros SET valor = ?, origen = 'manual', actualizado_en = ?, actualizado_por = ? WHERE estandar_id = ? AND ver = ? AND clave = ?",
            [json_encode($v), date('Y-m-d H:i:s'), $u['usuario'] ?? null, self::eid(), $ver, $clave]);
        Auth::evento('csd_parametro', "RHEL$ver $clave fijado a mano: " . json_encode($v));
    }

    /** csd_acordado para el playbook: {9: {...}, 8: {...}, 7: {...}} */
    public static function parametros(): array
    {
        if (self::est()['motor'] !== 'playbook') return [];
        if (!DB::val('SELECT COUNT(*) FROM csd_parametros WHERE estandar_id = ?', [self::eid()])) self::sincronizarParametros();
        $r = [];
        foreach (DB::all('SELECT ver, clave, valor FROM csd_parametros WHERE estandar_id = ?', [self::eid()]) as $p) $r[(int) $p['ver']][$p['clave']] = json_decode($p['valor'], true);
        return $r;
    }

    // ------------------------------------------------------------------ cobertura

    /**
     * Por versión: control => automatico | na | manual, según el mapeo de csd_normalize.py vigente.
     * @return array{ver:array<int,array{total:int,auto:int,na:int,manual:int,controles:array}>, error:?string}
     */
    public static function cobertura(): array
    {
        $dir = self::materializar();
        try {
            [$rc, $out] = self::correr(['python3', '-I', BASE_PATH . '/bin/csd_cobertura.py', "$dir/files/csd_normalize.py"]);
            $ids = $rc === 0 ? json_decode($out, true) : null;
        } finally { self::borrarDir($dir); }
        if (!is_array($ids)) return ['ver' => [], 'error' => 'No se pudo leer el mapeo de csd_normalize.py: ' . mb_substr($out, 0, 300)];
        $r = [];
        foreach (self::acordado() as $c) {
            $v = $c['ver']; $r[$v] ??= ['total' => 0, 'auto' => 0, 'na' => 0, 'manual' => 0, 'recorridos' => 0, 'controles' => []];
            $e = $c['na'] ? 'na' : (in_array($c['id'], $ids[(string) $v] ?? [], true) ? 'auto' : 'manual');
            $r[$v]['total']++; $r[$v][$e]++; if ($c['nota']) $r[$v]['recorridos']++;
            $r[$v]['controles'][] = $c + ['cobertura' => $e];
        }
        return ['ver' => $r, 'error' => null];
    }

    // ------------------------------------------------------------------ medición

    /** Servidores que se pueden medir: Linux RHEL con credencial que ya entró */
    public static function medibles(int $cuenta): array
    {
        $r = []; $ctxAmb = Ambientes::contexto($cuenta); $e = self::$est ? self::eid() : 0;
        foreach (DB::all("SELECT s.*, v.datacenter, v.cluster, v.vcenter_id, v.nombre vm, v.power vm_power, v.desaparecida_en vm_fuera, v.marca vm_marca, g.estado g_estado, g.id g_id, g.nombre g_nombre, g.proyecto g_proyecto, g.zona g_zona, g.ambiente g_ambiente, g.conexion_id g_con,
                    cr.nombre cred, cr.activo cred_activa,
                    (SELECT m.pct FROM csd_mediciones m WHERE m.servidor_id = s.id AND m.estandar_id = $e AND m.estado = 'ok' ORDER BY m.id DESC LIMIT 1) ult_pct,
                    (SELECT m.fecha FROM csd_mediciones m WHERE m.servidor_id = s.id AND m.estandar_id = $e ORDER BY m.id DESC LIMIT 1) ult_fecha
                    FROM servidores s LEFT JOIN vm_vmware v ON v.id = s.vm_id LEFT JOIN vm_gcp g ON g.servidor_id = s.id AND g.desaparecida_en IS NULL
                    LEFT JOIN credenciales cr ON cr.id = s.credencial_id
                    WHERE s.cuenta_id = ? AND s.ultima_recoleccion IS NOT NULL ORDER BY s.hostname COLLATE NOCASE", [$cuenta]) as $s) {
            $s['ver'] = preg_match('/release (\d+)/i', (string) $s['so'], $m) && preg_match('/red hat|rhel|centos|rocky|alma|oracle linux/i', (string) $s['so']) ? (int) $m[1] : null;
            $s['sitio_ef'] = Plataforma::sitio($s['datacenter'], $s['sitio'], $s['g_id'] ? 'GCP' : 'VMware');
            // Ambiente (Administración → Ambientes): «protegido» = producción, pide autorización
            $s['amb'] = Ambientes::resolver($s, $ctxAmb);
            $s['prod'] = $s['amb']['protegido'];
            $s['motivo'] = match (true) {
                // Clasificada a mano como appliance o template (Servidores / Sin acceso): no se toca
                !empty($s['vm_marca']) => 'Clasificada como ' . strtolower(Marcas::CLASES[$s['vm_marca']][0] ?? $s['vm_marca']),
                // Apagada según VMware o GCP: no se intenta (Ansible no llegaría y quedaría como error)
                $s['g_id'] && in_array($s['g_estado'], ['TERMINATED', 'STOPPED', 'SUSPENDED'], true) => 'Apagada en GCP',
                !$s['g_id'] && $s['vm_id'] && $s['vm'] && !$s['vm_fuera'] && $s['vm_power'] !== 'poweredOn' => 'Apagada en VMware',
                !$s['ver'] => 'SO no soportado (' . ($s['so'] ?: 'desconocido') . ')',
                $s['ver'] < 7 => 'RHEL ' . $s['ver'] . ': no soportado',
                self::$est && !in_array($s['ver'], self::versiones(), true) => 'RHEL ' . $s['ver'] . ': ' . self::est()['nombre'] . ' no lo cubre',
                default => null,
            };
            $s['sin_cred'] = !$s['credencial_id'] || !$s['cred'];
            // sudo «ALL salvo shells» (muy común en cuentas de operación): Ansible eleva con /bin/sh, así que con esa credencial no se puede medir
            $s['sudo_sin_shell'] = str_starts_with((string) $s['ultimo_error'], 'sudo no permite ejecutar un shell');
            $r[] = $s;
        }
        return $r;
    }

    /** Ejecuta la medición de una corrida. Escribe el progreso por servidor en storage/corridas/<id>.prog */
    public static function medir(int $corrida, int $cuenta, array $ids, bool $prod, callable $log, ?int $credForzada = null, ?int $estandar = null, bool $permisosFondo = false): string
    {
        if ($e = Recoleccion::disponible()) throw new \RuntimeException($e);
        $est = self::usar($estandar ?: Estandar::defecto($cuenta)['id']);
        $log("Estándar: {$est['nombre']}" . ($est['motor'] === 'openscap' ? ' (OpenSCAP, perfil ' . $est['perfil'] . ')' : ''));
        [$sel, $saltados] = self::seleccionar($cuenta, $ids, $prod, $credForzada);
        foreach ($saltados as $x) $log("  · se salta $x");
        if (!$sel) return 'CSD: ningún servidor para medir' . ($saltados ? ' (' . count($saltados) . ' saltados)' : '');

        if ($est['motor'] === 'openscap') return Oscap::medir($corrida, $cuenta, $sel, $saltados, $log, $credForzada);
        $pbVer = self::versionPlaybook(); $params = self::parametros();
        if (!$pbVer) throw new \RuntimeException("{$est['nombre']} no tiene playbooks cargados: vuelve a importar su zip.");
        $dir = BASE_PATH . "/storage/corridas/{$corrida}_csd"; @mkdir("$dir/rep", 0700, true);
        $pb = self::materializar();
        $tareas = self::contarTareas($pb);
        $log('CSD: ' . count($sel) . " servidor(es), playbook versión $pbVer ($tareas tareas por servidor), catálogo " . implode(', ', array_map(fn($v) => "RHEL$v " . (DB::val("SELECT MAX(version) FROM csd_catalogo WHERE estandar_id = ? AND os = ?", [self::eid(), "RHEL$v"]) ?? '—'), self::versiones())));
        $hostsProg = []; foreach ($sel as $id => $s) $hostsProg["s$id"] = ['id' => $id, 'nombre' => $s['hostname'], 'ip' => $s['g_id'] ? "IAP {$s['g_nombre']}" : $s['ip_acceso']];
        $escribir = function (string $fase) use ($corrida, $hostsProg, $tareas, $dir) {
            Progreso::escribir($corrida, ['tipo' => 'csd', 'fase' => $fase, 'tareas' => $tareas, 'hosts' => $hostsProg, 'archivo' => "$dir/prog.tsv", 'total' => count($hostsProg)]);
        };
        $escribir('Conectando…');
        $acu = []; foreach ($params as $v => $x) $acu[] = (int) $v . ': ' . json_encode($x, JSON_UNESCAPED_UNICODE);
        // YAML (flow) con llaves numéricas: v5 hace csd_acordado[rhel_ver | int] y en JSON las llaves serían texto
        // Permisos en segundo plano: la búsqueda de archivos se corta pronto aquí y la terminan CsdPermisos en una corrida aparte
        $fondo = $permisosFondo ? ', "csd_find_timeout": ' . CsdPermisos::limiteRapido() : '';
        if ($permisosFondo) $log('Permisos de archivos: búsqueda rápida (' . CsdPermisos::limiteRapido() . ' s); donde no termine sigue en segundo plano');
        $extra = '{"csd_acordado": {' . implode(', ', $acu) . '}, "report_dir": ' . json_encode("$dir/rep") . ', "generar_xlsx": false' . $fondo . '}' . "\n";
        $ok = 0;
        try {
            $fallos = self::ejecutarAnsible($sel, $cuenta, $credForzada, "$pb/site.yml", $pb, $dir, $extra, $log, $escribir);
            $escribir('Evaluando contra el catálogo…');
            foreach ($sel as $id => $s) {
                $base = glob("$dir/rep/s{$id}_rhel*_csd_report.json")[0] ?? null;
                if ($base && is_file($res = str_replace('.json', '_resumen.json', $base))) {
                    $mid = self::guardarMedicion($cuenta, $corrida, $s, $base, $res, str_replace('.json', '_crudo.json', $base), $pbVer, $params);
                    if (is_file($html = str_replace('.json', '.html', $base))) { @mkdir(BASE_PATH . '/storage/csd/reportes', 0700, true); rename($html, BASE_PATH . "/storage/csd/reportes/$mid.html"); }
                    $ok++;
                    $m = DB::one('SELECT pct, pass, evaluables FROM csd_mediciones WHERE id = ?', [$mid]);
                    $log("  ✔ {$s['hostname']}: {$m['pct']} % ({$m['pass']} de {$m['evaluables']} controles)");
                } else {
                    $msg = $fallos[$id] ?? 'No generó resultados (revisa el log de Ansible)';
                    DB::insert('csd_mediciones', ['estandar_id' => self::eid(), 'cuenta_id' => $cuenta, 'corrida_id' => $corrida, 'servidor_id' => $id, 'host' => $s['hostname'], 'ip' => $s['ip_acceso'],
                        'so' => $s['so'], 'ver' => $s['ver'], 'estado' => 'error', 'error' => mb_substr($msg, 0, 1000), 'playbook_version' => $pbVer]);
                    $log("  ✖ {$s['hostname']}: " . mb_substr($msg, 0, 300));
                }
            }
        } finally {
            self::borrarDir($pb);
            // El log de Ansible se queda junto a la corrida (sin contraseñas: no se usa -v); el resto se borra
            @rename("$dir/ansible.out", BASE_PATH . "/storage/corridas/{$corrida}_ansible.log");
            self::borrarDir($dir);
        }
        $fondoTxt = '';
        if ($permisosFondo && $ok && ($pend = CsdPermisos::pendientes($cuenta, array_keys($sel)))) {
            $nombres = implode(', ', array_map(fn($i) => $sel[$i]['hostname'], array_keys($pend)));
            try {
                $bg = CsdPermisos::lanzar($cuenta, array_keys($pend), $prod, $credForzada, (int) $est['id']);
                $log('Permisos de archivos sin terminar en ' . count($pend) . " servidor(es) ($nombres): siguen en segundo plano en la corrida #$bg");
                $fondoTxt = ', ' . count($pend) . " con permisos en segundo plano (#$bg)";
            } catch (\RuntimeException $e) { $log('⚠ No se pudo lanzar la revisión de permisos en segundo plano: ' . $e->getMessage() . " · pendientes: $nombres"); }
        }
        return "CSD: $ok de " . count($sel) . ' servidor(es) medidos' . (count($sel) - $ok ? ', ' . (count($sel) - $ok) . ' con error' : '') . ($saltados ? ', ' . count($saltados) . ' saltados' : '') . $fondoTxt;
    }

    /** Servidores que sí se pueden medir entre $ids y los que se saltan con su motivo (apagados, prod sin autorización, sin credencial…) */
    public static function seleccionar(int $cuenta, array $ids, bool $prod, ?int $credForzada): array
    {
        $todos = array_column(self::medibles($cuenta), null, 'id');
        $sel = []; $saltados = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $s = $todos[$id] ?? null;
            if (!$s) continue;
            if ($s['motivo']) { $saltados[] = "{$s['hostname']}: {$s['motivo']}"; continue; }
            if ($s['prod'] && !$prod) { $saltados[] = "{$s['hostname']}: producción sin autorización"; continue; }
            if (!$credForzada && $s['sin_cred']) { $saltados[] = "{$s['hostname']}: ninguna credencial ha entrado; escoge una al medir"; continue; }
            if ((!$credForzada || $credForzada === (int) $s['credencial_id']) && $s['sudo_sin_shell']) { $saltados[] = "{$s['hostname']}: el sudo de «{$s['cred']}» no permite shell y Ansible lo necesita; escoge una credencial con root real"; continue; }
            $sel[$id] = $s;
        }
        return [$sel, $saltados];
    }

    /**
     * Corre un playbook sobre los servidores elegidos: un ansible-playbook por credencial (cada una con su usuario, sudo y bastión);
     * GCP entra por su túnel IAP. Lo usan el CSD y OpenSCAP. Devuelve [servidor_id => motivo] de los que fallaron.
     */
    public static function ejecutarAnsible(array $sel, int $cuenta, ?int $credForzada, string $playbook, string $cwd, string $dir, string $extra, callable $log, callable $escribir, bool $sudo = true): array
    {
        // Un ansible-playbook por credencial (cada una tiene su usuario, sudo y bastión). GCP entra por su túnel IAP.
        // Credencial: la que escogió el usuario al medir o, si no, la que ya entró a cada servidor
        if ($credForzada) { $cf = DB::one('SELECT nombre, usuario FROM credenciales WHERE id = ? AND cuenta_id = ?', [$credForzada, $cuenta]); $log("Credencial escogida para todos: «{$cf['nombre']}» ({$cf['usuario']})"); }
        $grupos = []; foreach ($sel as $id => $s) $grupos[$credForzada ?: (int) $s['credencial_id']][$id] = $s;
        $fallos = [];
        $sesiones = [];
        try {
            foreach ($grupos as $credId => $lista) {
                $c = DB::one('SELECT * FROM credenciales WHERE id = ? AND cuenta_id = ?', [$credId, $cuenta]);
                if (!$c || ($falta = Recoleccion::incompleta($c))) { foreach ($lista as $id => $s) $fallos[$id] = $falta ?? 'La credencial ya no existe.'; continue; }
                if ($sudo && $c['become'] === 'ninguno') { foreach ($lista as $id => $s) $fallos[$id] = "«{$c['nombre']}» no tiene sudo: el CSD necesita leer archivos de root."; continue; }
                $cx = new Conexion();
                [$vars, $env] = Recoleccion::conexionAnsible($c + ['_forks' => (int) Config::get('csd_forks', 10)], $cx, [
                    'ANSIBLE_CALLBACKS_ENABLED' => 'atalaya,atalaya_csd', 'ATALAYA_RESULTADO' => "$dir/res_$credId.json", 'ATALAYA_CSD_PROG' => "$dir/prog.tsv",
                    'ANSIBLE_TASK_TIMEOUT' => (string) Config::get('csd_timeout_tarea', 900), 'ANSIBLE_GATHERING' => 'implicit',
                    // Espera del prompt de sudo (Ansible usa ANSIBLE_TIMEOUT + 2): con 15 s, un sudo lento (sssd/LDAP) en UNA de las 276 tareas
                    // tiraba toda la medición del servidor. El ConnectTimeout de ssh sigue en timeout_ssh, así que un host caído falla igual de rápido.
                    'ANSIBLE_TIMEOUT' => (string) Config::get('csd_timeout_sudo', 60)]);
                $hosts = [];
                foreach ($lista as $id => $s) {
                    $h = ['ansible_host' => $s['ip_acceso']];
                    if ($s['g_id']) {
                        $con = DB::one('SELECT * FROM gcp_conexiones WHERE id = ?', [$s['g_con']]);
                        if (!isset($sesiones[$con['id']])) { [$genv, $limpiar, $err] = GcloudSesion::abrir($con); if ($err) { $fallos[$id] = $err; continue; } $sesiones[$con['id']] = [$genv, $limpiar]; }
                        $h = ['ansible_host' => $s['g_nombre'], 'ansible_ssh_common_args' => preg_replace('/ -o Proxy(Jump|Command)=.*$/', '', $vars['ansible_ssh_common_args'])
                            . ' -o NumberOfPasswordPrompts=1 -o ProxyCommand="' . str_replace('"', '', GcloudSesion::prefijo($sesiones[$con['id']][0]) . Gcp::gcloud()
                            . " compute start-iap-tunnel {$s['g_nombre']} 22 --listen-on-stdin --project {$s['g_proyecto']} --zone {$s['g_zona']} --verbosity=warning") . '"'];
                    }
                    $hosts["s$id"] = $h;
                }
                if (!$hosts) continue;
                // ansible-core 2.16 (el último que habla con el Python de RHEL 7/8) no tiene el mecanismo «ssh_askpass»: la contraseña
                // va por sshpass (en .venv-csd/bin, lo deja bin/instalar_ansible.sh), con un solo intento por servidor (faillock).
                unset($vars['ansible_ssh_password_mechanism']);
                $env['PATH'] = dirname(self::ansiblePlaybook()) . ':' . ($env['PATH'] ?? getenv('PATH') ?: '/usr/bin:/bin');
                $vars['ansible_ssh_common_args'] .= ' -o NumberOfPasswordPrompts=1';
                foreach ($hosts as &$hh) if (isset($hh['ansible_ssh_common_args']) && !str_contains($hh['ansible_ssh_common_args'], 'NumberOfPasswordPrompts')) $hh['ansible_ssh_common_args'] .= ' -o NumberOfPasswordPrompts=1'; unset($hh);
                // Ojo: nada de ansible_become en el inventario: como variable manda sobre el «become: false» de las tareas que v5 corre en Shikata
                $inv = "$dir/inv_$credId.json"; $old = umask(0077);
                file_put_contents($inv, Conexion::inventario(['all' => ['hosts' => $hosts, 'vars' => $vars]]));
                file_put_contents("$dir/extra.yml", $extra);
                umask($old);
                $log("Credencial «{$c['nombre']}» ({$c['usuario']}): " . count($hosts) . ' servidor(es)…');
                $escribir('Revisando controles…');
                $p = proc_open([self::ansiblePlaybook(), '-i', $inv, '-e', "@$dir/extra.yml", $playbook],
                    [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$dir/ansible.out", 'a'], 2 => ['file', "$dir/ansible.err", 'a']], $pipes, $cwd, $env);
                $rc = proc_close($p);
                @unlink($inv);
                $res = json_decode((string) @file_get_contents("$dir/res_$credId.json"), true) ?: [];
                if (!is_file("$dir/res_$credId.json") && $rc !== 0) {
                    $err = mb_substr(trim(preg_replace('/\s+/', ' ', (string) @file_get_contents("$dir/ansible.err"))), 0, 400);
                    foreach ($hosts as $h => $_) $fallos[(int) substr($h, 1)] = "Ansible no pudo ejecutarse (rc $rc): $err";
                    continue;
                }
                foreach ($hosts as $h => $_) if (isset($res[$h])) $fallos[(int) substr($h, 1)] = ($res[$h]['tipo'] === 'unreachable' ? 'Sin conexión o credencial rechazada: ' : 'Falló: ') . $res[$h]['msg'];
            }
        } finally { foreach ($sesiones as [, $limpiar]) $limpiar(); }
        return $fallos;
    }

    private static function guardarMedicion(int $cuenta, int $corrida, array $s, string $json, string $res, string $crudo, int $pbVer, array $params): int
    {
        $r = json_decode(file_get_contents($res), true);
        $id = DB::insert('csd_mediciones', ['estandar_id' => self::eid(), 'cuenta_id' => $cuenta, 'corrida_id' => $corrida, 'servidor_id' => $s['id'], 'host' => $s['hostname'], 'ip' => $s['ip_acceso'],
            'so' => $s['so'], 'ver' => $s['ver'], 'estado' => 'ok', 'playbook_version' => $pbVer, 'parametros' => json_encode($params[$r['ver']] ?? []),
            'crudo' => is_file($crudo) ? file_get_contents($crudo) : null]);
        self::cargarFilas($id, $r, json_decode(file_get_contents($json), true) ?: []);
        return $id;
    }

    public static function cargarFilas(int $mid, array $r, array $filas): void
    {
        DB::pdo()->beginTransaction();
        try {
            DB::run('DELETE FROM csd_resultados WHERE medicion_id = ?', [$mid]);
            $st = DB::pdo()->prepare('INSERT INTO csd_resultados (medicion_id, control_id, csd, estado, seccion, titulo, actual, esperado, acordado, remediacion) VALUES (?,?,?,?,?,?,?,?,?,?)');
            foreach ($filas as $f) $st->execute([$mid, $f['id'] ?? null, !empty($f['csd']) ? 1 : 0, $f['status'] ?? null, $f['section'] ?? null, $f['title'] ?? null,
                mb_substr((string) ($f['current'] ?? ''), 0, 2000), mb_substr((string) ($f['expected'] ?? ''), 0, 1000), mb_substr((string) ($f['agreed'] ?? ''), 0, 1000), mb_substr((string) ($f['remediation'] ?? ''), 0, 500)]);
            DB::run('UPDATE csd_mediciones SET pct = ?, pass = ?, fail = ?, na = ?, manual = ?, skip = ?, errores = ?, extra = ?, evaluables = ?, doc = ?, avisos = ?, provisional = ? WHERE id = ?',
                [$r['pct'], $r['pass'], $r['fail'], $r['na'], $r['manual'], $r['skip'], $r['error'], $r['extra'], $r['evaluables'], $r['doc'], json_encode($r['avisos'] ?? [], JSON_UNESCAPED_UNICODE), !empty($r['provisional']) ? 1 : 0, $mid]);
            DB::pdo()->commit();
        } catch (\Throwable $t) { DB::pdo()->rollBack(); throw $t; }
        self::calcular($mid);
    }

    // ------------------------------------------------------------------ Cálculo igual que la app anterior
    /**
     * Exclusiones vigentes para un servidor: [control => exclusión]. La del servidor manda sobre la de toda la flota.
     */
    public static function excluidos(int $cuenta, int $srv, ?int $estandar = null): array
    {
        return array_column(DB::all("SELECT x.*, s.hostname srv_hostname FROM csd_exclusiones x LEFT JOIN servidores s ON s.id = x.servidor_id
            WHERE x.cuenta_id = ? AND x.estandar_id = " . (int) ($estandar ?? self::eid()) . " AND (x.servidor_id IS NULL OR x.servidor_id = ?) AND (x.vigencia IS NULL OR x.vigencia >= date('now','localtime'))
            ORDER BY x.servidor_id IS NOT NULL, x.id", [$cuenta, $srv]), null, 'control');
    }

    /**
     * Un resultado por control del CSD, como el importador de la app anterior: NO_CUMPLE si alguna revisión falla; si no, NA si alguna
     * es MANUAL (el playbook no lo revisa); si no, CUMPLE si alguna cumple; si no, NA (N/A del cliente, no aplica, error).
     * @return array<string, array{resultado:string, manual:bool, sel:array, filas:array}>
     */
    public static function porControl(array $filas): array
    {
        $g = [];
        foreach ($filas as $f) if ($f['csd'] && $f['control_id'] !== null && $f['control_id'] !== '') $g[$f['control_id']][] = $f;
        $out = [];
        foreach ($g as $id => $fs) {
            $st = array_column($fs, 'estado');
            $r = in_array('FAIL', $st, true) ? 'FAIL' : (in_array('MANUAL', $st, true) ? 'MANUAL' : (in_array('PASS', $st, true) ? 'PASS' : 'N/A'));
            $sel = array_values(array_filter($fs, fn($f) => $f['estado'] === $r))[0] ?? $fs[0];
            $out[$id] = ['resultado' => ['FAIL' => 'NO_CUMPLE', 'PASS' => 'CUMPLE'][$r] ?? 'NA', 'manual' => $r === 'MANUAL', 'sel' => $sel, 'filas' => $fs];
        }
        return $out;
    }

    /** % = cumple / (cumple + no cumple + revisar); los excluidos y los N/A no cuentan. Igual que Evaluacion::recalcular de la app anterior. */
    public static function calcular(int $mid): void
    {
        $m = DB::one("SELECT id, cuenta_id, servidor_id, estandar_id FROM csd_mediciones WHERE id = ? AND estado = 'ok'", [$mid]);
        if (!$m) return;
        $exc = self::excluidos((int) $m['cuenta_id'], (int) $m['servidor_id'], (int) $m['estandar_id']);
        $c = ['CUMPLE' => 0, 'NO_CUMPLE' => 0, 'REVISAR' => 0, 'EXCLUIDO' => 0, 'NA' => 0]; $manual = 0;
        foreach (self::porControl(DB::all('SELECT control_id, csd, estado FROM csd_resultados WHERE medicion_id = ?', [$mid])) as $id => $x) {
            if (isset($exc[$id])) { $c['EXCLUIDO']++; continue; }
            $c[$x['resultado']]++; if ($x['manual']) $manual++;
        }
        $base = $c['CUMPLE'] + $c['NO_CUMPLE'] + $c['REVISAR'];
        DB::run('UPDATE csd_mediciones SET pct = ?, pass = ?, fail = ?, revisar = ?, excluidos = ?, na = ?, manual = ?, evaluables = ? WHERE id = ?',
            [$base ? round($c['CUMPLE'] * 100 / $base, 2) : null, $c['CUMPLE'], $c['NO_CUMPLE'], $c['REVISAR'], $c['EXCLUIDO'], $c['NA'], $manual, $base, $mid]);
    }

    /** Recalcula todas las mediciones de la cuenta (después de agregar o quitar una exclusión) */
    public static function recalcular(int $cuenta): int
    {
        $ids = array_column(DB::all("SELECT id FROM csd_mediciones WHERE cuenta_id = ? AND estandar_id = ? AND estado = 'ok'", [$cuenta, self::eid()]), 'id');
        DB::pdo()->beginTransaction();
        try { foreach ($ids as $id) self::calcular((int) $id); DB::pdo()->commit(); }
        catch (\Throwable $t) { DB::pdo()->rollBack(); throw $t; }
        return count($ids);
    }

    /**
     * Copia las exclusiones del CSD de la app anterior (inventario-servidores) a la cuenta. El servidor se busca por hostname;
     * si el hostname está repetido (clones), se usa también la IP. Las que ya existen no se duplican.
     * @return array{nuevas:int, repetidas:int, sin_servidor:string[]}
     */
    public static function importarExclusiones(int $cuenta, string $dbVieja, string $usuario): array
    {
        $v = new \PDO('sqlite:' . $dbVieja, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
        $rows = $v->query("SELECT x.*, s.hostname, s.ip FROM exclusiones x LEFT JOIN servidores s ON s.id = x.servidor_id WHERE x.marco = 'CSD'")->fetchAll();
        $srv = [];
        $porIp = [];
        foreach (DB::all('SELECT id, hostname, ip_acceso FROM servidores WHERE cuenta_id = ?', [$cuenta]) as $s) { $srv[strtoupper((string) $s['hostname'])][] = $s; $porIp[$s['ip_acceso']][] = $s; }
        $r = ['nuevas' => 0, 'repetidas' => 0, 'sin_servidor' => [], 'otro_estandar' => 0];
        // Solo las de controles que existen en el catálogo del estándar en uso (las de otro CSD no tienen sentido aquí)
        $cat = array_flip(array_column(DB::all('SELECT DISTINCT section_id FROM csd_catalogo WHERE estandar_id = ?', [self::eid()]), 'section_id'));
        DB::pdo()->beginTransaction();
        try {
            foreach ($rows as $x) {
                if (!isset($cat[$x['control']])) { $r['otro_estandar']++; continue; }
                $sid = null;
                if ($x['servidor_id'] !== null) {
                    $c = $srv[strtoupper((string) $x['hostname'])] ?? [];
                    if (count($c) > 1) $c = array_values(array_filter($c, fn($s) => $s['ip_acceso'] === $x['ip'])) ?: $c;
                    if (!$c && $x['ip'] && count($porIp[$x['ip']] ?? []) === 1) $c = $porIp[$x['ip']];   // nombre de VM distinto al del SO: por IP si es única
                    if (!$c) { $r['sin_servidor'][$x['hostname']] = $x['hostname'] . ($x['ip'] ? " ({$x['ip']})" : ''); continue; }
                    $sid = (int) $c[0]['id']; $x['hostname'] = $c[0]['hostname'];   // manda el de Shikata (VMware): si cambió nombre o IP, queda el nuevo
                }
                if (DB::val('SELECT id FROM csd_exclusiones WHERE cuenta_id = ? AND estandar_id = ? AND control = ? AND servidor_id IS ?', [$cuenta, self::eid(), $x['control'], $sid])) { $r['repetidas']++; continue; }
                DB::insert('csd_exclusiones', ['estandar_id' => self::eid(), 'cuenta_id' => $cuenta, 'control' => $x['control'], 'servidor_id' => $sid, 'hostname' => $x['hostname'], 'motivo' => $x['motivo'],
                    'aprobado_por' => $x['aprobado_por'], 'wo' => $x['wo'], 'vigencia' => $x['vigencia'], 'origen' => 'app anterior', 'creado_por' => $usuario,
                    'creado_en' => $x['creado_en']]);
                $r['nuevas']++;
            }
            DB::pdo()->commit();
        } catch (\Throwable $t) { DB::pdo()->rollBack(); throw $t; }
        $r['sin_servidor'] = array_values($r['sin_servidor']);
        return $r;
    }

    /**
     * Re-evalúa las últimas mediciones con el catálogo vigente SIN entrar a los servidores (csd_normalize.py sobre los resultados crudos).
     * Aplica controles nuevos o quitados, N/A del cliente y valor acordado. Un umbral nuevo (p. ej. PASS_MAX_DAYS) sí requiere volver a medir:
     * se avisa en las mediciones cuyos parámetros ya no coinciden.
     */
    public static function reevaluar(int $cuenta): array
    {
        if (self::est()['motor'] !== 'playbook') return [0, ['Solo recalcular aplica a los CSD con playbook; para ' . self::est()['nombre'] . ' usa «Volver a medir».']];
        $meds = DB::all("SELECT m.* FROM csd_mediciones m JOIN (SELECT servidor_id, MAX(id) id FROM csd_mediciones WHERE cuenta_id = ? AND estandar_id = ? AND estado = 'ok' GROUP BY servidor_id) u ON u.id = m.id WHERE m.crudo IS NOT NULL", [$cuenta, self::eid()]);
        $dir = self::materializar(); $n = 0; $errores = [];
        try {
            foreach ($meds as $m) {
                if ($e = self::renormalizar($m, $dir)) { $errores[] = "{$m['host']}: $e"; continue; }
                $n++;
            }
        } finally { self::borrarDir($dir); }
        Auth::evento('csd_reevaluar', self::est()['nombre'] . ": $n medición(es) re-evaluadas con el catálogo vigente" . ($errores ? '; errores: ' . implode('; ', $errores) : ''));
        return [$n, $errores];
    }

    /**
     * Vuelve a pasar el crudo de UNA medición por csd_normalize.py (catálogo y valores acordados vigentes) y recarga sus filas.
     * $dir = playbook ya materializado (materializar()). Devuelve null si salió bien o el error.
     */
    public static function renormalizar(array $m, string $dir): ?string
    {
        $ver = self::SUSTITUTA[(int) $m['ver']] ?? (int) $m['ver'];
        file_put_contents("$dir/crudo.json", $m['crudo']);
        $args = ['python3', "$dir/files/csd_normalize.py", '--raw', "$dir/crudo.json", '--csd', "$dir/csd_agreed.json", '--ver', (string) $ver, '--out', "$dir/out.json", '--resumen', "$dir/res.json"];
        if (str_contains((string) $m['avisos'], 'RPM')) $args[] = '--rpmdb-roto';
        if (isset(self::SUSTITUTA[(int) $m['ver']])) array_push($args, '--provisional', (string) $m['ver']);
        [$rc, $out] = self::correr($args);
        if ($rc !== 0) return mb_substr($out, 0, 200);
        self::cargarFilas((int) $m['id'], json_decode(file_get_contents("$dir/res.json"), true), json_decode(file_get_contents("$dir/out.json"), true) ?: []);
        DB::run('UPDATE csd_mediciones SET reevaluada_en = ? WHERE id = ?', [date('Y-m-d H:i:s'), $m['id']]);
        return null;
    }

    /** ¿La medición se hizo con umbrales distintos a los vigentes? (hay que volver a medir para que cuenten) */
    public static function umbralesViejos(array $m, array $vig): array
    {
        $usados = json_decode((string) $m['parametros'], true) ?: [];
        $ver = self::SUSTITUTA[(int) $m['ver']] ?? (int) $m['ver'];
        return array_keys(array_filter($vig[$ver] ?? [], fn($v, $k) => array_key_exists($k, $usados) && $usados[$k] !== $v, ARRAY_FILTER_USE_BOTH));
    }

    // ------------------------------------------------------------------ progreso

    /** Progreso por servidor: [nombre => [pct, tarea, estado]] leyendo la bitácora del callback atalaya_csd */
    public static function progreso(array $p): array
    {
        $por = []; $tot = max(1, (int) ($p['tareas'] ?? 1));
        if (!empty($p['archivo']) && is_file($p['archivo']))
            foreach (file($p['archivo'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
                [$h, $st, $t] = array_pad(explode("\t", $l, 3), 3, '');
                $por[$h] ??= ['n' => 0, 'tarea' => '', 'estado' => 'revisando'];
                $por[$h]['n']++; $por[$h]['tarea'] = $t;
                if ($st === 'unreachable') $por[$h]['estado'] = 'error';
                if ($st === 'fin') $por[$h]['estado'] = 'listo';
            }
        $r = [];
        foreach ($p['hosts'] ?? [] as $h => $x) {
            $e = $por[$h] ?? ['n' => 0, 'tarea' => '', 'estado' => 'en espera'];
            $r[] = ['id' => $x['id'], 'nombre' => $x['nombre'], 'ip' => $x['ip'], 'estado' => $e['estado'], 'tarea' => $e['tarea'],
                    'pct' => $e['estado'] === 'listo' || $e['estado'] === 'error' ? 100 : min(99, (int) floor($e['n'] * 100 / $tot))];
        }
        return $r;
    }

    // ------------------------------------------------------------------ utilidades

    /**
     * ansible-playbook para el CSD: ansible-core 2.16 en .venv-csd (habla con Python 2.7/3.6 de RHEL 7/8; el 2.20 de la
     * recolección ya no). La recolección no lo necesita porque usa raw. Se instala con bin/instalar_ansible.sh.
     */
    public static function ansiblePlaybook(): string
    {
        $f = Config::get('ansible_playbook_csd') ?: BASE_PATH . '/.venv-csd/bin/ansible-playbook';
        return is_file($f) ? $f : Config::get('ansible_playbook');
    }

    private static function contarTareas(string $pb): int
    {
        [$rc, $out] = self::correr([self::ansiblePlaybook(), '--list-tasks', '-i', 'localhost,', "$pb/site.yml"], self::envBase());
        return $rc === 0 ? max(1, preg_match_all('/^\s{6}\S.*TAGS:/m', $out)) : 400;
    }

    private static function envBase(): array
    {
        return ['ANSIBLE_CONFIG' => BASE_PATH . '/ansible/ansible.cfg', 'ANSIBLE_LOCAL_TEMP' => Conexion::tmp(), 'HOME' => getenv('HOME') ?: '/tmp',
                'PATH' => getenv('PATH'), 'ANSIBLE_NOCOLOR' => '1', 'ANSIBLE_DEPRECATION_WARNINGS' => 'False', 'ANSIBLE_LOCALHOST_WARNING' => 'False', 'ANSIBLE_INVENTORY_UNPARSED_WARNING' => 'False'];
    }

    /** @return array{0:int,1:string} [rc, salida+errores] */
    private static function correr(array $cmd, ?array $env = null): array
    {
        $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH, $env ?? ['PATH' => getenv('PATH'), 'HOME' => getenv('HOME') ?: '/tmp']);
        $o = stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        return [proc_close($p), trim($o . "\n" . $e)];
    }

    public static function borrarDir(string $d): void
    {
        if (!is_dir($d) || !str_starts_with(realpath($d), BASE_PATH . '/storage/')) return;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($d);
    }
}
