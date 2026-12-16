<?php

declare(strict_types=1);

namespace Drupal\ee_media\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\ee_media\Service\MediaValidationService;
use Drupal\file\FileInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Controller for EE Media REST API and Admin UI.
 *
 * API endpoints:
 *   GET /api/media                          -- list public active assets
 *   GET /api/media/{id}                     -- single public active asset by ID
 *   GET /api/media/module/{module_ref}      -- public active assets by module
 *
 * Admin routes:
 *   /admin/ee-gndec/media                   -- list & manage all assets
 */
class EeMediaController extends ControllerBase {

  /**
   * Allowed owning module filters.
   */
  private const VALID_MODULES = [
    'ee_notices',
    'ee_events',
    'ee_research',
    'ee_labs',
    'general',
  ];

  /**
   * Allowed file type filters.
   */
  private const VALID_TYPES = [
    'pdf',
    'image',
    'document',
    'spreadsheet',
    'other',
  ];

  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected MediaValidationService $mediaValidation,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('datetime.time'),
      $container->get('entity_type.manager'),
      $container->get('ee_media.validation'),
    );
  }

  /**
   * Returns a JsonResponse with cache and CORS headers.
   */
  private function json(mixed $data, int $status = 200): JsonResponse {
    $response = new JsonResponse($data, $status);
    $response->headers->set('Access-Control-Allow-Origin', '*');
    $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate');
    return $response;
  }

  /**
   * Fetches a single public, active asset row from the database.
   */
  private function fetchPublicOne(int $id): ?object {
    $row = $this->database
      ->select('ee_media_assets', 'm')
      ->fields('m')
      ->condition('m.id', $id)
      ->condition('m.status', 1)
      ->condition('m.is_public', 1)
      ->execute()
      ->fetchObject();

    return $row ?: NULL;
  }

  /**
   * Checks whether an asset row may be exposed through the public API.
   */
  private function isAssetPubliclyAccessible(object $row): bool {
    if ((int) $row->status !== 1 || (int) $row->is_public !== 1) {
      return FALSE;
    }

    if ($this->mediaValidation->validateFileUrl((string) $row->file_url) !== NULL) {
      return FALSE;
    }

    $fid = (int) ($row->fid ?? 0);
    if ($fid > 0) {
      $file = $this->entityTypeManager->getStorage('file')->load($fid);
      if (!$file instanceof FileInterface || $file->isTemporary() || !$file->access('download', $this->currentUser())) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Formats a DB row as a clean public API array without internal metadata.
   */
  private function formatAsset(object $row): array {
    return [
      'id'            => (int) $row->id,
      'title'         => (string) $row->title,
      'description'   => $row->description,
      'file_url'      => (string) $row->file_url,
      'file_type'     => (string) $row->file_type,
      'file_size_kb'  => (int) $row->file_size_kb,
      'module_ref'    => (string) $row->module_ref,
      'ref_id'        => (int) $row->ref_id,
      'tags'          => $row->tags ? array_map('trim', explode(',', (string) $row->tags)) : [],
      'is_public'     => (bool) $row->is_public,
      'created'       => (int) $row->created,
      'created_human' => date('d M Y', (int) $row->created),
    ];
  }

  /**
   * Safely reads a scalar query parameter, distinguishing non-scalar inputs.
   *
   * @return array{present: bool, valid: bool, value: string}
   */
  private function readQueryScalar(Request $request, string $key): array {
    $all = $request->query->all();
    if (!array_key_exists($key, $all)) {
      return ['present' => FALSE, 'valid' => TRUE, 'value' => ''];
    }
    $raw = $all[$key];
    if ($raw === NULL) {
      return ['present' => TRUE, 'valid' => TRUE, 'value' => ''];
    }
    if (!is_scalar($raw)) {
      return ['present' => TRUE, 'valid' => FALSE, 'value' => ''];
    }
    return ['present' => TRUE, 'valid' => TRUE, 'value' => (string) $raw];
  }

  /**
   * Parses and validates a positive integer limit query parameter.
   */
  private function parseLimit(Request $request, int $default, int $max): ?int {
    $param = $this->readQueryScalar($request, 'limit');
    if (!$param['present']) {
      return $default;
    }
    if (!$param['valid'] || !ctype_digit($param['value'])) {
      return NULL;
    }
    $limit = (int) $param['value'];
    if ($limit < 1) {
      return NULL;
    }
    return min($limit, $max);
  }

  // -- Public JSON API -------------------------------------------------------

  /**
   * GET /api/media
   *
   * Query params:
   *   ?module_ref=ee_notices|ee_events|ee_research|ee_labs|general
   *   ?file_type=pdf|image|document|spreadsheet|other
   *   ?limit=20   (default 20, max 100)
   *   ?tags=syllabus  (partial match against tags field)
   */
  public function list(Request $request): JsonResponse {
    $limit = $this->parseLimit($request, 20, 100);
    if ($limit === NULL) {
      return $this->json(['status' => 'error', 'message' => 'Invalid limit parameter.'], 400);
    }

    $moduleParam = $this->readQueryScalar($request, 'module_ref');
    if (!$moduleParam['valid'] || ($moduleParam['value'] !== '' && !in_array($moduleParam['value'], self::VALID_MODULES, TRUE))) {
      return $this->json(['status' => 'error', 'message' => 'Invalid module_ref parameter.'], 400);
    }

    $typeParam = $this->readQueryScalar($request, 'file_type');
    if (!$typeParam['valid'] || ($typeParam['value'] !== '' && !in_array($typeParam['value'], self::VALID_TYPES, TRUE))) {
      return $this->json(['status' => 'error', 'message' => 'Invalid file_type parameter.'], 400);
    }

    $tagParam = $this->readQueryScalar($request, 'tags');
    if (!$tagParam['valid']) {
      return $this->json(['status' => 'error', 'message' => 'Invalid tags parameter.'], 400);
    }

    $query = $this->database->select('ee_media_assets', 'm')
      ->fields('m')
      ->condition('m.status', 1)
      ->condition('m.is_public', 1)
      ->orderBy('m.created', 'DESC');

    if ($moduleParam['value'] !== '') {
      $query->condition('m.module_ref', $moduleParam['value']);
    }

    if ($typeParam['value'] !== '') {
      $query->condition('m.file_type', $typeParam['value']);
    }

    $tag = trim($tagParam['value']);
    if ($tag !== '') {
      $query->condition('m.tags', '%' . $this->database->escapeLike($tag) . '%', 'LIKE');
    }

    $query->range(0, $limit);

    $rows = array_values(array_filter(
      $query->execute()->fetchAll(),
      fn(object $row): bool => $this->isAssetPubliclyAccessible($row),
    ));
    $assets = array_map([$this, 'formatAsset'], $rows);

    return $this->json([
      'status' => 'ok',
      'count'  => count($assets),
      'assets' => $assets,
    ]);
  }

  /**
   * GET /api/media/{id}
   */
  public function single(int $id, Request $request): JsonResponse {
    $row = $this->fetchPublicOne($id);
    if (!$row || !$this->isAssetPubliclyAccessible($row)) {
      return $this->json(['status' => 'error', 'message' => 'Media asset not found.'], 404);
    }
    return $this->json(['status' => 'ok', 'asset' => $this->formatAsset($row)]);
  }

  /**
   * GET /api/media/module/{module_ref}
   *
   * Returns public active assets for a given module.
   * Also supports ?ref_id=N to narrow to a specific record.
   */
  public function byModule(string $module_ref, Request $request): JsonResponse {
    if (!in_array($module_ref, self::VALID_MODULES, TRUE)) {
      return $this->json(['status' => 'error', 'message' => 'Unknown module reference.'], 400);
    }

    $limit = $this->parseLimit($request, 50, 200);
    if ($limit === NULL) {
      return $this->json(['status' => 'error', 'message' => 'Invalid limit parameter.'], 400);
    }

    $refIdParam = $this->readQueryScalar($request, 'ref_id');
    if (!$refIdParam['valid'] || ($refIdParam['present'] && $refIdParam['value'] !== '' && !ctype_digit($refIdParam['value']))) {
      return $this->json(['status' => 'error', 'message' => 'Invalid ref_id parameter.'], 400);
    }

    $query = $this->database->select('ee_media_assets', 'm')
      ->fields('m')
      ->condition('m.status', 1)
      ->condition('m.is_public', 1)
      ->condition('m.module_ref', $module_ref)
      ->orderBy('m.created', 'DESC');

    if ($refIdParam['present'] && $refIdParam['value'] !== '') {
      $query->condition('m.ref_id', (int) $refIdParam['value']);
    }

    $query->range(0, $limit);

    $rows = array_values(array_filter(
      $query->execute()->fetchAll(),
      fn(object $row): bool => $this->isAssetPubliclyAccessible($row),
    ));
    $assets = array_map([$this, 'formatAsset'], $rows);

    return $this->json([
      'status'     => 'ok',
      'module_ref' => $module_ref,
      'count'      => count($assets),
      'assets'     => $assets,
    ]);
  }

  // -- Admin UI --------------------------------------------------------------

  /**
   * Admin listing page for all media assets.
   */
  public function adminList(): array {
    $rows = $this->database->select('ee_media_assets', 'm')
      ->fields('m')
      ->orderBy('m.created', 'DESC')
      ->execute()
      ->fetchAll();

    $header = [
      'ID',
      'Title',
      'Type',
      'Source',
      'Module',
      'File Size',
      'Public',
      'Status',
      'Uploaded',
      'Operations',
    ];

    $typeIcons = [
      'pdf'         => '📄',
      'image'       => '🖼️',
      'document'    => '📝',
      'spreadsheet' => '📊',
      'other'       => '📁',
    ];

    $tableRows = [];
    foreach ($rows as $row) {
      $icon = $typeIcons[$row->file_type] ?? '📁';
      $sourceLabel = !empty($row->fid) ? $this->t('Uploaded (#@fid)', ['@fid' => (int) $row->fid]) : $this->t('URL');
      $tableRows[] = [
        (int) $row->id,
        (string) $row->title,
        $icon . ' ' . strtoupper((string) $row->file_type),
        $sourceLabel,
        str_replace('_', ' ', ucfirst((string) $row->module_ref)),
        $row->file_size_kb ? ((int) $row->file_size_kb) . ' KB' : '—',
        $row->is_public ? '✅ Yes' : '🔒 No',
        $row->status ? '✅ Active' : '⏸ Archived',
        date('d M Y', (int) $row->created),
        [
          'data' => [
            '#type'  => 'operations',
            '#links' => [
              'edit' => [
                'title' => $this->t('Edit'),
                'url'   => Url::fromRoute('ee_media.admin.edit', ['id' => (int) $row->id]),
              ],
              'delete' => [
                'title' => $this->t('Delete'),
                'url'   => Url::fromRoute('ee_media.admin.delete', ['id' => (int) $row->id]),
              ],
            ],
          ],
        ],
      ];
    }

    $build['add_link'] = [
      '#type'       => 'link',
      '#title'      => $this->t('+ Add Media Asset'),
      '#url'        => Url::fromRoute('ee_media.admin.add'),
      '#attributes' => ['class' => ['button', 'button--primary']],
    ];

    $build['description'] = [
      '#markup' => '<p>' . $this->t(
        'This module centralizes all PDF and image attachments for the EE GNDEC website. Assets stored here are referenced by the <strong>Notices</strong>, <strong>Events</strong>, <strong>Publications</strong>, and <strong>Labs</strong> modules via the <em>module_ref</em> and <em>ref_id</em> fields.'
      ) . '</p>',
    ];

    $build['table'] = [
      '#type'   => 'table',
      '#header' => $header,
      '#rows'   => $tableRows,
      '#empty'  => $this->t('No media assets found. Add one above.'),
    ];

    $build['api_info'] = [
      '#markup' => '<p><strong>' . $this->t('API Endpoints:') . '</strong><br>'
        . '<code>GET /api/media</code> — ' . $this->t('public active assets') . '<br>'
        . '<code>GET /api/media/{id}</code> — ' . $this->t('single public active asset') . '<br>'
        . '<code>GET /api/media/module/{module_ref}</code> — ' . $this->t('public active assets by module') . '<br>'
        . $this->t('Supports query params: ?module_ref=, ?file_type=, ?tags=, ?limit=') . '</p>',
    ];

    $build['#cache'] = ['max-age' => 0];

    return $build;
  }

}
