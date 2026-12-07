<?php
namespace App\Core;

/**
 * Interface language (es | en). Spanish is the source language of the views; in English mode the
 * rendered HTML is translated by exact match of text nodes and of a few attributes against lang/en.php.
 * Data coming from servers or the database is not translated unless it equals a dictionary key.
 */
class I18n
{
    public const IDIOMAS = ['es' => 'Español', 'en' => 'English'];
    private const COOKIE = 'shikata_lang';
    private static ?array $dic = null;

    public static function idioma(): string
    {
        $c = $_COOKIE[self::COOKIE] ?? '';
        if (isset(self::IDIOMAS[$c])) return $c;
        // Sin preferencia guardada: la del navegador (español si lo pide, si no inglés)
        return preg_match('/^\s*es\b/i', (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'es')) ? 'es' : 'en';
    }

    public static function fijar(string $l): void
    {
        if (!isset(self::IDIOMAS[$l])) return;
        setcookie(self::COOKIE, $l, ['expires' => time() + 400 * 86400, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true]);
        $_COOKIE[self::COOKIE] = $l;
    }

    private static function dic(): array
    {
        return self::$dic ??= (is_file($f = BASE_PATH . '/lang/en.php') ? (array) require $f : []);
    }

    /** Traduce un texto suelto (para código PHP que arma mensajes) */
    public static function t(string $s): string
    {
        if (self::idioma() === 'es') return $s;
        return self::buscar($s) ?? $s;
    }

    private static function buscar(string $s): ?string
    {
        $d = self::dic();
        $k = preg_replace('/\s+/u', ' ', trim($s));
        if ($k === '') return null;
        if (isset($d[$k])) return $d[$k];
        // «12 servidor(es)», «3 · Algo»: número al inicio + texto conocido
        if (preg_match('/^([\d.,]+\s*(?:%\s*)?(?:·\s*)?)(.+)$/u', $k, $m) && isset($d[$m[2]])) return $m[1] . $d[$m[2]];
        // texto conocido + « (n)» o «: n» al final
        if (preg_match('/^(.+?)(\s*[(:]\s*[\d.,]+\)?)$/u', $k, $m) && isset($d[$m[1]])) return $d[$m[1]] . $m[2];
        return null;
    }

    /** Traduce el HTML ya armado; fuera de <script>, <style>, <pre>, <code> y <textarea> */
    public static function html(string $html): string
    {
        if (self::idioma() === 'es' || $html === '') return $html;
        $html = preg_replace('/<html lang="es"/', '<html lang="en"', $html, 1);
        $partes = preg_split('#(<(script|style|pre|code|textarea)\b.*?</\2>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        for ($i = 0, $n = count($partes); $i < $n; $i++) {
            $p = $partes[$i];
            if (preg_match('#^<(script|style|pre|code|textarea)\b#i', $p)) { $out .= $p; $i++; continue; }   // el grupo 2 (nombre de etiqueta) viene después
            // texto entre etiquetas
            $p = preg_replace_callback('/>([^<>]+)</u', function ($m) {
                $txt = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $tr = self::buscar($txt);
                if ($tr === null) return $m[0];
                preg_match('/^\s*/u', $m[1], $a); preg_match('/\s*$/u', $m[1], $z);
                return '>' . $a[0] . htmlspecialchars($tr, ENT_QUOTES, 'UTF-8') . $z[0] . '<';
            }, $p);
            // atributos visibles
            $p = preg_replace_callback('/\b(placeholder|title|aria-label|data-bs-title)="([^"]*)"/u', function ($m) {
                $tr = self::buscar(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                return $tr === null ? $m[0] : $m[1] . '="' . htmlspecialchars($tr, ENT_QUOTES, 'UTF-8') . '"';
            }, $p);
            $out .= $p;
        }
        return $out;
    }
}
