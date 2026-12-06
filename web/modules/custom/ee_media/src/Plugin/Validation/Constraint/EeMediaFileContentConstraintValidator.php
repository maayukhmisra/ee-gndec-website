<?php

declare(strict_types=1);

namespace Drupal\ee_media\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\ee_media\Service\MediaValidationService;
use Drupal\file\Plugin\Validation\Constraint\BaseFileConstraintValidator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validator for the EeMediaFileContentConstraint.
 */
class EeMediaFileContentConstraintValidator extends BaseFileConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    protected MediaValidationService $mediaValidation,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('ee_media.validation'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    $file = $this->assertValueIsFile($value);
    if (!$constraint instanceof EeMediaFileContentConstraint) {
      throw new UnexpectedTypeException($constraint, EeMediaFileContentConstraint::class);
    }

    foreach ($this->mediaValidation->validateFileEntity($file) as $error) {
      $this->context->addViolation((string) $error);
    }
  }

}
