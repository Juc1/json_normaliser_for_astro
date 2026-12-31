<?php

declare(strict_types=1);

namespace Drupal\json_normaliser_for_astro\Service;

use Drupal\canvas\Entity\Page as CanvasPageEntity;
use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\path_alias\AliasManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Normalises Drupal Canvas Page (`canvas_page`) entities for Astro.
 *
 * WHAT THIS SERVICE REPLACES ON THE ASTRO FRONTEND:
 * Previously, Astro had to:
 * 1. Fetch `/jsonapi/canvas_page/canvas_page?page[limit]=50` in a pagination loop.
 * 2. Filter unpublished pages client-side (due to Canvas JSON:API filter quirks).
 * 3. Parse every component's `inputs_resolved` (or JSON-encoded `inputs`).
 * 4. Unwrap `{ value, format }` formatted-text objects and rewrite image URLs.
 * 5. Strip `?alternateWidths=...` from Canvas image `src` strings and resolve
 *    relative `/sites/default/files/...` paths to absolute URLs.
 * 6. Reconstruct a nested recursive `tree` (`childrenBySlot`) from Canvas's flat
 *    `components[]` list using `parent_uuid` and `slot`.
 *
 * This service performs ALL six steps directly inside Drupal PHP using Canvas's
 * native entity and `ResolvedComponentInputs` APIs, returning JSON that matches
 * Astro's `CanvasPage` and `CanvasComponentNode` TypeScript interfaces verbatim.
 */
class CanvasPageNormaliser {

  /**
   * Entity type ID defined by the Drupal Canvas module.
   */
  public const string CANVAS_PAGE_ENTITY_TYPE = 'canvas_page';

  /**
   * Constructs a CanvasPageNormaliser service.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Drupal entity type manager used to query and load `canvas_page` entities.
   * @param \Drupal\path_alias\AliasManagerInterface $aliasManager
   *   Path alias manager used to look up clean URL aliases for Canvas pages.
   * @param \Drupal\json_normaliser_for_astro\Service\UrlNormaliser $urlNormaliser
   *   URL helper for converting relative Drupal asset paths into absolute URLs.
   * @param \Psr\Log\LoggerInterface $logger
   *   Logger channel for recording malformed component inputs without crashing.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AliasManagerInterface $aliasManager,
    protected UrlNormaliser $urlNormaliser,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Checks whether the `canvas_page` entity type is installed on this site.
   *
   * Keeping this check dynamic allows `json_normaliser_for_astro` to remain
   * reusable on future Drupal sites even if Drupal Canvas is not installed.
   *
   * @return bool
   *   TRUE if the `canvas_page` entity type exists, FALSE otherwise.
   */
  public function isCanvasAvailable(): bool {
    return $this->entityTypeManager->hasDefinition(self::CANVAS_PAGE_ENTITY_TYPE);
  }

  /**
   * Loads and normalises all published, view-accessible Canvas pages.
   *
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector populated with list tags, entity tags, access
   *   cacheability, and resolved-input dependencies for the HTTP response.
   *
   * @return array<int, array<string, mixed>>
   *   Ordered list of normalised Canvas page arrays ready for JSON encoding.
   */
  public function getPublishedPages(CacheableMetadata $cacheability): array {
    // URL rewriting uses the current request's scheme + host, so responses must
    // vary by site origin (e.g. DDEV vs. Cloudways domain).
    $cacheability->addCacheContexts(['url.site', 'user.permissions']);

    if (!$this->isCanvasAvailable()) {
      return [];
    }

    $definition = $this->entityTypeManager->getDefinition(self::CANVAS_PAGE_ENTITY_TYPE);
    // Invalidate collection responses whenever any Canvas page is added,
    // updated, published, unpublished, or deleted.
    $cacheability->addCacheTags($definition->getListCacheTags());

    $storage = $this->entityTypeManager->getStorage(self::CANVAS_PAGE_ENTITY_TYPE);

    // Query only published Canvas pages, enforcing Drupal entity access checks,
    // sorted deterministically by numeric ID ascending.
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('status', 1)
      ->sort('id', 'ASC')
      ->execute();

    if (empty($ids)) {
      return [];
    }

    $entities = $storage->loadMultiple($ids);
    $pages = [];

    foreach ($entities as $entity) {
      // Double-check per-entity view access and collect access cacheability
      // metadata so private/restricted pages can never leak into the JSON feed.
      $accessResult = $entity->access('view', NULL, TRUE);
      $cacheability->addCacheableDependency($accessResult);

      if (!$accessResult->isAllowed()) {
        continue;
      }

      // Guard publication status explicitly in case an authenticated user with
      // elevated permissions calls the endpoint.
      if ($entity instanceof CanvasPageEntity && !$entity->isPublished()) {
        continue;
      }

      $pages[] = $this->normalisePage($entity, $cacheability);
    }

    return $pages;
  }

  /**
   * Loads and normalises a single published, view-accessible Canvas page by ID.
   *
   * @param int $id
   *   Numeric Drupal `canvas_page` entity ID.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector populated with entity & dependency metadata.
   *
   * @return array<string, mixed>|null
   *   Normalised Canvas page array, or NULL if missing, unpublished, or denied.
   */
  public function getPublishedPageById(int $id, CacheableMetadata $cacheability): ?array {
    $cacheability->addCacheContexts(['url.site', 'user.permissions']);

    if (!$this->isCanvasAvailable()) {
      return NULL;
    }

    $storage = $this->entityTypeManager->getStorage(self::CANVAS_PAGE_ENTITY_TYPE);
    $entity = $storage->load($id);

    if ($entity === NULL) {
      return NULL;
    }

    $cacheability->addCacheableDependency($entity);

    $accessResult = $entity->access('view', NULL, TRUE);
    $cacheability->addCacheableDependency($accessResult);

    if (!$accessResult->isAllowed()) {
      return NULL;
    }

    if ($entity instanceof CanvasPageEntity && !$entity->isPublished()) {
      return NULL;
    }

    return $this->normalisePage($entity, $cacheability);
  }

  /**
   * Normalises one `canvas_page` entity into Astro's `CanvasPage` JSON shape.
   *
   * Output contract (matches `CanvasPage` in `astro/src/lib/drupal.ts`):
   * - `id` (string): Entity UUID.
   * - `internalId` (int): Drupal numeric Canvas page ID.
   * - `title` (string): Page title.
   * - `description` (string): Meta description (empty string if unset).
   * - `slug` (string): Clean route slug with no leading/trailing slashes.
   * - `pathAlias` (string): Original path alias with leading slash.
   * - `created` (string): ISO 8601 timestamp (`DATE_ATOM`).
   * - `changed` (string): ISO 8601 timestamp (`DATE_ATOM`).
   * - `tree` (array): Ordered list of root `CanvasComponentNode` objects.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   Loaded `canvas_page` entity.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector updated with entity and component dependencies.
   *
   * @return array<string, mixed>
   *   Astro-ready Canvas page payload.
   */
  public function normalisePage(EntityInterface $entity, CacheableMetadata $cacheability): array {
    // Bubble entity cache tags (e.g. `canvas_page:2`) onto the response.
    $cacheability->addCacheableDependency($entity);

    $uuid = (string) $entity->uuid();
    $internalId = (int) $entity->id();
    $title = (string) ($entity->label() ?? 'Untitled');
    $langcode = $entity->language()->getId();

    // Extract optional meta description base field.
    $description = '';
    if ($entity->hasField('description') && !$entity->get('description')->isEmpty()) {
      $description = (string) $entity->get('description')->value;
    }

    // Resolve Drupal path alias (Pathauto or manual URL alias).
    // Canonical internal path for `canvas_page` is `/page/{id}` (see Page.php).
    $rawAlias = $this->resolvePathAlias($entity, $internalId, $langcode);

    // Derive a clean Astro route slug (no leading or trailing slashes):
    // 1. Prefer Drupal URL alias (e.g. `/services` -> `services`).
    // 2. Fall back to a URL-safe slug generated from the title.
    // 3. Final fallback to `page-{internalId}` (or UUID).
    $slug = trim($rawAlias, '/');
    if ($slug === '') {
      $titleSlug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
      $slug = $titleSlug !== '' ? $titleSlug : 'page-' . ($internalId ?: $uuid);
    }

    // Format Unix timestamps into ISO 8601 strings matching JSON:API output.
    $created = '';
    if ($entity->hasField('created') && !$entity->get('created')->isEmpty()) {
      $created = date(DATE_ATOM, (int) $entity->get('created')->value);
    }

    $changed = '';
    if ($entity->hasField('changed') && !$entity->get('changed')->isEmpty()) {
      $changed = date(DATE_ATOM, (int) $entity->get('changed')->value);
    }

    // Build the hierarchical component tree from the entity's `components` field.
    $tree = $this->buildComponentTree($entity, $cacheability);

    return [
      'id' => $uuid,
      'internalId' => $internalId,
      'title' => $title,
      'description' => $description,
      'slug' => $slug,
      'pathAlias' => $rawAlias !== '' ? $rawAlias : '/' . $slug,
      'created' => $created,
      'changed' => $changed,
      'tree' => $tree,
    ];
  }

  /**
   * Resolves the URL alias for a Canvas page entity if one exists.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The Canvas page entity.
   * @param int $internalId
   *   Numeric entity ID.
   * @param string $langcode
   *   Entity language code.
   *
   * @return string
   *   Path alias including leading slash (e.g. `/services`), or empty string
   *   when no custom alias is configured.
   */
  protected function resolvePathAlias(EntityInterface $entity, int $internalId, string $langcode): string {
    // Prefer the entity's computed `path` field if populated.
    if ($entity->hasField('path') && !$entity->get('path')->isEmpty()) {
      $fieldAlias = $entity->get('path')->alias ?? NULL;
      if (is_string($fieldAlias) && $fieldAlias !== '') {
        return $fieldAlias;
      }
    }

    // Fall back to looking up the canonical internal path in `path_alias.manager`.
    $internalPath = '/page/' . $internalId;
    $resolvedAlias = $this->aliasManager->getAliasByPath($internalPath, $langcode);

    // AliasManager returns the input path unchanged when no alias exists.
    return ($resolvedAlias !== $internalPath) ? $resolvedAlias : '';
  }

  /**
   * Reconstructs the nested component tree from a Canvas page's flat field list.
   *
   * Drupal Canvas stores components in a flat `ComponentTreeItemList` where
   * nesting is expressed via `parent_uuid` and `slot`. This method converts that
   * flat list into nested `CanvasComponentNode` objects grouped under
   * `childrenBySlot[slotName]`, preserving exact Canvas sibling order.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The Canvas page entity.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector updated with resolved component input dependencies.
   *
   * @return array<int, array<string, mixed>>
   *   Ordered list of root component tree nodes.
   */
  protected function buildComponentTree(EntityInterface $entity, CacheableMetadata $cacheability): array {
    if (!$entity->hasField('components')) {
      return [];
    }

    $componentItems = $entity->get('components');
    if ($componentItems->isEmpty()) {
      return [];
    }

    // Pass 1: Extract every flat component item into a map indexed by UUID,
    // preserving the original sequence order emitted by Drupal Canvas.
    $nodesByUuid = [];
    $orderedUuids = [];

    foreach ($componentItems as $item) {
      if (!$item instanceof ComponentTreeItem) {
        continue;
      }

      $uuid = $item->getUuid();
      try {
        $componentId = $item->getComponentId();
      }
      catch (\InvalidArgumentException $e) {
        // Skip corrupt items without a component ID rather than crashing.
        $this->logger->warning('Skipping Canvas component item @uuid without component_id: @message', [
          '@uuid' => $uuid,
          '@message' => $e->getMessage(),
        ]);
        continue;
      }

      if ($uuid === '' || $componentId === '') {
        continue;
      }

      $parentUuid = $item->getParentUuid();
      $slot = $item->getSlot();
      $label = $item->getLabel();
      $inputs = $this->extractAndNormaliseInputs($item, $cacheability);

      $nodesByUuid[$uuid] = [
        'uuid' => $uuid,
        'componentId' => $componentId,
        'parentUuid' => $parentUuid !== '' ? $parentUuid : NULL,
        'slot' => $slot !== '' ? $slot : NULL,
        'label' => $label,
        // Cast empty PHP arrays to \stdClass so json_encode() outputs `{}`
        // instead of `[]` (matching TypeScript's `Record<string, any>`).
        'inputs' => empty($inputs) ? new \stdClass() : $inputs,
      ];
      $orderedUuids[] = $uuid;
    }

    // Pass 2: Group child UUIDs by parent UUID and slot name, and identify
    // top-level root UUIDs (preserving original sibling order everywhere).
    $rootUuids = [];
    $childrenByParent = [];

    foreach ($orderedUuids as $uuid) {
      $node = $nodesByUuid[$uuid];
      $parentUuid = $node['parentUuid'];

      if ($parentUuid !== NULL && isset($nodesByUuid[$parentUuid])) {
        $slotName = $node['slot'] ?? 'default';
        $childrenByParent[$parentUuid][$slotName][] = $uuid;
      }
      else {
        // Either a genuine root component (`parentUuid === NULL`) or an orphan
        // whose parent is missing from the stored list.
        $rootUuids[] = $uuid;
      }
    }

    // Pass 3: Recursively assemble clean, immutable tree nodes from the roots.
    $roots = [];
    $visited = [];

    foreach ($rootUuids as $rootUuid) {
      $assembled = $this->assembleSubtree($rootUuid, $nodesByUuid, $childrenByParent, $visited);
      if ($assembled !== NULL) {
        $roots[] = $assembled;
      }
    }

    return $roots;
  }

  /**
   * Recursively builds a single `CanvasComponentNode` and its slot subtrees.
   *
   * Uses a `$visited` map to guard against accidental parent-child cycles in
   * corrupt data so recursion can never infinite-loop.
   *
   * @param string $uuid
   *   UUID of the current node to assemble.
   * @param array<string, array<string, mixed>> $nodesByUuid
   *   Flat node lookup table from Pass 1.
   * @param array<string, array<string, list<string>>> $childrenByParent
   *   Map of `parentUuid => [slotName => [childUuid, ...]]` from Pass 2.
   * @param array<string, bool> $visited
   *   Cycle-protection set of already-visited UUIDs.
   *
   * @return array<string, mixed>|null
   *   Fully assembled recursive node array, or NULL if already visited.
   */
  protected function assembleSubtree(
    string $uuid,
    array $nodesByUuid,
    array $childrenByParent,
    array &$visited,
  ): ?array {
    if (isset($visited[$uuid]) || !isset($nodesByUuid[$uuid])) {
      return NULL;
    }

    $visited[$uuid] = TRUE;
    $node = $nodesByUuid[$uuid];
    $childrenBySlot = [];

    if (isset($childrenByParent[$uuid])) {
      foreach ($childrenByParent[$uuid] as $slotName => $childUuids) {
        $slotNodes = [];
        foreach ($childUuids as $childUuid) {
          $childNode = $this->assembleSubtree($childUuid, $nodesByUuid, $childrenByParent, $visited);
          if ($childNode !== NULL) {
            $slotNodes[] = $childNode;
          }
        }
        if (!empty($slotNodes)) {
          $childrenBySlot[$slotName] = $slotNodes;
        }
      }
    }

    // Cast empty `childrenBySlot` to \stdClass so JSON encodes `{}` not `[]`
    // (matching TypeScript's `Record<string, CanvasComponentNode[]>`).
    $node['childrenBySlot'] = empty($childrenBySlot) ? new \stdClass() : $childrenBySlot;

    return $node;
  }

  /**
   * Extracts and normalises all props for a single Canvas component instance.
   *
   * Prefers Drupal Canvas's computed `inputs_resolved` property (which evaluates
   * prop sources such as Media entities into `{ src, alt, width, height }` and
   * tracks cacheability metadata), and falls back to raw `inputs` if needed.
   *
   * @param \Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem $item
   *   The Canvas component tree field item.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector updated with resolved input dependencies (e.g.
   *   referenced media or file entity cache tags).
   *
   * @return array<string, mixed>
   *   Normalised associative array of component prop values.
   */
  protected function extractAndNormaliseInputs(
    ComponentTreeItem $item,
    CacheableMetadata $cacheability,
  ): array {
    $sourceInputs = [];

    // 1. Prefer Canvas's computed `inputs_resolved` property.
    try {
      $resolvedProperty = $item->get('inputs_resolved');
      $resolvedValue = $resolvedProperty->getValue();

      // Bubble cacheability from ResolvedComponentInputs (e.g. media tags).
      if ($resolvedProperty instanceof CacheableDependencyInterface) {
        $cacheability->addCacheableDependency($resolvedProperty);
      }

      if (is_array($resolvedValue)) {
        $sourceInputs = $resolvedValue;
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Failed to compute inputs_resolved for Canvas component @uuid: @message', [
        '@uuid' => $item->getUuid(),
        '@message' => $e->getMessage(),
      ]);
    }

    // 2. Fall back to structured `getInputs()` if `inputs_resolved` returned nothing.
    if (empty($sourceInputs)) {
      try {
        $rawInputs = $item->getInputs();
        if (is_array($rawInputs) && !empty($rawInputs)) {
          $sourceInputs = $rawInputs;
        }
      }
      catch (\Throwable $e) {
        $this->logger->warning('Failed to read structured inputs for Canvas component @uuid: @message', [
          '@uuid' => $item->getUuid(),
          '@message' => $e->getMessage(),
        ]);
      }
    }

    // 3. Final fallback: decode the raw stored JSON string from `$item->getInput()`.
    // This covers components whose Drupal SDC/module was disabled or removed so
    // Canvas cannot instantiate the Component entity to compute `inputs_resolved`
    // or `getInputs()`, yet the raw JSON prop values are still stored in the DB
    // and can still be rendered by a mapped Astro component!
    if (empty($sourceInputs)) {
      try {
        $rawJson = $item->getInput();
        if (is_string($rawJson) && trim($rawJson) !== '') {
          $decoded = json_decode($rawJson, TRUE);
          if (is_array($decoded)) {
            $sourceInputs = $decoded;
          }
        }
      }
      catch (\Throwable $e) {
        $this->logger->warning('Failed to decode raw JSON inputs for Canvas component @uuid: @message', [
          '@uuid' => $item->getUuid(),
          '@message' => $e->getMessage(),
        ]);
      }
    }

    // 4. Recursively normalise every prop value for Astro consumption.
    $normalised = [];
    foreach ($sourceInputs as $key => $value) {
      $normalised[$key] = $this->normaliseInputValue($value);
    }

    return $normalised;
  }

  /**
   * Normalises a single prop value from Drupal Canvas `inputs_resolved`.
   *
   * Mirrors `normalizeCanvasInputValue()` from the legacy Astro client:
   * - Plain strings / HTML: rewrites relative `/sites/default/files/...` paths.
   * - Formatted text objects (`{ value: "<p>...</p>", format: "..." }`):
   *   unwraps to a plain HTML string with rewritten image URLs.
   * - Resolved media/image objects (`{ src: "/sites/...", alt, width, height }`):
   *   strips `?alternateWidths=...` and converts `src` to an absolute URL.
   * - Lists & nested objects: recursively normalises child values.
   *
   * @param mixed $value
   *   Raw prop value from `inputs_resolved` or `inputs`.
   *
   * @return mixed
   *   Clean, Astro-ready prop value.
   */
  public function normaliseInputValue(mixed $value): mixed {
    if ($value === NULL || is_bool($value) || is_int($value) || is_float($value)) {
      return $value;
    }

    // Plain string (may contain embedded HTML / CKEditor image tags).
    if (is_string($value)) {
      return $this->urlNormaliser->rewriteHtmlImages($value);
    }

    if (is_array($value)) {
      // Sequential list array: normalise each element in order.
      if (array_is_list($value)) {
        return array_map(
          fn(mixed $entry): mixed => $this->normaliseInputValue($entry),
          $value
        );
      }

      // Case 1: Drupal formatted text object (`{ value: "<p>...", format: "..." }`)
      // or single-key `{ value: "..." }` wrapper.
      if (
        isset($value['value']) &&
        is_string($value['value']) &&
        (array_key_exists('format', $value) || count($value) === 1)
      ) {
        return $this->urlNormaliser->rewriteHtmlImages($value['value']);
      }

      // Case 2: Drupal Canvas resolved image/media object
      // (`{ src: "/sites/default/files/...", alt: "...", width: 800, height: 600 }`).
      if (isset($value['src']) && is_string($value['src'])) {
        $normalisedImage = $value;
        $normalisedImage['src'] = $this->urlNormaliser->normaliseCanvasImageSrc($value['src']);
        return $normalisedImage;
      }

      // Case 3: Generic associative array / nested object.
      $normalisedObj = [];
      foreach ($value as $key => $nestedVal) {
        $normalisedObj[$key] = $this->normaliseInputValue($nestedVal);
      }
      return $normalisedObj;
    }

    // Fallback for any unexpected object types (e.g. MarkupInterface).
    if (is_object($value) && method_exists($value, '__toString')) {
      return $this->urlNormaliser->rewriteHtmlImages((string) $value);
    }

    return $value;
  }

}
