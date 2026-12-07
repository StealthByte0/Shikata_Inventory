<?php
namespace App\Core;

use App\Core\Database as DB;

/** Cuenta (cliente) activa en la sesión. Admin ve todas; los demás solo las asignadas. */
class Cuenta
{
    public static function disponibles(): array
    {
        $u = Auth::usuario(); if (!$u) return [];
        return $u['rol'] === 'admin'
            ? DB::all('SELECT * FROM cuentas WHERE activa = 1 ORDER BY nombre')
            : DB::all('SELECT c.* FROM cuentas c JOIN usuario_cuenta uc ON uc.cuenta_id = c.id WHERE uc.usuario_id = ? AND c.activa = 1 ORDER BY c.nombre', [$u['id']]);
    }

    public static function actual(): ?array
    {
        static $c = false;
        if ($c !== false) return $c;
        $disp = self::disponibles();
        $ids = array_column($disp, 'id');
        $id = $_SESSION['cuenta_id'] ?? null;
        if (!in_array($id, $ids)) $id = $ids[0] ?? null;
        $_SESSION['cuenta_id'] = $id;
        foreach ($disp as $d) if ($d['id'] == $id) return $c = $d;
        return $c = null;
    }

    public static function id(): int
    {
        $c = self::actual();
        if (!$c) { flash('Primero crea o selecciona una cuenta.', 'info'); header('Location: ' . (Auth::puede('admin') ? '/admin/cuentas' : '/')); exit; }
        return (int) $c['id'];
    }

    public static function cambiar(int $id): bool
    {
        if (!in_array($id, array_column(self::disponibles(), 'id'))) return false;
        $_SESSION['cuenta_id'] = $id; return true;
    }
}
