<?php
namespace App\Services;

use App\Core\{Auth, Database as DB};

class Trabajos
{
    public static function lanzar(int $cuenta, string $tipo, array $param = [], bool $segundoPlano = false): int
    {
        // Una corrida a la vez por cuenta. Las de segundo plano (p. ej. permisos de archivos del CSD, que pueden durar horas)
        // no bloquean ni se bloquean con las demás, pero solo puede haber una de ellas a la vez.
        $sp = "COALESCE(parametros, '') LIKE '%\"segundo_plano\":1%'";
        if ($id = DB::val("SELECT id FROM corridas WHERE cuenta_id = ? AND estado IN ('en_cola','corriendo') AND " . ($segundoPlano ? $sp : "NOT ($sp)"), [$cuenta]))
            throw new \RuntimeException($segundoPlano ? "Ya hay una corrida en segundo plano en esta cuenta (#$id). Espera a que termine." : "Ya hay una corrida en curso en esta cuenta (#$id). Espera a que termine.");
        if ($segundoPlano) $param['segundo_plano'] = 1;
        $id = DB::insert('corridas', ['cuenta_id' => $cuenta, 'tipo' => $tipo, 'parametros' => json_encode($param), 'usuario_id' => Auth::usuario()['id'] ?? null]);
        @mkdir(BASE_PATH . '/storage/corridas', 0700, true);
        $env = getenv('ATALAYA_DB') ? 'ATALAYA_DB=' . escapeshellarg(getenv('ATALAYA_DB')) . ' ' : '';
        exec($env . 'setsid ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/bin/trabajo.php') . " $id > /dev/null 2>&1 &");
        Auth::evento('corrida', "$tipo #$id");
        return $id;
    }

    /**
     * Cancela una corrida en cola o en curso, del tipo que sea (todas corren en bin/trabajo.php con setsid,
     * así que el PID es también el grupo de procesos: se detienen juntos ansible-playbook, ssh, python, curl…).
     * Primero la marca «cancelada» (si seguía en cola, el worker ya no arranca) y luego detiene el grupo:
     * SIGTERM, hasta 5 s de espera y SIGKILL si algo sigue vivo.
     */
    public static function cancelar(int $cuenta, int $id): string
    {
        $c = DB::one('SELECT * FROM corridas WHERE id = ? AND cuenta_id = ?', [$id, $cuenta]);
        if (!$c) throw new \RuntimeException('Esa corrida no existe en esta cuenta.');
        if (!in_array($c['estado'], ['en_cola', 'corriendo'], true)) throw new \RuntimeException("La corrida #$id ya no está activa ({$c['estado']}).");
        $quien = Auth::usuario()['usuario'] ?? 'sistema';
        $ahora = date('Y-m-d H:i:s');
        if (!DB::run("UPDATE corridas SET estado = 'cancelada', resumen = ?, fin = ? WHERE id = ? AND estado IN ('en_cola','corriendo')",
                ["Cancelada por $quien", $ahora, $id]))
            throw new \RuntimeException("La corrida #$id terminó antes de poder cancelarla.");
        // El PID puede haberse escrito justo ahora (pasó de en_cola a corriendo)
        $pid = (int) (DB::val('SELECT pid FROM corridas WHERE id = ?', [$id]) ?: 0);
        $detenidos = 0;
        if ($pid > 1 && self::esTrabajo($pid, $id)) {
            @posix_kill(-$pid, 15);
            for ($i = 0; $i < 25 && @posix_kill(-$pid, 0); $i++) usleep(200000);
            if (@posix_kill(-$pid, 0)) { @posix_kill(-$pid, 9); $detenidos = 2; } else $detenidos = 1;
        }
        @file_put_contents(BASE_PATH . "/storage/corridas/$id.log", '[' . date('H:i:s') . "] ✖ Corrida cancelada por $quien" . ($detenidos === 2 ? ' (se forzó con SIGKILL)' : '') . "\n", FILE_APPEND);
        Auth::evento('cancelar_corrida', "{$c['tipo']} #$id");
        return "Corrida #$id cancelada." . ($detenidos ? ' Se detuvieron sus procesos.' : ($c['estado'] === 'corriendo' ? ' Su proceso ya no existía.' : ''));
    }

    /** El PID es de verdad el worker de esa corrida (protege contra PIDs reutilizados) */
    private static function esTrabajo(int $pid, int $id): bool
    {
        $cmd = @file_get_contents("/proc/$pid/cmdline");
        if ($cmd === false) return false;
        $a = explode("\0", rtrim($cmd, "\0"));
        return str_ends_with($a[count($a) - 2] ?? '', 'bin/trabajo.php') && ($a[count($a) - 1] ?? '') === (string) $id;
    }

    /** Corridas que quedaron "corriendo" con el proceso muerto */
    public static function limpiarHuerfanas(): void
    {
        foreach (DB::all("SELECT id, pid FROM corridas WHERE estado = 'corriendo'") as $c)
            if (!$c['pid'] || !file_exists('/proc/' . $c['pid'])) DB::update('corridas', (int) $c['id'], ['estado' => 'fallida', 'resumen' => 'El proceso terminó sin cerrar la corrida', 'fin' => date('Y-m-d H:i:s')]);
    }
}
