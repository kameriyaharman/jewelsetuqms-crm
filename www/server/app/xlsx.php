<?php
/** Minimal XLSX reader/writer using ZipArchive + SimpleXML (no Composer needed on shared hosting). */
/** Path of the first worksheet inside the zip. */
function xlsx_sheet_path(ZipArchive $z): string {
    $sheet = 'xl/worksheets/sheet1.xml';
    if (($wb = $z->getFromName('xl/workbook.xml')) !== false && ($rels = $z->getFromName('xl/_rels/workbook.xml.rels')) !== false) {
        $w = simplexml_load_string($wb);
        $first = $w->sheets->sheet[0] ?? null;
        if ($first) {
            $rid = (string)$first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $rx = simplexml_load_string($rels);
            foreach ($rx->Relationship as $r) if ((string)$r['Id'] === $rid) { $t = (string)$r['Target']; $sheet = str_starts_with($t, '/') ? ltrim($t, '/') : 'xl/' . $t; }
        }
    }
    return $sheet;
}
function xlsx_rel_target(string $base, string $target): string {
    if (str_starts_with($target, '/')) return ltrim($target, '/');
    $parts = explode('/', dirname($base));
    foreach (explode('/', $target) as $seg) { if ($seg === '..') array_pop($parts); elseif ($seg !== '.' && $seg !== '') $parts[] = $seg; }
    return implode('/', $parts);
}
function xlsx_rels(ZipArchive $z, string $part): array {
    $rp = dirname($part) . '/_rels/' . basename($part) . '.rels'; $out = [];
    if (($x = $z->getFromName($rp)) === false) return $out;
    foreach (simplexml_load_string($x)->Relationship as $r) $out[(string)$r['Id']] = ['type' => basename((string)$r['Type']), 'target' => xlsx_rel_target($part, (string)$r['Target'])];
    return $out;
}
/**
 * Read the first sheet keeping real row numbers (1-based) plus the pictures placed on it.
 * Returns ['rows' => [rowNo => [cells...]], 'images' => [['row' => 1-based top row, 'row2' => bottom row, 'col' => 0-based col, 'ext' => 'jpg', 'data' => bytes], ...]]
 */
function xlsx_read_full(string $file): array {
    $z = new ZipArchive();
    if ($z->open($file) !== true) throw new RuntimeException('Not a valid .xlsx file');
    $ss = [];
    if (($x = $z->getFromName('xl/sharedStrings.xml')) !== false) {
        $sx = simplexml_load_string($x);
        foreach ($sx->si as $si) {
            if (isset($si->t)) $ss[] = (string)$si->t;
            else { $t = ''; foreach ($si->r as $r) $t .= (string)$r->t; $ss[] = $t; }
        }
    }
    $sheet = xlsx_sheet_path($z);
    $xml = $z->getFromName($sheet);
    if ($xml === false) { $z->close(); throw new RuntimeException('Worksheet not found'); }
    $sx = simplexml_load_string($xml);
    $rows = []; $vmCells = []; $dispCells = []; $ht = [];
    $defH = (float)($sx->sheetFormatPr['defaultRowHeight'] ?? 15) ?: 15;
    foreach ($sx->sheetData->row as $row) {
        $r = []; $rn = (int)$row['r']; if ($rn && isset($row['ht'])) $ht[$rn] = (float)$row['ht'];
        foreach ($row->c as $c) {
            $ref = (string)$c['r']; preg_match('/^([A-Z]+)(\d+)/', $ref, $m); $col = 0;
            foreach (str_split($m[1]) as $ch) $col = $col * 26 + (ord($ch) - 64);
            if (!$rn) $rn = (int)$m[2];
            $t = (string)$c['t']; $v = isset($c->v) ? (string)$c->v : '';
            $fx = isset($c->f) ? (string)$c->f : '';
            if ($fx !== '' && preg_match('/DISPIMG\(\s*"([^"]+)"/i', $fx, $dm)) { $dispCells[] = ['row' => $rn ?: (int)$m[2], 'col' => $col - 1, 'id' => $dm[1]]; $v = ''; $t = ''; }   // WPS Office picture in cell
            elseif ($fx !== '' && preg_match('/IMAGE\(\s*"(https?:[^"]+)"/i', $fx, $dm)) { $v = $dm[1]; $t = ''; }   // =IMAGE("https://…") → keep the link
            if (isset($c['vm'])) { $vmCells[] = ['row' => $rn ?: (int)$m[2], 'col' => $col - 1, 'vm' => (int)$c['vm']]; if ($t === 'e') $v = ''; }   // picture placed IN the cell (Excel 365)
            if ($t === 's') $v = $ss[(int)$v] ?? '';
            elseif ($t === 'inlineStr') $v = (string)($c->is->t ?? '');
            if ($col <= 200) $r[$col - 1] = trim($v);
        }
        if ($r && array_filter($r, fn($x) => $x !== '')) { $max = max(array_keys($r)); $line = []; for ($k = 0; $k <= $max; $k++) $line[] = $r[$k] ?? ''; $rows[$rn] = $line; }
    }
    // pictures: sheet -> drawing -> anchors -> media
    $images = []; $skipped = [];
    // vertical position in points → which row the picture's centre falls in (so a photo that starts a little above / below still lands on its own row)
    $rowTop = function (int $r) use ($ht, $defH) { $y = 0.0; for ($i = 1; $i < $r; $i++) $y += $ht[$i] ?? $defH; return $y; };
    $rowAt = function (float $y) use ($ht, $defH) { $r = 1; $acc = 0.0; while ($r < 100000) { $h = $ht[$r] ?? $defH; if ($acc + $h > $y) return $r; $acc += $h; $r++; } return $r; };
    $toImg = function (string $data, string $ext) use (&$skipped) {
        $ext = strtolower($ext); if ($ext === 'jpeg') $ext = 'jpg';
        // trust the bytes over the file name (some tools save PNG / JPEG data under another extension)
        if (str_starts_with($data, "\x89PNG")) $ext = 'png'; elseif (str_starts_with($data, "\xFF\xD8")) $ext = 'jpg'; elseif (str_starts_with($data, 'GIF8')) $ext = 'gif'; elseif (str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP') $ext = 'webp'; elseif (str_starts_with($data, 'BM')) $ext = 'bmp';
        if ($ext === 'bmp' && function_exists('imagecreatefrombmp')) { $tmp = tempnam(sys_get_temp_dir(), 'bmp'); file_put_contents($tmp, $data);
            if ($gd = @imagecreatefrombmp($tmp)) { ob_start(); imagepng($gd); $data = ob_get_clean(); $ext = 'png'; } @unlink($tmp); }
        if (!in_array($ext, ['jpg', 'png', 'webp', 'gif'], true)) { $skipped[] = $ext; return null; }
        return [$data, $ext];
    };
    foreach (xlsx_rels($z, $sheet) as $rel) {
        if ($rel['type'] !== 'drawing' || ($dx = $z->getFromName($rel['target'])) === false) continue;
        $drels = xlsx_rels($z, $rel['target']);
        $d = simplexml_load_string($dx); $ns = $d->getNamespaces(true);
        $xdr = $ns['xdr'] ?? 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing';
        foreach ($d->children($xdr) as $anchor) {
            $from = $anchor->children($xdr)->from; $to = $anchor->children($xdr)->to;
            $ax = $anchor->asXML();
            if (!preg_match('/r:embed="([^"]+)"/', $ax, $m) || empty($drels[$m[1]])) continue;
            if (!$from) {   // absoluteAnchor: position in EMU from the sheet's top-left
                $pos = $anchor->children($xdr)->pos; $ext3 = $anchor->children($xdr)->ext; if (!$pos) continue;
                $y1 = (int)$pos->attributes()['y'] / 12700; $y2 = $y1 + ($ext3 ? (int)$ext3->attributes()['cy'] / 12700 : 40);
                $media = $drels[$m[1]]['target']; $data = $z->getFromName($media); if ($data === false || !($cv = $toImg($data, pathinfo($media, PATHINFO_EXTENSION)))) continue;
                $colA = 0; $images[] = ['row' => $rowAt($y1), 'row2' => $rowAt($y2), 'center' => $rowAt(($y1 + $y2) / 2), 'col' => $colA, 'ext' => $cv[1], 'data' => $cv[0]]; continue;
            }
            $media = $drels[$m[1]]['target']; $data = $z->getFromName($media); if ($data === false) continue;
            if (!($cv = $toImg($data, pathinfo($media, PATHINFO_EXTENSION)))) continue; [$data, $ext] = $cv;
            $F = $from->children($xdr); $r1 = (int)$F->row + 1; $r2 = $to ? (int)$to->children($xdr)->row + 1 : $r1;
            $y1 = $rowTop($r1) + (int)$F->rowOff / 12700;
            if ($to) { $T = $to->children($xdr); $y2 = $rowTop($r2) + (int)$T->rowOff / 12700; }
            else { $ext2 = $anchor->children($xdr)->ext; $cy = $ext2 ? (int)($ext2->attributes()['cy'] ?? 0) : 0; $y2 = $y1 + ($cy ? $cy / 12700 : 40); }
            $images[] = ['row' => $r1, 'row2' => $r2, 'center' => $rowAt(($y1 + $y2) / 2), 'col' => (int)$F->col, 'ext' => $ext, 'data' => $data];
        }
    }
    // pictures placed in cells (Excel 365 "Place in Cell"): cell vm → metadata → rich value → image relation → media
    if ($vmCells && ($rv = $z->getFromName('xl/richData/rdrichvalue.xml')) !== false) {
        $rels = []; if (($rx = $z->getFromName('xl/richData/richValueRel.xml')) !== false) { $rrels = xlsx_rels($z, 'xl/richData/richValueRel.xml');
            if (preg_match_all('/<rel\b[^>]*r:id="([^"]+)"/', $rx, $mm)) foreach ($mm[1] as $i => $rid) $rels[$i] = $rrels[$rid]['target'] ?? null; }
        $keyPos = []; if (($st = $z->getFromName('xl/richData/rdrichvaluestructure.xml')) !== false && preg_match_all('/<s\b[^>]*>(.*?)<\/s>/s', $st, $ss2))
            foreach ($ss2[1] as $si => $body) { preg_match_all('/<k\b[^>]*n="([^"]+)"/', $body, $kk); $keyPos[$si] = array_search('_rvRel:LocalImageIdentifier', $kk[1], true); }
        $vals = []; if (preg_match_all('/<rv\b[^>]*s="(\d+)"[^>]*>(.*?)<\/rv>/s', $rv, $rr)) foreach ($rr[2] as $i => $body) { preg_match_all('/<v\b[^>]*>(.*?)<\/v>/s', $body, $vv); $p = $keyPos[(int)$rr[1][$i]] ?? 0; $vals[$i] = (int)($vv[1][$p === false ? 0 : $p] ?? -1); }
        $vmToRv = []; if (($md = $z->getFromName('xl/metadata.xml')) !== false) {
            $fut = []; if (preg_match('/<futureMetadata\b[^>]*name="XLRICHVALUE"[^>]*>(.*?)<\/futureMetadata>/s', $md, $fm) && preg_match_all('/<xlrd:rvb\b[^>]*i="(\d+)"/', $fm[1], $fi)) $fut = array_map('intval', $fi[1]);
            if (preg_match('/<valueMetadata\b[^>]*>(.*?)<\/valueMetadata>/s', $md, $vmd) && preg_match_all('/<bk>\s*<rc\b[^>]*v="(\d+)"/', $vmd[1], $bk)) foreach ($bk[1] as $i => $v) $vmToRv[$i + 1] = $fut[(int)$v] ?? (int)$v;
        }
        foreach ($vmCells as $cv) {
            $ri = $vmToRv[$cv['vm']] ?? ($cv['vm'] - 1); $relI = $vals[$ri] ?? null; $media = $relI !== null ? ($rels[$relI] ?? null) : null;
            if (!$media || ($data = $z->getFromName($media)) === false) continue;
            if (!($c2 = $toImg($data, pathinfo($media, PATHINFO_EXTENSION)))) continue;
            $images[] = ['row' => $cv['row'], 'row2' => $cv['row'], 'center' => $cv['row'], 'col' => $cv['col'], 'ext' => $c2[1], 'data' => $c2[0], 'incell' => true];
        }
    }
    // WPS Office "embed picture in cell": =DISPIMG("ID_…") → xl/cellimages.xml (pic name = ID) → rels → media
    if ($dispCells && ($ci = $z->getFromName('xl/cellimages.xml')) !== false) {
        $crels = xlsx_rels($z, 'xl/cellimages.xml'); $byId = [];
        if (preg_match_all('/<(?:\w+:)?pic\b.*?<\/(?:\w+:)?pic>/s', $ci, $pp)) foreach ($pp[0] as $pic)
            if (preg_match('/<(?:\w+:)?cNvPr\b[^>]*name="([^"]+)"/', $pic, $nm) && preg_match('/r:embed="([^"]+)"/', $pic, $em) && !empty($crels[$em[1]])) $byId[$nm[1]] = $crels[$em[1]]['target'];
        foreach ($dispCells as $dc) {
            $media = $byId[$dc['id']] ?? null; if (!$media || ($data = $z->getFromName($media)) === false) continue;
            if (!($c2 = $toImg($data, pathinfo($media, PATHINFO_EXTENSION)))) continue;
            $images[] = ['row' => $dc['row'], 'row2' => $dc['row'], 'center' => $dc['row'], 'col' => $dc['col'], 'ext' => $c2[1], 'data' => $c2[0], 'incell' => true];
        }
    }
    $z->close();
    return ['rows' => $rows, 'images' => $images, 'skipped_images' => array_count_values($skipped)];
}
function xlsx_read(string $file): array { return array_values(xlsx_read_full($file)['rows']); }
function csv_read(string $file): array {
    $rows = []; $h = fopen($file, 'r');
    $first = fgets($h); rewind($h); $delim = substr_count((string)$first, ';') > substr_count((string)$first, ',') ? ';' : ',';
    while (($r = fgetcsv($h, 0, $delim, '"', '\\')) !== false) { if ($r === [null]) continue; $rows[] = array_map(fn($x) => trim((string)$x, " \t\xEF\xBB\xBF"), $r); }
    fclose($h); return $rows;
}
function excel_date($v): ?string {
    if ($v === '' || $v === null) return null;
    if (is_numeric($v) && $v > 20000 && $v < 80000) return date('Y-m-d', (int)(($v - 25569) * 86400));
    $t = strtotime(str_replace('/', '-', (string)$v)); return $t ? date('Y-m-d', $t) : null;
}
/** Write a simple single-sheet xlsx with a bold header row. */
/** $opt: widths [colIndex => width], lists [colIndex => [values]] (in-cell dropdown for rows 2..1000), wrap [colIndex] */
function xlsx_write(array $rows, string $sheetName = 'Sheet1', array $opt = []): string {
    $esc = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $colL = function ($i) { $s = ''; $i++; while ($i > 0) { $m = ($i - 1) % 26; $s = chr(65 + $m) . $s; $i = intdiv($i - 1, 26); } return $s; };
    $data = '';
    foreach ($rows as $ri => $r) {
        $data .= '<row r="' . ($ri + 1) . '">';
        foreach (array_values($r) as $ci => $v) {
            $ref = $colL($ci) . ($ri + 1); $st = $ri === 0 ? ' s="1"' : '';
            $data .= (is_int($v) || is_float($v)) ? "<c r=\"$ref\"$st><v>$v</v></c>" : "<c r=\"$ref\" t=\"inlineStr\"$st><is><t>" . $esc($v) . '</t></is></c>';
        }
        $data .= '</row>';
    }
    $cols = '<cols>' . implode('', array_map(fn($i) => '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . ($opt['widths'][$i] ?? 16) . '" customWidth="1"/>', array_keys(array_values($rows[0] ?? [])))) . '</cols>';
    $dv = '';
    if (!empty($opt['lists'])) { $dv = '<dataValidations count="' . count($opt['lists']) . '">';
        foreach ($opt['lists'] as $ci => $vals) $dv .= '<dataValidation type="list" allowBlank="1" showErrorMessage="0" sqref="' . $colL($ci) . '2:' . $colL($ci) . '1000"><formula1>' . $esc('"' . implode(',', array_map(fn($v) => str_replace(',', ' ', $v), $vals)) . '"') . '</formula1></dataValidation>';
        $dv .= '</dataValidations>'; }
    $tmp = tempnam(sys_get_temp_dir(), 'xl'); $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $esc($sheetName) . '" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $z->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0F3D45"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf/><xf fontId="1" fillId="2" applyFont="1" applyFill="1"/></cellXfs></styleSheet>');
    $z->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $cols . '<sheetData>' . $data . '</sheetData>' . $dv . '</worksheet>');
    $z->close(); $out = file_get_contents($tmp); unlink($tmp); return $out;
}
const IMPORT_COLS = ['Vendor', 'PO No', 'SKU', 'Image', 'Client Style Ref', 'Stone', 'Setting', 'Product', 'Order qty', 'Ready qty', 'QC scope', 'Metal', 'Plating', 'Weight', 'Length', 'Lock', 'Stamping', 'Requested date', 'Spec file', 'Other Instructions / Special Remarks'];
const SETTING_TYPES = ['Prong', 'Bezel', 'Pave', 'Micro-Pave', 'Channel', 'Flush / Gypsy', 'Wax Setting', 'Invisible', 'Tension', '—'];

/**
 * Multi-sheet .xlsx writer. $sheets = ['Sheet name' => rows]. Row $hdr of each sheet is the column header.
 * Styling: row 0 = title, a single-cell UPPERCASE row = section title (next row is a header), TOTAL rows bold on gold.
 */
function xlsx_book(array $sheets, int $hdr = 0): string {
    $esc = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $colL = function ($i) { $s = ''; $i++; while ($i > 0) { $m = ($i - 1) % 26; $s = chr(65 + $m) . $s; $i = intdiv($i - 1, 26); } return $s; };
    $tmp = tempnam(sys_get_temp_dir(), 'xl'); $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);
    $ov = ''; $wb = ''; $rels = ''; $n = 0;
    foreach ($sheets as $name => $rows) {
        $n++; $data = ''; $nextHdr = $hdr; $maxc = 1;
        foreach (array_values($rows) as $ri => $r) {
            $vals = array_values($r); $maxc = max($maxc, count($vals));
            $first = (string)($vals[0] ?? '');
            $st = 0;
            if ($ri === 0) $st = 2;
            elseif ($ri === $nextHdr) $st = 1;
            elseif (count($vals) === 1 && $first !== '' && strtoupper($first) === $first) { $st = 2; $nextHdr = $ri + 1; }
            elseif (str_starts_with($first, 'TOTAL') || str_starts_with($first, 'GRAND TOTAL')) $st = 3;
            $data .= '<row r="' . ($ri + 1) . '">';
            foreach ($vals as $ci => $v) {
                $ref = $colL($ci) . ($ri + 1); $s = $st ? " s=\"$st\"" : '';
                if ($v === null || $v === '') { if ($st) $data .= "<c r=\"$ref\"$s/>"; continue; }
                $data .= (is_int($v) || is_float($v)) ? "<c r=\"$ref\"$s><v>$v</v></c>" : "<c r=\"$ref\" t=\"inlineStr\"$s><is><t>" . $esc($v) . '</t></is></c>';
            }
            $data .= '</row>';
        }
        $cols = '<cols><col min="1" max="1" width="22" customWidth="1"/>' . ($maxc > 1 ? '<col min="2" max="' . $maxc . '" width="15" customWidth="1"/>' : '') . '</cols>';
        $freeze = '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . ($hdr + 1) . '" topLeftCell="A' . ($hdr + 2) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        $z->addFromString("xl/worksheets/sheet$n.xml", '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . $freeze . $cols . '<sheetData>' . $data . '</sheetData></worksheet>');
        $ov .= "<Override PartName=\"/xl/worksheets/sheet$n.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        $wb .= '<sheet name="' . $esc(mb_substr(preg_replace('#[\\\\/?*\[\]:]#', ' ', (string)$name), 0, 31)) . "\" sheetId=\"$n\" r:id=\"rId$n\"/>";
        $rels .= "<Relationship Id=\"rId$n\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet$n.xml\"/>";
    }
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' . $ov . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wb . '</sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '<Relationship Id="rIdS" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $z->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="13"/><color rgb="FF0F3D45"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0F3D45"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF6EED9"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="4"><xf/><xf fontId="1" fillId="2" applyFont="1" applyFill="1"/><xf fontId="2" applyFont="1"/><xf fontId="3" fillId="3" applyFont="1" applyFill="1"/></cellXfs></styleSheet>');
    $z->close(); $out = file_get_contents($tmp); unlink($tmp); return $out;
}
