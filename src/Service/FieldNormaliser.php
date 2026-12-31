<?php

declare(strict_types=1);

namespace Drupal\json_normaliser_for_astro\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Render\RendererInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\taxonomy\TermInterface;
use Psr\Log\LoggerInterface;

/**
 * Generic, schema-driven Drupal field normaliser for decoupled Astro frontends.
 *
 * WHY THIS SERVICE IS REUSABLE ACROSS ANY DRUPAL SITE:
 * Instead of hardcoding site-specific field names (such as `field_thumbnail` or
 * `field_my_photoswipe`), this service inspects each field's Drupal field type
 * (`image`, `file`, `entity_reference`, `text_with_summary`, `text_long`,
 * `link`, `datetime`, `boolean`, `integer`, `list_string`, etc.) and cardinality
 * from Drupal's Entity Field API, then automatically emits clean, predictable
 * JSON values:
 *
 * - Single-value fields (`cardinality === 1`): returns the value or `NULL`.
 * - Multi-value fields (`cardinality !== 1`): ALWAYS returns a JSON array `[...]`.
 * - Formatted text fields (`text_with_summary`, `text_long`, `text`): returns
 *   processed HTML with relative `/sites/default/files/...` URLs made absolute.
 * - Image fields (`image`): returns `{ url, alt, title, width, height, filename, mimeType }`.
 * - File fields (`file`): returns `{ url, description, filename, mimeType, size }`.
 * - Media references (`entity_reference` -> `media`): dynamically resolves the
 *   Media type's source field (image, document, video, remote video, etc.).
 * - Taxonomy references (`entity_reference` -> `taxonomy_term`): returns
 *   `{ id, tid, name, vocabulary }`.
 * - Link fields (`link`): returns `{ uri, title }` with internal paths resolved.
 * - Every field is checked with `$field->access('view', NULL, TRUE)` so private
 *   or restricted fields never leak into public JSON responses.
 */
class FieldNormaliser {

  /**
   * Field types that represent internal Drupal metadata rather than content.
   *
   * These are skipped automatically when normalising a node's `fields` map.
   */
  protected const array SKIPPED_FIELD_TYPES = [
    'comment',
    'path',
    'uuid',
    'language',
    'password',
    'map',
    'component_tree',
  ];

  /**
   * Constructs a FieldNormaliser service.
   *
   * @param \Drupal\Core\File\FileUrlGeneratorInterface $fileUrlGenerator
   *   Drupal file URL generator (automatically supports local files AND s3fs/R2).
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   Drupal renderer used to safely evaluate processed text inside a RenderContext.
   * @param \Drupal\path_alias\AliasManagerInterface $aliasManager
   *   Alias manager used when emitting shallow referenced-entity summaries.
   * @param \Drupal\json_normaliser_for_astro\Service\UrlNormaliser $urlNormaliser
   *   URL helper for rewriting relative asset paths inside HTML markup.
   * @param \Psr\Log\LoggerInterface $logger
   *   Logger channel for non-fatal field normalisation warnings.
   */
  public function __construct(
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected RendererInterface $renderer,
    protected AliasManagerInterface $aliasManager,
    protected UrlNormaliser $urlNormaliser,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Normalises all public configurable (non-base) fields on a content entity.
   *
   * Base node properties (`id`, `nid`, `title`, `slug`, `created`, `changed`)
   * live at the top level of the node envelope; this method produces the
   * schema-driven `fields` dictionary for every bundle-specific field (including
   * `body`, images, files, media, links, taxonomy references, and custom fields).
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The loaded Drupal content entity (typically a Node).
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector updated with field access & referenced entity tags.
   *
   * @return array<string, mixed>
   *   Associative array keyed by Drupal field machine name.
   */
  public function normaliseEntityFields(
    ContentEntityInterface $entity,
    CacheableMetadata $cacheability,
  ): array {
    $normalisedFields = [];

    foreach ($entity->getFields() as $fieldName => $fieldItemList) {
      $fieldDefinition = $fieldItemList->getFieldDefinition();
      $storageDefinition = $fieldDefinition->getFieldStorageDefinition();

      // Skip entity base fields (nid, vid, status, uid, title, created, etc.)
      // because the top-level node envelope already normalises the relevant ones.
      // Bundle fields (like `body`, `field_image`, `field_tags`, etc.) have
      // `isBaseField() === FALSE` and are automatically included!
      if ($storageDefinition->isBaseField()) {
        continue;
      }

      $fieldType = $fieldDefinition->getType();
      if (in_array($fieldType, self::SKIPPED_FIELD_TYPES, TRUE)) {
        continue;
      }

      // Enforce Drupal field-level view access and bubble its cache metadata.
      $fieldAccess = $fieldItemList->access('view', NULL, TRUE);
      $cacheability->addCacheableDependency($fieldAccess);
      if (!$fieldAccess->isAllowed()) {
        continue;
      }

      $normalisedFields[$fieldName] = $this->normaliseFieldList($fieldItemList, $cacheability);
    }

    return $normalisedFields;
  }

  /**
   * Normalises a single Drupal FieldItemList according to its type & cardinality.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface $fieldItemList
   *   Field item list from a loaded entity.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector updated with referenced entity/file/text tags.
   *
   * @return mixed
   *   Single value (or NULL) for cardinality 1; sequential array for multi-value.
   */
  public function normaliseFieldList(
    FieldItemListInterface $fieldItemList,
    CacheableMetadata $cacheability,
  ): mixed {
    $fieldDefinition = $fieldItemList->getFieldDefinition();
    $cardinality = $fieldDefinition->getFieldStorageDefinition()->getCardinality();
    $isMultiple = ($cardinality !== 1);

    if ($fieldItemList->isEmpty()) {
      return $isMultiple ? [] : NULL;
    }

    $fieldType = $fieldDefinition->getType();
    $values = [];

    foreach ($fieldItemList as $item) {
      if ($item->isEmpty()) {
        continue;
      }

      $normalisedItem = $this->normaliseFieldItem($item, $fieldType, $cacheability);
      if ($normalisedItem !== NULL) {
        $values[] = $normalisedItem;
      }
    }

    if ($isMultiple) {
      return $values;
    }

    return $values[0] ?? NULL;
  }

  /**
   * Normalises a single FieldItem based on its Drupal field type plugin ID.
   *
   * @param \Drupal\Core\Field\FieldItemInterface $item
   *   Single field item.
   * @param string $fieldType
   *   Drupal field type machine name (e.g. `image`, `text_with_summary`).
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector.
   *
   * @return mixed
   *   Astro-ready PHP value (scalar, associative array, or NULL).
   */
  protected function normaliseFieldItem(
    FieldItemInterface $item,
    string $fieldType,
    CacheableMetadata $cacheability,
  ): mixed {
    switch ($fieldType) {
      // -----------------------------------------------------------------------
      // 1. FORMATTED TEXT / WYSIWYG HTML FIELDS
      // -----------------------------------------------------------------------
      case 'text':
      case 'text_long':
      case 'text_with_summary':
        return $this->normaliseTextItem($item, $cacheability);

      // -----------------------------------------------------------------------
      // 2. IMAGE FIELDS (DIRECT `file` ENTITY REFERENCE + ALT/DIMENSIONS)
      // -----------------------------------------------------------------------
      case 'image':
        return $this->normaliseImageItem($item, $cacheability);

      // -----------------------------------------------------------------------
      // 3. FILE FIELDS (VIDEO, PDF, AUDIO, GENERIC UPLOADS)
      // -----------------------------------------------------------------------
      case 'file':
        return $this->normaliseFileItem($item, $cacheability);

      // -----------------------------------------------------------------------
      // 4. ENTITY REFERENCES (MEDIA, TAXONOMY TERMS, FILES, OTHER ENTITIES)
      // -----------------------------------------------------------------------
      case 'entity_reference':
      case 'entity_reference_revisions':
        return $this->normaliseEntityReferenceItem($item, $cacheability);

      // -----------------------------------------------------------------------
      // 5. LINK FIELDS (INTERNAL OR EXTERNAL URIs + LINK TEXT)
      // -----------------------------------------------------------------------
      case 'link':
        return $this->normaliseLinkItem($item, $cacheability);

      // -----------------------------------------------------------------------
      // 6. PRIMITIVE SCALAR & DATE FIELDS
      // -----------------------------------------------------------------------
      case 'boolean':
        return (bool) $item->get('value')->getValue();

      case 'integer':
      case 'list_integer':
        return (int) $item->get('value')->getValue();

      case 'decimal':
      case 'float':
      case 'list_float':
        return (float) $item->get('value')->getValue();

      case 'timestamp':
      case 'created':
      case 'changed':
        $ts = $item->get('value')->getValue();
        return is_numeric($ts) ? date(DATE_ATOM, (int) $ts) : NULL;

      case 'datetime':
        return (string) $item->get('value')->getValue();

      case 'daterange':
        return [
          'start' => (string) ($item->get('value')->getValue() ?? ''),
          'end' => (string) ($item->get('end_value')->getValue() ?? ''),
        ];

      case 'string':
      case 'string_long':
      case 'list_string':
      case 'email':
      case 'telephone':
        return (string) $item->get('value')->getValue();

      // -----------------------------------------------------------------------
      // 7. GENERIC FALLBACK FOR ANY OTHER CONTRIB/CUSTOM FIELD TYPE
      // -----------------------------------------------------------------------
      default:
        $raw = $item->getValue();
        if (is_array($raw) && count($raw) === 1 && array_key_exists('value', $raw)) {
          return $raw['value'];
        }
        return $raw;
    }
  }

  /**
   * Normalises formatted text (`text`, `text_long`, `text_with_summary`).
   *
   * Evaluates Drupal's `$item->processed` property inside an isolated
   * `RenderContext` so text-format filters (media embeds, CKEditor filters,
   * etc.) never trigger a Drupal "leaked render context" exception, and merges
   * any resulting cacheability metadata onto the response.
   *
   * @param \Drupal\Core\Field\FieldItemInterface $item
   *   The text field item.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector.
   *
   * @return string
   *   Processed HTML string with relative `/sites/default/files/...` URLs
   *   rewritten to absolute URLs.
   */
  protected function normaliseTextItem(
    FieldItemInterface $item,
    CacheableMetadata $cacheability,
  ): string {
    $renderContext = new RenderContext();

    try {
      $processed = $this->renderer->executeInRenderContext($renderContext, static function () use ($item): string {
        return (string) ($item->get('processed')->getValue() ?? '');
      });

      // Bubble any cache tags/contexts emitted by text format filters.
      if (!$renderContext->isEmpty()) {
        $cacheability->addCacheableDependency($renderContext->pop());
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Falling back to raw text value for field @field: @message', [
        '@field' => $item->getFieldDefinition()->getName(),
        '@message' => $e->getMessage(),
      ]);
      $processed = (string) ($item->get('value')->getValue() ?? '');
    }

    return $this->urlNormaliser->rewriteHtmlImages($processed);
  }

  /**
   * Normalises a Drupal `image` field item into a clean Astro-ready object.
   *
   * Uses `FileUrlGeneratorInterface::generateAbsoluteString()` so URLs work
   * identically for local DDEV files AND `s3fs`/Cloudflare R2 remote storage.
   *
   * @param \Drupal\Core\Field\FieldItemInterface $item
   *   The image field item.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector.
   *
   * @return array<string, mixed>|null
   *   Image metadata array (`url`, `alt`, `title`, `width`, `height`,
   *   `filename`, `mimeType`), or NULL if the file entity is missing.
   */
  protected function normaliseImageItem(
    FieldItemInterface $item,
    CacheableMetadata $cacheability,
  ): ?array {
    $file = $item->get('entity')->getValue();
    if (!$file instanceof FileInterface) {
      return NULL;
    }

    $cacheability->addCacheableDependency($file);
    $url = $this->generateFileUrl($file);
    if ($url === NULL) {
      return NULL;
    }

    $rawValues = $item->getValue();

    return [
      'url' => $url,
      'alt' => (string) ($rawValues['alt'] ?? ''),
      'title' => (string) ($rawValues['title'] ?? ''),
      'width' => isset($rawValues['width']) ? (int) $rawValues['width'] : NULL,
      'height' => isset($rawValues['height']) ? (int) $rawValues['height'] : NULL,
      'filename' => (string) $file->getFilename(),
      'mimeType' => (string) $file->getMimeType(),
    ];
  }

  /**
   * Normalises a Drupal `file` field item (e.g. uploaded videos, PDFs, audio).
   *
   * @param \Drupal\Core\Field\FieldItemInterface $item
   *   The file field item.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector.
   *
   * @return array<string, mixed>|null
   *   File metadata array (`url`, `description`, `filename`, `mimeType`, `size`).
   */
  protected function normaliseFileItem(
    FieldItemInterface $item,
    CacheableMetadata $cacheability,
  ): ?array {
    $file = $item->get('entity')->getValue();
    if (!$file instanceof FileInterface) {
      return NULL;
    }

    $cacheability->addCacheableDependency($file);
    $url = $this->generateFileUrl($file);
    if ($url === NULL) {
      return NULL;
    }

    $rawValues = $item->getValue();

    return [
      'url' => $url,
      'description' => (string) ($rawValues['description'] ?? ''),
      'filename' => (string) $file->getFilename(),
      'mimeType' => (string) $file->getMimeType(),
      'size' => (int) $file->getSize(),
    ];
  }

  /**
   * Normalises an `entity_reference` field item by target entity type.
   *
   * Automatically handles:
   * - `taxonomy_term` -> `{ id, tid, name, vocabulary }`
   * - `media` -> resolves the media source field to a clean file/image/URL object
   * - `file` -> `{ url, filename, mimeType, size }`
   * - Any other entity (e.g. referenced `node`) -> shallow summary (non-recursive)
   *
   * @param \Drupal\Core\Field\FieldItemInterface $item
   *   The entity reference field item.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector.
   *
   * @return array<string, mixed>|null
   *   Normalised reference object, or NULL if missing or access-denied.
   */
  protected function normaliseEntityReferenceItem(
    FieldItemInterface $item,
    CacheableMetadata $cacheability,
  ): ?array {
    $target = $item->get('entity')->getValue();
    if (!$target instanceof EntityInterface) {
      return NULL;
    }

    // Check view access on the referenced entity before exposing it.
    $access = $target->access('view', NULL, TRUE);
    $cacheability->addCacheableDependency($access);
    $cacheability->addCacheableDependency($target);

    if (!$access->isAllowed()) {
      return NULL;
    }

    // Case A: Taxonomy Term (`taxonomy_term`).
    if ($target instanceof TermInterface) {
      return [
        'id' => (string) $target->uuid(),
        'tid' => (int) $target->id(),
        'name' => (string) ($target->label() ?? ''),
        'vocabulary' => (string) $target->bundle(),
      ];
    }

    // Case B: Media entity (`media`).
    if ($target instanceof MediaInterface) {
      return $this->normaliseMediaEntity($target, $cacheability);
    }

    // Case C: Direct File entity (`file`).
    if ($target instanceof FileInterface) {
      $url = $this->generateFileUrl($target);
      return $url !== NULL ? [
        'url' => $url,
        'filename' => (string) $target->getFilename(),
        'mimeType' => (string) $target->getMimeType(),
        'size' => (int) $target->getSize(),
      ] : NULL;
    }

    // Case D: Shallow summary for any other referenced entity (e.g. Node).
    // Intentionally non-recursive to guarantee cycle-free JSON output.
    $summary = [
      'id' => (string) $target->uuid(),
      'entityId' => is_numeric($target->id()) ? (int) $target->id() : (string) $target->id(),
      'entityType' => $target->getEntityTypeId(),
      'bundle' => $target->bundle(),
      'label' => (string) ($target->label() ?? ''),
    ];

    if ($target->getEntityTypeId() === 'node') {
      $internalPath = '/node/' . $target->id();
      $alias = $this->aliasManager->getAliasByPath($internalPath, $target->language()->getId());
      $summary['pathAlias'] = ($alias !== $internalPath) ? $alias : $internalPath;
    }

    return $summary;
  }

  /**
   * Dynamically resolves a Drupal Media entity's source field for Astro.
   *
   * Works across ANY Media type (`image`, `video`, `document`, `audio`,
   * `remote_video`, or custom media bundles) without hardcoding field names.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The loaded Media entity.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector.
   *
   * @return array<string, mixed>
   *   Clean media payload including resolved `url` and dimensions when available.
   */
  protected function normaliseMediaEntity(
    MediaInterface $media,
    CacheableMetadata $cacheability,
  ): array {
    $result = [
      'id' => (string) $media->uuid(),
      'mid' => (int) $media->id(),
      'bundle' => (string) $media->bundle(),
      'name' => (string) ($media->label() ?? ''),
      'url' => NULL,
    ];

    try {
      $source = $media->getSource();
      $sourceFieldDefinition = $source->getSourceFieldDefinition($media->bundle->entity);

      if ($sourceFieldDefinition !== NULL) {
        $sourceFieldName = $sourceFieldDefinition->getName();
        if ($media->hasField($sourceFieldName) && !$media->get($sourceFieldName)->isEmpty()) {
          $sourceItem = $media->get($sourceFieldName)->first();
          $sourceFieldType = $sourceFieldDefinition->getType();

          if ($sourceFieldType === 'image' && $sourceItem !== NULL) {
            $imageData = $this->normaliseImageItem($sourceItem, $cacheability);
            if ($imageData !== NULL) {
              return array_merge($result, $imageData);
            }
          }
          elseif ($sourceFieldType === 'file' && $sourceItem !== NULL) {
            $fileData = $this->normaliseFileItem($sourceItem, $cacheability);
            if ($fileData !== NULL) {
              return array_merge($result, $fileData);
            }
          }
          else {
            // Remote video (oEmbed) or custom string/URL media source.
            $sourceVal = $source->getSourceFieldValue($media);
            if (is_string($sourceVal) && $sourceVal !== '') {
              $result['url'] = $sourceVal;
            }
          }
        }
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Failed to resolve source field for Media @mid: @message', [
        '@mid' => $media->id(),
        '@message' => $e->getMessage(),
      ]);
    }

    return $result;
  }

  /**
   * Normalises a Drupal `link` field item into `{ uri, title }`.
   *
   * Uses `Url::toString(TRUE)` (`GeneratedUrl`) so `internal:/...`,
   * `entity:node/...`, and external `https://...` links all resolve cleanly
   * with proper cacheability metadata and zero leaked render context.
   *
   * @param \Drupal\Core\Field\FieldItemInterface $item
   *   The link field item.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Cacheability collector.
   *
   * @return array<string, string>|null
   *   `['uri' => ..., 'title' => ...]` or NULL if the link has no URI.
   */
  protected function normaliseLinkItem(
    FieldItemInterface $item,
    CacheableMetadata $cacheability,
  ): ?array {
    $rawValues = $item->getValue();
    $rawUri = (string) ($rawValues['uri'] ?? '');
    if ($rawUri === '') {
      return NULL;
    }

    $resolvedUri = $rawUri;
    if (method_exists($item, 'getUrl')) {
      try {
        /** @var \Drupal\Core\Url $urlObj */
        $urlObj = $item->getUrl();
        $generatedUrl = $urlObj->toString(TRUE);
        $cacheability->addCacheableDependency($generatedUrl);
        $resolvedUri = $generatedUrl->getGeneratedUrl();
      }
      catch (\Throwable $e) {
        $this->logger->warning('Falling back to raw link URI "@uri": @message', [
          '@uri' => $rawUri,
          '@message' => $e->getMessage(),
        ]);
      }
    }

    return [
      'uri' => $resolvedUri,
      'title' => (string) ($rawValues['title'] ?? ''),
    ];
  }

  /**
   * Generates a fully qualified URL for a Drupal File entity.
   *
   * Calls Drupal's `file_url_generator->generateAbsoluteString()`, which
   * honours stream wrappers and `hook_file_url_alter()` (e.g. `s3fs` ->
   * Cloudflare R2 URLs in production, or DDEV origin URLs locally).
   *
   * @param \Drupal\file\FileInterface $file
   *   The loaded File entity.
   *
   * @return string|null
   *   Absolute URL string, or NULL if the file has no URI.
   */
  protected function generateFileUrl(FileInterface $file): ?string {
    $fileUri = $file->getFileUri();
    if ($fileUri === NULL || $fileUri === '') {
      return NULL;
    }

    try {
      $generated = $this->fileUrlGenerator->generateAbsoluteString($fileUri);
      return $this->urlNormaliser->toAbsoluteUrl($generated);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Failed to generate URL for file @fid (@uri): @message', [
        '@fid' => $file->id(),
        '@uri' => $fileUri,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

}
