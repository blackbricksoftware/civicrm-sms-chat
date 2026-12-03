<?php
declare(strict_types = 1);

namespace BlackBrickSoftware\CiviCRMSmsChat\Tests\Fake;

/**
 * An SMS provider that records what it is asked to send and answers with
 * $result: a message id, a PEAR_Error, or a Throwable to throw.
 */
class FakeProvider extends \CRM_SMS_Provider {

  /** @var array<int, array{to: string, header: array, text: string}> */
  public array $sent = [];

  public mixed $result = 'SM0001';

  /** Called with the header of each send, before it answers. */
  public ?\Closure $onSend = NULL;

  public function send($recipients, $header, $message, $jobID = NULL, $userID = NULL) {
    $this->sent[] = ['to' => $recipients, 'header' => $header, 'text' => $message];
    if ($this->onSend) {
      ($this->onSend)($header);
    }
    if ($this->result instanceof \Throwable) {
      throw $this->result;
    }
    return $this->result;
  }

}
