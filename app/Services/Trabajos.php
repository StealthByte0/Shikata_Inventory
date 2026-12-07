<?php
namespace App\Services;

use App\Core\{Auth, Database as DB};

class Trabajos
{
    public static function lanzar(int $cuenta, string $tipo, array $param = []): int
    {
        if ($id = DB::val("SELECT id FROM corridas WHERE cuenta_id = ? AND estado IN ('en_cola','corriendo')", [$cuenta]))
            throw new \RuntimeException("Ya hay una corrida en curso en esta cuenta (#$id). Espera a que termine.");
        $id = DB::insert('corridas', ['cuenta_id' => $cuenta, 'tipo' => $tipo, 'parametros' => json_encode($param), 'usuario_id' => Auth::usuario()['id'] ?? null]);
        @mkdir(BASE_PATH . '/storage/corridas', 0700, true);
        $env = getenv('ATALAYA_DB') ? 'ATALAYA_DB=' . escapeshellarg(getenv('ATALAYA_DB')) . ' ' : '';
        exec($env . 'setsid ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/bin/trabajo.php') . " $id > /dev/null 2>&1 &");
        Auth::evento('corrida', "$tipo #$id");
        return $id;
    }

    /** Corridas que quedaron "corriendo" con el proceso muerto */
    public static function limpiarHuerfanas(): void
    {
        foreach (DB::all("SELECT id, pid FROM corridas WHERE estado = 'corriendo'") as $c)
            if (!$c['pid'] || !file_exists('/proc/' . $c['pid'])) DB::update('corridas', (int) $c['id'], ['estado' => 'fallida', 'resumen' => 'El proceso terminó sin cerrar la corrida', 'fin' => date('Y-m-d H:i:s')]);
    }
}
