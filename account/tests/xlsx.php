<?php
// A minimal .xlsx writer for the import tests (and the preview's sample file).
declare(strict_types=1);

/** A minimal .xlsx with one sheet per entry: [name => rows]; strings shared, numbers as numbers. */
function make_xlsx(array $sheets): string
{
    $strings = [];
    $sid = function (string $v) use (&$strings): int {
        if (!isset($strings[$v])) {
            $strings[$v] = count($strings);
        }
        return $strings[$v];
    };
    $sheetXml = [];
    foreach (array_values($sheets) as $rows) {
        $x = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $r => $row) {
            $x .= '<row r="' . ($r + 1) . '">';
            foreach (array_values($row) as $c => $v) {
                $ref = chr(65 + $c) . ($r + 1);
                if ($v === '' || $v === null) {
                    continue;
                }
                $x .= is_int($v) || is_float($v) ? "<c r=\"$ref\"><v>$v</v></c>" : "<c r=\"$ref\" t=\"s\"><v>" . $sid((string) $v) . '</v></c>';
            }
            $x .= '</row>';
        }
        $sheetXml[] = $x . '</sheetData></worksheet>';
    }
    $tmp = tempnam(sys_get_temp_dir(), 'xl');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $book = '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $rels = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach (array_keys($sheets) as $i => $name) {
        $n = $i + 1;
        $book .= "<sheet name=\"$name\" sheetId=\"$n\" r:id=\"rId$n\"/>";
        $rels .= "<Relationship Id=\"rId$n\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet$n.xml\"/>";
        $zip->addFromString("xl/worksheets/sheet$n.xml", $sheetXml[$i]);
    }
    $zip->addFromString('xl/workbook.xml', $book . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', $rels . '</Relationships>');
    $ss = '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
    foreach (array_keys($strings) as $v) {
        $ss .= '<si><t>' . htmlspecialchars((string) $v, ENT_XML1) . '</t></si>';
    }
    $zip->addFromString('xl/sharedStrings.xml', $ss . '</sst>');
    $zip->close();
    $bytes = file_get_contents($tmp);
    unlink($tmp);
    return $bytes;
}
