<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

/**
 * The optional "From: … To: …" block written at the top of an inbound
 * message's details (setting sms_chat_details_preamble), so the plain
 * activity list shows which line a message arrived on.
 *
 * Conversation::parseDetails() reads it back; the two must stay in step.
 */
final class Preamble {

  /**
   * <p>From: …<br />To: …</p><hr /><p>body</p>, with every value escaped
   * and the body's line breaks as <br />.
   */
  public static function wrap(?string $from, string $to, string $body): string {
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $text = str_replace(["\r\n", "\r", "\n"], '<br />', $escape($body));
    return '<p>From: ' . $escape((string) $from) . '<br />To: ' . $escape($to) . '</p><hr /><p>' . $text . '</p>';
  }

  /**
   * Whether $body already starts with a From/To block in this HTML shape
   * (<p>From: …<br />To: …</p><hr />, line breaks allowed) naming the line
   * $to, for example one written by another inbound SMS handler. Wrapping
   * such a body again would show the inner block as text in the chat. A
   * block naming another number is not the same block: it is wrapped (and
   * shown) like any other text.
   */
  public static function present(string $body, string $to): bool {
    if (!preg_match('~^\s*<p>\s*From:[^<\n]*(?:<br\s*/?>\s*)+To:([^<\n]*)</p>\s*<hr\s*/?>~i', $body, $m)) {
      return FALSE;
    }
    $digits = static fn(string $value): string => preg_replace('/\D+/', '', $value) ?? '';
    $want = $digits($to);
    return $want !== '' && $digits(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) === $want;
  }

}
