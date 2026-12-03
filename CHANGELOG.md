# v1.1.0 (2026-12-02)

- Removed: opt-out keyword checks. SMS Chat no longer reads a contact's replies for STOP or START, and no longer blocks a contact who replied STOP; that is left to the SMS provider. Twilio refuses texts to a number that replied STOP to the sending number, and the chat shows the provider's reason when it refuses a message.
- API: `getContext` no longer returns `optOut`, and the `opted_out` blocker is removed. The `SmsChat` API4 actions are the bundled UI's own interface and change with it, in minor releases too.
- README and DESIGN.md: the opt-out sections are replaced by a note that STOP and START are left to the SMS provider, and that "Do not SMS" stops texts from every line.
- Upgrading from 1.0.0: a contact who replied STOP is no longer blocked on every line. Twilio refuses texts from the number (or Messaging Service) that received the STOP, so another line can still text the contact. Set "Do not SMS" on a contact who must not be texted from any line.

# v1.0.0 (2026-12-02)

- Stable release, for CiviCRM 6.10+. Requires PHP 8.3+ (8.3 to 8.5); PHP 8.1 and 8.2 are no longer supported.
- Opt-outs: a contact whose latest reply consisting of just STOP, STOPALL, UNSUBSCRIBE, CANCEL, END, QUIT, REVOKE or OPTOUT is not texted from any line until they reply START, YES or UNSTOP. The composer shows the keyword, the date and the line.
- Contacts in the trash cannot be texted.
- Reading a thread and sending need permission to view the contact.
- The allowed-recipients list and the lockdown show in the composer before Send, not only as a refusal on Send. The list itself is shown only to users with `send SMS`; others see how many numbers it holds.
- A mobile stored as `+` followed by digits is texted exactly as written (before, `+` and 10 digits got `+1` added). The header shows the number a message goes to.
- Test mode works on a locked-down site with an empty allowed-recipients list; a non-empty list still applies. The parent SMS activity's subject reads "SMS Chat via <line> (test mode, not sent)".
- A repeated or retried send no longer texts twice: each message carries a client reference; a repeat within 24 hours returns the first result, and a repeat while the first is still being sent is answered "This message is already being sent."
- A failure after the provider accepted a message is no longer reported as "not sent".
- Refusal messages are clearer and translatable.
- Boolean environment values: a blank value means the setting's default; only `0`, `false`, `no` and `off` are off; any other value is on, and a value other than `1`, `true`, `yes` or `on` is logged.
- Allowed recipients: entries are separated by commas, semicolons or line breaks, not spaces (`+1 500 555 0006` is one number); a value with no digits allows no number; the settings page refuses entries with fewer than 4 or more than 15 digits.
- The settings page shows each setting's description, and its checkboxes show the values as the extension reads them.
- System Status checks: test mode (an error in Production), a lockdown with an empty allowed-recipients list, inactive SMS Chat custom fields, a missing interface bundle, very short allowed-recipient entries, and entries that can never match.
- Uninstalling removes the `sms_chat_*` and `smschat_*` settings and releases the SMS Chat custom field group so it can be deleted; its data is kept.
- The SMS Chat custom field group and its fields are active again after the extension is disabled and re-enabled, or uninstalled and reinstalled. Before, they stayed inactive, so new messages were not attributed to a line and the line filter was not available.
- Message text containing `<` ("I <3 you", "x<y") is no longer cut short; outbound text starting "From:" or "To:" is kept; messages edited in the rich-text editor show as text.
- iOS reactions (tapbacks) are recognised only when the whole message has that shape.
- Picture-only messages show a placeholder instead of an empty bubble.
- Messages the provider reports as undelivered show "Not delivered" with the reason, and update in place while the chat is open.
- A reply that arrives while a message is being sent always appears.
- Line filter: Unknown is every message not attributable to a current line, including retired numbers; lines with no numbers get no chip; line chips and line labels work for every user who can see the messages, whatever their access to the SMS Chat custom field group; only lines of the current domain are listed.
- Line colours are chosen by provider id from a palette that meets the WCAG AA contrast ratio, so they no longer shift when providers change.
- The send line is remembered only when chosen in the picker, under a new key (`smschat.lines.v2`); lines remembered by earlier versions are cleared.
- Unsent text survives re-renders and reloading the page in the same browser tab.
- Polling pauses while the browser tab or the chat panel is hidden, backs off after errors (5 seconds, doubling up to 2 minutes), and stops with "Reload the page" when the session ends.
- The first load is one request. A failed history page or filter load shows a notice with Retry instead of replacing the chat.
- Composer banners for test mode, for an allowed-recipients list, and for a number that is also on other contacts (with links to those the user may view).
- The counter counts characters as the server does and shows the number of SMS segments.
- Dates and times follow CiviCRM's language setting and the server's clock.
- The chat always uses a light colour scheme, so a dark admin theme no longer hides typed text.
- Accessibility: labelled controls, `aria-pressed` filter chips, a live region for new and sent messages, Enter does not send during IME composition, and focus moves sensibly after Retry.
- The interface is translatable.
- The interface bundle is loaded once per page; when it is missing or fails to load, the tab says so.
- Inbound tagging: the From/To preamble is written after other inbound SMS handlers have run, so they see the message as received; no preamble is written when the To number is unknown, or when another handler has already written the same From/To block for that line; a tagging failure never stops the message from being recorded.
- Line data is written to the SMS Chat custom fields without saving the activity again, so "activity edited" rules and logging no longer fire for it.
- API: `getContext` adds `recipient`, `optOut`, `sharedWith`, `canFilter`, `now`, `lockdown.allowedCount` and the blockers `deleted`, `not_allowed`, `locked_down` and `opted_out`; `getMessages` adds `changedSince` and the message fields `status`, `undelivered`, `error` and `modified`, and the `kind` value `empty`; `send` adds `clientRef`. A missing or malformed parameter is an API error rather than a PHP error.
- `Sender::send()` returns an array describing the sent message instead of an activity id.
- Removed: `TwilioLineResolver::PROVIDER_NAME` (use `PROVIDER_NAMES`).
- composer: the package declares its install folder (`installer-name: sms_chat`), so composer sites need no path mapping; license id `AGPL-3.0-or-later`; composer installs leave out the UI sources, tests and CI files.
- The release zip holds a single `sms_chat/` folder, so `cv dl sms_chat@<url>` can install it. Releases check that the tag and the versions in `info.xml`, `ui/package.json` and `ui/package-lock.json` agree, run the tests, and fail if the committed bundle is stale.
- PHPUnit and UI unit tests, run in CI on PHP 8.3, 8.4 and 8.5.
- Generated with civix 26.10.3; the empty upgrader is removed (there are no database upgrade steps).
- README rewritten for 1.0 (installation, upgrading, what the extension adds, using the chat, opt-outs, configuration, what the lockdown covers, extension point, releasing), with a new screenshot; DESIGN.md rewritten as a design reference. The Twilio section notes that com.blackbricksoftware.twiliosms 0.2 and later send from one number per provider row.
- Upgrading from 0.0.x:
  - Composer constraints written for 0.0.x (such as `~0.0.5`) do not select 1.0.0; require `^1.0`.
  - Check every `CIVICRM_SMSCHAT_*` variable. A blank value now means the default, which is on for the lockdown and the preamble: with a blank `CIVICRM_SMSCHAT_ENVIRONMENT_LOCKDOWN`, a site that is not Production and has no allowed recipients refuses every chat send. Any value other than `0`, `false`, `no` or `off` is now on: a mistyped `CIVICRM_SMSCHAT_TEST_MODE` turns test mode on and stops delivery (System Status reports this as an error in Production).
  - An allowed-recipients list separated by spaces now matches nothing and refuses every send: separate entries with commas. A semicolon-separated list now works. A value with no digits refuses every send.
  - Mobile numbers stored as `+` and 10 digits without a country code are no longer given `+1`. Find and correct such numbers before upgrading.
  - Contacts whose latest keyword reply is an opt-out are blocked, however old that reply is. A reply of YES opts back in.
  - Remembered send lines reset, and line colours change, once for every user.
  - Users who can see a contact's activities but not the contact no longer see the thread.
  - On multi-domain sites, other domains' SMS providers are no longer listed as lines.
  - Other extensions' inbound SMS handlers no longer see the preamble, and rules that relied on the extra "activity edited" event after tagging no longer fire.
  - If the SMS Chat custom field group or its fields are inactive (for example after the extension was disabled and enabled again), the first cache flush after upgrading re-activates them, and new messages are attributed to lines again. Messages recorded while they were inactive are not backfilled.
  - After deploying, clear caches and review System Status.

# v0.0.6 (2026-12-02)

- Twilio lines: provider rows of [com.blackbricksoftware.twiliosms](https://github.com/blackbricksoftware/civicrm-twilio-sms) are recognised alongside `org.civicrm.sms.twilio`, for line numbers and inbound tagging
- `From=` is read the way that provider reads it (a repeated key's last value wins; an exact `From` beats other spellings); a sender with no digits is not a line number
- Chat messages on a line with several numbers are recorded with the number the provider sends from (`fromNumberFor()`), not the line's first number
- The provider's `SMS delivery` activity is matched by the message id the provider returns
- The SMS provider is loaded before the message is recorded; a provider that cannot be loaded fails the send with its error and leaves no record
- Inbound preamble: the message text is escaped and keeps its line breaks, so text such as `I <3 you` shows as sent
- README: Twilio section (several numbers per line, Messaging Service rows, allowed recipients in both extensions); DESIGN.md: Twilio details updated

# v0.0.5 (2026-08-25)

- Switching the line filter clears the thread immediately and shows "Loading…" until the new view arrives
- Messages with no line attribution use the same line-color treatment in gray (no more default blue on old outbound, which broke inbound/outbound pairing and clashed with the palette); UI chrome (send button, active All chip, new-message pill) moved off blue so palette colors mean "line" only

# v0.0.4 (2026-08-25)

- Inbound tagging: resolve the SMS provider from the webhook request the way core does (`provider_id=N`, `provider=<key>`, or `mailing_id=N`) — previously only `provider_id` worked, so by-name webhooks got no preamble and no line attribution
- Custom-field availability now requires the SMS_Chat group and fields to be ACTIVE (API4 only publishes active fields); sending and tagging degrade gracefully instead of failing with "Invalid field"

# v0.0.3 (2026-08-24)

- Extension key renamed `smschat` → `sms_chat`; settings are now `sms_chat_*`, routes `civicrm/contact/view/sms_chat` and `civicrm/admin/sms_chat`; env var names unchanged (`CIVICRM_SMSCHAT_*`)
- Line filter is applied server-side, so a filtered view pages exactly like the full thread; new "Unknown" chip for messages with no line attribution

# v0.0.2 (2026-08-24)

- Commit the built `dist/` so tags (and Packagist/composer installs) carry the UI bundle; release workflow back to plain tag-push; drop the composer-downloads pin
- README: correct PHP requirement (8.1+); document the release steps
- Remove install-specific notes from DESIGN.md

# v0.0.1 (2026-08-24)

- SMS Chat tab on the contact record: Google Messages-style thread over native SMS activities (Inbound SMS / SMS delivery), sender names, day grouping, tapback chips, 5s live polling
- API4 `SmsChat.getContext` / `getMessages` / `send`
- Line attribution: `SMS_Chat` custom fields (line/contact number), Twilio line resolver with a `sms_chat.resolvers` extension point, inbound tagging with optional details preamble
- Per-line color coding and filter; composer with line picker, 460-char counter, optimistic send with retry
- Infinite scroll back through history (pages of 50, cursored on date + id)
- Every bubble names the contact-side number it travelled to/from and the line, when known
- Safety: allowed-recipients list, non-Production lockdown, test mode; all settings env-loadable (`CIVICRM_SMSCHAT_*`) with a settings form (Administer › System Settings › SMS Chat)
- Vue 3 custom-element UI built as an IIFE; `dist/` built by the release workflow and fetched by composer installs via composer-downloads-plugin
