# Lettermint

Integrates the [Lettermint](https://lettermint.co) email service with
Drupal. Drupal stays the source of truth: every message the site sends
through Lettermint is tracked as a `lettermint_message`, signed webhooks
update it, and the stats are built from these rows. Lettermint keeps message
data only for 28 days; the site keeps it as long as it needs.

For a full description of the module, visit the
[project page](https://www.drupal.org/project/lettermint).

Submit bug reports and feature suggestions, or track changes in the
[issue queue](https://www.drupal.org/project/issues/lettermint).


## Table of contents

- Requirements
- Submodules
- Installation
- Configuration
- Troubleshooting
- Maintainers


## Requirements

- Drupal 11.2 or later and PHP 8.3 or later.
- The [Lettermint PHP SDK](https://github.com/lettermint/lettermint-php),
  installed with Composer together with the module.
- A Lettermint account with a project, a verified sending domain and SMTP
  enabled for the project.
- Tokens, kept in `settings.php` (never in config):

  | Token | Abilities | Used for |
  |---|---|---|
  | Sending token (project token, `lm_…`) | Sending | SMTP password, broadcasts |
  | Runtime team token | Webhooks: read; Messages: read; Suppressions: read and write | Health check, suppression sync |
  | Sync team token | Routes: read and write; Webhooks: read and write | `drush lettermint:sync`, `lettermint:webhook:*` |

  Write does not include read at Lettermint, so switch on both where both
  are listed, and leave "Full access" off. Restrict the team tokens to the
  IP addresses of your production server.
- Transactional mail is sent through Lettermint's SMTP server
  (`smtp.lettermint.co`, user `lettermint`, the sending token as password).


## Submodules

- **Lettermint** (`lettermint`): the base module. SDK client, Lettermint
  routes as config entities, the webhook endpoint `/lettermint/webhook` with
  signature check, the event store, one Drupal event per webhook event
  type, messages and tracked links, a mirror of the suppressions, stats,
  health check and Drush commands.
- **Lettermint Transactional** (`lettermint_transactional`): tracks the
  site's mails. It provides the mail plugin "Lettermint (tracked SMTP)",
  which wraps core's Symfony mailer plugin and adds the Lettermint route,
  tags and metadata headers.
- **Lettermint Symfony Mailer** (`lettermint_symfony_mailer`): the same
  tracking for sites that send through
  [Drupal Symfony Mailer](https://www.drupal.org/project/symfony_mailer),
  and HTML versions of the module mails. Install Drupal Symfony Mailer
  first with `composer require drupal/symfony_mailer`, then enable the
  submodule.
- **Lettermint Broadcast** (`lettermint_broadcast`): sends broadcast
  messages in batches of up to 500 through the Lettermint API, with
  idempotency keys and retries. Other modules provide what is sent through a
  `BroadcastBuilder` plugin.
- **Lettermint Campaign** (`lettermint_campaign`): topics, subscriptions
  with double opt-in and proof of consent, a preferences page and block,
  and campaigns sent to the subscribers of a topic, with stats per campaign.
  Audiences and promoted content are plugins.
- **Lettermint Checks** (`lettermint_checks`): a page that sends test
  messages to Lettermint's test addresses through both pipelines and
  compares the webhook events that come back with what each scenario
  expects.
- **Lettermint Dev** (`lettermint_dev`): for development sites only. Logs
  the webhook requests, shows how each was handled, and composes and
  replays signed events locally. It does nothing unless
  `$settings['lettermint_dev'] = TRUE;`.

Developers find the hooks and plugin types in the `*.api.php` files.


## Installation

Install with Composer, which also installs the SDK:

```
composer require drupal/lettermint
```

Then enable the submodules you need. See
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules)
for further information.


## Configuration

1. Add the tokens and Lettermint IDs to `settings.php`:

   ```php
   $settings['lettermint'] = [
     'sending_token' => getenv('LETTERMINT_SENDING_TOKEN'),
     'team_token' => getenv('LETTERMINT_TEAM_TOKEN'),
     // Set only for a single drush call:
     // LETTERMINT_SYNC_TOKEN=… drush lettermint:sync
     'sync_token' => getenv('LETTERMINT_SYNC_TOKEN') ?: NULL,
     'webhook_secret' => getenv('LETTERMINT_WEBHOOK_SECRET'),
     'webhook_id' => getenv('LETTERMINT_WEBHOOK_ID'),
     'project_id' => getenv('LETTERMINT_PROJECT_ID'),
     // Optional: staff inboxes the checks page may send to.
     'check_recipients' => ['staff@example.org'],
   ];
   ```

   Set them on the production site only. Without a sending token, the
   broadcast worker sends nothing, so other environments can't send by
   accident.
2. Create the webhook once with
   `drush lettermint:webhook:create --uri=https://example.org`. Lettermint
   shows the signing secret only now: store it as `webhook_secret`, and the
   printed ID as `webhook_id`. `drush lettermint:webhook:test` sends a test
   event to check that the site receives it.
3. Apply the routes and the webhook settings to Lettermint with
   `drush lettermint:sync`. It shows the difference and applies it after
   confirmation; it never deletes anything at Lettermint.
4. For transactional mail without Drupal Symfony Mailer, set core's mailer
   DSN (`system.mail` `mailer_dsn`) to Lettermint's SMTP server and select
   the `lettermint` mail plugin in `system.mail` `interface` (default or
   per module), or as sender in Mail System. With Drupal Symfony Mailer,
   enable Lettermint Symfony Mailer and set the SMTP server on the
   transport instead.
5. Check the setup at Configuration » Web services » Lettermint
   (`/admin/config/services/lettermint`) and on the status report, and
   grant the module permissions to the roles that need them.
6. With Lettermint Campaign, choose who handles the unsubscribe at
   `/admin/config/services/lettermint/campaigns`: `own` (the default) sends
   the site's one-click `List-Unsubscribe` headers; `hosted` sends none, so
   Lettermint's hosted unsubscribe page applies.

Cron runs the webhook event queue, the broadcast and campaign queues, the
hourly health check, the nightly suppression sync and the cleanup of
personal data after 30 days, so cron must run regularly. The campaign
mails and the confirmation reminders are built during cron; their links
use the site URL a campaign was saved with and the one a subscriber
subscribed on, so cron needs no `--uri` for them. Those are stored only
when `trusted_host_patterns` is set in settings.php. A site with several
domains offers them in the campaign form through
`hook_lettermint_campaign_base_urls_alter()`.


## Troubleshooting

- **The webhook answers 503:** `webhook_secret` is missing or does not
  match the webhook's secret. Lettermint retries such deliveries, so they
  arrive once the secret is right.
- **The status report shows "Health check off":** the runtime team token
  or the webhook ID is missing.
- **Mails are sent but not tracked:** a mail is tracked only when it goes
  through the `lettermint` mail plugin (or Drupal Symfony Mailer with the
  submodule), the SMTP host is on `lettermint.co`, and it has exactly one
  To address and no Cc or Bcc. The checks page lists what is missing.
- **The health check reports an authorization error:** the server's IP
  address changed; update the allowlist of both team tokens.
- **Failed webhook deliveries:** retry them within 7 days with
  `drush lettermint:webhook:retry --failed`.
- **Campaign mails have no List-Unsubscribe headers, and the log says the
  unsubscribe URL is not https, or that a mail was rendered without a base
  URL:** the campaign or subscription has no stored site URL (saved before
  it existed, or from drush), and cron runs without the site's URL, so the
  links start with `http://default`. Save the campaign in the browser, or
  run cron as `drush cron --uri=https://example.org` (or set
  `DRUSH_OPTIONS_URI`).
- **Uninstalling Lettermint Transactional is refused:** a `system.mail`
  interface still uses its mail plugin. Choose another plugin first, or
  no mail of the site would go out.


## Maintainers

- [Maintainer name](https://www.drupal.org/u/maintainer)
