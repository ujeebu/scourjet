<?php
namespace App\Lib\Harvester;

/**
 * A minimal .xlsx writer: one sheet, enough for Excel, Numbers and Sheets to open the file, and it
 * needs only ext-zip. A cell is an inline string, except, by its column's type (options `types`), a
 * number column's cell that is one number (digits of any script: "١٢٣٠" is 1230) and a date
 * column's cell that writes one day as the search's languages write it ("25 mai 2027", "١٥ مارس
 * ٢٠٢٧", "2027年3月15日": Language\LocaleDates, options `languages`), written as a number and as a
 * date. A sheet of a search whose request is in a language written right to left (options `rtl`)
 * reads right to left. With no options, every cell is a string, as before.
 */
final class XlsxWriter
{
    /** Excel's per-cell text limit; longer cells are truncated so the file still opens. */
    public const MAX_CELL_CHARS = 32767;

    /** The zip class the writer needs; a seam so tests can simulate a PHP build without ext-zip. */
    public static string $zipClass = \ZipArchive::class;

    /** Whether this PHP can write .xlsx (ext-zip installed). */
    public static function available(): bool
    {
        return class_exists(self::$zipClass);
    }

    /**
     * @param list<string>       $header first row
     * @param list<list<string>> $rows   the rest, each a list of cell values
     * @throws \RuntimeException when ext-zip is missing or the file can't be written
     */
    /**
     * The sheet options of an export: each column's type (number, date or string) from the schema, the
     * search's languages to read dates in, and right to left when the request's language is written so.
     *
     * @param list<string> $header the export's columns
     * @param array<int, mixed> $schema the dataset's schema (arrays or Field objects)
     * @param array<string, mixed> $sources the dataset's sources (request_language, languages)
     * @return array{rtl: bool, types: list<string>, languages: list<string>}
     */
    public static function optionsFor(array $header, array $schema, array $sources): array
    {
        $byName = [];
        foreach ($schema as $f) {
            [$name, $type] = \App\Lib\Harvester\Entity\Normalizer::describe($f);
            $type = strtolower($type);
            $byName[$name] = $type === 'date' ? 'date' : (\App\Lib\Harvester\Validators\ValueCleaner::isNumberType($type) || $type === 'price' ? 'number' : 'string');
        }
        $request = is_scalar($sources['request_language'] ?? null) ? strtolower(substr(trim((string) $sources['request_language']), 0, 2)) : '';
        $languages = array_values(array_filter(array_map(static fn($l): string => is_scalar($l) ? strtolower(substr(trim((string) $l), 0, 2)) : '', (array) ($sources['languages'] ?? []))));
        if ($languages === [] && $request !== '') { $languages = [$request]; }
        $data = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/Config/language_scripts.json'), true);
        return ['rtl' => $request !== '' && in_array($request, array_map('strval', (array) ($data['rtl'] ?? [])), true),
            'types' => array_map(static fn(string $h): string => $byName[$h] ?? 'string', $header), 'languages' => $languages];
    }

    /**
     * @param array{rtl?: bool, types?: list<string>, languages?: list<string>} $options optionsFor()
     */
    public static function write(array $header, array $rows, string $path, array $options = []): void
    {
        if (!self::available()) {
            throw new \RuntimeException('Excel export needs the PHP zip extension (ext-zip).');
        }
        $zip = new (self::$zipClass)();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Cannot write xlsx: $path");
        }
        $zip->addFromString('[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Results" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        // Style 0: the default; style 1: a date (Excel's built-in short date format, 14).
        $zip->addFromString('xl/styles.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="14" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
            . '</styleSheet>');

        $types = array_values((array) ($options['types'] ?? []));
        $before = \App\Lib\Harvester\Language\ValueLocale::languages();
        \App\Lib\Harvester\Language\ValueLocale::set(array_values(array_map('strval', (array) ($options['languages'] ?? []))));
        try {
            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . (!empty($options['rtl']) ? '<sheetViews><sheetView rightToLeft="1" workbookViewId="0"/></sheetViews>' : '')
                . '<sheetData>';
            foreach (array_merge([$header], $rows) as $i => $cells) {
                $xml .= '<row r="' . ($i + 1) . '">';
                foreach (array_values($cells) as $j => $v) {
                    $text = self::clean((string) $v);
                    $ref = Service\Workbook::letter($j) . ($i + 1);
                    $typed = $i > 0 ? self::typed($text, (string) ($types[$j] ?? 'string')) : null;
                    $xml .= $typed !== null ? '<c r="' . $ref . '"' . $typed
                        : '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</t></is></c>';
                }
                $xml .= '</row>';
            }
            $xml .= '</sheetData></worksheet>';
        } finally {
            \App\Lib\Harvester\Language\ValueLocale::set($before);
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);

        if (!$zip->close()) {
            throw new \RuntimeException("Cannot write xlsx: $path");
        }
    }

    /**
     * A number column's cell that is one number, or a date column's cell that writes one day, as the
     * rest of its <c> element (attributes and value); null: the cell stays a string.
     */
    private static function typed(string $text, string $type): ?string
    {
        if ($text === '') { return null; }
        if ($type === 'number') {
            $n = \App\Lib\Harvester\Language\LocaleNumbers::ascii(trim($text));
            return preg_match('/^-?\d+(\.\d+)?$/', $n) === 1 && strlen($n) <= 15 ? '><v>' . $n . '</v></c>' : null;
        }
        if ($type === 'date') {
            $iso = \App\Lib\Harvester\Language\LocaleDates::iso($text);
            if ($iso === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) { return null; }
            // Excel's serial day: days since 1899-12-30.
            $serial = (int) round(((new \DateTimeImmutable($iso . ' 00:00:00', new \DateTimeZone('UTC')))->getTimestamp() + 2209161600) / 86400);
            return ' s="1"><v>' . $serial . '</v></c>';
        }
        return null;
    }

    /**
     * Valid UTF-8 without the control characters XML 1.0 forbids (tab, LF and CR stay), at most
     * MAX_CELL_CHARS characters.
     */
    private static function clean(string $s): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', mb_scrub($s, 'UTF-8')) ?? '';
        return mb_strlen($s, 'UTF-8') > self::MAX_CELL_CHARS ? mb_substr($s, 0, self::MAX_CELL_CHARS, 'UTF-8') : $s;
    }
}
