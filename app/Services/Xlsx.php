<?php
namespace App\Services;

/**
 * Excel (.xlsx) sin dependencias: varias hojas, encabezado con estilo, fila congelada, filtros, anchos ajustados,
 * números como números y textos largos sin romper. Uso:
 *   $x = new Xlsx('Título del libro');
 *   $x->hoja('Servidores', ['Servidor', 'RAM (GB)'], [['vhcomp2p03', 31.1], …], ['RAM (GB)' => 'num1']);
 *   $x->descargar('archivo.xlsx');
 * Tipos de columna: 'num' (entero), 'num1' (1 decimal), 'texto' (forzar texto: IPs, uuid…). Sin tipo: número si es numérico, si no texto.
 * Además: 'pct' (porcentaje 0–100 con escala de color rojo→ámbar→verde) y 'barra' (entero con barra de datos).
 * Una celda puede ser ['t' => texto, 'c' => success|warning|danger|info|primary|secondary|dark] para pintarla como «badge».
 * hoja(..., ['tab' => 'C81E2D']) colorea la pestaña. portada() y indice() arman la carátula y un índice con ligas.
 */
class Xlsx
{
    private array $hojas = [];
    private const BADGE = ['success' => 7, 'warning' => 8, 'danger' => 9, 'info' => 10, 'primary' => 11, 'secondary' => 12, 'dark' => 13, 'serio' => 8];

    public function __construct(private string $titulo = 'Shikata') {}

    /** Hoja de resumen: pares [etiqueta, valor] y, opcional, una tabla debajo */
    public function resumen(string $nombre, array $pares, array $encabezados = [], array $filas = []): self
    {
        $this->hojas[] = ['nombre' => $nombre, 'resumen' => $pares, 'enc' => $encabezados, 'filas' => $filas, 'tipos' => []];
        return $this;
    }

    public function hoja(string $nombre, array $encabezados, iterable $filas, array $tipos = [], array $opc = []): self
    {
        $f = []; foreach ($filas as $r) $f[] = array_values($r);
        $this->hojas[] = ['nombre' => $nombre, 'resumen' => null, 'enc' => $encabezados, 'filas' => $f, 'tipos' => $tipos, 'tab' => $opc['tab'] ?? null];
        return $this;
    }

    /** Carátula: título grande, subtítulo, líneas de contexto y tarjetas [etiqueta, valor, color] */
    public function portada(string $nombre, string $titulo, string $subtitulo, array $lineas, array $kpis, ?string $tab = 'C81E2D'): self
    {
        $this->hojas[] = ['nombre' => $nombre, 'portada' => compact('titulo', 'subtitulo', 'lineas', 'kpis'), 'resumen' => null, 'enc' => [], 'filas' => [], 'tipos' => [], 'tab' => $tab];
        return $this;
    }

    /** Índice: [[nombre de la hoja, descripción, registros?], …]; cada nombre es una liga a su hoja */
    public function indice(string $nombre, array $items, ?string $tab = '1F3864'): self
    {
        $this->hojas[] = ['nombre' => $nombre, 'indice' => $items, 'resumen' => null, 'enc' => [], 'filas' => [], 'tipos' => [], 'tab' => $tab];
        return $this;
    }

    private static function col(int $i): string { $s = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s; return $s; }
    private static function x(string $t): string { return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $t), ENT_XML1 | ENT_QUOTES, 'UTF-8'); }

    /** Nombre de hoja válido y único (máx. 31, sin []:*?/\) */
    private function nombreHoja(string $n, array &$usados): string
    {
        $n = mb_substr(trim(preg_replace('#[\[\]:*?/\\\\]#', ' ', $n)) ?: 'Hoja', 0, 31); $b = $n; $k = 2;
        while (isset($usados[mb_strtolower($n)])) $n = mb_substr($b, 0, 27) . ' (' . $k++ . ')';
        $usados[mb_strtolower($n)] = 1; return $n;
    }

    private function celda(string $ref, mixed $v, ?string $tipo, int $estilo = 0): string
    {
        if (is_array($v)) { $estilo = self::BADGE[$v['c'] ?? ''] ?? $estilo; $v = $v['t'] ?? ''; $tipo = 'texto'; }
        if ($v === null || $v === '') return '';
        if ($tipo === 'pct' && is_numeric($v)) return "<c r=\"$ref\" s=\"6\"><v>" . round((float) $v, 1) . '</v></c>';
        if ($tipo === 'barra') $tipo = 'num';
        $s = $estilo ? " s=\"$estilo\"" : '';
        if ($tipo !== 'texto' && (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $v)))) {
            $st = $tipo === 'num1' ? ' s="3"' : ($estilo ? $s : '');
            return "<c r=\"$ref\"$st><v>" . ($tipo === 'num1' ? round((float) $v, 1) : $v) . '</v></c>';
        }
        return "<c r=\"$ref\" t=\"inlineStr\"$s><is><t xml:space=\"preserve\">" . self::x((string) $v) . '</t></is></c>';
    }

    private function xmlHoja(array $h, array $nombres = []): string
    {
        if (isset($h['portada'])) return $this->xmlPortada($h);
        if (isset($h['indice'])) return $this->xmlIndice($h, $nombres);
        $filasXml = []; $anchos = [];
        $medir = function (int $c, mixed $v) use (&$anchos) {
            if (is_array($v)) $v = $v['t'] ?? '';
            $l = max(array_map(fn($x) => mb_strlen($x), explode("\n", (string) $v)) ?: [0]);
            $anchos[$c] = min(60, max($anchos[$c] ?? 8, $l + 2));
        };
        $r = 1; $inicioTabla = 1;
        if ($h['resumen'] !== null) {
            $filasXml[] = '<row r="1">' . $this->celda('A1', $this->titulo, 'texto', 4) . '</row>'; $medir(0, ''); $r = 3;
            foreach ($h['resumen'] as [$k, $v]) {
                $filasXml[] = "<row r=\"$r\">" . $this->celda("A$r", $k, 'texto', 5) . $this->celda("B$r", $v, null) . '</row>';
                $medir(0, $k); $medir(1, $v); $r++;
            }
            $r++;
            $inicioTabla = $r;
        }
        if ($h['enc']) {
            $cells = ''; foreach ($h['enc'] as $c => $t) { $cells .= $this->celda(self::col($c) . $r, $t, 'texto', 1); $medir($c, $t); }
            $filasXml[] = "<row r=\"$r\">$cells</row>";
            $tipos = []; foreach ($h['enc'] as $c => $t) $tipos[$c] = $h['tipos'][$t] ?? null;
            foreach ($h['filas'] as $fila) {
                $r++; $cells = '';
                foreach (array_values($fila) as $c => $v) { $cells .= $this->celda(self::col($c) . $r, $v, $tipos[$c] ?? null, ($tipos[$c] ?? null) === 'texto' ? 2 : 0); $medir($c, $v); }
                $filasXml[] = "<row r=\"$r\">$cells</row>";
            }
        }
        $cols = ''; ksort($anchos); foreach ($anchos as $c => $w) $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . "\" width=\"$w\" customWidth=\"1\"/>";
        $ultima = $h['enc'] ? self::col(count($h['enc']) - 1) : 'B';
        $congelar = $h['enc'] && $h['resumen'] === null ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' : '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';
        $filtro = $h['enc'] ? '<autoFilter ref="A' . $inicioTabla . ':' . $ultima . max($inicioTabla, $r) . '"/>' : '';
        // % con escala de color y conteos con barra de datos
        $cond = ''; $prio = 1;
        if ($h['enc'] && $r > $inicioTabla) foreach ($h['enc'] as $c => $t) {
            $tp = $h['tipos'][$t] ?? null; if (!in_array($tp, ['pct', 'barra'], true)) continue;
            $rango = self::col($c) . ($inicioTabla + 1) . ':' . self::col($c) . $r;
            $cond .= "<conditionalFormatting sqref=\"$rango\"><cfRule type=\"" . ($tp === 'pct' ? 'colorScale' : 'dataBar') . "\" priority=\"" . $prio++ . '">'
                . ($tp === 'pct'
                    ? '<colorScale><cfvo type="num" val="60"/><cfvo type="num" val="80"/><cfvo type="num" val="95"/><color rgb="FFF8696B"/><color rgb="FFFFD966"/><color rgb="FF63BE7B"/></colorScale>'
                    : '<dataBar><cfvo type="min"/><cfvo type="max"/><color rgb="FF5B9BD5"/></dataBar>')
                . '</cfRule></conditionalFormatting>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . self::tab($h) . $congelar . '<sheetFormatPr defaultRowHeight="15"/>' . ($cols ? "<cols>$cols</cols>" : '') . '<sheetData>' . implode('', $filasXml) . '</sheetData>' . $filtro . $cond . '</worksheet>';
    }

    private static function tab(array $h): string { return !empty($h['tab']) ? '<sheetPr><tabColor rgb="FF' . strtoupper($h['tab']) . '"/></sheetPr>' : ''; }

    private function xmlPortada(array $h): string
    {
        $p = $h['portada']; $f = [];
        $f[] = '<row r="2" ht="36" customHeight="1">' . $this->celda('B2', $p['titulo'], 'texto', 14) . '</row>';
        $f[] = '<row r="3" ht="20" customHeight="1">' . $this->celda('B3', $p['subtitulo'], 'texto', 15) . '</row>';
        $r = 5;
        foreach ($p['lineas'] as $l) { $f[] = "<row r=\"$r\">" . $this->celda("B$r", $l, 'texto', 0) . '</row>'; $r++; }
        $r++;
        $f[] = "<row r=\"$r\" ht=\"20\" customHeight=\"1\">" . $this->celda("B$r", 'Indicador', 'texto', 18) . $this->celda("C$r", 'Valor', 'texto', 18) . $this->celda("D$r", 'Detalle', 'texto', 18) . '</row>';
        foreach ($p['kpis'] as $k) {
            $r++;
            $f[] = "<row r=\"$r\" ht=\"22\" customHeight=\"1\">" . $this->celda("B$r", $k[0], 'texto', 5)
                . $this->celda("C$r", ['t' => (string) $k[1], 'c' => $k[2] ?? 'secondary'], 'texto') . $this->celda("D$r", $k[3] ?? '', 'texto', 0) . '</row>';
        }
        $r += 2;
        $f[] = "<row r=\"$r\">" . $this->celda("B$r", 'Información confidencial · uso interno · generado por Shikata el ' . date('Y-m-d H:i'), 'texto', 15) . '</row>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . self::tab($h) . '<sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews><sheetFormatPr defaultRowHeight="15"/>'
            . '<cols><col min="1" max="1" width="3" customWidth="1"/><col min="2" max="2" width="46" customWidth="1"/><col min="3" max="3" width="22" customWidth="1"/><col min="4" max="4" width="70" customWidth="1"/></cols>'
            . '<sheetData>' . implode('', $f) . '</sheetData></worksheet>';
    }

    private function xmlIndice(array $h, array $nombres): string
    {
        $f = ['<row r="2" ht="28" customHeight="1">' . $this->celda('B2', 'Índice del reporte', 'texto', 14) . '</row>',
              '<row r="4" ht="20" customHeight="1">' . $this->celda('B4', 'Hoja', 'texto', 18) . $this->celda('C4', 'Qué contiene', 'texto', 18) . $this->celda('D4', 'Registros', 'texto', 18) . '</row>'];
        $links = ''; $r = 4;
        foreach ($h['indice'] as $it) {
            $r++;
            $hoja = $nombres[mb_strtolower($it[0])] ?? $it[0];
            $f[] = "<row r=\"$r\">" . $this->celda("B$r", $hoja, 'texto', 16) . $this->celda("C$r", $it[1] ?? '', 'texto', 0) . $this->celda("D$r", $it[2] ?? null, 'num', 0) . '</row>';
            $links .= "<hyperlink ref=\"B$r\" location=\"'" . self::x(str_replace("'", "''", $hoja)) . "'!A1\" display=\"" . self::x($hoja) . '"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . self::tab($h) . '<sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews><sheetFormatPr defaultRowHeight="15"/>'
            . '<cols><col min="1" max="1" width="3" customWidth="1"/><col min="2" max="2" width="34" customWidth="1"/><col min="3" max="3" width="90" customWidth="1"/><col min="4" max="4" width="12" customWidth="1"/></cols>'
            . '<sheetData>' . implode('', $f) . '</sheetData>' . ($links ? "<hyperlinks>$links</hyperlinks>" : '') . '</worksheet>';
    }

    public function guardar(string $archivo): void
    {
        $z = new \ZipArchive();
        if ($z->open($archivo, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) throw new \RuntimeException('No se pudo crear el Excel.');
        $usados = []; $wb = ''; $rels = ''; $ct = ''; $defs = '';
        $noms = []; $mapa = [];
        foreach ($this->hojas as $i => $h) { $noms[$i] = $this->nombreHoja($h['nombre'], $usados); $mapa[mb_strtolower($h['nombre'])] ??= $noms[$i]; }
        foreach ($this->hojas as $i => $h) {
            $n = $i + 1; $nom = $noms[$i];
            $z->addFromString("xl/worksheets/sheet$n.xml", $this->xmlHoja($h, $mapa));
            $wb .= '<sheet name="' . self::x($nom) . "\" sheetId=\"$n\" r:id=\"rId$n\"/>";
            $rels .= "<Relationship Id=\"rId$n\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet$n.xml\"/>";
            $ct .= "<Override PartName=\"/xl/worksheets/sheet$n.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            if ($h['enc']) {   // nombre definido del filtro (Excel lo necesita para mostrarlo)
                $ini = $h['resumen'] !== null ? count($h['resumen']) + 4 : 1;
                $defs .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">\'' . self::x(str_replace("'", "''", $nom)) . '\'!$A$' . $ini . ':$' . self::col(count($h['enc']) - 1) . '$' . ($ini + count($h['filas'])) . '</definedName>';
            }
        }
        $n = count($this->hojas);
        $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>' . $ct . '</Types>');
        $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>');
        $z->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::x($this->titulo) . '</dc:title><dc:creator>Shikata</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
        $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . "<sheets>$wb</sheets>" . ($defs ? "<definedNames>$defs</definedNames>" : '') . '</workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels
            . '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        // Estilos: 0 normal · 1 encabezado · 2 texto (@) · 3 número 1 decimal · 4 título · 5 etiqueta en negritas · 6 porcentaje
        // 7–13 «badges» (success, warning, danger, info, primary, secondary, dark) · 14 título de portada · 15 subtítulo · 16 liga · 17 número grande · 18 encabezado oscuro
        $badges = [['D1E7DD', '0F5132'], ['FFECB5', '664D03'], ['F8D7DA', '842029'], ['CFF4FC', '055160'], ['CFE2FF', '084298'], ['E2E3E5', '2B2F32'], ['CED4DA', '212529']];
        $fonts = '<font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><b/><sz val="10"/><name val="Calibri"/></font>';
        foreach ($badges as [, $t]) $fonts .= "<font><b/><sz val=\"10\"/><color rgb=\"FF$t\"/><name val=\"Calibri\"/></font>";                       // 4–10
        $fonts .= '<font><b/><sz val="22"/><color rgb="FFC81E2D"/><name val="Calibri"/></font>'                                                     // 11 título portada
            . '<font><i/><sz val="11"/><color rgb="FF6C757D"/><name val="Calibri"/></font>'                                                           // 12 subtítulo
            . '<font><u/><sz val="10"/><color rgb="FF0563C1"/><name val="Calibri"/></font>'                                                           // 13 liga
            . '<font><b/><sz val="14"/><color rgb="FF1F3864"/><name val="Calibri"/></font>';                                                           // 14 número grande
        $fills = '<fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1F3864"/><bgColor indexed="64"/></patternFill></fill>';
        foreach ($badges as [$b]) $fills .= "<fill><patternFill patternType=\"solid\"><fgColor rgb=\"FF$b\"/><bgColor indexed=\"64\"/></patternFill></fill>";   // 3–9
        $fills .= '<fill><patternFill patternType="solid"><fgColor rgb="FF11131A"/><bgColor indexed="64"/></patternFill></fill>';                  // 10 noche
        $xfs = '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . '<xf numFmtId="165" fontId="3" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyAlignment="1"><alignment horizontal="center"/></xf>';
        foreach ($badges as $k => $_) $xfs .= '<xf numFmtId="49" fontId="' . (4 + $k) . '" fillId="' . (3 + $k) . '" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>';
        $xfs .= '<xf numFmtId="0" fontId="11" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="12" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="13" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="14" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="1" fillId="10" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>';
        $z->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2"><numFmt numFmtId="164" formatCode="0.0"/><numFmt numFmtId="165" formatCode="0.0&quot; %&quot;"/></numFmts>'
            . '<fonts count="15">' . $fonts . '</fonts><fills count="11">' . $fills . '</fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color rgb="FF8EA9DB"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="19">' . $xfs . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
        $z->close();
    }

    public function descargar(string $nombre): never
    {
        $tmp = tempnam(sys_get_temp_dir(), 'atlx');
        try {
            $this->guardar($tmp);
            Firmas::registrar($tmp, $nombre);   // firma híbrida ML-DSA-65 + Ed25519
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $nombre . '"');
            header('Content-Length: ' . filesize($tmp));
            readfile($tmp);
        } finally { @unlink($tmp); }
        exit;
    }
}
