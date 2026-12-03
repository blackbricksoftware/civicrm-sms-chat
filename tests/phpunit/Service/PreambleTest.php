<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Service\Conversation;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Preamble;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreambleTest extends TestCase {

  public function testFormat(): void {
    $this->assertSame(
      '<p>From: +15005550001<br />To: +15005550006</p><hr /><p>I &lt;3 &quot;you&quot; &amp; me<br />bye</p>',
      Preamble::wrap('+15005550001', '+15005550006', "I <3 \"you\" & me\nbye")
    );
  }

  public static function bodies(): array {
    return [
      'plain' => ['See you at 5'],
      'heart' => ['I <3 you'],
      'markup-like text' => ['<b>bold</b> and <p> and &amp; and &nbsp;'],
      'quotes' => ['She said "hi" & it\'s fine'],
      'line breaks' => ["one\ntwo\r\nthree\rfour"],
      'emoji' => ['👍🏽 🇺🇸 🏳️‍🌈'],
      'starts like a preamble' => ["From: Jane\nTo: all\nhi"],
      'empty' => [''],
    ];
  }

  /**
   * The contract between the code that writes the preamble and the code that
   * strips it: what was texted comes back.
   */
  #[DataProvider('bodies')]
  public function testRoundTrip(string $body): void {
    $details = Preamble::wrap('+15005550001', '+15005550006', $body);
    [$text, $to, $from] = Conversation::parseDetails($details, TRUE);
    $this->assertSame(trim(str_replace(["\r\n", "\r"], "\n", $body)), $text);
    $this->assertSame('+15005550006', $to);
    $this->assertSame('+15005550001', $from);
  }

  public static function presence(): array {
    return [
      'own format' => [TRUE, Preamble::wrap('+15005550001', '+15005550006', 'hi')],
      'line breaks after tags' => [TRUE, "<p>From: +15005550001<br />\nTo: +15005550006</p>\n<hr />\n<p>I <3 you</p>"],
      'leading space, no From value' => [TRUE, "  <p>From: <br>To: +15005550006</p><hr><p>hi</p>"],
      'same line written differently' => [TRUE, "<p>From: +15005550001<br />To: +1 (500) 555-0006</p><hr /><p>hi</p>"],
      'another line' => [FALSE, '<p>From: +15005550001<br />To: +15005550007</p><hr /><p>hi</p>'],
      'no To value' => [FALSE, '<p>From: +15005550001<br />To: </p><hr /><p>hi</p>'],
      'plain text that starts like one' => [FALSE, "From: Jane\nTo: all\nhi"],
      'no rule after the block' => [FALSE, '<p>From: +15005550001<br />To: +15005550006</p><p>hi</p>'],
      'block later in the body' => [FALSE, 'hi <p>From: a<br />To: b</p><hr />'],
      'plain' => [FALSE, 'See you at 5'],
      'empty' => [FALSE, ''],
    ];
  }

  #[DataProvider('presence')]
  public function testPresent(bool $expected, string $body): void {
    $this->assertSame($expected, Preamble::present($body, '+15005550006'));
  }

  public function testNothingIsPresentWithoutALine(): void {
    $this->assertFalse(Preamble::present(Preamble::wrap('+15005550001', '+15005550006', 'hi'), ''));
  }

  public function testUnknownSender(): void {
    $details = Preamble::wrap(NULL, '+15005550006', 'hi');
    $this->assertSame('<p>From: <br />To: +15005550006</p><hr /><p>hi</p>', $details);
    $this->assertSame('hi', Conversation::parseDetails($details, TRUE)[0]);
  }

}
