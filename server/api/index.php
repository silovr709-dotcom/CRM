<?php
/* Сервер приложения «CRM + График» на обычном PHP-хостинге (reg.ru).
 *
 * Одна фирма: сотрудники с ролями (owner/manager/installer), вход по
 * логину/паролю (password_hash), токены сессий, общая база одним документом.
 * Хранилище — JSON-файл в data/ (директория закрыта от прямого доступа).
 * Роль enforced на сервере: монтажник не получает деньги даже напрямую
 * из API, а его запись не может стереть суммы, которых он не видел.
 */

declare(strict_types=1);

const API_VERSION = 1;
const TOKEN_TTL = 2592000; // 30 дней
const MAX_BODY = 8388608; // 8 МБ на документ базы
const MAX_FILE = 10485760; // 10 МБ на один файл вложения
const LOGIN_FAIL_LIMIT = 5; // после стольких неудач — пауза во входе
const LOGIN_FAIL_PAUSE = 900; // 15 минут
const ROLES = ['owner', 'manager', 'installer'];
const SESSION_COOKIE = 'crm_session';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Auth-Token, X-File-Id, X-File-Name, X-File-Mime, X-File-Owner, X-File-Owner-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function out(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') return [];
    if (strlen($raw) > MAX_BODY) out(['ok' => false, 'error' => 'too_large', 'message' => 'Слишком большой запрос'], 413);
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function dataDir(): string
{
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}

function statePath(): string
{
    return dataDir() . '/state.json';
}

function emptyState(): array
{
    return [
        'users' => [],
        'sessions' => [],
        'files' => [],
        'loginFails' => [],
        'workspace' => ['revision' => 0, 'envelope' => null, 'updatedAt' => '', 'device' => '', 'versions' => []],
    ];
}

/* Чтение-изменение-запись состояния одним захватом файла: без гонок. */
function withState(callable $fn)
{
    $path = statePath();
    $handle = fopen($path, 'c+');
    if ($handle === false) out(['ok' => false, 'error' => 'storage', 'message' => 'Сервер не может хранить данные'], 500);
    flock($handle, LOCK_EX);
    $raw = stream_get_contents($handle);
    $state = $raw ? json_decode($raw, true) : null;
    if (!is_array($state)) $state = emptyState();
    $state += emptyState();
    $state['users'] = is_array($state['users'] ?? null) ? $state['users'] : [];
    $state['sessions'] = is_array($state['sessions'] ?? null) ? $state['sessions'] : [];
    $state['files'] = is_array($state['files'] ?? null) ? $state['files'] : [];
    $state['loginFails'] = is_array($state['loginFails'] ?? null) ? $state['loginFails'] : [];
    $state['workspace'] = is_array($state['workspace'] ?? null) ? $state['workspace'] : emptyState()['workspace'];

    [$result, $dirty] = $fn($state);
    if ($dirty) {
        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($handle);
    }
    flock($handle, LOCK_UN);
    fclose($handle);
    return $result;
}

function publicUser(array $user): array
{
    return [
        'id' => $user['id'],
        'name' => $user['name'],
        'login' => $user['login'],
        'role' => $user['role'],
        'active' => $user['active'] ?? true,
        'createdAt' => $user['createdAt'] ?? '',
    ];
}

function findUser(array $state, string $id): ?array
{
    foreach ($state['users'] as $user) if (($user['id'] ?? '') === $id) return $user;
    return null;
}

function makeToken(array &$state, string $userId): string
{
    $token = bin2hex(random_bytes(32));
    // Старые сессии этого пользователя не копим бесконечно.
    foreach ($state['sessions'] as $hash => $session) {
        if (($session['expires'] ?? 0) < time()) unset($state['sessions'][$hash]);
    }
    $state['sessions'][hash('sha256', $token)] = ['userId' => $userId, 'expires' => time() + TOKEN_TTL];
    return $token;
}

/* Токен из заголовков: Authorization на виртуальных хостингах Apache часто
 * не доходит до PHP, поэтому смотрим все места, где он может оказаться,
 * включая запасной X-Auth-Token (его клиент присылает всегда вместе). */
function bearerToken(): string
{
    $candidates = [
        (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''),
        (string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''),
        (string)($_SERVER['HTTP_X_AUTH_TOKEN'] ?? ''),
    ];
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                $lower = strtolower((string)$name);
                if ($lower === 'authorization' || $lower === 'x-auth-token') $candidates[] = (string)$value;
            }
        }
    }
    foreach ($candidates as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === '') continue;
        if (preg_match('/Bearer\s+(.+)/i', $candidate, $m)) return trim($m[1]);
        if (strpos($candidate, ' ') === false) return $candidate; // X-Auth-Token приходит без префикса
    }
    // Последний запасной канал — cookie сессии. Она не зависит от того,
    // пропустил ли Apache заголовки до PHP.
    return trim((string)($_COOKIE[SESSION_COOKIE] ?? ''));
}

function setSessionCookie(string $token, bool $clear = false): void
{
    if (headers_sent()) return;
    $expires = $clear ? time() - 3600 : time() + TOKEN_TTL;
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $parts = [
        SESSION_COOKIE . '=' . rawurlencode($clear ? '' : $token),
        'Expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT',
        'Max-Age=' . ($clear ? 0 : TOKEN_TTL),
        'Path=/',
        'HttpOnly',
        'SameSite=Lax',
    ];
    if ($secure) $parts[] = 'Secure';
    header('Set-Cookie: ' . implode('; ', $parts), false);
}

function authUser(array $state): ?array
{
    $token = bearerToken();
    if ($token === '') return null;
    $hash = hash('sha256', $token);
    $session = $state['sessions'][$hash] ?? null;
    if (!$session || ($session['expires'] ?? 0) < time()) return null;
    $user = findUser($state, (string)($session['userId'] ?? ''));
    if (!$user || !($user['active'] ?? true)) return null;
    return $user;
}

function requireUser(array $state): array
{
    $user = authUser($state);
    if (!$user) out(['ok' => false, 'error' => 'unauthorized', 'message' => 'Войдите, пожалуйста'], 401);
    return $user;
}

function requireOwner(array $state): array
{
    $user = requireUser($state);
    if (($user['role'] ?? '') !== 'owner') out(['ok' => false, 'error' => 'forbidden', 'message' => 'Это может только руководитель'], 403);
    return $user;
}

function cleanLogin(string $login): string
{
    return mb_strtolower(trim($login));
}

function validRole($role): bool
{
    return in_array($role, ROLES, true);
}

/* ------------------------- роли и денежные поля ------------------------- */

/* Убирает из сделки то, что роли видеть нельзя. */
function hideMoneyFromDeal(array $deal, string $role): array
{
    if ($role === 'installer') {
        $deal['amount'] = 0;
        $deal['payments'] = [];
        $deal['plan'] = [];
        $deal['expenses'] = [];
        if (isset($deal['items']) && is_array($deal['items'])) {
            foreach ($deal['items'] as &$item) if (is_array($item)) $item['price'] = 0;
            unset($item);
        }
    } elseif ($role === 'manager') {
        $deal['expenses'] = [];
    }
    return $deal;
}

/* Что отдаём пользователю: деньги фильтруются по роли прямо на сервере. */
function envelopeForRole($envelope, string $role)
{
    if (!is_array($envelope) || !isset($envelope['data']) || !is_array($envelope['data'])) return $envelope;
    if (isset($envelope['data']['settings']) && is_array($envelope['data']['settings'])) {
        // Учётки живут на сервере, в документе базы их отпечатков быть не должно.
        $envelope['data']['settings']['accounts'] = [];
    }
    if ($role !== 'owner' && isset($envelope['data']['deals']) && is_array($envelope['data']['deals'])) {
        foreach ($envelope['data']['deals'] as &$deal) {
            if (is_array($deal)) $deal = hideMoneyFromDeal($deal, $role);
        }
        unset($deal);
    }
    return $envelope;
}

/**
 * Что принимаем на хранение: чужие деньги записью не затираем.
 * Не-руководитель не меняет настройки фирмы; монтажник не трогает суммы,
 * оплаты, план и затраты; менеджер не трогает затраты.
 */
function envelopeForStorage(array $incoming, string $role, $stored): array
{
    if (isset($incoming['data']['settings']) && is_array($incoming['data']['settings'])) {
        $incoming['data']['settings']['accounts'] = [];
    }
    if (!is_array($stored) || !isset($stored['data']) || !is_array($stored['data'])) {
        // Первую запись делает тот, кто вошёл первым (руководитель после настройки).
        return envelopeForRole($incoming, 'owner');
    }
    if ($role !== 'owner' && isset($stored['data']['settings'])) {
        $incoming['data']['settings'] = $stored['data']['settings'];
    }
    if ($role === 'owner') return $incoming;
    if (!isset($incoming['data']['deals']) || !is_array($incoming['data']['deals'])) return $incoming;

    $storedDeals = [];
    foreach (($stored['data']['deals'] ?? []) as $deal) {
        if (is_array($deal) && isset($deal['id'])) $storedDeals[(string)$deal['id']] = $deal;
    }
    foreach ($incoming['data']['deals'] as &$deal) {
        if (!is_array($deal) || !isset($deal['id'])) continue;
        $old = $storedDeals[(string)$deal['id']] ?? null;
        if ($role === 'manager') {
            if ($old !== null && isset($old['expenses'])) $deal['expenses'] = $old['expenses'];
            else $deal['expenses'] = [];
        } elseif ($role === 'installer') {
            if ($old !== null) {
                foreach (['amount', 'payments', 'plan', 'expenses', 'items'] as $field) {
                    if (array_key_exists($field, $old)) $deal[$field] = $old[$field];
                }
            } else {
                $deal = hideMoneyFromDeal($deal, 'installer');
            }
        }
    }
    unset($deal);
    return $incoming;
}

/* -------------------------------- маршруты -------------------------------- */


/* --------------------------- Web Push (VAPID) --------------------------- */

function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): string
{
    $pad = strlen($data) % 4;
    if ($pad) $data .= str_repeat('=', 4 - $pad);
    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

function pushVapidPath(): string { return dataDir() . '/push-vapid.json'; }
function pushSubscriptionsPath(): string { return dataDir() . '/push-subscriptions.json'; }
function pushInboxPath(): string { return dataDir() . '/push-inbox.json'; }
function pushJobsPath(): string { return dataDir() . '/push-jobs.json'; }
function pushJobsLockPath(): string { return dataDir() . '/push-jobs.lock'; }
function pushCronTokenPath(): string { return dataDir() . '/push-cron-token'; }

function readJsonFile(string $path): array
{
    if (!is_file($path)) return [];
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return [];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function writeJsonFile(string $path, array $data): void
{
    $handle = fopen($path, 'c+');
    if ($handle === false) return;
    flock($handle, LOCK_EX);
    rewind($handle);
    ftruncate($handle, 0);
    fwrite($handle, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
}

function withPushJobs(callable $callback)
{
    $lock = fopen(pushJobsLockPath(), 'c+');
    if ($lock === false) out(['ok' => false, 'error' => 'storage', 'message' => 'Не удалось открыть очередь уведомлений'], 500);
    flock($lock, LOCK_EX);
    $jobs = readJsonFile(pushJobsPath());
    $result = $callback($jobs);
    $tmp = pushJobsPath() . '.tmp';
    $json = json_encode($jobs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($tmp, $json, LOCK_EX) === false || !rename($tmp, pushJobsPath())) {
        @unlink($tmp);
        flock($lock, LOCK_UN);
        fclose($lock);
        out(['ok' => false, 'error' => 'storage', 'message' => 'Не удалось сохранить очередь уведомлений'], 500);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $result;
}

function loadOrCreateVapid(): array
{
    $path = pushVapidPath();
    $data = readJsonFile($path);
    if (isset($data['publicKey'], $data['privatePem'])) return $data;
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if ($key === false) out(['ok' => false, 'error' => 'crypto', 'message' => 'Сервер не умеет создавать ключи push'], 500);
    openssl_pkey_export($key, $privatePem);
    $details = openssl_pkey_get_details($key);
    $x = $details['ec']['x'] ?? '';
    $y = $details['ec']['y'] ?? '';
    if ($x === '' || $y === '') out(['ok' => false, 'error' => 'crypto', 'message' => 'Не удалось прочитать ключ push'], 500);
    $data = ['publicKey' => base64UrlEncode("\x04" . $x . $y), 'privatePem' => $privatePem];
    writeJsonFile($path, $data);
    return $data;
}

function derToRawSignature(string $der): string
{
    $offset = 0;
    $len = strlen($der);
    if ($len < 2 || ord($der[$offset++]) !== 0x30) return '';
    $seqLen = ord($der[$offset++]);
    if ($seqLen & 0x80) {
        $n = $seqLen & 0x7f;
        $seqLen = 0;
        for ($i = 0; $i < $n && $offset < $len; $i++) $seqLen = ($seqLen << 8) | ord($der[$offset++]);
    }
    if ($offset >= $len || ord($der[$offset++]) !== 0x02) return '';
    $rLen = ord($der[$offset++]);
    if ($rLen & 0x80) {
        $n = $rLen & 0x7f;
        $rLen = 0;
        for ($i = 0; $i < $n && $offset < $len; $i++) $rLen = ($rLen << 8) | ord($der[$offset++]);
    }
    if ($offset + $rLen > $len) return '';
    $r = substr($der, $offset, $rLen);
    $offset += $rLen;
    if ($offset >= $len || ord($der[$offset++]) !== 0x02) return '';
    $sLen = ord($der[$offset++]);
    if ($sLen & 0x80) {
        $n = $sLen & 0x7f;
        $sLen = 0;
        for ($i = 0; $i < $n && $offset < $len; $i++) $sLen = ($sLen << 8) | ord($der[$offset++]);
    }
    if ($offset + $sLen > $len) return '';
    $s = substr($der, $offset, $sLen);
    $r = ltrim($r, "\x00");
    $s = ltrim($s, "\x00");
    $r = str_pad($r, 32, "\x00", STR_PAD_LEFT);
    $s = str_pad($s, 32, "\x00", STR_PAD_LEFT);
    return $r . $s;
}

function vapidJwt(string $audience, array $vapid): string
{
    $header = base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $payload = base64UrlEncode(json_encode(['aud' => $audience, 'exp' => time() + 43200, 'sub' => 'mailto:crm@example.com']));
    $unsigned = $header . '.' . $payload;
    $pkey = openssl_pkey_get_private($vapid['privatePem']);
    if ($pkey === false) return '';
    if (!openssl_sign($unsigned, $der, $pkey, OPENSSL_ALGO_SHA256)) return '';
    $raw = derToRawSignature($der);
    if (strlen($raw) !== 64) return '';
    // A compact JWT is header.payload.signature. Returning only the signature
    // produces a malformed token that push services reject as an invalid JWT.
    return $unsigned . '.' . base64UrlEncode($raw);
}

function sendWebPushEmpty(string $endpoint, array $vapid, ?array &$diagnostic = null): bool
{
    $diagnostic = ['stage' => 'endpoint', 'httpStatus' => 0, 'message' => ''];
    $parts = parse_url($endpoint);
    if (!is_array($parts) || empty($parts['host']) || !in_array(($parts['scheme'] ?? ''), ['https'], true)) {
        $diagnostic['message'] = 'Некорректный HTTPS endpoint push-подписки';
        return false;
    }
    $audience = $parts['scheme'] . '://' . $parts['host'];
    if (isset($parts['port'])) $audience .= ':' . $parts['port'];
    $diagnostic['stage'] = 'vapid';
    $jwt = vapidJwt($audience, $vapid);
    if ($jwt === '') {
        $diagnostic['message'] = 'Сервер не смог создать VAPID-подпись (проверьте PHP OpenSSL и сохранённый VAPID-ключ)';
        return false;
    }
    $headers = [
        'Authorization: vapid t=' . $jwt . ', k=' . $vapid['publicKey'],
        'TTL: 86400',
        'Urgency: normal',
    ];
    $diagnostic['stage'] = 'network';
    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);
        if ($ch === false) {
            $diagnostic['message'] = 'PHP cURL не смог создать запрос';
            return false;
        }
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 7);
        $response = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        $diagnostic['httpStatus'] = $code;
        $responseText = is_string($response) ? trim($response) : '';
        if ($code >= 200 && $code < 300) return true;
        if ($code === 0) {
            $diagnostic['message'] = $curlError !== '' ? 'Сбой исходящего соединения: ' . $curlError : 'Нет HTTP-ответа от push-провайдера';
        } else {
            $diagnostic['message'] = 'Push-провайдер вернул HTTP ' . $code . ($responseText !== '' ? ': ' . mb_substr($responseText, 0, 240) : '');
        }
        return false;
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", $headers) . "\r\n",
        'timeout' => 10,
        'ignore_errors' => true,
    ]]);
    $response = @file_get_contents($endpoint, false, $context);
    $statusLine = $http_response_header[0] ?? '';
    if (preg_match('/\s([0-9]{3})\s/', $statusLine, $match)) $diagnostic['httpStatus'] = (int)$match[1];
    $responseText = is_string($response) ? trim($response) : '';
    if ($diagnostic['httpStatus'] >= 200 && $diagnostic['httpStatus'] < 300) return true;
    $diagnostic['message'] = $diagnostic['httpStatus'] > 0
        ? 'Push-провайдер вернул HTTP ' . $diagnostic['httpStatus'] . ($responseText !== '' ? ': ' . mb_substr($responseText, 0, 240) : '')
        : 'PHP не смог подключиться к push-провайдеру: проверьте исходящий HTTPS и allow_url_fopen';
    return false;
}

$action = (string)($_GET['action'] ?? 'health');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($action === 'health') {
    $info = withState(function (array $state) {
        return [[
            'ok' => true,
            'version' => API_VERSION,
            'needsSetup' => count($state['users']) === 0,
            'users' => count($state['users']),
            'revision' => (int)($state['workspace']['revision'] ?? 0),
        ], false];
    });
    out($info);
}

if ($action === 'setup' && $method === 'POST') {
    $input = body();
    $name = trim((string)($input['name'] ?? ''));
    $login = cleanLogin((string)($input['login'] ?? ''));
    $password = (string)($input['password'] ?? '');
    if ($name === '' || $login === '' || mb_strlen($password) < 6) {
        out(['ok' => false, 'error' => 'invalid', 'message' => 'Имя, логин и пароль не короче 6 символов'], 422);
    }
    $result = withState(function (array &$state) use ($name, $login, $password) {
        if (count($state['users']) > 0) return [['error' => 'done'], false];
        $user = [
            'id' => 'usr-' . bin2hex(random_bytes(6)),
            'name' => $name,
            'login' => $login,
            'passHash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => 'owner',
            'active' => true,
            'createdAt' => gmdate('c'),
        ];
        $state['users'][] = $user;
        $token = makeToken($state, $user['id']);
        return [['user' => $user, 'token' => $token], true];
    });
    if (isset($result['error'])) out(['ok' => false, 'error' => 'setup_done', 'message' => 'Руководитель уже создан — войдите'], 409);
    setSessionCookie((string)$result['token']);
    out(['ok' => true, 'token' => $result['token'], 'user' => publicUser($result['user'])]);
}

if ($action === 'login' && $method === 'POST') {
    $input = body();
    $login = cleanLogin((string)($input['login'] ?? ''));
    $password = (string)($input['password'] ?? '');
    // Защита от подбора пароля: после нескольких неудач с одного адреса
    // вход по этому логину закрывается на паузу.
    $failKey = $login . '|' . (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $result = withState(function (array &$state) use ($login, $password, $failKey) {
        $now = time();
        // Старые записи о неудачах не копим.
        foreach ($state['loginFails'] as $key => $fail) {
            if (!is_array($fail) || $now - (int)($fail['last'] ?? 0) > 86400) unset($state['loginFails'][$key]);
        }
        $fail = $state['loginFails'][$failKey] ?? null;
        if (is_array($fail)
            && (int)($fail['count'] ?? 0) >= LOGIN_FAIL_LIMIT
            && $now - (int)($fail['last'] ?? 0) < LOGIN_FAIL_PAUSE) {
            return [['locked' => (int)($fail['last'] ?? $now) + LOGIN_FAIL_PAUSE - $now], false];
        }
        foreach ($state['users'] as $user) {
            if (($user['login'] ?? '') === $login && ($user['active'] ?? true)) {
                if (password_verify($password, (string)($user['passHash'] ?? ''))) {
                    unset($state['loginFails'][$failKey]);
                    $token = makeToken($state, $user['id']);
                    return [['user' => $user, 'token' => $token], true];
                }
                break;
            }
        }
        $count = is_array($fail) ? (int)($fail['count'] ?? 0) : 0;
        if (is_array($fail) && $now - (int)($fail['last'] ?? 0) >= LOGIN_FAIL_PAUSE) $count = 0;
        $state['loginFails'][$failKey] = ['count' => $count + 1, 'last' => $now];
        return [null, true];
    });
    if (is_array($result) && isset($result['locked'])) {
        $minutes = max(1, (int)ceil(((int)$result['locked']) / 60));
        out(['ok' => false, 'error' => 'locked', 'message' => "Слишком много попыток входа. Подождите {$minutes} мин. и попробуйте ещё раз"], 429);
    }
    if ($result === null) out(['ok' => false, 'error' => 'credentials', 'message' => 'Логин или пароль не подошли'], 401);
    setSessionCookie((string)$result['token']);
    out(['ok' => true, 'token' => $result['token'], 'user' => publicUser($result['user'])]);
}

if ($action === 'logout' && $method === 'POST') {
    $token = bearerToken();
    if ($token !== '') {
        $hash = hash('sha256', $token);
        withState(function (array &$state) use ($hash) {
            unset($state['sessions'][$hash]);
            return [true, true];
        });
    }
    setSessionCookie('', true);
    out(['ok' => true]);
}

if ($action === 'me') {
    $user = withState(function (array $state) {
        $me = authUser($state);
        return [$me ? publicUser($me) : null, false];
    });
    if ($user === null) out(['ok' => false, 'error' => 'unauthorized', 'message' => 'Войдите, пожалуйста'], 401);
    out(['ok' => true, 'user' => $user]);
}

/* ------------------------------ пользователи ------------------------------ */

if ($action === 'users' && $method === 'GET') {
    $users = withState(function (array $state) {
        requireOwner($state);
        return [array_map('publicUser', $state['users']), false];
    });
    out(['ok' => true, 'users' => $users]);
}

if ($action === 'user_create' && $method === 'POST') {
    $input = body();
    $name = trim((string)($input['name'] ?? ''));
    $login = cleanLogin((string)($input['login'] ?? ''));
    $password = (string)($input['password'] ?? '');
    $role = (string)($input['role'] ?? 'manager');
    if ($name === '' || $login === '' || mb_strlen($password) < 6 || !validRole($role)) {
        out(['ok' => false, 'error' => 'invalid', 'message' => 'Имя, логин, пароль от 6 символов и роль обязательны'], 422);
    }
    $result = withState(function (array &$state) use ($name, $login, $password, $role) {
        requireOwner($state);
        foreach ($state['users'] as $user) {
            if (($user['login'] ?? '') === $login) return ['taken', false];
        }
        $user = [
            'id' => 'usr-' . bin2hex(random_bytes(6)),
            'name' => $name,
            'login' => $login,
            'passHash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
            'active' => true,
            'createdAt' => gmdate('c'),
        ];
        $state['users'][] = $user;
        return [$user, true];
    });
    if ($result === 'taken') out(['ok' => false, 'error' => 'login_taken', 'message' => 'Такой логин уже занят'], 409);
    out(['ok' => true, 'user' => publicUser($result)]);
}

if ($action === 'user_update' && $method === 'POST') {
    $input = body();
    $id = (string)($input['id'] ?? '');
    $result = withState(function (array &$state) use ($input, $id) {
        $actor = requireOwner($state);
        foreach ($state['users'] as &$user) {
            if (($user['id'] ?? '') !== $id) continue;
            if (isset($input['name']) && trim((string)$input['name']) !== '') $user['name'] = trim((string)$input['name']);
            if (isset($input['role']) && validRole($input['role'])) {
                if (($user['role'] ?? '') === 'owner' && $input['role'] !== 'owner') {
                    $owners = count(array_filter($state['users'], fn($u) => ($u['role'] ?? '') === 'owner' && ($u['active'] ?? true)));
                    if ($owners <= 1) return ['last_owner', false];
                }
                $user['role'] = (string)$input['role'];
            }
            if (isset($input['active'])) {
                if (($actor['id'] ?? '') === $id && !$input['active']) return ['self', false];
                $user['active'] = (bool)$input['active'];
                if (!$user['active']) {
                    foreach ($state['sessions'] as $hash => $session) {
                        if (($session['userId'] ?? '') === $id) unset($state['sessions'][$hash]);
                    }
                }
            }
            if (isset($input['password']) && (string)$input['password'] !== '') {
                if (mb_strlen((string)$input['password']) < 6) return ['short', false];
                $user['passHash'] = password_hash((string)$input['password'], PASSWORD_DEFAULT);
            }
            return [$user, true];
        }
        unset($user);
        return [null, false];
    });
    if ($result === 'last_owner') out(['ok' => false, 'error' => 'last_owner', 'message' => 'Нельзя убрать последнего руководителя'], 422);
    if ($result === 'self') out(['ok' => false, 'error' => 'self', 'message' => 'Себя отключить нельзя'], 422);
    if ($result === 'short') out(['ok' => false, 'error' => 'invalid', 'message' => 'Пароль короче 6 символов'], 422);
    if ($result === null) out(['ok' => false, 'error' => 'not_found', 'message' => 'Пользователь не найден'], 404);
    out(['ok' => true, 'user' => publicUser($result)]);
}

if ($action === 'user_delete' && $method === 'POST') {
    $input = body();
    $id = (string)($input['id'] ?? '');
    $result = withState(function (array &$state) use ($id) {
        $actor = requireOwner($state);
        if (($actor['id'] ?? '') === $id) return ['self', false];
        $before = count($state['users']);
        $state['users'] = array_values(array_filter($state['users'], fn($u) => ($u['id'] ?? '') !== $id));
        if (count($state['users']) === $before) return [null, false];
        foreach ($state['sessions'] as $hash => $session) {
            if (($session['userId'] ?? '') === $id) unset($state['sessions'][$hash]);
        }
        return [true, true];
    });
    if ($result === 'self') out(['ok' => false, 'error' => 'self', 'message' => 'Себя удалить нельзя'], 422);
    if ($result === null) out(['ok' => false, 'error' => 'not_found', 'message' => 'Пользователь не найден'], 404);
    out(['ok' => true]);
}

/* --------------------------------- данные --------------------------------- */

if ($action === 'data' && $method === 'GET') {
    $known = isset($_GET['known_revision']) ? (int)$_GET['known_revision'] : 0;
    $result = withState(function (array $state) use ($known) {
        $user = requireUser($state);
        $workspace = $state['workspace'];
        $revision = (int)($workspace['revision'] ?? 0);
        if (empty($workspace['envelope'])) {
            return [['found' => false, 'revision' => 0, 'user' => publicUser($user)], false];
        }
        if ($known > 0 && $known === $revision) {
            return [[
                'found' => true, 'unchanged' => true, 'revision' => $revision,
                'updatedAt' => $workspace['updatedAt'] ?? '', 'device' => $workspace['device'] ?? '',
                'user' => publicUser($user),
            ], false];
        }
        return [[
            'found' => true, 'revision' => $revision,
            'envelope' => envelopeForRole($workspace['envelope'], (string)$user['role']),
            'updatedAt' => $workspace['updatedAt'] ?? '', 'device' => $workspace['device'] ?? '',
            'user' => publicUser($user),
        ], false];
    });
    out(array_merge(['ok' => true], $result));
}

if ($action === 'data' && $method === 'POST') {
    $input = body();
    $envelope = $input['envelope'] ?? null;
    $baseRevision = (int)($input['revision'] ?? 0);
    $device = mb_substr((string)($input['device'] ?? ''), 0, 80);
    if (!is_array($envelope) || !isset($envelope['data']) || !is_array($envelope['data'])) {
        out(['ok' => false, 'error' => 'invalid', 'message' => 'Нет данных для записи'], 422);
    }
    $result = withState(function (array &$state) use ($envelope, $baseRevision, $device) {
        $user = requireUser($state);
        $workspace = &$state['workspace'];
        $revision = (int)($workspace['revision'] ?? 0);
        if ($baseRevision !== $revision) {
            return [['conflict' => true, 'revision' => $revision], false];
        }
        $workspace['envelope'] = envelopeForStorage($envelope, (string)$user['role'], $workspace['envelope'] ?? null);
        $workspace['revision'] = $revision + 1;
        $workspace['updatedAt'] = gmdate('c');
        $workspace['device'] = $device;
        $versions = $workspace['versions'] ?? [];
        $versions[] = [
            'revision' => $workspace['revision'],
            'device' => $device,
            'savedAt' => $workspace['updatedAt'],
            'user' => $user['name'] ?? '',
            'envelope' => $workspace['envelope'],
        ];
        $workspace['versions'] = array_slice($versions, -12);
        return [['revision' => $workspace['revision']], true];
    });
    if (!empty($result['conflict'])) {
        out(['ok' => false, 'conflict' => true, 'revision' => $result['revision'], 'message' => 'На сервере уже есть более новая версия'], 409);
    }
    out(['ok' => true, 'revision' => $result['revision']]);
}

if ($action === 'versions' && $method === 'GET') {
    $versions = withState(function (array $state) {
        requireOwner($state);
        $list = [];
        foreach (($state['workspace']['versions'] ?? []) as $version) {
            $envelope = $version['envelope'] ?? null;
            $list[] = [
                'revision' => (int)($version['revision'] ?? 0),
                'device' => (string)($version['device'] ?? ''),
                'savedAt' => (string)($version['savedAt'] ?? ''),
                'user' => (string)($version['user'] ?? ''),
                'deals' => is_array($envelope) ? count($envelope['data']['deals'] ?? []) : 0,
                'clients' => is_array($envelope) ? count($envelope['data']['clients'] ?? []) : 0,
            ];
        }
        return [array_reverse($list), false];
    });
    out(['ok' => true, 'versions' => $versions]);
}

if ($action === 'version_restore' && $method === 'POST') {
    $input = body();
    $wanted = (int)($input['revision'] ?? 0);
    $result = withState(function (array &$state) use ($wanted) {
        requireOwner($state);
        foreach (($state['workspace']['versions'] ?? []) as $version) {
            if ((int)($version['revision'] ?? 0) === $wanted && isset($version['envelope'])) {
                $state['workspace']['envelope'] = $version['envelope'];
                $state['workspace']['revision'] = ((int)($state['workspace']['revision'] ?? 0)) + 1;
                $state['workspace']['updatedAt'] = gmdate('c');
                $state['workspace']['device'] = 'восстановлено';
                return [$state['workspace']['revision'], true];
            }
        }
        return [null, false];
    });
    if ($result === null) out(['ok' => false, 'error' => 'not_found', 'message' => 'Версия не найдена'], 404);
    out(['ok' => true, 'revision' => $result]);
}

/* -------------------------------- файлы -------------------------------- */

/* Сами файлы лежат на диске рядом с состоянием, в документ базы попадают
 * только описания: база не раздуется из-за фотографий монтажей. */
function filesDir(): string
{
    $dir = dataDir() . '/files';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}

function validFileId(string $id): bool
{
    return (bool)preg_match('/^[A-Za-z0-9_-]{1,80}$/', $id);
}

if ($action === 'files' && $method === 'GET') {
    $files = withState(function (array $state) {
        requireUser($state);
        return [$state['files'] ?? [], false];
    });
    out(['ok' => true, 'files' => $files]);
}

if ($action === 'file' && $method === 'GET') {
    $id = (string)($_GET['id'] ?? '');
    if (!validFileId($id)) out(['ok' => false, 'error' => 'invalid', 'message' => 'Неверный файл'], 422);
    $meta = withState(function (array $state) use ($id) {
        requireUser($state);
        return [$state['files'][$id] ?? null, false];
    });
    $path = filesDir() . '/' . $id . '.bin';
    if (!is_array($meta) || !is_file($path)) {
        out(['ok' => false, 'error' => 'not_found', 'message' => 'Файл не найден на сервере'], 404);
    }
    header('Content-Type: ' . ((string)($meta['mime'] ?? '') !== '' ? (string)$meta['mime'] : 'application/octet-stream'));
    header('Content-Length: ' . (string)filesize($path));
    header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode((string)($meta['name'] ?? $id)));
    readfile($path);
    exit;
}

if ($action === 'file_upload' && $method === 'POST') {
    $id = (string)($_SERVER['HTTP_X_FILE_ID'] ?? '');
    if (!validFileId($id)) out(['ok' => false, 'error' => 'invalid', 'message' => 'Неверный файл'], 422);
    $raw = file_get_contents('php://input');
    if ($raw === false) out(['ok' => false, 'error' => 'storage', 'message' => 'Не удалось прочитать файл'], 500);
    if (strlen($raw) > MAX_FILE) out(['ok' => false, 'error' => 'too_large', 'message' => 'Файл больше 10 МБ'], 413);
    $name = mb_substr(urldecode((string)($_SERVER['HTTP_X_FILE_NAME'] ?? $id)), 0, 200);
    $mime = mb_substr((string)($_SERVER['HTTP_X_FILE_MIME'] ?? 'application/octet-stream'), 0, 120);
    $ownerType = mb_substr((string)($_SERVER['HTTP_X_FILE_OWNER_TYPE'] ?? ''), 0, 20);
    $ownerId = mb_substr((string)($_SERVER['HTTP_X_FILE_OWNER'] ?? ''), 0, 80);
    // Сначала проверяем вход и кладём файл на диск, описание — в состояние.
    withState(function (array $state) {
        requireUser($state);
        return [true, false];
    });
    $path = filesDir() . '/' . $id . '.bin';
    $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $raw) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        out(['ok' => false, 'error' => 'storage', 'message' => 'Сервер не может сохранить файл'], 500);
    }
    $meta = withState(function (array &$state) use ($id, $name, $mime, $ownerType, $ownerId, $raw) {
        $user = requireUser($state);
        $meta = [
            'name' => $name,
            'mime' => $mime,
            'size' => strlen($raw),
            'ownerType' => $ownerType,
            'ownerId' => $ownerId,
            'by' => (string)($user['name'] ?? ''),
            'at' => gmdate('c'),
        ];
        $state['files'][$id] = $meta;
        return [$meta, true];
    });
    out(['ok' => true, 'file' => $meta]);
}

if ($action === 'file_delete' && $method === 'POST') {
    $input = body();
    $id = (string)($input['id'] ?? '');
    if (!validFileId($id)) out(['ok' => false, 'error' => 'invalid', 'message' => 'Неверный файл'], 422);
    withState(function (array &$state) use ($id) {
        requireUser($state);
        unset($state['files'][$id]);
        return [true, true];
    });
    @unlink(filesDir() . '/' . $id . '.bin');
    out(['ok' => true]);
}


/* --------------------------- Web Push endpoints --------------------------- */

if ($action === 'push_vapid' && $method === 'GET') {
    $vapid = loadOrCreateVapid();
    out(['ok' => true, 'publicKey' => $vapid['publicKey']]);
}

if ($action === 'push_subscribe' && $method === 'POST') {
    $state = withState(function (array $state) { return [$state, false]; });
    $user = requireUser($state);
    $input = body();
    $endpoint = trim((string)($input['endpoint'] ?? ''));
    $keys = is_array($input['keys'] ?? null) ? $input['keys'] : [];
    $p256dh = trim((string)($keys['p256dh'] ?? ''));
    $auth = trim((string)($keys['auth'] ?? ''));
    if ($endpoint === '' || $p256dh === '' || $auth === '') {
        out(['ok' => false, 'error' => 'bad_request', 'message' => 'Некорректная подписка'], 400);
    }
    $subs = readJsonFile(pushSubscriptionsPath());
    $subs = array_values(array_filter($subs, function ($item) use ($endpoint) {
        return ($item['endpoint'] ?? '') !== $endpoint;
    }));
    $subs[] = [
        'id' => bin2hex(random_bytes(8)),
        'userId' => $user['id'],
        'login' => $user['login'],
        'name' => $user['name'],
        'role' => $user['role'],
        'team' => trim((string)($input['team'] ?? '')),
        'endpoint' => $endpoint,
        'p256dh' => $p256dh,
        'auth' => $auth,
        'deviceName' => trim((string)($input['deviceName'] ?? '')),
        'createdAt' => date('c'),
    ];
    writeJsonFile(pushSubscriptionsPath(), $subs);
    out(['ok' => true]);
}

if ($action === 'push_unsubscribe' && $method === 'POST') {
    $state = withState(function (array $state) { return [$state, false]; });
    $user = requireUser($state);
    $input = body();
    $endpoint = trim((string)($input['endpoint'] ?? ''));
    $subs = readJsonFile(pushSubscriptionsPath());
    $subs = array_values(array_filter($subs, function ($item) use ($endpoint, $user) {
        return !(($item['endpoint'] ?? '') === $endpoint && ($item['userId'] ?? '') === $user['id']);
    }));
    writeJsonFile(pushSubscriptionsPath(), $subs);
    out(['ok' => true]);
}

if ($action === 'push_notify' && $method === 'POST') {
    $state = withState(function (array $state) { return [$state, false]; });
    $user = requireUser($state);
    $input = body();
    $targets = is_array($input['targets'] ?? null) ? $input['targets'] : [];
    $title = trim((string)($input['title'] ?? 'CRM'));
    $bodyText = trim((string)($input['body'] ?? ''));
    $dealId = trim((string)($input['dealId'] ?? ''));
    $tag = trim((string)($input['tag'] ?? 'crm'));
    $team = trim((string)($input['team'] ?? ''));
    $excludeEndpoint = trim((string)($input['excludeEndpoint'] ?? ''));
    $subs = readJsonFile(pushSubscriptionsPath());
    $inbox = readJsonFile(pushInboxPath());
    $vapid = loadOrCreateVapid();
    $sent = 0;
    foreach ($subs as $sub) {
        if (($sub['endpoint'] ?? '') === $excludeEndpoint) continue;
        $role = (string)($sub['role'] ?? '');
        $okTarget = false;
        foreach ($targets as $target) {
            if ($target === 'owners' && $role === 'owner') $okTarget = true;
            if ($target === 'managers' && $role === 'manager') $okTarget = true;
            if ($target === 'installers' && $role === 'installer') {
                if ($team === '' || stripos((string)($sub['team'] ?? ''), $team) !== false) $okTarget = true;
            }
        }
        if (!$okTarget) continue;
        $inbox[] = [
            'endpoint' => $sub['endpoint'],
            'title' => $title,
            'body' => $bodyText,
            'dealId' => $dealId,
            'tag' => $tag,
            'createdAt' => date('c'),
        ];
        if (sendWebPushEmpty((string)$sub['endpoint'], $vapid)) $sent++;
    }
    writeJsonFile(pushInboxPath(), $inbox);
    out(['ok' => true, 'sent' => $sent]);
}

if ($action === 'push_schedule' && $method === 'POST') {
    $state = withState(function (array $state) { return [$state, false]; });
    $user = requireUser($state);
    $input = body();
    $items = is_array($input['items'] ?? null) ? array_slice($input['items'], 0, 100) : [];
    $now = time();
    $normalized = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $id = trim((string)($item['id'] ?? ''));
        $at = strtotime((string)($item['notifyAt'] ?? ''));
        if ($id === '' || $at === false || $at <= $now || $at > $now + 90 * 86400) continue;
        $normalized[$user['id'] . '|' . $id] = [
            'id' => $id,
            'userId' => $user['id'],
            'notifyAt' => $at,
            'title' => mb_substr(trim((string)($item['title'] ?? 'Напоминание CRM')), 0, 140),
            'body' => mb_substr(trim((string)($item['body'] ?? '')), 0, 600),
            'dealId' => trim((string)($item['dealId'] ?? '')),
            'tag' => 'reminder-' . substr(hash('sha256', $user['id'] . '|' . $id), 0, 32),
            'sentEndpoints' => [],
        ];
    }
    $count = withPushJobs(function (&$jobs) use ($user, $normalized) {
        $kept = [];
        foreach ($jobs as $job) {
            if (($job['userId'] ?? '') !== $user['id']) $kept[] = $job;
        }
        foreach ($normalized as $newJob) $kept[] = $newJob;
        $jobs = $kept;
        return count($normalized);
    });
    out(['ok' => true, 'scheduled' => $count]);
}

if ($action === 'push_cron_token' && $method === 'POST') {
    $state = withState(function (array $state) { return [$state, false]; });
    requireOwner($state);
    $path = pushCronTokenPath();
    $input = body();
    $rotate = !empty($input['rotate']);
    $token = is_file($path) ? trim((string)@file_get_contents($path)) : '';
    if ($rotate || strlen($token) < 40) {
        $token = bin2hex(random_bytes(32));
        if (file_put_contents($path, $token, LOCK_EX) === false) out(['ok' => false, 'error' => 'storage', 'message' => 'Не удалось сохранить ключ планировщика'], 500);
        @chmod($path, 0600);
    }
    out(['ok' => true, 'token' => $token]);
}

if ($action === 'push_dispatch' && $method === 'POST') {
    $expected = is_file(pushCronTokenPath()) ? trim((string)@file_get_contents(pushCronTokenPath())) : '';
    $provided = trim((string)($_SERVER['HTTP_X_CRON_TOKEN'] ?? ''));
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        out(['ok' => false, 'error' => 'unauthorized'], 401);
    }
    $now = time();
    $subs = readJsonFile(pushSubscriptionsPath());
    $inbox = readJsonFile(pushInboxPath());
    $vapid = loadOrCreateVapid();
    $stats = withPushJobs(function (&$jobs) use ($now, $subs, &$inbox, $vapid) {
        $sent = 0;
        $due = 0;
        $kept = [];
        foreach ($jobs as $job) {
            if (!is_array($job) || !isset($job['userId'], $job['notifyAt'])) continue;
            if ((int)$job['notifyAt'] > $now) { $kept[] = $job; continue; }
            if ((int)$job['notifyAt'] < $now - 7 * 86400) continue;
            $due++;
            $targets = array_values(array_filter($subs, fn($sub) => ($sub['userId'] ?? '') === $job['userId']));
            if (!$targets) { $kept[] = $job; continue; }
            $sentEndpoints = is_array($job['sentEndpoints'] ?? null) ? $job['sentEndpoints'] : [];
            foreach ($targets as $sub) {
                $endpoint = (string)($sub['endpoint'] ?? '');
                if ($endpoint === '' || in_array($endpoint, $sentEndpoints, true)) continue;
                $inbox[] = [
                    'endpoint' => $endpoint,
                    'title' => $job['title'] ?? 'Напоминание CRM',
                    'body' => $job['body'] ?? '',
                    'dealId' => $job['dealId'] ?? '',
                    'tag' => $job['tag'] ?? 'crm-reminder',
                    'createdAt' => date('c'),
                ];
                writeJsonFile(pushInboxPath(), $inbox);
                if (sendWebPushEmpty($endpoint, $vapid)) {
                    $sentEndpoints[] = $endpoint;
                    $sent++;
                } else {
                    $inbox = array_values(array_filter($inbox, fn($item) => !(($item['endpoint'] ?? '') === $endpoint && ($item['tag'] ?? '') === ($job['tag'] ?? ''))));
                    writeJsonFile(pushInboxPath(), $inbox);
                }
            }
            $job['sentEndpoints'] = $sentEndpoints;
            $targetEndpoints = array_values(array_filter(array_map(fn($sub) => (string)($sub['endpoint'] ?? ''), $targets)));
            if (count(array_intersect($targetEndpoints, $sentEndpoints)) < count($targetEndpoints)) $kept[] = $job;
        }
        $jobs = $kept;
        return ['due' => $due, 'sent' => $sent];
    });
    out(['ok' => true] + $stats);
}

if ($action === 'push_test' && $method === 'POST') {
    $state = withState(function (array $state) { return [$state, false]; });
    $user = requireUser($state);
    $input = body();
    $endpoint = trim((string)($input['endpoint'] ?? ''));
    if ($endpoint === '') out(['ok' => false, 'error' => 'bad_request', 'message' => 'Не указано устройство'], 400);

    $subs = readJsonFile(pushSubscriptionsPath());
    $owned = false;
    foreach ($subs as $sub) {
        if (($sub['endpoint'] ?? '') === $endpoint && ($sub['userId'] ?? '') === $user['id']) {
            $owned = true;
            break;
        }
    }
    if (!$owned) out(['ok' => false, 'error' => 'subscription_not_found', 'message' => 'Подписка устройства не найдена. Включите push ещё раз.'], 404);

    $inbox = readJsonFile(pushInboxPath());
    $testTag = 'crm-push-test-' . bin2hex(random_bytes(4));
    $inbox[] = [
        'endpoint' => $endpoint,
        'title' => 'Проверка push CRM',
        'body' => 'Сервер доставил тестовое уведомление на это устройство.',
        'dealId' => '',
        'tag' => $testTag,
        'createdAt' => date('c'),
    ];
    writeJsonFile(pushInboxPath(), $inbox);
    $diagnostic = [];
    if (!sendWebPushEmpty($endpoint, loadOrCreateVapid(), $diagnostic)) {
        $inbox = array_values(array_filter($inbox, fn($item) => !(($item['endpoint'] ?? '') === $endpoint && ($item['tag'] ?? '') === $testTag)));
        writeJsonFile(pushInboxPath(), $inbox);
        $status = (int)($diagnostic['httpStatus'] ?? 0);
        $detail = trim((string)($diagnostic['message'] ?? ''));
        out([
            'ok' => false,
            'error' => 'push_delivery_failed',
            'message' => $detail !== '' ? $detail : 'Сервер не смог отправить сигнал push-провайдеру',
            'stage' => (string)($diagnostic['stage'] ?? 'unknown'),
            'providerStatus' => $status,
        ], 502);
    }
    out(['ok' => true]);
}

if ($action === 'push_inbox' && $method === 'GET') {
    $endpoint = trim((string)($_GET['endpoint'] ?? ''));
    if ($endpoint === '') out(['ok' => false, 'error' => 'bad_request', 'message' => 'Не указан endpoint'], 400);
    $inbox = readJsonFile(pushInboxPath());
    $items = array_values(array_filter($inbox, function ($item) use ($endpoint) {
        return ($item['endpoint'] ?? '') === $endpoint;
    }));
    $inbox = array_values(array_filter($inbox, function ($item) use ($endpoint) {
        return ($item['endpoint'] ?? '') !== $endpoint;
    }));
    writeJsonFile(pushInboxPath(), $inbox);
    out(['ok' => true, 'items' => $items]);
}

out(['ok' => false, 'error' => 'unknown_action', 'message' => 'Неизвестный запрос'], 404);
