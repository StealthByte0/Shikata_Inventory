<?php
namespace App\Services;

use App\Core\{Auth, Config, Database as DB};

/**
 * Estándares de cumplimiento. Dos clases:
 *  - CSD de un cliente (motor «playbook»): se importa en un zip con su catálogo (Excel/CSV por versión de RHEL) y sus playbooks.
 *  - CIS Nivel 1 / Nivel 2 (motor «openscap»): incluidos; usan scap-security-guide en cada servidor (ver Oscap).
 *
 * Formato del zip:
 *   estandar.json             {"clave", "nombre", "version", "descripcion", "versiones": [8, 9], "fuentes": {"9": {"pass_max": "IZ1.C.5.1.7.1", …}}}
 *   catalogo/RHEL8.xlsx       hoja «Tech Spec Main Body» (o RHEL8.csv normalizado: os, section_id, tipo, …)
 *   playbook/site.yml         + playbook/tasks/*.yml, playbook/files/*, playbook/templates/*
 *                             (files/mapa.json opcional: liga los chequeos del motor con los IDs de este CSD)
 */
class Estandar
{
    public const RE_CLAVE = '/^[a-z0-9][a-z0-9._-]{1,60}$/';
    private const MAX_ARCHIVOS = 200;
    private const MAX_BYTES = 40 * 1024 * 1024;

    public static function uno(int $id): ?array { return DB::one('SELECT * FROM estandares WHERE id = ?', [$id]); }

    /** Los que puede usar la cuenta: los incluidos (CIS) y los importados por ella. Primero los CSD de la cuenta. */
    public static function lista(int $cuenta): array
    {
        return DB::all("SELECT e.*, (SELECT COUNT(*) FROM csd_catalogo c WHERE c.estandar_id = e.id AND c.tipo = 'S') controles,
                (SELECT COUNT(DISTINCT archivo) FROM csd_playbook p WHERE p.estandar_id = e.id) archivos,
                (SELECT COUNT(*) FROM csd_mediciones m WHERE m.estandar_id = e.id AND m.cuenta_id = ?) mediciones
            FROM estandares e WHERE e.cuenta_id IS NULL OR e.cuenta_id = ? ORDER BY e.motor = 'openscap', e.nombre", [$cuenta, $cuenta]);
    }

    /** El que se usa si no se escoge otro: el CSD más reciente de la cuenta o, si no tiene, CIS Nivel 1 */
    public static function defecto(int $cuenta): array
    {
        return DB::one("SELECT * FROM estandares WHERE cuenta_id = ? ORDER BY id DESC LIMIT 1", [$cuenta])
            ?? DB::one("SELECT * FROM estandares WHERE clave = 'cis-l1'") ?? throw new \RuntimeException('No hay estándares.');
    }

    /** El que el usuario tiene escogido en Cumplimiento (se recuerda en la sesión), validado contra la cuenta */
    public static function actual(int $cuenta): array
    {
        $id = (int) ($_SESSION['estandar'][$cuenta] ?? 0);
        $e = $id ? DB::one('SELECT * FROM estandares WHERE id = ? AND (cuenta_id IS NULL OR cuenta_id = ?)', [$id, $cuenta]) : null;
        return $e ?? self::defecto($cuenta);
    }
    public static function escoger(int $cuenta, int $id): ?array
    {
        $e = DB::one('SELECT * FROM estandares WHERE id = ? AND (cuenta_id IS NULL OR cuenta_id = ?)', [$id, $cuenta]);
        if ($e) $_SESSION['estandar'][$cuenta] = (int) $e['id'];
        return $e;
    }

    // ------------------------------------------------------------------ importar zip

    /**
     * Valida e importa el zip. Si la clave ya existe en la cuenta, reemplaza su catálogo y agrega los playbooks como versión nueva
     * (las mediciones anteriores se conservan). @return array{estandar:array, avisos:string[], resumen:string}
     */
    public static function importarZip(string $tmp, string $nombre, int $cuenta): array
    {
        $dir = BASE_PATH . '/storage/tmp_csd/zip_' . bin2hex(random_bytes(6));
        @mkdir($dir, 0700, true);
        try {
            self::descomprimir($tmp, $dir);
            $raiz = self::raiz($dir);
            $m = json_decode((string) @file_get_contents("$raiz/estandar.json"), true);
            if (!is_array($m)) throw new \InvalidArgumentException('El zip no trae «estandar.json» (o no es JSON válido).');
            $clave = strtolower(trim((string) ($m['clave'] ?? '')));
            if (!preg_match(self::RE_CLAVE, $clave)) throw new \InvalidArgumentException('«clave» en estandar.json: solo minúsculas, números, punto, guion y guion bajo (p. ej. «sabadell-csd-v3.0»).');
            if (in_array($clave, ['cis-l1', 'cis-l2'], true)) throw new \InvalidArgumentException('«' . $clave . '» está reservada para los CIS incluidos.');
            $nom = trim((string) ($m['nombre'] ?? '')) ?: throw new \InvalidArgumentException('Falta «nombre» en estandar.json.');
            $vers = array_values(array_unique(array_map('intval', (array) ($m['versiones'] ?? []))));
            if (!$vers || array_filter($vers, fn($v) => $v < 6 || $v > 12)) throw new \InvalidArgumentException('«versiones» en estandar.json: lista de versiones de RHEL, p. ej. [8, 9].');
            sort($vers);
            $verCat = trim((string) ($m['version'] ?? '')) ?: 'v1';
            $avisos = [];

            // Catálogo: uno por versión
            $filas = [];
            foreach ($vers as $v) {
                $f = null; foreach (['xlsx', 'csv'] as $x) if (is_file("$raiz/catalogo/RHEL$v.$x")) { $f = "$raiz/catalogo/RHEL$v.$x"; break; }
                if (!$f) throw new \InvalidArgumentException("Falta el catálogo de RHEL $v: catalogo/RHEL$v.xlsx (hoja «Tech Spec Main Body») o catalogo/RHEL$v.csv.");
                $csv = "$dir/cat_$v.csv";
                if (str_ends_with($f, '.xlsx')) {
                    $py = is_file((string) Config::get('python')) ? Config::get('python') : 'python3';
                    exec(escapeshellarg($py) . ' -I ' . escapeshellarg(BASE_PATH . '/bin/convertir_csd.py') . ' ' . escapeshellarg($csv) . ' ' . escapeshellarg("RHEL$v=$f") . ' 2>&1', $o, $rc);
                    if ($rc !== 0 || !is_file($csv)) throw new \InvalidArgumentException("No se pudo leer catalogo/RHEL$v.xlsx: " . mb_substr(implode(' ', $o), 0, 300));
                } else copy($f, $csv);
                $fs = array_values(array_filter(CatalogoCsd::leerNormalizado($csv), fn($r) => $r['os'] === "RHEL$v"));
                if (!array_filter($fs, fn($r) => $r['tipo'] === 'S')) throw new \InvalidArgumentException("El catálogo de RHEL $v no trae controles tipo S (health check).");
                $filas[$v] = $fs;
            }

            // Playbooks
            $pb = "$raiz/playbook";
            if (!is_file("$pb/site.yml")) throw new \InvalidArgumentException('Falta playbook/site.yml: el zip debe traer el conjunto de playbooks del CSD.');
            $arch = [];
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pb, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile()) continue;
                $rel = substr($f->getPathname(), strlen($pb) + 1);
                if (!preg_match('#^(site\.yml|(tasks|files|templates|vars|defaults)/[A-Za-z0-9._/-]+)$#', $rel)) { $avisos[] = "Se ignoró playbook/$rel (fuera de tasks, files, templates, vars o defaults)."; continue; }
                $txt = (string) file_get_contents($f->getPathname());
                if (!mb_check_encoding($txt, 'UTF-8')) { $avisos[] = "Se ignoró playbook/$rel (no es texto UTF-8)."; continue; }
                $arch[$rel] = str_replace("\r\n", "\n", $txt);
            }
            if ($e = Csd::revisarArbol($arch)) throw new \InvalidArgumentException("Los playbooks no pasaron la revisión de sintaxis:\n$e");
            if (!isset($arch['files/csd_normalize.py'])) $avisos[] = 'No trae files/csd_normalize.py: el % se calcula con lo que deje el playbook.';

            // Fuentes de los umbrales (opcional): se validan contra el catálogo
            $fuentes = [];
            foreach ((array) ($m['fuentes'] ?? []) as $v => $f) foreach ((array) $f as $k => $ctl) {
                if (!isset(Csd::PARAMS[$k])) { $avisos[] = "fuentes: umbral «{$k}» desconocido, se ignora."; continue; }
                if (!str_starts_with((string) $ctl, '=') && !in_array((string) $ctl, array_column($filas[(int) $v] ?? [], 'section_id'), true)) $avisos[] = "fuentes: RHEL $v $k apunta a «{$ctl}», que no está en el catálogo.";
                $fuentes[(int) $v][$k] = (string) $ctl;
            }

            // Guardar todo en una transacción
            $u = Auth::usuario()['usuario'] ?? 'admin';
            $est = DB::transaccion(function () use ($clave, $nom, $m, $vers, $fuentes, $cuenta, $nombre, $u, $filas, $arch, $verCat) {
                $prev = DB::one('SELECT * FROM estandares WHERE clave = ?', [$clave]);
                if ($prev && (int) $prev['cuenta_id'] !== $cuenta) throw new \InvalidArgumentException("La clave «{$clave}» ya la usa otra cuenta.");
                $d = ['nombre' => $nom, 'version' => $verCat, 'descripcion' => trim((string) ($m['descripcion'] ?? '')) ?: null, 'motor' => 'playbook',
                      'versiones' => json_encode($vers), 'fuentes' => $fuentes ? json_encode($fuentes) : null, 'archivo' => basename($nombre), 'importado_por' => $u];
                if ($prev) { DB::update('estandares', (int) $prev['id'], $d); $id = (int) $prev['id']; }
                else $id = DB::insert('estandares', $d + ['clave' => $clave, 'origen' => 'zip', 'cuenta_id' => $cuenta]);
                $e = Csd::usar($id);
                DB::run('DELETE FROM csd_catalogo WHERE estandar_id = ?', [$id]);
                foreach ($filas as $fs) CatalogoCsd::reemplazar($verCat, array_map(fn($f) => array_values($f), $fs));
                $vig = array_map(fn($f) => $f['contenido'], Csd::vigentes());
                foreach ($arch as $a => $txt) if (($vig[$a] ?? null) !== $txt)
                    DB::insert('csd_playbook', ['estandar_id' => $id, 'archivo' => $a, 'contenido' => $txt, 'nota' => 'Importado de ' . basename($nombre), 'autor' => $u]);
                DB::run("DELETE FROM csd_parametros WHERE estandar_id = ? AND origen <> 'manual'", [$id]);
                return $e;
            });
            Csd::usar($est);
            Csd::sincronizarParametros();
            $cob = Csd::cobertura();
            $res = [];
            foreach ($cob['ver'] as $v => $c) $res[] = "RHEL $v: {$c['total']} controles ({$c['auto']} automáticos, {$c['na']} N/A, {$c['manual']} manuales)";
            if ($cob['error']) $avisos[] = $cob['error'];
            Auth::evento('estandar_importado', "{$est['nombre']} ($clave) desde " . basename($nombre) . ': ' . implode('; ', $res));
            return ['estandar' => $est, 'avisos' => $avisos, 'resumen' => implode(' · ', $res)];
        } finally { self::borrar($dir); }
    }

    /** Descomprime con límites: sin rutas absolutas ni «..», sin enlaces, tamaño y número de archivos acotados */
    private static function descomprimir(string $zip, string $dir): void
    {
        $z = new \ZipArchive();
        if ($z->open($zip) !== true) throw new \InvalidArgumentException('El archivo no es un zip válido.');
        try {
            if ($z->numFiles > self::MAX_ARCHIVOS) throw new \InvalidArgumentException('El zip trae demasiados archivos (máximo ' . self::MAX_ARCHIVOS . ').');
            $total = 0;
            for ($i = 0; $i < $z->numFiles; $i++) {
                $st = $z->statIndex($i); $n = str_replace('\\', '/', $st['name']);
                if ($n === '' || str_starts_with($n, '/') || preg_match('#(^|/)\.\.(/|$)#', $n) || str_contains($n, ':')) throw new \InvalidArgumentException("Ruta no permitida en el zip: $n");
                if (str_starts_with($n, '__MACOSX/') || str_ends_with($n, '/')) continue;
                $z->getExternalAttributesIndex($i, $os, $attr);
                if ($os === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) throw new \InvalidArgumentException("El zip trae un enlace simbólico: $n");
                if (($total += $st['size']) > self::MAX_BYTES) throw new \InvalidArgumentException('El zip descomprimido pasa de 40 MB.');
                @mkdir(dirname("$dir/$n"), 0700, true);
                $data = $z->getFromIndex($i);
                if ($data === false) throw new \InvalidArgumentException("No se pudo leer $n del zip.");
                file_put_contents("$dir/$n", $data);
            }
        } finally { $z->close(); }
    }

    /** Si todo viene dentro de una carpeta (zip hecho con «comprimir carpeta»), esa es la raíz */
    private static function raiz(string $dir): string
    {
        if (is_file("$dir/estandar.json")) return $dir;
        $sub = array_values(array_filter(glob("$dir/*") ?: [], 'is_dir'));
        return count($sub) === 1 && is_file("{$sub[0]}/estandar.json") ? $sub[0] : $dir;
    }

    // ------------------------------------------------------------------ exportar / eliminar

    /** Arma el zip del estándar (mismo formato que se importa). Devuelve la ruta del zip temporal. */
    public static function exportarZip(int $id): string
    {
        $e = Csd::usar($id);
        if ($e['motor'] !== 'playbook') throw new \InvalidArgumentException('Los CIS incluidos no se exportan.');
        $f = BASE_PATH . '/storage/tmp_csd/exp_' . bin2hex(random_bytes(6)) . '.zip';
        @mkdir(dirname($f), 0700, true);
        $z = new \ZipArchive(); $z->open($f, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        // La versión del catálogo (p. ej. «v5.0_20260224») viaja en estandar.json: al importar se vuelve la del catálogo
        $vc = array_column(DB::all('SELECT DISTINCT version FROM csd_catalogo WHERE estandar_id = ?', [$id]), 'version');
        $z->addFromString('estandar.json', json_encode(['clave' => $e['clave'], 'nombre' => $e['nombre'], 'version' => count($vc) === 1 ? $vc[0] : $e['version'], 'descripcion' => $e['descripcion'],
            'versiones' => Csd::versiones(), 'fuentes' => (object) Csd::fuentes()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        foreach (Csd::versiones() as $v) {
            $h = fopen('php://temp', 'w+'); fwrite($h, "\xEF\xBB\xBF"); fputcsv($h, CatalogoCsd::CAMPOS, ',', '"', '');
            foreach (DB::all('SELECT ' . implode(',', CatalogoCsd::CAMPOS) . ' FROM csd_catalogo WHERE estandar_id = ? AND os = ? ORDER BY id', [$id, "RHEL$v"]) as $r) fputcsv($h, array_values($r), ',', '"', '');
            rewind($h); $z->addFromString("catalogo/RHEL$v.csv", stream_get_contents($h)); fclose($h);
        }
        foreach (Csd::vigentes() as $a => $r) $z->addFromString("playbook/$a", $r['contenido']);
        $z->close();
        return $f;
    }

    /** Borra el estándar con su catálogo, playbooks, umbrales, mediciones y exclusiones (ON DELETE CASCADE + limpieza explícita) */
    public static function eliminar(int $id, int $cuenta): array
    {
        $e = DB::one('SELECT * FROM estandares WHERE id = ? AND cuenta_id = ?', [$id, $cuenta]);
        if (!$e) throw new \InvalidArgumentException('Ese estándar no es de esta cuenta (los CIS incluidos no se borran).');
        $n = [];
        DB::transaccion(function () use ($id, &$n) {
            foreach (['csd_catalogo', 'csd_playbook', 'csd_parametros', 'csd_exclusiones'] as $t) $n[$t] = DB::run("DELETE FROM $t WHERE estandar_id = ?", [$id]);
            $meds = array_column(DB::all('SELECT id FROM csd_mediciones WHERE estandar_id = ?', [$id]), 'id');
            foreach ($meds as $m) { DB::run('DELETE FROM csd_resultados WHERE medicion_id = ?', [$m]); @unlink(BASE_PATH . "/storage/csd/reportes/$m.html"); }
            $n['csd_mediciones'] = DB::run('DELETE FROM csd_mediciones WHERE estandar_id = ?', [$id]);
            DB::run('DELETE FROM estandares WHERE id = ?', [$id]);
        });
        foreach ($_SESSION['estandar'] ?? [] as $c => $x) if ((int) $x === $id) unset($_SESSION['estandar'][$c]);
        Auth::evento('estandar_eliminado', "{$e['nombre']} ({$e['clave']}): " . implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($n), $n)));
        return [$e, $n];
    }

    private static function borrar(string $d): void
    {
        if (!is_dir($d)) return;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($d);
    }
}
