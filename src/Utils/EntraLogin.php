<?php

namespace App\Utils;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use TheNetworg\OAuth2\Client\Provider\Azure;

final class EntraLogin
{
    private const PENDING = 'imagehub.entra.pending';
    private const ACCESS = 'imagehub.entra.access';

    public function __construct(
        private ParameterBagInterface $parameters,
        private ?ClientInterface $httpClient = null,
    ) {
    }

    // Only the decision lives in the session. A change of tenant, application or role requires a new login.
    private function accessPolicy(array $config): array
    {
        return [$config['tenant_id'], $config['client_id'], $config['role']];
    }

    public function allowed(Request $request): ?bool
    {
        $access = $request->getSession()->get(self::ACCESS);
        if (!$access || $access['expires'] <= time()
            || $access['policy'] !== $this->accessPolicy($this->parameters->get('entra'))) {
            return null;
        }

        return $access['allowed'];
    }

    private function provider(array $config): Azure
    {
        $url = rtrim($this->parameters->get('authentication_url'), '/');
        if (!str_starts_with($url, 'https://') || !preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $config['tenant_id'])
            || !$config['client_id'] || !$config['client_secret'] || !trim($config['role'])) {
            throw new \LogicException('Incomplete ImageHub Entra configuration.');
        }

        return new Azure([
            'tenant' => $config['tenant_id'],
            'clientId' => $config['client_id'],
            'clientSecret' => $config['client_secret'],
            'redirectUri' => $url . '/callback',
            'defaultEndPointVersion' => Azure::ENDPOINT_VERSION_2_0,
            'defaultAlgorithm' => 'RS256',
            'scopes' => ['openid'],
        ], [
            'httpClient' => $this->httpClient ?? new Client(['timeout' => 10, 'allow_redirects' => false]),
        ]);
    }

    public function start(Request $request): Response
    {
        $target = $request->getRequestUri();
        if (!str_starts_with($target, '/') || str_starts_with($target, '//') || str_contains($target, '\\')) {
            return new Response('Invalid return URL.', 400);
        }

        $provider = $this->provider($this->parameters->get('entra'));
        $nonce = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $url = $provider->getAuthorizationUrl([
            'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);

        // Several protected images can start a login at the same time.
        $session = $request->getSession();
        $pending = $session->get(self::PENDING, []);
        $pending[$provider->getState()] = [
            'nonce' => $nonce, 'verifier' => $verifier, 'target' => $target, 'expires' => time() + 600,
        ];
        $session->set(self::PENDING, array_slice($pending, -10, null, true));

        return new RedirectResponse($url);
    }

    public function callback(Request $request): Response
    {
        if (!$this->parameters->has('entra')) {
            return new Response('', 404);
        }

        $session = $request->getSession();
        $pending = $session->get(self::PENDING, []);
        $state = $request->query->get('state', '');
        $login = $pending[$state] ?? null;
        unset($pending[$state]);
        $session->set(self::PENDING, $pending);
        $denied = new Response('Access denied.', 403);
        $code = $request->query->get('code');
        if (!$login || $login['expires'] <= time() || !$code || $request->query->has('error')) {
            return $denied;
        }

        $config = $this->parameters->get('entra');
        $provider = $this->provider($config);
        $provider->setPkceCode($login['verifier']);
        try {
            // The provider checks the signature, issuer, audience and lifetime of signed ID tokens.
            $token = $provider->getAccessToken('authorization_code', ['code' => $code, 'scope' => 'openid']);
            $claims = $token->getIdTokenClaims();
        } catch (\Exception) {
            return $denied;
        }

        // The Azure library also supports unsigned v1 tokens. Only accept signed v2 tokens here.
        if (!preg_match('/^[\w-]+\.[\w-]+\.[\w-]+$/D', (string) $token->getIdToken())
            || ($claims['ver'] ?? null) !== '2.0'
            || ($claims['aud'] ?? null) !== $config['client_id']
            || strtolower($claims['tid'] ?? '') !== strtolower($config['tenant_id'])
            || empty($claims['sub']) || ($claims['exp'] ?? 0) <= time()
            || !hash_equals($login['nonce'], $claims['nonce'] ?? '')) {
            return $denied;
        }

        $allowed = in_array($config['role'], $claims['roles'] ?? [], true);
        $session->migrate(true);
        $session->set(self::ACCESS, [
            'policy' => $this->accessPolicy($config), 'expires' => $claims['exp'], 'allowed' => $allowed,
        ]);

        return $allowed ? new RedirectResponse($login['target']) : $denied;
    }
}
