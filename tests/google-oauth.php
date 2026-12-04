<?php

declare(strict_types=1);

/**
 * Novavix Academy — Google OAuth unit/flow tests.
 *
 * Everything runs locally against a generated RSA key and a fake HTTP
 * transport. No request ever reaches Google.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\GoogleIdToken;
use App\Services\GoogleOAuth;
use App\Services\GoogleAccount;
use App\Services\Auth;
use App\Core\Database;
use App\Controllers\GoogleAuthController;

$results = [];

function googleCheck(string $label, bool $passed, string $detail = ''): void
{
    global $results;

    $results[] = ['label' => $label, 'passed' => $passed, 'detail' => $detail];
}

function googleB64Url(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

/**
 * @return array{0: mixed, 1: array<string, string>}
 */
function googleKeyPair(): array
{
    $options = [
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ];

    // XAMPP on Windows ships openssl.cnf outside the default search path.
    foreach ([
        'C:/xampp/php/extras/openssl/openssl.cnf',
        'C:/xampp/apache/conf/openssl.cnf',
    ] as $candidate) {
        if (is_file($candidate)) {
            $options['config'] = $candidate;
            break;
        }
    }

    $key = openssl_pkey_new($options);

    if ($key === false) {
        throw new RuntimeException('Unable to generate RSA test key');
    }

    $details = openssl_pkey_get_details($key);
    if (!is_array($details) || !isset($details['rsa']['n'], $details['rsa']['e'])) {
        throw new RuntimeException('Unable to export RSA test key');
    }

    return [$key, [
        'kty' => 'RSA',
        'kid' => 'test-kid',
        'use' => 'sig',
        'alg' => 'RS256',
        'n'   => googleB64Url($details['rsa']['n']),
        'e'   => googleB64Url($details['rsa']['e']),
    ]];
}

/**
 * @param array<string, mixed> $claims
 * @param array<string, mixed> $header
 */
function googleSignToken($privateKey, array $claims, array $header = []): string
{
    $header = array_replace(['alg' => 'RS256', 'kid' => 'test-kid', 'typ' => 'JWT'], $header);
    $input = googleB64Url((string) json_encode($header)) . '.' . googleB64Url((string) json_encode($claims));

    if (!openssl_sign($input, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Unable to sign test token');
    }

    return $input . '.' . googleB64Url($signature);
}

/**
 * @return array<string, mixed>
 */
function googleClaims(string $nonce, string $clientId = 'test-client-id'): array
{
    $now = time();

    return [
        'iss'            => 'https://accounts.google.com',
        'aud'            => $clientId,
        'azp'            => $clientId,
        'sub'            => '104729384756102938475',
        'email'          => 'Student.One@Example.com',
        'email_verified' => true,
        'name'           => 'Student One',
        'given_name'     => 'Student',
        'family_name'    => 'One',
        'nonce'          => $nonce,
        'iat'            => $now,
        'exp'            => $now + 600,
    ];
}

function googleVerify(array $claims, $key, array $jwks, string $nonce, array $options = []): array
{
    $token = googleSignToken($key, $claims);

    return GoogleIdToken::verify($token, $jwks, 'test-client-id', $nonce, $options);
}

[$key, $jwk] = googleKeyPair();
$jwks = [$jwk];
$nonce = 'nonce-for-tests';
$claims = googleClaims($nonce);

$valid = googleVerify($claims, $key, $jwks, $nonce);
googleCheck(
    'A valid Google ID token is accepted',
    $valid['ok'] === true
        && $valid['identity']['subject'] === '104729384756102938475'
        && $valid['identity']['email'] === 'student.one@example.com',
    $valid['ok'] === true ? 'identity mapped' : 'reason: ' . $valid['reason']
);

$token = googleSignToken($key, $claims);
$parts = explode('.', $token);
$tampered = $parts[0] . '.' . googleB64Url((string) json_encode(array_replace($claims, ['sub' => '999']))) . '.' . $parts[2];
$badSignature = GoogleIdToken::verify($tampered, $jwks, 'test-client-id', $nonce);
googleCheck(
    'A tampered payload breaks the signature and is rejected',
    $badSignature['ok'] === false && $badSignature['reason'] === 'signature',
    $badSignature['ok'] ? 'accepted' : 'reason: ' . $badSignature['reason']
);

$unsigned = googleSignToken($key, $claims, ['alg' => 'none', 'kid' => 'test-kid']);
$wrongAlg = GoogleIdToken::verify($unsigned, $jwks, 'test-client-id', $nonce);
googleCheck(
    'Algorithms other than RS256 are rejected',
    $wrongAlg['ok'] === false && $wrongAlg['reason'] === 'unsupported_alg',
    $wrongAlg['ok'] ? 'accepted' : 'reason: ' . $wrongAlg['reason']
);

$wrongNonce = googleVerify(googleClaims('other-nonce'), $key, $jwks, $nonce);
googleCheck(
    'A wrong nonce is rejected',
    $wrongNonce['ok'] === false && $wrongNonce['reason'] === 'nonce',
    $wrongNonce['ok'] ? 'accepted' : 'reason: ' . $wrongNonce['reason']
);

$expiredClaims = googleClaims($nonce);
$expiredClaims['iat'] = time() - 3600;
$expiredClaims['exp'] = time() - 600;
$expired = googleVerify($expiredClaims, $key, $jwks, $nonce);
googleCheck(
    'An expired ID token is rejected',
    $expired['ok'] === false && $expired['reason'] === 'expired',
    $expired['ok'] ? 'accepted' : 'reason: ' . $expired['reason']
);

$wrongAudience = googleVerify(googleClaims($nonce, 'another-client'), $key, $jwks, $nonce);
googleCheck(
    'A token for another client is rejected',
    $wrongAudience['ok'] === false && $wrongAudience['reason'] === 'audience',
    $wrongAudience['ok'] ? 'accepted' : 'reason: ' . $wrongAudience['reason']
);

$wrongIssuerClaims = googleClaims($nonce);
$wrongIssuerClaims['iss'] = 'https://evil.example';
$wrongIssuer = googleVerify($wrongIssuerClaims, $key, $jwks, $nonce);
googleCheck(
    'A non-Google issuer is rejected',
    $wrongIssuer['ok'] === false && $wrongIssuer['reason'] === 'issuer',
    $wrongIssuer['ok'] ? 'accepted' : 'reason: ' . $wrongIssuer['reason']
);

$unverifiedClaims = googleClaims($nonce);
$unverifiedClaims['email_verified'] = false;
$unverified = googleVerify($unverifiedClaims, $key, $jwks, $nonce);
googleCheck(
    'An unverified Google email is rejected',
    $unverified['ok'] === false && $unverified['reason'] === 'email_unverified',
    $unverified['ok'] ? 'accepted' : 'reason: ' . $unverified['reason']
);

$missingSubjectClaims = googleClaims($nonce);
unset($missingSubjectClaims['sub']);
$missingSubject = googleVerify($missingSubjectClaims, $key, $jwks, $nonce);
googleCheck(
    'A token without a subject is rejected',
    $missingSubject['ok'] === false && $missingSubject['reason'] === 'subject_missing',
    $missingSubject['ok'] ? 'accepted' : 'reason: ' . $missingSubject['reason']
);

$unknownKeyClaims = googleClaims($nonce);
$unknownKeyToken = googleSignToken($key, $unknownKeyClaims, ['kid' => 'unknown-kid']);
$unknownKey = GoogleIdToken::verify($unknownKeyToken, $jwks, 'test-client-id', $nonce);
googleCheck(
    'A token signed by an unknown key id is rejected',
    $unknownKey['ok'] === false && $unknownKey['reason'] === 'key_not_found',
    $unknownKey['ok'] ? 'accepted' : 'reason: ' . $unknownKey['reason']
);

$oauthConfig = [
    'client_id'      => 'test-client-id',
    'client_secret'  => 'test-client-secret',
    'redirect_uri'   => 'https://novavix.test/ar/auth/google/callback',
    'auth_endpoint'  => 'https://google.test/auth',
    'token_endpoint' => 'https://google.test/token',
    'jwks_uri'       => 'https://google.test/certs',
    'state_ttl_minutes' => 15,
    'jwks_ttl_minutes'  => 360,
    'timeout_seconds'   => 5,
];

$cacheFile = NV_BASE_PATH . '/storage/temp/google_jwks_test_' . getmypid() . '.json';
if (is_file($cacheFile)) {
    unlink($cacheFile);
}

$idToken = '';
$httpCalls = 0;
$transport = static function (string $method, string $url, array $headers, ?string $body) use (&$httpCalls, &$idToken, $jwk): array {
    $httpCalls++;

    if (str_contains($url, '/token')) {
        return [
            'status' => 200,
            'body'   => (string) json_encode([
                'access_token' => 'fake-access-token',
                'id_token'     => $idToken,
                'token_type'   => 'Bearer',
                'expires_in'   => 3600,
            ]),
        ];
    }

    if (str_contains($url, '/certs')) {
        return ['status' => 200, 'body' => (string) json_encode(['keys' => [$jwk]])];
    }

    return ['status' => 404, 'body' => ''];
};

$oauth = new GoogleOAuth($transport, $oauthConfig, $cacheFile);
$start = $oauth->start('login', 'en', '/en/account');

$query = [];
if ($start['ok']) {
    parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $query);
}

googleCheck(
    'The authorization URL uses state, nonce and PKCE S256',
    $start['ok'] === true
        && isset($query['state'], $query['nonce'], $query['code_challenge'])
        && ($query['code_challenge_method'] ?? '') === 'S256'
        && ($query['scope'] ?? '') === 'openid email profile'
        && ($query['redirect_uri'] ?? '') === $oauthConfig['redirect_uri'],
    $start['ok'] ? 'state/nonce/challenge present' : 'reason: ' . $start['reason']
);

$wrongState = $oauth->consumeState('not-the-state');
googleCheck(
    'A callback with the wrong state is rejected',
    $wrongState['ok'] === false && $wrongState['reason'] === 'state',
    $wrongState['ok'] ? 'accepted' : 'reason: ' . $wrongState['reason']
);

// consumeState() removes the pending flow even on failure, so start again.
$start = $oauth->start('login', 'en', '/en/account');
parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $query);
$pendingNonce = (string) ($_SESSION['_oauth_google']['nonce'] ?? '');
$idToken = googleSignToken($key, googleClaims($pendingNonce));
$stateResult = $oauth->consumeState((string) ($query['state'] ?? ''));
$replay = $oauth->consumeState((string) ($query['state'] ?? ''));

googleCheck(
    'State is single-use and replay is rejected',
    $stateResult['ok'] === true && $replay['ok'] === false && $replay['reason'] === 'state',
    $stateResult['ok'] && !$replay['ok'] ? 'consumed once' : 'state mishandled'
);

$complete = $stateResult['ok'] ? $oauth->complete('fake-code', $stateResult['state']) : ['ok' => false, 'reason' => 'state'];
googleCheck(
    'A mocked code exchange produces a verified identity',
    $complete['ok'] === true
        && $complete['identity']['subject'] === '104729384756102938475'
        && $httpCalls >= 2
        && is_file($cacheFile),
    $complete['ok'] ? 'identity + JWKS cache' : 'reason: ' . $complete['reason']
);

$start = $oauth->start('login', 'en');
parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $query);
$stateResult = $oauth->consumeState((string) ($query['state'] ?? ''));
$failedExchange = new GoogleOAuth(
    static fn (string $method, string $url, array $headers, ?string $body): array => ['status' => 400, 'body' => '{"error":"invalid_grant"}'],
    $oauthConfig,
    $cacheFile
);
$exchangeResult = $failedExchange->complete('fake-code', $stateResult['state']);
googleCheck(
    'A failed token exchange returns a safe error',
    $exchangeResult['ok'] === false && $exchangeResult['reason'] === 'exchange',
    $exchangeResult['ok'] ? 'accepted' : 'reason: ' . $exchangeResult['reason']
);

$unconfigured = new GoogleOAuth(null, ['client_id' => '', 'client_secret' => ''], $cacheFile);
$notConfigured = $unconfigured->start('login', 'ar');
googleCheck(
    'Missing Google credentials disable the flow',
    $notConfigured['ok'] === false && $notConfigured['reason'] === 'config',
    $notConfigured['ok'] ? 'started' : 'reason: ' . $notConfigured['reason']
);

$linkWithoutUser = $oauth->start('link', 'ar');
googleCheck(
    'Linking requires an authenticated local user',
    $linkWithoutUser['ok'] === false && $linkWithoutUser['reason'] === 'config',
    $linkWithoutUser['ok'] ? 'started' : 'reason: ' . $linkWithoutUser['reason']
);

unset($_SESSION['_oauth_google']);
if (is_file($cacheFile)) {
    unlink($cacheFile);
}

// ---------------------------------------------------------------------------
// Account creation and linking (real database, mocked Google identity)
// ---------------------------------------------------------------------------

$suffix = (string) getmypid() . substr((string) time(), -4);
$emailPrefix = 'phase2.google.' . $suffix;

$identity = static fn (string $subject, string $email, string $first = 'Google', string $last = 'Student'): array => [
    'provider'       => 'google',
    'subject'        => $subject,
    'email'          => $email,
    'email_verified' => true,
    'name'           => $first . ' ' . $last,
    'given_name'     => $first,
    'family_name'    => $last,
];

$newUser = GoogleAccount::signIn($identity('sub-' . $suffix . '-one', $emailPrefix . '.one@example.invalid', 'Mona', 'Ali'));
$newUserRow = $newUser['ok']
    ? Database::fetch(
        'SELECT u.id, u.email, u.password_hash, r.name AS role_name
         FROM nv_users u JOIN nv_roles r ON r.id = u.role_id WHERE u.id = ?',
        [$newUser['user_id']]
    )
    : null;

googleCheck(
    'A new Google user gets a student account',
    $newUser['ok'] === true && $newUser['created'] === true
        && $newUserRow !== null
        && $newUserRow['role_name'] === 'student'
        && $newUserRow['email'] === $emailPrefix . '.one@example.invalid'
        && $newUserRow['password_hash'] !== '',
    $newUser['ok'] ? 'role: ' . (string) ($newUserRow['role_name'] ?? '?') : 'reason: ' . $newUser['reason']
);

$repeat = GoogleAccount::signIn($identity('sub-' . $suffix . '-one', $emailPrefix . '.one@example.invalid', 'Mona', 'Ali'));
$repeatCount = (int) Database::scalar('SELECT COUNT(*) FROM nv_users WHERE email = ?', [$emailPrefix . '.one@example.invalid']);

googleCheck(
    'A repeated Google subject resolves to the same account',
    $repeat['ok'] === true && $repeat['created'] === false
        && $repeat['user_id'] === $newUser['user_id']
        && $repeatCount === 1,
    $repeat['ok'] ? 'same user, no duplicate' : 'reason: ' . $repeat['reason']
);

$local = Auth::createUser([
    'first_name'            => 'Local',
    'last_name'             => 'Student',
    'email'                 => $emailPrefix . '.local@example.invalid',
    'password'              => 'TestPassw0rd!',
    'password_confirmation' => 'TestPassw0rd!',
], 'student');
$localId = (int) ($local['id'] ?? 0);

$emailExists = GoogleAccount::signIn($identity('sub-' . $suffix . '-local', $emailPrefix . '.local@example.invalid'));

googleCheck(
    'An existing local email is never auto-linked or duplicated',
    $local['ok'] === true
        && $emailExists['ok'] === false
        && $emailExists['reason'] === 'email_exists'
        && GoogleAccount::forUser($localId) === null
        && (int) Database::scalar('SELECT COUNT(*) FROM nv_users WHERE email = ?', [$emailPrefix . '.local@example.invalid']) === 1,
    $emailExists['ok'] ? 'auto-linked' : 'reason: ' . $emailExists['reason']
);

$link = GoogleAccount::link($localId, $identity('sub-' . $suffix . '-local-google', $emailPrefix . '.local.google@example.invalid'));
$linkedRow = GoogleAccount::forUser($localId);

googleCheck(
    'Google links after an authenticated local login',
    $link['ok'] === true && $link['already'] === false
        && $linkedRow !== null
        && $linkedRow['provider'] === 'google'
        && $linkedRow['provider_subject'] === 'sub-' . $suffix . '-local-google',
    $link['ok'] ? 'linked' : 'reason: ' . $link['reason']
);

$otherLocal = Auth::createUser([
    'first_name'            => 'Other',
    'last_name'             => 'Student',
    'email'                 => $emailPrefix . '.other@example.invalid',
    'password'              => 'TestPassw0rd!',
    'password_confirmation' => 'TestPassw0rd!',
], 'student');
$otherId = (int) ($otherLocal['id'] ?? 0);

$taken = GoogleAccount::link($otherId, $identity('sub-' . $suffix . '-local-google', $emailPrefix . '.local.google@example.invalid'));
$secondLink = GoogleAccount::link($localId, $identity('sub-' . $suffix . '-different', $emailPrefix . '.different@example.invalid'));

googleCheck(
    'A Google identity cannot be linked to two local users',
    $taken['ok'] === false && $taken['reason'] === 'identity_taken',
    $taken['ok'] ? 'linked to second user' : 'reason: ' . $taken['reason']
);
googleCheck(
    'One local user cannot hold two Google identities',
    $secondLink['ok'] === false && $secondLink['reason'] === 'already_linked',
    $secondLink['ok'] ? 'replaced link' : 'reason: ' . $secondLink['reason']
);

$wrongUnlink = GoogleAccount::unlink($localId, 'WrongPassw0rd!');
$unlink = GoogleAccount::unlink($localId, 'TestPassw0rd!');

googleCheck(
    'Unlinking requires the current password',
    $wrongUnlink['ok'] === false && $wrongUnlink['reason'] === 'password'
        && $unlink['ok'] === true
        && GoogleAccount::forUser($localId) === null,
    $wrongUnlink['ok'] ? 'accepted wrong password' : 'protected'
);

// Controller-level flow: the real callback handles a mocked Google response.
Auth::logout();
$controllerEmail = $emailPrefix . '.controller@example.invalid';
$controllerSecret = 'controller-secret-' . $suffix;
$controllerCode = 'controller-code-' . $suffix;
$controllerAccess = 'controller-access-' . $suffix;
$controllerIdToken = '';
$controllerTransport = static function (string $method, string $url, array $headers, ?string $body) use (&$controllerIdToken, $controllerAccess, $jwk): array {
    if (str_contains($url, '/token')) {
        return [
            'status' => 200,
            'body'   => (string) json_encode([
                'access_token' => $controllerAccess,
                'id_token'     => $controllerIdToken,
                'token_type'   => 'Bearer',
                'expires_in'   => 3600,
            ]),
        ];
    }

    if (str_contains($url, '/certs')) {
        return ['status' => 200, 'body' => (string) json_encode(['keys' => [$jwk]])];
    }

    return ['status' => 404, 'body' => ''];
};

$controllerConfig = array_replace($oauthConfig, ['client_secret' => $controllerSecret]);
$controllerOauth = new GoogleOAuth($controllerTransport, $controllerConfig, $cacheFile);
$start = $controllerOauth->start('login', 'en', '/en/account');
parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $query);
$pendingState = (string) ($query['state'] ?? '');
$pendingNonce = (string) ($_SESSION['_oauth_google']['nonce'] ?? '');
$controllerIdToken = googleSignToken($key, array_replace(googleClaims($pendingNonce), [
    'sub'         => 'sub-' . $suffix . '-controller',
    'email'       => $controllerEmail,
    'name'        => 'Controller Student',
    'given_name'  => 'Controller',
    'family_name' => 'Student',
]));

$logFile = NV_BASE_PATH . '/storage/logs/app-' . date('Y-m-d') . '.log';
$logOffset = is_file($logFile) ? (int) filesize($logFile) : 0;

$_GET = ['state' => $pendingState, 'code' => $controllerCode];
$callbackResponse = (new GoogleAuthController($controllerOauth))->callback();
$location = (string) ($callbackResponse->headers()['Location'] ?? '');
$controllerUser = Database::fetch(
    'SELECT u.id, u.email, r.name AS role_name FROM nv_users u JOIN nv_roles r ON r.id = u.role_id WHERE u.email = ?',
    [$controllerEmail]
);
$sessionUserId = (int) ($_SESSION['auth_user_id'] ?? 0);

googleCheck(
    'A mocked Google callback signs the new user in and redirects',
    $callbackResponse->status() === 302
        && str_ends_with($location, '/en/account')
        && $controllerUser !== null
        && $controllerUser['role_name'] === 'student'
        && $sessionUserId === (int) $controllerUser['id'],
    $controllerUser !== null ? '302 + session + student' : 'user not created'
);

$logChunk = is_file($logFile) ? (string) file_get_contents($logFile, false, null, $logOffset) : '';
$leaked = [];
foreach ([
    'authorization code' => $controllerCode,
    'access token'       => $controllerAccess,
    'client secret'      => $controllerSecret,
    'ID token'           => $controllerIdToken,
    'state'              => $pendingState,
    'nonce'              => $pendingNonce,
] as $label => $value) {
    if ($value !== '' && str_contains($logChunk, $value)) {
        $leaked[] = $label;
    }
}

googleCheck(
    'Google codes, tokens and secrets never reach the log',
    $leaked === [] && str_contains($logChunk, 'auth.google_login'),
    $leaked === [] ? 'log contains only the event and user id' : 'leaked: ' . implode(', ', $leaked)
);

// Controller-level linking: the session user must match the state user.
Auth::logout();
$linkEmail = $emailPrefix . '.controller-link@example.invalid';
$linkLocal = Auth::createUser([
    'first_name'            => 'Link',
    'last_name'             => 'Tester',
    'email'                 => $linkEmail,
    'password'              => 'TestPassw0rd!',
    'password_confirmation' => 'TestPassw0rd!',
], 'student');
$linkLocalId = (int) ($linkLocal['id'] ?? 0);
Auth::loginById($linkLocalId);

$linkOauth = new GoogleOAuth($controllerTransport, $controllerConfig, $cacheFile);
$start = $linkOauth->start('link', 'en', url('account'), $linkLocalId);
parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $query);
$pendingState = (string) ($query['state'] ?? '');
$pendingNonce = (string) ($_SESSION['_oauth_google']['nonce'] ?? '');
$controllerIdToken = googleSignToken($key, array_replace(googleClaims($pendingNonce), [
    'sub'         => 'sub-' . $suffix . '-controller-link',
    'email'       => $emailPrefix . '.controller.google@example.invalid',
    'name'        => 'Linked Google',
    'given_name'  => 'Linked',
    'family_name' => 'Google',
]));

$_GET = ['state' => $pendingState, 'code' => $controllerCode];
$linkResponse = (new GoogleAuthController($linkOauth))->callback();
$linkRow = GoogleAccount::forUser($linkLocalId);

googleCheck(
    'The authenticated account-linking callback attaches Google',
    $linkLocal['ok'] === true
        && $linkResponse->status() === 302
        && str_ends_with((string) ($linkResponse->headers()['Location'] ?? ''), '/en/account')
        && $linkRow !== null,
    ($linkRow !== null ? "linked through the controller" : ("status " . $linkResponse->status() . " loc " . ($linkResponse->headers()["Location"] ?? "") . " flash " . ($_SESSION["_flash"]["key"] ?? "none") . " auth " . var_export(App\Services\Auth::check(), true)))
);

Auth::logout();
$_GET = [];

// Clean every fixture created above (identities cascade with the users).
Database::execute('DELETE FROM nv_users WHERE email LIKE ?', [$emailPrefix . '%']);
Database::execute('DELETE FROM nv_rate_limits WHERE bucket = ?', ['google_register']);

$passed = 0;
foreach ($results as $row) {
    if ($row['passed']) {
        $passed++;
        echo '  [ok]   ' . $row['label'] . ($row['detail'] !== '' ? ' — ' . $row['detail'] : '') . PHP_EOL;
    } else {
        echo '  [FAIL] ' . $row['label'] . ($row['detail'] !== '' ? ' — ' . $row['detail'] : '') . PHP_EOL;
    }
}

echo PHP_EOL . $passed . '/' . count($results) . ' Google OAuth checks passed.' . PHP_EOL;
exit($passed === count($results) ? 0 : 1);
