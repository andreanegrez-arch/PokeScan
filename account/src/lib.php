<?php
// Shared pieces of the account service: settings, database, answers, e-mail.
declare(strict_types=1);

const LOGIN_TOKEN_MINUTES = 15;
const SESSION_DAYS = 90;
const COOKIE_NAME = 'cs_session';
const MAX_ITEMS = 10000;
const LINKS_PER_EMAIL_PER_HOUR = 5;
const LINKS_PER_IP_PER_HOUR = 20;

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

/** A random token for links and cookies; only its hash is stored. */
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
    public function __construct(public readonly int $status, string $detail)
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

/** The visitor's address, as Caddy passes it on. */
function client_ip(): string
{
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    $first = trim(explode(',', $forwarded)[0]);
    return $first !== '' ? $first : ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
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

/**
 * Sends the sign-in link. With BREVO_API_KEY it goes through Brevo's API;
 * without, the link is only written to the log (for trying it out:
 * `docker compose logs account`).
 */
function send_login_email(string $email, string $link, string $lang): void
{
    $it = $lang === 'it';
    $subject = $it ? 'Il tuo link per accedere a Cardoscope' : 'Your Cardoscope sign-in link';
    $minutes = LOGIN_TOKEN_MINUTES;
    $text = $it
        ? "Ciao!\n\nApri questo link per accedere a Cardoscope:\n$link\n\nVale $minutes minuti e si può usare una volta sola. Se non l'hai chiesto tu, ignora questa email."
        : "Hi!\n\nOpen this link to sign in to Cardoscope:\n$link\n\nIt works for $minutes minutes, once. If you didn't ask for it, ignore this e-mail.";
    $safeLink = htmlspecialchars($link, ENT_QUOTES);
    $html = $it
        ? "<p>Ciao!</p><p><a href=\"$safeLink\">Accedi a Cardoscope</a></p><p>Il link vale $minutes minuti e si può usare una volta sola. Se non l'hai chiesto tu, ignora questa email.</p>"
        : "<p>Hi!</p><p><a href=\"$safeLink\">Sign in to Cardoscope</a></p><p>The link works for $minutes minutes, once. If you didn't ask for it, ignore this e-mail.</p>";

    $apiKey = env('BREVO_API_KEY');
    if ($apiKey === '') {
        error_log("[cardoscope] No BREVO_API_KEY: sign-in link for $email: $link");
        return;
    }
    $curl = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['api-key: ' . $apiKey, 'Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'sender' => ['email' => env('MAIL_FROM', 'noreply@cardoscope.app'), 'name' => 'Cardoscope'],
            'to' => [['email' => $email]],
            'subject' => $subject,
            'htmlContent' => $html,
            'textContent' => $text,
        ]),
    ]);
    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($status < 200 || $status >= 300) {
        error_log("[cardoscope] Brevo answered $status: " . substr((string) $response, 0, 500));
        throw new HttpError(502, 'The e-mail could not be sent.');
    }
}
