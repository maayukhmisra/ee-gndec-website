<?php

declare(strict_types=1);

namespace Drupal\Tests\ee_media\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\Image\ImageInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ee_media\Service\MediaValidationService;
use Drupal\file\FileInterface;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for MediaValidationService.
 *
 * @group ee_media
 */
class MediaValidationServiceTest extends TestCase {

  /**
   * Builds a service instance with mocked dependencies.
   */
  protected function createService(array $configValues = [], ?ImageFactory $imageFactory = NULL, ?FileSystemInterface $fileSystem = NULL): MediaValidationService {
    $defaults = [
      'allowed_extensions' => 'pdf jpg jpeg png webp gif doc docx xls xlsx',
      'max_file_size_bytes' => 10485760,
      'upload_directory' => 'media',
      'allow_http_urls' => TRUE,
    ];
    $merged = array_merge($defaults, $configValues);

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn(string $key) => $merged[$key] ?? NULL);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('ee_media.settings')->willReturn($config);

    $fileSystem = $fileSystem ?? $this->createMock(FileSystemInterface::class);
    $imageFactory = $imageFactory ?? $this->createMock(ImageFactory::class);

    $service = new MediaValidationService($configFactory, $fileSystem, $imageFactory);
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(static fn($translated) => $translated->getUntranslatedString());
    $service->setStringTranslation($translation);

    return $service;
  }

  /**
   * @dataProvider validUrlProvider
   */
  public function testValidFileUrls(string $url): void {
    $service = $this->createService();
    $this->assertNull($service->validateFileUrl($url), "Expected URL to be valid: $url");
  }

  public static function validUrlProvider(): array {
    return [
      'https url' => ['https://example.com/sites/default/files/image.jpg'],
      'http url' => ['http://example.com/files/document.pdf'],
      'root-relative image' => ['/sites/default/files/image.jpg'],
      'root-relative pdf' => ['/sites/default/files/media/exam_schedule_nov2024.pdf'],
      'root-relative with query' => ['/sites/default/files/image.jpg?itok=1234'],
      'root-relative docx' => ['/sites/default/files/media/syllabus.docx'],
      'root-relative xlsx' => ['/sites/default/files/media/marks.xlsx'],
    ];
  }

  /**
   * @dataProvider invalidUrlProvider
   */
  public function testInvalidFileUrls(string $url): void {
    $service = $this->createService();
    $this->assertNotNull($service->validateFileUrl($url), "Expected URL to be rejected: $url");
  }

  public static function invalidUrlProvider(): array {
    return [
      'empty' => [''],
      'dangerous exe' => ['https://example.com/bad.exe'],
      'dangerous php' => ['https://example.com/shell.php'],
      'dangerous double ext' => ['https://example.com/shell.php.jpg'],
      'dangerous exe double ext' => ['/sites/default/files/bad.exe.pdf'],
      'dangerous svg' => ['https://example.com/xss.svg'],
      'dangerous html' => ['/sites/default/files/page.html'],
      'javascript protocol' => ['javascript:alert(1)'],
      'javascript with pdf suffix' => ['javascript:alert(1).pdf'],
      'root-relative javascript' => ['/javascript:alert(1).jpg'],
      'data url' => ['data:text/html,<script>alert(1)</script>'],
      'ftp protocol' => ['ftp://example.com/doc.pdf'],
      'file protocol' => ['file:///etc/passwd'],
      'protocol-relative' => ['//evil.com/image.jpg'],
      'backslash trick' => ['/\evil.com/image.jpg'],
      'path traversal relative' => ['/sites/default/files/../../etc/passwd.pdf'],
      'encoded path traversal' => ['/sites/default/files/%2e%2e/secret.pdf'],
      'double-encoded traversal' => ['/sites/default/files/%252e%252e/secret.pdf'],
      'os path etc' => ['/etc/passwd'],
      'core path' => ['/core/install.php'],
      'settings path' => ['/sites/default/settings.php'],
      'extensionless external' => ['https://example.com/download'],
      'whitespace in url' => ['https://example.com/my file.pdf'],
      'embedded credentials' => ['https://user:pass@example.com/file.pdf'],
    ];
  }

  public function testSpoofedPdfContentIsRejected(): void {
    $tmp = tempnam(sys_get_temp_dir(), 'ee_media_test_');
    file_put_contents($tmp, "MZ\x90\x00ExecutablePayload");

    try {
      $fileSystem = $this->createMock(FileSystemInterface::class);
      $fileSystem->method('realpath')->with($tmp)->willReturn($tmp);
      $service = $this->createService([], NULL, $fileSystem);

      $file = $this->createMock(FileInterface::class);
      $file->method('getFilename')->willReturn('fake.pdf');
      $file->method('getFileUri')->willReturn($tmp);

      $errors = $service->validateFileEntity($file);
      $this->assertNotEmpty($errors);
    }
    finally {
      @unlink($tmp);
    }
  }

  public function testValidPdfContentPasses(): void {
    $tmp = tempnam(sys_get_temp_dir(), 'ee_media_test_');
    file_put_contents($tmp, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");

    try {
      $fileSystem = $this->createMock(FileSystemInterface::class);
      $fileSystem->method('realpath')->with($tmp)->willReturn($tmp);
      $service = $this->createService([], NULL, $fileSystem);

      $file = $this->createMock(FileInterface::class);
      $file->method('getFilename')->willReturn('valid.pdf');
      $file->method('getFileUri')->willReturn($tmp);

      $errors = $service->validateFileEntity($file);
      $this->assertSame([], $errors);
    }
    finally {
      @unlink($tmp);
    }
  }

  public function testSpoofedImageExtensionMismatchIsRejected(): void {
    $tmp = tempnam(sys_get_temp_dir(), 'ee_media_test_');
    file_put_contents($tmp, "\x89PNG\r\n\x1a\nfake-png-bytes");

    try {
      $fileSystem = $this->createMock(FileSystemInterface::class);
      $fileSystem->method('realpath')->with($tmp)->willReturn($tmp);

      $image = $this->createMock(ImageInterface::class);
      $image->method('isValid')->willReturn(TRUE);
      $image->method('getMimeType')->willReturn('image/png');

      $imageFactory = $this->createMock(ImageFactory::class);
      $imageFactory->method('get')->with($tmp)->willReturn($image);

      $service = $this->createService([], $imageFactory, $fileSystem);

      $file = $this->createMock(FileInterface::class);
      $file->method('getFilename')->willReturn('actually_png.jpg');
      $file->method('getFileUri')->willReturn($tmp);

      $errors = $service->validateFileEntity($file);
      $this->assertNotEmpty($errors);
    }
    finally {
      @unlink($tmp);
    }
  }

}
