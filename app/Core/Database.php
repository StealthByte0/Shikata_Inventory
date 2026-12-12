<?php
namespace App\Core;

use PDO;

class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (!self::$pdo) {
            self::$pdo = new PDO('sqlite:' . Config::get('db_path'), null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            self::$pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 8000;');
        }
        return self::$pdo;
    }

    public static function migrar(): void
    {
        $pdo = self::pdo();
        $pdo->exec(file_get_contents(BASE_PATH . '/database/schema.sql'));
        // Columnas agregadas después de crear la base
        foreach (['vm_vmware' => ['hw_version' => 'TEXT', 'marca' => 'TEXT', 'marca_tipo' => 'TEXT', 'marca_nota' => 'TEXT', 'marca_por' => 'TEXT', 'marca_en' => 'TEXT'], 'cuentas' => ['sitios_prod' => 'TEXT', 'logo' => 'TEXT'], 'servidores' => ['cluster_info' => 'TEXT', 'sitio' => 'TEXT', 'ambiente' => 'TEXT', 'ambiente_por' => 'TEXT', 'ambiente_en' => 'TEXT', 'oscap_estado' => 'TEXT', 'oscap_detalle' => 'TEXT', 'oscap_revisado_en' => 'TEXT'], 'csd_mediciones' => ['excluidos' => 'INTEGER DEFAULT 0', 'revisar' => 'INTEGER DEFAULT 0'], 'intentos' => ['equipo_id' => 'INTEGER'], 'equipos_ip' => ['sitio' => 'TEXT'],
                 'vm_gcp' => ['nics' => 'TEXT', 'hostname' => 'TEXT', 'cpu' => 'INTEGER', 'ram_mb' => 'INTEGER', 'hostname_os' => 'TEXT', 'os_largo' => 'TEXT', 'kernel' => 'TEXT', 'os_inv_en' => 'TEXT',
                     'servidor_id' => 'INTEGER', 'escaneo_res' => 'TEXT', 'escaneo_detalle' => 'TEXT', 'escaneo_en' => 'TEXT',
                     'marca' => 'TEXT', 'marca_tipo' => 'TEXT', 'marca_nota' => 'TEXT', 'marca_por' => 'TEXT', 'marca_en' => 'TEXT'],
                 'gcp_conexiones' => ['credencial_id' => 'INTEGER', 'escanear' => 'TEXT', 'cuenta_google' => 'TEXT', 'ca_pem' => 'TEXT'], 'clusters' => ['vips' => 'TEXT'], 'cambios_vmware' => ['usuario_vc' => 'TEXT', 'sello' => 'TEXT'], 'cambios_gcp' => ['sello' => 'TEXT'], 'app_bitacora' => ['sello' => 'TEXT'], 'app_usuarios' => ['notif_vistas_en' => 'TEXT', 'notif_limpias_en' => 'TEXT', 'origen' => "TEXT NOT NULL DEFAULT 'local'", 'sso_sub' => 'TEXT'],
                 'vcenters' => ['permisos_total' => 'INTEGER', 'permisos_extra' => 'TEXT', 'permisos_en' => 'TEXT', 'eventos_hasta' => 'TEXT', 'eventos_error' => 'TEXT', 'huella_tls' => 'TEXT', 'huella_en' => 'TEXT'], 'cluster_nodos' => ['estado_nodo' => 'TEXT', 'funcion' => 'TEXT', 'ip' => 'TEXT', 'vips' => 'TEXT', 'servicios' => 'TEXT'], 'dep_escaneos' => ['ips_locales' => 'TEXT']] as $t => $cols) {
            $hay = array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
            foreach ($cols as $c => $tipo) if (!in_array($c, $hay, true)) $pdo->exec("ALTER TABLE $t ADD COLUMN $c $tipo");
        }
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_app_usuarios_sso ON app_usuarios(sso_sub) WHERE sso_sub IS NOT NULL');
        self::migrarEstandares($pdo);
        // 2026-12-03: el flag «appliance» se generalizó a vm_vmware.marca (appliance | template). Se migra una sola vez.
        $hay = array_column($pdo->query('PRAGMA table_info(vm_vmware)')->fetchAll(), 'name');
        if (in_array('appliance', $hay, true)) {
            $pdo->beginTransaction();
            $pdo->exec("UPDATE vm_vmware SET marca = 'appliance', marca_tipo = appliance_tipo, marca_nota = appliance_nota, marca_por = appliance_por, marca_en = appliance_en
                        WHERE appliance = 1 AND marca IS NULL");
            foreach (['appliance', 'appliance_tipo', 'appliance_nota', 'appliance_por', 'appliance_en'] as $c) $pdo->exec("ALTER TABLE vm_vmware DROP COLUMN $c");
            $pdo->commit();
        }
    }

    public static function all(string $sql, array $p = []): array { $s = self::pdo()->prepare($sql); $s->execute($p); return $s->fetchAll(); }
    public static function one(string $sql, array $p = []): ?array { $s = self::pdo()->prepare($sql); $s->execute($p); return $s->fetch() ?: null; }
    public static function val(string $sql, array $p = []): mixed { $s = self::pdo()->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); return $v === false ? null : $v; }
    public static function run(string $sql, array $p = []): int { $s = self::pdo()->prepare($sql); $s->execute($p); return $s->rowCount(); }

    public static function insert(string $tabla, array $d): int
    {
        $c = array_keys($d);
        self::run("INSERT INTO $tabla (" . implode(',', $c) . ') VALUES (' . implode(',', array_fill(0, count($c), '?')) . ')', array_values($d));
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $tabla, int $id, array $d): void
    {
        if (!$d) return;
        $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($d)));
        self::run("UPDATE $tabla SET $set WHERE id = ?", [...array_values($d), $id]);
    }

    /**
     * Transacción de escritura con BEGIN IMMEDIATE: aparta el candado de escritura desde el inicio y, si otro proceso
     * lo tiene, espera (busy_timeout). Con BEGIN normal, una transacción que primero lee y luego escribe falla al instante
     * con «database is locked» si otro proceso escribió en medio (pasó en una corrida de Dependencias al guardar).
     */
    public static function transaccion(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) return $fn();   // anidada: la de afuera confirma o deshace todo
        $pdo->exec('BEGIN IMMEDIATE');
        try { $r = $fn(); $pdo->exec('COMMIT'); return $r; }
        catch (\Throwable $t) { if ($pdo->inTransaction()) $pdo->exec('ROLLBACK'); throw $t; }
    }

    /** Reintenta $fn si la base está ocupada (otro proceso escribiendo); cualquier otro error sale de inmediato */
    public static function reintentar(callable $fn, int $veces = 4): mixed
    {
        for ($i = 1; ; $i++) {
            try { return $fn(); }
            catch (\PDOException $e) {
                if ($i >= $veces || !preg_match('/database is locked|database is busy|SQLITE_BUSY/i', $e->getMessage())) throw $e;
                usleep(500000 * $i);
            }
        }
    }

    /**
     * 2026-12-04: varios estándares (CSD por cliente en zip, CIS L1/L2 con OpenSCAP). Una sola vez:
     * lo que ya había del CSD queda ligado a un estándar «CSD importado» de la primera cuenta que midió.
     */
    private static function migrarEstandares(\PDO $pdo): void
    {
        $col = fn(string $t) => array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
        // CIS incluidos (OpenSCAP)
        foreach ([['cis-l1', 'CIS Nivel 1 (Server)', 'xccdf_org.ssgproject.content_profile_cis_server_l1', 'Perfil CIS Level 1 - Server de scap-security-guide, evaluado con OpenSCAP en cada servidor (solo lectura).'],
                  ['cis-l2', 'CIS Nivel 2 (Server)', 'xccdf_org.ssgproject.content_profile_cis', 'Perfil CIS Level 2 - Server de scap-security-guide, evaluado con OpenSCAP en cada servidor (solo lectura).']] as [$k, $n, $perfil, $d])
            $pdo->prepare("INSERT OR IGNORE INTO estandares (clave, nombre, version, descripcion, motor, perfil, versiones, origen) VALUES (?, ?, 'SSG', ?, 'openscap', ?, '[7,8,9,10]', 'incluido')")->execute([$k, $n, $d, $perfil]);
        if (in_array('estandar_id', $col('csd_mediciones'), true)) return;
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        try {
            $hay = (int) $pdo->query('SELECT COUNT(*) FROM csd_catalogo')->fetchColumn() + (int) $pdo->query('SELECT COUNT(*) FROM csd_playbook')->fetchColumn();
            $eid = null;
            if ($hay) {
                $cta = $pdo->query('SELECT COALESCE((SELECT cuenta_id FROM csd_mediciones ORDER BY id LIMIT 1), (SELECT MIN(id) FROM cuentas))')->fetchColumn();
                $cn = $cta ? (string) $pdo->query('SELECT nombre FROM cuentas WHERE id = ' . (int) $cta)->fetchColumn() : '';
                $pdo->prepare("INSERT INTO estandares (clave, nombre, version, descripcion, motor, versiones, fuentes, origen, cuenta_id) VALUES (?, ?, 'v5.0', ?, 'playbook', '[7,8,9,10]', ?, 'zip', ?)")
                    ->execute(['csd-' . strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $cn ?: 'cliente')) . '-v5', 'CSD ' . ($cn ?: 'cliente') . ' v5.0', 'CSD con el que se trabajó antes de los estándares por cuenta.',
                        json_encode(\App\Services\Csd::FUENTES_V5), $cta ?: null]);
                $eid = (int) $pdo->lastInsertId();
            }
            // Catálogo y umbrales: llave única nueva con estandar_id (SQLite no deja cambiarla: se reconstruye la tabla)
            if (!in_array('estandar_id', $col('csd_catalogo'), true)) {
                $pdo->exec('ALTER TABLE csd_catalogo RENAME TO csd_catalogo_v');
                $pdo->exec("CREATE TABLE csd_catalogo (id INTEGER PRIMARY KEY AUTOINCREMENT, estandar_id INTEGER REFERENCES estandares(id) ON DELETE CASCADE, os TEXT NOT NULL, section_id TEXT NOT NULL, tipo TEXT,
                    heading TEXT, parametro TEXT, descripcion TEXT, recomendado TEXT, acordado TEXT, rationale TEXT, validar TEXT, configurar TEXT, notas TEXT, cis_id TEXT, version TEXT,
                    cargado_en TEXT DEFAULT (datetime('now','localtime')), UNIQUE(estandar_id, os, section_id, version))");
                $pdo->prepare('INSERT INTO csd_catalogo (id, estandar_id, os, section_id, tipo, heading, parametro, descripcion, recomendado, acordado, rationale, validar, configurar, notas, cis_id, version, cargado_en)
                    SELECT id, ?, os, section_id, tipo, heading, parametro, descripcion, recomendado, acordado, rationale, validar, configurar, notas, cis_id, version, cargado_en FROM csd_catalogo_v')->execute([$eid]);
                $pdo->exec('DROP TABLE csd_catalogo_v');
                $pdo->exec('DROP INDEX IF EXISTS ix_csd_catalogo_os');
                $pdo->exec('CREATE INDEX IF NOT EXISTS ix_csd_catalogo_os ON csd_catalogo(estandar_id, os, section_id)');
            }
            if (!in_array('estandar_id', $col('csd_parametros'), true)) {
                $pdo->exec('ALTER TABLE csd_parametros RENAME TO csd_parametros_v');
                $pdo->exec('CREATE TABLE csd_parametros (id INTEGER PRIMARY KEY AUTOINCREMENT, estandar_id INTEGER REFERENCES estandares(id) ON DELETE CASCADE, ver INTEGER NOT NULL, clave TEXT NOT NULL,
                    valor TEXT, section_id TEXT, origen TEXT, texto TEXT, actualizado_en TEXT, actualizado_por TEXT, UNIQUE(estandar_id, ver, clave))');
                $pdo->prepare('INSERT INTO csd_parametros (id, estandar_id, ver, clave, valor, section_id, origen, texto, actualizado_en, actualizado_por)
                    SELECT id, ?, ver, clave, valor, section_id, origen, texto, actualizado_en, actualizado_por FROM csd_parametros_v')->execute([$eid]);
                $pdo->exec('DROP TABLE csd_parametros_v');
            }
            foreach (['csd_playbook', 'csd_mediciones', 'csd_exclusiones'] as $t) {
                if (!in_array('estandar_id', $col($t), true)) $pdo->exec("ALTER TABLE $t ADD COLUMN estandar_id INTEGER REFERENCES estandares(id) ON DELETE CASCADE");
                if ($eid) $pdo->prepare("UPDATE $t SET estandar_id = ? WHERE estandar_id IS NULL")->execute([$eid]);
            }
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_csd_med_est ON csd_mediciones(estandar_id, cuenta_id, servidor_id, id)');
            $pdo->commit();
        } catch (\Throwable $t) { $pdo->rollBack(); $pdo->exec('PRAGMA foreign_keys = ON'); throw $t; }
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
}
