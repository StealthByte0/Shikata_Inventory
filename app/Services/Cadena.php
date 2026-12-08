<?php
namespace App\Services;

use App\Core\{Database as DB, Secreto};

/**
 * Cadena de integridad: cada registro de la bitácora, de los cambios y de los eventos lleva un «sello»
 * = HMAC-SHA256(sello del registro anterior + id + sus datos), con una llave derivada de storage/llaves/maestra.key
 * (fuera de la base). Editar o borrar un registro rompe la cadena desde ahí, y sin la llave no se puede volver a sellar.
 * Lo que NO detecta: que alguien con la llave rehaga toda la cadena, o que se borren los últimos registros
 * (por eso se guarda un ancla con el último id sellado fuera de la base y conviene mandar las alertas a otro lado).
 */
class Cadena
{
    /** tabla => [nombre, columnas que se sellan] */
    public const TABLAS = [
        'app_bitacora'   => ['Bitácora', ['usuario_id', 'usuario', 'cuenta_id', 'evento', 'detalle', 'ip', 'fecha']],
        'cambios_vmware' => ['Cambios VMware', ['cuenta_id', 'vcenter_id', 'corrida_id', 'vm_nombre', 'tipo', 'antes', 'despues', 'fecha', 'usuario_vc']],
        'cambios_gcp'    => ['Cambios GCP', ['cuenta_id', 'conexion_id', 'corrida_id', 'vm_nombre', 'proyecto', 'tipo', 'antes', 'despues', 'fecha']],
        'eventos_vmware' => ['Eventos vCenter', ['cuenta_id', 'vcenter_id', 'evento_key', 'tipo', 'fecha', 'usuario', 'vm_moref', 'vm_nombre', 'antes', 'despues', 'mensaje']],
    ];
    private const GENESIS = 'shikata-genesis';

    private static function firma(string $prev, array $r, array $cols): string
    {
        $d = [(int) $r['id']]; foreach ($cols as $c) $d[] = $r[$c] === null ? null : (string) $r[$c];
        return hash_hmac('sha256', $prev . "\n" . json_encode($d, JSON_UNESCAPED_UNICODE), Secreto::derivar('cadena'));
    }

    private static function ancla(string $t): string { return BASE_PATH . "/storage/cadena/$t.ancla"; }

    /** Sella lo que falte, en orden de id. Serializado con BEGIN IMMEDIATE para que dos procesos no se encimen. */
    public static function sellar(?string $solo = null): int
    {
        $n = 0; $pdo = DB::pdo();
        foreach (self::TABLAS as $t => [, $cols]) {
            if ($solo && $solo !== $t) continue;
            if ($pdo->inTransaction()) continue;   // dentro de otra transacción: se sella en la siguiente llamada
            if (!DB::val("SELECT 1 FROM $t WHERE sello IS NULL LIMIT 1")) continue;
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $ult = DB::one("SELECT id, sello FROM $t WHERE sello IS NOT NULL ORDER BY id DESC LIMIT 1");
                $prev = $ult['sello'] ?? self::GENESIS;
                // solo lo posterior al último sellado: un registro «sin sello» metido antes rompería la cadena y se reporta en verificar()
                foreach (DB::all("SELECT * FROM $t WHERE sello IS NULL AND id > ? ORDER BY id", [(int) ($ult['id'] ?? 0)]) as $r) {
                    $prev = self::firma($prev, $r, $cols);
                    DB::run("UPDATE $t SET sello = ? WHERE id = ?", [$prev, $r['id']]); $n++; $last = (int) $r['id'];
                }
                $pdo->exec('COMMIT');
            } catch (\Throwable $e) { $pdo->exec('ROLLBACK'); throw $e; }
            if (isset($last)) {
                @mkdir(dirname(self::ancla($t)), 0700, true);
                $a = self::leerAncla($t);
                $a['ultimo'] = $last; $a['primero'] ??= (int) DB::val("SELECT MIN(id) FROM $t WHERE sello IS NOT NULL");
                file_put_contents(self::ancla($t), json_encode($a), LOCK_EX); unset($last);
            }
        }
        return $n;
    }

    private static function leerAncla(string $t): array
    {
        $f = self::ancla($t);
        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }

    /** Recalcula la cadena de una tabla. Devuelve el diagnóstico. */
    public static function verificar(string $t): array
    {
        $cols = self::TABLAS[$t][1];
        $r = ['tabla' => $t, 'nombre' => self::TABLAS[$t][0], 'ok' => true, 'sellados' => 0, 'sin_sello' => 0, 'alterados' => [], 'faltan' => [], 'ultimo' => null, 'nota' => null];
        $prev = self::GENESIS; $esperado = null;
        $st = DB::pdo()->query("SELECT * FROM $t ORDER BY id");
        while ($x = $st->fetch()) {
            if ($x['sello'] === null) { $r['sin_sello']++; continue; }
            $id = (int) $x['id'];
            if ($esperado !== null && $id !== $esperado) $r['faltan'][] = $esperado === $id - 1 ? "#$esperado" : "#{$esperado}–#" . ($id - 1);
            if (!hash_equals(self::firma($prev, $x, $cols), (string) $x['sello'])) $r['alterados'][] = $id;
            $prev = (string) $x['sello']; $esperado = $id + 1; $r['sellados']++; $r['ultimo'] = $id;
        }
        $a = self::leerAncla($t);
        if (!empty($a['ultimo']) && (int) $a['ultimo'] > (int) $r['ultimo']) $r['faltan'][] = '#' . ((int) $r['ultimo'] + 1) . '–#' . $a['ultimo'] . ' (los últimos)';
        if (!empty($a['primero']) && $r['sellados'] && (int) DB::val("SELECT MIN(id) FROM $t WHERE sello IS NOT NULL") > (int) $a['primero'])
            $r['faltan'][] = 'los primeros (desde #' . $a['primero'] . ')';
        // Cada registro se compara contra el sello guardado del anterior: solo fallan el editado y el que sigue a un hueco
        $r['primer_alterado'] = $r['alterados'][0] ?? null; $r['n_alterados'] = count($r['alterados']); $r['alterados'] = array_slice($r['alterados'], 0, 20);
        $r['ok'] = !$r['n_alterados'] && !$r['faltan'];
        return $r;
    }

    /** Una vez al día (desde el programador): verifica todo; si algo no cuadra, lo deja en la bitácora y avisa por todos los canales de alertas */
    public static function revisionDiaria(): ?string
    {
        $f = BASE_PATH . '/storage/cadena/revision'; $hoy = date('Y-m-d');
        if (is_file($f) && trim((string) file_get_contents($f)) === $hoy) return null;
        @mkdir(dirname($f), 0700, true); file_put_contents($f, $hoy);
        $mal = array_filter(self::verificarTodo(), fn($r) => !$r['ok']);
        if (!$mal) return null;
        $txt = implode(' · ', array_map(fn($r) => $r['nombre'] . ': ' . ($r['n_alterados'] ? "{$r['n_alterados']} alterados desde #{$r['primer_alterado']}" : '') . ($r['faltan'] ? ' faltan ' . implode(', ', $r['faltan']) : ''), $mal));
        \App\Core\Auth::log(null, 'sistema', 'integridad_rota', $txt);
        foreach (DB::all('SELECT * FROM alertas_canales WHERE activo = 1') as $c) {
            try { Alertas::enviar($c, ['titulo' => 'Shikata: la verificación de integridad encontró registros alterados o borrados', 'resumen' => $txt, 'lineas' => [], 'url' => null, 'corrida' => null]); }
            catch (\Throwable $e) {}
        }
        return "✖ Integridad: $txt";
    }

    public static function verificarTodo(): array
    {
        self::sellar();
        return array_map([self::class, 'verificar'], array_keys(self::TABLAS));
    }
}
