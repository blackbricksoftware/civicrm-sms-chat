<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Lines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LinesTest extends TestCase {

  private const LINES = [
    7 => ['id' => 7, 'title' => 'Main line', 'numbers' => ['+15005550006'], 'isDefault' => TRUE],
    9 => ['id' => 9, 'title' => 'Support line', 'numbers' => ['+15005550007', '+15005550006'], 'isDefault' => FALSE],
    11 => ['id' => 11, 'title' => 'No numbers', 'numbers' => [], 'isDefault' => FALSE],
  ];

  public static function numbers(): array {
    return [
      'E.164' => ['+15005550006', '+15005550006'],
      'formatted' => ['+1 (500) 555-0006', '+15005550006'],
      'no plus' => ['15005550006', '+15005550006'],
      'alphanumeric sender' => ['MyOrg', ''],
      'empty' => ['', ''],
    ];
  }

  #[DataProvider('numbers')]
  public function testNormalize(string $number, string $expected): void {
    $this->assertSame($expected, Lines::normalize($number));
  }

  public function testFindByNumber(): void {
    $this->assertSame(7, Lines::findByNumber(self::LINES, '+1 500 555 0006')['id'], 'the first line owning the number');
    $this->assertSame(9, Lines::findByNumber(self::LINES, '15005550007')['id']);
    $this->assertNull(Lines::findByNumber(self::LINES, '+15005550009'));
    $this->assertNull(Lines::findByNumber(self::LINES, ''));
    $this->assertNull(Lines::findByNumber(self::LINES, NULL));
    $this->assertNull(Lines::findByNumber(self::LINES, 'MyOrg'));
  }

  public function testAllNumbers(): void {
    $this->assertSame(['+15005550006', '+15005550007'], Lines::allNumbers(self::LINES));
    $this->assertSame([], Lines::allNumbers([]));
  }

}
