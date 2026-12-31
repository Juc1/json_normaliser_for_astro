<?php

declare(strict_types=1);

namespace Drupal\json_normaliser_for_astro\Service;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Normalises relative Drupal file/media URLs into absolute URLs for Astro.
 *
 * WHY THIS SERVICE EXISTS:
 * Decoupled frontends (such as Astro running on Cloudflare Workers or localhost)
 * live on a different origin than Drupal. Any relative `/sites/default/files/...`
 * path emitted by CKEditor or Drupal Canvas will 404 on the Astro domain unless
 * converted into a fully qualified URL pointing back to Drupal (or left alone
 * when already served from an external CDN/object store such as Cloudflare R2
 * via `s3fs`).
 *
 * Because the origin is derived dynamically from the active HTTP request
 * (`$request->getSchemeAndHttpHost()`), this works automatically across:
 * - Local DDEV (`https://irulan.ddev.site` or `http://irulan.ddev.site`)
 * - Production Cloudways (`https://irulan.media` or `https://cms.irulan.media`)
 * - Any future Drupal-to-Astro site without hardcoding domains.
 */
class UrlNormaliser {

  /**
   * Constructs a UrlNormaliser service.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   Symfony request stack used to derive the current Drupal base origin.
   */
  public function __construct(
    protected RequestStack $requestStack,
  ) {}

  /**
   * Returns the current Drupal scheme + host (without a trailing slash).
   *
   * Example outputs:
   * - `https://irulan.ddev.site`
   * - `https://cms.irulan.media`
   *
   * Falls back to an empty string if invoked outside an HTTP request context
   * (e.g. a bare Drush CLI command without `--uri`).
   *
   * @return string
   *   Base origin URL without trailing slash.
   */
  public function getBaseOrigin(): string {
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL) {
      return '';
    }

    // getSchemeAndHttpHost() includes non-standard ports if present and never
    // includes a trailing slash (e.g. "https://irulan.ddev.site").
    return rtrim($request->getSchemeAndHttpHost(), '/');
  }

  /**
   * Converts a relative Drupal URL into an absolute URL pointing to Drupal.
   *
   * Already-absolute URLs (`http://...`, `https://...`, protocol-relative `//`)
   * such as Cloudflare R2 / s3fs media URLs are returned unchanged.
   *
   * @param string|null $url
   *   Relative path (e.g. `/sites/default/files/hero.jpg`) or absolute URL.
   *
   * @return string|null
   *   Fully qualified URL, or NULL if the input was empty.
   */
  public function toAbsoluteUrl(?string $url): ?string {
    if ($url === NULL || $url === '') {
      return NULL;
    }

    // Leave fully qualified URLs (including s3fs / R2 / external links) untouched.
    if (
      str_starts_with($url, 'http://') ||
      str_starts_with($url, 'https://') ||
      str_starts_with($url, '//')
    ) {
      return $url;
    }

    $origin = $this->getBaseOrigin();
    $cleanPath = str_starts_with($url, '/') ? $url : '/' . $url;

    // If no HTTP origin is available (CLI without base URL), return clean path.
    return $origin !== '' ? $origin . $cleanPath : $cleanPath;
  }

  /**
   * Cleans a Drupal Canvas image/media `src` URL for decoupled frontends.
   *
   * Drupal Canvas attaches responsive image width query parameters such as
   * `?alternateWidths=/sites/default/files/styles/...` onto image `src` values.
   * Stripping that query string yields the clean direct image URL, which is
   * then converted to an absolute URL if it is still relative.
   *
   * @param string $src
   *   Raw `src` value from Canvas `inputs_resolved`.
   *
   * @return string
   *   Clean, absolute image URL.
   */
  public function normaliseCanvasImageSrc(string $src): string {
    // Strip query string parameters (e.g. `?alternateWidths=...`).
    $cleanSrc = explode('?', $src, 2)[0];

    return $this->toAbsoluteUrl($cleanSrc) ?? $src;
  }

  /**
   * Rewrites relative Drupal file URLs inside WYSIWYG / HTML strings.
   *
   * Matches `<img src="/sites/default/files/...">` (both single and double
   * quotes) and prepends the current Drupal base origin so embedded images load
   * cleanly when rendered on a decoupled Astro domain.
   *
   * @param string $html
   *   Raw or processed HTML string from Drupal text fields.
   *
   * @return string
   *   HTML string with `/sites/default/files/...` image sources made absolute.
   */
  public function rewriteHtmlImages(string $html): string {
    if ($html === '') {
      return '';
    }

    $origin = $this->getBaseOrigin();
    if ($origin === '') {
      return $html;
    }

    // Rewrite `src="/sites/default/files/..."` and `src='/sites/default/files/...'`.
    // Existing absolute URLs (e.g. `src="https://..."`) do not start with
    // `/sites/default/files/` and are therefore left untouched.
    $rewritten = preg_replace(
      '/src=(["\'])(\/sites\/default\/files\/[^"\']+)\1/i',
      'src="' . $origin . '$2"',
      $html
    );

    return $rewritten ?? $html;
  }

}
