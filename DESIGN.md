# Design

How SMS Chat works, the decisions behind it, and the CiviCRM and Twilio
behaviour it relies on. [README.md](README.md) covers installation and
configuration.

The extension is generic: it assumes nothing about which SMS providers exist,
how many lines a site has, or which other extensions are installed. Provider
specifics sit behind a small resolver interface, with Twilio shipped and an
event for other providers.

## Layout

| Path | Role |
|---|---|
| `sms_chat.php` | `hook_civicrm_container` (registers the services and one `addSubscriber` line per feature; comment a line out to disable that feature), `hook_civicrm_uninstall`, and the civix-delegated hooks |
| `src/Service/` | `Config` (settings), `RecipientGuard` (allowed list and lockdown), `Sender` (sending), `Context` (header and composer state), `Conversation` (thread query and message DTOs), `Lines` (provider rows as lines), `CustomData` (the `SMS_Chat` custom group), `OptOut` (keywords), `PhoneNumber` (the number a message goes to), `Preamble` (the inbound From/To block), `Access` (contact visibility), `Uninstall`, `Log` |
| `src/Line/` | `LineResolverInterface`, the `LineResolvers` registry and `TwilioLineResolver` |
| `src/Subscriber/` | Contact tab, inbound line tagging, settings-form freezing, navigation menu, System Status checks |
| `Civi/Api4/` | The `SmsChat` entity and its three actions (API4 discovers them here) |
| `CRM/SmsChat/Page/Chat.php`, `templates/CRM/SmsChat/Page/Chat.tpl` | The tab body: one `<sms-chat>` element and the bundle |
| `CRM/SmsChat/Form/Settings.php`, `templates/CRM/SmsChat/Form/Settings.tpl` | The settings page |
| `settings/sms_chat.setting.php` | Setting definitions (all env-loadable) |
| `managed/CustomGroup_SMS_Chat.mgd.php` | The `SMS_Chat` custom group on SMS activities |
| `xml/Menu/sms_chat.xml` | Routes: `civicrm/contact/view/sms_chat` (the tab) and `civicrm/admin/sms_chat` (settings) |
| `ui/` | Vue 3 + Vite source: components in `src/`, testable logic in `src/lib/`, tests in `test/`; builds to `dist/smschat.js` |
| `dist/` | The built bundle, committed |
| `tests/phpunit/` | PHPUnit tests, a bootstrap that stubs the CiviCRM classes they touch, and fakes |

## Data model

Messages are CiviCRM's own SMS activities; there is no separate message
store. Activity types are always looked up by `name`, never by label or value.

| Type (`name`) | What it is |
|---|---|
| `SMS` | The parent of an outbound send: one per send job, with one or many target contacts. `details` is the untokenized text. |
| `SMS delivery` | One per recipient, created by the provider's `send()` (`CRM_SMS_Provider::createActivity()`). `details` is the text actually sent, `result` the provider's message id, and the recipient is the only target. |
| `Inbound SMS` | One per incoming message, created by `CRM_SMS_Provider::processInbound()`. `details` is the body, `phone_number` the sender. When the provider passes no To (both Twilio providers), source and target are both the sender, so direction is read from the type, never from source/target. |

The thread renders `Inbound SMS` and `SMS delivery` activities that target
the contact, and not the parent `SMS`: the delivery record is the
per-recipient truth (the text as sent, its own timestamp, the provider's
message id, its delivery status), and a bulk SMS mailing then shows up in
each recipient's thread the way it would on a phone.

### Lines

A **line** is an active `SmsProvider` row of the current domain (or of no
domain). Its name is the provider's `title`; its numbers come from the
provider's resolver, normalized to `+digits` (a sender with no digits, such
as an alphanumeric sender ID, is not a line number). Core does not enforce a
single default provider, so lines are sorted default-first, then by title,
and the UI takes the first default. A line may have no numbers.

### Line attribution

The managed custom group `SMS_Chat` (on `SMS`, `SMS delivery` and
`Inbound SMS`, by name) records:

- `line_number`: the organisation-side number (To for inbound, From for
  outbound);
- `peer_number`: the contact-side number.

The group is reserved, its cleanup is `never` (the data survives
uninstalling) and its update is `always`. Core deactivates an extension's
managed records when the extension is disabled, and an APIv4 managed update
writes only the declared values, so the group and both fields declare
`is_active`: enabling the extension again, reinstalling it, and the first
cache flush after the declaration changes (as on upgrading to 1.0.0) make
them active again. API4 only exposes active custom fields, and the group or
a field can still be deactivated by other means, so every read and write
first checks that the group and both fields are active
(`CustomData::available()`) and degrades to no attribution when they are not.

The thread reads the two values without permission checks, so line labels
and the line filter work the same for every viewer, whatever their access to
the `SMS_Chat` group (see [Permissions](#permissions)).

Values are written to the custom value table directly
(`CRM_Core_BAO_CustomValueTable::setValues`), never by saving the activity
again, so attribution does not fire a second round of activity hooks
(logging, "activity edited" rules). Attribution is written by:

- **Incoming messages**, in the webhook request (see
  [Incoming messages](#incoming-messages)).
- **Chat sends.** `SmsChat.send` knows the line: the parent `SMS` activity is
  created with the fields set, and they are written to the provider's
  `SMS delivery` activity afterwards. The line number is the one the provider
  reports through `fromNumberFor($to)` when it has that method
  (com.blackbricksoftware.twiliosms); otherwise it is the line's first number,
  which is exact for a one-number line.
- **Other outbound** (core's SMS forms, mailings and reminders) is not
  attributed: the provider chooses the sender internally and the delivery
  activity does not record it. These messages show under the Unknown filter.

There is no backfill. When reading history, an inbound message without
custom fields falls back to a leading `From: … To: …` block in its details,
and to the activity's `phone_number` for the sender.

### Line resolvers

```php
interface LineResolverInterface {
  public function supports(array $provider): bool;          // SmsProvider row
  public function providerNumbers(array $provider): array;  // numbers it sends from
  public function inboundNumbers(\CRM_SMS_Provider $provider, \CRM_SMS_Message $message): ?array; // ['to' => ?string, 'from' => ?string]
}
```

`TwilioLineResolver` handles rows named `com.blackbricksoftware.twiliosms`
and `org.civicrm.sms.twilio`. It reads `From` from `api_params` the way
com.blackbricksoftware.twiliosms does (each line split at its first `=`, a
repeated key keeps its last value, an exact `From` before other spellings)
and splits a `|`-separated list into several numbers, which
`org.civicrm.sms.twilio` accepts (com.blackbricksoftware.twiliosms 0.2 and
later send from one). Both providers pass `$to = NULL` to
`processInbound()`, so it reads To/From of an incoming message from the
webhook request through the provider's `retrieve()` (never aborting on a
missing key), and returns nothing when To is missing.

Other providers add a resolver on the `sms_chat.resolvers` event:

```php
Civi::dispatcher()->addListener('sms_chat.resolvers', function ($event) {
  $event->resolvers[] = new MyProviderLineResolver();
});
```

Anything that does not implement the interface is dropped, and a failing
listener is logged without losing the resolvers registered before it. A
provider without a resolver still works as a line: it is named by its title,
has no numbers, and its incoming messages are not attributed.

## Incoming messages

The provider's `inbound()` calls `CRM_SMS_Provider::processInbound()`, which
fires `hook_civicrm_inboundSMS`, attaches the message to a contact (creating
one when no phone matches) and records the `Inbound SMS` activity, with the
message body as `details` and the sender as `phone_number`. The chat shows
whatever contact core chose.

`InboundLineTaggerSubscriber` has three listeners for one message:

1. **`hook_civicrm_inboundSMS`, priority 10.** Asks the resolvers for the
   message's To/From, using the provider that is handling the webhook, and
   keeps them for the request. The message is not changed.
2. **`hook_civicrm_inboundSMS`, priority -1000**, after every other listener,
   including extensions' hook functions (core dispatches those at -100).
   Notes the sender as it now stands, which is what `processInbound()`
   records as `phone_number`. With `sms_chat_details_preamble` on and the To
   number known, it rewrites the body to
   `<p>From: …<br />To: …</p><hr /><p>…</p>` (every value escaped, the body's
   line breaks as `<br />`). Core stores that body as the activity's details.
   Running last means other handlers see the message as received. A body
   that already starts with a From/To block in that shape naming the same
   line, written by another handler, is left as it is (`Preamble::present()`):
   wrapping it again would show the inner block as text in the chat. A block
   naming another number is wrapped like any other text.
3. **`hook_civicrm_post`** on the new `Inbound SMS` activity whose
   `phone_number` is that sender: writes `line_number` (To) and
   `peer_number` (From) to the custom fields. Any other activity created in
   the request is left alone.

Each step catches its own failures and logs them; tagging never stops the
message from being recorded.

## Permissions

There is no new permission model.

- The tab is added for every contact; the page refuses users who cannot view
  the contact.
- `SmsChat.send` requires `send SMS`; the other actions require
  `access CiviCRM`.
- `getMessages` and `send` refuse, with an authorization error, a user who
  cannot view the contact. `send` checks this before anything else, so no
  refusal text (which may name the number) reaches such a user. `getContext`
  reads the contact and its phones with permission checks, so for such a user
  it fails as "not found".
- Thread reads use API4 with permission checks, so activity ACLs apply to the
  thread exactly as they do to the activity list. Senders' display names are
  read without checks, so a message always says who sent it.
- The `SMS_Chat` values (line and contact number) of the messages shown are
  read without permission checks, as are the ids of a line's messages for the
  line filter, so line labels and line chips work for every viewer who can
  see the messages, whatever their access to that custom group. They only
  name the line and the contact's number of a message the viewer can already
  see; which messages are shown, and in which pages, is decided by the
  permission-checked query alone. `canFilter` only reflects whether the
  custom fields are active.
- The allowed-recipients list is returned only to users with `send SMS`;
  others get its length.
- The line filter is a view control, not a security boundary.
- As with any API4 action, server-side calls with `checkPermissions` off skip
  these checks.

## API

Three API4 actions on `SmsChat`; the UI uses nothing else. Parameters are
declared without PHP types (documented with `@var`) and cast in `_run()`, so
a missing or malformed value is an API error rather than a PHP error.

### `getContext(contactId)`

One call with everything the header and composer need (`result[0]`):

| Field | Meaning |
|---|---|
| `contact` | `{id, displayName, contactType}` |
| `phones` | Usable mobiles, primary first: `[{id, phone, numeric, isPrimary}]` (phone type Mobile, non-empty `phone_numeric`) |
| `recipient` | The number a send goes to: the first usable mobile, as `PhoneNumber::recipient()` writes it (below); `null` without one |
| `allPhones` | Every phone, so the UI can explain a missing Mobile: `[{id, phone, type, location, isPrimary, isMobile}]` |
| `lines` | `[{id, title, numbers[], isDefault}]` |
| `canSms`, `blockers` | Whether a send can go, and if not why (see [Recipient checks](#recipient-checks)) |
| `optOut` | `{at, keyword, lineTitle}` when the contact has opted out, else `null` |
| `sharedWith` | `{count, visible: [{id, displayName}]}`: other contacts with the same number |
| `maxChars` | 460 (core's `CRM_SMS_Provider::MAX_SMS_CHAR`) |
| `sendMode` | `live` or `test` |
| `lockdown` | `{active, environment, allowed[], allowedCount}` |
| `canFilter` | Whether line filtering works: the `SMS_Chat` custom fields are active. The same for every viewer |
| `now` | The server's time, `YYYY-MM-DD HH:MM:SS`, on the same clock as message times |
| `viewer` | `{contactId, displayName}` of the logged-in user |

### `getMessages(contactId, sinceId?, beforeId? + beforeAt?, limit = 50, lineId?, changedSince?)`

The thread, oldest first:

- **No cursor:** the newest `limit` messages (1 to 500).
- **`beforeId` + `beforeAt`:** the newest `limit` messages strictly before
  that (date, id). The cursor is the pair, because ids do not follow
  `activity_date_time` (imports, back-dated activities, edited dates).
- **`sinceId`:** every message with a greater id, uncapped. This is the poll.
  With `changedSince`, it also returns rows whose `modified_date` is at or
  after `changedSince` less 120 seconds: rows the client already holds whose
  status changed, and rows committed after a row with a higher id. The client
  merges by id. `changedSince` is ignored without `sinceId`, and an
  unreadable date is an API error.
- **`lineId`:** one line's messages, or `0` for Unknown. A row belongs to
  the line whose numbers include its `line_number`, or, for an inbound row
  without one, the To of its details preamble. Unknown is the exact
  complement of the current lines' chips: every row not attributable to a
  current line, including rows on retired numbers. A line with no numbers
  returns nothing. `lineId` is ignored when the custom fields are not
  active.

The filter is applied in the query, so a filtered view pages like the full
thread: a query without permission checks collects the ids of the line's
messages that pass the same cursor, and the permission-checked query is
limited to those ids. `countMatched` is the number of rows returned, plus one
when older history exists (first and history pages), so the client reads
"has more" as `countMatched > rows`.

The query is `Activity.get` with an explicit inner join to `ActivityContact`
(contact and Activity Targets record type in the WHERE clause, so a join the
API declines fails the query instead of dropping the condition), the two
activity types by name, and `is_deleted = 0`. The explicit join produces the
same SQL on every supported core version. It does not select the `SMS_Chat`
fields: their values for the returned rows are read in one more query, by
id, without permission checks.

Each message is:

```
{ id, direction: 'in'|'out', body, line, lineId, lineTitle, peer, at, sid,
  senderContactId, senderName, kind: 'message'|'tapback'|'empty',
  status, undelivered, error, modified }
```

- `line` and `peer` are normalized numbers; `lineId` and `lineTitle` name the
  current line that owns `line`.
- `status` is the activity status name. `undelivered` is true for an outbound
  row whose status is Unreachable (com.blackbricksoftware.twiliosms sets it
  when Twilio reports the message undelivered or failed), and `error` is then
  the activity's subject, where that provider records the reason.
- `modified` is the row's `modified_date`, the client's `changedSince`
  cursor.

#### Reading `details`

`details` comes in several shapes: plain text, a `From: … To: …` block
followed by `<hr>` (with or without tags), and HTML from CiviCRM's rich-text
editor when someone edits the activity. `Conversation::parseDetails()`:

- removes a leading From/To block from inbound rows only (outbound text that
  starts with "From:" is kept), and returns its numbers;
- treats a row as HTML only when it starts with a block tag such as `<p>`,
  or when its inbound preamble is written with tags. Then line-ending tags
  become line breaks, a fixed list of known tags is removed, and entities are
  decoded. Nothing else is treated as a tag, so "I <3 you" and "x<y" survive;
- returns everything else as typed, and drops zero-width characters (keeping
  a joiner between emoji).

`kind` is `empty` when no text is left (a picture-only message: the provider
records no text) and `tapback` when the whole message has the shape of an iOS
reaction ("👍 to “…”", "Removed 👍 from “…”", "Liked “…”", and the
localized "a"/"de"/"para" forms), which arrive as ordinary messages.

### `send(contactId, providerId, text, clientRef?)`

Sends one message and returns its DTO as `result[0]`; see
[Sending](#sending). `clientRef` (at most 64 characters) identifies one typed
message: the UI sends a UUID and reuses it on Retry.

- A repeat of a `clientRef` for the same contact within 24 hours returns the
  first message's DTO without sending again.
- A repeat while the first attempt is still in progress fails with
  `error_code` `in_progress` ("This message is already being sent.").
- Refusals (blockers, the allowed list, the lockdown) fail with a message
  meant for the user, and nothing is recorded. A provider failure removes the
  parent activity and fails with the provider's message; the `clientRef` can
  then be retried.
- A successful send always returns a row: if the delivery cannot be read
  back, one built from what the sender knows.

## Sending

`Sender::send()`:

1. Trims the text; it must be non-empty and at most 460 characters (counted
   in Unicode code points). It is sent literally: no tokens, no Smarty.
2. With a `clientRef`, claims it under a lock (`Civi::lockManager()`, a
   3-second wait): a finished result in the cache is returned as is; a busy
   lock or a pending marker means `in_progress`; otherwise a pending marker
   is stored for 10 minutes, so a request that died does not block the
   reference for long.
3. Checks the line exists, reads the contact's state without permission
   checks (the action has already checked `send SMS` and contact
   visibility), and refuses on any contact blocker (all but `no_permission`,
   `not_allowed` and `locked_down`); then asks `RecipientGuard`, which gives
   its own reason.
4. Loads the provider before anything is recorded: it is asked which number
   the message leaves from. Outside test mode, a provider that cannot be
   loaded fails the send.
5. Creates the parent `SMS` activity (source: the logged-in contact; target:
   the contact; subject `SMS Chat via <line title>`, or
   `SMS Chat via <line title> (test mode, not sent)`; the line fields set).
6. Calls the provider's `send()` directly with the parameters core would pass
   (`To`, `contact_id`, `parent_activity_id`, `provider_id`,
   `activity_subject`). In test mode it calls nothing and uses `TEST-…` as
   the message id. A thrown exception or a returned `PEAR_Error` fails the
   send: the parent activity is deleted, the client reference released, the
   error logged, and the provider's message returned to the UI.
7. From here on the message has gone, so nothing reports a failure (a retry
   would text the person again). It finds the provider's `SMS delivery`
   activity (created after the parent, targeting the contact, with the
   message id as its result) and writes the line fields to it; a provider that
   records none, and test mode, get one recorded here. A failure in this step
   is logged.
8. Stores the result under the `clientRef` for 24 hours and returns it.

Core's `CRM_Activity_BAO_Activity::sendSMSMessage()` is not used because a
provider that returns a `PEAR_Error` instead of throwing (as
`org.civicrm.sms.twilio` does) is reported as a success there, and a chat
must show the failure. (`sendSMS()` is deprecated since 5.71.)

Refusals are `CRM_Core_Exception`s with `show_detailed_error`, so core's
API4 endpoint passes their message to users without `view debug output`.
The `in_progress` refusal also carries `validation` data, which makes the
endpoint return its `error_code`; the UI matches either the code or the
message.

### Recipient number

`PhoneNumber::recipient()` turns the first usable mobile into the number a
message goes to:

- written with a leading `+`: `+` and its digits, as written;
- 10 digits: a North American number, `+1` is added;
- anything else: `+` and its digits (so 11 digits starting with 1 keep their
  country code).

The caller cannot choose a number: it always comes from the contact's
record, so consent checks cannot be bypassed.

### Recipient checks

`blockers` lists, in this order, every reason a send cannot go:

| Blocker | Meaning |
|---|---|
| `no_permission` | The user lacks `send SMS` |
| `no_provider` | No line |
| `deceased` | The contact is deceased |
| `do_not_sms` | The contact is set to "Do not SMS" |
| `no_mobile` | No phone of type Mobile with a number (core only texts Mobile phones) |
| `deleted` | The contact is in the trash (core would file a reply on another contact) |
| `not_allowed` | The allowed-recipients list is set and the number is not on it |
| `locked_down` | The lockdown is in force, the list is empty and test mode is off |
| `opted_out` | The contact's latest keyword reply is an opt-out |

The composer shows each one before Send; `send` enforces the same rules.

### Opt-outs

Twilio recognises the opt-out keywords STOP, STOPALL, UNSUBSCRIBE, CANCEL,
END, QUIT, REVOKE and OPTOUT, but blocks only the number (or Messaging
Service) the reply was sent to, and still forwards the message to the
webhook. A site
with several lines must not text the person from another one, so `opted_out`
blocks every line until the contact replies START, YES or UNSTOP.

A message counts when its whole text, trimmed and case-insensitive, is one of
the keywords. A first filter in SQL reads the contact's `Inbound SMS`
activities whose details are at most 400 characters and contain one of the
keywords as a substring, newest first, in batches of 50 (each batch strictly
before the last row of the previous one, by date and id). Each row is then
parsed as above. The first batch that holds an exact keyword decides: its
newest keyword message, opt-out or opt-in. When the rows run out without
one, the contact has not opted out. The check therefore covers the whole
history, however many other replies match the filter. The line is the
message's `line_number`, or the To of its preamble. The check reads without
permission checks, so the block holds for every user.

### Shared numbers

Core files a reply on a contact whose phone ends with the sender's number.
When the recipient's number is also on other contacts (duplicates,
households), a reply to a message sent from this contact's tab may be filed
on one of them. `sharedWith` counts other contacts, not in the trash, with a
phone whose digits end with the recipient's last 10 digits, and names up to
25 of them that the viewer may see; the composer shows it as a banner with
links. The count uses a leading-wildcard `LIKE` on `phone_numeric`, which
cannot use an index; a failure is logged and reported as no shared contacts.

## Non-production safety

A copy of a production database carries the production provider
credentials, and CiviCRM does not redirect SMS the way it can redirect mail.
`RecipientGuard` applies, before anything reaches a provider:

- **Allowed recipients** (`sms_chat_allowed_recipients`): numbers and
  prefixes. When the list is set, nothing else is sent, in every environment
  and in test mode. A number is allowed when its `+digits` form starts with
  an entry's.
- **Lockdown** (`sms_chat_environment_lockdown`, on by default): when the
  CiviCRM environment is not `Production` and the list is empty, nothing is
  sent unless test mode is on.
- **Test mode** (`sms_chat_test_mode`): records the `SMS` and `SMS delivery`
  activities (result `TEST-…`) and never calls the provider. Because it never
  contacts a provider, it works on a locked-down site with an empty list.

These guard only SMS Chat's own sends. Core's Send SMS action, SMS mailings
and scheduled reminders call the provider's `send()` without passing through
this extension, so only the provider's own checks apply to them
(com.blackbricksoftware.twiliosms has an allowed list, lockdown and test mode
of its own). A chat message must pass both.

## Configuration

Settings are ordinary CiviCRM domain settings, each env-loadable through its
`CIVICRM_SMSCHAT_*` `global_name`. Core gives an environment variable
precedence over `$civicrm_setting`, and both over the database; core reads an
environment variable as a raw string, including an empty one.

- **Booleans** (`Config::boolValue()`): blank means the setting's default;
  `0`, `false`, `no` and `off` are off; anything else is on, so a mistyped
  value never turns the lockdown off. A value that is not one of
  `1/true/yes/on/0/false/no/off` is logged once per setting and request, and
  System Status names it when it turns test mode on. This matches
  com.blackbricksoftware.twiliosms.
- **Allowed recipients** (`Config::recipientRestriction()`): split on commas,
  semicolons and line breaks, never on spaces, because an entry may contain
  spaces (`+1 500 555 0006`) and splitting would turn its country code into a
  prefix that matches everything. Each entry is reduced to `+digits`. A value
  with entries but no digits in any of them matches no number. The settings
  page refuses entries with fewer than 4 or more than 15 digits, or with no
  digits; a value from the environment never passes through the form, so it
  is logged and reported by System Status instead.
- **The settings page** shows each setting's description, shows booleans as
  `boolValue()` reads them, and freezes any field whose value comes from the
  environment or `$civicrm_setting`; saving leaves those unchanged.
- **The CiviCRM environment** is core's `environment` setting
  (Administer › System Settings › Debugging and Error Handling, or
  `$civicrm_setting['domain']['environment']`); core has no environment
  variable for it. An empty value counts as `Production`.

## System Status checks

`SystemCheckSubscriber` reports states in which the chat does not do what
staff expect:

| Check | Level | When |
|---|---|---|
| `sms_chat_test_mode` | Error in Production, warning elsewhere | Test mode is on |
| `sms_chat_lockdown` | Notice | The lockdown is in force with an empty list and test mode off, so nothing is sent |
| `sms_chat_custom_data` | Warning | The `SMS_Chat` group or one of its fields is missing or disabled |
| `sms_chat_bundle` | Error | `dist/smschat.js` is missing |
| `sms_chat_allowed_recipients` | Warning | Entries with fewer than 4 digits |
| `sms_chat_allowed_recipients_unmatchable` | Warning | Entries with more than 15 digits, or a value with no digits |

## Uninstall

`hook_civicrm_uninstall` deletes the `sms_chat_*` settings, and the
`smschat_*` rows from before the extension key was `sms_chat`. The
`SMS_Chat` group and its data are kept (cleanup `never`); the group is
released (no longer reserved) so an administrator can delete it. Uninstalling
requires disabling first, which leaves the group and its fields inactive. If
the group is kept, reinstalling matches it and its fields by name and makes
them active and reserved again, with their data. The hook builds its service
directly, because CiviCRM calls it while the extension is inactive. There is
no upgrader and there are no schema changes.

## The UI

- **A custom element.** The tab body arrives through core's AJAX tab loader,
  which only hoists scripts from the `ajax-snippet` region and skips ES
  modules. The page adds the bundle there as a script URL; core's loader adds
  a script URL to the page only once, so the bundle runs once per page. The
  bundle is therefore an IIFE that registers `<sms-chat>` with Vue's
  `defineCustomElement` (guarded against a second define). The element mounts
  every time the tab's HTML is injected and unmounts, stopping its timers,
  when the tab is destroyed. Its shadow root keeps its CSS and CiviCRM's
  apart, and it uses a light colour scheme whatever the admin theme.
- **Strings.** `addScriptUrl` does not scan a file for `ts()` calls, so the
  page passes the bundle through core's `resources.js_strings` scanner and
  adds the translations itself. Every UI string is a literal
  `ts('…', {domain: 'sms_chat'})` in `ui/src/strings.js`. Dates and times use
  CiviCRM's language (`CRM.config.lcMessages`).
- **A missing bundle** is logged, and the tab says so. If the element is
  still not defined ten seconds after the tab loads (the script failed), the
  loading text is replaced by a failure message.
- **The tab entry has an `id`** (`sms_chat`): org.civicrm.contactlayout drops
  tabs without one, and calls the hook with `contact_id = 0` in its editor,
  so the entry is built without per-contact work. Its weight (65) puts it just
  before core's Activities tab (70).
- **Data** goes through `CRM.api4` (session-authenticated; it sends the
  `X-Requested-With` header core requires). The first load is one batched
  request for the context and the newest page. The context is fetched again
  when the chat becomes visible and after a form on the page saves (phones,
  "Do not SMS"), so the header and blockers follow edits.
- **Clock.** Message times are the site's wall-clock `activity_date_time`,
  shown without time-zone conversion. Optimistic messages and the
  Today/Yesterday labels use a clock started from the context's `now`, not
  the browser's.
- **Polling, not push.** CiviCRM has no push channel. The element polls
  `getMessages(sinceId, changedSince)` every 5 seconds, one request at a
  time, while the browser tab is visible and the chat panel is rendered (a
  contact tab that is not selected stays in the page, hidden). On return it
  polls at once. After a failed poll the delay doubles, up to 2 minutes. When
  the session ends or access is withdrawn (HTTP 401/403), polling stops and
  the chat asks for a reload.
- **The poll cursor** is the highest id among rows the server returned for
  the current view (first page, polls, filter reload), never a send result's
  id: a reply stored just before the sent message has a lower id and must
  still be fetched. `changedSince` is the latest `modified` among the rows
  held, so status changes (a delivery later reported as undelivered) replace
  the bubble in place.
- **History.** A new view (the first load, a filter switch) opens at the
  newest message. Older messages load in pages of 50 when the reader scrolls
  up to the top (or presses "Load older messages"), keeping the scroll
  position; scrolling done by the chat itself never loads history. A failed
  history page or filter load shows a notice with Retry instead of clearing
  the thread. A "new messages" pill appears when something arrives while the
  reader is scrolled up.
- **Lines.** Each line's colour follows its provider id (renaming a line or
  changing the default does not recolour anything), from a palette in which
  every colour reaches the WCAG AA ratio against white text. The filter chips
  (All, one per line with numbers, Unknown) appear when there is more than
  one line and `canFilter` is true; the composer's line picker appears when
  there is more than one line. The picker remembers, in `localStorage` under
  `smschat.lines.v2`, only a line the user chose; otherwise it follows the
  current default.
- **Sending** is optimistic: a pending bubble with its own `clientRef`,
  replaced by the stored message, which moves below any message after it
  that is dated earlier. A clear refusal marks it "Not sent" with the reason
  and a Retry link; Retry moves it to the end of the thread with the current
  time, since nothing was stored. No usable answer, or `in_progress`, makes
  the chat check the thread once: a matching new outbound row settles it,
  otherwise it is marked "May have been sent", and Retry reuses the
  `clientRef` (leaving the bubble in place), so the server returns the
  earlier result instead of sending again.
- **The composer** counts characters as the server does (code points),
  estimates SMS segments (GSM-7 or UCS-2), keeps the draft in
  `sessionStorage` per contact, and shows the blockers and the test-mode,
  allowed-list and shared-number banners.
- **Accessibility.** Controls are labelled, filter chips use `aria-pressed`,
  a live region announces new and sent messages, Enter does not send during
  IME composition, and focus moves sensibly after Retry.
- **`dist/` is committed** (and marked generated in `.gitattributes`): a
  composer install takes a tag's tree, so the tag must carry the bundle, and
  no deploy needs Node.

## Testing

- **PHP** (`composer test`, PHPUnit 12): unit tests that run without
  CiviCRM. `tests/phpunit/bootstrap.php` stubs only the CiviCRM classes the
  code under test touches, and `tests/phpunit/Fake/` holds fakes for the
  configuration, cache, locks, log, dispatcher and providers, and for API4
  get actions (each one recorded, with rows the test supplies). `FakeSender`
  overrides `Sender`'s protected seams (lines, contact state, activity
  records, cache, lock), so the send flow, idempotency and failure handling
  are tested without a database. The tests cover settings parsing, the
  recipient guard, recipient numbers, opt-out keywords and the opt-out scan,
  details parsing and tapbacks, line filters and the thread queries, the
  resolvers, inbound tagging, the managed custom fields and the System
  Status checks.
- **UI** (`cd ui && npm test`, `node --test`): the API client and the logic
  in `ui/src/lib/` (merging and reconciling rows, the poll cursor and
  backoff, error classification, segments, dates, colours and their
  contrast, the remembered line, and the thread's scrolling and history
  loading).
- **CI** runs both, lints every PHP file on PHP 8.3, 8.4 and 8.5, checks
  that `info.xml` and `ui/package*.json` agree on the version, and fails when
  the committed `dist/` differs from a fresh build.

## Known limitations

- **Per-user time zones.** `activity_date_time` is a wall-clock value
  written in the PHP time zone of the request that created the activity: the
  sender's for chat messages, the site default for replies recorded by the
  webhook. Where users have their own time zones (Standalone, Drupal),
  messages sent by a user in another zone are stored in that zone, so they
  show the wrong time and sort out of place against replies, and the history
  cursor and day labels follow. Sites where every request uses one time zone
  are unaffected.
- Outbound history from before the extension, and outbound sent through
  core's SMS forms, mailings and reminders, has no line; it appears under All
  and Unknown.
- Which contact an incoming message belongs to is decided by core's
  inbound processing; the chat shows the result and warns about shared
  numbers.
- Delivery status shows only for providers that mark the `SMS delivery`
  activity Unreachable.
- A filtered first page or history page first reads, without a limit, the
  ids of every message of that line (or of Unknown) in the contact's thread
  before its cursor, so its cost grows with very long threads.
- Core's tab loader fetches the bundle with a synchronous request the first
  time the tab opens on a page.
- A login page reached by redirect (HTTP 200, not JSON) is treated as no
  usable answer, so polling backs off instead of stopping with "Reload the
  page".
- One thread per contact, with a line filter, rather than a thread per line.
- No read/unread state: activities have no read flag.

## Possible future work

- A cross-contact inbox of recent conversations, filterable by line.
- Unread tracking, a tab count badge and browser notifications.
- Inbound contact matching by full international number, preferring the
  contact last texted from that number.
- Ordering and showing messages by a time-zone-independent column.

## Build and release

`cd ui && npm ci && npm run build` writes `dist/smschat.js` (Vite, IIFE,
custom-element mode, styles inside the bundle, the `ts()` calls kept
literal). The release workflow checks that the tag matches `info.xml` and
`ui/package*.json`, runs the tests, rebuilds the bundle and fails if the
committed copy differs, and attaches a zip holding one `sms_chat/` folder
(without `ui/`, tests, CI files or `vendor/`). See README for the release
steps.
