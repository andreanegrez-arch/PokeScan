<?php
// The trainer profile: who the person is (asked at the first sign-in), the
// photo or drawn avatar, the badges earned in the app and the wishlist.
//
//   GET    /profile                 the profile (null until filled in) and the badges
//   PUT    /profile                 creates or changes it
//   GET    /profile/avatar          the photo (JPEG), the person's own
//   PUT    /profile/avatar  {image} a photo (base64: JPEG, PNG, WEBP, GIF, BMP), or {drawn: {...}}
//   DELETE /profile/avatar          back to the drawn avatar
//   GET    /wishlist?lang=it        the cards wished for
//   PUT    /wishlist/{card_id}      adds a card {max_price?}
//   DELETE /wishlist/{card_id}      removes it
//
// Asked at the first sign-in and required: a name (or nickname), the date of
// birth (accounts from 14 years; offers only from 18, later) and the
// province (counts by area for the shops, later). Everything else is
// optional. Surname, town and postcode are not asked here: only when someone
// joins a shop's club or sells, where they serve a purpose.
//
// Everything here is the person's own, in the personal area: the personal
// database role sees only the person's rows (biz/rls.php).
declare(strict_types=1);

const PROFILE_MIN_AGE = 14;
const PROFILE_MARKETING_AGE = 18;
const WISHLIST_MAX = 500;
const AVATAR_SIZE = 512;
const AVATAR_MAX_BYTES = 10 * 1024 * 1024;

/** Italian provinces by their car-plate code; EE: outside Italy. Sardinia with both the old and the new ones. */
const PROFILE_PROVINCES = [
    'AG', 'AL', 'AN', 'AO', 'AP', 'AQ', 'AR', 'AT', 'AV', 'BA', 'BG', 'BI', 'BL', 'BN', 'BO', 'BR', 'BS', 'BT', 'BZ',
    'CA', 'CB', 'CE', 'CH', 'CI', 'CL', 'CN', 'CO', 'CR', 'CS', 'CT', 'CZ', 'EN', 'FC', 'FE', 'FG', 'FI', 'FM', 'FR',
    'GE', 'GO', 'GR', 'IM', 'IS', 'KR', 'LC', 'LE', 'LI', 'LO', 'LT', 'LU', 'MB', 'MC', 'ME', 'MI', 'MN', 'MO', 'MS',
    'MT', 'NA', 'NO', 'NU', 'OG', 'OR', 'OT', 'PA', 'PC', 'PD', 'PE', 'PG', 'PI', 'PN', 'PO', 'PR', 'PT', 'PU', 'PV',
    'PZ', 'RA', 'RC', 'RE', 'RG', 'RI', 'RM', 'RN', 'RO', 'SA', 'SI', 'SO', 'SP', 'SR', 'SS', 'SU', 'SV', 'TA', 'TE',
    'TN', 'TO', 'TP', 'TR', 'TS', 'TV', 'UD', 'VA', 'VB', 'VC', 'VE', 'VI', 'VR', 'VS', 'VT', 'VV', 'EE',
];
const PROFILE_SEX = ['m', 'f', 'x', 'nd'];
const PROFILE_PLAYING = ['lt1', '1-3', '3-10', 'gt10'];
const PROFILE_INTERESTS = ['collezione', 'gioco', 'scambi'];
/** The games someone is into (any of them, in this order). */
const PROFILE_GAMES = ['pokemon', 'magic', 'onepiece', 'yugioh'];
/** The drawn avatar's pieces: the same as the Team's (biz/team.php, components/TeamAvatar.tsx). */
const PROFILE_DRAWN = BX_TEAM_AVATAR;

function profile_migrate(PDO $db): void
{
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS acct_profiles (
        user_id        TEXT PRIMARY KEY REFERENCES acct_users (id) ON DELETE CASCADE,
        nickname       TEXT   NOT NULL,
        birth_date     DATE   NOT NULL,
        province       TEXT   NOT NULL,
        sex            TEXT,
        playing_since  TEXT,
        interests      TEXT   NOT NULL DEFAULT '[]',
        games          TEXT   NOT NULL DEFAULT '[]',
        fav_card_id    TEXT,
        drawn          TEXT,
        badges_best    TEXT   NOT NULL DEFAULT '{}',
        created_at     BIGINT NOT NULL,
        updated_at     BIGINT NOT NULL
    )
    SQL);
    $db->exec("ALTER TABLE acct_profiles ADD COLUMN IF NOT EXISTS games TEXT NOT NULL DEFAULT '[]'");
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS acct_avatars (
        user_id     TEXT PRIMARY KEY REFERENCES acct_users (id) ON DELETE CASCADE,
        content     BYTEA  NOT NULL,
        updated_at  BIGINT NOT NULL
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS acct_wishlist (
        user_id     TEXT NOT NULL REFERENCES acct_users (id) ON DELETE CASCADE,
        card_id     TEXT NOT NULL,
        max_price   NUMERIC(10, 2),
        created_at  BIGINT NOT NULL,
        PRIMARY KEY (user_id, card_id)
    )
    SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS acct_wishlist_card ON acct_wishlist (card_id)');
}

// ---------------------------------------------------------------------------
// The profile
// ---------------------------------------------------------------------------

/** Whole years between the birth date and today. */
function profile_age(string $birthDate, ?string $today = null): int
{
    $born = new DateTimeImmutable($birthDate);
    $now = new DateTimeImmutable($today ?? 'today');
    return $born->diff($now)->y;
}

/** The age band shown and counted (never the date itself). */
function profile_age_band(int $age): string
{
    return match (true) {
        $age < 18 => '14-17',
        $age < 25 => '18-24',
        $age < 35 => '25-34',
        $age < 45 => '35-44',
        $age < 55 => '45-54',
        default => '55+',
    };
}

/** Checks and normalises what the person sent; throws 422 naming the field. */
function profile_input(array $body, ?string $today = null): array
{
    $nickname = trim(preg_replace('/\s+/u', ' ', (string) ($body['nickname'] ?? '')));
    if (mb_strlen($nickname) < 2 || mb_strlen($nickname) > 30) {
        throw new HttpError(422, 'Scrivi un nome o soprannome da 2 a 30 caratteri.', ['field' => 'nickname']);
    }
    $birth = (string) ($body['birth_date'] ?? '');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $birth);
    if ($date === false || $date->format('Y-m-d') !== $birth) {
        throw new HttpError(422, 'Indica la data di nascita.', ['field' => 'birth_date']);
    }
    $age = profile_age($birth, $today);
    if ($date > new DateTimeImmutable($today ?? 'today') || $age > 110) {
        throw new HttpError(422, 'La data di nascita non è valida.', ['field' => 'birth_date']);
    }
    if ($age < PROFILE_MIN_AGE) {
        throw new HttpError(422, 'Per avere un account Cardoscope servono almeno 14 anni. Senza account puoi usare l’app lo stesso.',
            ['field' => 'birth_date', 'too_young' => true]);
    }
    $province = strtoupper(trim((string) ($body['province'] ?? '')));
    if (!in_array($province, PROFILE_PROVINCES, true)) {
        throw new HttpError(422, 'Scegli la provincia.', ['field' => 'province']);
    }
    $sex = profile_choice($body, 'sex', PROFILE_SEX);
    $playing = profile_choice($body, 'playing_since', PROFILE_PLAYING);

    $interests = $body['interests'] ?? [];
    if (!is_array($interests) || array_diff($interests, PROFILE_INTERESTS) !== []) {
        throw new HttpError(422, 'Interessi non validi.', ['field' => 'interests']);
    }
    $interests = array_values(array_intersect(PROFILE_INTERESTS, $interests));  // fixed order, no repeats
    $games = $body['games'] ?? [];
    if (!is_array($games) || array_diff($games, PROFILE_GAMES) !== []) {
        throw new HttpError(422, 'Giochi non validi.', ['field' => 'games']);
    }
    $games = array_values(array_intersect(PROFILE_GAMES, $games));

    $fav = $body['fav_card_id'] ?? null;
    if ($fav !== null && $fav !== '') {
        // The favourite Pokémon: a Pokémon card, never another game's.
        if (!is_string($fav) || row("SELECT 1 AS x FROM cards WHERE card_id = ? AND game = 'pokemon'", [$fav]) === null) {
            throw new HttpError(422, 'Scegli una carta Pokémon.', ['field' => 'fav_card_id']);
        }
    } else {
        $fav = null;
    }
    $drawn = null;
    if (isset($body['drawn'])) {
        $drawn = profile_drawn($body['drawn']);
    }
    return ['nickname' => $nickname, 'birth_date' => $birth, 'province' => $province, 'sex' => $sex,
        'playing_since' => $playing, 'interests' => $interests, 'games' => $games, 'fav_card_id' => $fav, 'drawn' => $drawn];
}

/** An optional choice among fixed values: null when not given. */
function profile_choice(array $body, string $key, array $allowed): ?string
{
    $value = $body[$key] ?? null;
    if ($value === null || $value === '') {
        return null;
    }
    if (!in_array($value, $allowed, true)) {
        throw new HttpError(422, "$key non valido.", ['field' => $key]);
    }
    return $value;
}

/** The drawn avatar, piece by piece; unknown pieces refused. */
function profile_drawn(mixed $drawn): array
{
    if (!is_array($drawn)) {
        throw new HttpError(422, 'Avatar non valido.', ['field' => 'drawn']);
    }
    $out = [];
    foreach (PROFILE_DRAWN as $piece => $allowed) {
        $value = $drawn[$piece] ?? $allowed[0];
        if (!in_array($value, $allowed, true)) {
            throw new HttpError(422, 'Avatar non valido.', ['field' => 'drawn']);
        }
        $out[$piece] = $value;
    }
    return $out;
}

/** The profile as the app shows it to its owner; null when not filled in yet. */
function profile_out(string $userId, string $lang = 'it'): ?array
{
    $p = row('SELECT * FROM acct_profiles WHERE user_id = ?', [$userId]);
    if ($p === null) {
        return null;
    }
    $avatar = row('SELECT updated_at FROM acct_avatars WHERE user_id = ?', [$userId]);
    $age = profile_age($p['birth_date']);
    $fav = $p['fav_card_id'] === null ? null : profile_card($p['fav_card_id'], $lang);
    return [
        'nickname' => $p['nickname'],
        'birth_date' => $p['birth_date'],
        'age_band' => profile_age_band($age),
        'adult' => $age >= PROFILE_MARKETING_AGE,
        'province' => $p['province'],
        'sex' => $p['sex'],
        'playing_since' => $p['playing_since'],
        'interests' => json_decode($p['interests'], true) ?: [],
        'games' => json_decode($p['games'] ?? '[]', true) ?: [],
        'fav_card' => $fav,
        'drawn' => $p['drawn'] === null ? null : json_decode($p['drawn'], true),
        'photo' => $avatar === null ? null : '/account/profile/avatar?v=' . (int) $avatar['updated_at'],
        'created_at' => (int) $p['created_at'],
    ];
}

/** A card's name, small picture and set, in the language asked (English when missing). */
function profile_card(string $cardId, string $lang = 'it'): ?array
{
    $card = row(
        "SELECT c.card_id, c.local_number, c.types, c.set_id,
                COALESCE(t.name, e.name) AS name, COALESCE(t.image_url, e.image_url) AS image_url, e.image_url AS image_en,
                COALESCE(st.name, se.name) AS set_name, s.abbreviation, s.official_count
           FROM cards c
           JOIN sets s ON s.set_id = c.set_id
           LEFT JOIN card_translations t ON t.card_id = c.card_id AND t.lang = ?
           LEFT JOIN card_translations e ON e.card_id = c.card_id AND e.lang = 'en'
           LEFT JOIN set_translations st ON st.set_id = c.set_id AND st.lang = ?
           LEFT JOIN set_translations se ON se.set_id = c.set_id AND se.lang = 'en'
          WHERE c.card_id = ?",
        [$lang, $lang, $cardId],
    );
    if ($card === null) {
        return null;
    }
    $types = profile_pg_array($card['types']);
    return [
        'card_id' => $card['card_id'],
        'name' => $card['name'],
        // The small picture, and the English one when the other is missing.
        'image_url' => profile_image($card['image_url']),
        'image_fallback_url' => $card['image_en'] === null || $card['image_en'] === $card['image_url'] ? null : profile_image($card['image_en']),
        'set_name' => $card['set_name'],
        'number' => $card['local_number'] . ($card['official_count'] ? '/' . $card['official_count'] : ''),
        'type' => $types[0] ?? null,
    ];
}

/**
 * TCGdex keeps the address without the size (add '/low.webp'); the other
 * games keep the whole file (Scryfall's "normal" size, already small enough).
 */
function profile_image(?string $url): ?string
{
    if ($url === null || $url === '') {
        return null;
    }
    return preg_match('~\.(jpe?g|png|webp)(\?|$)~i', $url) ? $url : $url . '/low.webp';
}

/** A PostgreSQL text array as PHP ('{Fire,Water}' -> ['Fire', 'Water']). */
function profile_pg_array(mixed $value): array
{
    if (is_array($value)) {
        return $value;
    }
    $value = trim((string) $value, '{}');
    return $value === '' ? [] : array_map(fn ($v) => trim($v, '"'), explode(',', $value));
}

/**
 * For /me: whether the profile is filled in, and the name and face to show in
 * the top bar. Null asks the app for the first-sign-in step.
 */
function profile_state(array $user): array
{
    $p = row('SELECT nickname, drawn FROM acct_profiles WHERE user_id = ?', [$user['id']]);
    if ($p === null) {
        return ['profile' => null];
    }
    $avatar = row('SELECT updated_at FROM acct_avatars WHERE user_id = ?', [$user['id']]);
    return ['profile' => [
        'nickname' => $p['nickname'],
        'drawn' => $p['drawn'] === null ? null : json_decode($p['drawn'], true),
        'photo' => $avatar === null ? null : '/account/profile/avatar?v=' . (int) $avatar['updated_at'],
    ]];
}

function profile_save(array $user, array $body): array
{
    $in = profile_input($body);
    $now = time();
    $existing = row('SELECT drawn FROM acct_profiles WHERE user_id = ?', [$user['id']]);
    $drawn = $in['drawn'] ?? ($existing === null ? null : json_decode((string) $existing['drawn'], true));
    run(
        'INSERT INTO acct_profiles (user_id, nickname, birth_date, province, sex, playing_since, interests, games, fav_card_id, drawn, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT (user_id) DO UPDATE SET nickname = excluded.nickname, birth_date = excluded.birth_date,
             province = excluded.province, sex = excluded.sex, playing_since = excluded.playing_since,
             interests = excluded.interests, games = excluded.games, fav_card_id = excluded.fav_card_id, drawn = excluded.drawn,
             updated_at = excluded.updated_at',
        [$user['id'], $in['nickname'], $in['birth_date'], $in['province'], $in['sex'], $in['playing_since'],
            json_encode($in['interests']), json_encode($in['games']), $in['fav_card_id'], $drawn === null ? null : json_encode($drawn), $now, $now],
    );
    return $in;
}

// ---------------------------------------------------------------------------
// The photo
// ---------------------------------------------------------------------------

/**
 * Any common picture in, a 512 x 512 JPEG out: cut to a square from the
 * middle, turned upright, and re-drawn, so nothing hidden in the file (the
 * place where the photo was taken, the phone) is kept.
 */
function profile_avatar_image(string $bytes): string
{
    if ($bytes === '' || strlen($bytes) > AVATAR_MAX_BYTES) {
        throw new HttpError(422, 'La foto deve pesare al massimo 10 MB.', ['field' => 'image']);
    }
    $info = @getimagesizefromstring($bytes);
    $allowed = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP, IMAGETYPE_BMP];
    if ($info === false || !in_array($info[2], $allowed, true)) {
        throw new HttpError(422, 'Formato non riconosciuto: usa JPG, PNG, WEBP o GIF.', ['field' => 'image']);
    }
    if ($info[0] * $info[1] > 40_000_000) {
        throw new HttpError(422, 'La foto è troppo grande: riducila sotto i 40 megapixel.', ['field' => 'image']);
    }
    $source = @imagecreatefromstring($bytes);
    if ($source === false) {
        throw new HttpError(422, 'Non riesco a leggere la foto: prova a salvarla in JPG o PNG.', ['field' => 'image']);
    }
    // Phones save photos sideways and note how to turn them.
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes));
        $turn = match ((int) ($exif['Orientation'] ?? 1)) { 3 => 180, 6 => -90, 8 => 90, default => 0 };
        if ($turn !== 0) {
            $source = imagerotate($source, $turn, 0);
        }
    }
    $w = imagesx($source);
    $h = imagesy($source);
    $side = min($w, $h);
    $out = imagecreatetruecolor(AVATAR_SIZE, AVATAR_SIZE);
    imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));  // transparent PNGs on white
    imagecopyresampled($out, $source, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), AVATAR_SIZE, AVATAR_SIZE, $side, $side);
    ob_start();
    imagejpeg($out, null, 85);
    return (string) ob_get_clean();
}

function profile_avatar_save(string $userId, string $jpeg): int
{
    $now = time();
    $stmt = db()->prepare(
        'INSERT INTO acct_avatars (user_id, content, updated_at) VALUES (?, ?, ?)
         ON CONFLICT (user_id) DO UPDATE SET content = excluded.content, updated_at = excluded.updated_at',
    );
    $stmt->bindValue(1, $userId);
    $stmt->bindValue(2, $jpeg, PDO::PARAM_LOB);
    $stmt->bindValue(3, $now, PDO::PARAM_INT);
    $stmt->execute();
    return $now;
}

function profile_avatar_bytes(string $userId): ?string
{
    $saved = row('SELECT content FROM acct_avatars WHERE user_id = ?', [$userId]);
    if ($saved === null) {
        return null;
    }
    $content = $saved['content'];
    return is_resource($content) ? (string) stream_get_contents($content) : (string) $content;
}

// ---------------------------------------------------------------------------
// Badges
// ---------------------------------------------------------------------------

/** Rarities that do not count as a hunt (TCGdex names). */
const PROFILE_PLAIN_RARITIES = ['Common', 'Uncommon', 'Rare', 'Rare Holo', 'None'];
/** Magic rarities hunted (Scryfall names). */
const PROFILE_MAGIC_HUNTED = ['mythic', 'special', 'bonus'];
/** Magic's old frame: sets released before the modern frame of Eighth Edition. */
const PROFILE_MAGIC_OLD_FRAME = '2003-07-28';

/** A list of text values as a PostgreSQL array literal. */
function profile_pg_list(array $values): string
{
    return '{' . implode(',', array_map(fn ($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v) . '"', $values)) . '}';
}

/** How many rows of the person's per-card table (wishlist, listings) are of each game. */
function profile_count_by_game(string $table, string $userId): array
{
    $out = [];
    foreach (rows("SELECT c.game, COUNT(*) AS n FROM $table t JOIN cards c ON c.card_id = t.card_id WHERE t.user_id = ? GROUP BY c.game", [$userId]) as $r) {
        $out[$r['game']] = (int) $r['n'];
    }
    return $out;
}

/**
 * The badges, in three groups: the general ones (scans, years of play), the
 * Pokémon ones and the Magic ones, each from that game's cards only. A level
 * once reached stays (cards sold or removed don't take it away): the best
 * level is kept in the profile.
 */
function profile_badges(string $userId, ?array $profile = null): array
{
    $profile ??= row('SELECT * FROM acct_profiles WHERE user_id = ?', [$userId]);
    $items = row('SELECT items FROM acct_collections WHERE user_id = ?', [$userId]);
    $ids = [];
    foreach ($items === null ? [] : (json_decode($items['items'], true) ?: []) as $item) {
        if (is_string($item['cardId'] ?? null)) {
            $ids[$item['cardId']] = true;
        }
    }
    $ids = array_keys($ids);
    $pokemon = ['cards' => 0, 'rare' => 0, 'sets' => 0];
    $magic = ['cards' => 0, 'hunted' => 0, 'sets' => 0, 'old' => 0];
    if ($ids !== []) {
        $list = profile_pg_list($ids);
        $counts = row(
            "SELECT COUNT(*) FILTER (WHERE c.game = 'pokemon') AS pokemon,
                    COUNT(*) FILTER (WHERE c.game = 'pokemon' AND c.rarity IS NOT NULL AND NOT (c.rarity = ANY(?::text[]))) AS rare,
                    COUNT(*) FILTER (WHERE c.game = 'magic') AS magic,
                    COUNT(*) FILTER (WHERE c.game = 'magic' AND c.rarity = ANY(?::text[])) AS hunted,
                    COUNT(DISTINCT c.set_id) FILTER (WHERE c.game = 'magic') AS magic_sets,
                    COUNT(*) FILTER (WHERE c.game = 'magic' AND s.release_date < ?::date) AS old
               FROM cards c JOIN sets s ON s.set_id = c.set_id
              WHERE c.card_id = ANY(?::text[])",
            [profile_pg_list(PROFILE_PLAIN_RARITIES), profile_pg_list(PROFILE_MAGIC_HUNTED), PROFILE_MAGIC_OLD_FRAME, $list],
        );
        // A Pokémon set is complete with every number up to the one printed after the slash.
        $done = (int) row(
            "SELECT COUNT(*) AS n FROM (
                 SELECT c.set_id FROM cards c JOIN sets s ON s.set_id = c.set_id
                  WHERE c.card_id = ANY(?::text[]) AND c.game = 'pokemon' AND s.official_count > 0
                    AND c.local_number ~ '^[0-9]+$' AND c.local_number::int BETWEEN 1 AND s.official_count
                  GROUP BY c.set_id, s.official_count
                 HAVING COUNT(DISTINCT c.local_number::int) >= s.official_count) done",
            [$list])['n'];
        $pokemon = ['cards' => (int) $counts['pokemon'], 'rare' => (int) $counts['rare'], 'sets' => $done];
        $magic = ['cards' => (int) $counts['magic'], 'hunted' => (int) $counts['hunted'], 'sets' => (int) $counts['magic_sets'], 'old' => (int) $counts['old']];
    }
    $scans = (int) (row('SELECT scans FROM acct_scan_counts WHERE user_id = ?', [$userId])['scans'] ?? 0);
    $listings = profile_count_by_game('acct_listings', $userId);
    $wished = profile_count_by_game('acct_wishlist', $userId);
    $interests = $profile === null ? [] : (json_decode((string) $profile['interests'], true) ?: []);
    $trades = in_array('scambi', $interests, true) ? 1 : 0;
    $years = ['lt1' => 1, '1-3' => 2, '3-10' => 3, 'gt10' => 4][$profile['playing_since'] ?? ''] ?? 0;

    // id => [group, value, thresholds of levels 1..n]
    $defs = [
        'occhio' => ['general', $scans, [25, 100, 500, 2000, 10000]],
        'duellante' => ['general', in_array('gioco', $interests, true) ? $years : 0, [1, 2, 3, 4]],
        'veterano' => ['general', $years, [2, 3, 4]],
        'collezionista' => ['pokemon', $pokemon['cards'], [10, 50, 150, 400, 1000]],
        'cacciatore' => ['pokemon', $pokemon['rare'], [1, 5, 15, 40, 100]],
        'completista' => ['pokemon', $pokemon['sets'], [1, 3, 5, 10, 20]],
        'mercante' => ['pokemon', ($listings['pokemon'] ?? 0) + $trades, [1, 5, 15, 40, 100]],
        'sognatore' => ['pokemon', $wished['pokemon'] ?? 0, [1, 10, 25, 50, 100]],
        'mtg_collezionista' => ['magic', $magic['cards'], [10, 50, 150, 400, 1000]],
        'mtg_mitiche' => ['magic', $magic['hunted'], [1, 5, 15, 40, 100]],
        'mtg_piani' => ['magic', $magic['sets'], [1, 5, 15, 40, 100]],
        'mtg_antiquario' => ['magic', $magic['old'], [1, 5, 15, 40, 100]],
        'mtg_mercante' => ['magic', $listings['magic'] ?? 0, [1, 5, 15, 40, 100]],
        'mtg_sognatore' => ['magic', $wished['magic'] ?? 0, [1, 10, 25, 50, 100]],
    ];
    $best = $profile === null ? [] : (json_decode((string) $profile['badges_best'], true) ?: []);
    $out = [];
    $changed = false;
    foreach ($defs as $id => [$group, $value, $steps]) {
        $level = 0;
        foreach ($steps as $i => $need) {
            if ($value >= $need) {
                $level = $i + 1;
            }
        }
        if ($level > (int) ($best[$id] ?? 0)) {
            $best[$id] = $level;
            $changed = true;
        }
        $level = max($level, (int) ($best[$id] ?? 0));
        $out[] = ['id' => $id, 'group' => $group, 'level' => $level, 'max_level' => count($steps), 'value' => $value,
            'next' => $steps[$level] ?? null];
    }
    // The favourite Pokémon's type: one badge, no levels.
    $type = null;
    if ($profile !== null && $profile['fav_card_id'] !== null) {
        $types = profile_pg_array(row('SELECT types FROM cards WHERE card_id = ?', [$profile['fav_card_id']])['types'] ?? '{}');
        $type = $types[0] ?? null;
    }
    $out[] = ['id' => 'tipo', 'group' => 'pokemon', 'level' => $type === null ? 0 : 1, 'max_level' => 1, 'value' => $type, 'next' => null];
    if ($changed && $profile !== null) {
        run('UPDATE acct_profiles SET badges_best = ? WHERE user_id = ?', [json_encode($best), $userId]);
    }
    return $out;
}

// ---------------------------------------------------------------------------
// The wishlist
// ---------------------------------------------------------------------------

function wishlist_out(string $userId, string $lang): array
{
    $rows = rows('SELECT card_id, max_price, created_at FROM acct_wishlist WHERE user_id = ? ORDER BY created_at DESC', [$userId]);
    $out = [];
    foreach ($rows as $r) {
        $card = profile_card($r['card_id'], $lang);
        if ($card === null) {
            continue;  // gone from the catalogue
        }
        $out[] = $card + ['max_price' => $r['max_price'] === null ? null : (float) $r['max_price'], 'added_at' => (int) $r['created_at']];
    }
    return $out;
}

function wishlist_put(string $userId, string $cardId, mixed $maxPrice): void
{
    if (row('SELECT 1 AS x FROM cards WHERE card_id = ?', [$cardId]) === null) {
        throw new HttpError(404, 'Carta non trovata.', ['field' => 'card_id']);
    }
    if ($maxPrice !== null && (!is_int($maxPrice) && !is_float($maxPrice) || $maxPrice <= 0 || $maxPrice > 1_000_000)) {
        throw new HttpError(422, 'Prezzo massimo non valido.', ['field' => 'max_price']);
    }
    $there = row('SELECT 1 AS x FROM acct_wishlist WHERE user_id = ? AND card_id = ?', [$userId, $cardId]) !== null;
    if (!$there && (int) row('SELECT COUNT(*) AS n FROM acct_wishlist WHERE user_id = ?', [$userId])['n'] >= WISHLIST_MAX) {
        throw new HttpError(422, 'La wishlist ha già ' . WISHLIST_MAX . ' carte.', ['field' => 'card_id']);
    }
    run(
        'INSERT INTO acct_wishlist (user_id, card_id, max_price, created_at) VALUES (?, ?, ?, ?)
         ON CONFLICT (user_id, card_id) DO UPDATE SET max_price = excluded.max_price',
        [$userId, $cardId, $maxPrice === null ? null : round((float) $maxPrice, 2), time()],
    );
}

// ---------------------------------------------------------------------------
// HTTP
// ---------------------------------------------------------------------------

function profile_lang(): string
{
    return ($_GET['lang'] ?? 'it') === 'en' ? 'en' : 'it';
}

function route_profile(string $method, string $path): void
{
    if ($path === '/profile' && $method === 'GET') {
        $user = personal_user();
        $profile = profile_out($user['id'], profile_lang());
        json_answer(200, ['profile' => $profile, 'badges' => $profile === null ? [] : profile_badges($user['id'])]);
    }
    if ($path === '/profile' && $method === 'PUT') {
        $user = personal_user();
        profile_save($user, json_body());
        json_answer(200, ['profile' => profile_out($user['id'], profile_lang()), 'badges' => profile_badges($user['id'])]);
    }
    if ($path === '/profile/avatar' && $method === 'GET') {
        $user = personal_user();
        $bytes = profile_avatar_bytes($user['id']) ?? throw new HttpError(404, 'Nessuna foto.');
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, max-age=31536000, immutable');  // the address changes with the photo
        header('X-Content-Type-Options: nosniff');
        echo $bytes;
        exit;
    }
    if ($path === '/profile/avatar' && $method === 'PUT') {
        $user = personal_user();
        if (row('SELECT 1 AS x FROM acct_profiles WHERE user_id = ?', [$user['id']]) === null) {
            throw new HttpError(409, 'Compila prima il profilo.', ['field' => 'profile']);
        }
        $body = json_body();
        if (isset($body['drawn'])) {
            run('UPDATE acct_profiles SET drawn = ?, updated_at = ? WHERE user_id = ?', [json_encode(profile_drawn($body['drawn'])), time(), $user['id']]);
            run('DELETE FROM acct_avatars WHERE user_id = ?', [$user['id']]);
        } else {
            $data = (string) ($body['image'] ?? '');
            $data = preg_replace('~^data:[\w/+.-]+;base64,~', '', $data);
            $bytes = base64_decode($data, true);
            if ($bytes === false) {
                throw new HttpError(422, 'Foto non valida.', ['field' => 'image']);
            }
            profile_avatar_save($user['id'], profile_avatar_image($bytes));
        }
        json_answer(200, ['profile' => profile_out($user['id'], profile_lang())]);
    }
    if ($path === '/profile/avatar' && $method === 'DELETE') {
        $user = personal_user();
        run('DELETE FROM acct_avatars WHERE user_id = ?', [$user['id']]);
        json_answer(200, ['profile' => profile_out($user['id'], profile_lang())]);
    }
    if ($path === '/wishlist' && $method === 'GET') {
        $user = personal_user();
        json_answer(200, ['items' => wishlist_out($user['id'], profile_lang())]);
    }
    if (preg_match('~^/wishlist/([\w.-]{1,64})$~', $path, $m) && in_array($method, ['PUT', 'DELETE'], true)) {
        $user = personal_user();
        if ($method === 'PUT') {
            wishlist_put($user['id'], $m[1], json_body()['max_price'] ?? null);
        } else {
            run('DELETE FROM acct_wishlist WHERE user_id = ? AND card_id = ?', [$user['id'], $m[1]]);
        }
        json_answer(200, ['items' => wishlist_out($user['id'], profile_lang())]);
    }
}
