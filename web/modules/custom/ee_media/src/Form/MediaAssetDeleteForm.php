<?php

declare(strict_types=1);

namespace Drupal\ee_media\Form;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\file\FileUsage\FileUsageInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirmation form for deleting an EE Media asset.
 */
class MediaAssetDeleteForm extends ConfirmFormBase {

  /**
   * The asset record being deleted.
   */
  protected ?object $asset = NULL;

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileUsageInterface $fileUsage,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('entity_type.manager'),
      $container->get('file.usage'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ee_media_asset_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $id = NULL): array {
    if ($id === NULL) {
      throw new NotFoundHttpException();
    }

    $asset = $this->database->select('ee_media_assets', 'm')
      ->fields('m', ['id', 'title', 'fid'])
      ->condition('m.id', $id)
      ->execute()
      ->fetchObject();

    if (!$asset) {
      throw new NotFoundHttpException();
    }

    $this->asset = $asset;
    $form_state->set('asset_id', (int) $asset->id);

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Are you sure you want to delete media asset %title?', [
      '%title' => $this->asset ? $this->asset->title : '',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('ee_media.admin.list');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = (int) $form_state->get('asset_id');
    $asset = $this->database->select('ee_media_assets', 'm')
      ->fields('m', ['id', 'title', 'fid'])
      ->condition('m.id', $id)
      ->execute()
      ->fetchObject();

    if ($asset) {
      $this->database->delete('ee_media_assets')
        ->condition('id', $id)
        ->execute();

      $fid = (int) ($asset->fid ?? 0);
      if ($fid > 0) {
        $file = $this->entityTypeManager->getStorage('file')->load($fid);
        if ($file) {
          $this->fileUsage->delete($file, 'ee_media', 'ee_media_asset', (string) $id, 0);
          if (empty($this->fileUsage->listUsage($file))) {
            $file->delete();
          }
        }
      }

      $this->messenger()->addStatus($this->t('Media asset #@id (%title) has been deleted.', [
        '@id' => $id,
        '%title' => $asset->title,
      ]));
    }

    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
