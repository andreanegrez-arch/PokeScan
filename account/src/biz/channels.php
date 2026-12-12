<?php
// Cardoscope Business: the shop's accounts on other platforms.
//
//   eBay        orders in, tracking out, quantities out, cases and returns in
//   Cardmarket  by file only: stock CSV out (export), orders CSV in. Cardmarket
//               does not accept new API applications and forbids sharing API
//               credentials with third-party software (help.cardmarket.com).
//   Instagram   stories and posts (Content Publishing API), their insights
//   Facebook    page posts and their reactions, comments, shares
//   Discord     messages through a channel webhook (no metrics: a webhook
//               cannot read reactions)
//   Twitch      chat announcements (max 500 characters), no metrics
//   YouTube     posts only by hand: the posts API is in a pilot open to
//               selected partners (developers.google.com, posts.insert);
//               YOUTUBE_POSTS_API=1 turns the call on for a project admitted
//
// Every platform can be connected "in simulazione": the same code runs
// against a built-in fake platform, to try everything without accounts.
// Tokens are stored encrypted (bx_encrypt).
declare(strict_types=1);

const BX_PLATFORMS = ['ebay', 'cardmarket', 'cardtrader', 'instagram', 'facebook', 'discord', 'twitch', 'youtube'];
const BX_GRAPH = 'https://graph.facebook.com/v25.0';

function bx_platform_info(): array
{
    return [
        'ebay' => ['name' => 'eBay', 'area' => 'vendite', 'connect' => 'oauth',
            'does' => ['Ordini in arrivo', 'Tracking verso eBay', 'Quantità aggiornate', 'Richieste, resi e contestazioni']],
        'cardmarket' => ['name' => 'Cardmarket', 'area' => 'vendite', 'connect' => 'file',
            'does' => ['File dello stock da caricare', 'Ordini importati da file'],
            'note' => 'Cardmarket oggi non accetta nuove richieste di accesso API e vieta di dare le credenziali API a software di terzi: il collegamento è tramite file.'],
        'cardtrader' => ['name' => 'CardTrader', 'area' => 'vendite', 'connect' => 'token',
            'does' => ['Ordini in arrivo', 'Quantità aggiornate', 'Pubblica dal magazzino', 'Importa lo stock', 'Report dell\'account'],
            'note' => 'Si collega con il token API del tuo profilo CardTrader (Impostazioni › API). Cardoscope lo conserva cifrato e lo usa solo per il tuo negozio.'],
        'instagram' => ['name' => 'Instagram', 'area' => 'social', 'connect' => 'oauth',
            'does' => ['Storie', 'Post', 'Visualizzazioni, copertura, risposte, condivisioni'],
            'note' => 'Serve un account professionale. Le metriche delle storie restano 24 ore; sotto 5 visualizzazioni Instagram non le mostra; le risposte da utenti in Europa non sono contate.'],
        'facebook' => ['name' => 'Facebook', 'area' => 'social', 'connect' => 'oauth', 'does' => ['Post sulla pagina', 'Reazioni, commenti, condivisioni']],
        'discord' => ['name' => 'Discord', 'area' => 'social', 'connect' => 'webhook', 'does' => ['Messaggi nel canale del server'],
            'note' => 'Con un webhook non si leggono le reazioni: nessuna metrica.'],
        'twitch' => ['name' => 'Twitch', 'area' => 'social', 'connect' => 'oauth', 'does' => ['Annunci in chat (max 500 caratteri)']],
        'youtube' => ['name' => 'YouTube', 'area' => 'social', 'connect' => 'oauth', 'does' => ['Testo del post da pubblicare a mano'],
            'note' => "La pubblicazione dei post via API è in prova solo per partner selezionati: per ora Cardoscope prepara il testo e tu lo incolli."],
    ];
}

function bx_channels_migrate(PDO $db): void
{
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_channels (
        id              TEXT PRIMARY KEY,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        platform        TEXT NOT NULL,
        mode            TEXT NOT NULL DEFAULT 'live',
        label           TEXT,
        secret          TEXT,
        settings        TEXT NOT NULL DEFAULT '{}',
        status          TEXT NOT NULL DEFAULT 'collegato',
        last_sync_at    BIGINT,
        last_error      TEXT,
        created_at      BIGINT NOT NULL,
        UNIQUE (shop_id, platform)
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_oauth_states (
        state           TEXT PRIMARY KEY,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        platform        TEXT NOT NULL,
        expires_at      BIGINT NOT NULL
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_settings (
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        name            TEXT NOT NULL,
        value           TEXT NOT NULL,
        PRIMARY KEY (shop_id, name)
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_hooks (
        token_hash      TEXT PRIMARY KEY,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        kind            TEXT NOT NULL,
        created_at      BIGINT NOT NULL
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_channel_jobs (
        channel_id      TEXT NOT NULL REFERENCES biz_channels (id) ON DELETE CASCADE,
        kind            TEXT NOT NULL,
        ref             TEXT NOT NULL,
        status          TEXT NOT NULL DEFAULT 'pending',
        attempts        INTEGER NOT NULL DEFAULT 0,
        next_try_at     BIGINT NOT NULL,
        last_error      TEXT,
        PRIMARY KEY (channel_id, kind, ref)
    )
    SQL);
}

/** A shop setting (JSON value), or $default. */
function bx_setting(string $shopId, string $name, mixed $default = null): mixed
{
    $found = row('SELECT value FROM biz_settings WHERE shop_id = ? AND name = ?', [$shopId, $name]);
    return $found === null ? $default : json_decode($found['value'], true);
}

function bx_set_setting(string $shopId, string $name, mixed $value): void
{
    run('INSERT INTO biz_settings (shop_id, name, value) VALUES (?, ?, ?) ON CONFLICT (shop_id, name) DO UPDATE SET value = EXCLUDED.value',
        [$shopId, $name, json_encode($value, JSON_UNESCAPED_UNICODE)]);
}

/** A new secret address for a service that pushes events (tracking). Shown once; only its hash is kept. */
function bx_new_hook(string $shopId, string $kind): string
{
    run('DELETE FROM biz_hooks WHERE shop_id = ? AND kind = ?', [$shopId, $kind]);
    $token = new_token();
    run('INSERT INTO biz_hooks (token_hash, shop_id, kind, created_at) VALUES (?, ?, ?, ?)', [hash('sha256', $token), $shopId, $kind, time()]);
    return site_url() . "/account/business/hooks/$kind/$token";
}

// ---------------------------------------------------------------------------
// HTTP: a real transport and a fake one (simulation and tests)
// ---------------------------------------------------------------------------

interface BxTransport
{
    /** @return array{status: int, body: string} */
    public function send(string $method, string $url, array $headers, ?string $body): array;
}

final class BxCurl implements BxTransport
{
    public function send(string $method, string $url, array $headers, ?string $body): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($response === false) {
            throw new RuntimeException("Network error: $error");
        }
        return ['status' => $status, 'body' => (string) $response];
    }
}

/**
 * A fake platform: answers by URL pattern. Routes are added by the
 * simulation and by tests; bx_sim_defaults() gives every platform a
 * believable default answer. Every call is kept in $calls.
 */
final class BxSim implements BxTransport
{
    /** @var list<array{0: string, 1: string, 2: callable}> */
    public array $routes = [];
    /** @var list<array{method: string, url: string, body: ?string}> */
    public array $calls = [];

    public function on(string $method, string $pattern, callable $answer): self
    {
        array_unshift($this->routes, [$method, $pattern, $answer]);  // later routes win
        return $this;
    }

    public function send(string $method, string $url, array $headers, ?string $body): array
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'body' => $body];
        foreach ($this->routes as [$m, $pattern, $answer]) {
            if ($m === $method && preg_match($pattern, $url, $match)) {
                $result = $answer($match, $body === null ? null : json_decode($body, true), $url);
                return ['status' => $result[0], 'body' => is_string($result[1]) ? $result[1] : json_encode($result[1])];
            }
        }
        return ['status' => 404, 'body' => json_encode(['error' => "simulazione: nessuna risposta per $method $url"])];
    }
}

function bx_transport(array $channel): BxTransport
{
    if (($channel['mode'] ?? 'live') === 'simulazione') {
        $GLOBALS['bx_sim'] ??= bx_sim_defaults(new BxSim());
        return $GLOBALS['bx_sim'];
    }
    return $GLOBALS['bx_live_transport'] ?? new BxCurl();
}

/** JSON request; throws on an error answer. */
function bx_http(array $channel, string $method, string $url, array $headers = [], ?array $json = null, ?string $raw = null): array
{
    $headers[] = 'Accept: application/json';
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        $raw = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $answer = bx_transport($channel)->send($method, $url, $headers, $raw);
    $decoded = $answer['body'] === '' ? [] : json_decode($answer['body'], true);
    if ($answer['status'] >= 400) {
        $detail = is_array($decoded) ? json_encode($decoded['errors'][0] ?? $decoded['error'] ?? $decoded, JSON_UNESCAPED_UNICODE) : $answer['body'];
        throw new BxPlatformError($answer['status'], mb_substr((string) $detail, 0, 400));
    }
    return is_array($decoded) ? $decoded : [];
}

final class BxPlatformError extends RuntimeException
{
    public function __construct(public readonly int $status, string $detail)
    {
        parent::__construct("HTTP $status: $detail");
    }
}

// ---------------------------------------------------------------------------
// Channel accounts
// ---------------------------------------------------------------------------

function bx_channel(string $shopId, string $platform): ?array
{
    return row('SELECT * FROM biz_channels WHERE shop_id = ? AND platform = ?', [$shopId, $platform]);
}

function bx_channel_secret(array $channel): array
{
    return $channel['secret'] === null ? [] : (json_decode(bx_decrypt($channel['secret']), true) ?: []);
}

function bx_channel_settings(array $channel): array
{
    return json_decode($channel['settings'] ?: '{}', true) ?: [];
}

function bx_save_channel(string $shopId, string $platform, string $mode, array $secret, array $settings, ?string $label = null): array
{
    if (!in_array($platform, BX_PLATFORMS, true)) {
        throw new HttpError(422, 'Unknown platform.', ['field' => 'platform']);
    }
    $existing = bx_channel($shopId, $platform);
    $id = $existing['id'] ?? bx_id();
    run('DELETE FROM biz_channels WHERE id = ?', [$id]);
    run('INSERT INTO biz_channels (id, shop_id, platform, mode, label, secret, settings, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $shopId, $platform, $mode, $label, $secret === [] ? null : bx_encrypt(json_encode($secret)),
         json_encode($settings + bx_channel_settings($existing ?? ['settings' => '{}'])), 'collegato', $existing['created_at'] ?? time()]);
    return row('SELECT * FROM biz_channels WHERE id = ?', [$id]);
}

function bx_channel_out(array $c): array
{
    $info = bx_platform_info()[$c['platform']];
    return [
        'platform' => $c['platform'], 'name' => $info['name'], 'area' => $info['area'], 'mode' => $c['mode'],
        'label' => $c['label'], 'status' => $c['status'], 'last_sync_at' => $c['last_sync_at'] === null ? null : (int) $c['last_sync_at'],
        'last_error' => $c['last_error'], 'settings' => bx_channel_settings($c),
    ];
}

/**
 * Connects by a simple secret: a Discord webhook URL, or "simulazione" for
 * any platform. OAuth platforms go through bx_oauth_start / bx_oauth_finish.
 */
function bx_connect_simple(string $shopId, string $platform, array $body): array
{
    if (($body['mode'] ?? '') === 'simulazione') {
        return bx_save_channel($shopId, $platform, 'simulazione', ['token' => 'sim'], bx_sim_settings($platform), bx_platform_info()[$platform]['name'] . ' (prova)');
    }
    if ($platform === 'discord') {
        $url = trim((string) ($body['webhook_url'] ?? ''));
        if (!preg_match('~^https://(discord\.com|discordapp\.com)/api/webhooks/\d+/[\w-]+$~', $url)) {
            throw new HttpError(422, 'Paste the channel webhook URL (Server settings › Integrations › Webhooks).', ['field' => 'webhook_url']);
        }
        return bx_save_channel($shopId, 'discord', 'live', ['webhook_url' => $url], [], mb_substr((string) ($body['label'] ?? 'Discord'), 0, 60));
    }
    if ($platform === 'cardtrader') {
        return bx_ct_connect($shopId, (string) ($body['token'] ?? ''));
    }
    if ($platform === 'cardmarket') {
        return bx_save_channel($shopId, 'cardmarket', 'live', [], ['seller_name' => mb_substr((string) ($body['seller_name'] ?? ''), 0, 60)], 'Cardmarket (file)');
    }
    throw new HttpError(422, 'This platform connects with its own sign-in.', ['field' => 'platform']);
}

function bx_sim_settings(string $platform): array
{
    return match ($platform) {
        'instagram' => ['ig_user_id' => '17840000000000001', 'username' => 'negozio.prova'],
        'facebook' => ['page_id' => '100000000000001', 'page_name' => 'Negozio di prova'],
        'twitch' => ['broadcaster_id' => '100000001', 'login' => 'negozioprova'],
        'youtube' => ['channel_id' => 'UCprova000000000000000', 'title' => 'Negozio di prova'],
        'ebay' => ['marketplace' => 'EBAY_IT', 'sync_qty' => true],
        'cardtrader' => ['sync_qty' => true, 'account' => 'Negozio di prova'],
        default => [],
    };
}

// ---------------------------------------------------------------------------
// OAuth (eBay, Meta for Instagram and Facebook, Twitch, Google for YouTube)
// ---------------------------------------------------------------------------

function bx_oauth_config(string $platform): array
{
    $redirect = site_url() . '/account/business/channels/' . $platform . '/callback';
    return match ($platform) {
        'ebay' => [
            'authorize' => 'https://auth.ebay.com/oauth2/authorize', 'token' => 'https://api.ebay.com/identity/v1/oauth2/token',
            'client_id' => env('EBAY_CLIENT_ID'), 'client_secret' => env('EBAY_CLIENT_SECRET'),
            'redirect' => env('EBAY_RUNAME'),  // eBay wants its "RuName" here, not a URL
            'scope' => 'https://api.ebay.com/oauth/api_scope/sell.fulfillment https://api.ebay.com/oauth/api_scope/sell.inventory https://api.ebay.com/oauth/api_scope/sell.account',
        ],
        'instagram', 'facebook' => [
            'authorize' => 'https://www.facebook.com/v25.0/dialog/oauth', 'token' => BX_GRAPH . '/oauth/access_token',
            'client_id' => env('META_APP_ID'), 'client_secret' => env('META_APP_SECRET'), 'redirect' => $redirect,
            'scope' => 'instagram_basic,instagram_content_publish,instagram_manage_insights,pages_show_list,pages_read_engagement,pages_manage_posts',
        ],
        'twitch' => [
            'authorize' => 'https://id.twitch.tv/oauth2/authorize', 'token' => 'https://id.twitch.tv/oauth2/token',
            'client_id' => env('TWITCH_CLIENT_ID'), 'client_secret' => env('TWITCH_CLIENT_SECRET'), 'redirect' => $redirect,
            'scope' => 'moderator:manage:announcements channel:manage:broadcast',
        ],
        'youtube' => [
            'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth', 'token' => 'https://oauth2.googleapis.com/token',
            'client_id' => env('GOOGLE_CLIENT_ID'), 'client_secret' => env('GOOGLE_CLIENT_SECRET'), 'redirect' => $redirect,
            'scope' => 'https://www.googleapis.com/auth/youtube.force-ssl', 'extra' => ['access_type' => 'offline', 'prompt' => 'consent'],
        ],
        default => throw new HttpError(422, 'This platform has no sign-in.', ['field' => 'platform']),
    };
}

/** The address of the platform's sign-in page; the state ties the answer to this shop. */
function bx_oauth_start(string $shopId, string $platform): string
{
    $config = bx_oauth_config($platform);
    if ($config['client_id'] === '' || $config['client_secret'] === '') {
        throw new HttpError(503, "The {$platform} app keys are not set on the server yet: use the simulation for now.", ['field' => 'platform']);
    }
    $state = new_token();
    run('INSERT INTO biz_oauth_states (state, shop_id, platform, expires_at) VALUES (?, ?, ?, ?)', [hash('sha256', $state), $shopId, $platform, time() + 900]);
    return $config['authorize'] . '?' . http_build_query([
        'client_id' => $config['client_id'], 'redirect_uri' => $config['redirect'], 'response_type' => 'code',
        'scope' => $config['scope'], 'state' => $state,
    ] + ($config['extra'] ?? []));
}

/** The platform sent the user back with a code: tokens, then the account's ids. */
function bx_oauth_finish(string $platform, string $state, string $code): array
{
    $saved = row('SELECT * FROM biz_oauth_states WHERE state = ? AND platform = ? AND expires_at > ?', [hash('sha256', $state), $platform, time()]);
    run('DELETE FROM biz_oauth_states WHERE state = ? OR expires_at < ?', [hash('sha256', $state), time()]);
    if ($saved === null) {
        throw new HttpError(400, 'The sign-in expired: try again.');
    }
    $config = bx_oauth_config($platform);
    $live = ['mode' => 'live'];
    $form = http_build_query(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $config['redirect']]
        + ($platform === 'ebay' ? [] : ['client_id' => $config['client_id'], 'client_secret' => $config['client_secret']]));
    $headers = ['Content-Type: application/x-www-form-urlencoded'];
    if ($platform === 'ebay') {
        $headers[] = 'Authorization: Basic ' . base64_encode($config['client_id'] . ':' . $config['client_secret']);
    }
    $tokens = bx_http($live, 'POST', $config['token'], $headers, null, $form);
    $secret = ['access_token' => $tokens['access_token'] ?? '', 'refresh_token' => $tokens['refresh_token'] ?? null,
        'expires_at' => time() + (int) ($tokens['expires_in'] ?? 3600) - 60];
    $settings = bx_oauth_account($platform, $secret);
    if (isset($settings['secret'])) {
        $secret = $settings['secret'] + $secret;
        unset($settings['secret']);
    }
    return bx_save_channel($saved['shop_id'], $platform, 'live', $secret, $settings, $settings['label'] ?? null);
}

/** After sign-in: which page, Instagram account, channel or broadcaster this is. */
function bx_oauth_account(string $platform, array $secret): array
{
    $live = ['mode' => 'live'];
    $token = $secret['access_token'];
    switch ($platform) {
        case 'instagram':
        case 'facebook':
            $pages = bx_http($live, 'GET', BX_GRAPH . '/me/accounts?' . http_build_query(['fields' => 'id,name,access_token,instagram_business_account{id,username}', 'access_token' => $token]));
            $page = $pages['data'][0] ?? throw new HttpError(422, 'No Facebook page found for this account.');
            return ['page_id' => $page['id'], 'page_name' => $page['name'], 'ig_user_id' => $page['instagram_business_account']['id'] ?? null,
                'username' => $page['instagram_business_account']['username'] ?? null, 'label' => $page['name'],
                'secret' => ['page_token' => $page['access_token']]];
        case 'twitch':
            $users = bx_http($live, 'GET', 'https://api.twitch.tv/helix/users', ['Authorization: Bearer ' . $token, 'Client-Id: ' . env('TWITCH_CLIENT_ID')]);
            return ['broadcaster_id' => $users['data'][0]['id'] ?? null, 'login' => $users['data'][0]['login'] ?? null, 'label' => $users['data'][0]['display_name'] ?? 'Twitch'];
        case 'youtube':
            $channels = bx_http($live, 'GET', 'https://www.googleapis.com/youtube/v3/channels?part=id,snippet&mine=true', ['Authorization: Bearer ' . $token]);
            return ['channel_id' => $channels['items'][0]['id'] ?? null, 'title' => $channels['items'][0]['snippet']['title'] ?? null, 'label' => $channels['items'][0]['snippet']['title'] ?? 'YouTube'];
        default:
            return ['marketplace' => 'EBAY_IT', 'sync_qty' => true, 'label' => 'eBay'];
    }
}

/** A valid access token, refreshed when it expired (eBay: 2 hours; Twitch, Google: hours). */
function bx_access_token(array $channel): string
{
    if ($channel['mode'] === 'simulazione') {
        return 'sim';
    }
    $secret = bx_channel_secret($channel);
    if (($secret['expires_at'] ?? PHP_INT_MAX) > time() || empty($secret['refresh_token'])) {
        return (string) ($secret['access_token'] ?? '');
    }
    $config = bx_oauth_config($channel['platform']);
    $form = ['grant_type' => 'refresh_token', 'refresh_token' => $secret['refresh_token']];
    $headers = ['Content-Type: application/x-www-form-urlencoded'];
    if ($channel['platform'] === 'ebay') {
        $form['scope'] = $config['scope'];
        $headers[] = 'Authorization: Basic ' . base64_encode($config['client_id'] . ':' . $config['client_secret']);
    } else {
        $form += ['client_id' => $config['client_id'], 'client_secret' => $config['client_secret']];
    }
    try {
        $tokens = bx_http($channel, 'POST', $config['token'], $headers, null, http_build_query($form));
    } catch (BxPlatformError $e) {
        run("UPDATE biz_channels SET status = 'da_ricollegare', last_error = ? WHERE id = ?", [$e->getMessage(), $channel['id']]);
        throw $e;
    }
    $secret['access_token'] = $tokens['access_token'];
    $secret['refresh_token'] = $tokens['refresh_token'] ?? $secret['refresh_token'];
    $secret['expires_at'] = time() + (int) ($tokens['expires_in'] ?? 3600) - 60;
    run('UPDATE biz_channels SET secret = ? WHERE id = ?', [bx_encrypt(json_encode($secret)), $channel['id']]);
    return $secret['access_token'];
}

// ---------------------------------------------------------------------------
// eBay
// ---------------------------------------------------------------------------

function bx_ebay_headers(array $channel): array
{
    return ['Authorization: Bearer ' . bx_access_token($channel), 'Content-Language: it-IT',
        'X-EBAY-C-MARKETPLACE-ID: ' . (bx_channel_settings($channel)['marketplace'] ?? 'EBAY_IT')];
}

/**
 * New and changed eBay orders since the last sync, recorded as Cardoscope
 * orders (idempotent: an order seen again changes nothing, except becoming
 * paid). Fees come from eBay itself (totalMarketplaceFee).
 *
 * @return array{new: int, paid: int}
 */
function bx_ebay_sync_orders(array $shop, array $channel): array
{
    $since = (int) ($channel['last_sync_at'] ?? time() - 30 * 86400);
    $filter = 'lastmodifieddate:[' . gmdate('Y-m-d\TH:i:s.000\Z', $since - 600) . '..]';
    $new = 0;
    $paid = 0;
    for ($offset = 0; $offset < 2000; $offset += 50) {
        $page = bx_http($channel, 'GET', 'https://api.ebay.com/sell/fulfillment/v1/order?' . http_build_query(['filter' => $filter, 'limit' => 50, 'offset' => $offset]),
            bx_ebay_headers($channel));
        foreach ($page['orders'] ?? [] as $o) {
            $existing = row("SELECT * FROM biz_orders WHERE shop_id = ? AND channel = 'ebay' AND external_id = ?", [$shop['id'], $o['orderId']]);
            $isPaid = ($o['orderPaymentStatus'] ?? '') === 'PAID';
            if ($existing === null) {
                bx_record_order($shop, null, bx_ebay_order_input($o));
                $new++;
                $paid += $isPaid ? 1 : 0;
            } elseif ($existing['status'] === 'da_pagare' && $isPaid) {
                bx_mark_paid($shop['id'], $existing['id'], null);
                $paid++;
            }
        }
        if (($page['total'] ?? 0) <= $offset + 50) {
            break;
        }
    }
    run('UPDATE biz_channels SET last_sync_at = ?, last_error = NULL WHERE id = ?', [time(), $channel['id']]);
    return ['new' => $new, 'paid' => $paid];
}

/** An eBay order (Fulfillment API) as a Cardoscope order. */
function bx_ebay_order_input(array $o): array
{
    $lines = array_map(function ($l) {
        $qty = max(1, (int) ($l['quantity'] ?? 1));
        $total = (float) ($l['lineItemCost']['value'] ?? 0);
        return ['sku' => (string) ($l['sku'] ?? ''), 'title' => (string) ($l['title'] ?? 'Articolo eBay'), 'qty' => $qty,
            'unit_price' => round($total / $qty, 2), 'external_line_id' => (string) ($l['lineItemId'] ?? '')];
    }, $o['lineItems'] ?? []);
    return [
        'channel' => 'ebay', 'external_id' => (string) $o['orderId'],
        'buyer_name' => (string) ($o['buyer']['username'] ?? ''),
        'buyer_country' => (string) ($o['fulfillmentStartInstructions'][0]['shippingStep']['shipTo']['contactAddress']['countryCode'] ?? 'IT'),
        'status' => ($o['orderPaymentStatus'] ?? '') === 'PAID' ? 'pagato' : 'da_pagare',
        'shipping' => (float) ($o['pricingSummary']['deliveryCost']['value'] ?? 0),
        'fees' => (float) ($o['totalMarketplaceFee']['value'] ?? 0),
        'placed_at' => strtotime((string) ($o['creationDate'] ?? 'now')) ?: time(),
        'lines' => $lines,
    ];
}

/** Tells eBay the parcel left, with its tracking number (createShippingFulfillment). */
function bx_ebay_push_tracking(array $channel, array $order, string $carrier, string $number): void
{
    $lines = rows('SELECT external_line_id, qty FROM biz_order_lines WHERE order_id = ? AND external_line_id IS NOT NULL', [$order['id']]);
    bx_http($channel, 'POST', 'https://api.ebay.com/sell/fulfillment/v1/order/' . rawurlencode($order['external_id']) . '/shipping_fulfillment',
        bx_ebay_headers($channel), [
            'lineItems' => array_map(fn ($l) => ['lineItemId' => $l['external_line_id'], 'quantity' => (int) $l['qty']], $lines),
            'shippedDate' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'shippingCarrierCode' => $carrier,
            'trackingNumber' => $number,
        ]);
}

/** New available quantities for the listed SKUs (Inventory API, bulk). */
function bx_ebay_push_quantities(array $channel, array $products): array
{
    if ($products === []) {
        return [];
    }
    $answer = bx_http($channel, 'POST', 'https://api.ebay.com/sell/inventory/v1/bulk_update_price_quantity', bx_ebay_headers($channel), [
        'requests' => array_map(fn ($p) => ['sku' => $p['sku'], 'shipToLocationAvailability' => ['quantity' => max(0, (int) $p['qty_on_hand'] - (int) $p['qty_reserved'])]], $products),
    ]);
    return $answer['responses'] ?? [];
}

/**
 * Inquiries (item not received), returns and payment disputes opened by
 * buyers, as Cardoscope disputes. The Post-Order API takes the OAuth token
 * with the "IAF" prefix.
 */
function bx_ebay_sync_disputes(array $shop, array $channel): int
{
    $iaf = ['Authorization: IAF ' . bx_access_token($channel), 'X-EBAY-C-MARKETPLACE-ID: ' . (bx_channel_settings($channel)['marketplace'] ?? 'EBAY_IT')];
    $found = 0;
    $inquiries = bx_http($channel, 'GET', 'https://api.ebay.com/post-order/v2/inquiry/search?inquiry_status=OPEN', $iaf);
    foreach ($inquiries['members'] ?? [] as $i) {
        $found += bx_dispute_from_platform($shop, 'ebay', 'inquiry:' . $i['inquiryId'], 'non_ricevuto', (string) ($i['orderId'] ?? ''), (string) ($i['inquiryStatusEnum'] ?? ''));
    }
    $returns = bx_http($channel, 'GET', 'https://api.ebay.com/post-order/v2/return/search?return_state=OPEN', $iaf);
    foreach ($returns['members'] ?? [] as $r) {
        $kind = bx_ebay_return_reason($r['creationInfo']['reason'] ?? '');
        $found += bx_dispute_from_platform($shop, 'ebay', 'return:' . $r['returnId'], $kind, (string) ($r['orderId'] ?? ''), (string) ($r['state'] ?? ''));
    }
    $payments = bx_http($channel, 'GET', 'https://apiz.ebay.com/sell/fulfillment/v1/payment_dispute_summary', bx_ebay_headers($channel));
    foreach ($payments['paymentDisputeSummaries'] ?? [] as $p) {
        $found += bx_dispute_from_platform($shop, 'ebay', 'payment:' . $p['paymentDisputeId'], 'contestazione_pagamento', (string) ($p['orderId'] ?? ''), (string) ($p['paymentDisputeStatus'] ?? ''));
    }
    return $found;
}

/** eBay's return reasons (ReturnReasonEnum) mapped to Cardoscope's kinds. */
function bx_ebay_return_reason(string $reason): string
{
    return match (true) {
        str_contains($reason, 'NOT_AS_DESCRIBED') || $reason === 'DIFFERENT_FROM_LISTING' => 'non_conforme',
        str_contains($reason, 'DAMAGED') || str_contains($reason, 'DEFECTIVE') => 'danneggiata',
        str_contains($reason, 'WRONG') => 'carta_sbagliata',
        str_contains($reason, 'MISSING') => 'articoli_mancanti',
        str_contains($reason, 'FAKE') || str_contains($reason, 'COUNTERFEIT') => 'contraffazione',
        default => 'reso_ripensamento',  // NO_LONGER_NEED_ITEM, ORDERED_BY_MISTAKE, WITHDRAW_FROM_PURCHASE_CONTRACT...
    };
}

/**
 * eBay marketplace account deletion (required of every eBay developer app):
 * the answer to eBay's endpoint check, and the deletion of what Cardoscope
 * keeps about that eBay user (the buyer name on orders).
 */
function bx_ebay_deletion_challenge(string $challengeCode): string
{
    $endpoint = site_url() . '/account/business/hooks/ebay-deletion';
    return hash('sha256', $challengeCode . env('EBAY_DELETION_TOKEN') . $endpoint);
}

function bx_ebay_deletion(array $notification): int
{
    $username = (string) ($notification['notification']['data']['username'] ?? '');
    if ($username === '') {
        return 0;
    }
    return run("UPDATE biz_orders SET buyer_name = NULL WHERE channel = 'ebay' AND buyer_name = ?", [$username]);
}

// ---------------------------------------------------------------------------
// Cardmarket (files)
// ---------------------------------------------------------------------------

/**
 * Orders from a CSV the shop downloaded from Cardmarket (or typed by hand).
 * Columns are found by name, so slightly different exports still work:
 * order id, buyer, country, article/product id, name, quantity, price, fees,
 * shipping, date. Rows of the same order id become one order.
 */
function bx_cardmarket_import(array $shop, ?array $user, string $csv): array
{
    $lines = array_map(fn ($l) => str_getcsv($l, str_contains($csv, ';') ? ';' : ',', '"', ''), preg_split('/\r?\n/', trim($csv)));
    $header = array_map(fn ($h) => strtolower(preg_replace('/[^a-z]/i', '', (string) $h)), array_shift($lines) ?? []);
    $col = function (array $names) use ($header): ?int {
        foreach ($names as $n) {
            $i = array_search($n, $header, true);
            if ($i !== false) {
                return $i;
            }
        }
        return null;
    };
    $c = [
        'order' => $col(['orderid', 'idorder', 'order', 'ordine']), 'buyer' => $col(['buyer', 'username', 'acquirente']),
        'country' => $col(['country', 'paese']), 'sku' => $col(['sku', 'comments', 'commento']),
        'name' => $col(['name', 'product', 'localizedproductname', 'nome']), 'qty' => $col(['amount', 'quantity', 'count', 'quantita']),
        'price' => $col(['price', 'articlevalue', 'prezzo']), 'fees' => $col(['commission', 'fee', 'fees', 'commissione']),
        'shipping' => $col(['shippingcosts', 'shipping', 'spedizione']), 'date' => $col(['dateofpurchase', 'date', 'paid', 'data']),
    ];
    if ($c['order'] === null || $c['qty'] === null || $c['price'] === null) {
        throw new HttpError(422, 'The file needs at least the order id, quantity and price columns.', ['field' => 'file']);
    }
    $orders = [];
    foreach ($lines as $l) {
        if (count($l) < 2) {
            continue;
        }
        $id = trim((string) $l[$c['order']]);
        $num = fn (?int $i) => $i === null ? 0.0 : (float) str_replace(',', '.', preg_replace('/[^0-9,.\-]/', '', (string) ($l[$i] ?? '0')));
        $orders[$id] ??= ['channel' => 'cardmarket', 'external_id' => $id, 'buyer_name' => $c['buyer'] === null ? null : (string) $l[$c['buyer']],
            'buyer_country' => $c['country'] === null ? 'IT' : (string) $l[$c['country']], 'status' => 'pagato',
            'fees' => 0.0, 'shipping' => 0.0, 'placed_at' => $c['date'] === null ? time() : (strtotime((string) $l[$c['date']]) ?: time()), 'lines' => []];
        $orders[$id]['fees'] += $num($c['fees']);
        $orders[$id]['shipping'] = max($orders[$id]['shipping'], $num($c['shipping']));
        $orders[$id]['lines'][] = ['sku' => $c['sku'] === null ? '' : trim((string) $l[$c['sku']]), 'title' => $c['name'] === null ? 'Articolo Cardmarket' : (string) $l[$c['name']],
            'qty' => max(1, (int) $num($c['qty'])), 'unit_price' => $num($c['price'])];
    }
    $created = 0;
    foreach ($orders as $input) {
        $before = row("SELECT 1 AS x FROM biz_orders WHERE shop_id = ? AND channel = 'cardmarket' AND external_id = ?", [$shop['id'], $input['external_id']]);
        bx_record_order($shop, $user, $input);
        $created += $before === null ? 1 : 0;
    }
    return ['orders' => count($orders), 'new' => $created];
}

// ---------------------------------------------------------------------------
// Stock changes to the selling channels (worker)
// ---------------------------------------------------------------------------

function bx_channel_stock_changed(string $shopId, string $productId): void
{
    foreach (rows("SELECT id, platform, settings FROM biz_channels WHERE shop_id = ? AND platform IN ('ebay', 'cardtrader')", [$shopId]) as $c) {
        if ($c['platform'] === 'cardtrader' && row('SELECT 1 AS x FROM biz_ct_listings WHERE channel_id = ? AND product_id = ?', [$c['id'], $productId]) === null) {
            continue;  // not on sale on CardTrader
        }
        if (!(json_decode($c['settings'], true)['sync_qty'] ?? false)) {
            continue;
        }
        run("INSERT INTO biz_channel_jobs (channel_id, kind, ref, status, attempts, next_try_at) VALUES (?, 'qty', ?, 'pending', 0, ?)
             ON CONFLICT (channel_id, kind, ref) DO UPDATE SET status = 'pending', next_try_at = EXCLUDED.next_try_at",
            [$c['id'], $productId, time()]);
    }
}

/** Sends the pending quantity updates: eBay 25 SKUs per call (its bulk limit), CardTrader one listing per call. */
function bx_run_channel_jobs(int $limit = 500): int
{
    $done = 0;
    foreach (rows("SELECT DISTINCT c.* FROM biz_channels c JOIN biz_channel_jobs j ON j.channel_id = c.id WHERE j.status = 'pending' AND j.next_try_at <= ?", [time()]) as $channel) {
        $jobs = rows("SELECT j.ref FROM biz_channel_jobs j WHERE j.channel_id = ? AND j.status = 'pending' AND j.next_try_at <= ? LIMIT ?", [$channel['id'], time(), $limit]);
        foreach (array_chunk(array_column($jobs, 'ref'), 25) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $products = rows("SELECT * FROM biz_products WHERE id IN ($in)", $chunk);
            try {
                if ($channel['platform'] === 'cardtrader') {
                    bx_ct_push_quantities($channel, $products);
                } else {
                    bx_ebay_push_quantities($channel, $products);
                }
                run("UPDATE biz_channel_jobs SET status = 'done', last_error = NULL WHERE channel_id = ? AND kind = 'qty' AND ref IN ($in)", array_merge([$channel['id']], $chunk));
                $done += count($chunk);
            } catch (Throwable $e) {
                run("UPDATE biz_channel_jobs SET attempts = attempts + 1, next_try_at = ?, last_error = ? WHERE channel_id = ? AND kind = 'qty' AND ref IN ($in)",
                    array_merge([time() + 600, mb_substr($e->getMessage(), 0, 300), $channel['id']], $chunk));
            }
        }
    }
    return $done;
}

// ---------------------------------------------------------------------------
// Shipments and tracking
// ---------------------------------------------------------------------------

const BX_TRACKING_STATUSES = ['etichetta_creata', 'in_transito', 'in_consegna', 'consegnato', 'eccezione', 'in_giacenza', 'reso_al_mittente'];

/** A link anyone can open: the carrier's own page when the shop set its address, else 17TRACK. */
function bx_tracking_link(string $shopId, ?string $carrier, string $number): string
{
    $patterns = bx_setting($shopId, 'tracking_links', []);
    $pattern = $carrier !== null ? ($patterns[strtolower($carrier)] ?? null) : null;
    return $pattern !== null && str_contains($pattern, '{n}')
        ? str_replace('{n}', rawurlencode($number), $pattern)
        : 'https://t.17track.net/it#nums=' . rawurlencode($number);
}

/**
 * Ships an order: saves carrier and number, marks it shipped and, for eBay
 * orders, tells eBay (the buyer sees the tracking there too).
 */
function bx_ship_order(array $shop, ?array $user, string $orderId, string $carrier, string $number): array
{
    $carrier = mb_substr(trim($carrier), 0, 40);
    $number = preg_replace('/\s+/', '', mb_substr($number, 0, 60));
    if ($carrier === '' || $number === '') {
        throw new HttpError(422, 'Carrier and tracking number are required.', ['field' => 'tracking_number']);
    }
    $order = bx_set_order_status($shop['id'], $orderId, 'spedito', $user['id'] ?? null,
        ['carrier' => $carrier, 'tracking_number' => $number, 'tracking_url' => bx_tracking_link($shop['id'], $carrier, $number)]);
    bx_tracking_event($order, 'etichetta_creata', 'Spedizione registrata in Cardoscope', time());
    if ($order['channel'] === 'cardtrader' && ($channel = bx_channel($shop['id'], 'cardtrader')) !== null) {
        try {
            bx_ct_push_tracking($channel, $order, $number);
        } catch (Throwable $e) {
            run('UPDATE biz_channels SET last_error = ? WHERE id = ?', ['Tracking non inviato a CardTrader: ' . mb_substr($e->getMessage(), 0, 200), $channel['id']]);
        }
    }
    if ($order['channel'] === 'ebay' && ($channel = bx_channel($shop['id'], 'ebay')) !== null) {
        try {
            bx_ebay_push_tracking($channel, $order, strtoupper($carrier), $number);
        } catch (Throwable $e) {
            run('UPDATE biz_channels SET last_error = ? WHERE id = ?', ['Tracking non inviato a eBay: ' . mb_substr($e->getMessage(), 0, 200), $channel['id']]);
        }
    }
    return row('SELECT * FROM biz_orders WHERE id = ?', [$orderId]);
}

/** A tracking event (from a tracking service, eBay or the simulation): delivered closes the order. */
function bx_tracking_event(array $order, string $status, ?string $description, int $at, ?string $location = null): void
{
    if (!in_array($status, BX_TRACKING_STATUSES, true)) {
        $status = 'in_transito';
    }
    run('INSERT INTO biz_tracking_events (order_id, at, status, description, location) VALUES (?, ?, ?, ?, ?) ON CONFLICT DO NOTHING',
        [$order['id'], $at, $status, $description === null ? null : mb_substr($description, 0, 200), $location === null ? null : mb_substr($location, 0, 80)]);
    run('UPDATE biz_orders SET tracking_status = ?, tracking_checked_at = ? WHERE id = ?', [$status, time(), $order['id']]);
    if ($status === 'consegnato' && $order['status'] === 'spedito') {
        bx_set_order_status($order['shop_id'], $order['id'], 'consegnato', null);
    }
}

/**
 * Events pushed by a tracking service (ShippyPro, Qapla' or any other that
 * can call a URL), in Cardoscope's simple format: {tracking_number, status,
 * description, at, location}. The URL carries the shop's own secret token.
 */
function bx_tracking_webhook(string $token, array $body): int
{
    $shopId = row("SELECT shop_id FROM biz_hooks WHERE token_hash = ? AND kind = 'tracking'", [hash('sha256', $token)])['shop_id'] ?? null;
    if ($shopId === null) {
        throw new HttpError(401, 'Unknown token.');
    }
    $events = isset($body['events']) && is_array($body['events']) ? $body['events'] : [$body];
    $count = 0;
    foreach (array_slice($events, 0, 200) as $e) {
        $order = row('SELECT * FROM biz_orders WHERE shop_id = ? AND tracking_number = ?', [$shopId, (string) ($e['tracking_number'] ?? '')]);
        if ($order !== null) {
            bx_tracking_event($order, (string) ($e['status'] ?? ''), $e['description'] ?? null, (int) (isset($e['at']) ? (is_numeric($e['at']) ? $e['at'] : strtotime((string) $e['at'])) : time()), $e['location'] ?? null);
            $count++;
        }
    }
    return $count;
}

// ---------------------------------------------------------------------------
// Social: publishing and metrics
// ---------------------------------------------------------------------------

/**
 * Publishes a post on its platform. Returns the platform's id and address,
 * or 'manual' when the shop has to paste the text itself (YouTube).
 *
 * @return array{external_id: ?string, url: ?string, manual: bool}
 */
function bx_publish(array $channel, array $post): array
{
    $settings = bx_channel_settings($channel);
    $content = json_decode($post['content'], true);
    $text = (string) ($content['text'] ?? '');
    switch ($channel['platform']) {
        case 'instagram':
            $ig = $settings['ig_user_id'] ?? throw new HttpError(409, 'No Instagram professional account on this page.');
            $token = bx_channel_secret($channel)['page_token'] ?? bx_access_token($channel);
            $container = ['image_url' => $content['image_url'] ?? null, 'access_token' => $token];
            if ($post['kind'] === 'storia') {
                $container['media_type'] = 'STORIES';  // stories take no caption: the text is in the image
            } else {
                $container['caption'] = $text;
            }
            if (!empty($content['ai_label'])) {
                $container['is_ai_generated'] = true;  // Instagram's "AI info" label
            }
            $created = bx_http($channel, 'POST', BX_GRAPH . "/$ig/media", [], $container);
            $published = bx_http($channel, 'POST', BX_GRAPH . "/$ig/media_publish", [], ['creation_id' => $created['id'], 'access_token' => $token]);
            return ['external_id' => $published['id'], 'url' => null, 'manual' => false];
        case 'facebook':
            $page = $settings['page_id'] ?? throw new HttpError(409, 'No Facebook page.');
            $token = bx_channel_secret($channel)['page_token'] ?? bx_access_token($channel);
            $answer = !empty($content['image_url'])
                ? bx_http($channel, 'POST', BX_GRAPH . "/$page/photos", [], ['url' => $content['image_url'], 'caption' => $text, 'access_token' => $token])
                : bx_http($channel, 'POST', BX_GRAPH . "/$page/feed", [], ['message' => $text, 'access_token' => $token]);
            return ['external_id' => $answer['post_id'] ?? $answer['id'], 'url' => null, 'manual' => false];
        case 'discord':
            $url = ($channel['mode'] === 'simulazione' ? 'https://discord.com/api/webhooks/0/sim' : bx_channel_secret($channel)['webhook_url']) . '?wait=true';
            $embed = ['description' => mb_substr($text, 0, 4000), 'color' => 0x4FD2FF];
            if (!empty($content['title'])) {
                $embed['title'] = mb_substr($content['title'], 0, 256);
            }
            if (!empty($content['image_url'])) {
                $embed['image'] = ['url' => $content['image_url']];
            }
            $answer = bx_http($channel, 'POST', $url, [], ['content' => mb_substr((string) ($content['mention'] ?? ''), 0, 200), 'embeds' => [$embed]]);
            return ['external_id' => $answer['id'] ?? null, 'url' => null, 'manual' => false];
        case 'twitch':
            $id = $settings['broadcaster_id'] ?? throw new HttpError(409, 'No Twitch channel.');
            bx_http($channel, 'POST', 'https://api.twitch.tv/helix/chat/announcements?' . http_build_query(['broadcaster_id' => $id, 'moderator_id' => $id]),
                ['Authorization: Bearer ' . bx_access_token($channel), 'Client-Id: ' . env('TWITCH_CLIENT_ID', 'sim')],
                ['message' => mb_substr($text, 0, 500), 'color' => 'purple']);
            return ['external_id' => null, 'url' => null, 'manual' => false];
        case 'youtube':
            if (env('YOUTUBE_POSTS_API') !== '1' && $channel['mode'] !== 'simulazione') {
                return ['external_id' => null, 'url' => 'https://studio.youtube.com/', 'manual' => true];
            }
            $answer = bx_http($channel, 'POST', 'https://youtube.googleapis.com/youtube/v3/posts?part=snippet', ['Authorization: Bearer ' . bx_access_token($channel)],
                ['snippet' => ['channelId' => $settings['channel_id'] ?? '', 'textDisplay' => $text]]);
            return ['external_id' => $answer['id'] ?? null, 'url' => null, 'manual' => false];
        default:
            throw new HttpError(422, 'This platform does not publish posts.');
    }
}

/**
 * The post's numbers, in one shape for every platform. Keys that a
 * platform does not give are absent (not zero).
 *
 * @return array<string, int>
 */
function bx_fetch_metrics(array $channel, array $post): array
{
    if ($post['external_id'] === null) {
        return [];
    }
    switch ($channel['platform']) {
        case 'instagram':
            $token = bx_channel_secret($channel)['page_token'] ?? bx_access_token($channel);
            $metrics = $post['kind'] === 'storia'
                ? 'views,reach,replies,shares,total_interactions,navigation,follows,profile_visits'
                : 'views,reach,likes,comments,shares,saved,total_interactions';
            try {
                $answer = bx_http($channel, 'GET', BX_GRAPH . '/' . rawurlencode($post['external_id']) . '/insights?' . http_build_query(['metric' => $metrics, 'access_token' => $token]));
            } catch (BxPlatformError $e) {
                if (str_contains($e->getMessage(), 'Not enough viewers')) {
                    return ['_note' => 'Meno di 5 visualizzazioni: Instagram non mostra ancora i numeri.'];
                }
                throw $e;
            }
            $out = [];
            foreach ($answer['data'] ?? [] as $m) {
                $out[$m['name']] = (int) ($m['values'][0]['value'] ?? $m['total_value']['value'] ?? 0);
            }
            return bx_normalize_metrics($out, ['saved' => 'saves', 'total_interactions' => 'interactions', 'profile_visits' => 'profile_visits', 'navigation' => 'taps']);
        case 'facebook':
            $token = bx_channel_secret($channel)['page_token'] ?? bx_access_token($channel);
            $answer = bx_http($channel, 'GET', BX_GRAPH . '/' . rawurlencode($post['external_id']) . '?' . http_build_query([
                'fields' => 'shares,reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0)', 'access_token' => $token]));
            return ['likes' => (int) ($answer['reactions']['summary']['total_count'] ?? 0), 'comments' => (int) ($answer['comments']['summary']['total_count'] ?? 0),
                'shares' => (int) ($answer['shares']['count'] ?? 0)];
        case 'youtube':
            $answer = bx_http($channel, 'GET', 'https://youtube.googleapis.com/youtube/v3/posts?' . http_build_query(['part' => 'statistics', 'postId' => $post['external_id']]),
                ['Authorization: Bearer ' . bx_access_token($channel)]);
            return ['likes' => (int) ($answer['items'][0]['statistics']['likeCount'] ?? 0)];
        default:
            return [];  // Discord webhooks and Twitch announcements have no numbers
    }
}

/** Platform names -> Cardoscope's: views, reach, likes, comments, shares, saves, replies, clicks, follows, interactions. */
function bx_normalize_metrics(array $raw, array $rename): array
{
    $out = [];
    foreach ($raw as $k => $v) {
        $out[$rename[$k] ?? $k] = $v;
    }
    $out['interactions'] ??= ($out['likes'] ?? 0) + ($out['comments'] ?? 0) + ($out['shares'] ?? 0) + ($out['saves'] ?? 0) + ($out['replies'] ?? 0);
    return $out;
}

// ---------------------------------------------------------------------------
// The fake platform's default answers
// ---------------------------------------------------------------------------

/**
 * Believable answers for every platform. Numbers for metrics grow with the
 * hours since publishing and are derived from the post id (same post, same
 * numbers): they show how the reports look, they are not predictions.
 */
function bx_sim_defaults(BxSim $sim): BxSim
{
    $seed = fn (string $s, int $mod) => hexdec(substr(hash('sha256', $s), 0, 6)) % $mod;
    $sim->on('POST', '~/v25\.0/\d+/media$~', fn () => [200, ['id' => 'sim-container-' . bin2hex(random_bytes(4))]]);
    $sim->on('POST', '~/v25\.0/\d+/media_publish$~', fn () => [200, ['id' => 'sim-ig-' . bin2hex(random_bytes(5))]]);
    $sim->on('POST', '~/v25\.0/\d+/(photos|feed)$~', fn () => [200, ['id' => 'sim-fbphoto', 'post_id' => 'sim-fb-' . bin2hex(random_bytes(5))]]);
    $sim->on('POST', '~discord\.com/api/webhooks/~', fn () => [200, ['id' => (string) random_int(10 ** 17, 10 ** 18 - 1)]]);
    $sim->on('GET', '~api\.cardtrader\.com/api/v2/info$~', fn () => [200, ['id' => 1, 'name' => 'Negozio di prova', 'shared_secret' => 'sim']]);
    $sim->on('POST', '~api\.cardtrader\.com/api/v2/products$~', fn () => [200, ['result' => 'ok', 'resource' => ['id' => random_int(10 ** 8, 10 ** 9 - 1)]]]);
    $sim->on('PUT', '~api\.cardtrader\.com/api/v2/products/(\d+)$~', fn ($m) => [200, ['result' => 'ok', 'resource' => ['id' => (int) $m[1]]]]);
    $sim->on('DELETE', '~api\.cardtrader\.com/api/v2/products/(\d+)$~', fn () => [200, ['result' => 'ok']]);
    $sim->on('GET', '~api\.cardtrader\.com/api/v2/products/export~', fn () => [200, []]);
    $sim->on('GET', '~api\.cardtrader\.com/api/v2/orders\?~', fn () => [200, []]);
    $sim->on('PUT', '~api\.cardtrader\.com/api/v2/orders/[^/]+/(tracking_code|ship)$~', fn () => [200, ['result' => 'ok']]);
    $sim->on('POST', '~api\.twitch\.tv/helix/chat/announcements~', fn () => [204, '']);
    $sim->on('POST', '~youtube/v3/posts~', fn () => [200, ['id' => 'sim-yt-' . bin2hex(random_bytes(5))]]);
    $sim->on('GET', '~/v25\.0/(sim-ig-[0-9a-f]+)/insights~', function ($m) use ($seed) {
        $post = row('SELECT published_at FROM biz_social_posts WHERE external_id = ?', [$m[1]]);
        $hours = $post === null ? 24 : max(1, min(24, intdiv(time() - (int) $post['published_at'], 3600) + 1));
        $curve = 1 - exp(-$hours / 6);  // stories collect most views in the first hours
        $reach = (int) round((180 + $seed($m[1], 420)) * $curve);
        $views = (int) round($reach * 1.25);
        $metrics = ['views' => $views, 'reach' => $reach, 'replies' => (int) round($reach * 0.012), 'shares' => (int) round($reach * 0.02),
            'navigation' => (int) round($views * 0.9), 'follows' => (int) round($reach * 0.006), 'profile_visits' => (int) round($reach * 0.04)];
        $metrics['total_interactions'] = $metrics['replies'] + $metrics['shares'];
        return [200, ['data' => array_map(fn ($k, $v) => ['name' => $k, 'period' => 'lifetime', 'values' => [['value' => $v]]], array_keys($metrics), $metrics)]];
    });
    $sim->on('GET', '~/v25\.0/(sim-fb-[0-9a-f]+)\?~', fn ($m) => [200, ['shares' => ['count' => 2 + $seed($m[1], 9)],
        'reactions' => ['summary' => ['total_count' => 15 + $seed($m[1], 60)]], 'comments' => ['summary' => ['total_count' => 1 + $seed($m[1], 12)]]]]);
    $sim->on('GET', '~youtube/v3/posts\?~', fn () => [200, ['items' => [['statistics' => ['likeCount' => 23]]]]]);
    $sim->on('GET', '~sell/fulfillment/v1/order\?~', fn () => [200, ['total' => 0, 'orders' => []]]);
    $sim->on('POST', '~sell/fulfillment/v1/order/[^/]+/shipping_fulfillment~', fn () => [201, '']);
    $sim->on('POST', '~sell/inventory/v1/bulk_update_price_quantity~', fn ($m, $b) => [200, ['responses' => array_map(fn ($r) => ['statusCode' => 200, 'sku' => $r['sku']], $b['requests'] ?? [])]]);
    $sim->on('GET', '~post-order/v2/(inquiry|return)/search~', fn () => [200, ['members' => [], 'total' => 0]]);
    $sim->on('GET', '~payment_dispute_summary~', fn () => [200, ['paymentDisputeSummaries' => [], 'total' => 0]]);
    return $sim;
}
