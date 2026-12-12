<?php

declare(strict_types=1);

namespace DDD\Presentation\Api\Server\CloudDrive;

use DDD\Domain\Base\Repo\DB\Doctrine\EntityManagerFactory;
use DDD\Domain\CloudDrive\Services\Server\DriveTenantContextService;
use DDD\Presentation\Base\Controller\HttpController;
use DDD\Presentation\Base\Router\Routes\Get;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * L3: probes without a credential, outside `/api/drive`: `/healthz` = the process answers,
 * `/readyz` = the database is reachable (multi-tenant: the process may serve tenants, no database is asked). JSON with its status only.
 */
class DriveProbesController extends HttpController
{
    public const string SERVICE_NAME = 'clouddrive-server';

    #[Get('/healthz')]
    public function getHealth(): Response
    {
        return static::buildProbeResponse(Response::HTTP_OK);
    }

    #[Get('/readyz')]
    public function getReadiness(): Response
    {
        $driveTenantContextService = DriveTenantContextService::instance();
        if ($driveTenantContextService->isMultiTenantMode()) {
            // multi-tenant: no tenant's database and never the DEFAULT one; ready = the process may serve tenants
            // (configuration complete, tenant file loaded, at least one tenant served)
            return static::buildProbeResponse($driveTenantContextService->findMultiTenantConfigurationError() === null
                && $driveTenantContextService->getRegistry()->tenants->getElements() !== [] ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE);
        }
        try {
            EntityManagerFactory::getInstance()->getConnection()->fetchOne('SELECT 1');
            return static::buildProbeResponse(Response::HTTP_OK);
        } catch (Throwable) {
            return static::buildProbeResponse(Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    /**
     * `{"status":"ok","service":"clouddrive-server"}` as `application/json`: a probe can check the type and the body, so
     * a web server that hands out `index.php` as a file never passes for a healthy PHP.
     */
    protected static function buildProbeResponse(int $status): Response
    {
        $response = new JsonResponse(['status' => $status === Response::HTTP_OK ? 'ok' : 'unavailable', 'service' => self::SERVICE_NAME], $status);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
