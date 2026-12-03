<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Line;

use BlackBrickSoftware\CiviCRMSmsChat\Line\TwilioLineResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TwilioLineResolverTest extends TestCase {

  public static function apiParams(): array {
    return [
      'one number' => ["From=+15005550006", ['+15005550006']],
      'pool' => ["From=+15005550006|+15005550007", ['+15005550006', '+15005550007']],
      'empty pool members' => ["From=+15005550006||+15005550007|", ['+15005550006', '+15005550007']],
      'spaces' => ["  From =  +15005550006 | +15005550007  ", ['+15005550006', '+15005550007']],
      'repeated key keeps the last value' => ["From=+15005550006\nFrom=+15005550007", ['+15005550007']],
      'exact key beats other spellings' => ["from=+15005550008\nFrom=+15005550006\nFROM=+15005550009", ['+15005550006']],
      'other spelling when no exact key' => ["from=+15005550008", ['+15005550008']],
      'CRLF' => ["MessagingServiceSid=MG123\r\nFrom=+15005550006\r\n", ['+15005550006']],
      'equals sign in a value' => ["StatusCallback=https://example.org/?a=b\nFrom=+15005550006", ['+15005550006']],
      'alphanumeric sender' => ["From=MyOrg", ['MyOrg']],
      'no From' => ["MessagingServiceSid=MG123", []],
      'empty' => ['', []],
    ];
  }

  #[DataProvider('apiParams')]
  public function testFromNumbers(string $apiParams, array $expected): void {
    $this->assertSame($expected, TwilioLineResolver::fromNumbers($apiParams));
  }

  public function testSupports(): void {
    $resolver = new TwilioLineResolver();
    $this->assertTrue($resolver->supports(['name' => 'com.blackbricksoftware.twiliosms']));
    $this->assertTrue($resolver->supports(['name' => 'org.civicrm.sms.twilio']));
    $this->assertFalse($resolver->supports(['name' => 'org.civicrm.sms.clickatell']));
    $this->assertFalse($resolver->supports([]));
  }

  public function testProviderNumbers(): void {
    $this->assertSame(['+15005550006'], (new TwilioLineResolver())->providerNumbers(['api_params' => 'From=+15005550006']));
    $this->assertSame([], (new TwilioLineResolver())->providerNumbers([]));
  }

  public function testInboundNumbersFromTheRequest(): void {
    foreach ([new \com_blackbricksoftware_twiliosms(), new \org_civicrm_sms_twilio()] as $provider) {
      $provider->request = ['To' => '+15005550006', 'From' => '+15005550001'];
      $numbers = (new TwilioLineResolver())->inboundNumbers($provider, new \CRM_SMS_Message());
      $this->assertSame(['to' => '+15005550006', 'from' => '+15005550001'], $numbers);
      $this->assertSame([['To', FALSE], ['From', FALSE]], $provider->retrieved, 'never aborts the request on a missing parameter');
    }
  }

  public function testMessageNumbersWinOverTheRequest(): void {
    $provider = new \com_blackbricksoftware_twiliosms();
    $provider->request = ['To' => '+15005550006', 'From' => '+15005550001'];
    $message = new \CRM_SMS_Message();
    $message->to = '+15005550007';
    $message->from = '+15005550002';
    $this->assertSame(['to' => '+15005550007', 'from' => '+15005550002'], (new TwilioLineResolver())->inboundNumbers($provider, $message));
    $this->assertSame([], $provider->retrieved);
  }

  public function testNoToMeansNoNumbers(): void {
    $provider = new \com_blackbricksoftware_twiliosms();
    $provider->request = ['From' => '+15005550001'];
    $this->assertNull((new TwilioLineResolver())->inboundNumbers($provider, new \CRM_SMS_Message()));
    $provider->request = ['To' => '  ', 'From' => '+15005550001'];
    $this->assertNull((new TwilioLineResolver())->inboundNumbers($provider, new \CRM_SMS_Message()));
  }

  public function testMissingFromIsNull(): void {
    $provider = new \com_blackbricksoftware_twiliosms();
    $provider->request = ['To' => '+15005550006'];
    $this->assertSame(['to' => '+15005550006', 'from' => NULL], (new TwilioLineResolver())->inboundNumbers($provider, new \CRM_SMS_Message()));
  }

  public function testOtherProvidersAreNotRead(): void {
    $provider = new class() extends \CRM_SMS_Provider {};
    $provider->request = ['To' => '+15005550006', 'From' => '+15005550001'];
    $this->assertNull((new TwilioLineResolver())->inboundNumbers($provider, new \CRM_SMS_Message()));
    $this->assertSame([], $provider->retrieved);
  }

}
