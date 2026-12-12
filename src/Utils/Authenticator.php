<?php

namespace App\Utils;

use SimpleSAML_Auth_Simple;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class Authenticator
{
    public function __construct(
        private ParameterBagInterface $parameters,
        private UrlGeneratorInterface $urls,
        private EntraLogin $entra,
    ) {
    }

    // Return null when access is granted. Cantaloupe only checks the session and handles the login redirect itself.
    public function check(Request $request, bool $interactive = true): ?Response
    {
        if ($this->parameters->has('entra')) {
            $allowed = $this->entra->allowed($request);
            if ($allowed === null) {
                return $interactive
                    ? $this->entra->start($request)
                    : new RedirectResponse($this->parameters->get('authentication_url'));
            }
        } else {
            $requirements = $this->parameters->get('adfs_requirements');
            if ($requirements['public']) {
                return null;
            }

            $auth = new SimpleSAML_Auth_Simple('default-sp');
            if (!$auth->isAuthenticated()) {
                if (!$interactive) {
                    return new RedirectResponse($this->urls->generate('authenticate', [], UrlGeneratorInterface::ABSOLUTE_URL));
                }
                $auth->requireAuth();
            }
            $groups = $auth->isAuthenticated() ? ($auth->getAttributes()[$requirements['key']] ?? []) : [];
            $allowed = (bool) array_intersect($groups, $requirements['values'] ?? []);
        }

        return $allowed ? null : new Response('Sorry, you are not allowed to access this document.', 403);
    }

    public function checkDocument(Request $request, mixed $document): ?Response
    {
        if (in_array($request->getClientIp(), $this->parameters->get('authentication_whitelist'), true)) {
            return null;
        }

        $service = $document->service->{'@id'} ?? '';
        return str_contains($service, 'auth') ? $this->check($request) : null;
    }
}
