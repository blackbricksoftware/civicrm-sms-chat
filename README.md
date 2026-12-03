# SMS Chat for CiviCRM

A Google Messages-style SMS conversation tab on the contact record. Open a
contact, choose **SMS Chat**, and see the whole thread (incoming and
outgoing, across all your SMS lines). Type, send, and see replies appear
without reloading.

![SMS Chat tab on a contact record](images/sms_chat.png)

Messages are CiviCRM's own `Inbound SMS` and `SMS delivery` activities, so
they stay visible in the activity list, reports and SearchKit. There is no
separate message store.

- **Several lines.** Each active SMS provider is a line, named by its title.
  View the thread for one line or for all of them.
- **Twilio included.** Other providers can be added with a line resolver
  (see [For developers](#for-developers)).
- **No new permissions.** If you can view a contact, you can read its thread
  (the messages your activity access allows). With `send SMS` you can also
  send.
- **Opt-outs respected.** A contact who replied STOP is not texted from any
  line until they reply START.
- **Safe copies of production.** Outside a `Production` environment, SMS
  Chat sends only to an allowed-recipients list.

This is an [extension for CiviCRM](https://docs.civicrm.org/sysadmin/en/latest/customize/extensions/),
licensed under [AGPL-3.0](LICENSE.txt). [DESIGN.md](DESIGN.md) explains how
it works.

## Status

Stable (1.x). Changes, and what to check when upgrading, are listed in
[CHANGELOG.md](CHANGELOG.md).

## Requirements

- CiviCRM 6.10 or later
- PHP 8.3 to 8.5
- An SMS provider, to send. Without one the tab is read-only.

## Installation

With composer, require `blackbricksoftware/civicrm-sms-chat` (type
`civicrm-ext`; it declares `installer-name: sms_chat`, so it installs to
`ext/sms_chat`) and enable it:

    cv en sms_chat

An existing `installer-paths` entry that maps the package to `ext/sms_chat`
keeps working.

Or install a release zip with `cv`:

    cv dl sms_chat@https://github.com/blackbricksoftware/civicrm-sms-chat/releases/download/vX.Y.Z/sms_chat.zip

or download `sms_chat.zip` from a
[release](https://github.com/blackbricksoftware/civicrm-sms-chat/releases),
unzip it in your extensions directory (it holds a `sms_chat` folder), and
enable it under Administer › System Settings › Extensions.

The directory name must be the extension key, `sms_chat`.

## Upgrading

Read the [CHANGELOG.md](CHANGELOG.md) entries for every version you are
moving past; 1.0.0 lists what to check when coming from 0.0.x. Composer
constraints written for 0.0.x (such as `~0.0.5`) do not select 1.x: require
`^1.0`. After deploying, clear caches (`cv flush`) and review Administer ›
Administration Console › System Status. There are no database upgrade steps.

## What it adds

- An **SMS Chat** tab on every contact, just before Activities.
- A reserved custom field group, **SMS Chat** (Line Number, Contact Number),
  on `SMS`, `SMS delivery` and `Inbound SMS` activities. It records which line
  and which of the contact's numbers each message used.
- Optionally, a `From: … To: …` heading at the start of an incoming
  message's details, so the activity list shows which line it arrived on
  (setting below). It is added to messages whose line SMS Chat can identify
  (from a provider with a line resolver, such as the Twilio providers),
  after other extensions' inbound SMS handlers have run, so they see the
  message as it was received. It is not added when one of them has already
  written the same heading for that line.
- Administer › System Settings › SMS Chat.
- System Status checks for test mode, a lockdown that refuses every send,
  disabled SMS Chat custom fields, a missing interface file, and
  allowed-recipient entries that match too much or nothing.

## Using the chat

- The thread shows every text with the contact, newest at the bottom;
  scroll up for older messages. New messages, and messages reported as not
  delivered, appear within a few seconds while the tab is open and visible.
- With more than one line, chips filter the thread (All, one per line that
  has numbers, and Unknown for messages no current line accounts for), and
  the composer has a line picker. The picker remembers, in this browser, the
  line you last chose for each contact.
- Each message shows who sent it, and the contact's number and the line when
  they are known. A message the provider reports as undelivered shows "Not
  delivered" and the reason.
- When the contact cannot be texted, the composer is disabled and says why:
  no phone of type Mobile, "Do not SMS", deceased, in the trash, opted out,
  not on the allowed-recipients list, sending locked down, no SMS provider,
  or no `send SMS` permission.
- Banners say when test mode is on, when sending is limited to an
  allowed-recipients list, and when the contact's number is also on other
  contacts (a reply from it may be filed on one of them; the banner links to
  those you may view).
- If the answer to a send is lost (a dropped connection, say), the message
  is marked "May have been sent". Retry checks for the earlier attempt
  before sending, so the contact is not texted twice.
- The counter shows characters (up to 460) and how many SMS segments the
  message takes. Unsent text survives reloading the page in the same browser
  tab.

### Recipient number

A message goes to the contact's first phone of type Mobile (the primary
phone, if it is a Mobile). A number stored with a leading `+` is used as
written. A 10-digit number without one is taken as North American and gets
`+1`; any other number gets a `+` before its digits. The chat header shows
the number a message goes to. Store numbers outside North America in
international format (`+44…`).

### Opt-outs

A contact is not texted from any line when the latest of their replies that
consists of just one of these words is an opt-out:

- opt-out: STOP, STOPALL, UNSUBSCRIBE, CANCEL, END, QUIT, REVOKE, OPTOUT;
- opt-in: START, YES, UNSTOP.

Case and surrounding spaces do not matter. The composer shows the word, the
date and the line it arrived on. Providers such as Twilio block only the
number the STOP was sent to; SMS Chat blocks every line. It does not change
the contact's "Do not SMS" setting.

## Twilio

Provider rows of [com.blackbricksoftware.twiliosms](https://github.com/blackbricksoftware/civicrm-twilio-sms)
and `org.civicrm.sms.twilio` are lines out of the box:

- A line's numbers come from the row's `From=` API parameter. A row with
  several numbers (`From=+15005550006|+15005550007`, which
  `org.civicrm.sms.twilio` accepts) is one line, and incoming messages to any
  of them are attributed to it. com.blackbricksoftware.twiliosms 0.2 and
  later send from one number per row: make a row, and so a line, for each
  number.
- Chat messages are recorded with the number they are sent from when the
  provider says which one (com.blackbricksoftware.twiliosms). Otherwise
  (`org.civicrm.sms.twilio`, which picks one at random, or a Messaging
  Service row) they are recorded with the line's first number.
- A row that sends through a Messaging Service (`MessagingServiceSid=MG…`)
  has no numbers of its own. List its numbers in `From=` as well, so incoming
  messages to them are attributed to the line (com.blackbricksoftware.twiliosms
  0.2 and later accept a single number there).
- Both extensions check recipients. A number must be on each extension's
  allowed-recipients list when that list is set, and outside `Production`
  each extension's lockdown refuses everything while its list is empty. On a
  staging copy, put your test numbers on both lists.
- com.blackbricksoftware.twiliosms marks a message Twilio reports as
  undelivered or failed, and the chat shows it as "Not delivered" with the
  reason.

## Configuration

Administer › System Settings › SMS Chat. Every setting can also be supplied
by an environment variable or by `$civicrm_setting` in
`civicrm.settings.php`. Those take precedence over the database (the
environment variable wins over `$civicrm_setting`), and the settings page
shows the field read-only.

| Env var | Setting | Notes |
|---|---|---|
| `CIVICRM_SMSCHAT_ENVIRONMENT_LOCKDOWN` | `sms_chat_environment_lockdown` | Default on. Outside a `Production` CiviCRM environment, SMS Chat texts only allowed recipients, and nobody while the list is empty (unless test mode is on). |
| `CIVICRM_SMSCHAT_ALLOWED_RECIPIENTS` | `sms_chat_allowed_recipients` | Numbers and/or prefixes in international format (`+15005550006, +1500555`), separated by commas, semicolons or line breaks. Spaces do not separate entries: `+1 500 555 0006` is one number. Entries should have 4 to 15 digits; the settings page refuses others and System Status flags them. When set, nothing else is texted, in any environment and in test mode. A value with no digits in it allows no number. |
| `CIVICRM_SMSCHAT_TEST_MODE` | `sms_chat_test_mode` | Record messages as `SMS` and `SMS delivery` activities (subject "SMS Chat via … (test mode, not sent)", result `TEST-…`) without handing them to the provider. A non-empty allowed-recipients list still applies. |
| `CIVICRM_SMSCHAT_DETAILS_PREAMBLE` | `sms_chat_details_preamble` | Default on. Add `From: … To: …` to the start of the details of incoming messages whose line SMS Chat can identify (from a provider with a line resolver, such as the Twilio providers), after other inbound SMS handlers have run. It is not added when another handler has already written the same block (one naming that line). The SMS Chat custom fields are written for those messages either way. |

Booleans: `0`, `false`, `no` and `off` are off; `1`, `true`, `yes`, `on` (or
any other value) are on; a variable that is set but empty means the default.
Any value other than those eight is logged as a warning.

Set the CiviCRM environment to anything but `Production` on development and
staging copies of production data. That is what turns on the lockdown. Set
it under Administer › System Settings › Debugging and Error Handling, or pin
it in `civicrm.settings.php` with
`$civicrm_setting['domain']['environment'] = 'Staging';`. Core has no
environment variable for it. Production sites must leave it set to
`Production`.

### What the lockdown covers

The lockdown, the allowed-recipients list and test mode apply only to
messages sent from SMS Chat. Core's Send SMS action, SMS mailings and
scheduled reminders hand messages straight to the SMS provider, so only the
provider's own checks apply to them (com.blackbricksoftware.twiliosms has an
allowed-recipients list, lockdown and test mode that cover every send through
its provider rows).

## Known limitations

- **Per-user time zones.** A message's time is stored in the time zone of
  the request that recorded it: the sender's for messages sent from the chat,
  the site's for replies. On Standalone and Drupal sites where users have
  their own time zones, messages sent by users in another zone show the
  wrong time and sort out of place against replies. Use one time zone for
  all users.
- **Which contact a reply is filed on** is decided by core's inbound SMS
  processing; the chat shows the result. When the contact's number is also on
  other contacts, the composer says so.
- Messages sent outside the chat (core's Send SMS, SMS mailings, reminders)
  and outgoing history from before the extension have no line. They appear
  under All and Unknown.
- "Not delivered" appears only for providers that mark the `SMS delivery`
  activity Unreachable, as com.blackbricksoftware.twiliosms does.
- There is no unread state, and no notification outside the open tab.

## Uninstalling

Disabling the extension also disables the SMS Chat custom field group and
its two fields (core does this for an extension's managed records); enabling
the extension again re-activates them. Uninstalling removes the extension's
settings (`sms_chat_*`, and `smschat_*` from older versions). The custom
field group and its data are kept, and the group is no longer reserved, so
it can be deleted under Administer › Customize Data and Screens › Custom
Fields. If it is kept, reinstalling makes the group and its fields active
and reserved again, with their data.

## For developers

Provider-specific knowledge is a line resolver,
`BlackBrickSoftware\CiviCRMSmsChat\Line\LineResolverInterface`:

```php
interface LineResolverInterface {
  // Whether this resolver handles the SmsProvider row (id, name, title, api_params, ...).
  public function supports(array $provider): bool;
  // The numbers the row sends from, E.164 where possible.
  public function providerNumbers(array $provider): array;
  // ['to' => ?string, 'from' => ?string] of the incoming message being
  // processed, or NULL when this resolver cannot tell.
  public function inboundNumbers(\CRM_SMS_Provider $provider, \CRM_SMS_Message $message): ?array;
}
```

Register one on the `sms_chat.resolvers` event:

```php
Civi::dispatcher()->addListener('sms_chat.resolvers', function ($event) {
  $event->resolvers[] = new MyProviderLineResolver();
});
```

A provider without a resolver is still a line, named by its title, without
numbers. Its incoming messages are not attributed to it, and it gets no
filter chip.

A provider class with a `fromNumberFor(string $to): ?string` method is asked
which number a chat message to `$to` leaves from, and that number is
recorded. Without the method, or when it returns `NULL`, the line's first
number is recorded.

The UI talks to three API4 actions: `SmsChat.getContext`,
`SmsChat.getMessages` and `SmsChat.send` (which needs `send SMS`). Their
parameters and results are described in [DESIGN.md](DESIGN.md#api).

Hooks are wired in `sms_chat.php`'s `hook_civicrm_container()`, one
`EventSubscriber` per feature under
`BlackBrickSoftware\CiviCRMSmsChat\Subscriber\`. Comment out a feature's
`addSubscriber` line and `cv flush` to turn it off:

| Subscriber | Purpose |
|---|---|
| `ChatTabSubscriber` | The SMS Chat tab on contact records |
| `InboundLineTaggerSubscriber` | Line attribution, and the optional preamble, for incoming messages |
| `SettingsFormSubscriber` | Freezes environment-managed fields on the settings page |
| `NavigationMenuSubscriber` | Adds Administer › System Settings › SMS Chat |
| `SystemCheckSubscriber` | System Status checks |

## Releasing

1. `cd ui && npm version X.Y.Z --no-git-tag-version && npm ci && npm test && npm run build`,
   then commit `dist/` with `package.json` and `package-lock.json`. Tags must
   carry the bundle, because composer installs take a tag's tree.
   `npm version` keeps `package.json` and `package-lock.json` in step.
2. In `info.xml`, bump `<version>` and `<releaseDate>` (and `<develStage>`
   when it changes). Add the entry to `CHANGELOG.md`, then commit.
3. Tag `vX.Y.Z` and push the tag. The release workflow checks that the tag,
   `info.xml` and `ui/package*.json` versions agree, runs the UI and PHP
   tests, rebuilds the bundle and fails if the committed `dist/` differs,
   then attaches `sms_chat.zip` (one `sms_chat/` folder) to a GitHub release.

The Tests workflow runs the same version and bundle checks, and the PHP
tests on PHP 8.3, 8.4 and 8.5, on every push to `master` and every pull
request.

## Development

    composer install
    composer test
    cd ui && npm ci && npm test && npm run build

The PHP unit tests run without CiviCRM, with fakes in place of the
database, providers, cache and locks. The UI tests (`node --test`) cover the
API client and the logic under `ui/src/lib/`.

The UI lives in `ui/` (Vue 3 + Vite) and builds to `dist/smschat.js`. The
bundle is an IIFE because CiviCRM's AJAX tab loader cannot load ES modules.
Rebuild and commit `dist/` with every UI change.

If your extensions directory is outside the web root (composer projects using
`civicrm/civicrm-asset-plugin`), assets are served from the published copy:
run `composer civicrm:publish` after each build. Otherwise CiviCRM serves
`dist/` from the extension directory.
