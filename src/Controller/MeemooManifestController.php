<?php

namespace App\Controller;

use App\Entity\IIIfManifest;
use App\Utils\Authenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class MeemooManifestController extends AbstractController
{
    private $parameterBag;
    private $entityManager;

    public function __construct(ParameterBagInterface $parameterBag, EntityManagerInterface $entityManager) {
        $this->parameterBag = $parameterBag;
        $this->entityManager = $entityManager;
    }

    #[Route(path: '/meemoo/iiif/{iiifVersion}/{manifestId}/manifest.json', name: 'meemoo_manifest', requirements: ['iiifVersion' => '2|3'])]
    public function manifestAction(Request $request, Authenticator $authenticator, $iiifVersion, $manifestId = '')
    {
        // Make sure the service URL name ends with a trailing slash
        $baseUrl = rtrim($this->parameterBag->get('meemoo')['service_url'], '/') . '/';

        if($request->getMethod() == 'HEAD') {
            $ids = $this->entityManager
                ->createQueryBuilder()
                ->select('m.id')
                ->from(IIIfManifest::class, 'm')
                ->where('m.id = :id')
                ->setParameter('id', $manifestId)
                ->getQuery()
                ->getResult();
            if(count($ids) > 0) {
                return new Response('', 200);
            } else {
                return new Response('', 404);
            }
        } else {
            $manifest = $this->entityManager->getRepository(IIIfManifest::class)->findOneBy(['id' => $manifestId]);
            if ($manifest == null) {
                return new Response('Sorry, the requested document does not exist.', 404);
            } else {
                $data = json_decode($manifest->getData());
                if (($iiifVersion === '2' || $this->parameterBag->has('entra')) && ($response = $authenticator->checkDocument($request, $data))) {
                    return $response;
                }

                $headers = array(
                    'Content-Type' => 'application/json',
                    'Access-Control-Allow-Origin' => '*'
                );
                return new Response(json_encode($data, JSON_PRETTY_PRINT + JSON_UNESCAPED_SLASHES + JSON_UNESCAPED_UNICODE), 200, $headers);
            }
        }
    }
}
