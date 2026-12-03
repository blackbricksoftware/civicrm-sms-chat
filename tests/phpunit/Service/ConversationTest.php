<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Service;

use BlackBrickSoftware\CiviCRMSmsChat\Line\LineResolvers;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Conversation;
use BlackBrickSoftware\CiviCRMSmsChat\Service\CustomData;
use BlackBrickSoftware\CiviCRMSmsChat\Service\Lines;
use BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake\FakeApi4;
use Civi\Api4\Generic\DAOGetAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConversationTest extends TestCase {

  private const CONTACT = 5;

  /** The "Activity Targets" record type. */
  private const TARGETS = 3;

  private const LINES = [
    7 => ['id' => 7, 'title' => 'Main line', 'numbers' => ['+15005550006'], 'isDefault' => TRUE],
    9 => ['id' => 9, 'title' => 'Support line', 'numbers' => ['+15005550007', '+15005550008'], 'isDefault' => FALSE],
    11 => ['id' => 11, 'title' => 'Messaging Service', 'numbers' => [], 'isDefault' => FALSE],
  ];

  protected function setUp(): void {
    self::resetState();
  }

  protected function tearDown(): void {
    self::resetState();
  }

  /**
   * Every format activity details have been written in.
   */
  public static function details(): array {
    return [
      'preamble with a raw body (0.0.5 and earlier)' => [
        '<p>From: +15005550001<br />To: +15005550006</p><hr /><p>I <3 you & me</p>',
        TRUE,
        ['I <3 you & me', '+15005550006', '+15005550001'],
      ],
      'preamble with an escaped body (0.0.6)' => [
        '<p>From: +15005550001<br />To: +15005550006</p><hr /><p>I &lt;3 you<br />see &quot;you&quot; &amp; bye</p>',
        TRUE,
        ["I <3 you\nsee \"you\" & bye", '+15005550006', '+15005550001'],
      ],
      'preamble with line breaks after the tags' => [
        "<p>From: +15005550001<br />\nTo: +15005550006</p>\n<hr />\n<p>Hi there\nsecond line</p>",
        TRUE,
        ["Hi there\nsecond line", '+15005550006', '+15005550001'],
      ],
      'row edited in the rich-text editor' => [
        "<p>Call <a href=\"https://example.org/office\">the office</a>&nbsp;today</p>\n\n<ul>\n<li>bring <strong>ID</strong></li>\n<li>arrive early</li>\n</ul>\n<p>Thanks &amp; bye</p>",
        FALSE,
        ["Call the office today\n\nbring ID\narrive early\n\nThanks & bye", NULL, NULL],
      ],
      'edited inbound row keeps its preamble numbers' => [
        "<p>From: +15005550001<br />\nTo: +15005550007</p>\n\n<hr />\n<p>See you&nbsp;at 5</p>",
        TRUE,
        ['See you at 5', '+15005550007', '+15005550001'],
      ],
      'preamble without a paragraph' => [
        'From: +15005550001<br />To: +15005550006<hr />Hi &amp; bye',
        TRUE,
        ['Hi & bye', '+15005550006', '+15005550001'],
      ],
      'preamble with line breaks only' => [
        "From: +15005550001\nTo: +15005550006\nx <i think> y &amp; a<b and c>d",
        TRUE,
        ['x <i think> y &amp; a<b and c>d', '+15005550006', '+15005550001'],
      ],
      'preamble with line breaks and a paragraph body' => [
        "From: +15005550001\nTo: +15005550006\n<p>I <3 you &amp; me</p>",
        TRUE,
        ['I <3 you & me', '+15005550006', '+15005550001'],
      ],
      'plain outbound' => [
        'I <3 you &amp; x<y and y>z',
        FALSE,
        ['I <3 you &amp; x<y and y>z', NULL, NULL],
      ],
      'plain outbound with tag-like text' => [
        'a<b and c>d, x <i think> y',
        FALSE,
        ['a<b and c>d, x <i think> y', NULL, NULL],
      ],
      'plain outbound that starts like a preamble' => [
        "From: Jane\nTo: all\nMeeting at 5",
        FALSE,
        ["From: Jane\nTo: all\nMeeting at 5", NULL, NULL],
      ],
      'plain inbound' => [
        "<3 thanks. a &amp; b\n5<6",
        TRUE,
        ["<3 thanks. a &amp; b\n5<6", NULL, NULL],
      ],
      'plain inbound with tag-like text' => [
        "a<b and c>d\nx <i think> y",
        TRUE,
        ["a<b and c>d\nx <i think> y", NULL, NULL],
      ],
      'empty' => [
        '',
        TRUE,
        ['', NULL, NULL],
      ],
      'preamble with an empty body' => [
        '<p>From: +15005550001<br />To: +15005550006</p><hr /><p></p>',
        TRUE,
        ['', '+15005550006', '+15005550001'],
      ],
    ];
  }

  #[DataProvider('details')]
  public function testParseDetails(string $details, bool $inbound, array $expected): void {
    $this->assertSame($expected, Conversation::parseDetails($details, $inbound));
  }

  public function testZeroWidthCharactersAreDropped(): void {
    [$body] = Conversation::parseDetails("\u{200B}Hi\u{FEFF} there\u{2060}", TRUE);
    $this->assertSame('Hi there', $body);
  }

  public function testEmojiJoinersAreKept(): void {
    [$body] = Conversation::parseDetails("🏳️\u{200D}🌈 and 👩\u{200D}👩\u{200D}👧", FALSE);
    $this->assertSame("🏳️\u{200D}🌈 and 👩\u{200D}👩\u{200D}👧", $body);
  }

  public static function tapbacks(): array {
    return [
      'emoji to' => ['👍 to “See you at 5”'],
      'emoji with skin tone' => ['👍🏽 to “See you at 5”'],
      'zero-width joiner sequence' => ["👩\u{200D}💻 to “done”"],
      'flag' => ['🇺🇸 to “x”'],
      'removed' => ['Removed ❤️ from “See you”'],
      'spanish' => ['😂 a “la tienda”'],
      'multi-line original' => ["👍 to “line1\nline2”"],
      'wrapped in invisible characters' => ["\u{200A}👍 to “ok”\u{200A}"],
      'word form' => ['Loved “See you at 5”'],
      'word form, plain quotes' => ['Laughed at "that"'],
    ];
  }

  #[DataProvider('tapbacks')]
  public function testIsTapback(string $body): void {
    $this->assertTrue(Conversation::isTapback($body));
  }

  public static function messages(): array {
    return [
      'go to' => ['Go to "Joe\'s" at 5'],
      'spanish article' => ['Voy a "la tienda"'],
      'up to' => ['Up to “you”'],
      'me de' => ['Me de “algo”'],
      'yes to' => ['Yes to "both" please'],
      'quoted phrase' => ['Go to “the office” at 3'],
      'question' => ['Ok to "Main St"?'],
      'hi to' => ['Hi to “you”'],
      'word form with more text' => ['Loved “Hamilton” last night'],
      'quote not closed' => ['👍 to “see you'],
      'plain' => ['See you at 5'],
      'empty' => [''],
    ];
  }

  #[DataProvider('messages')]
  public function testIsNotTapback(string $body): void {
    $this->assertFalse(Conversation::isTapback($body));
  }

  public function testInboundDtoReadsThePreamble(): void {
    $dto = Conversation::toDto([
      'id' => '42',
      'activity_type_id:name' => 'Inbound SMS',
      'details' => '<p>From: +15005550001<br />To: +15005550007</p><hr /><p>Hello</p>',
      'activity_date_time' => '2026-01-02 03:04:05',
      'result' => 'SM123',
      'source_contact_id' => 5,
      'phone_number' => '+15005550099',
      'status_id:name' => 'Completed',
      'subject' => 'Inbound SMS from +15005550001',
      'modified_date' => '2026-01-02 03:04:06',
    ], 5, [5 => 'Jordan Sample'], self::LINES);

    $this->assertSame([
      'id' => 42,
      'direction' => 'in',
      'body' => 'Hello',
      'line' => '+15005550007',
      'lineId' => 9,
      'lineTitle' => 'Support line',
      'peer' => '+15005550001',
      'at' => '2026-01-02 03:04:05',
      'sid' => 'SM123',
      'senderContactId' => 5,
      'senderName' => 'Jordan Sample',
      'kind' => 'message',
      'status' => 'Completed',
      'undelivered' => FALSE,
      'error' => NULL,
      'modified' => '2026-01-02 03:04:06',
    ], $dto);
  }

  public function testCustomFieldsWinOverThePreamble(): void {
    $dto = Conversation::toDto([
      'id' => 1,
      'activity_type_id:name' => 'Inbound SMS',
      'details' => '<p>From: +15005550001<br />To: +15005550007</p><hr /><p>Hello</p>',
      'SMS_Chat.line_number' => '+15005550006',
      'SMS_Chat.peer_number' => '+15005550002',
    ], 5, [], self::LINES);
    $this->assertSame('+15005550006', $dto['line']);
    $this->assertSame(7, $dto['lineId']);
    $this->assertSame('+15005550002', $dto['peer']);
  }

  public function testInboundWithoutAttributionFallsBackToPhoneNumber(): void {
    $dto = Conversation::toDto([
      'id' => 1,
      'activity_type_id:name' => 'Inbound SMS',
      'details' => 'Hi',
      'phone_number' => '(500) 555-0001',
    ], 5, [], self::LINES);
    $this->assertNull($dto['line']);
    $this->assertNull($dto['lineId']);
    $this->assertSame('+5005550001', $dto['peer']);
  }

  public function testOutboundDtoKeepsTextAndNeverReadsAPreamble(): void {
    $dto = Conversation::toDto([
      'id' => 3,
      'activity_type_id:name' => 'SMS delivery',
      'details' => "From: +15005550001\nTo: +15005550007\nI <3 you",
      'source_contact_id' => 8,
      'result' => '',
      'status_id:name' => 'Completed',
    ], 5, [8 => 'Casey Staff'], self::LINES);
    $this->assertSame('out', $dto['direction']);
    $this->assertSame("From: +15005550001\nTo: +15005550007\nI <3 you", $dto['body']);
    $this->assertNull($dto['line']);
    $this->assertNull($dto['sid']);
    $this->assertSame(8, $dto['senderContactId']);
    $this->assertSame('Casey Staff', $dto['senderName']);
  }

  public function testUndeliveredOutbound(): void {
    $row = [
      'id' => 3,
      'activity_type_id:name' => 'SMS delivery',
      'details' => 'Hello',
      'status_id:name' => 'Unreachable',
      'subject' => 'SMS undelivered (Twilio error 30007)',
    ];
    $dto = Conversation::toDto($row, 5, [], self::LINES);
    $this->assertTrue($dto['undelivered']);
    $this->assertSame('Unreachable', $dto['status']);
    $this->assertSame('SMS undelivered (Twilio error 30007)', $dto['error']);

    $dto = Conversation::toDto(['subject' => ''] + $row, 5, [], self::LINES);
    $this->assertTrue($dto['undelivered']);
    $this->assertNull($dto['error']);

    $dto = Conversation::toDto(['status_id:name' => 'Completed'] + $row, 5, [], self::LINES);
    $this->assertFalse($dto['undelivered']);
    $this->assertNull($dto['error']);
  }

  public function testInboundIsNeverUndelivered(): void {
    $dto = Conversation::toDto([
      'id' => 3,
      'activity_type_id:name' => 'Inbound SMS',
      'details' => 'Hello',
      'status_id:name' => 'Unreachable',
      'subject' => 'Something',
    ], 5, [], self::LINES);
    $this->assertFalse($dto['undelivered']);
    $this->assertNull($dto['error']);
  }

  public function testKinds(): void {
    $row = ['id' => 1, 'activity_type_id:name' => 'Inbound SMS'];
    $this->assertSame('empty', Conversation::toDto(['details' => ''] + $row, 5, [], self::LINES)['kind']);
    $this->assertSame('empty', Conversation::toDto(['details' => NULL] + $row, 5, [], self::LINES)['kind']);
    $this->assertSame('empty', Conversation::toDto(['details' => '<p>From: +15005550001<br />To: +15005550006</p><hr /><p></p>'] + $row, 5, [], self::LINES)['kind']);
    $this->assertSame('tapback', Conversation::toDto(['details' => '👍 to “ok”'] + $row, 5, [], self::LINES)['kind']);
    $this->assertSame('message', Conversation::toDto(['details' => 'ok'] + $row, 5, [], self::LINES)['kind']);
  }

  public function testSentDtoFromKnownValues(): void {
    $dto = Conversation::sentDto([
      'id' => 77,
      'text' => 'Hello',
      'line' => '+15005550006',
      'lineId' => 7,
      'lineTitle' => 'Main line',
      'peer' => '+15005550001',
      'at' => '2026-01-02 03:04:05',
      'sid' => 'SM1',
    ]);
    $this->assertSame(77, $dto['id']);
    $this->assertSame('out', $dto['direction']);
    $this->assertSame('Hello', $dto['body']);
    $this->assertSame(7, $dto['lineId']);
    $this->assertSame('+15005550001', $dto['peer']);
    $this->assertSame('message', $dto['kind']);
    $this->assertFalse($dto['undelivered']);
    $this->assertSame('2026-01-02 03:04:05', $dto['modified']);
  }

  public function testLineFilterForALine(): void {
    $filter = Conversation::lineFilter(9, self::LINES);
    $this->assertIsArray($filter);
    $this->assertSame('OR', $filter[0]);
    $this->assertSame(['SMS_Chat.line_number', 'IN', ['+15005550007', '+15005550008']], $filter[1][0]);
    $this->assertSame('AND', $filter[1][1][0]);
    $this->assertSame(['SMS_Chat.line_number', 'IS EMPTY'], $filter[1][1][1][0]);
    $this->assertSame(['activity_type_id:name', '=', 'Inbound SMS'], $filter[1][1][1][1]);
    $this->assertSame('REGEXP', $filter[1][1][1][2][1]);
  }

  public function testLineFilterWithoutNumbersMatchesNothing(): void {
    $this->assertFalse(Conversation::lineFilter(11, self::LINES));
    $this->assertFalse(Conversation::lineFilter(404, self::LINES));
  }

  public function testUnknownFilterIsTheComplementOfEveryLine(): void {
    $filter = Conversation::lineFilter(0, self::LINES);
    $this->assertIsArray($filter);
    [$operator, [$attributedElsewhere, $unattributed]] = $filter;
    $this->assertSame('OR', $operator);
    $this->assertSame(['AND', [
      ['SMS_Chat.line_number', 'IS NOT EMPTY'],
      ['SMS_Chat.line_number', 'NOT IN', ['+15005550006', '+15005550007', '+15005550008']],
    ]], $attributedElsewhere);
    $this->assertSame(['SMS_Chat.line_number', 'IS EMPTY'], $unattributed[1][0]);
    [$or, $conditions] = $unattributed[1][1];
    $this->assertSame('OR', $or);
    $this->assertSame(['activity_type_id:name', '!=', 'Inbound SMS'], $conditions[0]);
    $this->assertSame(['details', 'IS NULL'], $conditions[1], 'rows without details are unknown');
    $this->assertSame('NOT REGEXP', $conditions[2][1]);
  }

  public function testUnknownFilterWithoutAnyNumbersMatchesEverything(): void {
    $this->assertTrue(Conversation::lineFilter(0, [11 => self::LINES[11]]));
    $this->assertTrue(Conversation::lineFilter(0, []));
  }

  public static function preambleMatches(): array {
    return [
      'preamble (0.0.6)' => ['<p>From: +15005550001<br />To: +15005550007</p><hr /><p>Hi</p>', TRUE],
      'preamble with line breaks' => ["<p>From: +15005550001<br />\nTo: +15005550007</p>\n<hr />\n<p>Hi</p>", TRUE],
      'edited preamble' => ["<p>From: +15005550001<br />\nTo: +15005550007</p>\n\n<hr />\n<p>Hi</p>", TRUE],
      'newline preamble' => ["From: +15005550001\nTo: +15005550007\nHi", TRUE],
      'other number' => ['<p>From: +15005550001<br />To: +15005550009</p><hr /><p>Hi</p>', FALSE],
      'longer number with the same start' => ['<p>From: +15005550001<br />To: +150055500070</p><hr /><p>Hi</p>', FALSE],
      'number only in the text' => ['Please text To: +15005550007 tomorrow', FALSE],
      'number in the body of another line\'s message' => ['<p>From: +15005550001<br />To: +15005550006</p><hr /><p>To: +15005550007</p>', FALSE],
    ];
  }

  /**
   * The MySQL pattern, run through PCRE (same syntax for what it uses),
   * agrees with what parseDetails() reads.
   */
  #[DataProvider('preambleMatches')]
  public function testPreamblePattern(string $details, bool $expected): void {
    $pattern = Conversation::preamblePattern(['+15005550007', '+15005550008']);
    $this->assertSame($expected, (bool) preg_match('~' . $pattern . '~i', $details));
    [, $to] = Conversation::parseDetails($details, TRUE);
    $this->assertSame($expected, in_array($to, ['+15005550007', '+15005550008'], TRUE));
  }

  public function testPreamblePatternNeedsANumber(): void {
    $this->expectException(\InvalidArgumentException::class);
    Conversation::preamblePattern(['abc']);
  }

  public function testLineLabelsForAViewerWhoCannotViewTheCustomGroup(): void {
    self::fakeSite(
      [self::outbound(43, 'Hello'), self::inbound(42, 'Hi')],
      [
        42 => ['SMS_Chat.line_number' => '+15005550007', 'SMS_Chat.peer_number' => '+15005550001'],
        43 => ['SMS_Chat.line_number' => '+15005550006', 'SMS_Chat.peer_number' => '+15005550001'],
      ],
    );

    $page = Conversation::messages(self::CONTACT, NULL, NULL, 50, TRUE);

    $this->assertFalse($page['hasMore']);
    $this->assertSame([42, 43], array_column($page['messages'], 'id'));
    $this->assertSame([9, 7], array_column($page['messages'], 'lineId'));
    $this->assertSame(['Support line', 'Main line'], array_column($page['messages'], 'lineTitle'));
    $this->assertSame(['+15005550001', '+15005550001'], array_column($page['messages'], 'peer'));
    $this->assertSame(['Jordan Sample', 'Casey Staff'], array_column($page['messages'], 'senderName'));

    [$thread, $values] = FakeApi4::executed('Activity');
    $this->assertTrue($thread->checkPermissions);
    $this->assertFalse(self::mentionsLineFields($thread));
    $this->assertSame(51, $thread->limit);
    $this->assertSame(['activity_date_time' => 'DESC', 'id' => 'DESC'], $thread->orderBy);
    $this->assertFalse($values->checkPermissions);
    $this->assertSame(['id', 'SMS_Chat.line_number', 'SMS_Chat.peer_number'], $values->select);
    $this->assertSame([['id', 'IN', [42, 43]]], $values->where);
  }

  public function testLineFilterCollectsIdsWithoutPermissionChecks(): void {
    self::fakeSite(
      [self::inbound(44, 'Other line'), self::inbound(42, 'Hi')],
      [42 => ['SMS_Chat.line_number' => '+15005550007', 'SMS_Chat.peer_number' => '+15005550001']],
      [42],
    );

    $page = Conversation::messages(self::CONTACT, NULL, NULL, 50, TRUE, 9);

    $this->assertSame([42], array_column($page['messages'], 'id'));
    $this->assertSame(9, $page['messages'][0]['lineId']);

    [$ids, $thread] = FakeApi4::executed('Activity');
    $this->assertFalse($ids->checkPermissions);
    $this->assertSame(['id'], $ids->select);
    $this->assertSame([
      ['sms_target.contact_id', '=', self::CONTACT],
      ['sms_target.record_type_id', '=', self::TARGETS],
      ['activity_type_id:name', 'IN', Conversation::TYPES],
      ['is_deleted', '=', FALSE],
      Conversation::lineFilter(9, Lines::all()),
    ], $ids->where);
    $this->assertSame([['ActivityContact AS sms_target', 'INNER', ['sms_target.activity_id', '=', 'id']]], $ids->join);

    $this->assertTrue($thread->checkPermissions);
    $this->assertFalse(self::mentionsLineFields($thread));
    $this->assertContains(['id', 'IN', [42]], $thread->where);
    $this->assertSame(51, $thread->limit);
  }

  public function testUnknownFilterCollectsTheComplementAndUntaggedInbound(): void {
    self::fakeSite([self::inbound(42, 'Hi')], [], []);

    $page = Conversation::messages(self::CONTACT, NULL, NULL, 50, TRUE, 0);

    $this->assertSame([], $page['messages']);
    $this->assertFalse($page['hasMore']);
    [$ids, $thread] = FakeApi4::executed('Activity');
    $filter = Conversation::lineFilter(0, Lines::all());
    $this->assertContains($filter, $ids->where);
    $this->assertStringContainsString('NOT REGEXP', json_encode($filter));
    $this->assertStringContainsString('NOT IN', json_encode($filter));
    $this->assertContains(['id', 'IN', [0]], $thread->where, 'no matching ids matches nothing');
  }

  public function testPollWithALineFilterKeepsItsCursor(): void {
    self::fakeSite([self::inbound(42, 'Hi'), self::inbound(45, 'Again')], [], [42, 45]);

    $page = Conversation::messages(self::CONTACT, 40, NULL, 50, TRUE, 7, '2026-01-02 03:00:00');

    $this->assertSame([42, 45], array_column($page['messages'], 'id'));
    $this->assertFalse($page['hasMore']);
    [$ids, $thread] = FakeApi4::executed('Activity');
    $since = ['OR', [['id', '>', 40], ['modified_date', '>=', '2026-01-02 02:58:00']]];
    $this->assertContains($since, $ids->where);
    $this->assertContains($since, $thread->where);
    $this->assertNull($thread->limit);
    $this->assertSame(['activity_date_time' => 'ASC', 'id' => 'ASC'], $thread->orderBy);
  }

  public function testHistoryPageWithALineFilter(): void {
    self::fakeSite([self::inbound(41, 'c'), self::inbound(40, 'b'), self::inbound(39, 'a')], [], [39, 40, 41]);

    $page = Conversation::messages(self::CONTACT, NULL, ['at' => '2026-01-02 03:04:05', 'id' => 50], 2, TRUE, 7);

    $this->assertSame([40, 41], array_column($page['messages'], 'id'), 'the newest two, oldest first');
    $this->assertTrue($page['hasMore']);
    [$ids, $thread] = FakeApi4::executed('Activity');
    $before = ['OR', [
      ['activity_date_time', '<', '2026-01-02 03:04:05'],
      ['AND', [['activity_date_time', '=', '2026-01-02 03:04:05'], ['id', '<', 50]]],
    ]];
    $this->assertContains($before, $ids->where);
    $this->assertContains($before, $thread->where);
    $this->assertSame(3, $thread->limit);
  }

  public function testALineWithoutNumbersShowsNothing(): void {
    self::fakeSite([self::inbound(42, 'Hi')]);
    $this->assertSame(['messages' => [], 'hasMore' => FALSE], Conversation::messages(self::CONTACT, NULL, NULL, 50, TRUE, 11));
    $this->assertSame([], FakeApi4::executed('Activity'));
  }

  public function testWithoutTheCustomFieldsTheLineFilterIsIgnored(): void {
    self::fakeSite([self::inbound(42, '<p>From: +15005550001<br />To: +15005550007</p><hr /><p>Hi</p>')], customFields: FALSE);

    $page = Conversation::messages(self::CONTACT, NULL, NULL, 50, TRUE, 7);

    $this->assertSame([42], array_column($page['messages'], 'id'));
    $this->assertSame(9, $page['messages'][0]['lineId'], 'read from the preamble');
    $executed = FakeApi4::executed('Activity');
    $this->assertCount(1, $executed);
    $this->assertTrue($executed[0]->checkPermissions);
    $this->assertFalse(self::mentionsLineFields($executed[0]));
  }

  public function testFindReadsTheLineFieldsWithoutPermissionChecks(): void {
    self::fakeSite([]);
    FakeApi4::$handlers['Activity'] = fn(DAOGetAction $action): array => [
      self::outbound(42, 'Hello') + ['SMS_Chat.line_number' => '+15005550006', 'SMS_Chat.peer_number' => '+15005550001'],
    ];

    $dto = Conversation::find(self::CONTACT, 42);

    $this->assertSame(7, $dto['lineId']);
    [$find] = FakeApi4::executed('Activity');
    $this->assertFalse($find->checkPermissions);
    $this->assertContains('SMS_Chat.line_number', $find->select);
    $this->assertContains(['id', '=', 42], $find->where);
  }

  private static function resetState(): void {
    FakeApi4::reset();
    CustomData::reset();
    Lines::reset();
    LineResolvers::reset();
    \Civi::reset();
    \CRM_Core_PseudoConstant::$keys = ['record_type_id' => ['Activity Targets' => self::TARGETS]];
  }

  /**
   * Lines 7, 9 and 11 (no numbers) as SMS providers; the SMS_Chat fields
   * when $customFields; and activities answered as API4 answers a viewer who
   * may not view the SMS_Chat custom group: the permission-checked query
   * refuses those fields, while queries without permission checks read them.
   *
   * @param array[] $rows the thread query's rows, as ordered by it
   * @param array<int, array> $lineValues activity id => SMS_Chat values
   * @param int[] $lineIds the ids the line-filter query finds
   */
  private static function fakeSite(array $rows, array $lineValues = [], array $lineIds = [], bool $customFields = TRUE): void {
    FakeApi4::$handlers['SmsProvider'] = fn(): array => [
      ['id' => 7, 'name' => 'com.blackbricksoftware.twiliosms', 'title' => 'Main line', 'api_params' => 'From=+15005550006', 'is_default' => 1],
      ['id' => 9, 'name' => 'org.civicrm.sms.twilio', 'title' => 'Support line', 'api_params' => 'From=+15005550007|+15005550008', 'is_default' => 0],
      ['id' => 11, 'name' => 'org.example.sms', 'title' => 'Messaging Service', 'api_params' => '', 'is_default' => 0],
    ];
    FakeApi4::$handlers['CustomField'] = fn(DAOGetAction $action): array => ($customFields && !$action->checkPermissions)
      ? [['id' => 31, 'name' => 'line_number'], ['id' => 32, 'name' => 'peer_number']]
      : [];
    FakeApi4::$handlers['Contact'] = fn(): array => [
      ['id' => self::CONTACT, 'display_name' => 'Jordan Sample'],
      ['id' => 8, 'display_name' => 'Casey Staff'],
    ];
    FakeApi4::$handlers['Activity'] = function (DAOGetAction $action) use ($rows, $lineValues, $lineIds): array {
      if ($action->checkPermissions) {
        if (self::mentionsLineFields($action)) {
          throw new \CRM_Core_Exception('Invalid field');
        }
        $in = NULL;
        foreach ($action->where as $clause) {
          if ($clause[0] === 'id' && $clause[1] === 'IN') {
            $in = $clause[2];
          }
        }
        $found = array_values(array_filter($rows, fn(array $row): bool => $in === NULL || in_array($row['id'], $in, TRUE)));
        return $action->limit === NULL ? $found : array_slice($found, 0, $action->limit);
      }
      if ($action->select === ['id']) {
        return array_map(fn(int $id): array => ['id' => $id], $lineIds);
      }
      $found = [];
      foreach ($action->where[0][2] as $id) {
        if (isset($lineValues[$id])) {
          $found[] = ['id' => $id] + $lineValues[$id];
        }
      }
      return $found;
    };
  }

  private static function mentionsLineFields(DAOGetAction $action): bool {
    return str_contains((string) json_encode([$action->select, $action->where]), 'SMS_Chat.');
  }

  private static function inbound(int $id, string $details): array {
    return [
      'id' => $id,
      'activity_type_id:name' => 'Inbound SMS',
      'details' => $details,
      'activity_date_time' => '2026-01-02 03:04:05',
      'source_contact_id' => self::CONTACT,
      'phone_number' => '+15005550001',
      'status_id:name' => 'Completed',
      'modified_date' => '2026-01-02 03:04:05',
    ];
  }

  private static function outbound(int $id, string $details): array {
    return [
      'id' => $id,
      'activity_type_id:name' => 'SMS delivery',
      'details' => $details,
      'activity_date_time' => '2026-01-02 03:04:06',
      'source_contact_id' => 8,
      'status_id:name' => 'Completed',
      'modified_date' => '2026-01-02 03:04:06',
    ];
  }

}
