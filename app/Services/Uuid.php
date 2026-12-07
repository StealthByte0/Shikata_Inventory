<?php
namespace App\Services;

/** UUID de máquina: RHEL (product_uuid) y VMware (config.uuid) son el mismo valor con los 3 primeros grupos en orden de bytes invertido (SMBIOS ≥ 2.6). */
class Uuid
{
    public static function normal(?string $u): ?string
    {
        $u = strtolower(trim((string) $u));
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $u) ? $u : null;
    }

    /** 423eb3ae-9720-8505-… <-> aeb33e42-2097-0585-… */
    public static function invertido(?string $u): ?string
    {
        $u = self::normal($u); if (!$u) return null;
        $p = explode('-', $u);
        $rev = fn($h) => implode('', array_reverse(str_split($h, 2)));
        return implode('-', [$rev($p[0]), $rev($p[1]), $rev($p[2]), $p[3], $p[4]]);
    }

    /** Ambas formas, para buscar */
    public static function formas(?string $u): array
    {
        $u = self::normal($u);
        return $u ? array_values(array_unique([$u, self::invertido($u)])) : [];
    }
}
