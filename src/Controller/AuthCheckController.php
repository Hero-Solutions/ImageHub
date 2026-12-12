<?php

namespace App\Controller;

use App\Utils\Authenticator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AuthCheckController
{
    #[Route('/authcheck', name: 'authcheck')]
    public function authenticateAction(Request $request, Authenticator $authenticator): Response
    {
        $response = $authenticator->check($request, false) ?? new Response();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
