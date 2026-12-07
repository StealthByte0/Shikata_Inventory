<?php
namespace App\Services;

/**
 * Excel (.xlsx) sin dependencias: varias hojas, encabezado con estilo, fila congelada, filtros, anchos ajustados,
 * números como números y textos largos sin romper. Uso:
 *   $x = new Xlsx('Título del libro');
 *   $x->hoja('Servidores', ['Servidor', 'RAM (GB)'], [['vhcomp2p03', 31.1], …], ['RAM (GB)' => 'num1']);
 *   $x->descargar('archivo.xlsx');
 * Tipos de columna: 'num' (entero), 'num1' (1 decimal), 'texto' (forzar texto: IPs, uuid…). Sin tipo: número si es numérico, si no texto.
 */
class Xlsx
{
    private array $hojas = [];

    public function __construct(private string $titulo = 'Shikata') {}

    /** Hoja de resumen: pares [etiqueta, valor] y, opcional, una tabla debajo */
    public function resumen(string $nombre, array $pares, array $encabezados = [], array $filas = []): self
    {
        $this->hojas[] = ['nombre' => $nombre, 'resumen' => $pares, 'enc' => $encabezados, 'filas' => $filas, 'tipos' => []];
        return $this;
    }

    public function hoja(string $nombre, array $encabezados, iterable $filas, array $tipos = []): self
    {
        $f = []; foreach ($filas as $r) $f[] = array_values($r);
        $this->hojas[] = ['nombre' => $nombre, 'resumen' => null, 'enc' => $encabezados, 'filas' => $f, 'tipos' => $tipos];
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
        if ($v === null || $v === '') return '';
        $s = $estilo ? " s=\"$estilo\"" : '';
        if ($tipo !== 'texto' && (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $v)))) {
            $st = $tipo === 'num1' ? ' s="3"' : ($estilo ? $s : '');
            return "<c r=\"$ref\"$st><v>" . ($tipo === 'num1' ? round((float) $v, 1) : $v) . '</v></c>';
        }
        return "<c r=\"$ref\" t=\"inlineStr\"$s><is><t xml:space=\"preserve\">" . self::x((string) $v) . '</t></is></c>';
    }

    private function xmlHoja(array $h): string
    {
        $filasXml = []; $anchos = [];
        $medir = function (int $c, mixed $v) use (&$anchos) {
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
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . $congelar . '<sheetFormatPr defaultRowHeight="15"/>' . ($cols ? "<cols>$cols</cols>" : '') . '<sheetData>' . implode('', $filasXml) . '</sheetData>' . $filtro . '</worksheet>';
    }

    public function guardar(string $archivo): void
    {
        $z = new \ZipArchive();
        if ($z->open($archivo, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) throw new \RuntimeException('No se pudo crear el Excel.');
        $usados = []; $wb = ''; $rels = ''; $ct = ''; $defs = '';
        foreach ($this->hojas as $i => $h) {
            $n = $i + 1; $nom = $this->nombreHoja($h['nombre'], $usados);
            $z->addFromString("xl/worksheets/sheet$n.xml", $this->xmlHoja($h));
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
        // Estilos: 0 normal · 1 encabezado (negritas blancas, fondo azul oscuro, borde) · 2 texto (@) · 3 número 1 decimal · 4 título · 5 etiqueta en negritas
        $z->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="0.0"/></numFmts>'
            . '<fonts count="4"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><b/><sz val="10"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1F3864"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color rgb="FF8EA9DB"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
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
