<?php

declare(strict_types=1);

namespace Drupal\ee_media\Service;

use Drupal\Component\Utility\Environment;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileInterface;

/**
 * Validates uploaded media files and external/root-relative media URLs.
 */
class MediaValidationService {

  use StringTranslationTrait;

  /**
   * Default space-separated allowlist of extensions if config is unset.
   */
  public const DEFAULT_ALLOWED_EXTENSIONS = 'pdf jpg jpeg png webp gif doc docx xls xlsx';

  /**
   * Default maximum uploaded file size in bytes (10 MB).
   */
  public const DEFAULT_MAX_FILE_SIZE_BYTES = 10485760;

  /**
   * Default subdirectory inside the stream wrapper for uploaded media.
   */
  public const DEFAULT_UPLOAD_DIRECTORY = 'media';

  /**
   * Maps allowed extensions to ee_media file_type values.
   */
  private const EXTENSION_TYPE_MAP = [
    'pdf' => 'pdf',
    'jpg' => 'image',
    'jpeg' => 'image',
    'png' => 'image',
    'webp' => 'image',
    'gif' => 'image',
    'doc' => 'document',
    'docx' => 'document',
    'xls' => 'spreadsheet',
    'xlsx' => 'spreadsheet',
  ];

  /**
   * Dangerous executable/active-content extensions never permitted anywhere.
   */
  private const DANGEROUS_EXTENSIONS = [
    'exe', 'dll', 'bat', 'cmd', 'com', 'msi', 'scr', 'pif', 'vbs', 'vbe',
    'js', 'jse', 'wsf', 'wsh', 'ps1', 'sh', 'bash', 'zsh', 'csh',
    'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phtml', 'phar',
    'pl', 'py', 'rb', 'cgi', 'asp', 'aspx', 'jsp', 'jspx',
    'htaccess', 'htpasswd', 'html', 'htm', 'xhtml', 'svg', 'svgz', 'swf', 'jar',
  ];

  /**
   * Disallowed root-relative OS or internal Drupal directories.
   */
  private const DISALLOWED_RELATIVE_PREFIXES = [
    '/etc/',
    '/proc/',
    '/sys/',
    '/dev/',
    '/var/',
    '/usr/',
    '/bin/',
    '/sbin/',
    '/root/',
    '/home/',
    '/tmp/',
    '/core/',
    '/vendor/',
    '/sites/default/settings',
    '/sites/default/services',
    '/sites/default/files/php/',
    '/sites/default/files/config',
  ];

  /**
   * Expected image MIME types keyed by extension.
   */
  private const IMAGE_MIME_MAP = [
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'gif' => 'image/gif',
    'webp' => 'image/webp',
  ];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected FileSystemInterface $fileSystem,
    protected ImageFactory $imageFactory,
  ) {}

  /**
   * Returns the normalized extension allowlist from config.
   *
   * @return string[]
   *   Lowercase allowed file extensions.
   */
  public function getAllowedExtensions(): array {
    $raw = (string) ($this->configFactory->get('ee_media.settings')->get('allowed_extensions') ?: self::DEFAULT_ALLOWED_EXTENSIONS);
    $parts = preg_split('/[\s,]+/', strtolower(trim($raw))) ?: [];
    $extensions = [];
    foreach ($parts as $ext) {
      $ext = ltrim($ext, '.');
      if ($ext !== '' && preg_match('/^[a-z0-9]+$/', $ext) && !in_array($ext, self::DANGEROUS_EXTENSIONS, TRUE)) {
        $extensions[] = $ext;
      }
    }
    return array_values(array_unique($extensions));
  }

  /**
   * Returns the space-separated extension allowlist for Drupal validators.
   */
  public function getAllowedExtensionsString(): string {
    return implode(' ', $this->getAllowedExtensions());
  }

  /**
   * Returns the configured maximum upload size in bytes.
   */
  public function getConfiguredMaxFileSizeBytes(): int {
    $configured = (int) $this->configFactory->get('ee_media.settings')->get('max_file_size_bytes');
    return $configured > 0 ? $configured : self::DEFAULT_MAX_FILE_SIZE_BYTES;
  }

  /**
   * Returns the effective maximum upload size bounded by PHP runtime limits.
   */
  public function getEffectiveMaxFileSizeBytes(): int {
    $configured = $this->getConfiguredMaxFileSizeBytes();
    $phpLimit = (int) Environment::getUploadMaxSize();
    return $phpLimit > 0 ? min($configured, $phpLimit) : $configured;
  }

  /**
   * Returns a safe upload subdirectory name.
   */
  public function getUploadDirectory(): string {
    $raw = (string) ($this->configFactory->get('ee_media.settings')->get('upload_directory') ?: self::DEFAULT_UPLOAD_DIRECTORY);
    $segments = array_filter(explode('/', trim($raw, "/\\")), static function (string $segment): bool {
      return $segment !== '' && $segment !== '.' && $segment !== '..' && preg_match('/^[a-zA-Z0-9_-]+$/', $segment) === 1;
    });
    return $segments ? implode('/', $segments) : self::DEFAULT_UPLOAD_DIRECTORY;
  }

  /**
   * Returns whether plain http:// external URLs are permitted.
   */
  public function allowsHttpUrls(): bool {
    $setting = $this->configFactory->get('ee_media.settings')->get('allow_http_urls');
    return $setting === NULL ? TRUE : (bool) $setting;
  }

  /**
   * Maps a validated file extension to an ee_media file_type category.
   */
  public function detectFileType(string $extension): string {
    return self::EXTENSION_TYPE_MAP[strtolower($extension)] ?? 'other';
  }

  /**
   * Validates a File entity's filename, size, MIME type, and file header.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   List of validation errors; empty when valid.
   */
  public function validateFileEntity(FileInterface $file): array {
    $errors = [];
    $filename = (string) $file->getFilename();

    if ($filename === '' || str_contains($filename, "\0") || preg_match('#[/\\\\]#', $filename) || str_starts_with($filename, '.')) {
      $errors[] = $this->t('The uploaded filename is invalid.');
      return $errors;
    }

    if ($this->hasDangerousFilenameSegments($filename)) {
      $errors[] = $this->t('The uploaded filename contains a prohibited or executable extension.');
      return $errors;
    }

    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $allowed = $this->getAllowedExtensions();
    if ($ext === '' || !in_array($ext, $allowed, TRUE)) {
      $errors[] = $this->t('File extension .@ext is not allowed. Allowed extensions: @allowed.', [
        '@ext' => $ext ?: 'none',
        '@allowed' => implode(', ', $allowed),
      ]);
      return $errors;
    }

    $uri = (string) $file->getFileUri();
    $realpath = $this->fileSystem->realpath($uri);
    if ($realpath === FALSE || !is_file($realpath) || !is_readable($realpath)) {
      $errors[] = $this->t('The uploaded file could not be read for security verification.');
      return $errors;
    }

    $actualSize = @filesize($realpath);
    if ($actualSize === FALSE || $actualSize <= 0) {
      $errors[] = $this->t('Empty files cannot be uploaded.');
      return $errors;
    }

    $maxBytes = $this->getEffectiveMaxFileSizeBytes();
    if ($actualSize > $maxBytes) {
      $errors[] = $this->t('The file exceeds the maximum allowed size of @max MB.', [
        '@max' => number_format($maxBytes / 1048576, 2),
      ]);
      return $errors;
    }

    $contentError = $this->validateFileContent($realpath, $ext);
    if ($contentError !== NULL) {
      $errors[] = $contentError;
    }

    return $errors;
  }

  /**
   * Validates a File URL (external HTTP/HTTPS or root-relative path).
   *
   * Note: For external URLs, this validates URL syntax, protocol, and path
   * extension against the allowlist without fetching remote content.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   An error message if invalid, or NULL if valid.
   */
  public function validateFileUrl(string $url): ?TranslatableMarkup {
    $url = trim($url);
    if ($url === '') {
      return $this->t('File URL cannot be empty.');
    }

    if (strlen($url) > 2048) {
      return $this->t('File URL must not exceed 2048 characters.');
    }

    // Reject whitespace, control characters, null bytes, backslashes, or HTML quotes.
    if (preg_match('/[\x00-\x20\x7f\\\\<>"\'`]/', $url)) {
      return $this->t('File URL contains invalid characters or whitespace.');
    }

    // Reject protocol-relative URLs (//example.com/file.pdf) and /\ tricks.
    if (str_starts_with($url, '//') || str_starts_with($url, '/\\')) {
      return $this->t('Protocol-relative URLs are not allowed.');
    }

    // Check decoded forms for hidden traversal, control chars, or dangerous schemes.
    $decodedVariants = $this->decodeIteratively($url);
    foreach ($decodedVariants as $variant) {
      if (preg_match('/[\x00-\x1f\x7f\\\\]/', $variant)) {
        return $this->t('File URL contains invalid encoded characters.');
      }
      if (preg_match('/^\s*(javascript|data|vbscript|file|php|phar|ftp|mailto):/i', $variant)) {
        return $this->t('Unsupported or unsafe URL protocol.');
      }
    }

    // Branch 1: Root-relative path (starts with a single /).
    if (str_starts_with($url, '/')) {
      return $this->validateRootRelativePath($url);
    }

    // Branch 2: External URL (must explicitly use allowed HTTP/HTTPS scheme).
    return $this->validateExternalUrl($url);
  }

  /**
   * Validates a root-relative path such as /sites/default/files/image.jpg.
   */
  protected function validateRootRelativePath(string $path): ?TranslatableMarkup {
    // Reject colon before the first segment slash (e.g. /javascript:alert(1)).
    $trimmed = ltrim($path, '/');
    if ($trimmed === '') {
      return $this->t('Root-relative path must point to a valid file.');
    }
    if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $trimmed)) {
      return $this->t('Unsupported or unsafe URL protocol.');
    }

    if (!UrlHelper::isValid($path, FALSE)) {
      return $this->t('The root-relative path is malformed.');
    }

    $parts = parse_url('https://example.invalid' . $path);
    if ($parts === FALSE || empty($parts['path'])) {
      return $this->t('The root-relative path is malformed.');
    }

    $urlPath = $parts['path'];
    if ($this->pathHasTraversalOrDisallowedPrefix($urlPath, TRUE)) {
      return $this->t('Path traversal or restricted filesystem paths are not allowed.');
    }

    return $this->validatePathExtension($urlPath);
  }

  /**
   * Validates an external HTTP/HTTPS URL.
   */
  protected function validateExternalUrl(string $url): ?TranslatableMarkup {
    $parts = parse_url($url);
    if ($parts === FALSE || empty($parts['scheme']) || empty($parts['host'])) {
      return $this->t('Enter a valid HTTPS/HTTP URL or a root-relative path starting with /.');
    }

    $scheme = strtolower($parts['scheme']);
    $allowedSchemes = $this->allowsHttpUrls() ? ['https', 'http'] : ['https'];
    if (!in_array($scheme, $allowedSchemes, TRUE)) {
      return $this->allowsHttpUrls()
        ? $this->t('Only HTTP, HTTPS, and root-relative paths are allowed.')
        : $this->t('Only HTTPS URLs and root-relative paths are allowed.');
    }

    if (isset($parts['user']) || isset($parts['pass'])) {
      return $this->t('URLs containing embedded credentials are not allowed.');
    }

    if (!UrlHelper::isValid($url, TRUE) || filter_var($url, FILTER_VALIDATE_URL) === FALSE) {
      return $this->t('The URL %url is not valid.', ['%url' => $url]);
    }

    $urlPath = $parts['path'] ?? '';
    if ($urlPath === '' || $urlPath === '/') {
      return $this->t('The file URL must point to a file with an allowed extension.');
    }

    if ($this->pathHasTraversalOrDisallowedPrefix($urlPath, FALSE)) {
      return $this->t('Path traversal sequences are not allowed in the file URL.');
    }

    return $this->validatePathExtension($urlPath);
  }

  /**
   * Validates the file extension on a URL path component.
   */
  protected function validatePathExtension(string $urlPath): ?TranslatableMarkup {
    $decodedPath = $this->decodeIteratively($urlPath);
    $lastDecoded = end($decodedPath) ?: $urlPath;
    $basename = basename($lastDecoded);

    if ($basename === '' || str_starts_with($basename, '.')) {
      return $this->t('The file path must end with a valid filename and allowed extension.');
    }

    if ($this->hasDangerousFilenameSegments($basename)) {
      return $this->t('Executable or unsafe file extensions are not allowed.');
    }

    $ext = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
    $allowed = $this->getAllowedExtensions();
    if ($ext === '' || !in_array($ext, $allowed, TRUE)) {
      return $this->t('File extension .@ext is not allowed. Allowed extensions: @allowed.', [
        '@ext' => $ext ?: 'none',
        '@allowed' => implode(', ', $allowed),
      ]);
    }

    return NULL;
  }

  /**
   * Checks whether any decoded variant contains path traversal or OS prefixes.
   */
  protected function pathHasTraversalOrDisallowedPrefix(string $urlPath, bool $checkLocalPrefixes): bool {
    foreach ($this->decodeIteratively($urlPath) as $candidate) {
      if (str_contains($candidate, '\\') || str_contains($candidate, "\0")) {
        return TRUE;
      }
      $segments = explode('/', $candidate);
      foreach ($segments as $segment) {
        $normalized = trim($segment);
        if ($normalized === '.' || $normalized === '..') {
          return TRUE;
        }
      }
      if ($checkLocalPrefixes) {
        $lower = strtolower($candidate);
        foreach (self::DISALLOWED_RELATIVE_PREFIXES as $prefix) {
          if (str_starts_with($lower, $prefix)) {
            return TRUE;
          }
        }
      }
    }
    return FALSE;
  }

  /**
   * Checks for dangerous extensions in any segment of a filename.
   */
  protected function hasDangerousFilenameSegments(string $filename): bool {
    $base = basename($filename);
    $parts = explode('.', strtolower($base));
    if (count($parts) < 2) {
      return TRUE;
    }
    // Check all segments after the base stem (including intermediate & final).
    for ($i = 1; $i < count($parts); $i++) {
      if (in_array($parts[$i], self::DANGEROUS_EXTENSIONS, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Verifies actual file magic bytes and MIME type against the extension.
   */
  protected function validateFileContent(string $realpath, string $ext): ?TranslatableMarkup {
    $handle = @fopen($realpath, 'rb');
    if ($handle === FALSE) {
      return $this->t('Unable to inspect uploaded file contents.');
    }
    $head = (string) fread($handle, 8192);
    fclose($handle);

    // Reject executables and active server scripts regardless of extension.
    if ($this->containsExecutableOrScriptSignature($head)) {
      return $this->t('The uploaded file contains executable or script content and was rejected.');
    }

    // Image verification via Drupal ImageFactory (GD/getimagesize).
    if (isset(self::IMAGE_MIME_MAP[$ext])) {
      $image = $this->imageFactory->get($realpath);
      if (!$image->isValid()) {
        return $this->t('The uploaded file is not a valid @ext image.', ['@ext' => strtoupper($ext)]);
      }
      $detectedMime = strtolower((string) $image->getMimeType());
      if ($detectedMime !== self::IMAGE_MIME_MAP[$ext]) {
        return $this->t('The image contents (@mime) do not match the .@ext file extension.', [
          '@mime' => $detectedMime ?: 'unknown',
          '@ext' => $ext,
        ]);
      }
      return NULL;
    }

    $finfoMime = $this->detectMimeFromContent($realpath);

    if ($ext === 'pdf') {
      if (!str_contains(substr($head, 0, 1024), '%PDF-')) {
        return $this->t('The uploaded file does not appear to be a valid PDF document.');
      }
      if ($finfoMime !== NULL && !in_array($finfoMime, ['application/pdf', 'application/x-pdf'], TRUE)) {
        return $this->t('The file content MIME type (@mime) does not match PDF.', ['@mime' => $finfoMime]);
      }
      return NULL;
    }

    if ($ext === 'doc' || $ext === 'xls') {
      // Legacy Microsoft Office OLE2 Compound File Binary Format header.
      if (!str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
        return $this->t('The uploaded file does not match the expected @ext binary document format.', [
          '@ext' => strtoupper($ext),
        ]);
      }
      $allowedLegacyMimes = [
        'application/msword',
        'application/vnd.ms-excel',
        'application/vnd.ms-office',
        'application/cdfv2',
        'application/octet-stream',
      ];
      if ($finfoMime !== NULL && !in_array($finfoMime, $allowedLegacyMimes, TRUE)) {
        return $this->t('The file content MIME type (@mime) does not match .@ext.', [
          '@mime' => $finfoMime,
          '@ext' => $ext,
        ]);
      }
      return NULL;
    }

    if ($ext === 'docx' || $ext === 'xlsx') {
      // OOXML documents are ZIP archives starting with PK\x03\x04.
      if (!str_starts_with($head, "PK\x03\x04")) {
        return $this->t('The uploaded file does not match the expected @ext archive format.', [
          '@ext' => strtoupper($ext),
        ]);
      }
      $allowedOoxmlMimes = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/zip',
        'application/x-zip-compressed',
        'application/octet-stream',
      ];
      if ($finfoMime !== NULL && !in_array($finfoMime, $allowedOoxmlMimes, TRUE)) {
        return $this->t('The file content MIME type (@mime) does not match .@ext.', [
          '@mime' => $finfoMime,
          '@ext' => $ext,
        ]);
      }
      if (class_exists(\ZipArchive::class)) {
        $zip = new \ZipArchive();
        if ($zip->open($realpath) !== TRUE) {
          return $this->t('The uploaded @ext file could not be verified as a valid archive.', ['@ext' => strtoupper($ext)]);
        }
        $hasContentTypes = $zip->locateName('[Content_Types].xml') !== FALSE;
        $requiredPart = $ext === 'docx' ? 'word/document.xml' : 'xl/workbook.xml';
        $hasRequiredPart = $zip->locateName($requiredPart) !== FALSE;
        $zip->close();
        if (!$hasContentTypes || !$hasRequiredPart) {
          return $this->t('The uploaded file is not a valid @ext document.', ['@ext' => strtoupper($ext)]);
        }
      }
      return NULL;
    }

    return $this->t('Unsupported file type for upload verification.');
  }

  /**
   * Detects MIME type strictly from file contents using finfo.
   */
  protected function detectMimeFromContent(string $realpath): ?string {
    if (!class_exists(\finfo::class)) {
      return NULL;
    }
    try {
      $finfo = new \finfo(FILEINFO_MIME_TYPE);
      $mime = $finfo->file($realpath);
      return is_string($mime) ? strtolower($mime) : NULL;
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Checks file header bytes for executables, scripts, PHP, or HTML payloads.
   */
  protected function containsExecutableOrScriptSignature(string $head): bool {
    if (
      str_starts_with($head, 'MZ') ||
      str_starts_with($head, "\x7FELF") ||
      str_starts_with($head, "\xFE\xED\xFA\xCE") ||
      str_starts_with($head, "\xFE\xED\xFA\xCF") ||
      str_starts_with($head, "\xCF\xFA\xED\xFE") ||
      str_starts_with($head, '#!')
    ) {
      return TRUE;
    }

    $trimmedLower = ltrim(strtolower($head));
    if (
      str_contains($trimmedLower, '<?php') ||
      str_starts_with($trimmedLower, '<?=') ||
      str_starts_with($trimmedLower, '<html') ||
      str_starts_with($trimmedLower, '<!doctype html') ||
      str_starts_with($trimmedLower, '<script') ||
      str_starts_with($trimmedLower, '<svg')
    ) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * URL-decodes a string iteratively up to 3 times to uncover double-encoding.
   *
   * @return string[]
   *   Original string plus decoded steps.
   */
  protected function decodeIteratively(string $value): array {
    $variants = [$value];
    $current = $value;
    for ($i = 0; $i < 3; $i++) {
      $next = rawurldecode($current);
      if ($next === $current) {
        break;
      }
      $variants[] = $next;
      $current = $next;
    }
    return $variants;
  }

}
