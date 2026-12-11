<?php
// Cardoscope Business, social studio: the shop picks a communication style
// and a goal, Cardoscope writes the post from the shop's own data (with a
// generative model when one is configured, from fixed templates otherwise),
// checks it against the rules for advertising to consumers in Italy and the
// EU, draws the story image, publishes it after the shop approves it, and
// collects the platform's numbers into one report.
//
// A person approves every post before it goes out: the model drafts, the
// shop decides. Facts (prices, dates, names) come only from the shop's data;
// a draft that invents a number is thrown away.
declare(strict_types=1);

const BX_STYLES = [
    'amichevole' => ['label' => 'Amichevole', 'voice' => 'Tono caldo e vicino, dai del tu, frasi brevi.', 'emoji' => 2],
    'esperto' => ['label' => 'Esperto', 'voice' => 'Tono competente: set, rarità e condizioni precise. Niente emoji.', 'emoji' => 0],
    'energico' => ['label' => 'Energico', 'voice' => "Ritmo veloce, verbi d'azione, entusiasmo.", 'emoji' => 3],
    'istituzionale' => ['label' => 'Istituzionale', 'voice' => 'Tono sobrio, dai del voi, informazioni complete. Niente emoji.', 'emoji' => 0],
    'ironico' => ['label' => 'Ironico', 'voice' => 'Leggero e scherzoso sul collezionismo, mai offensivo.', 'emoji' => 2],
];

const BX_GOALS = [
    'nuovi_arrivi' => ['label' => 'Nuovi arrivi', 'needs' => ['products']],
    'offerta' => ['label' => 'Offerta', 'needs' => ['products', 'new_prices']],
    'carta_del_giorno' => ['label' => 'Carta del giorno', 'needs' => ['products']],
    'evento' => ['label' => 'Evento o torneo', 'needs' => ['event']],
    'diretta' => ['label' => 'Diretta su Twitch', 'needs' => ['event']],
    'giveaway' => ['label' => 'Concorso a premi', 'needs' => ['contest']],
    'avviso' => ['label' => 'Avviso (orari, chiusure)', 'needs' => ['notice']],
    'ringraziamento' => ['label' => 'Grazie alla community', 'needs' => []],
];

/** What each platform takes: the kind of post and its text limit. */
const BX_SOCIAL_FORMATS = [
    'instagram' => ['kinds' => ['storia', 'post'], 'max' => 2200, 'hashtags' => 30],
    'facebook' => ['kinds' => ['post'], 'max' => 5000, 'hashtags' => 10],
    'discord' => ['kinds' => ['messaggio'], 'max' => 2000, 'hashtags' => 0],
    'twitch' => ['kinds' => ['annuncio'], 'max' => 500, 'hashtags' => 0],
    'youtube' => ['kinds' => ['post'], 'max' => 1500, 'hashtags' => 5],
    'ebay' => ['kinds' => ['testo'], 'max' => 2000, 'hashtags' => 0],
];

function bx_social_migrate(PDO $db): void
{
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_social_templates (
        id              TEXT PRIMARY KEY,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        name            TEXT NOT NULL,
        style           TEXT NOT NULL,
        goal            TEXT NOT NULL,
        platforms       TEXT NOT NULL,
        options         TEXT NOT NULL DEFAULT '{}',
        created_at      BIGINT NOT NULL
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_social_posts (
        id              TEXT PRIMARY KEY,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        template_id     TEXT,
        batch_id        TEXT NOT NULL,
        platform        TEXT NOT NULL,
        kind            TEXT NOT NULL,
        goal            TEXT NOT NULL,
        style           TEXT NOT NULL,
        content         TEXT NOT NULL,
        compliance      TEXT NOT NULL,
        source          TEXT NOT NULL,
        status          TEXT NOT NULL DEFAULT 'bozza',
        external_id     TEXT,
        error           TEXT,
        approved_by     TEXT,
        published_at    BIGINT,
        created_by      TEXT,
        created_at      BIGINT NOT NULL
    )
    SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS biz_social_posts_shop ON biz_social_posts (shop_id, created_at)');
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_social_metrics (
        post_id         TEXT NOT NULL REFERENCES biz_social_posts (id) ON DELETE CASCADE,
        fetched_at      BIGINT NOT NULL,
        metrics         TEXT NOT NULL,
        PRIMARY KEY (post_id, fetched_at)
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_media (
        id              TEXT PRIMARY KEY,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        mime            TEXT NOT NULL,
        data            TEXT NOT NULL,
        created_at      BIGINT NOT NULL
    )
    SQL);
}

// ---------------------------------------------------------------------------
// Facts: what a post may say, taken from the shop's data
// ---------------------------------------------------------------------------

/**
 * Builds the facts of a post. $input: goal, product_ids, new_prices
 * {product_id: euro}, event {title, date, time, place, fee, link}, contest
 * {prize, prize_value, starts, ends, prema_ref, rules_url}, notice, link,
 * hashtags, sponsored (+ sponsor), country.
 */
function bx_social_facts(array $shop, array $input): array
{
    $goal = (string) ($input['goal'] ?? '');
    if (!isset(BX_GOALS[$goal])) {
        throw new HttpError(422, 'Choose a goal.', ['field' => 'goal']);
    }
    $company = bx_company($shop['id']);
    $facts = ['goal' => $goal, 'shop' => $shop['name'], 'city' => $company['city'], 'link' => mb_substr((string) ($input['link'] ?? ''), 0, 200) ?: null,
        'country' => strtoupper((string) ($input['country'] ?? $company['country'] ?? 'IT')), 'products' => [],
        'sponsored' => !empty($input['sponsored']), 'sponsor' => mb_substr((string) ($input['sponsor'] ?? ''), 0, 60) ?: null,
        'hashtags' => array_slice(array_values(array_filter(array_map(fn ($h) => preg_replace('/[^\p{L}\p{N}_]/u', '', (string) $h), (array) ($input['hashtags'] ?? [])))), 0, 10)];
    $ids = array_slice(array_values(array_filter((array) ($input['product_ids'] ?? []), 'is_string')), 0, 6);
    $now = time();
    foreach ($ids as $id) {
        $p = row('SELECT * FROM biz_products WHERE id = ? AND shop_id = ?', [$id, $shop['id']]);
        if ($p === null) {
            throw new HttpError(422, 'Unknown product.', ['field' => 'product_ids']);
        }
        $fact = ['id' => $p['id'], 'name' => $p['name'], 'set' => $p['set_code'], 'number' => $p['number'], 'lang' => strtoupper($p['lang']),
            'condition' => $p['card_condition'], 'available' => (int) $p['qty_on_hand'] - (int) $p['qty_reserved'],
            'price' => $p['price_cents'] === null ? null : bx_eur($p['price_cents'])];
        if ($goal === 'offerta') {
            $new = $input['new_prices'][$id] ?? null;
            if ($new === null) {
                throw new HttpError(422, 'An offer needs the new price of every card.', ['field' => 'new_prices']);
            }
            $fact['new_price'] = bx_eur(bx_cents($new, 'new_prices'));
            $lowest = bx_lowest_price($p['id'], $now);
            $fact['lowest_30d'] = $lowest['lowest_cents'] === null ? null : bx_eur($lowest['lowest_cents']);
            $fact['days_known'] = $lowest['days_known'];
            $fact['discount_pct'] = $fact['lowest_30d'] ? (int) floor((1 - $fact['new_price'] / $fact['lowest_30d']) * 100) : null;
        }
        $facts['products'][] = $fact;
    }
    if (in_array('products', BX_GOALS[$goal]['needs'], true) && $facts['products'] === []) {
        throw new HttpError(422, 'Choose at least one card.', ['field' => 'product_ids']);
    }
    if (in_array('event', BX_GOALS[$goal]['needs'], true)) {
        $e = (array) ($input['event'] ?? []);
        if (trim((string) ($e['title'] ?? '')) === '' || trim((string) ($e['date'] ?? '')) === '') {
            throw new HttpError(422, 'The event needs a title and a date.', ['field' => 'event']);
        }
        $facts['event'] = array_map(fn ($v) => mb_substr(trim((string) $v), 0, 120), array_intersect_key($e, array_flip(['title', 'date', 'time', 'place', 'fee', 'link'])));
    }
    if ($goal === 'giveaway') {
        $c = (array) ($input['contest'] ?? []);
        $facts['contest'] = array_map(fn ($v) => mb_substr(trim((string) $v), 0, 200), array_intersect_key($c, array_flip(['prize', 'prize_value', 'starts', 'ends', 'prema_ref', 'rules_url'])));
    }
    if ($goal === 'avviso') {
        $facts['notice'] = mb_substr(trim((string) ($input['notice'] ?? '')), 0, 300);
        if ($facts['notice'] === '') {
            throw new HttpError(422, 'Write what the notice is about.', ['field' => 'notice']);
        }
    }
    return $facts;
}

// ---------------------------------------------------------------------------
// Drafting: model or templates
// ---------------------------------------------------------------------------

/**
 * Drafts one text per platform. With SOCIAL_AI_KEY a chat model (any
 * OpenAI-compatible endpoint: Mistral by default, as the chatbot plan says)
 * writes it; its answer must keep to the facts, else the template is used.
 *
 * @return array{source: string, drafts: array<string, array{title: string, text: string, cta: string}>}
 */
function bx_social_draft(array $facts, string $style, array $platforms): array
{
    if (!isset(BX_STYLES[$style])) {
        throw new HttpError(422, 'Choose a style.', ['field' => 'style']);
    }
    $platforms = array_values(array_intersect($platforms, array_keys(BX_SOCIAL_FORMATS)));
    if ($platforms === []) {
        throw new HttpError(422, 'Choose at least one platform.', ['field' => 'platforms']);
    }
    $drafts = null;
    $source = 'modello';
    if (env('SOCIAL_AI_KEY') !== '') {
        try {
            $drafts = bx_social_ai($facts, $style, $platforms);
            $source = 'ia';
        } catch (Throwable $e) {
            error_log('[cardoscope] social AI fallback: ' . $e->getMessage());
        }
    }
    $drafts ??= array_combine($platforms, array_map(fn ($p) => bx_social_template($facts, $style, $p), $platforms));
    return ['source' => $source, 'drafts' => $drafts];
}

function bx_social_ai(array $facts, string $style, array $platforms): array
{
    $rules = "Scrivi in italiano per il negozio di carte collezionabili \"{$facts['shop']}\". Stile: " . BX_STYLES[$style]['voice']
        . ' Usa SOLO i fatti forniti: non inventare prezzi, date, quantità, nomi o promesse. Niente superlativi assoluti'
        . " (\"il più economico\", \"il migliore\"). Non invitare a comprare chi è minorenne né a chiedere ai genitori di comprare."
        . ' Massimo ' . BX_STYLES[$style]['emoji'] . ' emoji. Non scrivere sconti in percentuale: li aggiunge il sistema.'
        . ' Rispondi con un oggetto JSON: per ogni piattaforma una chiave con {"title": titolo breve max 40 caratteri, "text": testo, "cta": invito all\'azione max 30 caratteri}.';
    $limits = implode('; ', array_map(fn ($p) => "$p: testo max " . BX_SOCIAL_FORMATS[$p]['max'] . ' caratteri' . ($p === 'instagram' ? ' (storia: testo max 140 caratteri)' : ''), $platforms));
    $answer = bx_http(['mode' => 'live'], 'POST', env('SOCIAL_AI_URL', 'https://api.mistral.ai/v1/chat/completions'),
        ['Authorization: Bearer ' . env('SOCIAL_AI_KEY')], [
            'model' => env('SOCIAL_AI_MODEL', 'mistral-small-latest'),
            'temperature' => 0.6,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => $rules],
                ['role' => 'user', 'content' => "Piattaforme e limiti: $limits.\nFatti (JSON): " . json_encode(bx_facts_for_model($facts), JSON_UNESCAPED_UNICODE)],
            ],
        ]);
    $json = json_decode((string) ($answer['choices'][0]['message']['content'] ?? ''), true);
    if (!is_array($json)) {
        throw new RuntimeException('Not JSON');
    }
    $out = [];
    foreach ($platforms as $p) {
        $d = $json[$p] ?? null;
        if (!is_array($d) || !is_string($d['text'] ?? null)) {
            throw new RuntimeException("No draft for $p");
        }
        $draft = ['title' => mb_substr((string) ($d['title'] ?? ''), 0, 40), 'text' => trim($d['text']), 'cta' => mb_substr((string) ($d['cta'] ?? ''), 0, 30)];
        $invented = bx_invented_numbers($draft['title'] . ' ' . $draft['text'] . ' ' . $draft['cta'], $facts);
        if ($invented !== []) {
            throw new RuntimeException('Invented numbers: ' . implode(', ', $invented));
        }
        $out[$p] = $draft;
    }
    return $out;
}

/** The facts without ids, as the model sees them. */
function bx_facts_for_model(array $facts): array
{
    $copy = $facts;
    foreach ($copy['products'] as &$p) {
        unset($p['id'], $p['discount_pct'], $p['lowest_30d'], $p['days_known']);
    }
    return $copy;
}

/**
 * Numbers in a draft that are not in the facts (a price, a date, a quantity
 * the model made up). Card numbers like 125/197 and set codes count as facts.
 *
 * @return list<string>
 */
function bx_invented_numbers(string $text, array $facts): array
{
    $known = [];
    array_walk_recursive($facts, function ($v) use (&$known) {
        if (is_int($v) || is_float($v) || is_string($v)) {
            preg_match_all('/\d+(?:[.,]\d+)?/', (string) $v, $m);
            foreach ($m[0] as $n) {
                $known[str_replace(',', '.', $n)] = true;
                $known[rtrim(rtrim(str_replace(',', '.', $n), '0'), '.')] = true;
            }
            if (is_float($v) || is_int($v)) {
                $known[number_format((float) $v, 2, '.', '')] = true;
            }
        }
    });
    preg_match_all('/\d+(?:[.,]\d+)?/', $text, $m);
    $invented = [];
    foreach ($m[0] as $n) {
        $norm = str_replace(',', '.', $n);
        if (!isset($known[$norm]) && !isset($known[rtrim(rtrim($norm, '0'), '.')]) && (int) $norm > 1) {
            $invented[] = $n;
        }
    }
    return array_values(array_unique($invented));
}

function bx_money(float $euro): string
{
    return number_format($euro, 2, ',', '.') . "\u{00A0}€";  // no line break before the euro sign
}

/** A draft from fixed sentences: always available, always faithful to the facts. */
function bx_social_template(array $facts, string $style, string $platform): array
{
    $tu = $style !== 'istituzionale';
    $emoji = BX_STYLES[$style]['emoji'] > 0;
    $open = [
        'amichevole' => 'Ciao a tutti!', 'esperto' => '', 'energico' => 'Pronti?', 'istituzionale' => '', 'ironico' => 'Spoiler: il portafoglio non è d\'accordo.',
    ][$style];
    $products = $facts['products'];
    $list = implode("\n", array_map(function ($p) use ($facts) {
        $line = '• ' . $p['name'] . ($p['set'] ? " ({$p['set']} {$p['number']}, {$p['lang']})" : '');
        if ($facts['goal'] === 'offerta') {
            $line .= ' a ' . bx_money($p['new_price']);
        } elseif ($p['price'] !== null) {
            $line .= ' – ' . bx_money($p['price']);
        }
        return $line;
    }, $products));
    $where = $facts['city'] ? "da {$facts['shop']} a {$facts['city']}" : "da {$facts['shop']}";
    [$title, $body, $cta] = match ($facts['goal']) {
        'nuovi_arrivi' => ['Nuovi arrivi', ($tu ? 'Sono appena arrivate ' : 'Sono disponibili ') . "$where:\n$list", $tu ? 'Passa a trovarci' : 'Vi aspettiamo in negozio'],
        'offerta' => ['Carte in offerta', "In offerta $where:\n$list", $tu ? 'Approfittane in negozio' : 'Disponibili in negozio'],
        'carta_del_giorno' => ['La carta del giorno', ($style === 'esperto' ? 'Oggi in vetrina: ' : 'Oggi vi mostriamo ') . ltrim($list, '• '), $tu ? 'Vieni a vederla' : 'Visibile in negozio'],
        'evento' => [$facts['event']['title'], sprintf('%s il %s%s%s.%s', $facts['event']['title'], $facts['event']['date'],
            !empty($facts['event']['time']) ? ' alle ' . $facts['event']['time'] : '', !empty($facts['event']['place']) ? ', ' . $facts['event']['place'] : " $where",
            !empty($facts['event']['fee']) ? ' Iscrizione: ' . $facts['event']['fee'] . '.' : ''), $tu ? 'Iscriviti in negozio' : 'Iscrizioni aperte'],
        'diretta' => ['In diretta', sprintf('%s: in diretta il %s%s.', $facts['event']['title'], $facts['event']['date'], !empty($facts['event']['time']) ? ' alle ' . $facts['event']['time'] : ''),
            'Seguici su Twitch'],
        'giveaway' => ['Concorso a premi', 'In palio: ' . ($facts['contest']['prize'] ?? '') . '. Come partecipare e chi può partecipare: nel regolamento.', 'Leggi il regolamento'],
        'avviso' => ['Avviso', $facts['notice'], $tu ? 'Grazie per la pazienza' : 'Grazie per la comprensione'],
        'ringraziamento' => ['Grazie!', ($tu ? 'Grazie a tutti voi che passate in negozio, giocate con noi e condividete la passione.' : 'Ringraziamo tutta la nostra community.') . ' Senza di voi non saremmo qui.', 'Alla prossima'],
    };
    if ($open !== '') {
        $body = "$open " . $body;
    }
    if ($emoji) {
        $title .= ' ' . ['nuovi_arrivi' => '✨', 'offerta' => '🏷️', 'carta_del_giorno' => '🃏', 'evento' => '🏆', 'diretta' => '🔴', 'giveaway' => '🎁', 'avviso' => 'ℹ️', 'ringraziamento' => '💙'][$facts['goal']];
    }
    if ($platform === 'twitch') {
        $body = preg_replace('/\s*\n\s*/', ' ', $body);
    }
    return ['title' => $title, 'text' => $body, 'cta' => $cta];
}

// ---------------------------------------------------------------------------
// Rules: advertising to consumers in Italy and the EU
// ---------------------------------------------------------------------------

/**
 * Checks a draft and fixes what can be fixed. Every issue has a level:
 *   block  the post cannot be published as it is
 *   fixed  Cardoscope changed the text (the change is in "text")
 *   warn   to look at before publishing
 *   info   good to know
 * and the rule it comes from. Not legal advice: a checklist of the most
 * common mistakes, written from the norms named in each issue.
 *
 * @return array{ok: bool, text: string, footnotes: list<string>, issues: list<array>}
 */
function bx_check_compliance(array $facts, array $draft, string $platform, string $kind): array
{
    $issues = [];
    $text = $draft['text'];
    $footnotes = [];
    $all = mb_strtolower($draft['title'] . ' ' . $text . ' ' . $draft['cta']);
    $add = function (string $level, string $rule, string $message, string $law) use (&$issues) {
        $issues[] = compact('level', 'rule', 'message', 'law');
    };

    // Discounts: the previous price is the lowest of the last 30 days (art. 17-bis Codice del consumo, dir. 98/6/CE art. 6-bis).
    $mentionsDiscount = (bool) preg_match('/\bscont|\boffert|\bribass|\bprezzo (?:barrato|pieno)|-\s?\d+\s?%|\d+\s?%\s?(?:di )?sconto/u', $all);
    if ($facts['goal'] === 'offerta' || $mentionsDiscount) {
        foreach ($facts['products'] as $p) {
            if (!isset($p['new_price'])) {
                continue;
            }
            if ($p['lowest_30d'] === null) {
                $add('block', 'sconto_senza_storico', "{$p['name']}: Cardoscope non conosce i prezzi applicati prima. Annuncia il nuovo prezzo senza parlare di sconto, oppure attendi che ci sia uno storico.", 'Codice del consumo, art. 17-bis');
                continue;
            }
            if ($p['new_price'] >= $p['lowest_30d']) {
                $add('block', 'sconto_inesistente', "{$p['name']}: il nuovo prezzo (" . bx_money($p['new_price']) . ') non è più basso del prezzo più basso degli ultimi 30 giorni (' . bx_money($p['lowest_30d']) . '): non è uno sconto.', 'Codice del consumo, art. 17-bis');
                continue;
            }
            $period = $p['days_known'] >= 30 ? 'negli ultimi 30 giorni' : "negli ultimi {$p['days_known']} giorni (in vendita da meno di 30)";
            $footnotes[] = "{$p['name']}: prezzo più basso $period " . bx_money($p['lowest_30d']) . ", ora " . bx_money($p['new_price']) . " (-{$p['discount_pct']}%).";
        }
        if ($footnotes !== []) {
            $add('fixed', 'prezzo_precedente', 'Aggiunto il prezzo più basso degli ultimi 30 giorni accanto a ogni carta in offerta; lo sconto è calcolato su quel prezzo.', 'Codice del consumo, art. 17-bis');
        }
        if (preg_match('/\d+\s?%/', $text)) {
            $text = preg_replace('/\s*-?\s?\d+\s?%(\s?di sconto)?/u', '', $text);
            $add('fixed', 'percentuale_rimossa', 'Tolta la percentuale scritta nel testo: quella giusta è nella nota, calcolata dal sistema.', 'Codice del consumo, art. 17-bis');
        }
    }

    // Prize contests: in Italy, communication to the Ministry 15 days before, deposit, rules (D.P.R. 430/2001).
    $contestWords = (bool) preg_match('/\bgive ?away\b|\bin palio\b|\bvinci\b|\bvincere\b|\bestrazione\b|\bconcorso\b|\bcontest\b/u', $all);
    if ($facts['goal'] === 'giveaway' || $contestWords) {
        $c = $facts['contest'] ?? [];
        if ($facts['country'] === 'IT') {
            if (empty($c['prema_ref']) || empty($c['rules_url'])) {
                $add('block', 'concorso_senza_comunicazione', 'Un concorso a premi va comunicato al Ministero delle Imprese (servizio Prema online) almeno 15 giorni prima, con regolamento e cauzione pari al valore dei premi. Inserisci il riferimento della comunicazione e il link al regolamento.', 'D.P.R. 430/2001; MIMIT, concorsi a premio');
            } else {
                $footnotes[] = "Concorso valido dal {$c['starts']} al {$c['ends']}. Regolamento: {$c['rules_url']}";
                $add('info', 'concorso_estrazione', "L'estrazione dei vincitori avviene davanti a un notaio o al funzionario della Camera di commercio.", 'D.P.R. 430/2001, art. 9');
            }
        } else {
            $add('warn', 'concorso_estero', "Fuori dall'Italia i concorsi seguono le regole di ogni Paese: verificale con un professionista prima di pubblicare.", 'Norme nazionali');
        }
        if ($platform === 'instagram' || $platform === 'facebook') {
            $add('info', 'concorso_meta', 'Su Instagram e Facebook il regolamento deve dire che la promozione non è sponsorizzata né gestita da Meta.', 'Termini delle promozioni di Meta');
        }
    }

    // Lotteries and raffles: only non-profit bodies may run them (D.P.R. 430/2001, artt. 13-14).
    if (preg_match('/\blotteri|\briffa\b|\btombol|\bpesca di beneficenza\b/u', $all)) {
        $add('block', 'lotteria', "Lotterie, tombole e pesche di beneficenza sono riservate a enti senza scopo di lucro: un'impresa non può organizzarle.", 'D.P.R. 430/2001, artt. 13-14');
    }

    // Children: no direct exhortation to buy or to ask parents to buy (dir. 2005/29/CE, all. I n. 28; Codice del consumo art. 26).
    if (preg_match('/\b(chiedi|chiedete|di[' . "'" . 'i]|dite|convinci|convincete|fatti|fatevi)\b[^.!?\n]{0,40}\b(genitori|mamma|papà|papa|nonni|nonno|nonna)\b/u', $all)) {
        $add('block', 'esortazione_minori', 'Non si può invitare a chiedere ai genitori di comprare: è una pratica sempre vietata.', 'Codice del consumo, art. 26, lett. e; dir. 2005/29/CE, all. I n. 28');
    } elseif (preg_match('/\b(compra(lo|la|li|le|te)?|acquista(lo|la|li|le|te)?|prendil[oaie])\s+(subito|ora|adesso)\b/u', $all)) {
        $add('warn', 'esortazione_diretta', "Un invito diretto e pressante a comprare è vietato se il pubblico è di ragazzi: le carte collezionabili ne hanno molti. Preferisci un invito a passare o a vedere.", 'Codice del consumo, art. 26, lett. e');
    }

    // Advertising must be recognisable: a paid partnership says so (Codice del consumo art. 22; IAP Digital Chart; AGCOM, linee guida influencer).
    if ($facts['sponsored']) {
        if (!preg_match('/#adv\b|#ad\b|pubblicit|in collaborazione con|sponsorizzat/u', $all)) {
            $text = '#adv ' . ($facts['sponsor'] ? "in collaborazione con {$facts['sponsor']} – " : '') . $text;
            $add('fixed', 'pubblicita_dichiarata', 'Aggiunto #adv all\'inizio: un contenuto pagato da un marchio deve essere riconoscibile come pubblicità.', 'Codice del consumo, art. 22; Digital Chart IAP');
        }
    }

    // Claims that need proof.
    if (preg_match('/\bil più economic|\bprezzi più bassi\b|\bmigliore d.italia\b|\bnumero (1|uno)\b|\bn\.?\s?1\b|\bunic[oa] in italia\b/u', $all)) {
        $add('warn', 'affermazione_da_provare', 'Affermazioni come "il più economico" o "numero 1" devono essere dimostrabili, altrimenti sono pubblicità ingannevole.', 'Codice del consumo, artt. 20-23');
    }

    // Personal data of customers never goes in a post (GDPR art. 5, 6).
    if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $text) || preg_match('/(?:\+39\s?)?3\d{2}[\s.]?\d{6,7}\b/', $text)) {
        $add('block', 'dati_personali', 'Il testo contiene un indirizzo email o un numero di telefono: togli i dati delle persone.', 'GDPR, artt. 5-6');
    }

    // AI: a person approves the post; promotional texts do not need the label of art. 50(4), the platform's label stays possible.
    $add('info', 'ia_approvazione', 'Il testo è una bozza: lo pubblichi tu dopo averlo letto. Per i testi promozionali approvati da una persona l\'etichetta "generato con IA" non è obbligatoria; puoi comunque attivarla.', 'Reg. (UE) 2024/1689 (AI Act), art. 50');

    // The platform's limits.
    $format = BX_SOCIAL_FORMATS[$platform];
    preg_match_all('/#[\p{L}\p{N}_]+/u', $text, $tags);
    if (count($tags[0]) > $format['hashtags']) {
        $add('warn', 'troppi_hashtag', "Troppi hashtag per $platform (massimo {$format['hashtags']}).", 'Regole della piattaforma');
    }
    $max = $kind === 'storia' ? 400 : $format['max'];
    $full = trim($text . ($footnotes === [] || $kind === 'storia' ? '' : "\n\n" . implode("\n", $footnotes)));
    if (mb_strlen($full) > $max) {
        $text = trim($text);
        $text = mb_substr($text, 0, max(0, $max - (mb_strlen($full) - mb_strlen($text)) - 1)) . '…';
        $add('fixed', 'testo_accorciato', "Testo accorciato al limite di $platform ($max caratteri).", 'Regole della piattaforma');
    }

    $ok = !in_array('block', array_column($issues, 'level'), true);
    return ['ok' => $ok, 'text' => $text, 'footnotes' => $footnotes, 'issues' => $issues];
}

// ---------------------------------------------------------------------------
// Posts: create, approve, publish, measure
// ---------------------------------------------------------------------------

/**
 * Creates the drafts of one message for its platforms (one post each), with
 * the rules checked and, for Instagram stories, the image drawn.
 */
function bx_social_create(array $shop, array $user, array $input): array
{
    $facts = bx_social_facts($shop, $input);
    $style = (string) ($input['style'] ?? 'amichevole');
    $platforms = array_values(array_unique(array_map('strval', (array) ($input['platforms'] ?? []))));
    $draft = bx_social_draft($facts, $style, $platforms);
    $batch = bx_id();
    $posts = [];
    foreach ($draft['drafts'] as $platform => $d) {
        $kinds = BX_SOCIAL_FORMATS[$platform]['kinds'];
        $kind = in_array($input['kind'][$platform] ?? null, $kinds, true) ? $input['kind'][$platform] : $kinds[0];
        $check = bx_check_compliance($facts, $d, $platform, $kind);
        $content = ['title' => $d['title'], 'text' => $check['text'] . ($check['footnotes'] !== [] && $kind !== 'storia' ? "\n\n" . implode("\n", $check['footnotes']) : ''),
            'cta' => $d['cta'], 'footnotes' => $check['footnotes'], 'hashtags' => $facts['hashtags'], 'link' => $facts['link'],
            'ai_label' => !empty($input['ai_label']), 'facts' => $facts];
        if ($facts['hashtags'] !== [] && BX_SOCIAL_FORMATS[$platform]['hashtags'] > 0) {
            $content['text'] .= "\n\n" . implode(' ', array_map(fn ($h) => "#$h", array_slice($facts['hashtags'], 0, BX_SOCIAL_FORMATS[$platform]['hashtags'])));
        }
        if (in_array($platform, ['instagram', 'facebook', 'discord'], true)) {
            $content['image_url'] = bx_media_url(bx_render_story($shop, $facts, $content, $kind === 'storia' ? 'storia' : 'quadrato'));
        }
        $id = bx_id();
        run('INSERT INTO biz_social_posts (id, shop_id, template_id, batch_id, platform, kind, goal, style, content, compliance, source, status, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $shop['id'], $input['template_id'] ?? null, $batch, $platform, $kind, $facts['goal'], $style, json_encode($content, JSON_UNESCAPED_UNICODE),
             json_encode(['ok' => $check['ok'], 'issues' => $check['issues']], JSON_UNESCAPED_UNICODE), $draft['source'], 'bozza', $user['id'], time()]);
        $posts[] = bx_post_out(row('SELECT * FROM biz_social_posts WHERE id = ?', [$id]));
    }
    return ['batch_id' => $batch, 'source' => $draft['source'], 'posts' => $posts];
}

/** The shop edited the text: the rules run again on the new words. */
function bx_social_edit(array $shop, string $postId, array $body): array
{
    $post = bx_post($shop['id'], $postId);
    if (!in_array($post['status'], ['bozza', 'errore'], true)) {
        throw new HttpError(409, 'Only drafts can be changed.');
    }
    $content = json_decode($post['content'], true);
    foreach (['title' => 40, 'text' => BX_SOCIAL_FORMATS[$post['platform']]['max'], 'cta' => 30] as $field => $max) {
        if (isset($body[$field])) {
            $content[$field] = mb_substr(trim((string) $body[$field]), 0, $max);
        }
    }
    $check = bx_check_compliance($content['facts'], ['title' => $content['title'], 'text' => $content['text'], 'cta' => $content['cta']], $post['platform'], $post['kind']);
    $content['text'] = $check['text'];
    if (isset($content['image_url'])) {
        $content['image_url'] = bx_media_url(bx_render_story($shop, $content['facts'], $content, $post['kind'] === 'storia' ? 'storia' : 'quadrato'));
    }
    run('UPDATE biz_social_posts SET content = ?, compliance = ? WHERE id = ?',
        [json_encode($content, JSON_UNESCAPED_UNICODE), json_encode(['ok' => $check['ok'], 'issues' => $check['issues']], JSON_UNESCAPED_UNICODE), $postId]);
    return bx_post_out(bx_post($shop['id'], $postId));
}

function bx_post(string $shopId, string $postId): array
{
    $post = row('SELECT * FROM biz_social_posts WHERE id = ? AND shop_id = ?', [$postId, $shopId]);
    if ($post === null) {
        throw new HttpError(404, 'Post not found.');
    }
    return $post;
}

/** Approve and publish: blocked posts never go out. */
function bx_social_publish(array $shop, array $user, string $postId): array
{
    $post = bx_post($shop['id'], $postId);
    if ($post['status'] === 'pubblicato') {
        return bx_post_out($post);
    }
    $compliance = json_decode($post['compliance'], true);
    if (!$compliance['ok']) {
        throw new HttpError(409, 'Fix the blocking points first.', ['field' => 'compliance']);
    }
    if ($post['platform'] === 'ebay') {
        run("UPDATE biz_social_posts SET status = 'manuale', approved_by = ?, published_at = ? WHERE id = ?", [$user['id'], time(), $postId]);
        return bx_post_out(bx_post($shop['id'], $postId));
    }
    $channel = bx_channel($shop['id'], $post['platform']) ?? throw new HttpError(409, 'Connect ' . bx_platform_info()[$post['platform']]['name'] . ' first.', ['field' => 'platform']);
    try {
        $result = bx_publish($channel, $post);
        run('UPDATE biz_social_posts SET status = ?, external_id = ?, approved_by = ?, published_at = ?, error = NULL WHERE id = ?',
            [$result['manual'] ? 'manuale' : 'pubblicato', $result['external_id'], $user['id'], time(), $postId]);
    } catch (Throwable $e) {
        run("UPDATE biz_social_posts SET status = 'errore', error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 300), $postId]);
    }
    return bx_post_out(bx_post($shop['id'], $postId));
}

/** Fetches the numbers of the published posts (worker: hourly in the first day, then daily for a week). */
function bx_social_refresh(?string $shopId = null, bool $force = false): int
{
    $since = time() - 8 * 86400;
    $posts = $shopId === null
        ? rows("SELECT * FROM biz_social_posts WHERE status = 'pubblicato' AND published_at > ?", [$since])
        : rows("SELECT * FROM biz_social_posts WHERE status = 'pubblicato' AND published_at > ? AND shop_id = ?", [$since, $shopId]);
    $done = 0;
    foreach ($posts as $post) {
        $last = (int) (row('SELECT MAX(fetched_at) AS t FROM biz_social_metrics WHERE post_id = ?', [$post['id']])['t'] ?? 0);
        $age = time() - (int) $post['published_at'];
        $every = $age < 86400 ? 3600 : 86400;
        if (!$force && time() - $last < $every) {
            continue;
        }
        if ($post['kind'] === 'storia' && $age > 86400 && $last > 0) {
            continue;  // story numbers disappear after 24 hours: the last one stays
        }
        $channel = bx_channel($post['shop_id'], $post['platform']);
        if ($channel === null) {
            continue;
        }
        try {
            $metrics = bx_fetch_metrics($channel, $post);
        } catch (Throwable $e) {
            continue;
        }
        if ($metrics !== []) {
            run('INSERT INTO biz_social_metrics (post_id, fetched_at, metrics) VALUES (?, ?, ?) ON CONFLICT DO NOTHING', [$post['id'], time(), json_encode($metrics)]);
            $done++;
        }
    }
    return $done;
}

function bx_post_out(array $post): array
{
    $content = json_decode($post['content'], true);
    unset($content['facts']);
    $metrics = row('SELECT metrics, fetched_at FROM biz_social_metrics WHERE post_id = ? ORDER BY fetched_at DESC LIMIT 1', [$post['id']]);
    $m = $metrics === null ? null : json_decode($metrics['metrics'], true);
    return [
        'id' => $post['id'], 'batch_id' => $post['batch_id'], 'platform' => $post['platform'], 'kind' => $post['kind'],
        'goal' => $post['goal'], 'style' => $post['style'], 'source' => $post['source'], 'status' => $post['status'],
        'content' => $content, 'compliance' => json_decode($post['compliance'], true), 'error' => $post['error'],
        'published_at' => $post['published_at'] === null ? null : (int) $post['published_at'],
        'metrics' => $m, 'metrics_at' => $metrics === null ? null : (int) $metrics['fetched_at'],
        'simulated' => ($ch = bx_channel($post['shop_id'], $post['platform'])) !== null && $ch['mode'] === 'simulazione',
    ];
}

/**
 * The report: totals per platform and, to learn from, the average reach and
 * interactions per style and per goal. Interaction rate = interactions /
 * reach (or / views where reach is missing).
 */
function bx_social_report(string $shopId, int $days = 30): array
{
    $posts = rows("SELECT * FROM biz_social_posts WHERE shop_id = ? AND status = 'pubblicato' AND published_at > ? ORDER BY published_at DESC", [$shopId, time() - $days * 86400]);
    $byPlatform = [];
    $byStyle = [];
    $byGoal = [];
    $list = [];
    foreach ($posts as $post) {
        $m = json_decode((string) (row('SELECT metrics FROM biz_social_metrics WHERE post_id = ? ORDER BY fetched_at DESC LIMIT 1', [$post['id']])['metrics'] ?? '{}'), true);
        $base = $m['reach'] ?? $m['views'] ?? null;
        $rate = $base ? round(($m['interactions'] ?? 0) / $base * 100, 1) : null;
        $tally = function (array &$group, string $key) use ($m): void {
            $group[$key] ??= ['posts' => 0, 'reach' => 0, 'views' => 0, 'interactions' => 0, 'measured' => 0];
            $group[$key]['posts']++;
            if ($m !== []) {
                $group[$key]['measured']++;
                $group[$key]['reach'] += $m['reach'] ?? 0;
                $group[$key]['views'] += $m['views'] ?? 0;
                $group[$key]['interactions'] += $m['interactions'] ?? 0;
            }
        };
        $tally($byPlatform, $post['platform']);
        $tally($byStyle, $post['style']);
        $tally($byGoal, $post['goal']);
        $list[] = ['id' => $post['id'], 'platform' => $post['platform'], 'kind' => $post['kind'], 'goal' => $post['goal'], 'style' => $post['style'],
            'title' => json_decode($post['content'], true)['title'] ?? '', 'published_at' => (int) $post['published_at'], 'metrics' => $m, 'rate' => $rate];
    }
    $avg = function (array $groups): array {
        foreach ($groups as &$g) {
            $g['avg_reach'] = $g['measured'] ? (int) round($g['reach'] / $g['measured']) : null;
            $g['avg_interactions'] = $g['measured'] ? round($g['interactions'] / $g['measured'], 1) : null;
            $g['rate'] = $g['reach'] ? round($g['interactions'] / $g['reach'] * 100, 1) : null;
        }
        return $groups;
    };
    return ['days' => $days, 'posts' => $list, 'by_platform' => $avg($byPlatform), 'by_style' => $avg($byStyle), 'by_goal' => $avg($byGoal)];
}

// ---------------------------------------------------------------------------
// Communication plan: suggestions from the shop's data
// ---------------------------------------------------------------------------

/**
 * Suggested posts for the next two weeks, each with its reason. Built from
 * the stock (new arrivals, cards waiting for a buyer), the sales, the
 * connected platforms and what worked best so far. Suggestions only: the
 * shop creates the posts it wants.
 */
function bx_social_plan(string $shopId, ?int $now = null): array
{
    $now ??= time();
    $connected = array_column(rows('SELECT platform FROM biz_channels WHERE shop_id = ?', [$shopId]), 'platform');
    $social = array_values(array_intersect(['instagram', 'facebook', 'discord', 'twitch', 'youtube'], $connected)) ?: ['instagram'];
    $report = bx_social_report($shopId, 90);
    $bestStyle = function (string $goal) use ($report): array {
        $styles = array_filter($report['by_style'], fn ($s) => $s['measured'] >= 2);
        uasort($styles, fn ($a, $b) => ($b['rate'] ?? 0) <=> ($a['rate'] ?? 0));
        $style = array_key_first($styles);
        return $style === null
            ? [['nuovi_arrivi' => 'energico', 'offerta' => 'amichevole', 'carta_del_giorno' => 'esperto'][$goal] ?? 'amichevole', 'Stile di partenza: ancora pochi dati per confrontare.']
            : [$style, 'Lo stile con più interazioni finora (' . $styles[$style]['rate'] . '%).'];
    };
    $days = [];
    for ($d = 1; $d <= 14; $d++) {
        $t = strtotime('today 18:00', $now) + $d * 86400;
        if (in_array((int) date('N', $t), [2, 4, 6], true)) {  // Tuesday, Thursday, Saturday
            $days[] = $t;
        }
    }
    $ideas = [];
    $fresh = rows('SELECT id, name FROM biz_products WHERE shop_id = ? AND qty_on_hand > 0 AND first_in_at > ? ORDER BY price_cents DESC NULLS LAST LIMIT 6', [$shopId, $now - 7 * 86400]);
    if (count($fresh) >= 3) {
        [$style, $why] = $bestStyle('nuovi_arrivi');
        $ideas[] = ['goal' => 'nuovi_arrivi', 'style' => $style, 'platforms' => array_values(array_intersect($social, ['instagram', 'discord', 'facebook'])) ?: $social,
            'product_ids' => array_column($fresh, 'id'), 'reason' => count($fresh) . ' carte entrate in magazzino negli ultimi 7 giorni, le più preziose per prime. ' . $why];
    }
    $old = rows('SELECT id, name, price_cents FROM biz_products WHERE shop_id = ? AND qty_on_hand > 0 AND first_in_at < ? AND price_cents IS NOT NULL ORDER BY qty_on_hand * price_cents DESC LIMIT 4', [$shopId, $now - 60 * 86400]);
    if ($old !== []) {
        [$style, $why] = $bestStyle('offerta');
        $ideas[] = ['goal' => 'offerta', 'style' => $style, 'platforms' => $social, 'product_ids' => array_column($old, 'id'),
            'reason' => count($old) . ' carte sono in magazzino da più di 60 giorni. Un\'offerta le muove; il prezzo più basso dei 30 giorni precedenti lo aggiunge Cardoscope. ' . $why];
    }
    $star = row('SELECT id, name FROM biz_products WHERE shop_id = ? AND qty_on_hand > 0 AND price_cents IS NOT NULL ORDER BY price_cents DESC LIMIT 1', [$shopId]);
    if ($star !== null) {
        [$style, $why] = $bestStyle('carta_del_giorno');
        $ideas[] = ['goal' => 'carta_del_giorno', 'style' => $style, 'platforms' => array_values(array_intersect($social, ['instagram', 'facebook'])) ?: $social,
            'product_ids' => [$star['id']], 'reason' => "La carta più preziosa in vetrina ({$star['name']}) attira chi passa dal profilo. $why"];
    }
    if (in_array('twitch', $connected, true)) {
        $ideas[] = ['goal' => 'diretta', 'style' => 'energico', 'platforms' => ['twitch', 'discord'], 'product_ids' => [],
            'reason' => 'Twitch è collegato: annuncia la prossima diretta in chat e su Discord un\'ora prima.'];
    }
    $ideas[] = ['goal' => 'ringraziamento', 'style' => 'amichevole', 'platforms' => $social, 'product_ids' => [],
        'reason' => 'Un messaggio alla community ogni due settimane tiene vivo il profilo senza vendere.'];
    $plan = [];
    foreach ($days as $i => $t) {
        if (!isset($ideas[$i])) {
            break;
        }
        $plan[] = ['date' => date('Y-m-d', $t), 'time' => '18:00'] + $ideas[$i];
    }
    return [
        'plan' => $plan,
        'reminders' => [
            'Concorsi a premi: comunicazione al Ministero almeno 15 giorni prima (D.P.R. 430/2001). Pianificali con anticipo.',
            'Sconti: indica sempre il prezzo più basso dei 30 giorni precedenti (art. 17-bis Codice del consumo): Cardoscope lo calcola dallo storico prezzi.',
            'Contenuti pagati da un marchio: #adv all\'inizio.',
        ],
        'review' => env('BUSINESS_LEGAL_REVIEW') === '1'
            ? 'Puoi chiedere la revisione di un professionista prima di pubblicare (servizio a pagamento con partner).' : null,
    ];
}

// ---------------------------------------------------------------------------
// Images: the story (1080x1920) and the square post (1080x1080)
// ---------------------------------------------------------------------------

function bx_media_url(string $id): string
{
    return site_url() . "/account/business/media/$id.png";
}

/** Draws the image in Cardoscope's style A; returns the media id (public, unguessable address). */
function bx_render_story(array $shop, array $facts, array $content, string $format): string
{
    [$w, $h] = $format === 'storia' ? [1080, 1920] : [1080, 1080];
    $font = env('BUSINESS_FONT', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf');
    $bold = env('BUSINESS_FONT_BOLD', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf');
    $im = imagecreatetruecolor($w, $h);
    imageantialias($im, true);
    $hex = fn (string $c, int $a = 0) => imagecolorallocatealpha($im, hexdec(substr($c, 1, 2)), hexdec(substr($c, 3, 2)), hexdec(substr($c, 5, 2)), $a);
    for ($y = 0; $y < $h; $y++) {  // navy, a little lighter at the top
        $t = $y / $h;
        imageline($im, 0, $y, $w, $y, imagecolorallocate($im, (int) (22 - 8 * $t), (int) (32 - 11 * $t), (int) (72 - 21 * $t)));
    }
    imagesetthickness($im, 4);
    foreach ([[-120, (int) ($h * 0.18), 360, 500, '#4fd2ff'], [$w - 220, (int) ($h * 0.55), 380, 530, '#ffcb05']] as [$x, $y, $cw, $ch, $c]) {
        imagerectangle($im, $x, $y, $x + $cw, $y + $ch, $hex($c, 100));
    }
    $white = $hex('#eef1fb');
    $muted = $hex('#a3abc8');
    $yellow = $hex('#ffcb05');
    $pad = 90;
    $y = $format === 'storia' ? 200 : 120;
    imagettftext($im, 30, 0, $pad, $y, $yellow, $bold, mb_strtoupper($shop['name']));
    $y += 110;
    foreach (bx_wrap(bx_no_emoji($content['title']), $bold, 84, $w - 2 * $pad) as $line) {
        imagettftext($im, 84, 0, $pad, $y, $white, $bold, $line);
        $y += 108;
    }
    $y += 30;
    $bodySize = $format === 'storia' ? 40 : 34;
    $cardGoals = in_array($facts['goal'], ['nuovi_arrivi', 'offerta', 'carta_del_giorno'], true) && $facts['products'] !== [];
    $text = bx_no_emoji(strip_tags($content['text']));
    if ($cardGoals) {
        $text = trim(explode("\n", $text)[0]);  // the intro; the cards are drawn below
    }
    $text = trim(preg_replace('/\s*#[\p{L}\p{N}_]+/u', '', $text));  // hashtags go at the bottom
    foreach (array_slice(bx_wrap($text, $font, $bodySize, $w - 2 * $pad), 0, $format === 'storia' ? 6 : 3) as $line) {
        imagettftext($im, $bodySize, 0, $pad, $y, $white, $font, $line);
        $y += (int) ($bodySize * 1.5);
    }
    if ($cardGoals) {
        $y += 20;
        $rowH = $format === 'storia' ? 170 : 130;
        $max = $format === 'storia' ? 5 : 3;
        $tints = ['#ff8a3d', '#ffe066', '#d38cff', '#6fd3ff', '#8de07a', '#e6dcc4'];
        foreach (array_slice($facts['products'], 0, $max) as $i => $p) {
            imagefilledrectangle($im, $pad, $y, $w - $pad, $y + $rowH - 20, $hex('#1d2c5e', 20));
            $cardH = $rowH - 50;
            $cardW = (int) ($cardH * 0.72);
            imagefilledrectangle($im, $pad + 18, $y + 15, $pad + 18 + $cardW, $y + 15 + $cardH, $hex($tints[$i % count($tints)]));
            imagerectangle($im, $pad + 18, $y + 15, $pad + 18 + $cardW, $y + 15 + $cardH, $white);
            $tx = $pad + 18 + $cardW + 30;
            $price = $facts['goal'] === 'offerta' ? ($p['new_price'] ?? null) : $p['price'];
            $priceText = $price === null ? '' : bx_money($price);
            $priceW = $priceText === '' ? 0 : imagettfbbox(44, 0, $bold, $priceText)[2];
            $nameMax = $w - $pad - 30 - $priceW - $tx - 20;
            $name = $p['name'];
            while (mb_strlen($name) > 4 && imagettfbbox(38, 0, $bold, $name)[2] > $nameMax) {
                $name = mb_substr($name, 0, -2) . '…';
            }
            imagettftext($im, 38, 0, $tx, $y + (int) ($rowH * 0.42), $white, $bold, $name);
            $meta = trim(($p['set'] ?? '') . ' ' . ($p['number'] ?? '') . ' · ' . $p['lang']);
            imagettftext($im, 26, 0, $tx, $y + (int) ($rowH * 0.72), $muted, $font, $meta);
            if ($priceText !== '') {
                imagettftext($im, 44, 0, $w - $pad - 30 - $priceW, $y + (int) ($rowH * 0.55), $yellow, $bold, $priceText);
            }
            $y += $rowH;
        }
    }
    if (($content['hashtags'] ?? []) !== []) {
        $tags = implode('  ', array_map(fn ($h) => "#$h", array_slice($content['hashtags'], 0, 4)));
        imagettftext($im, 30, 0, $pad, ($format === 'storia' ? $h - 470 : $h - 260), $hex('#4fd2ff'), $font, $tags);
    }
    // Call to action: a red pill.
    $ctaY = $format === 'storia' ? $h - 420 : $h - 230;
    $ctaW = min($w - 2 * $pad, 80 + (int) (imagettfbbox(40, 0, $bold, $content['cta'])[2]));
    imagefilledrectangle($im, $pad, $ctaY, $pad + $ctaW, $ctaY + 100, $hex('#e3350d'));
    imagettftext($im, 40, 0, $pad + 40, $ctaY + 66, $white, $bold, $content['cta']);
    // Legal notes (lowest 30-day price, contest rules): small, but on the image.
    $noteY = $ctaY + 160;
    foreach (array_slice($content['footnotes'] ?? [], 0, 4) as $note) {
        foreach (bx_wrap($note, $font, 22, $w - 2 * $pad) as $line) {
            imagettftext($im, 22, 0, $pad, $noteY, $muted, $font, $line);
            $noteY += 34;
        }
    }
    ob_start();
    imagepng($im, null, 6);
    $png = (string) ob_get_clean();
    imagedestroy($im);
    $id = bin2hex(random_bytes(16));
    run('INSERT INTO biz_media (id, shop_id, mime, data, created_at) VALUES (?, ?, ?, ?, ?)', [$id, $shop['id'], 'image/png', base64_encode($png), time()]);
    return $id;
}

/** The image font has no emoji: they would print as empty boxes. */
function bx_no_emoji(string $text): string
{
    return trim(preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', '', $text));
}

/** @return list<string> lines no wider than $width pixels */
function bx_wrap(string $text, string $font, int $size, int $width): array
{
    $lines = [];
    foreach (preg_split('/\n/', $text) as $paragraph) {
        $line = '';
        foreach (preg_split('/ +/', trim($paragraph)) as $word) {
            $try = $line === '' ? $word : "$line $word";
            $box = imagettfbbox($size, 0, $font, $try);
            if ($box[2] - $box[0] > $width && $line !== '') {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        $lines[] = $line;
    }
    return $lines;
}
