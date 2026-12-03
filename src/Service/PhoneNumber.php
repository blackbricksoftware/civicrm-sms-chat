<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Service;

/**
 * The number a message to a contact's phone is sent to.
 */
final class PhoneNumber {

  /**
   * E.164 form of a stored phone number:
   *  - written with a leading "+": "+" and its digits, as written;
   *  - 10 digits: a North American number, "+1" is added;
   *  - 11 digits starting with 1: a North American number with its country
   *    code;
   *  - anything else: "+" and its digits.
   *
   * NULL when the value has no digits.
   */
  public static function recipient(string $phone): ?string {
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if ($digits === '') {
      return NULL;
    }
    if (str_starts_with(ltrim($phone), '+')) {
      return '+' . $digits;
    }
    if (strlen($digits) === 10) {
      return '+1' . $digits;
    }
    return '+' . $digits;
  }

}
