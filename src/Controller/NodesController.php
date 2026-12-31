<?php

declare(strict_types=1);

namespace Drupal\json_normaliser_for_astro\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\json_normaliser_for_astro\Service\NodeNormaliser;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * HTTP JSON controller exposing schema-driven Drupal Node endpoints for Astro.
 *
 * ZERO HARDCODED CONTENT TYPES:
 * Every Drupal node content type installed on the site automatically gets its
 * own normalised JSON endpoint without any site-specific PHP code:
 *
 * - `GET /api/astro/nodes`
 *   Discovery index listing every available content type, published count, and
 *   endpoint path (e.g. `/api/astro/nodes/article`, `/api/astro/nodes/page`).
 * - `GET /api/astro/nodes/{bundle}`
 *   Collection of all published, view-accessible nodes of `{bundle}` with
 *   schema-driven normalised `fields`. Supports `?sort=`, `?limit=`, `?offset=`.
 * - `GET /api/astro/nodes/{bundle}/{nid}`
 *   Single published, view-accessible node by bundle and numeric node ID.
 */
class NodesController extends ControllerBase {

  /**
   * Schema version advertised in every response's `meta.apiVersion` field.
   */
  public const string API_VERSION = '1.0';

  /**
   * Constructs a NodesController.
   *
   * @param \Drupal\json_normaliser_for_astro\Service\NodeNormaliser $nodeNormaliser
   *   Generic schema-driven node normaliser service.
   */
  public function __construct(
    protected NodeNormaliser $nodeNormaliser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('json_normaliser_for_astro.node_normaliser'),
    );
  }

  /**
   * Lists all available content types and their endpoint URLs (`GET /api/astro/nodes`).
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   Cacheable JSON discovery payload listing every permitted node bundle.
   */
  public function bundles(): CacheableJsonResponse {
    $cacheability = new CacheableMetadata();
    $bundles = $this->nodeNormaliser->getAvailableBundles($cacheability);

    $response = new CacheableJsonResponse([
      'data' => $bundles,
      'meta' => [
        'count' => count($bundles),
        'apiVersion' => self::API_VERSION,
        'entityType' => 'node_type',
      ],
    ], 200);
    $response->addCacheableDependency($cacheability);

    return $response;
  }

  /**
   * Returns all published nodes for any permitted content type (`GET /api/astro/nodes/{bundle}`).
   *
   * Supported query parameters:
   * - `sort`: `-created` (default), `created`, `-changed`, `changed`, `title`,
   *   `-title`, `nid`, `-nid`.
   * - `limit`: max number of nodes to return (default 500, max 1000).
   * - `offset`: zero-based pagination offset (default 0).
   *
   * @param string $bundle
   *   Content type machine name from the URL path.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   Current HTTP request (used to read optional sort/limit/offset params).
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   Cacheable JSON response (200 with normalised nodes, or 404 if bundle is
   *   unknown or excluded by `json_normaliser_for_astro.settings`).
   */
  public function collection(string $bundle, Request $request): CacheableJsonResponse {
    $cacheability = new CacheableMetadata();

    if (!$this->nodeNormaliser->isBundleAllowed($bundle, $cacheability)) {
      $notFound = new CacheableJsonResponse([
        'error' => sprintf('Content type "%s" does not exist or is not exposed.', $bundle),
        'meta' => [
          'bundle' => $bundle,
          'apiVersion' => self::API_VERSION,
        ],
      ], 404);
      $notFound->addCacheableDependency($cacheability);
      return $notFound;
    }

    $result = $this->nodeNormaliser->getPublishedNodes($bundle, $cacheability, [
      'sort' => $request->query->get('sort'),
      'limit' => $request->query->get('limit'),
      'offset' => $request->query->get('offset'),
    ]);

    $response = new CacheableJsonResponse([
      'data' => $result['nodes'],
      'meta' => [
        'bundle' => $bundle,
        'count' => count($result['nodes']),
        'total' => $result['total'],
        'limit' => $result['limit'],
        'offset' => $result['offset'],
        'sort' => $result['sort'],
        'apiVersion' => self::API_VERSION,
        'entityType' => 'node',
      ],
    ], 200);
    $response->addCacheableDependency($cacheability);

    return $response;
  }

  /**
   * Returns a single published node (`GET /api/astro/nodes/{bundle}/{nid}`).
   *
   * @param string $bundle
   *   Content type machine name from the URL path.
   * @param int|string $nid
   *   Numeric Drupal node ID from the URL path.
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   Cacheable JSON response (200 with node payload, or 404 if unavailable).
   */
  public function single(string $bundle, int|string $nid): CacheableJsonResponse {
    $cacheability = new CacheableMetadata();

    if (!$this->nodeNormaliser->isBundleAllowed($bundle, $cacheability)) {
      $notFound = new CacheableJsonResponse([
        'error' => sprintf('Content type "%s" does not exist or is not exposed.', $bundle),
        'meta' => [
          'bundle' => $bundle,
          'nid' => (int) $nid,
          'apiVersion' => self::API_VERSION,
        ],
      ], 404);
      $notFound->addCacheableDependency($cacheability);
      return $notFound;
    }

    $node = $this->nodeNormaliser->getPublishedNodeById($bundle, (int) $nid, $cacheability);

    if ($node === NULL) {
      $notFound = new CacheableJsonResponse([
        'error' => 'Node not found or not publicly accessible.',
        'meta' => [
          'bundle' => $bundle,
          'nid' => (int) $nid,
          'apiVersion' => self::API_VERSION,
        ],
      ], 404);
      $notFound->addCacheableDependency($cacheability);
      return $notFound;
    }

    $response = new CacheableJsonResponse([
      'data' => $node,
      'meta' => [
        'bundle' => $bundle,
        'apiVersion' => self::API_VERSION,
        'entityType' => 'node',
      ],
    ], 200);
    $response->addCacheableDependency($cacheability);

    return $response;
  }

}
