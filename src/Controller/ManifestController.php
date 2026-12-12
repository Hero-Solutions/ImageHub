<?php

namespace App\Controller;

use App\Entity\IIIfManifest;
use App\Entity\IIIfManifestV2;
use App\Utils\Authenticator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ManifestController extends AbstractController
{
    private $parameterBag;
    private $entityManager;

    public function __construct(ParameterBagInterface $parameterBag, EntityManagerInterface $entityManager) {
        $this->parameterBag = $parameterBag;
        $this->entityManager = $entityManager;
    }

    #[Route(path: '/iiif/{iiifVersion}/{manifestId}/manifest.json', name: 'manifest', requirements: ['iiifVersion' => '2|3'])]
    public function manifestAction(Request $request, Authenticator $authenticator, $iiifVersion, $manifestId = '')
    {
        // Make sure the service URL name ends with a trailing slash
        $baseUrl = rtrim($this->parameterBag->get('service_url'), '/') . '/';

        $class = $iiifVersion === '2' ? IIIfManifestV2::class : IIIfManifest::class;

        if($request->getMethod() == 'HEAD') {
            $ids = $this->entityManager
                ->createQueryBuilder()
                ->select('m.id')
                ->from($class, 'm')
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
            $manifest = $this->entityManager->getRepository($class)->findOneBy(['id' => $manifestId]);
            if ($manifest === null) {
                //Check if we want to return the matching IIIF 3 manifest instead
                if($iiifVersion === '2') {
                    $manifest = $this->entityManager->getRepository($class)->findOneBy(['id' => $manifestId]);
                    if($manifest === null) {
                        return new Response('Sorry, the requested document does not exist.', 404);
                    } else {
                        return new RedirectResponse($this->generateUrl('manifest', [ 'iiifVersion' => '3', 'manifestId' => $manifestId ]), 301);
                    }
                } else {
                    return new Response('Sorry, the requested document does not exist.', 404);
                }
            } else {
                $data = json_decode($manifest->getData());
                if ($response = $authenticator->checkDocument($request, $data)) {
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
