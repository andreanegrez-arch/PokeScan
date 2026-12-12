<?php
// Shared pieces of the account service: settings, database, answers, e-mail.
declare(strict_types=1);

const LOGIN_CODE_MINUTES = 15;
const LOGIN_CODE_ATTEMPTS = 5;
const SESSION_DAYS = 90;
const COOKIE_NAME = 'cs_session';
const MAX_ITEMS = 10000;
const CODES_PER_EMAIL_PER_HOUR = 5;
const CODES_PER_IP_PER_HOUR = 20;

function env(string $name, string $default = ''): string
{
    $value = getenv($name);
    return $value === false || $value === '' ? $default : $value;
}

/** Address of the site, e.g. https://app.cardoscope.app (no slash at the end). */
function site_url(): string
{
    return rtrim(env('SITE_URL', 'http://localhost:5173'), '/');
}

function db(): PDO
{
    static $db = null;
    if ($db === null) {
        $db = new PDO(
            env('DB_DSN', 'pgsql:host=db;dbname=pokescan'),
            env('DB_USER', 'pokescan'),
            env('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
    }
    return $db;
}

/** One row, or null. */
function row(string $sql, array $params = []): ?array
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    $found = $statement->fetch();
    return $found === false ? null : $found;
}

function run(string $sql, array $params = []): int
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement->rowCount();
}

/** A random token for session cookies; only its hash is stored. */
function new_token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function token_hash(string $token): string
{
    return hash('sha256', $token);
}

final class HttpError extends Exception
{
    /** @param array<string, mixed> $extra more fields for the answer */
    public function __construct(public readonly int $status, string $detail, public readonly array $extra = [])
    {
        parent::__construct($detail);
    }
}

function json_answer(int $status, mixed $body = null): never
{
    http_response_code($status);
    header('Cache-Control: no-store');
    if ($body !== null) {
        header('Content-Type: application/json');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

/** The JSON body of the request, as an array. */
function json_body(): array
{
    $data = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($data)) {
        throw new HttpError(400, 'The body must be a JSON object.');
    }
    return $data;
}

/**
 * The visitor's address, as Caddy passes it on. Behind Cloudflare, Caddy
 * takes it from Cloudflare's CF-Connecting-IP (only on requests that really
 * come from Cloudflare) and sends it here as X-Forwarded-For, alone.
 */
function client_ip(): string
{
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    $first = trim(explode(',', $forwarded)[0]);
    return $first !== '' ? $first : ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/**
 * Cloudflare Turnstile: whether the "not a robot" token sent with a request
 * is good. Without TURNSTILE_SECRET_KEY the check is off (development, or
 * before the keys are made) and every request passes.
 */
function human_check_on(): bool
{
    return env('TURNSTILE_SECRET_KEY') !== '';
}

function human_check(mixed $token, string $ip): bool
{
    if (!human_check_on()) {
        return true;
    }
    if (!is_string($token) || $token === '' || strlen($token) > 2048) {
        return false;
    }
    $curl = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'secret' => env('TURNSTILE_SECRET_KEY'),
            'response' => $token,
            'remoteip' => $ip,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $response = curl_exec($curl);
    curl_close($curl);
    if (!is_string($response)) {
        // Cloudflare not answering: better a "try again" than letting bots through.
        throw new HttpError(503, 'The robot check is not answering. Try again.', ['field' => 'turnstile']);
    }
    $answer = json_decode($response, true);
    return is_array($answer) && ($answer['success'] ?? false) === true;
}

function set_session_cookie(string $token, int $expires): void
{
    setcookie(COOKIE_NAME, $token, [
        'expires' => $expires,
        'path' => env('COOKIE_PATH', '/account'),
        'secure' => env('COOKIE_SECURE', '1') === '1',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clear_session_cookie(): void
{
    set_session_cookie('', time() - 3600);
}

/** A 6-digit code, e.g. 048213. */
function new_code(): string
{
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

/** Stored instead of the code; the row's id makes every hash different. */
function code_hash(string $id, string $code): string
{
    return hash('sha256', $id . ':' . $code);
}

/**
 * Sends the sign-in code. No links in the e-mail: Brevo rewrites links to
 * count clicks, and a sign-in link must not pass through anyone else.
 * Without BREVO_API_KEY the code is only written to the log (for trying it
 * out: `docker compose logs account`).
 */
function send_login_code(string $email, string $code, string $lang): void
{
    $it = $lang === 'it';
    $minutes = LOGIN_CODE_MINUTES;
    $subject = $it ? "Il tuo codice Cardoscope: $code" : "Your Cardoscope code: $code";
    $text = $it
        ? "Ciao!\n\nIl tuo codice per accedere a Cardoscope è:\n\n$code\n\nScrivilo nell'app entro $minutes minuti. Se non l'hai chiesto tu, ignora questa email."
        : "Hi!\n\nYour code to sign in to Cardoscope is:\n\n$code\n\nType it in the app within $minutes minutes. If you didn't ask for it, ignore this e-mail.";
    $intro = $it ? 'Il tuo codice per accedere a Cardoscope è:' : 'Your code to sign in to Cardoscope is:';
    $outro = $it
        ? "Scrivilo nell'app entro $minutes minuti. Se non l'hai chiesto tu, ignora questa email."
        : "Type it in the app within $minutes minutes. If you didn't ask for it, ignore this e-mail.";
    $html = '<p>' . ($it ? 'Ciao!' : 'Hi!') . "</p><p>$intro</p>"
        . "<p style=\"font-size:32px;font-weight:bold;letter-spacing:6px;font-family:monospace\">$code</p>"
        . '<p>' . htmlspecialchars($outro, ENT_QUOTES) . '</p>';

    send_email($email, $subject, $text, $html);
}

/** The address people can write to (and that e-mails expecting answers come from). */
function support_email(): string
{
    return env('SUPPORT_EMAIL', 'info@cardoscope.app');
}

/**
 * Brevo's request body for one e-mail. The sender is MAIL_FROM
 * (noreply@cardoscope.app) unless $sender says otherwise, e.g. the support
 * address for e-mails people may answer; $replyTo is where answers go when
 * not to the sender.
 *
 * @param array{email: string, name: string}|null $sender
 * @return array<string, mixed>
 */
function brevo_message(string $email, string $subject, string $text, ?string $html = null, ?string $replyTo = null, ?array $sender = null): array
{
    $message = [
        'sender' => $sender ?? ['email' => env('MAIL_FROM', 'noreply@cardoscope.app'), 'name' => 'Cardoscope'],
        'to' => [['email' => $email]],
        'subject' => $subject,
        'htmlContent' => $html ?? '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES)) . '</p>',
        'textContent' => $text,
    ];
    if ($replyTo !== null && $replyTo !== '') {
        $message['replyTo'] = ['email' => $replyTo];
    }
    return $message;
}

/**
 * Sends an e-mail through Brevo. Sign-in codes carry no link; invites do
 * (Brevo may route it through its click counter, which still leads to the
 * page). Without BREVO_API_KEY the text is only written to the log.
 */
/** @param array{email: string, name: string}|null $sender */
function send_email(string $email, string $subject, string $text, ?string $html = null, ?string $replyTo = null, ?array $sender = null): void
{
    $apiKey = env('BREVO_API_KEY');
    if ($apiKey === '') {
        error_log("[cardoscope] No BREVO_API_KEY: e-mail for $email: $subject / " . str_replace("\n", ' ', $text)
            . ($replyTo ? " (reply to $replyTo)" : '') . ($sender ? " (from {$sender['email']})" : ''));
        return;
    }
    $curl = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['api-key: ' . $apiKey, 'Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode(brevo_message($email, $subject, $text, $html, $replyTo, $sender)),
    ]);
    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($status < 200 || $status >= 300) {
        error_log("[cardoscope] Brevo answered $status: " . substr((string) $response, 0, 500));
        throw new HttpError(502, 'The e-mail could not be sent.');
    }
}
