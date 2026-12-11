<?php
namespace App\Services;

use App\Core\{Auth, Database as DB};

/**
 * Escaneo de CVE por servidor.
 *  - El servidor solo entrega su SO, el kernel que corre y la lista de paquetes (ansible/cve/site.yml, solo lectura, sin sudo,
 *    sin dejar archivos). La comparación se hace aquí, contra las fuentes oficiales de cada SO.
 *  - Fuentes: OVAL v2 de Red Hat (rhel-7/8/9). Para agregar otro SO basta con otra entrada en FUENTES y su lector;
 *    los paquetes de Ubuntu/Debian/SUSE ya se recogen y quedan guardados para re-evaluar cuando haya fuente.
 */
class Cve
{
    /** familia => versiones con fuente (URL del OVAL) */
    public const FUENTES = [
        'rhel' => [
            'nombre' => 'Red Hat Enterprise Linux',
            'origen' => 'OVAL v2 de Red Hat (security.access.redhat.com)',
            'versiones' => [
                // RHEL 7 salió de mantenimiento el 30-jun-2024: rhel-7.oval se congeló ahí. El de ELS (Extended Life Support)
                // lo contiene completo y sigue recibiendo avisos (corregirlos puede requerir la suscripción ELS).
                '7' => 'https://security.access.redhat.com/data/oval/v2/RHEL7/rhel-7-els.oval.xml.bz2',
                '8' => 'https://security.access.redhat.com/data/oval/v2/RHEL8/rhel-8.oval.xml.bz2',
                '9' => 'https://security.access.redhat.com/data/oval/v2/RHEL9/rhel-9.oval.xml.bz2',
            ],
        ],
    ];
    /** Por qué no hay fuente para una familia/versión (se muestra en el escaneo) */
    public const SIN_FUENTE = [
        'rhel10' => 'Red Hat publica RHEL 10 solo en CSAF/VEX (no hay OVAL); Shikata todavía no lee ese formato. Los paquetes quedan guardados para re-evaluar.',
        'ubuntu' => 'Todavía no hay fuente de CVE para Ubuntu en Shikata. Los paquetes quedan guardados para re-evaluar.',
        'debian' => 'Todavía no hay fuente de CVE para Debian en Shikata. Los paquetes quedan guardados para re-evaluar.',
        'suse' => 'Todavía no hay fuente de CVE para SUSE en Shikata. Los paquetes quedan guardados para re-evaluar.',
    ];
    /** Severidades de Red Hat: [etiqueta, color bootstrap, orden] */
    public const SEV = [
        'Critical' => ['Crítica', 'danger', 4],
        'Important' => ['Importante', 'warning', 3],
        'Moderate' => ['Moderada', 'info', 2],
        'Low' => ['Baja', 'secondary', 1],
    ];
    /** Horas que vale la copia local de una fuente antes de intentar bajarla otra vez al escanear */
    public const VIGENCIA_FUENTE_H = 24;
    /** Clones de RHEL: usan la fuente de Red Hat (resultado aproximado: sus paquetes salen de otra compilación) */
    private const CLONES_RHEL = ['rhel', 'centos', 'rocky', 'almalinux', 'ol', 'oracle', 'redhat'];

    private static array $indices = [];

    private static function dir(): string { return BASE_PATH . '/storage/cve'; }

    // ------------------------------------------------------------------ fuentes

    /** Estado de cada fuente: [clave => [familia, ver, url, existe, generado, avisos, paquetes, actualizado]] */
    public static function fuentes(): array
    {
        $r = [];
        foreach (self::FUENTES as $fam => $f) foreach ($f['versiones'] as $v => $url) {
            $j = self::dir() . "/$fam$v.json";
            $meta = is_file("$j.meta") ? (json_decode((string) file_get_contents("$j.meta"), true) ?: []) : [];
            $r["$fam$v"] = ['familia' => $fam, 'ver' => $v, 'nombre' => "{$f['nombre']} $v", 'url' => $url, 'existe' => is_file($j),
                'generado' => $meta['generado'] ?? null, 'avisos' => $meta['avisos'] ?? null, 'paquetes' => $meta['paquetes'] ?? null,
                'actualizado' => is_file($j) ? date('Y-m-d H:i:s', filemtime($j)) : null, 'origen' => $meta['origen'] ?? null];
        }
        return $r;
    }

    /** Baja (o toma del archivo subido) el OVAL y lo convierte al índice. @return string resumen */
    public static function actualizarFuente(string $fam, string $v, ?string $archivo = null): string
    {
        $url = self::FUENTES[$fam]['versiones'][$v] ?? throw new \RuntimeException("No hay fuente para $fam $v.");
        @mkdir(self::dir() . '/fuentes', 0700, true);
        $bz = self::dir() . "/fuentes/$fam-$v.oval.xml.bz2";
        if ($archivo) {
            if (!@copy($archivo, "$bz.tmp")) throw new \RuntimeException('No se pudo leer el archivo subido.');
            $origen = 'archivo subido';
        } else {
            $err = self::bajar($url, "$bz.tmp");
            if ($err !== null) { @unlink("$bz.tmp"); self::$sinRed = true; throw new \RuntimeException("No se pudo bajar $url: $err"); }
            $origen = $url;
        }
        // Se convierte a un temporal y solo si sale bien reemplaza al anterior
        $j = self::dir() . "/$fam$v.json";
        $p = proc_open(['python3', '-I', BASE_PATH . '/bin/cve_oval.py', "$bz.tmp"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$j.tmp", 'w'], 2 => ['pipe', 'w']], $pipes);
        $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
        $rc = proc_close($p);
        $d = $rc === 0 ? json_decode((string) file_get_contents("$j.tmp"), true) : null;
        if (!$d || empty($d['avisos'])) { @unlink("$j.tmp"); @unlink("$bz.tmp"); throw new \RuntimeException("El archivo no parece un OVAL de Red Hat $v: " . mb_substr(trim($err), 0, 300)); }
        if ($archivo && !self::ovalEsDe((string) $d['generado'], $d, $v)) { @unlink("$j.tmp"); @unlink("$bz.tmp"); throw new \RuntimeException("El OVAL subido no es de RHEL $v."); }
        rename("$bz.tmp", $bz); rename("$j.tmp", $j);
        file_put_contents("$j.meta", json_encode(['generado' => $d['generado'], 'avisos' => count($d['avisos']), 'paquetes' => count($d['reglas']), 'origen' => $origen]));
        unset(self::$indices["$fam$v"]);
        return "RHEL $v: " . number_format(count($d['avisos'])) . ' avisos con CVE (Red Hat los generó ' . str_replace('T', ' ', (string) $d['generado']) . ')';
    }

    /** true cuando una descarga falló por red en esta corrida: las demás fuentes no se intentan */
    private static bool $sinRed = false;

    /**
     * Baja $url a $dest. Primero curl (respeta https_proxy/HTTPS_PROXY del entorno);
     * si falla y Shikata corre en WSL, reintenta por Windows (powershell.exe), que a veces
     * sí tiene salida a internet (VPN/agente de red de Windows) cuando WSL no.
     * @return string|null null si bajó, o el error
     */
    private static function bajar(string $url, string $dest): ?string
    {
        $p = proc_open(['curl', '-sSfL', '--connect-timeout', '15', '--max-time', '300', '-o', $dest, $url], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $err = trim((string) stream_get_contents($pipes[2])); fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($p) === 0 && filesize($dest) > 0) return null;
        $ps = '/mnt/c/Windows/System32/WindowsPowerShell/v1.0/powershell.exe';
        if (!is_executable($ps) || !is_executable('/usr/bin/wslpath')) return $err;
        @unlink($dest); touch($dest);
        $win = trim((string) shell_exec('/usr/bin/wslpath -w ' . escapeshellarg($dest)));
        if ($win === '') return $err;
        $cmd = "\$ProgressPreference='SilentlyContinue'; try { Invoke-WebRequest -UseBasicParsing -TimeoutSec 300 -Uri '" . str_replace("'", "''", $url) . "' -OutFile '" . str_replace("'", "''", $win) . "'; exit 0 } catch { Write-Error \$_.Exception.Message; exit 1 }";
        $p = proc_open([$ps, '-NoProfile', '-NonInteractive', '-Command', $cmd], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $err2 = trim((string) stream_get_contents($pipes[2])); fclose($pipes[1]); fclose($pipes[2]);
        clearstatcache(true, $dest);
        if (proc_close($p) === 0 && is_file($dest) && filesize($dest) > 0) return null;
        return $err . ' | por Windows: ' . mb_substr(preg_replace('/\s+/', ' ', $err2), 0, 150);
    }

    /** El release de los paquetes dice de qué versión es el OVAL (…el9…) */
    private static function ovalEsDe(string $gen, array $d, string $v): bool
    {
        foreach (array_slice($d['reglas'], 0, 50) as $rs) foreach ($rs as $r) if (preg_match('/\.el(\d+)/', $r[2], $m)) return $m[1] === $v;
        return false;
    }

    /** Antes de escanear: baja las fuentes que tengan más de VIGENCIA_FUENTE_H horas (si no hay red, sigue con la copia local) */
    public static function refrescarFuentes(array $claves, callable $log): void
    {
        foreach (self::fuentes() as $k => $f) {
            if (!in_array($k, $claves, true)) continue;
            if ($f['existe'] && filemtime(self::dir() . "/$k.json") > time() - self::VIGENCIA_FUENTE_H * 3600) continue;
            if (self::$sinRed) { $log("  · fuente {$f['nombre']}: sin salida a internet, se usa la copia" . ($f['existe'] ? ' del ' . $f['actualizado'] : ' (no hay)')); continue; }
            try { $log('  · fuente ' . self::actualizarFuente($f['familia'], $f['ver'])); }
            catch (\Throwable $t) { $log("  · no se pudo actualizar la fuente {$f['nombre']}" . ($f['existe'] ? ' (se usa la copia del ' . $f['actualizado'] . ')' : '') . ': ' . mb_substr($t->getMessage(), 0, 200)); }
        }
    }

    private static function indice(string $clave): ?array
    {
        if (array_key_exists($clave, self::$indices)) return self::$indices[$clave];
        $j = self::dir() . "/$clave.json";
        return self::$indices[$clave] = is_file($j) ? json_decode((string) file_get_contents($j), true) : null;
    }

    // ------------------------------------------------------------------ versiones RPM

    /** rpmvercmp de rpm: -1, 0, 1 */
    public static function rpmvercmp(string $a, string $b): int
    {
        if ($a === $b) return 0;
        $i = 0; $j = 0; $la = strlen($a); $lb = strlen($b);
        while ($i < $la || $j < $lb) {
            while ($i < $la && !ctype_alnum($a[$i]) && $a[$i] !== '~' && $a[$i] !== '^') $i++;
            while ($j < $lb && !ctype_alnum($b[$j]) && $b[$j] !== '~' && $b[$j] !== '^') $j++;
            // ~ ordena antes que todo (incluso el final)
            if (($i < $la && $a[$i] === '~') || ($j < $lb && $b[$j] === '~')) {
                if (!($i < $la && $a[$i] === '~')) return 1;
                if (!($j < $lb && $b[$j] === '~')) return -1;
                $i++; $j++; continue;
            }
            // ^ ordena después del final pero antes que cualquier otra cosa
            if (($i < $la && $a[$i] === '^') || ($j < $lb && $b[$j] === '^')) {
                if ($i >= $la) return -1;
                if ($j >= $lb) return 1;
                if ($a[$i] !== '^') return 1;
                if ($b[$j] !== '^') return -1;
                $i++; $j++; continue;
            }
            if ($i >= $la || $j >= $lb) break;
            $num = ctype_digit($a[$i]);
            $si = $i; $sj = $j;
            if ($num) { while ($i < $la && ctype_digit($a[$i])) $i++; while ($j < $lb && ctype_digit($b[$j])) $j++; }
            else { while ($i < $la && ctype_alpha($a[$i])) $i++; while ($j < $lb && ctype_alpha($b[$j])) $j++; }
            $x = substr($a, $si, $i - $si); $y = substr($b, $sj, $j - $sj);
            if ($y === '') return $num ? 1 : -1;   // segmentos de distinto tipo: el numérico es mayor
            if ($num) {
                $x = ltrim($x, '0'); $y = ltrim($y, '0');
                if (strlen($x) !== strlen($y)) return strlen($x) > strlen($y) ? 1 : -1;
            }
            $c = strcmp($x, $y);
            if ($c !== 0) return $c > 0 ? 1 : -1;
        }
        if ($i >= $la && $j >= $lb) return 0;
        return $i >= $la ? -1 : 1;
    }

    /** Compara [epoch, version, release] */
    public static function evrCmp(array $a, array $b): int
    {
        $ea = (int) ($a[0] ?: 0); $eb = (int) ($b[0] ?: 0);
        if ($ea !== $eb) return $ea <=> $eb;
        return self::rpmvercmp((string) $a[1], (string) $b[1]) ?: self::rpmvercmp((string) $a[2], (string) $b[2]);
    }

    private static function evrTxt(array $e): string { return ((int) $e[0] ? "{$e[0]}:" : '') . "{$e[1]}-{$e[2]}"; }

    // ------------------------------------------------------------------ lectura y evaluación

    /** Salida del playbook → [os => [...], kernel, arch, gestor, pkgs => [[nombre, epoch, ver, rel, arch, modulo]…]] */
    public static function parsear(string $t): array
    {
        $r = ['os' => [], 'kernel' => '', 'arch' => '', 'gestor' => null, 'pkgs' => []];
        $sec = '';
        foreach (preg_split('/\r?\n/', $t) as $l) {
            if (preg_match('/^##([A-Z]+)$/', $l, $m)) { $sec = $m[1]; if (in_array($sec, ['RPM', 'DPKG'], true)) $r['gestor'] = strtolower($sec); continue; }
            if ($l === '') continue;
            switch ($sec) {
                case 'OS':
                    if (preg_match('/^([A-Z_]+)=(.*)$/', $l, $m)) $r['os'][$m[1]] = trim($m[2], "\"'");
                    elseif (preg_match('/release (\d+(\.\d+)?)/i', $l, $m)) $r['os'] += ['ID' => 'rhel', 'VERSION_ID' => $m[1], 'PRETTY_NAME' => $l];
                    break;
                case 'KERNEL': $r['kernel'] = trim($l); break;
                case 'ARCH': $r['arch'] = trim($l); break;
                case 'RPM':
                    $c = explode("\t", $l);
                    if (count($c) >= 5 && $c[0] !== 'gpg-pubkey') {
                        $mod = trim($c[5] ?? '');
                        $src = preg_match('/^(.+)-[^-]+-[^-]+\.(no)?src\.rpm$/', trim($c[6] ?? ''), $m) ? $m[1] : '';
                        $r['pkgs'][] = [$c[0], in_array($c[1], ['(none)', ''], true) ? '0' : $c[1], $c[2], $c[3], $c[4], $mod === '(none)' ? '' : $mod, $src];
                    }
                    break;
                case 'DPKG':
                    $c = explode("\t", $l);
                    if (count($c) >= 3 && str_starts_with($c[3] ?? 'ii', 'ii')) $r['pkgs'][] = [$c[0], '', $c[1], '', $c[2], '', ''];
                    break;
            }
        }
        return $r;
    }

    /** [familia, versión mayor, nombre legible] según /etc/os-release */
    public static function familia(array $os): array
    {
        $id = strtolower($os['ID'] ?? ''); $like = strtolower($os['ID_LIKE'] ?? '');
        $mayor = explode('.', (string) ($os['VERSION_ID'] ?? ''))[0];
        $fam = match (true) {
            in_array($id, self::CLONES_RHEL, true) || ($like && str_contains($like, 'rhel')) => 'rhel',
            $id === 'ubuntu' => 'ubuntu',
            $id === 'debian' => 'debian',
            str_starts_with($id, 'sles') || str_starts_with($id, 'opensuse') || str_contains($like, 'suse') => 'suse',
            default => $id ?: 'desconocido',
        };
        return [$fam, $mayor, $os['PRETTY_NAME'] ?? trim(($os['NAME'] ?? $id) . ' ' . ($os['VERSION_ID'] ?? ''))];
    }

    /**
     * Compara los paquetes contra la fuente. @return array{estado:string, fuente:?string, fuente_fecha:?string, motivo:?string,
     *   hallazgos:array, kernel_instalado:?string, reinicio:int, aproximado:bool}
     */
    public static function evaluar(array $inv): array
    {
        [$fam, $mayor] = self::familia($inv['os']);
        $clave = $fam . $mayor;
        $base = ['fuente' => $clave, 'fuente_fecha' => null, 'motivo' => null, 'hallazgos' => [], 'kernel_instalado' => null, 'reinicio' => 0,
                 'aproximado' => $fam === 'rhel' && !in_array(strtolower($inv['os']['ID'] ?? 'rhel'), ['rhel', 'redhat'], true)];
        if (!isset(self::FUENTES[$fam]['versiones'][$mayor]))
            return ['estado' => 'sin_fuente', 'motivo' => self::SIN_FUENTE[$clave] ?? self::SIN_FUENTE[$fam] ?? "Shikata no tiene fuente de CVE para «$fam {$mayor}»."] + $base;
        $idx = self::indice($clave);
        if (!$idx) return ['estado' => 'sin_fuente', 'motivo' => "Falta bajar la fuente de {$fam} $mayor (pestaña Fuentes)."] + $base;
        $base['fuente_fecha'] = str_replace('T', ' ', (string) $idx['generado']);

        // Lo instalado: la versión más alta de cada paquete (los kernels viejos que siguen instalados no cuentan)
        $inst = []; $srcDe = [];
        foreach ($inv['pkgs'] as $p) {
            [$n, $e, $v, $r, , $mod] = $p; $src = $p[6] ?? '';
            if (!isset($inst[$n]) || self::evrCmp([$e, $v, $r], $inst[$n]) > 0) $inst[$n] = [$e, $v, $r, $mod];
            if ($src !== '') $srcDe[$n] = $src;
        }
        // Paquetes hermanos (mismo RPM fuente): el OVAL a veces nombra solo algunos (vim-common, pero no vim-minimal).
        // Las reglas de un hermano también aplican, solo si es la misma versión base (mismo epoch y version; cambia el release).
        $porSrc = []; foreach ($srcDe as $n => $src) if (isset($idx['reglas'][$n])) $porSrc[$src][] = $n;
        $reglasDe = function (string $n, array $iv) use ($idx, $srcDe, $porSrc): array {
            $rs = $idx['reglas'][$n] ?? [];
            foreach ($porSrc[$srcDe[$n] ?? ''] ?? [] as $h) if ($h !== $n)
                foreach ($idx['reglas'][$h] as $x) if ((int) $x[0] === (int) $iv[0] && $x[1] === $iv[1]) $rs[] = $x;
            return $rs;
        };
        $inst = array_filter($inst, fn($iv, $n) => isset($idx['reglas'][$n]) || isset($porSrc[$srcDe[$n] ?? '']), ARRAY_FILTER_USE_BOTH);
        // Kernel que corre (uname -r = version-release.arch) contra el más nuevo instalado
        $corre = preg_match('/^([^-]+)-(.+?)(\.(x86_64|aarch64|ppc64le|s390x|i686|noarch))?(\+\w+)?$/', $inv['kernel'], $m) ? ['0', $m[1], $m[2]] : null;
        $kpk = isset($inst['kernel-core']) ? 'kernel-core' : (isset($inst['kernel']) ? 'kernel' : null);
        if ($kpk) {
            $base['kernel_instalado'] = $inst[$kpk][1] . '-' . $inst[$kpk][2];
            if ($corre && self::evrCmp($corre, $inst[$kpk]) < 0) $base['reinicio'] = 1;
        }

        $h = [];
        foreach ($inst as $n => $iv) {
            foreach ($reglasDe($n, $iv) as [$e, $v, $r, $mod, $aviso]) {
                // Paquetes de módulos (nodejs:18, php:8.1…): la regla solo aplica al mismo stream; los normales, solo a paquetes sin módulo
                if ($mod === null ? $iv[3] !== '' : !str_starts_with($iv[3], $mod . ':')) continue;
                $fix = [$e, $v, $r]; $reinicio = false;
                if (self::evrCmp($iv, $fix) >= 0) {
                    // Instalado ya corregido, pero si es el kernel y el que corre es viejo, el servidor sigue expuesto hasta reiniciar
                    if (!($n === $kpk && $corre && self::evrCmp($corre, $fix) < 0)) continue;
                    $reinicio = true;
                }
                $x = &$h[$aviso];
                $x ??= ['paquetes' => [], 'reinicio' => true];
                $prev = $x['paquetes'][$n] ?? null;
                if (!$prev || self::evrCmp($fix, $prev[3]) > 0) $x['paquetes'][$n] = [$n, self::evrTxt($reinicio ? $corre : $iv), self::evrTxt($fix), $fix];
                $x['reinicio'] = $x['reinicio'] && $reinicio;
                unset($x);
            }
        }
        foreach ($h as $aviso => $x) {
            $a = $idx['avisos'][$aviso] ?? null; if (!$a) continue;
            $base['hallazgos'][] = ['aviso' => $aviso, 'severidad' => $a['s'], 'titulo' => $a['t'], 'fecha_aviso' => $a['f'], 'url' => $a['u'], 'cves' => $a['c'],
                'n_cves' => count($a['c']), 'cvss_max' => ($c = array_filter(array_column($a['c'], 1), fn($s) => $s !== null)) ? max($c) : null,
                'paquetes' => array_values(array_map(fn($p) => array_slice($p, 0, 3), $x['paquetes'])), 'reinicio' => $x['reinicio'] ? 1 : 0];
        }
        usort($base['hallazgos'], fn($a, $b) => [self::SEV[$b['severidad']][2] ?? 0, $b['cvss_max'] ?? 0, $b['fecha_aviso']] <=> [self::SEV[$a['severidad']][2] ?? 0, $a['cvss_max'] ?? 0, $a['fecha_aviso']]);
        return ['estado' => 'ok'] + $base;
    }

    /** Guarda un escaneo (y sus hallazgos). Deja el crudo solo en el más reciente de cada servidor. */
    public static function guardar(int $cuenta, ?int $corrida, array $s, string $crudo, ?string $error = null): int
    {
        $inv = $error === null ? self::parsear($crudo) : null;
        // Con gestor de paquetes pero sin paquetes no hay nada que comparar: es un error de lectura, no un servidor «al día»
        if ($inv && $inv['gestor'] !== null && !$inv['pkgs']) { $error = 'Se leyó el SO pero no la lista de paquetes (' . $inv['gestor'] . ' no devolvió nada): vuelve a escanear.'; $inv = null; }
        $ev = $inv ? self::evaluar($inv) : null;
        [$fam, $mayor] = $inv ? self::familia($inv['os']) : [null, null];
        $d = ['corrida_id' => $corrida, 'cuenta_id' => $cuenta, 'servidor_id' => $s['id'], 'host' => $s['hostname'], 'ip' => $s['ip_acceso'] ?? null, 'familia' => $fam, 'ver' => $inv['os']['VERSION_ID'] ?? null];
        if (!$ev) return DB::insert('cve_escaneos', $d + ['estado' => 'error', 'error' => mb_substr((string) $error, 0, 1000)]);
        $cnt = array_count_values(array_column($ev['hallazgos'], 'severidad'));
        $cves = []; foreach ($ev['hallazgos'] as $x) foreach ($x['cves'] as $c) $cves[$c[0]] = true;
        $cv = array_filter(array_column($ev['hallazgos'], 'cvss_max'), fn($v) => $v !== null);
        return DB::transaccion(function () use ($d, $ev, $inv, $cnt, $cves, $cv, $crudo, $s, $cuenta) {
            DB::run('UPDATE cve_escaneos SET crudo = NULL WHERE cuenta_id = ? AND servidor_id = ? AND crudo IS NOT NULL', [$cuenta, $s['id']]);
            $id = DB::insert('cve_escaneos', $d + ['fuente' => $ev['fuente'], 'fuente_fecha' => $ev['fuente_fecha'], 'estado' => $ev['estado'], 'error' => $ev['motivo'] ?? ($ev['aproximado'] ? 'Clon de RHEL: se compara contra la fuente de Red Hat (resultado aproximado).' : null),
                'paquetes' => count($inv['pkgs']), 'kernel_corre' => $inv['kernel'], 'kernel_instalado' => $ev['kernel_instalado'], 'reinicio' => $ev['reinicio'],
                'criticos' => $cnt['Critical'] ?? 0, 'importantes' => $cnt['Important'] ?? 0, 'moderados' => $cnt['Moderate'] ?? 0, 'bajos' => $cnt['Low'] ?? 0,
                'avisos' => count($ev['hallazgos']), 'cves' => count($cves), 'cvss_max' => $cv ? max($cv) : null, 'crudo' => base64_encode(gzencode($crudo, 6))]);
            $st = DB::pdo()->prepare('INSERT INTO cve_hallazgos (escaneo_id, aviso, severidad, titulo, fecha_aviso, url, cves, n_cves, cvss_max, paquetes, reinicio) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($ev['hallazgos'] as $x) $st->execute([$id, $x['aviso'], $x['severidad'], $x['titulo'], $x['fecha_aviso'], $x['url'], json_encode($x['cves']), $x['n_cves'], $x['cvss_max'], json_encode($x['paquetes']), $x['reinicio']]);
            return $id;
        });
    }

    /** Historial: deja los hallazgos de los últimos 5 escaneos de cada servidor (los conteos se quedan siempre) */
    public static function podar(int $cuenta): void
    {
        DB::run('DELETE FROM cve_hallazgos WHERE escaneo_id IN (SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY servidor_id ORDER BY id DESC) n FROM cve_escaneos WHERE cuenta_id = ?) WHERE n > 5)', [$cuenta]);
    }

    /** Vuelve a comparar el último escaneo de cada servidor contra las fuentes actuales, sin entrar a los servidores */
    public static function reevaluar(int $cuenta): array
    {
        $n = 0; $err = 0;
        foreach (DB::all("SELECT e.*, s.hostname, s.ip_acceso FROM cve_escaneos e JOIN servidores s ON s.id = e.servidor_id WHERE e.cuenta_id = ? AND e.crudo IS NOT NULL", [$cuenta]) as $e) {
            $crudo = @gzdecode((string) base64_decode((string) $e['crudo'], true));
            if ($crudo === false) { $err++; continue; }
            // Se reemplaza el escaneo (misma fecha y corrida): no es un escaneo nuevo, es otra lectura del mismo
            DB::transaccion(function () use ($e, $crudo, $cuenta, &$n) {
                $nuevo = self::guardar($cuenta, $e['corrida_id'] ? (int) $e['corrida_id'] : null, ['id' => (int) $e['servidor_id'], 'hostname' => $e['host'], 'ip_acceso' => $e['ip']], $crudo);
                DB::run('UPDATE cve_escaneos SET fecha = ? WHERE id = ?', [$e['fecha'], $nuevo]);
                DB::run('DELETE FROM cve_escaneos WHERE id = ?', [$e['id']]);
                $n++;
            });
        }
        return [$n, $err];
    }

    // ------------------------------------------------------------------ servidores y corrida

    /** Servidores que se pueden escanear (los mismos de Cumplimiento, pero cualquier Linux: no hace falta sudo) */
    public static function escaneables(int $cuenta): array
    {
        $r = [];
        foreach (Csd::medibles($cuenta) as $s) {
            if ($s['motivo'] && str_starts_with($s['motivo'], 'SO no soportado') && preg_match('/ubuntu|debian|suse|sles|linux/i', (string) $s['so'])) $s['motivo'] = null;
            if ($s['motivo'] && preg_match('/^RHEL \d+: no soportado/', $s['motivo'])) $s['motivo'] = 'Sin fuente de CVE para esa versión';
            $r[] = $s;
        }
        return $r;
    }

    /** Último escaneo de cada servidor */
    public static function ultimos(int $cuenta): array
    {
        return array_column(DB::all("SELECT e.id, e.servidor_id, e.estado, e.error, e.fecha, e.fuente, e.fuente_fecha, e.paquetes, e.kernel_corre, e.kernel_instalado, e.reinicio,
                e.criticos, e.importantes, e.moderados, e.bajos, e.avisos, e.cves, e.cvss_max, e.corrida_id
                FROM cve_escaneos e JOIN (SELECT servidor_id, MAX(id) id FROM cve_escaneos WHERE cuenta_id = ? GROUP BY servidor_id) u ON u.id = e.id", [$cuenta]), null, 'servidor_id');
    }

    /** Corrida «cve»: lee los paquetes de los servidores y los compara */
    public static function ejecutar(int $corrida, int $cuenta, array $par, callable $log): string
    {
        $cred = !empty($par['credencial_id']) ? (int) $par['credencial_id'] : null;
        $todos = array_column(self::escaneables($cuenta), null, 'id');
        $sel = []; $saltados = [];
        foreach (array_unique(array_map('intval', $par['servidores'] ?? [])) as $id) {
            $s = $todos[$id] ?? null; if (!$s) continue;
            if ($s['motivo']) { $saltados[] = "{$s['hostname']}: {$s['motivo']}"; continue; }
            if ($s['prod'] && empty($par['prod'])) { $saltados[] = "{$s['hostname']}: producción sin autorización"; continue; }
            if (!$cred && $s['sin_cred']) { $saltados[] = "{$s['hostname']}: ninguna credencial ha entrado; escoge una al escanear"; continue; }
            $sel[$id] = $s;
        }
        foreach ($saltados as $x) $log("  · se salta $x");
        if (!$sel) return 'CVE: ningún servidor' . ($saltados ? ' (' . count($saltados) . ' saltados)' : '');

        $log('Escaneo de CVE en ' . count($sel) . ' servidor(es) · solo lectura: se lee la lista de paquetes (sin sudo, sin dejar archivos) y se compara en Shikata');
        $claves = array_unique(array_filter(array_map(fn($s) => $s['ver'] ? "rhel{$s['ver']}" : null, $sel)));
        $dir = BASE_PATH . "/storage/corridas/{$corrida}_cve"; @mkdir("$dir/rep", 0700, true);
        $hostsProg = []; foreach ($sel as $id => $s) $hostsProg["s$id"] = ['id' => $id, 'nombre' => $s['hostname'], 'ip' => $s['g_id'] ? "IAP {$s['g_nombre']}" : $s['ip_acceso']];
        $escribir = function (string $fase) use ($corrida, $hostsProg, $dir) {
            if ($fase === 'Revisando controles…') $fase = 'Leyendo los paquetes instalados…';
            Progreso::escribir($corrida, ['tipo' => 'cve', 'fase' => $fase, 'tareas' => 3, 'hosts' => $hostsProg, 'archivo' => "$dir/prog.tsv", 'total' => count($hostsProg)]);
        };
        $escribir('Revisando las fuentes de CVE…');
        self::refrescarFuentes($claves, $log);
        $escribir('Conectando…');
        $ok = 0; $sev = ['Critical' => 0, 'Important' => 0];
        try {
            $extra = json_encode(['report_dir' => "$dir/rep"]) . "\n";
            $fallos = Csd::ejecutarAnsible($sel, $cuenta, $cred, BASE_PATH . '/ansible/cve/site.yml', BASE_PATH . '/ansible/cve', $dir, $extra, $log, $escribir, false);
            $escribir('Comparando contra las fuentes…');
            foreach ($sel as $id => $s) {
                $f = "$dir/rep/s$id.txt";
                if (!is_file($f)) {
                    $msg = $fallos[$id] ?? 'No se trajo la lista de paquetes (revisa el log de Ansible)';
                    self::guardar($cuenta, $corrida, $s, '', $msg);
                    $log("  ✖ {$s['hostname']}: " . mb_substr($msg, 0, 300));
                    continue;
                }
                $eid = self::guardar($cuenta, $corrida, $s, (string) file_get_contents($f));
                $e = DB::one('SELECT * FROM cve_escaneos WHERE id = ?', [$eid]);
                if ($e['estado'] === 'ok') {
                    $ok++; $sev['Critical'] += $e['criticos'] ? 1 : 0; $sev['Important'] += $e['importantes'] ? 1 : 0;
                    $log("  ✔ {$s['hostname']}: {$e['paquetes']} paquetes · {$e['avisos']} avisos pendientes ({$e['criticos']} críticos, {$e['importantes']} importantes) · {$e['cves']} CVE"
                        . ($e['reinicio'] ? ' · kernel nuevo instalado, falta reiniciar' : ''));
                } else { $ok++; $log("  ⚠ {$s['hostname']}: {$e['paquetes']} paquetes leídos; {$e['error']}"); }
            }
        } finally {
            @rename("$dir/ansible.out", BASE_PATH . "/storage/corridas/{$corrida}_ansible.log");
            Csd::borrarDir($dir);
        }
        self::podar($cuenta);
        return "CVE: $ok de " . count($sel) . ' servidor(es) escaneados' . ($sev['Critical'] ? ", {$sev['Critical']} con avisos críticos" : '') . ($sev['Important'] ? ", {$sev['Important']} con importantes" : '')
            . (count($sel) - $ok ? ', ' . (count($sel) - $ok) . ' con error' : '') . ($saltados ? ', ' . count($saltados) . ' saltados' : '');
    }
}
