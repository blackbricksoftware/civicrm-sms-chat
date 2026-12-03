<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Service\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhoneNumberTest extends TestCase {

  public static function phones(): array {
    return [
      'E.164' => ['+15005550006', '+15005550006'],
      'formatted with country code' => ['+1 (500) 555-0006', '+15005550006'],
      'ten digits get +1' => ['(500) 555-0006', '+15005550006'],
      'ten digits, plain' => ['5005550006', '+15005550006'],
      'eleven digits starting with 1' => ['1-500-555-0006', '+15005550006'],
      'international with ten digits keeps its country code' => ['+44 7700 9001', '+4477009001'],
      'plus and ten digits is taken as written, no +1 added' => ['+5005550006', '+5005550006'],
      'international' => ['+44 7700 900123', '+447700900123'],
      'leading space before +' => [' +44 7700 900123', '+447700900123'],
      'other national number' => ['07700 900123', '+07700900123'],
      'no digits' => ['n/a', NULL],
      'empty' => ['', NULL],
    ];
  }

  #[DataProvider('phones')]
  public function testRecipient(string $phone, ?string $expected): void {
    $this->assertSame($expected, PhoneNumber::recipient($phone));
  }

}
