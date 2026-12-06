<?php

declare(strict_types=1);

namespace Drupal\ee_media\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Validates uploaded EE Media file contents, MIME type, and filename safety.
 */
#[Constraint(
  id: 'EeMediaFileContent',
  label: new TranslatableMarkup('EE Media File Content', [], ['context' => 'Validation']),
  type: 'file'
)]
class EeMediaFileContentConstraint extends SymfonyConstraint {

}
