<?php
// Cardoscope Business: the shop's existing inventory, imported at first use
// (Business Pro). Nothing is scanned: every row of the shop's file is
// recognised against the catalogue and becomes stock.
//
// What a shop usually has, and what this reads:
//   - its own spreadsheet (Excel .xlsx, Google Sheets downloaded as .xlsx or
//     .csv, Numbers/LibreOffice saved as .csv), with Italian or English titles;
//   - the stock file Cardmarket lets a seller download (idProduct, Amount…);
//   - the export of a collection app: TCGplayer, Collectr, Dragon Shield…;
//   - the articles export of a retail program (Danea Easyfatt and the like),
//     where the card is often only written inside the description;
//   - rows copied from a sheet and pasted (tab separated).
//
// Steps: read (CSV or XLSX, any common encoding and separator), find the row
// of titles and what each column holds (the shop can correct it), recognise
// each row (Cardmarket id; set + number; number with its total; name within a
// set; the card written in a description), then show the preview. Only the
// confirmation moves stock, in chunks, each row with an idempotency key: a
// double click, a reload or a second tab never loads a row twice. The last
// import can be undone.
declare(strict_types=1);

const BX_IMPORT_MAX_BYTES = 5_000_000;
const BX_IMPORT_MAX_ROWS = 50_000;
const BX_IMPORT_CHUNK = 800;
const BX_IMPORT_GAMES = ['pokemon', 'magic', 'yugioh', 'onepiece', 'dragonball'];

/** What a column can hold, with the titles (normalised) that mean it, best first. */
const BX_IMPORT_FIELDS = [
    'cardmarket_id' => ['idproduct', 'cardmarketid', 'cardmarketproductid', 'mkmid', 'idprodotto', 'idcardmarket', 'productidcardmarket'],
    'name' => ['localname', 'name', 'cardname', 'nomecarta', 'nome', 'englishname', 'productname', 'carta', 'title', 'titolo',
        'prodotto', 'articolo', 'descrizione', 'description', 'desc'],
    'set_code' => ['setcode', 'codiceset', 'sigla', 'siglaset', 'exp', 'abbreviation', 'abbr', 'codiceespansione', 'expansioncode'],
    'set_name' => ['setname', 'set', 'expname', 'expansion', 'expansionname', 'espansione', 'nomeespansione', 'serie', 'collezione',
        'edition', 'edizione', 'nomeset'],
    'number' => ['number', 'cardnumber', 'collectornumber', 'numero', 'numerocarta', 'num', 'nr', 'no', 'n', 'printnumber', 'numeroset'],
    'qty' => ['quantity', 'qty', 'amount', 'count', 'quantita', 'qta', 'qt', 'pezzi', 'copie', 'totalquantity', 'giacenza', 'esistenza',
        'stock', 'disponibilita', 'inmagazzino', 'groupcount'],
    'condition' => ['condition', 'cardcondition', 'condizione', 'condizioni', 'cond', 'condiz', 'stato', 'statocarta', 'conservazione'],
    'lang' => ['language', 'lang', 'lingua', 'idlanguage', 'languagename', 'linguacarta'],
    'variant' => ['printing', 'variant', 'variance', 'finish', 'variante', 'versione', 'foil', 'isfoil', 'isreverseholo', 'reverse', 'holo', 'stampa'],
    'first_edition' => ['firsted', 'isfirsted', 'firstedition', 'primaedizione', '1aedizione', '1edizione'],
    'price' => ['price', 'prezzo', 'prezzovendita', 'prezzodivendita', 'sellprice', 'myprice', 'listprice', 'tcgmarketplaceprice', 'listino',
        'listino1', 'prezzopubblico', 'pvp', 'prezzounitario'],
    'cost' => ['cost', 'costo', 'costoacquisto', 'costodiacquisto', 'prezzoacquisto', 'prezzodiacquisto', 'purchaseprice', 'pricebought',
        'averagecostpaid', 'costounitario', 'pagato', 'paid', 'costomedio'],
    'code' => ['sku', 'codice', 'cod', 'codicearticolo', 'codarticolo', 'code', 'articlecode', 'idarticle', 'ean', 'barcode', 'codicebarre'],
    'game' => ['game', 'gioco', 'productline'],
    'grader' => ['gradingcompany', 'grader', 'casadigrading', 'societadigrading', 'grading', 'ente', 'enteGrading'],
    'grade' => ['grade', 'gradazione', 'voto', 'graded', 'psa'],
    'cert' => ['cert', 'certnumber', 'certno', 'certificato', 'numerocertificato', 'certificationnumber', 'serialnumber', 'seriale'],
    'category' => ['categoria', 'category', 'tipologia', 'tipo', 'reparto', 'famiglia'],
    'location' => ['location', 'ubicazione', 'posizione', 'scaffale', 'raccoglitore', 'binder', 'foldername', 'cartella', 'box'],
];

/** Labels for the shop (the preview's column choice). */
const BX_IMPORT_FIELD_LABELS = [
    'cardmarket_id' => 'Id prodotto Cardmarket', 'name' => 'Nome o descrizione', 'set_code' => 'Sigla del set',
    'set_name' => 'Nome del set', 'number' => 'Numero della carta', 'qty' => 'Quantità', 'condition' => 'Condizione',
    'lang' => 'Lingua', 'variant' => 'Variante (reverse, holo)', 'first_edition' => 'Prima edizione', 'price' => 'Prezzo di vendita',
    'cost' => 'Costo d’acquisto', 'code' => 'Codice articolo', 'game' => 'Gioco', 'grader' => 'Casa di grading', 'grade' => 'Voto (o casa e voto: PSA 10)',
    'cert' => 'Numero di certificato', 'category' => 'Categoria',
    'location' => 'Posizione (raccoglitore, scaffale)',
];

/** Grading companies a slab can come from (others are kept as written). */
const BX_GRADERS = ['PSA', 'BGS', 'CGC', 'SGC', 'TAG', 'ACE', 'AGS', 'ARS', 'PCA', 'GMA', 'HGA', 'MNT', 'PGS', 'CCC', 'CSG', 'PGI', 'EGS', 'GRAAD'];
const BX_GRADER_ALIASES = ['BECKETT' => 'BGS', 'BVG' => 'BGS', 'BCCG' => 'BGS', 'CGCCARDS' => 'CGC', 'ACEGRADING' => 'ACE', 'TAGGRADING' => 'TAG', 'PROFESSIONALSPORTSAUTHENTICATOR' => 'PSA'];

/** Categories of the inventory. Cards of the catalogue are 'carta' (or 'graded' when in a slab). */
const BX_CATEGORIES = ['carta' => 'Carte', 'graded' => 'Graded', 'sigillato' => 'Sigillati (box, bustine, ETB)', 'accessorio' => 'Accessori', 'altro' => 'Da sistemare'];

const BX_IMPORT_FORMATS = [
    'cardmarket' => 'File dello stock di Cardmarket', 'tcgplayer' => 'Export di TCGplayer', 'collectr' => 'Export di Collectr',
    'dragonshield' => 'Export di Dragon Shield', 'gestionale' => 'Export degli articoli di un gestionale', 'foglio' => 'Foglio di calcolo',
];

function bx_import_migrate(PDO $db): void
{
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_imports (
        id              TEXT PRIMARY KEY,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        user_id         TEXT,
        file_name       TEXT NOT NULL,
        file_hash       TEXT NOT NULL,
        sheets          TEXT NOT NULL,
        raw             TEXT NOT NULL,
        sheet           TEXT NOT NULL,
        header_row      INTEGER NOT NULL DEFAULT 0,
        format          TEXT NOT NULL,
        mapping         TEXT NOT NULL,
        options         TEXT NOT NULL,
        lines           TEXT NOT NULL DEFAULT '[]',
        overrides       TEXT NOT NULL DEFAULT '{}',
        summary         TEXT NOT NULL DEFAULT '{}',
        status          TEXT NOT NULL DEFAULT 'anteprima',
        applied         INTEGER NOT NULL DEFAULT 0,
        result          TEXT,
        created_at      BIGINT NOT NULL,
        applied_at      BIGINT,
        undone_at       BIGINT
    )
    SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS biz_imports_shop ON biz_imports (shop_id, created_at)');
    $db->exec("ALTER TABLE biz_imports ADD COLUMN IF NOT EXISTS overrides TEXT NOT NULL DEFAULT '{}'");
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_import_moves (
        import_id       TEXT NOT NULL REFERENCES biz_imports (id) ON DELETE CASCADE,
        product_id      TEXT NOT NULL REFERENCES biz_products (id) ON DELETE CASCADE,
        move_id         TEXT,
        qty             INTEGER NOT NULL,
        created_product INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (import_id, product_id)
    )
    SQL);
}

// ---------------------------------------------------------------------------
// Text helpers
// ---------------------------------------------------------------------------

/** Lower case, no accents, letters and digits only (any script). */
function bx_imp_norm(string $s): string
{
    $s = mb_strtolower(trim($s));
    if (class_exists('Normalizer')) {
        $s = preg_replace('/\p{Mn}+/u', '', (string) Normalizer::normalize($s, Normalizer::FORM_D)) ?? $s;
    }
    return preg_replace('/[^\p{L}\p{N}]+/u', '', $s) ?? '';
}

/** A card number as compared: upper case, no leading zeros before the digits ('025' = '25', 'TG05' = 'TG5'). */
function bx_imp_num(string $n): string
{
    $n = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $n) ?? '');
    return preg_replace('/^([A-Z]*)0+(?=\d)/', '$1', $n) ?? $n;
}

/** Euro cents from what a person types: "12,50", "1.234,56 €", "3.2", "$4". Null when empty or not a number. */
function bx_imp_cents(string $v): ?int
{
    $v = trim(str_replace(["\u{00a0}", ' ', '€', 'EUR', 'eur'], '', $v));
    $v = ltrim($v, '$£');
    if ($v === '' || !preg_match('/^-?[\d.,]+$/', $v)) {
        return null;
    }
    $lastComma = strrpos($v, ',');
    $lastDot = strrpos($v, '.');
    if ($lastComma !== false && ($lastDot === false || $lastComma > $lastDot)) {
        $v = str_replace(['.', ','], ['', '.'], $v);  // 1.234,56
    } else {
        $v = str_replace(',', '', $v);  // 1,234.56
    }
    if (!is_numeric($v)) {
        return null;
    }
    $cents = (int) round(((float) $v) * 100);
    return $cents >= 0 && $cents <= 10_000_000 ? $cents : null;
}

/** A purchase cost as written: a gift is 0 ("Gratis", "regalata", "omaggio"), empty is unknown (null). */
function bx_import_cost(string $v): ?int
{
    $n = bx_imp_norm($v);
    if ($n !== '' && in_array($n, ['gratis', 'regalo', 'regalata', 'regalato', 'omaggio', 'free', 'gift', 'zero', 'gratuita', 'gratuito'], true)) {
        return 0;
    }
    return bx_imp_cents($v);
}

/**
 * The slab of a graded card, from the company and grade columns or from the
 * name ("Charizard ex PSA 10"): [company, grade] or null.
 */
function bx_import_grading(string $company, string $grade, string $name): ?array
{
    $no = ['', '0', 'no', 'raw', 'ungraded', 'false', 'none', 'nessuna', 'nongradata', 'non', 'n'];
    if (in_array(bx_imp_norm($company), $no, true) && in_array(bx_imp_norm($grade), $no, true)) {
        $company = $grade = '';
    }
    $pattern = '/\\b(' . implode('|', array_merge(BX_GRADERS, array_keys(BX_GRADER_ALIASES), ['BECKETT'])) . ')\\b\\s*[-:]?\\s*(\\d{1,2}(?:[.,]5)?)?(?!\\d)/i';
    foreach ([trim("$company $grade"), $name] as $i => $text) {
        if ($text === '') {
            continue;
        }
        // In a name the company counts only with its grade ("PSA 10"): "TAG TEAM" and "Ace Trainer" are card names.
        if (preg_match($pattern, $text, $m) && ($i === 0 || (isset($m[2]) && $m[2] !== ''))) {
            $who = strtoupper(preg_replace('/\\s+/', '', $m[1]) ?? '');
            $who = BX_GRADER_ALIASES[$who] ?? $who;
            $vote = isset($m[2]) && $m[2] !== '' ? str_replace(',', '.', $m[2]) : ($i === 0 && preg_match('/(\\d{1,2}(?:[.,]5)?)/', $grade, $g) ? str_replace(',', '.', $g[1]) : null);
            return [$who, $vote];
        }
        if ($i === 0 && $company !== '') {  // a company we don't list: kept as written
            preg_match('/(\\d{1,2}(?:[.,]5)?)/', $grade, $g);
            return [mb_strtoupper(mb_substr(trim($company), 0, 20)), isset($g[1]) ? str_replace(',', '.', $g[1]) : null];
        }
        if ($i === 0 && preg_match('/^\\d{1,2}(?:[.,]5)?$/', trim($grade))) {
            return ['?', str_replace(',', '.', trim($grade))];  // a grade without the company: to complete by hand
        }
    }
    return null;
}

/** The name without the slab ("Charizard ex PSA 10" -> "Charizard ex"), to find the card. */
function bx_import_strip_grading(string $name): string
{
    $pattern = '/\\s*[-–(]?\\s*\\b(' . implode('|', array_merge(BX_GRADERS, array_keys(BX_GRADER_ALIASES))) . ')\\b\\s*[-:]?\\s*\\d{1,2}(?:[.,]5)?(?!\\d)\\)?/i';
    return trim(preg_replace($pattern, ' ', $name) ?? $name);
}

/** The category of something that is not a catalogue card, from its category column or its name. */
function bx_import_guess_category(string $category, string $name): string
{
    $t = ' ' . mb_strtolower($category . ' ' . $name) . ' ';
    foreach (['accessorio' => ['accessori', 'bustine protettive', 'bustina protettiva', 'sleeve', 'toploader', 'top loader', 'raccoglitore', 'binder',
                  'playmat', 'tappetino', 'deck box', 'porta mazzo', 'portamazzo', 'dadi', 'segnalini', 'proteggi', 'one touch', 'magnetic'],
              'sigillato' => ['sigillat', 'box', 'bustina', 'bustine', 'booster', 'etb', 'elite trainer', 'allenatore fuoriclasse', 'display',
                  'tin', 'blister', 'collezione premium', 'collezione speciale', 'mazzo', 'deck', 'bundle', 'set allenatore', 'pack']] as $cat => $words) {
        foreach ($words as $w) {
            if (str_contains($t, $w)) {
                return $cat;
            }
        }
    }
    return 'altro';
}

// ---------------------------------------------------------------------------
// Reading the file
// ---------------------------------------------------------------------------

/**
 * The sheets of a file: [name => rows], each row a list of strings.
 * CSV and pasted text give one sheet; XLSX gives every sheet with data.
 */
function bx_import_read(string $fileName, string $bytes): array
{
    if (strlen($bytes) > BX_IMPORT_MAX_BYTES) {
        throw new HttpError(413, 'Il file è più grande di 5 MB: dividilo in due o togli le colonne che non servono (immagini, note lunghe).', ['field' => 'file']);
    }
    if (trim($bytes) === '') {
        throw new HttpError(422, 'Il file è vuoto.', ['field' => 'file']);
    }
    if (str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
        throw new HttpError(422, 'Il file è nel vecchio formato Excel (.xls): aprilo e salvalo come .xlsx o .csv, poi riprova.', ['field' => 'file']);
    }
    if (str_starts_with($bytes, "PK\x03\x04")) {
        if (str_contains(substr($bytes, 0, 200), 'opendocument')) {
            throw new HttpError(422, 'Il file è un foglio di LibreOffice/OpenOffice (.ods): salvalo come .xlsx o .csv, poi riprova.', ['field' => 'file']);
        }
        return bx_import_xlsx($bytes);
    }
    if (str_starts_with($bytes, '%PDF')) {
        throw new HttpError(422, 'Un PDF non si può leggere come tabella: scarica dal tuo programma il file Excel o CSV.', ['field' => 'file']);
    }
    return ['Foglio' => bx_import_csv($bytes)];
}

/** CSV or pasted text: BOM, encoding (UTF-8, UTF-16, Windows-1252), separator found by itself. */
function bx_import_csv(string $text): array
{
    if (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF")) {
        $text = mb_convert_encoding(substr($text, 2), 'UTF-8', str_starts_with($text, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
    }
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');  // Excel on Windows, "CSV (separato da ;)"
    }
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    // The separator: the one that splits the first lines into the same, largest number of fields.
    $sample = implode("\n", array_slice(explode("\n", $text), 0, 20));
    $best = ',';
    $bestScore = -1;
    foreach (["\t", ';', ',', '|'] as $sep) {
        $counts = array_map(fn ($l) => count(str_getcsv($l, $sep, '"', '')), array_filter(explode("\n", $sample), fn ($l) => trim($l) !== ''));
        if ($counts === []) {
            continue;
        }
        $common = array_count_values($counts);
        arsort($common);
        $fields = (int) array_key_first($common);
        $score = $fields > 1 ? $fields * 100 + reset($common) : 0;
        if ($score > $bestScore) {
            [$best, $bestScore] = [$sep, $score];
        }
    }
    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $text);
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream, null, $best, '"', '')) !== false) {
        if ($row === [null]) {
            continue;  // empty line
        }
        $rows[] = array_map(fn ($c) => trim((string) $c), $row);
        if (count($rows) > BX_IMPORT_MAX_ROWS + 20) {
            throw new HttpError(422, 'Il file ha più di 50.000 righe: dividilo, per esempio un file per gioco o per raccoglitore.', ['field' => 'file']);
        }
    }
    fclose($stream);
    return $rows;
}

/** XLSX: the sheets with their names; shared and inline strings, numbers as written. */
function bx_import_xlsx(string $bytes): array
{
    if (!class_exists('ZipArchive')) {
        throw new HttpError(422, 'Al momento si possono leggere solo file .csv: salva il foglio come CSV e riprova.', ['field' => 'file']);
    }
    $tmp = tempnam(sys_get_temp_dir(), 'bximp');
    file_put_contents($tmp, $bytes);
    $zip = new ZipArchive();
    try {
        if ($zip->open($tmp, ZipArchive::RDONLY) !== true) {
            throw new HttpError(422, 'Il file Excel è danneggiato: aprilo e salvalo di nuovo, oppure salvalo come .csv.', ['field' => 'file']);
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $total += (int) ($zip->statIndex($i)['size'] ?? 0);
        }
        if ($total > 120_000_000) {
            throw new HttpError(422, 'Il file Excel contiene troppi dati: salva solo il foglio dell’inventario, come .csv.', ['field' => 'file']);
        }
        $xml = function (string $name) use ($zip): ?SimpleXMLElement {
            $data = $zip->getFromName($name);
            if ($data === false) {
                return null;
            }
            $doc = simplexml_load_string($data, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
            return $doc === false ? null : $doc;
        };
        $shared = [];
        if (($ss = $xml('xl/sharedStrings.xml')) !== null) {
            foreach ($ss->si as $si) {
                if (isset($si->t)) {
                    $shared[] = (string) $si->t;
                } else {
                    $s = '';
                    foreach ($si->r as $r) {
                        $s .= (string) $r->t;
                    }
                    $shared[] = $s;
                }
            }
        }
        $book = $xml('xl/workbook.xml');
        $rels = $xml('xl/_rels/workbook.xml.rels');
        if ($book === null || $rels === null) {
            throw new HttpError(422, 'Non riconosco questo file Excel: salvalo come .xlsx o .csv e riprova.', ['field' => 'file']);
        }
        $targets = [];
        foreach ($rels->Relationship as $rel) {
            $targets[(string) $rel['Id']] = ltrim(str_replace('/xl/', '', (string) $rel['Target']), '/');
        }
        $sheets = [];
        foreach ($book->sheets->sheet as $sheet) {
            if (in_array((string) $sheet['state'], ['hidden', 'veryHidden'], true)) {
                continue;
            }
            $rid = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $doc = isset($targets[$rid]) ? $xml('xl/' . $targets[$rid]) : null;
            if ($doc === null || !isset($doc->sheetData)) {
                continue;
            }
            $rows = [];
            foreach ($doc->sheetData->row as $row) {
                $cells = [];
                $next = 0;
                foreach ($row->c as $c) {
                    $col = $next;
                    if (preg_match('/^([A-Z]+)/', (string) $c['r'], $m)) {
                        $col = 0;
                        foreach (str_split($m[1]) as $ch) {
                            $col = $col * 26 + (ord($ch) - 64);
                        }
                        $col--;
                    }
                    $type = (string) $c['t'];
                    $value = match ($type) {
                        's' => $shared[(int) $c->v] ?? '',
                        'inlineStr' => (string) ($c->is->t ?? ''),
                        'b' => ((string) $c->v) === '1' ? 'TRUE' : 'FALSE',
                        default => (string) $c->v,
                    };
                    if ($type === '' && is_numeric($value) && str_contains($value, '.')) {
                        $value = rtrim(rtrim(sprintf('%.10F', (float) $value), '0'), '.');  // 12.300000000000001 -> 12.3
                    }
                    while (count($cells) < $col) {
                        $cells[] = '';
                    }
                    $cells[$col] = trim($value);
                    $next = $col + 1;
                }
                $rows[] = $cells;
                if (count($rows) > BX_IMPORT_MAX_ROWS + 20) {
                    throw new HttpError(422, 'Il foglio ha più di 50.000 righe: dividilo, per esempio un file per gioco o per raccoglitore.', ['field' => 'file']);
                }
            }
            $rows = array_values(array_filter($rows, fn ($r) => implode('', $r) !== ''));
            if ($rows !== []) {
                $sheets[mb_substr((string) $sheet['name'], 0, 60) ?: 'Foglio'] = $rows;
            }
        }
        if ($sheets === []) {
            throw new HttpError(422, 'Il file Excel non ha fogli con dati.', ['field' => 'file']);
        }
        return $sheets;
    } finally {
        @$zip->close();
        @unlink($tmp);
    }
}

// ---------------------------------------------------------------------------
// Columns: the row of titles and what each column holds
// ---------------------------------------------------------------------------

/** The field a title means, or null. */
function bx_import_field_of(string $title): ?string
{
    $t = bx_imp_norm($title);
    if ($t === '') {
        return null;
    }
    foreach (BX_IMPORT_FIELDS as $field => $aliases) {
        if (in_array($t, $aliases, true)) {
            return $field;
        }
    }
    return null;
}

/** The row of titles: among the first 15, the one where most cells are known titles. */
function bx_import_header_row(array $rows): int
{
    $best = 0;
    $bestHits = 0;
    foreach (array_slice($rows, 0, 15, true) as $i => $row) {
        $hits = count(array_filter($row, fn ($c) => bx_import_field_of((string) $c) !== null));
        if ($hits > $bestHits) {
            [$best, $bestHits] = [$i, $hits];
        }
    }
    return $best;
}

/** Which column holds each field: [field => column index]. A column serves one field, best title first. */
function bx_import_auto_mapping(array $header): array
{
    $norm = array_map(fn ($h) => bx_imp_norm((string) $h), $header);
    $mapping = [];
    $used = [];
    foreach (BX_IMPORT_FIELDS as $field => $aliases) {
        foreach ($aliases as $alias) {
            $i = array_search($alias, $norm, true);
            if ($i !== false && !isset($used[$i])) {
                $mapping[$field] = $i;
                $used[$i] = true;
                break;
            }
        }
    }
    // Dragon Shield and TCGplayer: "Trade Quantity" / "Add to Quantity" are not the stock.
    return $mapping;
}

/** Where the file comes from, by its titles. */
function bx_import_format(array $header): string
{
    $n = array_map(fn ($h) => bx_imp_norm((string) $h), $header);
    $has = fn (string ...$t) => array_intersect($t, $n) !== [];
    return match (true) {
        $has('idproduct') => 'cardmarket',
        $has('portfolioname') || ($has('variance') && $has('averagecostpaid')) => 'collectr',
        $has('foldername') && $has('tradequantity') => 'dragonshield',
        $has('tcgplayerid', 'tcgmarketplaceprice', 'addtoquantity') || ($has('productline') && $has('totalquantity')) => 'tcgplayer',
        $has('giacenza', 'esistenza', 'codicearticolo', 'descrizione') && !$has('numero', 'number', 'cardnumber', 'setcode', 'set', 'setname', 'espansione') => 'gestionale',
        default => 'foglio',
    };
}

// ---------------------------------------------------------------------------
// Values: condition, language, variant, game
// ---------------------------------------------------------------------------

/** Cardoscope's condition from what files write. TCGplayer's scale is American: its LP is Cardmarket's EX. */
function bx_import_condition(string $v, string $format): ?string
{
    $n = bx_imp_norm($v);
    if ($n === '') {
        return null;
    }
    if ($format === 'tcgplayer' || $format === 'collectr') {
        $us = ['nearmint' => 'near_mint', 'nm' => 'near_mint', 'lightlyplayed' => 'excellent', 'lp' => 'excellent',
            'moderatelyplayed' => 'good', 'mp' => 'good', 'heavilyplayed' => 'played', 'hp' => 'played', 'damaged' => 'poor', 'dmg' => 'poor'];
        foreach ($us as $k => $c) {
            if ($n === $k || str_starts_with($n, $k)) {
                return $c;
            }
        }
    }
    $map = [
        'mint' => 'mint', 'mt' => 'mint', 'm' => 'mint', 'gemmint' => 'mint', 'perfetta' => 'mint', 'perfetto' => 'mint', '1' => 'mint',
        'nearmint' => 'near_mint', 'nm' => 'near_mint', 'nmm' => 'near_mint', 'quasiperfetta' => 'near_mint', 'quasiperfetto' => 'near_mint',
        'ottima' => 'near_mint', 'ottimo' => 'near_mint', '2' => 'near_mint',
        'excellent' => 'excellent', 'ex' => 'excellent', 'eccellente' => 'excellent', 'slightlyplayed' => 'excellent', 'sp' => 'excellent', '3' => 'excellent',
        'good' => 'good', 'gd' => 'good', 'buona' => 'good', 'buono' => 'good', 'moderatelyplayed' => 'good', '4' => 'good',
        'lightplayed' => 'light_played', 'lightlyplayed' => 'light_played', 'lp' => 'light_played', 'leggermentegiocata' => 'light_played', '5' => 'light_played',
        'played' => 'played', 'pl' => 'played', 'giocata' => 'played', 'heavilyplayed' => 'played', 'hp' => 'played', '6' => 'played',
        'poor' => 'poor', 'po' => 'poor', 'pessima' => 'poor', 'rovinata' => 'poor', 'damaged' => 'poor', 'dmg' => 'poor', '7' => 'poor',
    ];
    return $map[$n] ?? null;
}

/** Language code from a name, a code or Cardmarket's language number. */
function bx_import_lang(string $v): ?string
{
    $n = bx_imp_norm($v);
    if ($n === '') {
        return null;
    }
    $map = [
        '1' => 'en', 'en' => 'en', 'eng' => 'en', 'english' => 'en', 'inglese' => 'en', 'ing' => 'en',
        '2' => 'fr', 'fr' => 'fr', 'fra' => 'fr', 'french' => 'fr', 'francais' => 'fr', 'francese' => 'fr',
        '3' => 'de', 'de' => 'de', 'ger' => 'de', 'deu' => 'de', 'german' => 'de', 'deutsch' => 'de', 'tedesco' => 'de',
        '4' => 'es', 'es' => 'es', 'spa' => 'es', 'esp' => 'es', 'spanish' => 'es', 'espanol' => 'es', 'spagnolo' => 'es',
        '5' => 'it', 'it' => 'it', 'ita' => 'it', 'italian' => 'it', 'italiano' => 'it', 'italiana' => 'it',
        '6' => 'zh', '11' => 'zh', 'zh' => 'zh', 'chinese' => 'zh', 'cinese' => 'zh', 'schinese' => 'zh', 'tchinese' => 'zh',
        '7' => 'ja', 'ja' => 'ja', 'jp' => 'ja', 'jap' => 'ja', 'jpn' => 'ja', 'japanese' => 'ja', 'giapponese' => 'ja',
        '8' => 'pt', 'pt' => 'pt', 'portuguese' => 'pt', 'portoghese' => 'pt',
        '9' => 'ru', 'ru' => 'ru', 'russian' => 'ru', 'russo' => 'ru',
        '10' => 'ko', 'ko' => 'ko', 'kr' => 'ko', 'korean' => 'ko', 'coreano' => 'ko',
    ];
    return $map[$n] ?? null;
}

function bx_import_variant(string $v, bool $flagColumn): string
{
    $n = bx_imp_norm($v);
    if ($flagColumn) {  // isFoil / isReverseHolo: a yes/no column
        return in_array($n, ['1', 'x', 'true', 'yes', 'si', 'vero', 'foil'], true) ? 'reverse' : 'normal';
    }
    return match (true) {
        str_contains($n, 'reverse') || $n === 'rh' => 'reverse',
        str_contains($n, 'holo') || str_contains($n, 'foil') || str_contains($n, 'olo') => 'foil',
        default => 'normal',
    };
}

function bx_import_game(string $v, string $default): string
{
    $n = bx_imp_norm($v);
    return match (true) {
        $n === '' => $default,
        str_contains($n, 'pokemon') || $n === 'ptcg' => 'pokemon',
        str_contains($n, 'magic') || $n === 'mtg' => 'magic',
        str_contains($n, 'yugioh') || $n === 'ygo' => 'yugioh',
        str_contains($n, 'onepiece') => 'onepiece',
        str_contains($n, 'dragonball') || $n === 'dbs' || $n === 'fusionworld' => 'dragonball',
        default => $default,
    };
}

// ---------------------------------------------------------------------------
// Rows: from the file's cells to lines with a card or a product
// ---------------------------------------------------------------------------

/** One row as values, before the catalogue: what the cells say. */
function bx_import_cells(array $row, array $mapping, array $options, string $format): array
{
    $cell = fn (string $f) => isset($mapping[$f]) ? trim((string) ($row[$mapping[$f]] ?? '')) : '';
    $notes = [];
    $qtyText = $cell('qty');
    if (!isset($mapping['qty'])) {
        $qty = 1;
    } elseif ($qtyText === '') {
        $qty = 1;
        $notes[] = 'quantità vuota: contata 1';
    } else {
        $q = preg_replace('/^[xX]\s*|\s*[xX]$|\s*(pz|pezzi|copie)\.?$/i', '', $qtyText) ?? '';
        $q = str_replace(',', '.', $q);
        $qty = is_numeric($q) && (float) $q == (int) $q ? (int) $q : null;
    }
    $priceText = $cell('price');
    $costText = $cell('cost');
    $currencyOther = (bool) preg_match('/[$£]|usd|gbp/i', $priceText . $costText);
    $variantField = isset($mapping['variant']) ? bx_imp_norm((string) ($options['_header'][$mapping['variant']] ?? '')) : '';
    $condition = bx_import_condition($cell('condition'), $format);
    $lang = bx_import_lang($cell('lang'));
    if ($cell('condition') !== '' && $condition === null) {
        $label = ['mint' => 'Mint', 'near_mint' => 'Near Mint', 'excellent' => 'Excellent', 'good' => 'Good', 'light_played' => 'Light Played',
            'played' => 'Played', 'poor' => 'Poor'][$options['condition'] ?? 'near_mint'] ?? 'Near Mint';
        $notes[] = 'condizione non riconosciuta (“' . mb_substr($cell('condition'), 0, 20) . "”): messa $label";
    }
    if ($cell('lang') !== '' && $lang === null) {
        $notes[] = 'lingua non riconosciuta (“' . mb_substr($cell('lang'), 0, 20) . '”)';
    }
    $firstEd = isset($mapping['first_edition']) && in_array(bx_imp_norm($cell('first_edition')), ['1', 'x', 'true', 'yes', 'si', 'vero'], true);
    if ($firstEd) {
        $notes[] = 'prima edizione: in Cardoscope resta nel prodotto della carta normale, scrivilo nella posizione se vuoi tenerla separata';
    }
    $grading = bx_import_grading($cell('grader'), $cell('grade'), $cell('name'));
    $name = $grading !== null ? bx_import_strip_grading($cell('name')) : $cell('name');
    if ($grading !== null && $grading[0] === '?') {
        $notes[] = 'voto senza casa di grading: indicala nella riga';
    }
    return [
        'name' => mb_substr($name, 0, 200),
        'set_code' => $cell('set_code'),
        'set_name' => $cell('set_name'),
        'number' => $cell('number'),
        'cardmarket_id' => ctype_digit($cell('cardmarket_id')) ? (int) $cell('cardmarket_id') : null,
        'qty' => $qty,
        'qty_text' => $qtyText,
        'condition' => $condition ?? ($options['condition'] ?? 'near_mint'),
        'lang' => $lang ?? ($options['lang'] ?? 'it'),
        'variant' => isset($mapping['variant']) ? bx_import_variant($cell('variant'), in_array($variantField, ['foil', 'isfoil', 'isreverseholo', 'reverse', 'holo'], true)) : 'normal',
        'price' => bx_imp_cents($priceText),
        'price_text' => $priceText,
        'cost' => bx_import_cost($costText),
        'cost_free' => $costText !== '' && bx_import_cost($costText) === 0,
        'cost_text' => $costText,
        'currency_other' => $currencyOther,
        'code' => mb_substr($cell('code'), 0, 40),
        'game' => bx_import_game($cell('game'), $options['game'] ?? 'pokemon'),
        'grader' => $grading[0] ?? null,
        'grade' => $grading[1] ?? null,
        'cert' => mb_substr(preg_replace('/\\s+/', '', $cell('cert')) ?? '', 0, 30),
        'category_text' => mb_substr($cell('category'), 0, 40),
        'location' => mb_substr($cell('location'), 0, 60),
        'notes' => $notes,
    ];
}

/** The catalogue of one game, loaded once per import: sets by code, id, name and printed total. */
final class BxImportCatalog
{
    public array $sets = [];      // set_id => [abbr, count, names]
    public array $byCode = [];    // norm(code) => [set_id]
    public array $byName = [];    // norm(name) => [set_id]
    public array $byCount = [];   // official_count => [set_id]
    private array $cards = [];    // set_id => [num => [card]]

    public function __construct(public string $game)
    {
        $list = rows(
            "SELECT s.set_id, s.abbreviation, s.official_count, string_agg(t.name, '|') AS names
             FROM sets s LEFT JOIN set_translations t ON t.set_id = s.set_id
             WHERE s.game = ? GROUP BY s.set_id, s.abbreviation, s.official_count",
            [$game],
        );
        foreach ($list as $s) {
            $names = array_filter(explode('|', (string) $s['names']));
            $this->sets[$s['set_id']] = ['abbr' => $s['abbreviation'], 'count' => $s['official_count'] === null ? null : (int) $s['official_count'], 'names' => $names];
            foreach (array_unique(array_filter([bx_imp_norm($s['set_id']), bx_imp_norm((string) $s['abbreviation'])])) as $code) {
                $this->byCode[$code][] = $s['set_id'];
            }
            foreach ($names as $name) {
                $this->byName[bx_imp_norm($name)][] = $s['set_id'];
            }
            if ($s['official_count'] !== null) {
                $this->byCount[(int) $s['official_count']][] = $s['set_id'];
            }
        }
    }

    /** Sets a code or a name can mean (exact first; then one set whose name contains it, or is contained). */
    public function setsFor(string $code, string $name): array
    {
        foreach ([$code, $name] as $text) {
            $n = bx_imp_norm($text);
            if ($n === '') {
                continue;
            }
            $found = array_values(array_unique(array_merge($this->byCode[$n] ?? [], $this->byName[$n] ?? [])));
            if ($found !== []) {
                return $found;
            }
        }
        $n = bx_imp_norm($name !== '' ? $name : $code);
        if (mb_strlen($n) >= 4) {
            $loose = [];
            foreach ($this->byName as $setName => $ids) {
                if (str_contains($setName, $n) || (mb_strlen($setName) >= 4 && str_contains($n, $setName))) {
                    array_push($loose, ...$ids);
                }
            }
            $loose = array_values(array_unique($loose));
            if (count($loose) === 1) {
                return $loose;
            }
        }
        return [];
    }

    /** The set's cards by number, with their names in every language. */
    public function cardsOf(string $setId): array
    {
        if (!isset($this->cards[$setId])) {
            $this->cards[$setId] = [];
            foreach (rows("SELECT c.card_id, c.local_number, c.cardmarket_id, string_agg(t.name, '|') AS names
                           FROM cards c LEFT JOIN card_translations t ON t.card_id = c.card_id
                           WHERE c.set_id = ? GROUP BY c.card_id, c.local_number, c.cardmarket_id", [$setId]) as $c) {
                $c['names'] = array_filter(explode('|', (string) $c['names']));
                $c['set_id'] = $setId;
                $this->cards[$setId][bx_imp_num($c['local_number'])][] = $c;
            }
        }
        return $this->cards[$setId];
    }

    public function card(string $setId, string $number): ?array
    {
        return $this->cardsOf($setId)[bx_imp_num($number)][0] ?? null;
    }

    /** Cards of a set with this name (normalised, any language). */
    public function byNameIn(string $setId, string $name): array
    {
        $n = bx_imp_norm($name);
        $found = [];
        foreach ($this->cardsOf($setId) as $list) {
            foreach ($list as $c) {
                foreach ($c['names'] as $cn) {
                    if (bx_imp_norm($cn) === $n) {
                        $found[$c['card_id']] = $c;
                    }
                }
            }
        }
        return array_values($found);
    }
}

/** Whether a name written in the file is plausibly this card's (any language we know). */
function bx_import_name_fits(string $written, array $card): bool
{
    $w = bx_imp_norm($written);
    if ($w === '' || $card['names'] === []) {
        return true;
    }
    foreach ($card['names'] as $name) {
        $n = bx_imp_norm($name);
        if ($n !== '' && (str_contains($w, $n) || str_contains($n, $w))) {
            return true;
        }
        if ($n !== '' && levenshtein(substr($w, 0, 255), substr($n, 0, 255)) <= max(2, intdiv(strlen($n), 5))) {
            return true;
        }
    }
    return false;
}

/** A card number written inside a text: "199/165", "TG12/TG30", "SWSH050", "#25". */
function bx_import_number_in(string $text): ?array
{
    if (preg_match('/(?<![A-Za-z0-9])([A-Za-z]{0,4}\d{1,4}[a-z]?)\s*\/\s*([A-Za-z]{0,4}\d{1,4})(?![A-Za-z0-9])/', $text, $m)) {
        return [$m[1], $m[2]];
    }
    if (preg_match('/#\s*(\d{1,4})\b/', $text, $m)) {
        return [$m[1], null];
    }
    return null;
}

/**
 * Recognises the rows: each gets 'status' (carta, carta_dubbia, generico,
 * saltata), the card when there is one, and what was assumed.
 */
function bx_import_match(array $cells): array
{
    $catalogs = [];
    $catalog = function (string $game) use (&$catalogs): BxImportCatalog {
        return $catalogs[$game] ??= new BxImportCatalog($game);
    };
    // Cardmarket ids: one query for the whole file.
    $ids = array_values(array_unique(array_filter(array_column($cells, 'cardmarket_id'))));
    $byCm = [];
    foreach (array_chunk($ids, 5000) as $chunk) {
        foreach (rows("SELECT c.card_id, c.set_id, c.local_number, c.cardmarket_id, c.game, string_agg(t.name, '|') AS names
                       FROM cards c LEFT JOIN card_translations t ON t.card_id = c.card_id
                       WHERE c.cardmarket_id IN (SELECT (jsonb_array_elements_text(CAST(? AS jsonb)))::int)
                       GROUP BY c.card_id, c.set_id, c.local_number, c.cardmarket_id, c.game ORDER BY c.card_id", [json_encode($chunk)]) as $c) {
            $c['names'] = array_filter(explode('|', (string) $c['names']));
            $byCm[(int) $c['cardmarket_id']][] = $c;
        }
    }
    // Cards chosen by hand in the preview.
    $byId = [];
    $forced = array_values(array_unique(array_filter(array_map(fn ($l) => $l['override']['card_id'] ?? null, $cells))));
    if ($forced !== []) {
        foreach (rows("SELECT c.card_id, c.set_id, c.local_number, c.game, string_agg(t.name, '|') AS names
                       FROM cards c LEFT JOIN card_translations t ON t.card_id = c.card_id
                       WHERE c.card_id IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))
                       GROUP BY c.card_id, c.set_id, c.local_number, c.game", [json_encode($forced)]) as $c) {
            $c['names'] = array_filter(explode('|', (string) $c['names']));
            $byId[$c['card_id']] = $c;
        }
    }
    $out = [];
    foreach ($cells as $line) {
        $line['card'] = null;
        $line['how'] = null;
        $line['problem'] = null;
        $line['candidates'] = [];
        $over = $line['override'] ?? [];
        if (!empty($over['skip'])) {
            $line['status'] = 'saltata';
            $line['problem'] = 'esclusa a mano';
            $out[] = $line;
            continue;
        }
        if ($line['qty'] === null) {
            $line['status'] = 'saltata';
            $line['problem'] = 'quantità non leggibile (“' . mb_substr($line['qty_text'], 0, 20) . '”)';
            $out[] = $line;
            continue;
        }
        if ($line['qty'] <= 0) {
            $line['status'] = 'saltata';
            $line['problem'] = 'quantità ' . $line['qty'];
            $out[] = $line;
            continue;
        }
        if ($line['name'] === '' && $line['number'] === '' && $line['cardmarket_id'] === null && $line['code'] === '') {
            $line['status'] = 'saltata';
            $line['problem'] = 'riga senza nome, numero o codice';
            $out[] = $line;
            continue;
        }
        $cat = $catalog($line['game']);
        $card = null;
        $doubt = null;
        if (isset($over['category']) && $over['category'] !== 'carta' && $over['category'] !== 'graded') {
            $line['status'] = 'generico';
            $line['category'] = $over['category'];
            $line['problem'] = 'categoria scelta a mano: ' . mb_strtolower(BX_CATEGORIES[$over['category']]);
            $out[] = $line;
            continue;
        }
        if (isset($over['card_id']) && isset($byId[$over['card_id']])) {
            $card = $byId[$over['card_id']];
            $line['how'] = 'scelta a mano';
        }
        if (isset($over['number']) && $over['number'] !== '') {
            $line['number'] = $over['number'];
        }
        // 1. Cardmarket id
        if ($card === null && $line['cardmarket_id'] !== null && isset($byCm[$line['cardmarket_id']])) {
            $card = $byCm[$line['cardmarket_id']][0];
            $line['how'] = 'id Cardmarket';
        }
        // 2. Set and number (number possibly inside the description)
        $number = $line['number'];
        $total = null;
        if ($number !== '' && str_contains($number, '/')) {
            [$number, $total] = array_map('trim', explode('/', $number, 2));
        }
        if ($card === null && $number === '' && $line['name'] !== '' && ($found = bx_import_number_in($line['name'])) !== null) {
            [$number, $total] = $found;
            $line['how'] = 'numero letto nella descrizione';
        }
        $sets = isset($over['set_id']) && isset($cat->sets[$over['set_id']]) ? [$over['set_id']] : $cat->setsFor($line['set_code'], $line['set_name']);
        if (isset($over['set_id']) && $card === null) {
            $line['how'] = 'set scelto a mano';
        }
        if ($card === null && $sets === [] && $line['set_code'] === '' && $line['set_name'] === '' && $line['name'] !== '') {
            // A set code written inside the description ("Charizard ex OBF 125").
            foreach (preg_split('/[\s,;()\[\]\-]+/', $line['name']) as $word) {
                if (preg_match('/^[A-Z][A-Z0-9]{1,5}$/', $word) && isset($cat->byCode[bx_imp_norm($word)])) {
                    $sets = $cat->byCode[bx_imp_norm($word)];
                    break;
                }
            }
        }
        if ($card === null && $number !== '') {
            $candidates = [];
            if ($sets !== []) {
                foreach ($sets as $setId) {
                    if (($c = $cat->card($setId, $number)) !== null) {
                        $candidates[] = $c;
                    }
                }
            } elseif ($total !== null && ctype_digit($total)) {
                foreach ($cat->byCount[(int) $total] ?? [] as $setId) {
                    if (($c = $cat->card($setId, $number)) !== null) {
                        $candidates[] = $c;
                    }
                }
                if ($candidates !== []) {
                    $line['how'] = 'set riconosciuto dal numero ' . $number . '/' . $total;
                }
            }
            if (count($candidates) > 1 && $total !== null && ctype_digit($total)) {
                $sameTotal = array_values(array_filter($candidates, fn ($c) => ($cat->sets[$c['set_id']]['count'] ?? null) === (int) $total));
                $candidates = $sameTotal !== [] ? $sameTotal : $candidates;
            }
            if (count($candidates) > 1 && $line['name'] !== '') {
                $fit = array_values(array_filter($candidates, fn ($c) => bx_import_name_fits($line['name'], $c)));
                $candidates = $fit !== [] ? $fit : $candidates;
            }
            if (count($candidates) === 1) {
                $card = $candidates[0];
                $line['how'] ??= 'set e numero';
            } elseif (count($candidates) > 1) {
                $line['status'] = 'generico';
                $line['candidates'] = array_slice(array_column($candidates, 'card_id'), 0, 8);
                $line['category'] = $line['grader'] !== null ? 'graded' : 'altro';
                $line['problem'] = count($candidates) . ' set hanno la carta ' . $number . ($total ? "/$total" : '') . ': scegli quella giusta';
                $out[] = $line;
                continue;
            } elseif ($sets !== []) {
                $doubt = 'il numero ' . $number . ' non esiste nel set';
            }
        }
        // 3. Name within the set
        if ($card === null && $sets !== [] && $line['name'] !== '' && $doubt === null) {
            $found = [];
            foreach ($sets as $setId) {
                array_push($found, ...$cat->byNameIn($setId, $line['name']));
            }
            if (count($found) === 1) {
                $card = $found[0];
                $line['how'] = 'nome nel set';
            } elseif (count($found) > 1) {
                $line['status'] = 'generico';
                $line['candidates'] = array_slice(array_column($found, 'card_id'), 0, 8);
                $line['category'] = $line['grader'] !== null ? 'graded' : 'altro';
                $line['problem'] = count($found) . ' carte con questo nome nel set: scegli quella giusta';
                $out[] = $line;
                continue;
            }
        }
        if ($card === null) {
            $line['status'] = 'generico';
            $line['problem'] = $doubt ?? match (true) {
                $line['cardmarket_id'] !== null => 'id Cardmarket non presente nel catalogo',
                $sets === [] && ($line['set_code'] !== '' || $line['set_name'] !== '') => 'set non riconosciuto (“' . mb_substr($line['set_code'] ?: $line['set_name'], 0, 30) . '”)',
                $number === '' && $sets === [] => 'nessun set né numero: entra come prodotto (box, bustine, accessori, carte da sistemare)',
                $number === '' => 'manca il numero della carta',
                default => 'carta non trovata nel catalogo',
            };
            $line['category'] = $line['grader'] !== null ? 'graded' : bx_import_guess_category($line['category_text'], $line['name']);
            if (in_array($line['category'], ['sigillato', 'accessorio'], true) && $number === '' && $sets === []) {
                $line['problem'] = ($line['category'] === 'sigillato' ? 'entra tra i sigillati (box, bustine, ETB)' : 'entra tra gli accessori') . ', riconosciuto dal nome';
            }
            if ($line['grader'] !== null) {
                $line['problem'] = 'carta gradata non trovata nel catalogo (' . $line['problem'] . '): entra in Graded senza collegamento';
            }
            $out[] = $line;
            continue;
        }
        $line['category'] = $line['grader'] !== null ? 'graded' : 'carta';
        $line['card'] = [
            'card_id' => $card['card_id'], 'set_id' => $card['set_id'], 'number' => $card['local_number'],
            'set_code' => $catalog($card['game'] ?? $line['game'])->sets[$card['set_id']]['abbr'] ?? null,
            'name' => bx_import_card_name($card, $line['lang']),
        ];
        $line['status'] = 'carta';
        if ($line['how'] !== 'scelta a mano' && $line['name'] !== '' && !bx_import_name_fits(preg_replace('/\b[A-Za-z]{0,4}\d{1,4}\s*\/\s*[A-Za-z]{0,4}\d{1,4}\b/', '', $line['name']) ?? '', $card)) {
            $line['status'] = 'carta_dubbia';
            $line['problem'] = 'nel file c’è “' . mb_substr($line['name'], 0, 40) . '”, nel catalogo “' . $line['card']['name'] . '”';
        }
        $out[] = $line;
    }
    // Rows with only a name, that look like single cards: the catalogue's cards with that name, to choose from.
    $names = [];
    foreach ($out as $i => $l) {
        if ($l['status'] === 'generico' && $l['candidates'] === [] && $l['name'] !== '' && in_array($l['category'], ['altro', 'graded'], true)) {
            $names[mb_strtolower(trim($l['name']))][] = $i;
        }
    }
    foreach (array_chunk(array_keys($names), 2000) as $chunk) {
        $found = [];
        foreach (rows("SELECT DISTINCT lower(t.name) AS n, c.card_id, s.release_date FROM card_translations t JOIN cards c ON c.card_id = t.card_id
                       JOIN sets s ON s.set_id = c.set_id WHERE lower(t.name) IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))
                       ORDER BY s.release_date DESC NULLS LAST", [json_encode($chunk)]) as $r) {
            if (count($found[$r['n']] ?? []) < 12) {
                $found[$r['n']][] = $r['card_id'];
            }
        }
        foreach ($found as $n => $ids) {
            foreach ($names[$n] ?? [] as $i) {
                $out[$i]['candidates'] = $ids;
                if (str_starts_with((string) $out[$i]['problem'], 'nessun set né numero')) {
                    $out[$i]['problem'] = 'nessun set né numero: ' . (count($ids) === 1 ? 'una carta del catalogo ha questo nome, confermala' : count($ids) . ' carte del catalogo hanno questo nome, scegli quella giusta')
                        . ' o mettila in una categoria';
                }
            }
        }
    }
    return $out;
}

/** The card's name in the line's language when known, else English, else any. */
function bx_import_card_name(array $card, string $lang): string
{
    static $cache = [];
    $key = $card['card_id'] . '|' . $lang;
    if (!isset($cache[$key])) {
        $found = row('SELECT name FROM card_translations WHERE card_id = ? ORDER BY (lang = ?) DESC, (lang = \'en\') DESC LIMIT 1', [$card['card_id'], $lang]);
        $cache[$key] = $found['name'] ?? ($card['names'][0] ?? $card['card_id']);
    }
    return $cache[$key];
}

/** The product a line becomes, as bx_product_for wants it. */
function bx_import_product(array $line): array
{
    if ($line['card'] !== null) {
        return ['card_id' => $line['card']['card_id'], 'game' => $line['game'], 'name' => $line['card']['name'],
            'set_code' => $line['card']['set_code'] ?? $line['card']['set_id'], 'number' => $line['card']['number'],
            'lang' => $line['lang'], 'card_condition' => $line['condition'], 'variant' => $line['variant'],
            'category' => $line['category'], 'grader' => $line['grader'], 'grade' => $line['grade'], 'cert' => $line['cert'] !== '' ? $line['cert'] : null];
    }
    $name = $line['name'] !== '' ? $line['name'] : ($line['code'] !== '' ? 'Articolo ' . $line['code'] : 'Articolo importato');
    $p = ['card_id' => null, 'game' => $line['game'], 'name' => mb_substr($name, 0, 200), 'set_code' => null, 'number' => null,
        'lang' => $line['lang'], 'card_condition' => $line['condition'], 'variant' => $line['variant'], 'category' => $line['category'],
        'grader' => $line['grader'], 'grade' => $line['grade'], 'cert' => $line['cert'] !== '' ? $line['cert'] : null];
    $slab = $line['grader'] !== null ? '|' . $line['grader'] . $line['grade'] . '|' . $line['cert'] : '';
    $p['sku'] = $line['code'] !== ''
        ? substr('GEN-' . strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $line['code']) ?? ''), 0, 64)
        : substr('GEN-' . strtoupper(substr(hash('sha256', bx_imp_norm($name) . '|' . $line['lang'] . '|' . $line['condition'] . '|' . $line['variant'] . $slab), 0, 12)), 0, 64);
    return $p;
}

// ---------------------------------------------------------------------------
// The preview
// ---------------------------------------------------------------------------

const BX_IMPORT_DEFAULT_OPTIONS = ['lang' => 'it', 'condition' => 'near_mint', 'game' => 'pokemon', 'mode' => 'aggiungi',
    'price_missing' => 'vuoto', 'cost_pct' => null, 'from_gestionale' => false];

function bx_import_options(array $given, array $old = BX_IMPORT_DEFAULT_OPTIONS): array
{
    $o = array_merge(BX_IMPORT_DEFAULT_OPTIONS, $old);
    if (isset($given['lang']) && bx_import_lang((string) $given['lang']) !== null) {
        $o['lang'] = bx_import_lang((string) $given['lang']);
    }
    if (isset($given['condition']) && in_array($given['condition'], ['mint', 'near_mint', 'excellent', 'good', 'light_played', 'played', 'poor'], true)) {
        $o['condition'] = $given['condition'];
    }
    if (isset($given['game']) && in_array($given['game'], BX_IMPORT_GAMES, true)) {
        $o['game'] = $given['game'];
    }
    if (isset($given['mode']) && in_array($given['mode'], ['aggiungi', 'allinea'], true)) {
        $o['mode'] = $given['mode'];
    }
    if (isset($given['price_missing']) && in_array($given['price_missing'], ['vuoto', 'trend', 'low'], true)) {
        $o['price_missing'] = $given['price_missing'];
    }
    if (array_key_exists('cost_pct', $given)) {
        $pct = $given['cost_pct'];
        $o['cost_pct'] = $pct === null || $pct === '' ? null : max(1, min(100, (int) $pct));
    }
    if (array_key_exists('from_gestionale', $given)) {
        $o['from_gestionale'] = (bool) $given['from_gestionale'];
    }
    return $o;
}

/** Builds (or rebuilds) the lines and the summary of an import from its stored file. */
function bx_import_evaluate(array $shop, array $imp): array
{
    $sheets = json_decode($imp['raw'], true) ?: [];
    $rows = $sheets[$imp['sheet']] ?? (reset($sheets) ?: []);
    $headerRow = (int) $imp['header_row'];
    $header = $rows[$headerRow] ?? [];
    $mapping = json_decode($imp['mapping'], true) ?: [];
    $options = json_decode($imp['options'], true) ?: BX_IMPORT_DEFAULT_OPTIONS;
    $format = $imp['format'];
    $overrides = json_decode((string) ($imp['overrides'] ?? '{}'), true) ?: [];
    $cells = [];
    foreach (array_slice($rows, $headerRow + 1, null, true) as $i => $row) {
        if (implode('', $row) === '') {
            continue;
        }
        $c = bx_import_cells($row, $mapping, $options + ['_header' => $header], $format);
        $c['row'] = $i + 1;  // as the spreadsheet numbers it
        $c['override'] = $overrides[(string) $c['row']] ?? [];
        if (isset($c['override']['grader'])) {  // a slab completed by hand
            $c['grader'] = $c['override']['grader'] === '' ? null : $c['override']['grader'];
            $c['grade'] = $c['override']['grade'] ?? $c['grade'];
        }
        $cells[] = $c;
    }
    $lines = bx_import_match($cells);
    // A row with the exact code of a product the shop already has is that product (a backup of Cardoscope loaded again).
    $codes = array_values(array_unique(array_filter(array_map(fn ($l) => $l['code'] ?? '', $lines), fn ($c) => $c !== '')));
    $own = [];
    foreach (array_chunk($codes, 2000) as $chunk) {
        foreach (rows('SELECT * FROM biz_products WHERE shop_id = ? AND sku IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))', [$shop['id'], json_encode($chunk)]) as $known) {
            $own[$known['sku']] = $known;
        }
    }

    // Same product twice (two binders, two rows): one product, but every row is its own lot with its own cost.
    $products = [];
    foreach ($lines as $idx => $line) {
        if ($line['status'] === 'saltata') {
            continue;
        }
        $p = bx_import_product($line);
        $sku = $p['sku'] ?? bx_sku($p);
        if (($line['code'] ?? '') !== '' && isset($own[$line['code']])) {
            $known = $own[$line['code']];
            $sku = $known['sku'];
            $p = ['sku' => $sku] + array_intersect_key($known, array_flip(['card_id', 'game', 'name', 'set_code', 'number', 'lang', 'card_condition', 'variant', 'category', 'grader', 'grade', 'cert']));
            $line['status'] = $line['status'] === 'saltata' ? 'carta' : ($known['card_id'] !== null ? 'carta' : $line['status']);
        }
        if (!isset($products[$sku])) {
            $products[$sku] = ['sku' => $sku, 'product' => $p, 'qty' => 0, 'rows' => [], 'price' => null, 'lots' => [],
                'location' => '', 'status' => $line['status'], 'card' => $line['card']];
        }
        $e = &$products[$sku];
        $e['qty'] += $line['qty'];
        $e['rows'][] = $line['row'];
        $e['price'] ??= $line['price'];
        $e['lots'][] = ['qty' => $line['qty'], 'cost' => $line['cost'], 'location' => $line['location'], 'row' => $line['row']];
        if ($e['location'] === '' && $line['location'] !== '') {
            $e['location'] = $line['location'];
        }
        if ($line['status'] === 'carta_dubbia') {
            $e['status'] = 'carta_dubbia';
        }
        unset($e);
    }
    // Missing prices from Cardmarket, if asked.
    $market = [];
    if ($options['price_missing'] !== 'vuoto') {
        $ask = [];
        foreach ($products as $e) {
            if ($e['price'] === null && $e['card'] !== null) {
                $ask[] = ['card_id' => $e['card']['card_id'], 'v' => $e['product']['variant']];
            }
        }
        foreach (array_chunk($ask, 3000) as $chunk) {
            foreach (rows('SELECT x.card_id, x.v, ' . business_market_columns('x.v') . ' FROM jsonb_to_recordset(CAST(? AS jsonb)) AS x(card_id text, v text)
                           JOIN cards c ON c.card_id = x.card_id ' . BIZ_MARKET_JOIN, [json_encode($chunk)]) as $m) {
                $market[$m['card_id'] . '|' . $m['v']] = $options['price_missing'] === 'trend' ? $m['market_trend_cents'] : $m['market_low_cents'];
            }
        }
    }
    // What is already in stock (to show what changes).
    $existing = [];
    foreach (array_chunk(array_keys($products), 2000) as $chunk) {
        foreach (rows('SELECT sku, qty_on_hand, price_cents FROM biz_products WHERE shop_id = ? AND sku IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))',
            [$shop['id'], json_encode($chunk)]) as $p) {
            $existing[$p['sku']] = $p;
        }
    }
    $summary = ['rows' => count($lines), 'cards' => 0, 'doubtful' => 0, 'generic' => 0, 'skipped' => 0, 'products' => count($products),
        'copies' => 0, 'merged_rows' => 0, 'value_cost' => 0, 'value_price' => 0, 'no_price' => 0, 'price_from_market' => 0, 'no_cost' => 0,
        'already_in_stock' => 0, 'qty_after_change' => 0, 'free_rows' => 0, 'graded' => 0];
    foreach ($lines as $line) {
        $summary[match ($line['status']) { 'carta' => 'cards', 'carta_dubbia' => 'doubtful', 'generico' => 'generic', default => 'skipped' }]++;
    }
    foreach ($products as $sku => &$e) {
        if ($e['price'] === null && $e['card'] !== null && isset($market[$e['card']['card_id'] . '|' . $e['product']['variant']])) {
            $e['price'] = (int) $market[$e['card']['card_id'] . '|' . $e['product']['variant']];
            $e['price_from_market'] = true;
            $summary['price_from_market']++;
        }
        foreach ($e['lots'] as &$lot) {
            if ($lot['cost'] === null && $options['cost_pct'] !== null && $e['price'] !== null) {
                $lot['cost'] = (int) round($e['price'] * $options['cost_pct'] / 100);  // only where no cost was written: a gift stays 0
                $lot['cost_from_pct'] = true;
            }
        }
        unset($lot);
        $known = array_filter($e['lots'], fn ($l) => $l['cost'] !== null);
        $e['cost'] = $known === [] ? null : min(array_column($known, 'cost'));  // shown only; each lot keeps its own
        $e['before'] = isset($existing[$sku]) ? (int) $existing[$sku]['qty_on_hand'] : 0;
        $e['after'] = $options['mode'] === 'allinea' ? $e['qty'] : $e['before'] + $e['qty'];
        $summary['copies'] += $e['qty'];
        $summary['merged_rows'] += count($e['rows']) - 1;
        foreach ($e['lots'] as $lot) {
            $summary['value_cost'] += ($lot['cost'] ?? 0) * $lot['qty'];
            $summary['no_cost'] += $lot['cost'] === null ? 1 : 0;
            $summary['free_rows'] += $lot['cost'] === 0 ? 1 : 0;
        }
        $summary['value_price'] += ($e['price'] ?? 0) * $e['qty'];
        $summary['no_price'] += $e['price'] === null ? 1 : 0;
        $summary['graded'] += ($e['product']['grader'] ?? null) !== null ? $e['qty'] : 0;
        if (isset($existing[$sku])) {
            $summary['already_in_stock']++;
            $summary['qty_after_change'] += $e['after'] !== $e['before'] ? 1 : 0;
        }
    }
    unset($e);
    $summary['problems'] = bx_import_problems($lines, $products, $mapping, $options, $format, $imp, $shop);
    return [$lines, array_values($products), $summary];
}

/** What the shop should look at before confirming, each with the rows concerned. */
function bx_import_problems(array $lines, array $products, array $mapping, array $options, string $format, array $imp, array $shop): array
{
    $p = [];
    $add = function (string $code, string $text, array $rows = [], string $tone = 'warn') use (&$p) {
        $p[] = ['code' => $code, 'text' => $text, 'rows' => array_slice($rows, 0, 50), 'count' => count($rows), 'tone' => $tone];
    };
    if (!isset($mapping['name']) && !isset($mapping['number']) && !isset($mapping['cardmarket_id'])) {
        $add('colonne', 'Non trovo le colonne che dicono quale carta è (nome, numero, set o id Cardmarket): scegli tu le colonne qui sotto.', [], 'bad');
    }
    if (!isset($mapping['qty'])) {
        $add('quantita', 'Non c’è una colonna con la quantità: conto 1 copia per riga. Se ogni riga è una carta diversa con più copie, indica la colonna giusta.');
    }
    $plain = fn (string $t) => trim(preg_replace('/\s*\(“[^”]*”\)/u', '', $t) ?? $t);  // the value is in the rows listed
    foreach (['saltata' => 'Non entrano', 'generico' => 'Entrano come prodotti generici, non collegati al catalogo'] as $status => $title) {
        $byReason = [];
        foreach ($lines as $l) {
            if ($l['status'] === $status) {
                $byReason[$plain((string) $l['problem'])][] = $l['row'];
            }
        }
        uasort($byReason, fn ($x, $y) => count($y) <=> count($x));
        foreach ($byReason as $reason => $rows) {
            $add($status, "$title: $reason", $rows, $status === 'saltata' ? 'bad' : 'warn');
        }
    }
    $doubtful = array_column(array_filter($lines, fn ($l) => $l['status'] === 'carta_dubbia'), 'row');
    if ($doubtful !== []) {
        $add('carta_dubbia', 'Da controllare: carte riconosciute da set e numero, ma il nome nel file è diverso da quello del catalogo. Guarda le righe e correggi il numero se è sbagliato.', $doubtful);
    }
    $notes = [];
    foreach ($lines as $l) {
        foreach ($l['notes'] as $n) {
            $notes[$plain($n)][] = $l['row'];
        }
    }
    foreach ($notes as $n => $rows) {
        $add('nota', ucfirst($n), $rows);
    }
    $other = array_column(array_filter($lines, fn ($l) => $l['currency_other']), 'row');
    if ($other !== []) {
        $add('valuta', 'Alcuni prezzi sono in dollari o sterline: Cardoscope li legge come euro. Converti la colonna prima di importare.', $other, 'bad');
    }
    if ($format === 'tcgplayer' || $format === 'collectr') {
        $add('scala', 'Il file usa la scala americana delle condizioni: Lightly Played diventa Excellent, Moderately Played Good, Heavily Played Played.', [], 'info');
    }
    if (isset($mapping['price']) && in_array(bx_imp_norm((string) ($imp['_header'][$mapping['price']] ?? '')), ['marketprice', 'tcgmarketprice'], true)) {
        $add('prezzo_mercato', 'La colonna del prezzo è il prezzo di mercato dell’app, non il tuo prezzo di vendita: controlla che sia quello che vuoi.', [], 'warn');
    }
    $noCost = [];
    foreach ($products as $e) {
        foreach ($e['lots'] as $lot) {
            if ($lot['cost'] === null) {
                $noCost[] = $lot['row'];
            }
        }
    }
    sort($noCost);
    if ($noCost !== []) {
        $add('costo', 'Righe senza costo d’acquisto: restano “costo non indicato” (diverso da Gratis) e il margine di quelle copie non si può calcolare. Puoi scriverlo dopo nell’inventario, o usare una percentuale del prezzo.', $noCost, 'info');
    }
    $noPrice = count(array_filter($products, fn ($e) => $e['price'] === null));
    if ($noPrice > 0) {
        $add('prezzo', ($noPrice === 1 ? '1 prodotto' : "$noPrice prodotti") . ' senza prezzo di vendita' . ($options['price_missing'] === 'vuoto' ? ': puoi prenderlo dalla tendenza o dal minimo di Cardmarket.' : ' anche su Cardmarket.'), [], 'info');
    }
    $same = row("SELECT created_at, applied_at FROM biz_imports WHERE shop_id = ? AND file_hash = ? AND status = 'importato' AND id <> ? ORDER BY applied_at DESC LIMIT 1",
        [$shop['id'], $imp['file_hash'], $imp['id']]);
    if ($same !== null && $options['mode'] === 'aggiungi') {
        $add('doppio', 'Questo file è già stato importato il ' . date('d/m/Y', (int) $same['applied_at']) . ': importarlo di nuovo raddoppia le quantità. Scegli “Porta le quantità a quelle del file” oppure annulla.', [], 'bad');
    }
    $stocked = count(array_filter($products, fn ($e) => $e['before'] > 0));
    if ($stocked > 0) {
        $add('esistenti', $options['mode'] === 'aggiungi'
            ? "$stocked prodotti sono già in magazzino: le copie del file si aggiungono a quelle che hai."
            : "$stocked prodotti sono già in magazzino: le quantità diventano quelle del file.", [], 'info');
    }
    if (bx_import_connector_active($shop['id']) && !$options['from_gestionale']) {
        $add('gestionale', 'Hai un gestionale collegato: le quantità importate gli verranno scritte. Se questo file viene proprio dal gestionale, spunta “Il file viene dal mio gestionale” per non raddoppiarle là.', [], 'warn');
    }
    $graded = array_column(array_filter($lines, fn ($l) => $l['status'] !== 'saltata' && $l['grader'] !== null), 'row');
    if ($graded !== []) {
        $add('graded', 'Carte gradate: entrano nella categoria Graded, ognuna con casa di grading e voto, separate dalle copie non gradate.', $graded, 'info');
    }
    $free = [];
    foreach ($products as $e) {
        foreach ($e['lots'] as $lot) {
            if ($lot['cost'] === 0) {
                $free[] = $lot['row'];
            }
        }
    }
    if ($free !== []) {
        sort($free);
        $add('gratis', 'Copie a costo zero (regalate): il margine della loro vendita sarà l’intero prezzo.', $free, 'info');
    }
    return $p;
}

function bx_import_connector_active(string $shopId): bool
{
    return row('SELECT 1 AS x FROM biz_connectors WHERE shop_id = ? AND active = 1 LIMIT 1', [$shopId]) !== null;
}

/** What the app shows: summary, columns, and the rows (problems first), at most $limit. */
function bx_import_out(array $imp, ?array $lines = null, ?array $products = null, string $filter = 'tutte', int $limit = 300): array
{
    $sheets = json_decode($imp['sheets'], true);
    $raw = json_decode($imp['raw'], true);
    $rows = $raw[$imp['sheet']] ?? [];
    $header = $rows[(int) $imp['header_row']] ?? [];
    $mapping = json_decode($imp['mapping'], true) ?: [];
    $byColumn = array_flip(array_map('intval', $mapping));
    $columns = [];
    foreach ($header as $i => $title) {
        $samples = [];
        foreach (array_slice($rows, (int) $imp['header_row'] + 1, 6) as $r) {
            if (($r[$i] ?? '') !== '') {
                $samples[] = mb_substr((string) $r[$i], 0, 40);
            }
        }
        $columns[] = ['index' => $i, 'title' => (string) $title, 'field' => $byColumn[$i] ?? null, 'samples' => array_slice($samples, 0, 3)];
    }
    $lines ??= json_decode($imp['lines'], true) ?: [];
    $order = ['saltata' => 0, 'generico' => 1, 'carta_dubbia' => 2, 'carta' => 3];
    $shown = array_filter($lines, fn ($l) => $filter === 'tutte' || $l['status'] === $filter || ($filter === 'graded' && ($l['grader'] ?? null) !== null)
        || ($filter === 'corrette' && ($l['override'] ?? []) !== []));
    usort($shown, fn ($a, $b) => [$order[$a['status']], $a['row']] <=> [$order[$b['status']], $b['row']]);
    $shown = array_slice($shown, 0, $limit);
    // The cards to choose from, with their set, for the rows shown.
    $ids = array_values(array_unique(array_merge(...array_map(fn ($l) => $l['candidates'] ?? [], $shown ?: [[]]))));
    $info = [];
    if ($ids !== []) {
        foreach (rows("SELECT c.card_id, c.local_number, s.abbreviation, s.official_count,
                              COALESCE((SELECT name FROM set_translations WHERE set_id = s.set_id AND lang = 'it'), (SELECT name FROM set_translations WHERE set_id = s.set_id AND lang = 'en'), s.set_id) AS set_name,
                              (SELECT name FROM card_translations WHERE card_id = c.card_id ORDER BY (lang = 'it') DESC, (lang = 'en') DESC LIMIT 1) AS name
                       FROM cards c JOIN sets s ON s.set_id = c.set_id WHERE c.card_id IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))", [json_encode($ids)]) as $c) {
            $info[$c['card_id']] = ['card_id' => $c['card_id'], 'name' => $c['name'] ?? $c['card_id'], 'set_code' => $c['abbreviation'],
                'set_name' => $c['set_name'], 'number' => $c['local_number'] . ($c['official_count'] ? '/' . $c['official_count'] : '')];
        }
    }
    $summary = json_decode($imp['summary'], true) ?: [];
    $money = fn (int $c) => bx_eur($c);
    return [
        'id' => $imp['id'], 'file_name' => $imp['file_name'], 'status' => $imp['status'],
        'format' => ['key' => $imp['format'], 'label' => BX_IMPORT_FORMATS[$imp['format']] ?? 'Foglio di calcolo'],
        'sheets' => $sheets, 'sheet' => $imp['sheet'], 'header_row' => (int) $imp['header_row'] + 1,
        'columns' => $columns, 'fields' => BX_IMPORT_FIELD_LABELS,
        'options' => json_decode($imp['options'], true),
        'summary' => array_merge($summary, [
            'value_cost' => $money((int) ($summary['value_cost'] ?? 0)), 'value_price' => $money((int) ($summary['value_price'] ?? 0)),
        ]),
        'rows' => array_map(fn ($l) => [
            'row' => $l['row'], 'status' => $l['status'], 'name' => $l['name'], 'set' => $l['set_code'] ?: $l['set_name'], 'number' => $l['number'],
            'qty' => $l['qty'], 'condition' => $l['condition'], 'lang' => $l['lang'], 'variant' => $l['variant'],
            'price' => $l['price'] === null ? null : bx_eur($l['price']), 'cost' => $l['cost'] === null ? null : bx_eur($l['cost']),
            'card' => $l['card'], 'how' => $l['how'], 'problem' => $l['problem'], 'notes' => $l['notes'],
            'category' => $l['category'] ?? null, 'grader' => $l['grader'] ?? null, 'grade' => $l['grade'] ?? null, 'cert' => ($l['cert'] ?? '') ?: null,
            'cost_free' => (bool) ($l['cost_free'] ?? false), 'override' => ($l['override'] ?? []) ?: null,
            'candidates' => array_values(array_filter(array_map(fn ($id) => $info[$id] ?? null, $l['candidates'] ?? []))),
        ], $shown),
        'rows_total' => count(array_filter($lines, fn ($l) => $filter === 'tutte' || $l['status'] === $filter || ($filter === 'graded' && ($l['grader'] ?? null) !== null)
            || ($filter === 'corrette' && ($l['override'] ?? []) !== []))),
        'categories' => BX_CATEGORIES,
        'graders' => BX_GRADERS,
        'applied' => (int) $imp['applied'], 'to_apply' => count($products ?? bx_import_stored_products($imp)),
        'result' => $imp['result'] ? (json_decode($imp['result'], true)['tally'] ?? null) : null,
        'created_at' => (int) $imp['created_at'], 'applied_at' => $imp['applied_at'] === null ? null : (int) $imp['applied_at'],
    ];
}

// ---------------------------------------------------------------------------
// Creating, changing, confirming, undoing
// ---------------------------------------------------------------------------

/** A new import from a file (base64) or pasted text: read, columns found, rows recognised. */
function bx_import_create(array $shop, array $user, array $body): array
{
    $name = mb_substr(trim((string) ($body['file_name'] ?? '')), 0, 120) ?: 'Testo incollato';
    if (isset($body['text'])) {
        $bytes = (string) $body['text'];
    } else {
        $bytes = base64_decode((string) ($body['content'] ?? ''), true);
        if ($bytes === false) {
            throw new HttpError(422, 'Il file non è arrivato intero: riprova.', ['field' => 'file']);
        }
    }
    $sheets = bx_import_read($name, $bytes);
    // The sheet with the most known titles, then the most rows.
    $best = null;
    $bestScore = -1;
    $info = [];
    foreach ($sheets as $sheetName => $rows) {
        $h = bx_import_header_row($rows);
        $hits = count(array_filter($rows[$h] ?? [], fn ($c) => bx_import_field_of((string) $c) !== null));
        $info[] = ['name' => (string) $sheetName, 'rows' => max(0, count($rows) - $h - 1)];
        $score = $hits * 1_000_000 + count($rows);
        if ($score > $bestScore) {
            [$best, $bestScore] = [(string) $sheetName, $score];
        }
    }
    $rows = $sheets[$best];
    $headerRow = bx_import_header_row($rows);
    $header = $rows[$headerRow];
    $imp = [
        'id' => bx_id(), 'shop_id' => $shop['id'], 'user_id' => $user['id'], 'file_name' => $name, 'file_hash' => hash('sha256', $bytes),
        'sheets' => json_encode($info), 'raw' => json_encode($sheets, JSON_INVALID_UTF8_SUBSTITUTE), 'sheet' => $best, 'header_row' => $headerRow,
        'format' => bx_import_format($header), 'mapping' => json_encode(bx_import_auto_mapping($header)),
        'options' => json_encode(bx_import_options($body['options'] ?? [])), 'status' => 'anteprima', 'applied' => 0, 'result' => null,
        'created_at' => time(), 'applied_at' => null,
    ];
    run('INSERT INTO biz_imports (id, shop_id, user_id, file_name, file_hash, sheets, raw, sheet, header_row, format, mapping, options, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$imp['id'], $imp['shop_id'], $imp['user_id'], $imp['file_name'], $imp['file_hash'], $imp['sheets'], $imp['raw'], $imp['sheet'],
         $imp['header_row'], $imp['format'], $imp['mapping'], $imp['options'], $imp['created_at']]);
    // Old previews nobody confirmed: gone after a week.
    run("DELETE FROM biz_imports WHERE shop_id = ? AND status = 'anteprima' AND created_at < ?", [$shop['id'], time() - 7 * 86400]);
    return bx_import_refresh($shop, $imp['id']);
}

/** Recomputes the preview after a change (sheet, row of titles, columns, options). */
function bx_import_update(array $shop, string $id, array $body): array
{
    $imp = bx_import_get($shop, $id);
    if ($imp['status'] !== 'anteprima') {
        throw new HttpError(409, 'Questo import è già stato confermato: per cambiarlo annullalo e caricalo di nuovo.');
    }
    $raw = json_decode($imp['raw'], true);
    $set = [];
    if (isset($body['sheet']) && isset($raw[(string) $body['sheet']])) {
        $set['sheet'] = (string) $body['sheet'];
        $set['header_row'] = bx_import_header_row($raw[$set['sheet']]);
        $set['mapping'] = json_encode(bx_import_auto_mapping($raw[$set['sheet']][$set['header_row']]));
        $set['format'] = bx_import_format($raw[$set['sheet']][$set['header_row']]);
    }
    $sheet = $set['sheet'] ?? $imp['sheet'];
    if (isset($body['header_row'])) {
        $h = (int) $body['header_row'] - 1;
        if ($h < 0 || $h >= min(30, count($raw[$sheet]))) {
            throw new HttpError(422, 'La riga dei titoli deve essere tra le prime 30.', ['field' => 'header_row']);
        }
        $set['header_row'] = $h;
        $set['mapping'] = json_encode(bx_import_auto_mapping($raw[$sheet][$h]));
        $set['format'] = bx_import_format($raw[$sheet][$h]);
    }
    if (isset($body['mapping']) && is_array($body['mapping'])) {
        $width = count($raw[$sheet][$set['header_row'] ?? (int) $imp['header_row']] ?? []);
        $mapping = [];
        $used = [];
        foreach ($body['mapping'] as $field => $col) {
            if (!isset(BX_IMPORT_FIELDS[$field]) || $col === null || $col === '') {
                continue;
            }
            $col = (int) $col;
            if ($col < 0 || $col >= $width) {
                throw new HttpError(422, 'Quella colonna non esiste nel file.', ['field' => 'mapping']);
            }
            if (isset($used[$col])) {
                throw new HttpError(422, 'Una colonna può avere un solo significato: “' . BX_IMPORT_FIELD_LABELS[$used[$col]] . '” e “' . BX_IMPORT_FIELD_LABELS[$field] . '” usano la stessa.', ['field' => 'mapping']);
            }
            $used[$col] = $field;
            $mapping[$field] = $col;
        }
        $set['mapping'] = json_encode($mapping);
    }
    if (isset($body['options']) && is_array($body['options'])) {
        $set['options'] = json_encode(bx_import_options($body['options'], json_decode($imp['options'], true) ?: []));
    }
    if (isset($body['overrides']) && is_array($body['overrides'])) {
        $set['overrides'] = json_encode(bx_import_merge_overrides(json_decode((string) ($imp['overrides'] ?? '{}'), true) ?: [], $body['overrides']));
    }
    if (isset($set['sheet']) || isset($set['header_row'])) {
        $set['overrides'] = '{}';  // other rows: the choices made by hand no longer apply
    }
    if ($set !== []) {
        $cols = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($set)));
        run("UPDATE biz_imports SET $cols WHERE id = ?", [...array_values($set), $id]);
    }
    return bx_import_refresh($shop, $id, (string) ($body['filter'] ?? 'tutte'));
}

/**
 * Choices made by hand, per row of the file: {"12": {card_id} | {set_id, number?} | {category} | {grader, grade} | {skip: true} | null}.
 * null takes the row back to what the file says.
 */
function bx_import_merge_overrides(array $old, array $changes): array
{
    if (count($changes) > BX_IMPORT_MAX_ROWS) {
        throw new HttpError(422, 'Troppe righe in una volta.', ['field' => 'overrides']);
    }
    foreach ($changes as $row => $o) {
        $row = (string) (int) $row;
        if ($o === null || $o === []) {
            unset($old[$row]);
            continue;
        }
        if (!is_array($o)) {
            throw new HttpError(422, 'Correzione non valida.', ['field' => 'overrides']);
        }
        $clean = [];
        if (!empty($o['skip'])) {
            $clean['skip'] = true;
        }
        if (isset($o['card_id']) && is_string($o['card_id']) && strlen($o['card_id']) <= 64) {
            if (row('SELECT 1 AS x FROM cards WHERE card_id = ?', [$o['card_id']]) === null) {
                throw new HttpError(422, 'Quella carta non è nel catalogo.', ['field' => 'card_id']);
            }
            $clean['card_id'] = $o['card_id'];
        }
        if (isset($o['set_id']) && is_string($o['set_id'])) {
            if (row('SELECT 1 AS x FROM sets WHERE set_id = ?', [$o['set_id']]) === null) {
                throw new HttpError(422, 'Quel set non è nel catalogo.', ['field' => 'set_id']);
            }
            $clean['set_id'] = $o['set_id'];
            if (isset($o['number']) && trim((string) $o['number']) !== '') {
                $clean['number'] = mb_substr(trim((string) $o['number']), 0, 12);
            }
        }
        if (isset($o['category'])) {
            if (!isset(BX_CATEGORIES[$o['category']])) {
                throw new HttpError(422, 'Categoria sconosciuta.', ['field' => 'category']);
            }
            $clean['category'] = $o['category'];
        }
        if (array_key_exists('grader', $o)) {
            $clean['grader'] = mb_strtoupper(mb_substr(trim((string) $o['grader']), 0, 20));
            $clean['grade'] = isset($o['grade']) ? mb_substr(str_replace(',', '.', trim((string) $o['grade'])), 0, 6) : null;
        }
        $old[$row] = array_merge($old[$row] ?? [], $clean);
        if (isset($clean['card_id'])) {
            unset($old[$row]['set_id'], $old[$row]['number'], $old[$row]['category'], $old[$row]['skip']);
        } elseif (isset($clean['set_id'])) {
            unset($old[$row]['card_id'], $old[$row]['category'], $old[$row]['skip']);
        } elseif (isset($clean['category'])) {
            unset($old[$row]['card_id'], $old[$row]['set_id'], $old[$row]['number'], $old[$row]['skip']);
        }
    }
    return $old;
}

/** Pokémon sets, newest first, to point rows at the right one by hand. */
function bx_import_sets(string $game = 'pokemon'): array
{
    return array_map(fn ($r) => ['set_id' => $r['set_id'], 'code' => $r['abbreviation'], 'name' => $r['name'], 'count' => $r['official_count'] === null ? null : (int) $r['official_count']],
        rows("SELECT s.set_id, s.abbreviation, s.official_count,
                     COALESCE((SELECT name FROM set_translations WHERE set_id = s.set_id AND lang = 'it'), (SELECT name FROM set_translations WHERE set_id = s.set_id AND lang = 'en'), s.set_id) AS name
              FROM sets s WHERE s.game = ? ORDER BY s.release_date DESC NULLS LAST, s.set_id", [$game]));
}

function bx_import_get(array $shop, string $id): array
{
    return row('SELECT * FROM biz_imports WHERE id = ? AND shop_id = ?', [$id, $shop['id']]) ?? throw new HttpError(404, 'Import non trovato.');
}

/** Evaluates and stores the lines and summary of a preview; returns what the app shows. */
function bx_import_refresh(array $shop, string $id, string $filter = 'tutte'): array
{
    $imp = bx_import_get($shop, $id);
    $raw = json_decode($imp['raw'], true);
    $imp['_header'] = $raw[$imp['sheet']][(int) $imp['header_row']] ?? [];
    [$lines, $products, $summary] = bx_import_evaluate($shop, $imp);
    $imp['lines'] = json_encode($lines, JSON_INVALID_UTF8_SUBSTITUTE);
    $imp['summary'] = json_encode($summary);
    // The products to load stay with the preview: the confirmation loads exactly what was shown.
    $imp['result'] = json_encode(['products' => $products], JSON_INVALID_UTF8_SUBSTITUTE);
    run('UPDATE biz_imports SET lines = ?, summary = ?, result = ? WHERE id = ?', [$imp['lines'], $imp['summary'], $imp['result'], $id]);
    return bx_import_out($imp, $lines, $products, $filter);
}

/** Products stored with a preview (kept in result.products until confirmed). */
function bx_import_stored_products(array $imp): array
{
    $r = json_decode((string) $imp['result'], true) ?: [];
    return $r['products'] ?? [];
}

/**
 * Loads up to BX_IMPORT_CHUNK products, from where the last call stopped.
 * Call again until 'finished'. Every row has its own key: repeating a call,
 * or two calls at once, never loads a product twice.
 */
function bx_import_confirm(array $shop, array $user, string $id): array
{
    $imp = bx_import_get($shop, $id);
    if (!in_array($imp['status'], ['anteprima', 'in_corso'], true)) {
        throw new HttpError(409, $imp['status'] === 'importato' ? 'Questo import è già stato fatto.' : 'Questo import è stato annullato: caricalo di nuovo.');
    }
    $summary = json_decode($imp['summary'], true) ?: [];
    if (($summary['products'] ?? 0) === 0) {
        throw new HttpError(422, 'Non c’è niente da importare: controlla le colonne nell’anteprima.');
    }
    $stored = json_decode((string) $imp['result'], true) ?: [];
    $products = $stored['products'] ?? [];
    $options = json_decode($imp['options'], true) ?: BX_IMPORT_DEFAULT_OPTIONS;
    $tally = $stored['tally'] ?? ['created' => 0, 'loaded_copies' => 0, 'removed_copies' => 0, 'prices_set' => 0, 'unchanged' => 0, 'not_lowered' => []];
    if ($imp['status'] === 'anteprima' && row('SELECT 1 AS x FROM biz_snapshots WHERE shop_id = ? AND import_id = ?', [$shop['id'], $id]) === null) {
        bx_snapshot_take($shop['id'], 'prima_import', $user['id'], $id);  // "back to before this file" in one click (biz/archive.php)
    }
    run("UPDATE biz_imports SET status = 'in_corso' WHERE id = ? AND status = 'anteprima'", [$id]);
    $start = (int) $imp['applied'];
    $end = min(count($products), $start + BX_IMPORT_CHUNK);
    $outbox = !$options['from_gestionale'];
    for ($i = $start; $i < $end; $i++) {
        $e = $products[$i];
        $known = row('SELECT * FROM biz_products WHERE shop_id = ? AND sku = ?', [$shop['id'], $e['sku']]);
        $product = $known ?? bx_product_for($shop['id'], $e['product'] + ['sku' => $e['sku'], 'price_cents' => $e['price']]);
        $created = $known === null;
        $tally['created'] += $created ? 1 : 0;
        if (!$created && $e['price'] !== null && (int) ($product['price_cents'] ?? -1) !== (int) $e['price']) {
            bx_set_price($shop['id'], $product['id'], (int) $e['price'], null, $outbox);
            $tally['prices_set']++;
        } elseif ($created && $e['price'] !== null) {
            $tally['prices_set']++;
        }
        if ($e['location'] !== '' && empty($product['location'])) {
            run('UPDATE biz_products SET location = ? WHERE id = ?', [$e['location'], $product['id']]);
        }
        $onHand = (int) row('SELECT qty_on_hand FROM biz_products WHERE id = ?', [$product['id']])['qty_on_hand'];
        $delta = $options['mode'] === 'allinea' ? $e['qty'] - $onHand : $e['qty'];
        if ($options['mode'] === 'allinea' && $delta < 0) {
            $reserved = (int) row('SELECT qty_reserved FROM biz_products WHERE id = ?', [$product['id']])['qty_reserved'];
            if ($e['qty'] < $reserved) {
                $delta = $reserved - $onHand;  // never below what open orders already hold
                $tally['not_lowered'][] = $e['sku'];
            }
        }
        $moveId = null;
        // Every row of the file is a lot with its own cost (aligning: the rows in order, up to the copies to add).
        $lots = [];
        $left = $delta;
        foreach ($e['lots'] ?? [] as $lot) {
            if ($left <= 0) {
                break;
            }
            $n = min($left, (int) $lot['qty']);
            $lots[] = [$n, $lot['cost'], $lot['location'] ?: null, 'Riga ' . $lot['row'] . ' di ' . mb_substr($imp['file_name'], 0, 60)];
            $left -= $n;
        }
        if ($delta !== 0) {
            [$move] = bx_move($shop['id'], $product['id'], $delta > 0 ? 'carico_iniziale' : 'rettifica', $delta, [
                'lots' => $delta > 0 ? $lots : null, 'note' => 'Importato da ' . mb_substr($imp['file_name'], 0, 80),
                'doc_type' => 'import', 'doc_id' => $id, 'channel' => 'banco', 'user_id' => $user['id'], 'idem' => "import:$id:{$e['sku']}",
                'no_outbox' => !$outbox,
            ]);
            $moveId = $move['id'];
            $tally[$delta > 0 ? 'loaded_copies' : 'removed_copies'] += abs($delta);
        } else {
            $tally['unchanged']++;
        }
        run('INSERT INTO biz_import_moves (import_id, product_id, move_id, qty, created_product) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (import_id, product_id) DO NOTHING', [$id, $product['id'], $moveId, $delta, $created ? 1 : 0]);
    }
    $finished = $end >= count($products);
    $stored['tally'] = $tally;
    run('UPDATE biz_imports SET applied = ?, result = ?, status = ?, applied_at = ? WHERE id = ?',
        [$end, json_encode($stored), $finished ? 'importato' : 'in_corso', $finished ? time() : null, $id]);
    return ['done' => $end, 'total' => count($products), 'finished' => $finished, 'tally' => $tally];
}

/**
 * Undoes an import: takes back the copies it loaded (not those sold since:
 * they are listed), gives back what it removed, and deletes the products it
 * created that have nothing else on them.
 */
function bx_import_undo(array $shop, array $user, string $id): array
{
    $imp = bx_import_get($shop, $id);
    if (!in_array($imp['status'], ['importato', 'in_corso'], true)) {
        throw new HttpError(409, 'Solo un import fatto si può annullare.');
    }
    $result = ['copies_taken_back' => 0, 'copies_given_back' => 0, 'products_deleted' => 0, 'already_sold' => []];
    foreach (rows('SELECT m.*, p.sku, p.qty_on_hand, p.qty_reserved FROM biz_import_moves m JOIN biz_products p ON p.id = m.product_id WHERE m.import_id = ?', [$id]) as $m) {
        $qty = (int) $m['qty'];
        if ($qty > 0) {
            $back = min($qty, max(0, (int) $m['qty_on_hand'] - (int) $m['qty_reserved']));
            if ($back < $qty) {
                $result['already_sold'][] = ['sku' => $m['sku'], 'copies' => $qty - $back];
            }
            if ($back > 0) {
                bx_move($shop['id'], $m['product_id'], 'rettifica', -$back, ['note' => 'Import annullato', 'doc_type' => 'import', 'doc_id' => $id,
                    'user_id' => $user['id'], 'idem' => "import-undo:$id:{$m['product_id']}", 'from_doc' => ['import', $id]]);
                $result['copies_taken_back'] += $back;
            }
        } elseif ($qty < 0) {
            bx_move($shop['id'], $m['product_id'], 'rettifica', -$qty, ['note' => 'Import annullato', 'doc_type' => 'import', 'doc_id' => $id,
                'user_id' => $user['id'], 'idem' => "import-undo:$id:{$m['product_id']}"]);
            $result['copies_given_back'] += -$qty;
        }
        if ((int) $m['created_product'] === 1) {
            $other = row("SELECT 1 AS x FROM biz_moves WHERE product_id = ? AND (doc_type IS DISTINCT FROM 'import' OR doc_id IS DISTINCT FROM ?) LIMIT 1", [$m['product_id'], $id]);
            $lines = row('SELECT 1 AS x FROM biz_order_lines WHERE product_id = ? LIMIT 1', [$m['product_id']]);
            if ($other === null && $lines === null && (int) row('SELECT qty_on_hand FROM biz_products WHERE id = ?', [$m['product_id']])['qty_on_hand'] === 0) {
                run('DELETE FROM biz_moves WHERE product_id = ?', [$m['product_id']]);
                run('DELETE FROM biz_products WHERE id = ?', [$m['product_id']]);
                $result['products_deleted']++;
            }
        }
    }
    run("UPDATE biz_imports SET status = 'annullato', undone_at = ? WHERE id = ?", [time(), $id]);
    return $result;
}

/** Days the rows of an imported file are kept: after that only the result in stock and the summary stay. */
const BX_IMPORT_KEEP_DAYS = 30;

/**
 * The worker: the content of imported files goes BX_IMPORT_KEEP_DAYS days
 * after the import (it may hold names of suppliers or notes); what came into
 * stock, the summary and the undo stay. Returns how many imports were emptied.
 */
function bx_import_forget_old(?int $now = null): int
{
    $before = ($now ?? time()) - BX_IMPORT_KEEP_DAYS * 86400;
    return run("UPDATE biz_imports SET raw = '{}', lines = '[]', overrides = '{}',
                       result = COALESCE(jsonb_build_object('tally', CAST(result AS jsonb) -> 'tally'), '{}'::jsonb)::text
                WHERE status IN ('importato', 'annullato') AND COALESCE(applied_at, created_at) < ? AND raw <> '{}'", [$before]);
}

/** The shop's recent imports (to resume one or undo it). */
function bx_import_list(array $shop): array
{
    return array_map(fn ($i) => [
        'id' => $i['id'], 'file_name' => $i['file_name'], 'status' => $i['status'], 'format' => BX_IMPORT_FORMATS[$i['format']] ?? 'Foglio di calcolo',
        'summary' => json_decode($i['summary'], true), 'applied' => (int) $i['applied'], 'created_at' => (int) $i['created_at'],
        'applied_at' => $i['applied_at'] === null ? null : (int) $i['applied_at'], 'undone_at' => $i['undone_at'] === null ? null : (int) $i['undone_at'],
    ], rows('SELECT id, file_name, status, format, summary, applied, created_at, applied_at, undone_at FROM biz_imports WHERE shop_id = ? ORDER BY created_at DESC LIMIT 10', [$shop['id']]));
}
