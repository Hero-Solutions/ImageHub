<?php
// Run with php tests/authentication.php. Only synthetic sessions and mocked Microsoft responses are used.
use App\Controller\AuthCheckController;
use App\Controller\AuthenticationController;
use App\Utils\Authenticator;
use App\Utils\EntraLogin;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// Stand in for the existing ADFS session. Never initiate a real login.
class SimpleSAML_Auth_Simple
{
    public static array $groups = [];
    public function isAuthenticated(): bool { return self::$groups !== []; }
    public function getAttributes(): array { return ['group' => self::$groups]; }
    public function requireAuth(): void { throw new RuntimeException('Unexpected SAML login'); }
}

$base = 'https://images.invalid';
$image = $base . '/c/iiif/2/private@42/full/max/0/default.jpg';
$target = '/authenticate?url=' . rawurlencode($image);
$session = new Session(new MockArraySessionStorage());
$request = static function (string $path) use ($session, $base): Request {
    $request = Request::create($base . $path);
    $request->setSession($session);
    return $request;
};
$params = new ParameterBag([
    'authentication_url' => $base . '/authenticate',
    'cantaloupe_url' => $base . '/c/iiif/2/',
    'authentication_whitelist' => [],
    'adfs_requirements' => ['public' => true, 'key' => 'group', 'values' => ['Museum']],
]);
$routes = new RouteCollection();
$routes->add('authenticate', new Route('/authenticate'));
$http = new MockHandler();
$entra = new EntraLogin($params, new Client(['handler' => $http]));
$auth = new Authenticator($params, new UrlGenerator($routes, new RequestContext()), $entra);
$controller = new AuthenticationController();
$check = fn () => (new AuthCheckController())->authenticateAction($request('/authcheck'), $auth)->getStatusCode();
$login = fn (string $path) => $controller->authenticateAction($request($path), $auth, $params);
$callback = fn (string $state) => $controller->callback($request('/authenticate/callback?code=fixture&state=' . $state), $entra);

check($check() === 200 && $login($target)->getTargetUrl() === $image, 'Public access');
check(!$session->isStarted() && $callback('disabled')->getStatusCode() === 404, 'SSO disabled');
check($login('/authenticate?url=//other.invalid')->getStatusCode() === 400, 'External redirect');
$params->set('adfs_requirements', ['public' => false, 'key' => 'group', 'values' => ['Museum']]);
check($check() === 302, 'ADFS login needed');
SimpleSAML_Auth_Simple::$groups = ['Other'];
check($check() === 403, 'Wrong ADFS group');
$document = json_decode('{"service":{"@id":"https://images.invalid/authenticate"}}');
$manifest = $request('/iiif/2/example/manifest.json');
check($auth->checkDocument($manifest, $document)?->getStatusCode() === 403, 'Protected document');
check($auth->checkDocument($manifest, new stdClass()) === null, 'Public document');
$params->set('authentication_whitelist', [$manifest->getClientIp()]);
check($auth->checkDocument($manifest, $document) === null, 'Whitelisted import');
$params->set('authentication_whitelist', []);
SimpleSAML_Auth_Simple::$groups = ['Museum'];
check($check() === 200, 'Allowed ADFS group');

$tenant = '11111111-1111-4111-8111-111111111111';
$params->set('entra', [
    'tenant_id' => $tenant, 'client_id' => 'fixture', 'client_secret' => 'test-only', 'role' => 'ImageHub.Access',
]);
$params->set('adfs_requirements', ['public' => true]);
check($check() === 302 && count($http) === 0, 'Entra must take precedence, without contacting Microsoft on authcheck');
check($callback('unknown')->getStatusCode() === 403, 'Unknown state');
$issuer = 'https://login.microsoftonline.com/' . $tenant . '/v2.0';
$json = fn (array $data) => new Response(200, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
$discovery = $json([
    'issuer' => $issuer, 'authorization_endpoint' => $base . '/authorize',
    'token_endpoint' => $base . '/token', 'jwks_uri' => $base . '/keys',
]);
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$rsa = openssl_pkey_get_details($key)['rsa'];
$keys = $json(['keys' => [[
    'kid' => 'test', 'kty' => 'RSA', 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
]]]);

foreach (['wrong tenant', 'wrong issuer', 'wrong audience', 'wrong nonce', 'expired', 'unsigned', 'bad signature', 'wrong role', 'allowed'] as $case) {
    $session->clear();
    $http->append($discovery);
    parse_str(parse_url($login($target)->getTargetUrl(), PHP_URL_QUERY), $query);
    check($query['redirect_uri'] === $base . '/authenticate/callback' && $query['code_challenge_method'] === 'S256', 'Callback and PKCE');
    $claims = [
        'iss' => $issuer, 'aud' => 'fixture', 'tid' => $tenant, 'sub' => 'user', 'ver' => '2.0',
        'iat' => time(), 'nbf' => time() - 10, 'exp' => time() + 600,
        'nonce' => $query['nonce'], 'roles' => ['ImageHub.Access'],
    ];
    $claims = array_replace($claims, match ($case) {
        'wrong tenant' => ['tid' => 'other'],
        'wrong issuer' => ['iss' => 'https://other.invalid'],
        'wrong audience' => ['aud' => 'other'],
        'wrong nonce' => ['nonce' => 'wrong'],
        'expired' => ['exp' => time() - 600],
        'wrong role' => ['roles' => ['Other']],
        default => [],
    });
    $jwt = JWT::encode($claims, $key, 'RS256', 'test');
    if ($case === 'unsigned' || $case === 'bad signature') {
        $jwt = substr($jwt, 0, strrpos($jwt, '.') + 1) . ($case === 'unsigned' ? '' : 'AAAA');
    }
    $http->append($discovery, static function ($request) use ($query, $json, $jwt) {
        parse_str((string) $request->getBody(), $post);
        if (JWT::urlsafeB64Encode(hash('sha256', $post['code_verifier'], true)) !== $query['code_challenge']) {
            throw new Error('PKCE mismatch');
        }
        return $json(['access_token' => 'fixture', 'id_token' => $jwt, 'expires_in' => 600]);
    }, $keys);
    $response = $callback($query['state']);
    check($response->getStatusCode() === ($case === 'allowed' ? 302 : 403) && count($http) === 0, $case);
    check($check() === match ($case) { 'allowed' => 200, 'wrong role' => 403, default => 302 }, 'Delegate response for ' . $case);
    check($callback($query['state'])->getStatusCode() === 403, 'State replay');
}
check($response->getTargetUrl() === $target && $login($target)->getTargetUrl() === $image, 'Return to the requested image');
check($auth->checkDocument($manifest, $document) === null, 'Signed-in document access');
$params->set('entra', array_replace($params->get('entra'), ['role' => 'Different']));
check($check() === 302, 'Changed role invalidates the session');

echo "Public, ADFS, Entra and Cantaloupe authentication checks passed.\n";
