<?php
namespace App\Services;

use App\Core\Config;
use App\Core\Database as DB;

/**
 * Catálogo CSD: definición oficial de controles por plataforma (SO, BD o middleware) y versión.
 * Es global: no cuelga de ninguna cuenta. Hay UNA versión vigente por plataforma: cargar una plataforma reemplaza la anterior.
 */
class CatalogoCsd
{
    public const CAMPOS = ['os', 'section_id', 'tipo', 'heading', 'parametro', 'descripcion', 'recomendado', 'acordado',
                           'rationale', 'validar', 'configurar', 'notas', 'cis_id'];
    /** tipo => [texto, color bootstrap, explicación] */
    public const TIPOS = [
        'S' => ['Health check', 'success', 'Control técnico: cuenta para el % de cumplimiento'],
        'B' => ['Baseline', 'warning', 'Línea base de configuración'],
        'I' => ['Informativo', 'info', 'Encabezado o nota; no se evalúa'],
        'P' => ['Proceso', 'secondary', 'Control de proceso, no técnico'],
    ];
    /** Plataformas conocidas => nombre largo. Se acepta otra si respeta el formato (se avisa como nueva). */
    public const PLATAFORMAS = [
        'RHEL7' => 'Red Hat Enterprise Linux 7', 'RHEL8' => 'Red Hat Enterprise Linux 8', 'RHEL9' => 'Red Hat Enterprise Linux 9',
        'RHEL10' => 'Red Hat Enterprise Linux 10', 'AIX72' => 'IBM AIX 7.2', 'DB2' => 'IBM Db2', 'ORACLE' => 'Oracle Database',
        'PG13' => 'PostgreSQL 13', 'PG15' => 'PostgreSQL 15', 'NGINX' => 'NGINX', 'TOMCAT' => 'Apache Tomcat', 'WILDFLY' => 'WildFly',
    ];
    /**
     * Nombre del archivo: PLATAFORMA_vMAYOR.MENOR_ETIQUETA.xlsx|csv  →  RHEL8_v5.0_20260224.xlsx
     * PLATAFORMA: mayúsculas y números (RHEL8, AIX72, DB2, PG15…); la versión es todo lo que sigue al primer "_".
     * El mismo patrón está en atalaya-csd.js para validar al elegir el archivo.
     */
    public const RE_ARCHIVO = '/^([A-Z][A-Z0-9]{1,14})_(v\d+\.\d+(?:_[A-Za-z0-9.\-]+)?)\.(xlsx|csv)$/';
    public const EJEMPLOS = ['RHEL8_v5.0_20260224.xlsx', 'RHEL9_v5.0_20260224.xlsx', 'AIX72_v5.0_v2.0.xlsx', 'DB2_v5.0_Final.xlsx', 'PG15_v5.0_v1.0.csv'];
    /** Columnas del Excel oficial (hoja "Tech Spec Main Body"): campo => [encabezado oficial, obligatoria] */
    public const COLUMNAS = [
        'tipo' => ['Type', true], 'section_id' => ['Section #', true], 'heading' => ['Section Heading', false],
        'parametro' => ['System Value / Parameter', true], 'descripcion' => ['Description', false], 'recomendado' => ['Recommended', true],
        'acordado' => ['Agreed to Value', false], 'rationale' => ['Rationale', false], 'validar' => ['Guideline to validate', false],
        'configurar' => ['Guideline to configure', false], 'notas' => ['Notes', false], 'cis_id' => ['CIS ID / CIS Requirement', false],
    ];
    private const RE_SECTION = '/^[A-Z]{1,3}\d*\.[A-Za-z0-9]/';

    /** Valor "acordado" con contenido real (no los marcadores vacíos del Excel) */
    public const SQL_CON_ACORDADO = "acordado <> '' AND lower(acordado) NOT IN ('no value to be set','none')";

    public static function familia(string $os): string
    {
        return match (true) {
            str_starts_with($os, 'RHEL'), str_starts_with($os, 'AIX') => 'Sistema operativo',
            in_array($os, ['DB2', 'ORACLE'], true), str_starts_with($os, 'PG') => 'Base de datos',
            default => 'Middleware',
        };
    }

    /** Revisa el nombre del archivo. Devuelve [os, version, ext] o lanza con la explicación. */
    public static function analizarNombre(string $nombre): array
    {
        $nombre = basename(trim($nombre));
        if (preg_match('/\.xls$/i', $nombre)) throw new \InvalidArgumentException('Es un .xls viejo: ábrelo en Excel y guárdalo como .xlsx.');
        if (!preg_match(self::RE_ARCHIVO, $nombre, $m)) {
            $pista = match (true) {
                str_contains($nombre, ' ') => 'tiene espacios',
                !preg_match('/\.(xlsx|csv)$/', $nombre) => 'la extensión debe ser .xlsx o .csv (en minúsculas)',
                !preg_match('/^[A-Z][A-Z0-9]+_/', $nombre) => 'debe empezar con la plataforma en MAYÚSCULAS seguida de "_" (RHEL8_, AIX72_, DB2_…)',
                !preg_match('/_v\d+\.\d+/', $nombre) => 'después de la plataforma va la versión del CSD, como v5.0',
                default => 'no respeta PLATAFORMA_vX.Y_ETIQUETA',
            };
            throw new \InvalidArgumentException("El nombre «{$nombre}» no cumple el formato: {$pista}. Ejemplo: " . self::EJEMPLOS[0]);
        }
        return [$m[1], $m[2], $m[3]];
    }

    /**
     * Valida un archivo subido SIN cargarlo. Devuelve el informe y deja los controles listos en un CSV temporal (clave 'token').
     * @return array{ok:bool, errores:string[], avisos:string[], os:?string, version:?string, nombre:string, total:int, por_tipo:array, columnas:array, muestra:array, actual:?array, token:?string}
     */
    public static function validar(string $tmp, string $nombre): array
    {
        $r = ['ok' => false, 'errores' => [], 'avisos' => [], 'os' => null, 'version' => null, 'nombre' => basename($nombre),
              'total' => 0, 'por_tipo' => [], 'columnas' => [], 'muestra' => [], 'actual' => null, 'token' => null];
        try { [$os, $version, $ext] = self::analizarNombre($nombre); }
        catch (\InvalidArgumentException $e) { $r['errores'][] = $e->getMessage(); return $r; }
        $r['os'] = $os; $r['version'] = $version;
        if (!isset(self::PLATAFORMAS[$os])) $r['avisos'][] = "«{$os}» no es una plataforma conocida; se dará de alta como nueva. Revisa que esté bien escrita.";

        // Copia con su extensión: el convertidor decide xlsx/csv por la extensión
        $dir = self::dirTemporal();
        $entrada = "$dir/entrada_" . bin2hex(random_bytes(6)) . ".$ext";
        $salida = "$dir/csd_" . ($token = bin2hex(random_bytes(12))) . '.csv';
        if (!@copy($tmp, $entrada)) { $r['errores'][] = 'No se pudo leer el archivo subido.'; return $r; }
        try {
            if ($ext === 'xlsx' && (new \finfo(FILEINFO_MIME_TYPE))->file($entrada) !== 'application/zip'
                && !str_contains((string) (new \finfo(FILEINFO_MIME_TYPE))->file($entrada), 'spreadsheet')) {
                $r['errores'][] = 'El archivo no es un Excel .xlsx válido (¿se renombró otro tipo de archivo?).'; return $r;
            }
            if ($ext === 'xlsx' && !self::tieneHoja($entrada)) {
                $r['errores'][] = 'El Excel no tiene la hoja «Tech Spec Main Body», que es la del CSD oficial. No le cambies el nombre a la hoja.'; return $r;
            }
            $py = is_file((string) Config::get('python')) ? Config::get('python') : 'python3';
            $cmd = escapeshellarg($py) . ' -I ' . escapeshellarg(BASE_PATH . '/bin/convertir_csd.py') . ' ' . escapeshellarg($salida) . ' ' . escapeshellarg("$os=$entrada") . ' 2>&1';
            exec($cmd, $out, $rc);
            $msg = implode("\n", $out);
            if ($rc !== 0 || !is_file($salida)) { $r['errores'][] = 'No se pudo leer el archivo: ' . self::limpiarMsg($msg, $entrada); return $r; }
            if (preg_match('/! .*?: (.*)/', $msg, $mm)) { $r['errores'][] = ucfirst(self::limpiarMsg($mm[1], $entrada)) . '. El encabezado debe estar en las primeras 15 filas e incluir la columna «Section #».'; return $r; }
            $cols = self::columnasDetectadas($entrada, $ext);
        } finally { @unlink($entrada); }

        $filas = self::leerNormalizado($salida);
        $r['total'] = count($filas);
        if (!$filas) { $r['errores'][] = 'No se encontró ningún control: los Section ID deben verse como IZ1.C.5.1.4.2 o E1.C.1.1.'; @unlink($salida); return $r; }

        // Columnas: obligatorias presentes y llenas; opcionales solo aviso
        foreach (self::COLUMNAS as $campo => [$titulo, $obligatoria]) {
            $llenas = count(array_filter($filas, fn($f) => $f[$campo] !== ''));
            $r['columnas'][$campo] = ['titulo' => $titulo, 'obligatoria' => $obligatoria, 'presente' => in_array($campo, $cols, true), 'llenas' => $llenas];
            if ($obligatoria && !in_array($campo, $cols, true)) $r['errores'][] = "Falta la columna obligatoria «{$titulo}».";
            elseif ($obligatoria && $llenas < count($filas)) $r['errores'][] = 'La columna «' . $titulo . '» viene vacía en ' . (count($filas) - $llenas) . ' controles.';
            elseif (!$obligatoria && !in_array($campo, $cols, true)) $r['avisos'][] = "No trae la columna «{$titulo}» (es opcional).";
        }
        $tipos = array_count_values(array_column($filas, 'tipo'));
        ksort($tipos); $r['por_tipo'] = $tipos;
        $raros = array_diff(array_keys($tipos), array_keys(self::TIPOS));
        if ($raros) $r['avisos'][] = 'Tipos no reconocidos: ' . implode(', ', $raros) . ' (se esperan S, B, I o P).';
        if (empty($tipos['S'])) $r['avisos'][] = 'No hay ningún control tipo S (health check); el cumplimiento no tendría qué medir.';
        $dup = array_filter(array_count_values(array_column($filas, 'section_id')), fn($n) => $n > 1);
        if ($dup) $r['avisos'][] = count($dup) . ' Section ID repetidos (se queda el último): ' . implode(', ', array_slice(array_keys($dup), 0, 5)) . (count($dup) > 5 ? '…' : '');
        $r['muestra'] = array_slice($filas, 0, 5);
        $r['actual'] = DB::one('SELECT version, COUNT(*) total, MAX(cargado_en) cargado FROM csd_catalogo WHERE estandar_id = ? AND os = ? GROUP BY version ORDER BY cargado DESC LIMIT 1', [self::eid(), $os]);
        if ($r['actual'] && $r['actual']['version'] === $version) $r['avisos'][] = "{$os} ya tiene cargada la versión {$version}; se volverá a cargar igual.";

        $r['ok'] = !$r['errores'];
        if ($r['ok']) { $r['token'] = $token; $_SESSION['csd_validado'][$token] = ['os' => $os, 'version' => $version, 'nombre' => $r['nombre'], 'en' => time()]; }
        else @unlink($salida);
        return $r;
    }

    /** Carga al catálogo un archivo ya validado. Devuelve [os, version, nuevos, anteriores]. */
    public static function cargarValidado(string $token): array
    {
        $info = $_SESSION['csd_validado'][$token] ?? null;
        $csv = self::dirTemporal() . '/csd_' . preg_replace('/[^a-f0-9]/', '', $token) . '.csv';
        if (!$info || !is_file($csv) || time() - $info['en'] > 3600) throw new \RuntimeException('La validación venció o no existe; vuelve a validar el archivo.');
        $filas = array_map(fn($f) => array_values(array_merge($f, ['os' => $info['os']])), self::leerNormalizado($csv));
        $antes = (int) DB::val('SELECT COUNT(*) FROM csd_catalogo WHERE estandar_id = ? AND os = ?', [self::eid(), $info['os']]);
        $n = self::reemplazar($info['version'], $filas);
        @unlink($csv); unset($_SESSION['csd_validado'][$token]);
        return [$info['os'], $info['version'], $n, $antes];
    }

    /** CLI: carga un CSV ya normalizado (salida de bin/convertir_csd.py, columna os). Reemplaza las plataformas que trae. */
    public static function importarCsv(string $archivo, string $version): int
    {
        $filas = self::leerNormalizado($archivo);
        if (!$filas) throw new \RuntimeException('El CSV no trae ningún control válido (columnas os y section_id)');
        return self::reemplazar($version, array_map(fn($f) => array_values($f), $filas));
    }

    /** Copia el catálogo completo desde otra base SQLite que tenga la tabla csd_catalogo (p. ej. el inventario anterior). */
    public static function copiarDesdeBase(string $ruta): array
    {
        if (!is_file($ruta)) throw new \RuntimeException("No existe la base: $ruta");
        $src = new \PDO('sqlite:' . $ruta, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
        $src->exec('PRAGMA query_only = ON');
        $cols = implode(',', self::CAMPOS);
        $res = [];
        foreach ($src->query('SELECT DISTINCT version FROM csd_catalogo ORDER BY version')->fetchAll(\PDO::FETCH_COLUMN) as $ver) {
            $st = $src->prepare("SELECT $cols FROM csd_catalogo WHERE version = ? ORDER BY os, section_id");
            $st->execute([$ver]);
            $res[$ver] = self::reemplazar((string) $ver, array_map(fn($r) => array_values($r), $st->fetchAll()));
        }
        return $res;
    }

    /** Reemplaza, en una transacción, TODO lo de las plataformas que traen las filas (cualquier versión anterior). Las demás plataformas no se tocan. */
    /** Estándar al que se carga (el que esté en uso en Csd) */
    private static function eid(): int { return (int) \App\Services\Csd::est()['id']; }

    public static function reemplazar(string $version, array $filas): int
    {
        $plataformas = array_values(array_unique(array_column($filas, 0)));
        $e = self::eid();
        return DB::transaccion(function () use ($version, $filas, $plataformas, $e) {
            DB::run('DELETE FROM csd_catalogo WHERE estandar_id = ? AND os IN (' . implode(',', array_fill(0, count($plataformas), '?')) . ')', [$e, ...$plataformas]);
            $cols = ['estandar_id', ...self::CAMPOS, 'version'];
            $ins = DB::pdo()->prepare('INSERT OR REPLACE INTO csd_catalogo (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
            foreach ($filas as $f) $ins->execute([$e, ...$f, $version]);
            return count($filas);
        });
    }

    /** Lee el CSV normalizado (os + CAMPOS). Devuelve filas asociativas en el orden de CAMPOS. */
    public static function leerNormalizado(string $archivo): array
    {
        $fh = @fopen($archivo, 'r');
        if (!$fh) return [];
        $cab = array_flip(array_map(fn($c) => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $c))), fgetcsv($fh, null, ',', '"', '') ?: []));
        if (!isset($cab['os'], $cab['section_id'])) { fclose($fh); return []; }
        $filas = [];
        while (($row = fgetcsv($fh, null, ',', '"', '')) !== false) {
            $f = [];
            foreach (self::CAMPOS as $c) $f[$c] = isset($cab[$c], $row[$cab[$c]]) ? trim((string) $row[$cab[$c]]) : '';
            if ($f['os'] === '' || !preg_match(self::RE_SECTION, $f['section_id'])) continue;
            $filas[] = $f;
        }
        fclose($fh);
        return $filas;
    }

    /** Qué campos encontró el convertidor en el encabezado (misma lógica de búsqueda que convertir_csd.py) */
    private static function columnasDetectadas(string $archivo, string $ext): array
    {
        $py = <<<'PY'
import sys, json, importlib.util
spec = importlib.util.spec_from_file_location("c", sys.argv[1]); c = importlib.util.module_from_spec(spec); spec.loader.exec_module(c)
p = sys.argv[2]
filas = c.leer_csv(p) if p.lower().endswith('.csv') else c.leer_xlsx(p)
idx, _ = c.mapear(filas)
print(json.dumps(sorted((idx or {}).keys())))
PY;
        $exe = is_file((string) Config::get('python')) ? Config::get('python') : 'python3';
        $out = shell_exec(escapeshellarg($exe) . ' -I -c ' . escapeshellarg($py) . ' ' . escapeshellarg(BASE_PATH . '/bin/convertir_csd.py') . ' ' . escapeshellarg($archivo) . ' 2>/dev/null');
        return json_decode((string) $out, true) ?: [];
    }

    private static function tieneHoja(string $xlsx): bool
    {
        $z = new \ZipArchive();
        if ($z->open($xlsx) !== true) return false;
        $wb = (string) $z->getFromName('xl/workbook.xml'); $z->close();
        return str_contains($wb, 'name="Tech Spec Main Body"');
    }

    private static function limpiarMsg(string $m, string $ruta): string
    {
        return trim(str_replace([$ruta, basename($ruta)], 'el archivo', preg_replace('/^Traceback.*?(\w+Error: )/s', '$1', $m)));
    }

    /** Carpeta para las validaciones pendientes; borra las de más de una hora */
    private static function dirTemporal(): string
    {
        $d = BASE_PATH . '/storage/tmp_csd';
        if (!is_dir($d)) mkdir($d, 0700, true);
        foreach (glob("$d/*") ?: [] as $f) if (filemtime($f) < time() - 3600) @unlink($f);
        return $d;
    }

    /** Quita una plataforma completa del catálogo. Devuelve cuántos controles se borraron. */
    public static function eliminar(string $os): int
    {
        return DB::run('DELETE FROM csd_catalogo WHERE estandar_id = ? AND os = ?', [self::eid(), $os]);
    }

    public static function resumen(): array
    {
        return DB::all("SELECT os, version, COUNT(*) total, SUM(tipo='S') s, SUM(tipo='B') b, SUM(tipo='I') i, SUM(tipo='P') p,
                          SUM(" . self::SQL_CON_ACORDADO . ") con_acordado, MAX(cargado_en) cargado
                        FROM csd_catalogo WHERE estandar_id = ? GROUP BY os, version ORDER BY os, version", [self::eid()]);
    }
}
