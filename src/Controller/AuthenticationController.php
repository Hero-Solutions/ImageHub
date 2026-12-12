<?php

namespace App\Controller;

use App\Utils\Authenticator;
use App\Utils\EntraLogin;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AuthenticationController
{
    #[Route('/authenticate', name: 'authenticate')]
    public function authenticateAction(Request $request, Authenticator $authenticator, ParameterBagInterface $parameters): Response
    {
        $url = $request->query->get('url', '');
        if ($url !== '') {
            // Only return to this site or the configured image service after signing in.
            $localPath = str_starts_with($url, '/') && !str_starts_with($url, '//');
            $localUrl = str_starts_with($url, $request->getSchemeAndHttpHost() . '/');
            $images = rtrim($parameters->get('cantaloupe_url'), '/');
            $imageUrl = $images !== '' && str_starts_with($url, $images . '/');
            if (preg_match('/[\\\\\x00-\x20]/', $url) || !($localPath || $localUrl || $imageUrl)) {
                return new Response('Invalid return URL.', 400);
            }
        }

        if ($response = $authenticator->check($request)) {
            return $response;
        }

        return $url === '' ? new Response('Authentication successful.') : new RedirectResponse($url);
    }

    #[Route('/authenticate/callback', name: 'entra_callback', methods: ['GET'])]
    public function callback(Request $request, EntraLogin $entra): Response
    {
        return $entra->callback($request);
    }
}
