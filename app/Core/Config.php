<?php
namespace App\Core;

class Config
{
    private static array $datos = [];

    public static function cargar(string $archivo): void
    {
        self::$datos = require $archivo;
    }

    /** Solo para pruebas / CLI */
    public static function set(string $clave, mixed $valor): void
    {
        $ref = &self::$datos;
        foreach (explode('.', $clave) as $k) $ref = &$ref[$k];
        $ref = $valor;
    }

    /** Config::get('ansible.ssh_host') */
    public static function get(string $clave, mixed $def = null): mixed
    {
        $v = self::$datos;
        foreach (explode('.', $clave) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) return $def;
            $v = $v[$k];
        }
        return $v;
    }
}
