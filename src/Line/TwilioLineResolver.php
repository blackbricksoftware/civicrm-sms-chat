<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Line;

/**
 * Twilio providers: com.blackbricksoftware.twiliosms and
 * org.civicrm.sms.twilio.
 *
 * - Both send from the `From` key of the provider's api_params
 *   (newline-separated `key=value` text). A `|`-separated value is a pool:
 *   com.blackbricksoftware.twiliosms always sends a given recipient from the
 *   same pool number and says which (fromNumberFor(), see Sender);
 *   org.civicrm.sms.twilio picks one at random.
 * - Their inbound() passes $to = NULL to processInbound, so
 *   CRM_SMS_Message->to is empty by the time hook_civicrm_inboundSMS fires;
 *   the webhook POST does carry To/From, readable through the provider's own
 *   retrieve().
 */
class TwilioLineResolver implements LineResolverInterface {

  /**
   * @deprecated Use PROVIDER_NAMES; kept for code that referenced it.
   */
  public const PROVIDER_NAME = 'org.civicrm.sms.twilio';

  public const PROVIDER_NAMES = ['com.blackbricksoftware.twiliosms', 'org.civicrm.sms.twilio'];

  public function supports(array $provider): bool {
    return in_array((string) ($provider['name'] ?? ''), self::PROVIDER_NAMES, TRUE);
  }

  public function providerNumbers(array $provider): array {
    return self::fromNumbers((string) ($provider['api_params'] ?? ''));
  }

  /**
   * The numbers in api_params' `From`, read the way
   * com.blackbricksoftware.twiliosms reads them: each line split at its first
   * "=" (values may contain "="), a repeated key keeps its last value, the
   * key matched exactly or else case-insensitively, the value split on "|".
   *
   * @return string[]
   */
  public static function fromNumbers(string $apiParams): array {
    $params = [];
    foreach (preg_split('/\r\n|\r|\n/', $apiParams) ?: [] as $line) {
      if (!str_contains($line, '=')) {
        continue;
      }
      [$key, $value] = explode('=', $line, 2);
      $key = trim($key);
      if ($key !== '') {
        $params[$key] = trim($value);
      }
    }
    $from = $params['From'] ?? NULL;
    if ($from === NULL) {
      foreach ($params as $key => $value) {
        if (strcasecmp((string) $key, 'From') === 0) {
          $from = $value;
          break;
        }
      }
    }
    return array_values(array_filter(array_map('trim', explode('|', (string) $from)), fn($n) => $n !== ''));
  }

  public function inboundNumbers(\CRM_SMS_Provider $provider, \CRM_SMS_Message $message): ?array {
    // instanceof does not autoload, so naming a class that is not installed is fine.
    if (!$provider instanceof \com_blackbricksoftware_twiliosms && !$provider instanceof \org_civicrm_sms_twilio) {
      return NULL;
    }
    // retrieve() exits the request on a missing REQUIRED param; pass FALSE so
    // an absent key is a NULL, never a hard failure inside a webhook.
    return [
      'to' => $message->to ?: ($provider->retrieve('To', 'String', FALSE) ?: NULL),
      'from' => $message->from ?: ($provider->retrieve('From', 'String', FALSE) ?: NULL),
    ];
  }

}
