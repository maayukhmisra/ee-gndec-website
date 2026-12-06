<?php

declare(strict_types=1);

namespace Drupal\ee_media\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\Url;
use Drupal\ee_media\Service\MediaValidationService;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Admin form to Add or Edit a Media Asset.
 *
 * Used at:
 *   /admin/ee-gndec/media/add
 *   /admin/ee-gndec/media/{id}/edit
 *
 * Supports managed file uploads and validated external/root-relative URLs.
 */
class MediaAssetForm extends FormBase {

  /**
   * Valid owning module options.
   */
  private const VALID_MODULES = [
    'general',
    'ee_notices',
    'ee_events',
    'ee_research',
    'ee_labs',
  ];

  /**
   * Valid file type options.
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
    protected FileSystemInterface $fileSystem,
    protected FileRepositoryInterface $fileRepository,
    protected FileUsageInterface $fileUsage,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected StreamWrapperManagerInterface $streamWrapperManager,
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
      $container->get('file_system'),
      $container->get('file.repository'),
      $container->get('file.usage'),
      $container->get('file_url_generator'),
      $container->get('stream_wrapper_manager'),
      $container->get('ee_media.validation'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ee_media_asset_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $id = NULL): array {
    $asset = NULL;
    if ($id !== NULL) {
      $asset = $this->database
        ->select('ee_media_assets', 'm')
        ->fields('m')
        ->condition('m.id', $id)
        ->execute()
        ->fetchObject();

      if (!$asset) {
        throw new NotFoundHttpException();
      }
    }

    $form_state->set('asset_id', $id);
    $form_state->set('existing_asset', $asset);

    $form['title'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Asset Title'),
      '#required'      => TRUE,
      '#maxlength'     => 512,
      '#default_value' => $asset ? $asset->title : '',
      '#placeholder'   => 'e.g. Mid-Semester Exam Schedule Nov 2024 (PDF)',
      '#description'   => $this->t('A clear, descriptive title for this media asset.'),
    ];

    $form['description'] = [
      '#type'          => 'textarea',
      '#title'         => $this->t('Description (optional)'),
      '#rows'          => 4,
      '#default_value' => $asset ? $asset->description : '',
      '#placeholder'   => 'Brief description of this file...',
    ];

    $allowedExtensions = $this->mediaValidation->getAllowedExtensionsString();
    $allowedArray = $this->mediaValidation->getAllowedExtensions();
    $effectiveMaxBytes = $this->mediaValidation->getEffectiveMaxFileSizeBytes();
    $maxSizeDisplay = number_format($effectiveMaxBytes / 1048576, 2);

    $defaultFids = [];
    if ($asset && !empty($asset->fid)) {
      $existingFile = $this->entityTypeManager->getStorage('file')->load((int) $asset->fid);
      if ($existingFile instanceof FileInterface) {
        $defaultFids = [(int) $existingFile->id()];
      }
    }

    $form['uploaded_file'] = [
      '#type'              => 'managed_file',
      '#title'             => $this->t('Upload Media File'),
      '#upload_location'   => 'temporary://',
      '#upload_validators' => [
        'FileExtension'      => ['extensions' => $allowedExtensions],
        'FileSizeLimit'      => ['fileLimit' => $effectiveMaxBytes],
        'EeMediaFileContent' => [],
      ],
      '#accept'            => '.' . implode(',.', $allowedArray),
      '#default_value'     => $defaultFids,
      '#description'       => $this->t('Upload a file directly (allowed: @ext; max size: @max MB). Or leave empty and provide a File URL below.', [
        '@ext' => implode(', ', $allowedArray),
        '@max' => $maxSizeDisplay,
      ]),
    ];

    $form['file_url'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('File URL (if not uploading a file)'),
      '#required'      => FALSE,
      '#maxlength'     => 2048,
      '#default_value' => $asset ? $asset->file_url : '',
      '#placeholder'   => 'https://example.com/files/document.pdf or /sites/default/files/media/document.pdf',
      '#description'   => $this->t('Full HTTPS/HTTP URL or root-relative path starting with <code>/</code> (e.g. <code>/sites/default/files/media/filename.pdf</code>). Leave blank when uploading a file above.'),
    ];

    $form['file_type'] = [
      '#type'          => 'select',
      '#title'         => $this->t('File Type'),
      '#required'      => TRUE,
      '#options'       => [
        'pdf'         => $this->t('PDF Document'),
        'image'       => $this->t('Image (JPG / PNG / WebP / GIF)'),
        'document'    => $this->t('Word Document (DOC / DOCX)'),
        'spreadsheet' => $this->t('Excel Spreadsheet (XLS / XLSX)'),
        'other'       => $this->t('Other'),
      ],
      '#default_value' => $asset ? $asset->file_type : 'pdf',
      '#description'   => $this->t('Detected automatically when uploading a file.'),
    ];

    $form['file_size_kb'] = [
      '#type'          => 'number',
      '#title'         => $this->t('File Size (KB)'),
      '#min'           => 0,
      '#default_value' => $asset ? (int) $asset->file_size_kb : 0,
      '#description'   => $this->t('Calculated automatically for uploaded files. Enter 0 if unknown for external URLs.'),
    ];

    $form['module_ref'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Owning Module'),
      '#required'      => TRUE,
      '#options'       => [
        'general'     => $this->t('General / Department'),
        'ee_notices'  => $this->t('Notices'),
        'ee_events'   => $this->t('Events'),
        'ee_research' => $this->t('Research & Publications'),
        'ee_labs'     => $this->t('Labs & Facilities'),
      ],
      '#default_value' => $asset ? $asset->module_ref : 'general',
      '#description'   => $this->t('Which module this asset belongs to. Use "General" for standalone department documents.'),
    ];

    $form['ref_id'] = [
      '#type'          => 'number',
      '#title'         => $this->t('Reference Record ID (optional)'),
      '#min'           => 0,
      '#default_value' => $asset ? (int) $asset->ref_id : 0,
      '#description'   => $this->t('If this asset is attached to a specific notice / event / publication / lab, enter its ID here. Leave 0 for standalone assets.'),
    ];

    $form['tags'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Tags (optional)'),
      '#maxlength'     => 1024,
      '#default_value' => $asset ? $asset->tags : '',
      '#placeholder'   => 'e.g. syllabus,2024,btech,exam',
      '#description'   => $this->t('Comma-separated keywords for search and filtering.'),
    ];

    $form['is_public'] = [
      '#type'          => 'checkbox',
      '#title'         => $this->t('Make this asset publicly visible via the API'),
      '#default_value' => $asset ? (int) $asset->is_public : 1,
    ];

    $form['status'] = [
      '#type'          => 'radios',
      '#title'         => $this->t('Status'),
      '#required'      => TRUE,
      '#options'       => [
        1 => $this->t('Active'),
        0 => $this->t('Archived'),
      ],
      '#default_value' => $asset ? (int) $asset->status : 1,
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type'       => 'submit',
      '#value'      => $id !== NULL ? $this->t('Update Asset') : $this->t('Save Asset'),
      '#attributes' => ['class' => ['button', 'button--primary']],
    ];
    $form['actions']['cancel'] = [
      '#type'       => 'link',
      '#title'      => $this->t('Cancel'),
      '#url'        => Url::fromRoute('ee_media.admin.list'),
      '#attributes' => ['class' => ['button']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $title = trim((string) $form_state->getValue('title', ''));
    if ($title === '') {
      $form_state->setErrorByName('title', $this->t('Asset title cannot be blank.'));
    }

    if (!in_array($form_state->getValue('module_ref'), self::VALID_MODULES, TRUE)) {
      $form_state->setErrorByName('module_ref', $this->t('Invalid owning module selected.'));
    }

    if (!in_array($form_state->getValue('file_type'), self::VALID_TYPES, TRUE)) {
      $form_state->setErrorByName('file_type', $this->t('Invalid file type selected.'));
    }

    if ((int) $form_state->getValue('ref_id', 0) < 0) {
      $form_state->setErrorByName('ref_id', $this->t('Reference record ID must be 0 or greater.'));
    }

    if ((int) $form_state->getValue('file_size_kb', 0) < 0) {
      $form_state->setErrorByName('file_size_kb', $this->t('File size must be 0 or greater.'));
    }

    $fids = array_values(array_filter(array_map('intval', (array) $form_state->getValue('uploaded_file', []))));
    $fileUrl = trim((string) $form_state->getValue('file_url', ''));
    $existingAsset = $form_state->get('existing_asset');
    $oldFid = $existingAsset ? (int) ($existingAsset->fid ?? 0) : 0;
    $oldFileUrl = $existingAsset ? (string) $existingAsset->file_url : '';

    // Do not pile on a missing-source error if ManagedFile already failed upload validation.
    if (empty($fids) && $form_state->getError($form['uploaded_file'])) {
      return;
    }

    if (empty($fids) && $fileUrl === '') {
      $form_state->setErrorByName('uploaded_file', $this->t('Please upload a file or provide a File URL.'));
      $form_state->setErrorByName('file_url', $this->t('Provide a File URL if no file is uploaded.'));
      return;
    }

    if (!empty($fids)) {
      $newFid = (int) reset($fids);
      $file = $this->entityTypeManager->getStorage('file')->load($newFid);
      if (!$file instanceof FileInterface) {
        $form_state->setErrorByName('uploaded_file', $this->t('The selected file could not be loaded.'));
        return;
      }

      foreach ($this->mediaValidation->validateFileEntity($file) as $error) {
        $form_state->setErrorByName('uploaded_file', $error);
      }

      if ($fileUrl !== '') {
        $generatedUrl = $this->fileUrlGenerator->generateString($file->getFileUri());
        $matchesExisting = ($oldFid > 0 && $fileUrl === $oldFileUrl) || ($fileUrl === $generatedUrl);
        if (!$matchesExisting) {
          $form_state->setErrorByName('file_url', $this->t('Remove the uploaded file to enter a custom File URL, or leave File URL blank to use the uploaded file.'));
        }
      }
      return;
    }

    // No uploaded file; validate the entered File URL.
    if ($oldFid > 0 && $fileUrl === $oldFileUrl) {
      $form_state->setErrorByName('file_url', $this->t('The previously uploaded file was removed. Upload a new file or provide a different File URL.'));
      return;
    }

    $urlError = $this->mediaValidation->validateFileUrl($fileUrl);
    if ($urlError !== NULL) {
      $form_state->setErrorByName('file_url', $urlError);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = $form_state->get('asset_id');
    $existingAsset = $form_state->get('existing_asset');
    $oldFid = $existingAsset ? (int) ($existingAsset->fid ?? 0) : 0;
    $now = $this->time->getRequestTime();

    $tagsRaw = trim((string) $form_state->getValue('tags', ''));
    if ($tagsRaw !== '') {
      $tagList = array_filter(array_map('trim', explode(',', strtolower($tagsRaw))), static fn(string $t): bool => $t !== '');
      $tags = $tagList ? implode(',', $tagList) : NULL;
    }
    else {
      $tags = NULL;
    }

    $isPublic = (int) $form_state->getValue('is_public') ? 1 : 0;
    $status = (int) $form_state->getValue('status') ? 1 : 0;
    $fids = array_values(array_filter(array_map('intval', (array) $form_state->getValue('uploaded_file', []))));
    $newFid = !empty($fids) ? (int) reset($fids) : 0;

    $fileUrl = trim((string) $form_state->getValue('file_url', ''));
    $fileType = (string) $form_state->getValue('file_type');
    $fileSizeKb = max(0, (int) $form_state->getValue('file_size_kb', 0));
    $managedFile = NULL;

    if ($newFid > 0) {
      $fileStorage = $this->entityTypeManager->getStorage('file');
      $managedFile = $fileStorage->load($newFid);
      if ($managedFile instanceof FileInterface) {
        $targetScheme = (!$isPublic && $this->streamWrapperManager->isValidScheme('private')) ? 'private://' : 'public://';
        $targetDir = $targetScheme . $this->mediaValidation->getUploadDirectory();
        $currentDir = $this->fileSystem->dirname($managedFile->getFileUri());

        if ($managedFile->isTemporary() || $currentDir !== $targetDir) {
          if (!$this->fileSystem->prepareDirectory($targetDir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
            $this->messenger()->addError($this->t('Unable to prepare upload destination directory.'));
            return;
          }
          try {
            $safeFilename = basename((string) $managedFile->getFilename());
            $managedFile = $this->fileRepository->move($managedFile, $targetDir . '/' . $safeFilename, FileExists::Rename);
            $newFid = (int) $managedFile->id();
          }
          catch (FileException $e) {
            $this->logger('ee_media')->error('Failed to store uploaded media file: @message', ['@message' => $e->getMessage()]);
            $this->messenger()->addError($this->t('Failed to save the uploaded file safely.'));
            return;
          }
        }

        $fileUrl = $this->fileUrlGenerator->generateString($managedFile->getFileUri());
        $sizeBytes = (int) $managedFile->getSize();
        $fileSizeKb = $sizeBytes > 0 ? max(1, (int) ceil($sizeBytes / 1024)) : 0;
        $ext = strtolower(pathinfo((string) $managedFile->getFilename(), PATHINFO_EXTENSION));
        $fileType = $this->mediaValidation->detectFileType($ext);
      }
      else {
        $this->messenger()->addError($this->t('The uploaded file could not be loaded for saving.'));
        return;
      }
    }

    $fields = [
      'title'        => trim((string) $form_state->getValue('title')),
      'description'  => trim((string) $form_state->getValue('description', '')) ?: NULL,
      'file_url'     => $fileUrl,
      'file_type'    => $fileType,
      'file_size_kb' => $fileSizeKb,
      'module_ref'   => (string) $form_state->getValue('module_ref'),
      'ref_id'       => max(0, (int) $form_state->getValue('ref_id', 0)),
      'fid'          => $newFid,
      'tags'         => $tags,
      'is_public'    => $isPublic,
      'status'       => $status,
    ];

    if ($id !== NULL) {
      $this->database->update('ee_media_assets')
        ->fields($fields)
        ->condition('id', $id)
        ->execute();
      $assetId = (int) $id;
      $this->messenger()->addStatus($this->t('Media asset updated successfully.'));
    }
    else {
      $fields['created'] = $now;
      $fields['uid'] = (int) $this->currentUser()->id();
      $assetId = (int) $this->database->insert('ee_media_assets')
        ->fields($fields)
        ->execute();
      $this->messenger()->addStatus($this->t('Media asset added successfully.'));
    }

    if ($managedFile instanceof FileInterface && $newFid !== $oldFid) {
      $this->fileUsage->add($managedFile, 'ee_media', 'ee_media_asset', (string) $assetId);
    }

    if ($oldFid > 0 && $oldFid !== $newFid) {
      $oldFile = $this->entityTypeManager->getStorage('file')->load($oldFid);
      if ($oldFile instanceof FileInterface) {
        $this->fileUsage->delete($oldFile, 'ee_media', 'ee_media_asset', (string) $assetId, 0);
        if (empty($this->fileUsage->listUsage($oldFile))) {
          $oldFile->delete();
        }
      }
    }

    $form_state->setRedirectUrl(Url::fromRoute('ee_media.admin.list'));
  }

}
