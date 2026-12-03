<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Access;
use Civi\API\Exception\UnauthorizedException;
use PHPUnit\Framework\TestCase;

final class AccessTest extends TestCase {

  public function testAContactTheUserCannotViewIsRefused(): void {
    $asked = [];
    $this->expectException(UnauthorizedException::class);
    $this->expectExceptionMessage('You do not have permission to view this contact.');
    try {
      Access::assertCanView(5, TRUE, function (int $id) use (&$asked): bool {
        $asked[] = $id;
        return FALSE;
      });
    }
    finally {
      $this->assertSame([5], $asked);
    }
  }

  public function testAContactTheUserCanViewPasses(): void {
    Access::assertCanView(5, TRUE, fn(int $id): bool => TRUE);
    $this->addToAssertionCount(1);
  }

  public function testNothingIsCheckedWithoutPermissionChecks(): void {
    Access::assertCanView(5, FALSE, function (): bool {
      throw new \LogicException('not asked');
    });
    $this->addToAssertionCount(1);
  }

}
