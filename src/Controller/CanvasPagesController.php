<?php

declare(strict_types=1);

namespace Drupal\json_normaliser_for_astro\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\json_normaliser_for_astro\Service\CanvasPageNormaliser;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * HTTP JSON controller exposing normalised Drupal Canvas pages for Astro.
 *
 * Endpoints:
 * - `GET /api/astro/canvas-pages`
 *   Returns all published, view-accessible Canvas pages with pre-built
 *   component trees (`tree` / `childrenBySlot`) and resolved inputs.
 * - `GET /api/astro/canvas-pages/{canvas_page}`
 *   Returns a single published, view-accessible Canvas page by numeric ID.
 *
 * Both endpoints return a `CacheableJsonResponse` with full Drupal cache tags
 * and contexts so Page Cache, Dynamic Page Cache, Redis, and reverse proxies
 * can cache responses safely and invalidate them automatically on content edit.
 */
class CanvasPagesController extends ControllerBase {

  /**
   * Schema version advertised in every response's `meta.apiVersion` field.
   */
  public const string API_VERSION = '1.0';

  /**
   * Constructs a CanvasPagesController.
   *
   * @param \Drupal\json_normaliser_for_astro\Service\CanvasPageNormaliser $canvasPageNormaliser
   *   Service that loads and normalises Canvas pages.
   */
  public function __construct(
    protected CanvasPageNormaliser $canvasPageNormaliser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('json_normaliser_for_astro.canvas_page_normaliser'),
    );
  }

  /**
   * Returns all published Canvas pages normalised for Astro (`GET /api/astro/canvas-pages`).
   *
   * Response envelope:
   * ```json
   * {
   *   "data": [ { "id": "...", "internalId": 2, "title": "...", "slug": "...", "tree": [...] } ],
   *   "meta": { "count": 4, "apiVersion": "1.0", "entityType": "canvas_page" }
   * }
   * ```
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   Cacheable JSON response containing all published Canvas pages.
   */
  public function collection(): CacheableJsonResponse {
    $cacheability = new CacheableMetadata();
    $pages = $this->canvasPageNormaliser->getPublishedPages($cacheability);

    $payload = [
      'data' => $pages,
      'meta' => [
        'count' => count($pages),
        'apiVersion' => self::API_VERSION,
        'entityType' => CanvasPageNormaliser::CANVAS_PAGE_ENTITY_TYPE,
        'canvasAvailable' => $this->canvasPageNormaliser->isCanvasAvailable(),
      ],
    ];

    $response = new CacheableJsonResponse($payload, 200);
    // Attach collected cache tags (`canvas_page_list`, `canvas_page:*`, media
    // tags) and contexts (`url.site`, `user.permissions`) to the response.
    $response->addCacheableDependency($cacheability);

    return $response;
  }

  /**
   * Returns a single published Canvas page by ID (`GET /api/astro/canvas-pages/{canvas_page}`).
   *
   * @param int|string $canvas_page
   *   Numeric Drupal `canvas_page` ID from the route parameter.
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   Cacheable JSON response (200 with page payload, or 404 if unavailable).
   */
  public function single(int|string $canvas_page): CacheableJsonResponse {
    $cacheability = new CacheableMetadata();
    $page = $this->canvasPageNormaliser->getPublishedPageById((int) $canvas_page, $cacheability);

    if ($page === NULL) {
      $notFoundResponse = new CacheableJsonResponse([
        'error' => 'Canvas page not found or not publicly accessible.',
        'meta' => [
          'id' => (int) $canvas_page,
          'apiVersion' => self::API_VERSION,
        ],
      ], 404);
      $notFoundResponse->addCacheableDependency($cacheability);
      return $notFoundResponse;
    }

    $response = new CacheableJsonResponse([
      'data' => $page,
      'meta' => [
        'apiVersion' => self::API_VERSION,
        'entityType' => CanvasPageNormaliser::CANVAS_PAGE_ENTITY_TYPE,
      ],
    ], 200);
    $response->addCacheableDependency($cacheability);

    return $response;
  }

}
