# JSON Normaliser for Astro (`json_normaliser_for_astro`)

A reusable Drupal 10/11 module that exposes clean, pre-normalised JSON endpoints tailored for decoupled **Astro** frontends—shifting entity normalization, URL rewriting, media resolution, and Drupal Canvas component tree construction from Astro's client code into Drupal.

**Zero hardcoded content types or field names:** Drop this module into any Drupal 10/11 site and every published content type automatically receives a normalised JSON endpoint at `/api/astro/nodes/{bundle}`.

## Endpoints

### Phase 1: Drupal Canvas Pages

| Method | Path | Description |
| :--- | :--- | :--- |
| `GET` | `/api/astro/canvas-pages` | Returns all published, view-accessible Drupal Canvas pages (`canvas_page`) with pre-built recursive `tree` (`childrenBySlot`), resolved `inputs`, clean `slug`s, and absolute media URLs. |
| `GET` | `/api/astro/canvas-pages/{canvas_page}` | Returns a single published, view-accessible Canvas page by numeric ID (or `404` if missing/unpublished). |

### Phase 2: Generic Schema-Driven Node Endpoints

| Method | Path | Description |
| :--- | :--- | :--- |
| `GET` | `/api/astro/nodes` | Discovery index listing every exposed Drupal node content type (`bundle`, `label`, `publishedCount`, and `endpoint`). |
| `GET` | `/api/astro/nodes/{bundle}` | Returns all published, view-accessible nodes of `{bundle}` with schema-driven normalised `fields`. Supports `?sort=-created\|created\|-changed\|changed\|title\|-title\|nid\|-nid`, `?limit=500`, and `?offset=0`. |
| `GET` | `/api/astro/nodes/{bundle}/{nid}` | Returns a single published, view-accessible node by bundle and numeric node ID. |

### How Schema-Driven Field Normalisation Works

`FieldNormaliser` inspects each field's Drupal field type and cardinality automatically:
- **Formatted text (`text_with_summary`, `text_long`, `text`):** Evaluated safely inside a `RenderContext` to processed HTML, with relative `/sites/default/files/...` image URLs rewritten to absolute URLs.
- **Image (`image`):** `{ url, alt, title, width, height, filename, mimeType }` (uses Drupal's `file_url_generator`, so local files AND `s3fs`/Cloudflare R2 work automatically).
- **File (`file`):** `{ url, description, filename, mimeType, size }`.
- **Media (`entity_reference` → `media`):** Dynamically inspects the Media type's source field (`image`, `file`, or oEmbed/URL) and returns resolved metadata + `url`.
- **Taxonomy (`entity_reference` → `taxonomy_term`):** `{ id, tid, name, vocabulary }`.
- **Link (`link`):** `{ uri, title }` with internal Drupal paths resolved via `GeneratedUrl`.
- **Multi-value fields (`cardinality !== 1`):** Always serialised as a JSON array (`[]` when empty); single-value fields return the value or `null`.

### Configuration (`json_normaliser_for_astro.settings.yml`)

```yaml
# Empty list = auto-expose all content types that anonymous users can view.
exposed_bundles: []
# Optionally hide specific internal content types:
excluded_bundles: []
default_limit: 500
date_format: 'F j, Y'
```

Sites can also optionally reshape any bundle's payload without modifying this module via:
```php
function my_site_json_normaliser_for_astro_node_alter(array &$normalised, NodeInterface $node, CacheableMetadata $cacheability): void {
  // Add site-specific computed fields here if needed.
}
```

## Installation & Testing (Local DDEV)

```bash
cd drupal
ddev drush en json_normaliser_for_astro -y
ddev drush cr

# Discover all content types dynamically:
curl -s http://irulan.ddev.site/api/astro/nodes | jq .

# Fetch any content type (e.g. article, animation, portfolio, page, video_tag):
curl -s http://irulan.ddev.site/api/astro/nodes/article | jq '.meta, .data[0]'
curl -s http://irulan.ddev.site/api/astro/canvas-pages | jq '.meta'
```
