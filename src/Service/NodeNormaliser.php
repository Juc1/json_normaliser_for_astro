<?php

declare(strict_types=1);

namespace Drupal\json_normaliser_for_astro\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\path_alias\AliasManagerInterface;

/**
 * Generic, schema-driven Drupal Node normaliser for decoupled Astro frontends.
 *
 * ZERO HARDCODED CONTENT TYPES:
 * Dynamically discovers every Drupal `node_type` bundle installed on the site
 * and exposes each permitted bundle via `/api/astro/nodes/{bundle}` and
 * `/api/astro/nodes/{bundle}/{nid}` — plus a discovery index at
 * `/api/astro/nodes`.
 *
 * Works out of the box on ANY Drupal 10/11 site:
 * - Queries only published (`status = 1`), view-accessible nodes.
 * - Resolves Pathauto / custom URL aliases into clean `slug` and `pathAlias`.
 * - Formats `created` / `changed` as ISO 8601 + a human-readable `formattedDate`.
 * - Delegates all bundle fields to `FieldNormaliser` (images, files, media,
 *   taxonomy terms, WYSIWYG HTML, links, lists, dates, booleans, numbers, etc.).
 * - Invokes `hook_json_normaliser_for_astro_node_alter()` so individual sites
 *   can optionally extend or reshape payloads without editing this module.
 */
class NodeNormaliser {

  /**
   * Allowed `?sort=` query values mapped to `[fieldName, direction]`.
   *
   * Strictly allowlisted to prevent arbitrary SQL/field-probing via query params.
   */
  protected const array ALLOWED_SORTS = [
    '-created' => ['created', 'DESC'],
    'created' => ['created', 'ASC'],
    '-changed' => ['changed', 'DESC'],
    'changed' => ['changed', 'ASC'],
    'title' => ['title', 'ASC'],
    '-title' => ['title', 'DESC'],
    'nid' => ['nid', 'ASC'],
    '-nid' => ['nid', 'DESC'],
  ];

  /**
   * Hard upper bound on `?limit=` to guard against accidental huge queries.
   */
  public const int MAX_LIMIT = 1000;

  /**
   * Constructs a NodeNormaliser service.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Entity type manager used to load `node_type` and `node` entities.
   * @param \Drupal\path_alias\AliasManagerInterface $aliasManager
   *   Path alias manager used to look up clean URL aliases for nodes.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Config factory reading `json_normaliser_for_astro.settings`.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   Module handler used to invoke optional site-specific alter hooks.
   * @param \Drupal\json_normaliser_for_astro\Service\FieldNormaliser $fieldNormaliser
   *   Schema-driven field normaliser service.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AliasManagerInterface $aliasManager,
    protected ConfigFactoryInterface $configFactory,
    protected ModuleHandlerInterface $moduleHandler,
    protected FieldNormaliser $fieldNormaliser,
  ) {}

  /**
   * Checks whether the Drupal core `node` entity type is installed.
   *
   * @return bool
   *   TRUE if `node` and `node_type` definitions exist.
   */
  public function isNodeModuleAvailable(): bool {
    return $this->entityTypeManager->hasDefinition('node')
      && $this->entityTypeManager->hasDefinition('node_type');
  }

  /**
   * Checks whether a given node bundle exists AND is allowed by module config.
   *
   * @param string $bundle
   *   Content type machine name (e.g. `article`, `animation`, `portfolio`).
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector updated with config & node_type dependencies.
   *
   * @return bool
   *   TRUE if the bundle exists and may be served publicly, FALSE otherwise.
   */
  public function isBundleAllowed(string $bundle, CacheableMetadata $cacheability): bool {
    if (!$this->isNodeModuleAvailable()) {
      return FALSE;
    }

    $config = $this->configFactory->get('json_normaliser_for_astro.settings');
    $cacheability->addCacheableDependency($config);

    // Confirm the bundle actually exists as a Drupal NodeType config entity.
    $nodeType = $this->entityTypeManager->getStorage('node_type')->load($bundle);
    if (!$nodeType instanceof NodeTypeInterface) {
      return FALSE;
    }
    $cacheability->addCacheableDependency($nodeType);

    $excluded = (array) ($config->get('excluded_bundles') ?? []);
    if (in_array($bundle, $excluded, TRUE)) {
      return FALSE;
    }

    // Empty `exposed_bundles` means "allow all non-excluded content types".
    $exposed = (array) ($config->get('exposed_bundles') ?? []);
    if (!empty($exposed) && !in_array($bundle, $exposed, TRUE)) {
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Discovers all permitted Drupal node content types and their endpoint URLs.
   *
   * Powers `GET /api/astro/nodes` so any decoupled Astro app (or developer) can
   * dynamically inspect every content type available on a Drupal backend without
   * hardcoding bundle lists.
   *
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector.
   *
   * @return array<int, array<string, mixed>>
   *   List of content type descriptors with bundle ID, label, count, and endpoint.
   */
  public function getAvailableBundles(CacheableMetadata $cacheability): array {
    $cacheability->addCacheContexts(['url.site', 'user.permissions']);

    if (!$this->isNodeModuleAvailable()) {
      return [];
    }

    $config = $this->configFactory->get('json_normaliser_for_astro.settings');
    $cacheability->addCacheableDependency($config);

    $nodeTypeDefinition = $this->entityTypeManager->getDefinition('node_type');
    $cacheability->addCacheTags($nodeTypeDefinition->getListCacheTags());

    $nodeDefinition = $this->entityTypeManager->getDefinition('node');
    $cacheability->addCacheTags($nodeDefinition->getListCacheTags());

    $nodeTypes = $this->entityTypeManager->getStorage('node_type')->loadMultiple();
    $nodeStorage = $this->entityTypeManager->getStorage('node');
    $bundles = [];

    // Sort alphabetically by bundle machine name for deterministic JSON output.
    ksort($nodeTypes);

    foreach ($nodeTypes as $bundle => $nodeType) {
      if (!$nodeType instanceof NodeTypeInterface) {
        continue;
      }
      if (!$this->isBundleAllowed($bundle, $cacheability)) {
        continue;
      }

      // Count published, view-accessible nodes of this content type.
      $count = (int) $nodeStorage->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', $bundle)
        ->condition('status', NodeInterface::PUBLISHED)
        ->count()
        ->execute();

      $bundles[] = [
        'bundle' => $bundle,
        'label' => (string) $nodeType->label(),
        'description' => (string) ($nodeType->getDescription() ?? ''),
        'publishedCount' => $count,
        'endpoint' => '/api/astro/nodes/' . $bundle,
      ];
    }

    return $bundles;
  }

  /**
   * Loads and normalises published, view-accessible nodes for a given bundle.
   *
   * @param string $bundle
   *   Node bundle machine name (e.g. `article`, `page`, `portfolio`).
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector updated with bundle list tags, entity tags,
   *   field access metadata, and query argument contexts.
   * @param array<string, mixed> $options
   *   Optional query options:
   *   - `sort` (string): one of `ALLOWED_SORTS` (default `-created`).
   *   - `limit` (int|null): max items to return (default from config: 500).
   *   - `offset` (int): pagination offset (default `0`).
   *
   * @return array{nodes: array<int, array<string, mixed>>, total: int, limit: int, offset: int, sort: string}
   *   Normalised nodes plus pagination metadata.
   */
  public function getPublishedNodes(
    string $bundle,
    CacheableMetadata $cacheability,
    array $options = [],
  ): array {
    $cacheability->addCacheContexts([
      'url.site',
      'user.permissions',
      'url.query_args:sort',
      'url.query_args:limit',
      'url.query_args:offset',
    ]);

    $config = $this->configFactory->get('json_normaliser_for_astro.settings');
    $cacheability->addCacheableDependency($config);

    // Add bundle-specific node list cache tag (`node_list:{bundle}`) so saving
    // an Article only invalidates `/api/astro/nodes/article`, not `/portfolio`!
    $cacheability->addCacheTags(['node_list:' . $bundle]);

    // Sanitise sort, limit, and offset query parameters.
    $sortKey = is_string($options['sort'] ?? NULL) && isset(self::ALLOWED_SORTS[$options['sort']])
      ? $options['sort']
      : '-created';
    [$sortField, $sortDirection] = self::ALLOWED_SORTS[$sortKey];

    $defaultLimit = (int) ($config->get('default_limit') ?? 500);
    $requestedLimit = isset($options['limit']) && is_numeric($options['limit'])
      ? (int) $options['limit']
      : $defaultLimit;
    $limit = max(1, min(self::MAX_LIMIT, $requestedLimit));

    $offset = isset($options['offset']) && is_numeric($options['offset'])
      ? max(0, (int) $options['offset'])
      : 0;

    $storage = $this->entityTypeManager->getStorage('node');

    // Total count of published, accessible nodes in this bundle (for pagination).
    $total = (int) $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', $bundle)
      ->condition('status', NodeInterface::PUBLISHED)
      ->count()
      ->execute();

    if ($total === 0) {
      return [
        'nodes' => [],
        'total' => 0,
        'limit' => $limit,
        'offset' => $offset,
        'sort' => $sortKey,
      ];
    }

    // Load the requested slice with deterministic secondary sort on `nid`.
    $nids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', $bundle)
      ->condition('status', NodeInterface::PUBLISHED)
      ->sort($sortField, $sortDirection)
      ->sort('nid', 'DESC')
      ->range($offset, $limit)
      ->execute();

    if (empty($nids)) {
      return [
        'nodes' => [],
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'sort' => $sortKey,
      ];
    }

    $entities = $storage->loadMultiple($nids);
    $nodes = [];

    foreach ($entities as $entity) {
      if (!$entity instanceof NodeInterface) {
        continue;
      }

      // Enforce per-node view access and bubble its cacheability metadata.
      $accessResult = $entity->access('view', NULL, TRUE);
      $cacheability->addCacheableDependency($accessResult);

      if (!$accessResult->isAllowed() || !$entity->isPublished()) {
        continue;
      }

      $nodes[] = $this->normaliseNode($entity, $cacheability);
    }

    return [
      'nodes' => $nodes,
      'total' => $total,
      'limit' => $limit,
      'offset' => $offset,
      'sort' => $sortKey,
    ];
  }

  /**
   * Loads and normalises a single published, view-accessible node by bundle + NID.
   *
   * @param string $bundle
   *   Expected node bundle machine name.
   * @param int $nid
   *   Numeric Drupal node ID.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector.
   *
   * @return array<string, mixed>|null
   *   Normalised node payload, or NULL if missing, wrong bundle, unpublished, or denied.
   */
  public function getPublishedNodeById(
    string $bundle,
    int $nid,
    CacheableMetadata $cacheability,
  ): ?array {
    $cacheability->addCacheContexts(['url.site', 'user.permissions']);

    $entity = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$entity instanceof NodeInterface) {
      return NULL;
    }

    $cacheability->addCacheableDependency($entity);

    // Ensure the requested node actually belongs to `{bundle}` in the URL.
    if ($entity->bundle() !== $bundle) {
      return NULL;
    }

    $accessResult = $entity->access('view', NULL, TRUE);
    $cacheability->addCacheableDependency($accessResult);

    if (!$accessResult->isAllowed() || !$entity->isPublished()) {
      return NULL;
    }

    return $this->normaliseNode($entity, $cacheability);
  }

  /**
   * Normalises a single Drupal Node entity into a universal Astro JSON object.
   *
   * Output contract (works identically for ANY Drupal content type):
   * - `id` (string): Entity UUID.
   * - `nid` (int): Numeric Drupal node ID.
   * - `bundle` (string): Content type machine name (e.g. `article`).
   * - `title` (string): Node title.
   * - `slug` (string): Clean route slug (Pathauto alias without leading/trailing
   *   slashes, or title-based fallback slug if no alias exists).
   * - `pathAlias` (string): Drupal path alias with leading slash (e.g. `/blog/my-post`).
   * - `langcode` (string): Entity language code (e.g. `en`).
   * - `created` (string): ISO 8601 creation timestamp.
   * - `changed` (string): ISO 8601 last-updated timestamp.
   * - `formattedDate` (string): Human-readable creation date (e.g. `November 15, 2026`).
   * - `fields` (object): All bundle-specific fields normalised by `FieldNormaliser`.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The loaded Node entity.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector.
   *
   * @return array<string, mixed>
   *   Normalised node array.
   */
  public function normaliseNode(
    NodeInterface $node,
    CacheableMetadata $cacheability,
  ): array {
    $cacheability->addCacheableDependency($node);

    $config = $this->configFactory->get('json_normaliser_for_astro.settings');
    $dateFormat = (string) ($config->get('date_format') ?: 'F j, Y');

    $uuid = (string) $node->uuid();
    $nid = (int) $node->id();
    $bundle = (string) $node->bundle();
    $title = (string) ($node->label() ?? 'Untitled');
    $langcode = (string) $node->language()->getId();

    // Resolve Pathauto / custom URL alias for `/node/{nid}`.
    $internalPath = '/node/' . $nid;
    $resolvedAlias = $this->aliasManager->getAliasByPath($internalPath, $langcode);
    $rawAlias = ($resolvedAlias !== $internalPath) ? $resolvedAlias : '';

    // Derive a clean route slug:
    // 1. Prefer Drupal URL alias (trimmed of leading/trailing slashes).
    // 2. Fall back to a URL-safe slug generated from the node title.
    // 3. Final fallback to `node-{nid}`.
    $slug = trim($rawAlias, '/');
    if ($slug === '') {
      $titleSlug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
      $slug = $titleSlug !== '' ? $titleSlug : 'node-' . $nid;
    }

    $createdTs = (int) $node->getCreatedTime();
    $changedTs = (int) $node->getChangedTime();

    // Normalise all bundle-specific fields via our generic FieldNormaliser.
    $fields = $this->fieldNormaliser->normaliseEntityFields($node, $cacheability);

    $normalised = [
      'id' => $uuid,
      'nid' => $nid,
      'bundle' => $bundle,
      'title' => $title,
      'slug' => $slug,
      'pathAlias' => $rawAlias !== '' ? $rawAlias : '/' . $slug,
      'langcode' => $langcode,
      'created' => date(DATE_ATOM, $createdTs),
      'changed' => date(DATE_ATOM, $changedTs),
      'formattedDate' => date($dateFormat, $createdTs),
      // Cast empty fields array to \stdClass so json_encode emits `{}` not `[]`.
      'fields' => empty($fields) ? new \stdClass() : $fields,
    ];

    // Allow individual Drupal sites to optionally extend or reshape a bundle's
    // JSON output via `hook_json_normaliser_for_astro_node_alter()` without
    // modifying this reusable module.
    $this->moduleHandler->alter('json_normaliser_for_astro_node', $normalised, $node, $cacheability);

    return $normalised;
  }

}
