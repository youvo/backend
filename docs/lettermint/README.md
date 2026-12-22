# Lettermint integration: transactional, broadcast and campaigns

Date: 2026-11-08. Status: ideation in discussion. Decisions so far are marked "decided by Simon" and collected below. Everything marked *idea* or *open* is still up for discussion. Facts about Lettermint come from its docs as of today (see the appendix, with sources).

## Decisions so far

- **Wording and meaning stay close to Lettermint.** Where Lettermint has a term, we use it with its meaning (see "Vocabulary").
- **Five modules, a mailer submodule and a dev module**: a generic `lettermint` base, `lettermint_transactional`, `lettermint_broadcast`, `lettermint_campaign` and `lettermint_checks`, the submodule `lettermint_symfony_mailer` for sites with symfony_mailer, one glue module `youvo_lettermint` for everything specific to youvo, and `lettermint_dev` (development split only) with the webhook inspector under Development → Lettermint → Webhooks. Site logic plugs in through plugins, hooks and events.
- **Generic tracking**: every message we send, transactional or broadcast, is one `lettermint_message` in the base module. Webhooks, tracking, links and stats work the same for both route types.
- **Webhook events copy Lettermint one to one**: `message.delivered` → `MessageDeliveredEvent`. Listening is configurable, overall and per event.
- **Only prod sends** through Lettermint. Bounces are tested on prod with Lettermint's test addresses.
- **One broadcast route per topic**, right away: `monthly-digest`, `quarterly-update`, `organization-know-how` for the topics `monthly_digest`, `quarterly_update`, `organization_know_how`. Topics live on our side; each points to its route. A route-scoped unsubscribe or complaint at Lettermint (hosted unsubscribe only with the setting `hosted`, see "Unsubscribe and suppressions") then means "this topic", and Lettermint's analytics show engagement per topic.
- **Audience = the topic's subscribers.** Content is composed per recipient later (creative skills ↔ project skills, organization causes).
- **Abstract promoted content**: projects first, courses, blog posts or know-how articles later, through promotion plugins.
- **User-independent stats**: no link between a person's clicks and their later actions. Impact is observed in aggregate (campaign sent → more applications). No per-person engagement data.
- **Tracking with one setting per user** on the profile, on by default (consent was obtained earlier).
- **At most 10,000 recipients per campaign.** Sending takes minutes; the audience is a snapshot at the start of sending and is final: consent isn't checked again per recipient (Simon, 2026-12-07; a short re-check was built and removed again for simplicity). With the setting unsubscribe `hosted`, Lettermint's unsubscribe suppressions still block an address that unsubscribed through a mail link; with `own` (the default) there is none, so a message already queued for that address still goes out.
- **One staff member** can schedule and send a campaign; no second approval.
- **Clicks are matched to what we recorded at send time** (the exact URL per link), not by parsing URL patterns.
- **No grouping of campaigns** for now. Stats across campaigns come later as filtered stats (topic, tags, period).
- **Consent is generic**: double opt-in per topic with proof of consent, in `lettermint_campaign`; youvo's existing consent is migrated.
- **Preferences in three places**: a block, a token-based preference page in the backend, and JSON:API for the frontend profile page.
- **Generic permissions**; youvo grants them to `supervisor`.
- **Campaigns are sent from a noreply address**, without `reply_to`.
- **Anonymized rows are kept forever** for long-term stats.
- **Transactional mail gets a queue** through Symfony Mailer Queue, once it supports symfony_mailer 2.x.
- **The generic modules are independent of the mailer** (Simon, 2026-12-08: "Drupal should decide what mailer is used", phase 9). By default every mail goes through Drupal's mail manager; the submodule `lettermint_symfony_mailer` keeps the symfony_mailer features (youvo's setup). No `lettermint*` module except the submodule needs symfony_mailer, `mailer_transport` or `mailer_policy`.
- **The CMS declares routes and the webhook**, applied by an explicit `drush lettermint:sync` on prod. Two Team API tokens (runtime and sync), both restricted to prod's IPs. No analytics cross-check. The health cron only looks at the webhook.

## Vocabulary

Lettermint has teams, projects, routes, messages, events, tags, metadata and suppressions. It has **no campaign, contact, list, audience, topic or consent object**.

| Lettermint | Meaning there | Ours |
|---|---|---|
| route, `route_type` `transactional` / `broadcast` / `inbound` | "Use transactional routes for one-to-one email that a user action triggers." "Use broadcast routes for email campaigns sent to multiple recipients." Each route has its own settings, suppression list and stats. | `lettermint_route` (config, mirrors a Lettermint route). Inbound is out of scope. |
| `message_type` (analytics) | "The type of the route: `transactional` or `broadcast`." | `lettermint_message.message_type` |
| message | One email to one recipient, with `message_id`, status and events | `lettermint_message`: every message we send |
| broadcast email | "marketing messages sent to multiple recipients at once". A kind of message, not an object. | Messages with `message_type = broadcast` |
| campaign | Prose only: "email campaigns sent to multiple recipients". `campaign` is an example tag name. | `lettermint_campaign`: one curated send to the subscribers of a topic, through a broadcast route. Tag `campaign=42`. |
| event (`message.delivered`, …) | One webhook event | `lettermint_event`, and `MessageDeliveredEvent` etc. |
| suppression (`scope`, `applies_to`, `reason`) | Team, project or route scope; blocks all mail or broadcast mail only | `lettermint_suppression` (mirror) |
| unsubscribe | Reason `unsubscribe`, event `message.unsubscribed` ("Recipient unsubscribed from the mailing list"). Route-scoped. It doesn't change the message status. | `lettermint_subscription.status = unsubscribed`, source `unsubscribe` |
| `destination_url`, `link_index` | Click data | `lettermint_message_link.destination_url` (the URL we put in the message) |
| `tags`, `metadata` | Groupable labels; our IDs for correlation | Same; `metadata.message` = our message UUID |
| *(no term)* audience, subscribers | Prose: "aimed at a broader audience", "your entire subscriber base" | `CampaignAudience` plugin (who receives a campaign); `lettermint_subscription` |
| *(no term)* topic | A mailing list on Lettermint is a broadcast route ("Separate suppression list management" is a reason for several routes) | `lettermint_topic` (config) with a broadcast route |
| *(no term)* stream | Doesn't exist | Not used |

## The one fact that shapes everything

"Broadcast" is only a route type. A campaign on Lettermint is simply many single messages that we send through a broadcast route. Lettermint also forgets quickly:

| Data | Kept at Lettermint |
|---|---|
| Message content, recipients, metadata, message events | 28 days |
| Webhook delivery logs and payloads | 7 days |
| Analytics (aggregates, Pro plan only) | 90 days |
| Raw tracking signals (IP, user agent) | 28 days, then hashed |

A webhook that fails for 72 hours is disabled, and events from that period are never delivered.

So audience, consent, the campaign itself and the long-term event history must live on our side. **Drupal is the source of truth; Lettermint is the delivery and tracking engine.** The structure mirrors Lettermint's model closely: one row per Lettermint route, one per message, one per event, one per suppression.

## Big picture

```
            ┌──────────────────────────── Drupal ────────────────────────────┐
            │ Drupal mail ─▶ lettermint_transactional                        │──▶ transactional route ─▶ inbox
            │                         (creates lettermint_message, headers)  │
 staff ───▶ │ lettermint_campaign ─▶ audience (topic subscribers)            │
            │        │                                                       │
            │        ▼                                                       │
            │ lettermint_broadcast: lettermint_message × N, queue,           │──▶ broadcast route ─▶ inbox
            │   /send/batch ≤500, idempotent, message_id stored              │
            │                                                                │
            │ lettermint: /lettermint/webhook ─▶ lettermint_event (deduped)  │◀── signed webhooks
            │        │ queue                                                 │
            │        ▼                                                       │
            │ MessageDeliveredEvent, MessageClickedEvent, … (one per webhook)│
            │   → base accumulates on lettermint_message / _link             │
            │   → campaign: subscriptions; youvo_lettermint: correspondence, │
            │     email health, logbook                                      │
            │        ▼                                                       │
            │ stats over lettermint_message: by route, type, tags, period    │
            └────────────────────────────────────────────────────────────────┘
```

## Modules

```
lettermint                    client, routes, webhooks, events, messages, links, suppressions, stats
├── lettermint_transactional  Drupal mail through transactional routes (core mail path)
│   └── lettermint_symfony_mailer  tracks symfony_mailer's mails, symfony_mailer versions of the module mails
├── lettermint_broadcast      batch sending through broadcast routes
│   └── lettermint_campaign   campaigns, topics, subscriptions, audiences, promotions
├── lettermint_checks         checks page: test scenarios through both pipelines
└── lettermint_dev            development split only, Development → Lettermint → Webhooks

youvo_lettermint              site glue: plugins, hook implementations, subscribers
  → lettermint_campaign, lettermint_transactional, mailer, projects, academy
```

**`lettermint`** (base). Knows nothing about campaigns or youvo.

- SDK client service, configured from `settings.php` (prod only). The SDK clients send through an HTTP client of core's `http_client_factory`, so `$settings['http_client_config']` (proxy, TLS verification) applies; the SDK still sets its own timeout (30 s), redirect handling and User-Agent on each request.
- `lettermint_route` config entities mirroring the Lettermint routes: slug, `route_type`, `track_opens`, `track_clicks`. Applied to Lettermint by `drush lettermint:sync` (see "Lettermint configuration from the CMS").
- Webhook endpoint with signature check and the listening config (see "Webhooks").
- `lettermint_event`: raw event store, deduplicated.
- One Drupal event per webhook, named after Lettermint's event type. Before dispatching, the message and (for clicks) the link are resolved and put on the event.
- `lettermint_message` and `lettermint_message_link`, and the subscriber that accumulates events on them.
- Tracking per message: route default, overridable through `hook_lettermint_message_tracking_alter()`.
- `lettermint_suppression` mirror, kept current by webhooks and a nightly sync.
- Mail health (`lettermint.mail_health`, `MailHealth::problem()`): why mails to an address don't arrive, from the suppression mirror (address or domain) or a hard bounce as the newest delivery result. Suppressions that block only broadcast mails, or only a known broadcast route, don't count; the route IDs are known after `drush lettermint:sync`. Sites show it where they need it, such as youvo's manager rule.
- Crons: webhook health, suppression sync, privacy cleanup after 30 days.
- Drush: `lettermint:sync`, `lettermint:webhook:create`, `lettermint:webhook:retry`, `lettermint:webhook:test`, `lettermint:ping`, `lettermint:export-event`.
- A stats service over messages, filtered or grouped by route, `message_type`, tags and period.

**`lettermint_transactional`**. No entities of its own. Independent of the mailer: it needs only `lettermint`.

- Transport: SMTP needs no code (the default path below). The API transport is a later option: a service for the bridge's `LettermintTransportFactory` tagged `mailer.transport_factory`, and a `TransportUI` plugin "Lettermint" in symfony_mailer's `mailer_transport`.
- `TransactionalMail` (value object): module and key, To/Cc/Bcc addresses, account, params and langcode of a mail, as each mailer describes it. `TransactionalMessages` works on it: `create()` makes the `lettermint_message` (`message_type = transactional`, route = the transactional route) and asks the tracking policy, `headers()` returns the SMTP control headers (`X-Lettermint-Route` with the recorded route, `metadata.message`, and `X-LM-Override-Track-Opens/Clicks: false` for what the message doesn't track; `true` is never sent), `tagHeaders()` the `X-LM-Tags` values (split at 900 bytes each), `recordSendResult()` marks the message `accepted` or `failed_to_send`.
- `lettermint_transactional.transport` (`LettermintTransportInterface::sendsThroughLettermint($module, $key)`): whether the mails of a module and key go through Lettermint. The default implementation asks core's mail manager which plugin it would send them with (so contrib `mailsystem`'s routing counts too) and checks that it is the `lettermint` plugin with a `mailer_dsn` host on `lettermint.co`. A mailer adapter overrides it.
- **Default path: the mail plugin `lettermint`** ("Lettermint (tracked SMTP)"). It wraps core's `symfony_mailer` mail plugin (which sends through `system.mail` `mailer_dsn`): `format()` is core's, `mail()` creates the message when the mail qualifies, adds the headers to `$message['headers']`, sends, and settles the message from the result. A mail qualifies when the `mailer_dsn` host is on `lettermint.co` and the mail has one To and no Cc/Bcc. Failures of the bookkeeping are logged and never stop the mail.
- Alter hook `hook_lettermint_transactional_message_alter(LettermintMessageInterface $message, TransactionalMail $mail)` for site tags, metadata and links. It runs the same on both paths.
- Uninstall validator (`MailPluginUninstallValidator`): uninstalling the module is refused while a `system.mail` `interface` entry uses the `lettermint` plugin, because no mail would go out without it. A config import checks the `system.mail` it imports instead, so a deploy may switch the plugin and uninstall in one step.

**`lettermint_symfony_mailer`** (submodule in `lettermint/modules/lettermint_symfony_mailer/`). The only module that depends on symfony_mailer (`symfony_mailer`, `mailer_policy`, `mailer_transport`); it depends on `lettermint_transactional`. For sites that send through symfony_mailer, youvo included.

- `SymfonyTrackingHooks`: `hook_mailer_build()` builds the `TransactionalMail` from the email (its params included, so the alter hook sees them) and adds the headers; `hook_mailer_post_send()` settles the message. The transport of the email is resolved through its `X-Transport` header and the `mailer_transport` entity.
- `SymfonyMailerTransport` overrides `lettermint_transactional.transport`: the mailer policies of the tag `module.key` (and its parents) decide through their `email_transport` setting, otherwise the default `mailer_transport` entity. Without building a mail it can't see a policy of a single entity or a transport set by a build callback.
- The module mails move to symfony_mailer: `SymfonyConfirmationMailer` (the `lettermint_campaign.subscription` email type, with the mailer_policy of that name shipped in the submodule's `config/optional`), `SymfonyCheckMailer` and `SymfonyLocalTestMailer` (HTML to Mailpit). `LettermintSymfonyMailerServiceProvider::alter()` swaps them in for the default mailers, each only when its module (`lettermint_campaign`, `lettermint_checks`, `lettermint_broadcast`) is installed.

**`lettermint_broadcast`**. The sending engine for broadcast routes. Knows nothing about campaigns.

- Queue worker for `/send/batch`: up to 500 messages per batch, idempotency keys, the error-state machine, reconciliation of `outcome_unknown`.
- `BroadcastBuilder` plugin type: just before sending, `build(LettermintMessageInterface $message)` returns subject, HTML, text, extra mail headers (`BroadcastContent::$headers`, sent as the batch item's `headers` object and left out when empty) and extra tags. The owner of the messages provides the plugin.
- Test sends: messages flagged `test`, same pipeline, excluded from stats.
- `LocalTestMailerInterface` (service `lettermint_broadcast.local_test_mailer`) for `deliver_tests_locally`: the default sends the item through Drupal's mail manager (`hook_mail` key `local_test`, plain-text body, or the HTML as markup that core's plugins convert); the submodule swaps in a symfony_mailer version.

**`lettermint_campaign`**.

- `lettermint_campaign` entity with its workflow, scheduling cron and test sends. Its `BroadcastBuilder` plugin builds each message.
- `lettermint_topic` (config, with a broadcast route) and `lettermint_subscription`.
- `CampaignAudience` plugin type: `recipients(campaign)` yields recipients. The generic `topic_subscribers` plugin ships with the module.
- `CampaignPromotion` plugin type: selects the content per recipient and registers it as message links.
- Subscribers: `MessageUnsubscribedEvent` and `MessageSpamComplaintEvent` update subscriptions.
- Consent: double opt-in, confirmation message, proof of consent (see "Consent and double opt-in"). `ConfirmationMailerInterface`: the default `ConfirmationMailer` sends through Drupal's mail manager (`hook_mail` keys `subscription.confirmation` and `subscription.reminder`, so the mail tag matches the symfony_mailer path; translatable default wording).
- `SubscriptionManager` with the preferences block, the token-based preference page and JSON:API access for own subscriptions (see "Preferences: block, page and API").
- Campaign stats page and the snapshot when a campaign closes.
- Views filter `lettermint_campaign_subscribed` on users ("Subscribed to a topic"): a subscribed or pending subscription to any topic, as an EXISTS subquery, so a user with several topics appears once. Offered only when Views is installed.

**`youvo_lettermint`** (glue, decided by Simon: one module).

- Promotion plugins: `project` (skills match, `project_apply` outcomes), `know_how` (causes), `course` later.
- `hook_lettermint_message_tracking_alter()`: applies `field_mail_tracking`.
- `hook_lettermint_campaign_message_alter()`: the `segment` tag (creative, organization, prospect).
- `hook_lettermint_transactional_message_alter()`: the message takes the correspondence UUID, `mail` tag from the mail subtype, `project` metadata.
- Subscribers: correspondence status (delivered, bounced), the optional `mail_bounce` logbook entry (question 10).
- Email health on the profile and in the manager pane (the `mail_health` manager rule), read from `lettermint`'s mail health.
- Topic access (who may subscribe), the migration of youvo's consent from `field_newsletter`, and `field_newsletter` as a computed field.
- Permissions granted to `supervisor`.

**`lettermint_checks`** (phase 8). Depends on `lettermint`, `lettermint_transactional` and `lettermint_broadcast`. The checks page, the `CheckScenario` plugin type and the scenarios for both pipelines, a check mailer (`CheckMailerInterface`; the default sends through Drupal's mail manager, `hook_mail` key `check.delivery`), a check broadcast builder, and a subscriber that records the webhook events of check messages on their runs. Details in "Environments and testing" → "Checks on prod".

**`lettermint_dev`** (development split only, off unless `$settings['lettermint_dev']` is TRUE). Webhook inspector under Development → Lettermint → Webhooks: every request with its verdict, processing and diff; compose, replay and edit-and-replay; fixtures; `drush lettermint-dev:event`. Details in "Environments and testing".

**Rules for the split**

- A **plugin** when a thing has exactly one owner: the builder of a broadcast, the audience of a campaign, a promotion.
- An **event** when many may listen: webhook events.
- An **alter hook** for small adjustments per message or recipient: tracking, tags, metadata.
- A test installs the four `lettermint*` modules alone; they must work without any class or config from our custom modules.

## Entity structure (idea)

```
lettermint_route (config) ◀── lettermint_topic (config) ◀── lettermint_subscription ──▶ user
  outgoing (transactional)       monthly_digest,              (user × topic,              field_mail_tracking
  monthly-digest,                quarterly_update,             consent audit)
  quarterly-update,              organization_know_how
  organization-know-how          (one broadcast route each)
  (broadcast, one per topic)
        ▲                              ▲
        │                              │
        │                     lettermint_campaign ─── BroadcastBuilder ───┐
        │                      (one curated send)                         │ builds
        │                                                                 ▼
        └──────────────────────────────────────────────── lettermint_message ───▶ user, email
                                                    (every message, transactional   (nulled after 30 days)
                                                     or broadcast; metadata.message
                                                     + message_id link it to webhooks)
                                                          │               ▲
                                                          ▼               │ resolved before dispatch
                                              lettermint_message_link   lettermint_event
                                              (links we want attributed:  (append-only, one per
                                               url, entity, position)      webhook event)
                                                          │
                                                          ▼
                                     any promotable entity: project, course, later blog posts …

lettermint_suppression (mirror of Lettermint suppressions: email, scope, applies_to, reason)
```

### `lettermint_route` (config): a Lettermint route

| Field | Notes |
|---|---|
| `id` | The Lettermint route slug, e.g. `outgoing`, `monthly-digest` |
| `route_type` | `transactional` or `broadcast` (fixed at Lettermint once created) |
| `track_opens`, `track_clicks` | Our default per route; every message carries an explicit override anyway |
| `default` | The transactional route used by `lettermint_transactional` |

Lettermint creates an `outgoing` transactional and a `broadcast` route by default. We keep `outgoing` and add one broadcast route per topic; the default `broadcast` route stays unused.

### `lettermint_message` (content entity, lean): one Lettermint message

The key table. One row per message we send, created before the send. It mirrors the Lettermint message and carries denormalized first-seen timestamps, so all stats are simple aggregates over it and never need the event log.

| Field | Notes |
|---|---|
| `uuid` | Sent as `metadata.message`; webhooks find the row through it |
| `message_type` | `transactional` or `broadcast`, from the route |
| `route` | `lettermint_route` |
| `user`, `email` | Recipient and address at send time; nulled 30 days after sending (see "Privacy and anonymity") |
| `message_id` | Lettermint UUID, unique, indexed. From the API response, or from `message.created` for SMTP |
| `idempotency_key` | Broadcast: `campaign-{campaign}-{user}`; test send: `campaign-{campaign}-test-{message uuid}` |
| `status` | Our send state: `queued`, `accepted`, `failed_to_send`, `outcome_unknown` (5xx; the key is locked for 24 h), `canceled` |
| `delivery_status` | Last known outcome, named after Lettermint's events: `delivered`, `soft_bounced`, `hard_bounced`, `failed`, `suppressed`, `policy_rejected` |
| `accepted_at`, `delivered_at`, `hard_bounced_at`, `spam_complaint_at`, `unsubscribed_at` | First occurrence |
| `opened_at`, `clicked_at` | First human open/click (`bot.counts_for_metrics`) |
| `privacy_opened_at` | Apple MPP / proxy opens kept apart: they say "delivered to an Apple inbox", not "read" |
| `open_count`, `click_count` | Human events |
| `bounce_reason` | `response.content` of the last bounce |
| `tracked` | Decided at send time by the tracking policy; sent as `settings.track_opens/track_clicks`; the denominator of open and click rates |
| `tags` | The tags we sent (multi-value name/value), so our stats can filter by them |
| `test` | Test send; excluded from all stats |

Indexes: `message_id`, `accepted_at` (the stats and health queries filter by the accepted time range) and `(status, outcome_unknown_at)` (health). The tag columns are binary, so `Foo` and `foo` are two tags, as at Lettermint. All content entities have Views data (`EntityViewsData`), used only when Views is installed.

There is no reference to a campaign or correspondence: those live in tags (`campaign=42`) and metadata, so the base module stays generic.

### `lettermint_message_link` (lean): links we want clicks attributed to

One row per attributed link per message, written before the send, so what we record is what was in the message. Campaign promotions register them; a transactional message can too (e.g. the project link in an invite).

| Field | Notes |
|---|---|
| `message` | |
| `destination_url` | The exact link we put in the message; clicks are matched against it |
| `target_type`, `target_id` | The entity behind the link (generic reference) |
| `position` | Order in the message |
| `reason` | `skill_match`, `cause_match`, `editorial`, … (from the promotion plugin) |
| `plugin` | Which plugin registered it, e.g. `project` |
| `clicked_at`, `click_count` | Human clicks matched to this link |

A generic `target_type` + `target_id` pair instead of a typed reference field: no contrib dependency (`dynamic_entity_reference` is not installed), and we need `position` and `reason` next to it anyway.

Volume: at most 10,000 recipients per campaign (decided by Simon). With ~20 campaigns per year (*guess*) that is ~200k broadcast messages and ~1M links per year, plus transactional messages. Lean content entities (base fields only, no revisions, no translations; `lettermint_subscription` is the one exception with revisions, as its consent history) are fine at that size and keep Views, access handlers and JSON:API available.

### `lettermint_event` (append-only): one webhook event

Every verified webhook is stored first and processed later.

| Field | Notes |
|---|---|
| `event_id` | Envelope `id`, unique: the dedupe key (retries reuse it) |
| `type` | `message.delivered`, `message.clicked`, `suppression.added`, … |
| `message_id`, `message` | Resolved from `metadata.message`, `message_id` as fallback; empty for messages not sent by Drupal |
| `recipient` | Removed 30 days after sending |
| `occurred_at` | `opened_at`, `clicked_at` or `unsubscribed_at` of those events; the envelope `timestamp` for every other type |
| `tracking_event_id`, `classification_revision` | Opens/clicks: one logical event, revised up (Apple MPP open → later confirmed human) |
| `classification`, `counts_for_metrics` | Bot handling |
| `destination_url`, `link_index`, `anchor_text`, `first_click` | Clicks |
| `link` | Clicks: the matching `lettermint_message_link` (see "Clicks → links") |
| `device_type`, `client_name`, `user_agent` | For breakdowns; `user_agent` removed after 30 days |
| `payload` | Raw JSON, deleted 30 days after sending once the columns above are extracted |
| `processed` | Whether the matching Drupal event was dispatched |
| `error` | Why processing failed |

The queue worker doesn't retry a failing event: it records the exception's class, file and line in `error`, logs them and drops the queue item, so one poison event can't block the queue. The event stays `processed = 0` and the health check reports it as stuck. An event that waits longer than the 30 days of retention loses its data; it gets an error too and is never processed. Indexes: the unique `event_id`, `tracking_event_id`, and `(processed, created)` for the health check.

This table grows fastest (~30–50k events per 10k campaign, roughly 1M per year). A lean content entity is still fine; a custom table with `hook_views_data()` stays the fallback if it ever gets slow.

### `lettermint_suppression` (mirror)

| Field | Notes |
|---|---|
| `suppression_id` | Lettermint id |
| `email` | |
| `scope`, `route` | `team`, `project` or `route` (+ the route) |
| `applies_to` | `all` or `broadcast` |
| `reason` | `hard_bounce`, `spam_complaint`, `unsubscribe`, `manual` |
| `created_at` | |

Filled from `suppression.added` / `suppression.removed` and a nightly `GET /suppressions` sync. The sync deletes only rows that were there before it read the list, so a row a webhook adds meanwhile stays. It mirrors only what applies to the site's project (`project_id` in settings.php): rows of no project (global and team suppressions) and rows of that project or its routes; rows naming another project are dropped. Without a project ID it mirrors everything. *verify-live*: that route rows carry their `project_id` (a route row without one is kept, since dropping one of the site's own would be worse than keeping another's). The list has `filter[scope]` and `filter[project_id]`, but its docs don't say whether the project filter includes route rows, so the sync filters the rows itself. It saves only changed rows. A successful empty list never empties a filled mirror (more likely a token of another team than every suppression removed): it logs a warning, and a real last removal still arrives by webhook or the next sync that lists anything. The glue module shows "this address is blocked" on the profile and in the manager pane: hard-bounce suppressions are team-wide and block transactional mail too.

### `lettermint_campaign` (content entity): one curated send

| Field | Notes |
|---|---|
| `label` | Internal title |
| `langcode` | The campaign's language, Drupal's `langcode` entity key; default the site's default language. Every message of the campaign renders in it: template, footer, promoted entities and URLs. The form shows core's language select (configured languages only) on a multilingual site while the campaign's content language settings show it; the module ships them as optional config. The audience is not filtered by language |
| `base_url` | The site the mail's links point to (scheme, host, port, base path), so cron renders them without `--uri` (added 2026-12-22). The form fills in the editor's request; when `hook_lettermint_campaign_base_urls_alter()` offers several (e.g. a Domain integration), it shows a select, which keeps the stored one as an option. Empty: the process's request |
| `subject`, `preheader` | |
| `body` | Formatted long text above the promoted content |
| `topic` | `lettermint_topic`; decides the audience, the broadcast route and the `topic` tag |
| `audience` | `CampaignAudience` plugin and settings; default `topic_subscribers`. The campaign form offers a select of the audience plugins and shows the chosen plugin's settings form below it (by `#states`), editable while the campaign is a draft or scheduled |
| `promotions` | Which promotion plugins this campaign uses, with their settings and optional editorial picks |
| `status` | `draft → scheduled → sending → sent → closed`, plus `canceled`. `closed` = 30 days after sending, when tracking ends and the stats are frozen |
| `scheduled_at`, `sending_started_at`, `sent_at` | |
| `stats` | Snapshot of the campaign stats, written when the campaign becomes `closed` |
| composition fields | Out of scope for now |

No running counters: stats are aggregate queries over messages while the campaign is live, and a frozen snapshot once it is `closed`.

### Promoted content (abstract)

The audience of a campaign is the topic's subscribers, optionally narrowed by an audience plugin (youvo: by user type); it never widens them. The content is composed per recipient (decided by Simon; the composition itself comes later): creatives get projects matching their skills (`user.field_skills` ↔ `project.field_skills`), organizations get know-how matching their causes (`user.field_causes`). Later we may promote academy courses, blog posts, know-how articles.

So the mechanics don't know about projects. They know about **promotable entities**: anything a message links to that we want stats for.

**`CampaignPromotion` plugin type** (attribute-based, one plugin per kind of content):

| Method (sketch) | Project plugin (glue) | Course plugin (later) |
|---|---|---|
| `select(campaign, recipient)`: which entities does this recipient get, and why? | Open projects matching the creative's skills, plus editorial picks | Courses matching skills, or new courses |
| `url(entity)`: the link in the message | `{app_url}/projects/{uuid}` (built in phase 6; creatives use the app) | Academy course URL |
| `resolve(url)`: fallback when a click matches no recorded link | Parse the project UUID | Parse the course id |
| `outcomes(entity, from, to)`: how many success events happened in a period? (counts, no users) | `project_apply` logs on the project | Courses started |

`url()` and `teaser()` get the entity's translation in the campaign's language (for an entity without one, the entity as loaded) and run inside the render context, so `toUrl()` links to that translation (see "Render context").

The selection is written as `lettermint_message_link` rows before the message is sent. Two recipients of the same campaign see different content, so per-entity stats always come from the links, never from the campaign.

### Clicks → links

Lettermint tracks the links (see "Tracked links"). The webhook gives us `destination_url`, the original href, and `metadata.message`, so we know which message the click came from. The base module matches before dispatching `MessageClickedEvent`:

1. **Exact match** of `destination_url` against that message's links (about five strings).
2. **Normalized match**: lowercase host, sorted query, no trailing slash, decoded percent-encoding. Covers undocumented normalization at Lettermint.
3. **Fallback** through `hook_lettermint_message_link_resolve()`. The campaign module implements it with the promotion plugins' `resolve()`.
4. Otherwise the click stays unassigned (footer, logo, external links) and only counts as a click.

Why this is stable: we compare with what we recorded at send time instead of parsing URL patterns, so it survives frontend URL changes. `destination_url` is fixed per sent message, and clicks are only recorded for 30 days after sending. The same entity linked several times (image, title, button) maps to one link row.

No unique per-link IDs (`?link=123`) in URLs: they would mark each link per recipient and leak into frontend analytics, against the anonymity decision.

*To verify on prod*: a test send to a staff inbox with a query-string link; compare the webhook's `destination_url` with the sent href byte for byte (test addresses can't click).

### Topics and subscriptions: `lettermint_topic` (config) + `lettermint_subscription`

Today a creative has `field_newsletter` (boolean, exposed through JSON:API as `newsletter`, used by the frontend). That cannot hold consent history or more email options.

| `lettermint_topic` | Audience (*guess*) |
|---|---|
| `monthly_digest` | Creatives |
| `quarterly_update` | Everyone |
| `organization_know_how` | Organizations |

A topic is a config entity: label, description for the preference UI, who may subscribe, `double_opt_in`, the versioned consent text, and its **broadcast route**. In Lettermint terms a topic is a mailing list, and a mailing list is a broadcast route: unsubscribes and complaints are scoped to the route. See "Routes" for how topics and routes map.

`lettermint_subscription` per user and topic:

| Field | Notes |
|---|---|
| `user`, `topic` | Unique pair |
| `status` | `subscribed`, `pending` (double opt-in), `unsubscribed` |
| `subscribed_at`, `confirmed_at`, `unsubscribed_at` | Consent audit |
| `consent_version` | Which consent text was shown |
| `source` | `registration`, `profile`, `preferences`, `api`, `unsubscribe` (an unsubscribe link: Lettermint's hosted page or the site's one-click link), `spam_complaint`, `staff`, `migration`, `expired` (a subscribe again whose last confirmation link expired unconfirmed; only the housekeeping sets it) |
| `reminded_at` | Last reminder to confirm; not revisioned, a reminder is no consent change |
| `base_url` | Scheme, host, port and base path of the request of the latest subscribe, for the confirmation links of the confirmation and the cron reminder; a subscribe without a request of the site (drush's host `default`) keeps the earlier one. Not revisioned (added 2026-12-22) |
| `revision_created` | Time of the consent change of a revision |

The entity is revisionable, and its revisions are the consent history (added 2026-12-21): every consent change (subscribe, confirm, unsubscribe, a complaint, import, the routed JSON:API and staff writes) saves a new revision of the status and consent fields. A subscribe after an unsubscribe starts a new pending revision without `confirmed_at`, and the earlier revision keeps its confirmation and source. The reminder changes the current revision in place. The pending housekeeping deletes a first subscribe that was never confirmed; a subscribe again that expired goes back to `unsubscribed` in a new revision with source `expired`, so the pending revision keeps its source.

`field_newsletter` becomes a computed field ("subscribed to any topic") over the subscriptions, so the JSON:API contract stays. *Built in phase 6:* the computed `lettermint_newsletter` carries the JSON:API name `newsletter`; it reads true with a subscribed or pending row; a write acts only when it changes the value (true subscribes to all offered topics, false unsubscribes from all, as `profile` on the own account). The stored `field_newsletter` stays hidden until the prod migration has run (`drush youvo-lettermint:migrate-newsletter`: `source = migration`, `confirmed_at` NULL, because the legacy consent was opt-out without a date). At sign-up, `newsletter: true` subscribes the creative to all offered topics as `registration`; the registration mail names them and its one-time link confirms them.

## Mechanics

### Routes

Lettermint scopes unsubscribes, complaints, tracking defaults and engagement stats per route. So routes are the unit we plan with:

- **Transactional**: one route, `outgoing`. All Drupal mail goes through it.
- **Broadcast**: one route per topic, right away (decided by Simon).

| Topic | Broadcast route |
|---|---|
| `monthly_digest` | `monthly-digest` |
| `quarterly_update` | `quarterly-update` |
| `organization_know_how` | `organization-know-how` |

What this gives us:

- **An unsubscribe on a route means "this topic"**, which matches our subscriptions one to one: the site's own one-click link (setting `own`, the default) names the topic, and with `hosted` Lettermint's hosted page applies to the route. No preference page is needed just to keep the other topics.
- **Complaints only block that topic.**
- **Lettermint's analytics show opens and clicks per topic** (they can't be split by tag, only by route).
- **Reputation and stats per topic** in the Lettermint dashboard.

A new topic is a new broadcast route at Lettermint, a `lettermint_route` config and the topic config. The code doesn't assume one route per topic: a campaign sends through its topic's route, and an unsubscribe on a route unsubscribes from the topics on that route. Sharing a route stays possible later without code changes.

If a topic ever moves to another route, its route-scoped unsubscribes stay on the old route. That's harmless: our subscription status is the source of truth, and unsubscribed users aren't in the audience.

### Campaign workflow

```
draft ──(test sends)──▶ scheduled ──cron at scheduled_at──▶ sending ──all sent──▶ sent ──day 30──▶ closed
  │                        │                                   │
  └────────────────────────┴──────────── canceled ◀────────────┘ (stops the rest of the queue)
```

| Status | Who | What happens |
|---|---|---|
| `draft` | Staff | Picks the topic (decides recipients and route), subject, preheader, body, promotions (plugins, settings, editorial picks). Optional **test sends** to staff inboxes and Lettermint test addresses: messages flagged `test`, same pipeline, excluded from stats. |
| `scheduled` | Staff (one person is enough) | Sets `scheduled_at`. Still editable or back to `draft`. We schedule ourselves (cron), not with Lettermint's `scheduled_at`, so recipients and content are fixed at the real send time. |
| `sending` | Cron + queue | The audience plugin's recipients become `lettermint_message` rows (`queued`); the campaign is locked. Batches go out through `lettermint_broadcast` (details below). |
| `sent` | Webhooks | When no message is `queued` any more: `sent_at`. For 30 days webhooks fill messages and links; stats are live; the webhook health cron runs. |
| `closed` | Cron, day 30 | Tracking has ended: final stats snapshot into `campaign.stats`; the base cleanup nulls `user`, `email`, `bounce_reason` and `idempotency_key` on messages and removes recipient, user agent, payload and destination URL from events. |
| `canceled` | Staff | From `draft`/`scheduled`: nothing was sent. During `sending`: the queue stops, `queued` messages are canceled; messages Lettermint already accepted can't be recalled. |

### Sending a campaign

1. On `scheduled_at`, cron asks the audience plugin for recipients and creates one `lettermint_message` per recipient (`queued`, route from the topic, `tracked` from the tracking policy, tags `campaign`, `topic`, `segment`). The audience is a snapshot at the start, created in chunks of 500 by a queue worker; consent isn't checked again during the send. Lettermint's own suppressions still block hard-bounced and unsubscribed addresses (`message.suppressed`). Decided: someone who unsubscribes while the campaign is sending (preference page, profile, staff) still receives the campaign while their message is queued; only an unsubscribe through Lettermint's hosted link (setting unsubscribe `hosted`) blocks it, through its route suppression. The site's own one-click link (`own`) creates no suppression, so it doesn't stop messages already queued either.
2. The `lettermint_broadcast` worker takes up to 500 queued messages and calls the campaign's `BroadcastBuilder` per message. The builder lets the promotion plugins select the content, writes the selection as `lettermint_message_link` rows, and returns subject, HTML, a plain-text part and, with the setting unsubscribe `own`, the list headers (see "Unsubscribe and suppressions"). The text part is core's `MailFormatHelper::htmlToText()` of the HTML without its `<head>`, without links around nothing but images (core drops the images and would leave a bare footnote) and without zero-width characters, with a line break at each `div` and table tag (core drops them, and MJML layouts are built from them) and the link URLs listed as footnotes (entities decoded), the preference link included.
3. The worker sends `/send/batch`, one recipient per message (personalized HTML, per-recipient unsubscribe handling, clean correlation). Each item carries:
   - `idempotency_key`: from the message
   - `route`: the topic's broadcast route
   - `metadata`: `{message: <uuid>}` (returned in every webhook, not filterable at Lettermint)
   - `tags`: `campaign=42`, `topic=monthly_digest`, `segment=creative` (see "Tags, metadata and routes")
   - `settings.track_opens/track_clicks`: the message's `tracked` flag, always explicit
   - `text`: the plain-text part
   - `headers`: `List-Unsubscribe` and `List-Unsubscribe-Post` with the setting unsubscribe `own`, on real messages only
4. Store `message_id` per message. Error handling the state machine must cover:
   - Batches are accepted in order and not atomic; on error `details.accepted` lists what went through.
   - An idempotency conflict fails the whole batch with 409 and sends nothing.
   - A 5xx with unknown outcome locks the key for 24 h: mark `outcome_unknown`, later list the campaign's messages via `GET /messages?filter[tags][0][name]=campaign&…` and match `metadata.message` (metadata itself is not filterable).
   - 429 with `Retry-After`: requeue.
   - 408 and 425 (Lettermint asks to send again later): emails listed as accepted are settled, the rest are sent again after a back-off, like a 5xx. (Built 2026-12-21.)
   - 422: the field errors (`messages.N.…` or `N.…`) name the failed emails; without them, the email after the listed accepted ones failed. A 422 that names no email, and any other 4xx such as a JSON 413, fails every email not listed as accepted, so the queue moves on. (Built 2026-12-20.)
   - A broadcast route missing at Lettermint (`drush lettermint:sync`, which creates the routes, wasn't run) suspends the queue like 401 and 403, so the messages wait for the sync instead of failing (decided by Simon, built 2026-12-21). Lettermint doesn't document the error for an unknown route, and the SDK lists no 404 for `/send/batch`, so every plausible shape counts: any 404 (the endpoint exists, so only something the batch names can be missing, and the route is the only such thing), and a 422 whose field errors name `route` (`route`, `N.route`, `messages.N.route`). The free-text message and the error code are not matched, so an unrelated error that mentions a route can't suspend every broadcast. *verify-live*: send a batch to an unknown route slug and check the response.
   - 401 and 403 (token or plan): emails listed as accepted are settled; the rest stay `queued`, the queue is suspended, and the refused attempt doesn't count as their first. So a long outage doesn't turn them `outcome_unknown`: a payload that expired meanwhile is simply built again. (The stored payload still expires 24 h after its build, so a timeout right after a long refusal can end as `outcome_unknown` early; that is safe.) (Built 2026-12-20.)
   - A second runner that claims an item after its lease (60 s) ended leaves the messages the first one just attempted to it: their payloads stay and the item is delayed by 60 s. The item's other messages aren't sent then and don't count as attempted, so a cancel still reaches them. A message whose `message.created` event arrived while it was `queued` never becomes `outcome_unknown`; its Lettermint message ID proves the acceptance.
5. When all messages are past `queued`, the campaign becomes `sent`.

The **lettermint-php SDK** does the broadcast sending (batch, metadata, tags, idempotency). The Symfony transport per mail is the wrong tool for 10k sends.

### Using the PHP SDK (sketches)

Class and method names follow the lettermint-php README; exact signatures get checked when the package is installed. Project conventions apply (explicit `create()`, `protected`, typed properties).

**Client as a service, prod only.** Tokens and the webhook secret come from the environment, never from config. Dev and stage have no token, so they can't send:

See "Lettermint configuration from the CMS" for the `settings.php` keys and the tokens.

```php
final class LettermintClientFactory {

  public static function create(Settings $settings): ?Lettermint {
    $config = $settings->get('lettermint', []);
    if (empty($config['sending_token'])) {
      return NULL;
    }
    return new Lettermint(
      sendingToken: $config['sending_token'],
      teamToken: $config['team_token'] ?? NULL,
      timeout: 30,
    );
  }

}
```

The broadcast worker suspends its queue when the client is `NULL`. This is the "only prod sends" guard.

*Built (2026-12-20)*: the worker suspends whenever no sending token is set (except test messages on a site with `deliver_tests_locally`). That is the default of a fresh install, so it warns instead of stalling silently: the status report shows "Lettermint broadcasts: Waiting for a sending token" while broadcast messages are queued, and the campaign list and the schedule form show a warning while no token is set. A campaign canceled meanwhile leaves its broadcast items in the queue; they are harmless: once a token is set, the worker skips their canceled messages and deletes the items.

**Batch send in the `lettermint_broadcast` worker.** A queue item holds up to 500 message IDs and the builder plugin:

```php
public function processItem($data): void {
  $client = $this->lettermint ?? throw new SuspendQueueException('Lettermint is not configured.');
  $builder = $this->builderManager->createInstance($data['builder']);
  $messages = array_values($this->messageStorage->loadMultiple($data['messages']));

  $batch = [];
  foreach ($messages as $message) {
    // The builder selects content, registers links and renders the message.
    $content = $builder->build($message);
    $batch[] = [
      'idempotency_key' => $message->getIdempotencyKey(),
      'route' => $message->getRouteSlug(),
      'from' => $content->from,
      'to' => [$message->getEmail()],
      'subject' => $content->subject,
      'html' => $content->html,
      'metadata' => ['message' => $message->uuid()],
      'tags' => $message->getTags(),
      'settings' => [
        'track_opens' => $message->isTracked(),
        'track_clicks' => $message->isTracked(),
      ],
    ];
  }

  try {
    $responses = $client->emails->sendBatch($batch);
    foreach ($messages as $index => $message) {
      $message->markAccepted($responses[$index]->message_id)->save();
    }
  }
  catch (RateLimitException $e) {
    // 429: retry after Retry-After; the idempotency keys make the retry safe.
    throw new DelayedRequeueException($e->retryAfter ?? 60);
  }
  catch (ServerException | TimeoutException $e) {
    // Unknown outcome, key locked for 24 h: reconcile via campaign tag + metadata.
    $this->markOutcomeUnknown($messages);
  }
  catch (ApiException $e) {
    // Not atomic: whatever was accepted before the error has a message_id.
    foreach ($e->details['accepted'] ?? [] as $accepted) {
      $messages[$accepted['index']]->markAccepted($accepted['message_id'])->save();
    }
    $this->markFailed($messages, $e);
  }
}
```

**Test send** with the builder, e.g. to a Lettermint test address:

```php
$client->emails->compose()
  ->from('youvo <noreply@youvo.org>')
  ->to('hardbounce@lettermint.dev')
  ->subject('[Test] ' . $campaign->getSubject())
  ->html($html)
  ->route($campaign->getTopic()->getRouteSlug())
  ->metadata(['message' => $testMessage->uuid()])
  ->tags([['name' => 'campaign', 'value' => (string) $campaign->id()]])
  ->send(idempotencyKey: 'campaign-' . $campaign->id() . '-test-' . $testMessage->uuid());
```

**Webhook controller:**

```php
public function receive(Request $request): Response {
  $webhook = new Webhook($this->secret, tolerance: 300);
  try {
    $payload = $webhook->verify($request->getContent(), $request->headers->all());
  }
  catch (WebhookVerificationException $e) {
    // Lettermint retries a 5xx, but gives up on a 4xx.
    return new Response('', 503);
  }
  // A paused webhook answers 503, so Lettermint retries (see "Webhooks").
  if (!$this->listening->isEnabled()) {
    return new Response('', 503);
  }
  // Switched-off events are acknowledged and dropped.
  if ($this->listening->accepts($payload->event)) {
    // Stored once (envelope id is unique); the queue dispatches MessageDeliveredEvent etc.
    $this->eventStore->storeOnce($payload->id, $payload->event, $payload->data);
  }
  return new Response('', 204);
}
```

**Team API: suppressions and webhook health** (runtime token):

```php
// Re-subscribed after Lettermint's hosted unsubscribe: remove the block.
$client->suppressions->delete($suppression->getSuppressionId());

// Health cron: webhook status and failed deliveries since the last run.
$webhook = $client->webhooks->get($webhookId);
$failed = $client->webhooks->deliveries($webhookId, ['filter[status]' => 'failed', 'filter[from_date]' => $since]);
```

### Tags, metadata and routes

Lettermint has three ways to label a message. They do different jobs:

| | Lettermint can filter/group by it | Returned in webhooks | Use for |
|---|---|---|---|
| **Route** | Yes: analytics `route_id`, `message_type`, stats, webhook scope, suppression scope | `context.route_id` | Separating transactional from broadcast and mailing lists from each other; unsubscribe scope; the **only** way to split opens/clicks in Lettermint analytics |
| **`tags`** (≤20 `name=value` pairs) | Yes: message list filter, Email activity filter, analytics `tag:<name>` (Pro) | `data.tags` | Small, reusable categories: campaign, topic, mail type, segment, variant |
| **`metadata`** (object) | No | `data.metadata` | Our IDs for correlation: `message` |

**What Lettermint's analytics can do with tags** (Pro plan):

- Group or filter by **one** tag per query, e.g. `group_by: ["tag:campaign"]`. Combinable with `project_id`, `route_id`, `message_type`, `sending_domain`, `provider_family`; not with `recipient_domain`, subject or engagement dimensions.
- Metrics per tag: delivered, bounces (hard/soft), complaints, unsubscribes, suppressed, deferrals, and their rates.
- **Not per tag: opens and clicks.** The docs suggest separate routes for comparing engagement. Engagement per campaign comes from our own store, never from Lettermint.
- Messages without the tag are left out of a tag breakdown. Only the first 1,000 groups are ranked. 60 queries per minute.
- The singular legacy `tag` is not an analytics dimension. We use `tags` only.

**Rules**: names `[A-Za-z0-9_-]{1,32}`, values `[A-Za-z0-9_-]{1,64}`, case-sensitive (docs recommend lowercase), no personal data, no unique IDs (those go into metadata). Tags can't be changed after sending. No cardinality cap is documented, but each new value is a new analytics group.

**Proposed scheme** (*idea*):

| Tag | Values | Why |
|---|---|---|
| `campaign` | `42` (the campaign id) | Deliverability per campaign in Lettermint; find a campaign's messages after a send with unknown outcome; our campaign stats filter by it. Bounded: ~12–50 values per year |
| `topic` | `monthly_digest`, `quarterly_update`, `organization_know_how` | Mirrors the route on purpose: filters in Email activity and our stats don't depend on route ids |
| `mail` | Transactional subtype, e.g. `mediate_creative`, `invite_organization`, `reminder_submit` | Deliverability and bounces per mail type; find all invites in Email activity when a manager asks "did it arrive?" |
| `segment` | `creative`, `organization`, `prospect` | Deliverability by user type |
| `variant` | `a`, `b` | Subject-line tests later; split counts on our side |

No tag for the route type: Lettermint has `message_type` and we store it on the message. Metadata is just `message` (our UUID) for every message; everything else is found through our message row.

### Transactional messages

`lettermint_transactional` adds the message record and headers to the mails the site already sends; the transport changes. Since phase 9 there are two sending paths, and the site's mail system decides which one applies:

| | Default path (core mail) | Submodule path (`lettermint_symfony_mailer`) |
|---|---|---|
| Applies when | The site sends through Drupal's mail manager (`plugin.manager.mail`, `hook_mail`) | symfony_mailer sends the mails (youvo) |
| Tracked by | The `lettermint` mail plugin (selected in `system.mail`, or as sender in `mailsystem`) | `hook_mailer_build` / `hook_mailer_post_send` |
| "Is the transport Lettermint's?" | The mail manager sends the check mail with the `lettermint` plugin and the `mailer_dsn` host is on `lettermint.co` | The transport the mailer policies of the check mail's tag set, otherwise the default `mailer_transport` entity, has a DSN on `lettermint.co` |
| SMTP settings live in | `system.mail` `mailer_dsn` | The `mailer_transport` entity |
| Module mails | `ConfirmationMailer`, `CheckMailer`, `LocalTestMailer` through `hook_mail` | `SymfonyConfirmationMailer`, `SymfonyCheckMailer`, `SymfonyLocalTestMailer` |
| Mail wording and layout | Translatable strings in code; a site alters them with `hook_mail_alter` | `mailer_policy` (youvo's MJML layout) |

**No double counting:** the `lettermint` plugin sees only the mails of Drupal's mail manager. symfony_mailer's own mails, and core mails that symfony_mailer's `mailer_override` takes over, never reach it. On youvo `mailer_override` is off and the plugin is not selected, so only the submodule tracks.

**Plain text on the default path.** Core's mail plugins send plain text. `php_mail` converts any HTML in the body, core's `symfony_mailer` (and so `lettermint`) only body parts that are markup objects (`MarkupInterface`); a plain string goes out as is, tags included. The default module mails (confirmation, check, local test) are therefore plain text; the local test mail sends the item's plain-text part, or else its HTML as `Markup`, which every core plugin converts. A site that wants laid-out HTML mails uses symfony_mailer and the submodule.

**Setup on a site without symfony_mailer:**

1. Enable `lettermint_transactional` (and the modules you need).
2. Set core's mailer DSN in `system.mail` `mailer_dsn` to Lettermint's SMTP block (host, port 587, user, the sending token as password from `settings.php`; the host must be on `lettermint.co`).
3. Select the plugin: `system.mail` `interface.default: lettermint`, or per module (`interface.<module>`, `interface.<module>_<key>`). On a site with contrib `mailsystem`, which replaces core's mail manager and ignores `system.mail` `interface`, select `lettermint` as the sender in `mailsystem.settings` (default or per module); any formatter works. Neither core's `system.mail` interface keys nor mailsystem can route by the key `check.delivery`, because config keys can't contain dots. Route the module `lettermint_checks` instead.
4. Send a mail; it becomes one `lettermint_message`. The checks page stops listing "The check mail does not go through a Lettermint transport" once steps 2 and 3 hold for the check mail; it asks the mail manager which plugin sends it.

`deliver_tests_locally` expects a mail transport other than Lettermint, such as Mailpit. Through the `lettermint` plugin and a Lettermint host, each local test would also be tracked as a transactional message.

On a site with symfony_mailer, enable `lettermint_symfony_mailer` instead and leave `system.mail` alone.

**Privacy note:** on a failed send, core's mail manager logs the recipient address to the `mail` log channel (`MailManager::doMail()`) and shows "Unable to send email" to the user. That is core behaviour, not the module's.

Transport options:

- **SMTP** with the project token (*my recommendation*).
- **`lettermint+api://` transport** from lettermint/symfony-mailer: returns `message_id`; tags via `TagHeader`/`OptionsHeader`, metadata via `MetadataHeader`. Works with core's mailer and with symfony_mailer's `mailer_transport`, which both collect services tagged `mailer.transport_factory`. A `TransportUI` plugin makes it selectable in the transport UI, with the token from `settings.php`.

**SMTP setup (symfony_mailer, youvo).** Config has one `sendmail` transport. On DDEV, `settings.ddev.php` already overrides it to the `smtp` plugin pointing at Mailpit. Prod does the same with Lettermint as the SMTP server. Host, ports and username come with the project token: Lettermint returns them as an `smtp` block when the token is created.

```php
// settings.php on prod only.
$config['mailer_transport.mailer_transport.sendmail']['plugin'] = 'smtp';
$config['mailer_transport.mailer_transport.sendmail']['configuration']['host'] = '…';
$config['mailer_transport.mailer_transport.sendmail']['configuration']['port'] = '587';
$config['mailer_transport.mailer_transport.sendmail']['configuration']['user'] = '…';
$config['mailer_transport.mailer_transport.sendmail']['configuration']['pass'] = getenv('LETTERMINT_SENDING_TOKEN');
```

The override stays in the `mailer_transport` entity on youvo, not in `system.mail`.

**Message record and headers.** Both adapters use `TransactionalMessages` and describe the mail as a mailer-neutral `TransactionalMail`:

1. `create(TransactionalMail)` builds an unsaved queued `lettermint_message` (route, recipient, tracking decided by the policy, tags) or returns NULL, when there is no default route or the mail has not exactly one To address and no Cc or Bcc.
2. `headers($message)` returns `X-Lettermint-Route` (the route the message records; Lettermint rejects an unknown slug with 550), `X-LM-Metadata-message` (the message UUID), and `X-LM-Override-Track-Opens` / `-Clicks: false` when the message doesn't track opens or clicks (ignored on the Free plan). `tagHeaders($message)` returns the `X-LM-Tags` values, split so that each stays within 900 bytes. symfony_mailer sends every value as its own `X-LM-Tags` header. The headers of core's mail manager are keyed by name, so the `lettermint` plugin sends only the first value and logs a warning when tags are left out (the message still records them).
3. The mail is sent.
4. `recordSendResult($uuid, $sent, $time)` saves the pending message for the first time, as `accepted` or `failed_to_send`.

The `lettermint` mail plugin (`LettermintMail`) does this in its `mail()` around core's `symfony_mailer` plugin, from the `TransactionalMail` of the module, key, recipient, params and langcode. The submodule's `SymfonyTrackingHooks` does it in `hook_mailer_build()` (create, add the headers to the email) and `hook_mailer_post_send()` (read the UUID from the metadata header, then mark the result). With SMTP the `message_id` arrives later through `message.created`, matched by `metadata.message`.

The glue's alter hook gives the message the correspondence UUID: `YouvoMailerBase::deliver()` already accepts a `$uuid` that `CorrespondenceRecorder::recordMail()` uses for the record, so `deliver()` generates it first and passes it on the email. Webhooks then mark the correspondence delivered or bounced, and no parallel structure is needed.

**Why SMTP:**

- **No new code path for sending.** Policies, the MJML layout, correspondence recording, the once-only manager form guard and logging stay as they are. Only the transport config changes, the way DDEV already does it.
- **No extra dependency.** The SDK is needed for broadcasts anyway; the Symfony bridge would be a second Lettermint package just for transactional mail.
- **Nothing is missing.** Tags, metadata and tracking overrides travel as `X-LM-*` headers, which Lettermint strips before delivery. The `message_id` comes from `message.created`.
- **Low volume.** Single mails, no batches, so SMTP's per-mail overhead doesn't matter.
- **Easy to undo.** Removing the override sends through sendmail again.

The API transport adds structured errors instead of SMTP codes, the immediate `message_id` and slightly faster sends. It stays the fallback, e.g. if outbound SMTP on port 587 is blocked on Uberspace. Check that before go-live.

### Tracking per message

Tracking is decided per message, the same way for both route types:

1. The route's default (`lettermint_route.track_opens/track_clicks`): `outgoing` off, broadcast routes on.
2. `hook_lettermint_message_tracking_alter(array &$tracking, LettermintMessageInterface $message)` may change it, with `$tracking = ['opens' => bool, 'clicks' => bool]`. It runs on the finished message, after its tags are set and after the sending module's own message alter hooks. The glue applies the user's `field_mail_tracking`.
3. The result is stored as `track_opens` and `track_clicks` and always sent explicitly (`settings.track_*` through the API, `X-LM-Override-Track-*` over SMTP), so the route setting at Lettermint never decides on its own.

A site that wants tracked transactional mail changes one route setting. When an open or click arrives, the base accumulator asks the same hook again, so a user who switched tracking off after the send isn't counted (see "Privacy and anonymity").

### Lettermint configuration from the CMS

The CMS declares the parts of the Lettermint setup our code depends on, and applies them explicitly on prod. The Lettermint account itself stays in the dashboard.

| What | CMS | Why |
|---|---|---|
| Broadcast route per topic | Declares and creates (`lettermint_route` config) | A topic without its route can't send; both are added in one step |
| Route name and settings | Declares and updates | Kept in git with the rest of our config |
| Route slug and type | Reported as drift | Immutable at Lettermint after creation |
| Webhook events, delivery mode, `enabled` | Declares and updates (listening config); `enabled` is always on | Must match what our endpoint expects |
| Default route of the project | Reported as a note | Mail without a route header goes to it; only the dashboard changes it |
| Webhook status and failed deliveries | Reads (health cron) | See "Health cron" below |
| Suppressions | Reads (mirror); deletes one on re-subscribe | See "Unsubscribe and suppressions" |
| Domains, DNS, tracking domain, project settings, team, members, roles, tokens, billing | Never | Set once in the dashboard, security-sensitive, unrelated to our code |
| Deleting routes or webhooks | Never | Not reversible; a route's suppressions and history go with it |
| Analytics | Not used | Our own stats are the source of truth (decided by Simon) |

**Sync.** `drush lettermint:sync` compares the config with Lettermint, shows the difference and applies it after confirmation:

- creates missing routes (`POST /projects/{projectId}/routes` with `name`, `slug`, `route_type`, `settings`), updates name and settings of existing ones (`PUT /routes/{routeId}`), never deletes;
- updates the webhook's `events`, `enabled: true`, `include_machine_events: false` and `delivery_mode_filter` from `webhook.delivery_mode` (`live` by default, `sandbox` or `both`, e.g. for a staging site on a sandbox project) (`PUT /webhooks/{webhookId}`). The site's own switch pauses receiving, so sync never disables the webhook, and it enables one that Lettermint disabled;
- reports, without changing it, when the project's default route at Lettermint isn't the local default route.

It runs on prod only, by hand or as a deploy step, with the sync token (below). It never runs on config save or config import: dev and CI import the same config without any token, and an import must not change the live account. Route settings the dashboard owns (`disable_hosted_unsubscribe` needs support anyway) are left alone.

**The webhook** is one project-scoped webhook (`scope: project`), so new topic routes are covered without touching it. It is created once, with `drush lettermint:webhook:create` or in the dashboard. Lettermint returns the signing secret only on creation (or on `POST /webhooks/{webhookId}/regenerate-secret`), so the command prints it once and someone copies it into prod's env as `LETTERMINT_WEBHOOK_SECRET`. Rotating the secret works the same way.

**Health cron** (decided by Simon: simple, based on the webhook only). Hourly, with the runtime token:

1. `GET /webhooks/{webhookId}`: is it `enabled`? Do `events` match our listening config? Does it post to this site's URL (only the path is compared when cron runs on the host `default`), with `scope: project` for exactly our project, and the configured `delivery_mode_filter`? Is `last_called_at` recent enough given recent sends?
2. `GET /webhooks/{webhookId}/deliveries?filter[status]=failed` (and `timeout`, `server_error`) since the last run.
3. Anything wrong → a staff alert (status report entry and a mail to the admins) with the failed deliveries.

Other modules add their own problems with `hook_lettermint_health_problems_alter()`; `lettermint_broadcast` adds "Broadcast stalled" there.

Lettermint retries each delivery 12 times over ~14 h by itself, so a failure the cron sees means our endpoint was down for long. Staff then retry from the dashboard or with `drush lettermint:webhook:retry` (sync token, `POST /webhooks/{webhookId}/deliveries/{deliveryId}/retry`), within 7 days. The command waits 6 s between retries, because Lettermint allows 10 per minute and IP. A 429 (e.g. another run in the same minute) makes it wait as long as `Retry-After` says, at most 120 s, 60 s without the header, and retry that delivery once; a second 429 is reported for its delivery. (Core's flood service can't pace this: it stamps events with the request time, which stays fixed for a whole drush run.) There is no separate reconciliation over message events.

**Tokens** (decided by Simon: two Team API tokens, plus the sending token):

| Token | Where it lives | Abilities | Used by |
|---|---|---|---|
| Sending token (project token, `lm_…`) | Prod env `LETTERMINT_SENDING_TOKEN` | Sending only | SMTP password, broadcast worker |
| Runtime team token | Prod env `LETTERMINT_TEAM_TOKEN` | Webhooks: read · Messages: read · Suppressions: read + write | Health cron, `outcome_unknown` lookup by `campaign` tag, suppression sync, deleting a suppression on re-subscribe |
| Sync team token | Password manager; passed as `LETTERMINT_SYNC_TOKEN` to a single drush call | Routes: read + write · Webhooks: read + write | `lettermint:sync`, `lettermint:webhook:create`, `lettermint:webhook:retry`, secret rotation |

Everything else stays off on both team tokens: Full access, Domains, Projects, Analytics, Team, Members, Roles, Team API tokens. Write does not include read at Lettermint, so read and write are both switched on where both are listed. Team tokens can't be limited to one project ("team tokens need access to all projects"); the abilities and the IP allowlist are the restriction. The runtime token can't change routes or webhooks, so a leak of prod's env can't redirect our webhook.

```php
// settings.php on prod only. The sync token is set only for the drush call:
// LETTERMINT_SYNC_TOKEN=… drush lettermint:sync
$settings['lettermint'] = [
  'sending_token' => getenv('LETTERMINT_SENDING_TOKEN'),
  'team_token' => getenv('LETTERMINT_TEAM_TOKEN'),
  'sync_token' => getenv('LETTERMINT_SYNC_TOKEN') ?: NULL,
  'webhook_secret' => getenv('LETTERMINT_WEBHOOK_SECRET'),
  // From drush lettermint:webhook:create; without it the health check and
  // the checks page stay off.
  'webhook_id' => getenv('LETTERMINT_WEBHOOK_ID'),
  // The Lettermint project, asked for by the drush commands that need it.
  'project_id' => getenv('LETTERMINT_PROJECT_ID'),
  // Staff inboxes the checks page may send to, besides the runner's own.
  'check_recipients' => ['staff@example.org'],
];
```

**IP allowlist.** Both team tokens only accept requests from prod's server. The allowlist can only be set in the Lettermint dashboard (the API shows it as `allowed_ips` but can't change it):

1. **Find prod's outgoing addresses.** On the Uberspace host, as user `youvo`: `curl -4 -s https://ifconfig.co` and `curl -6 -s https://ifconfig.co`. Uberspace hosts have IPv4 and IPv6, and outgoing requests may use either, so note both.
2. **Enter them on each token.** Lettermint dashboard → team settings → API tokens → create the token (or edit it via its menu) → "Allowed IP addresses and CIDR ranges": add the IPv4 and the IPv6 address. Set the abilities from the table above; leave "Full access" off.
3. **Store the token.** The runtime token goes into prod's env, the sync token into the password manager. Lettermint shows the token value only once.
4. **Check.** On prod, `drush lettermint:ping` (`GET /ping`) succeeds with each token; the same call from a laptop is refused.
5. **When the host changes** (Uberspace migration, new server), the IPs change: the health cron starts failing with an authorization error. Update the allowlist on both tokens first, then check again.

The sync command runs on prod (via SSH), so the sync token needs no other address. An allowlist for the sending (project) token is not documented.

### Webhooks

- One endpoint, e.g. `POST /lettermint/webhook`, outside the obscured API path. POST only, a body size limit (e.g. 1 MB; Lettermint payloads are small), no page cache and no session. The signature check is the protection; Lettermint's optional webhook basic auth is not needed.
- Verify with the SDK's `Webhook` class (HMAC-SHA256 over `{t}.{raw body}`, 300 s tolerance, `X-Lettermint-Delivery` must equal `t`). Answer 503 on a bad signature, so deliveries arrive again after a rotated secret or clock drift (a 4xx is not retried), 2xx after storing, 5xx on a temporary failure (retried 12× over ~14 h).
- Store the raw event in `lettermint_event`, dedupe on envelope `id`, answer immediately. A queue worker later dispatches the matching Drupal event (next section).
- Machine events off.

**Listening config** (`lettermint.settings`):

```yaml
webhook:
  enabled: true        # false: pause receiving, answer 503
  processing: true     # false: store, but don't dispatch (deploys, migrations)
  delivery_mode: live  # live, sandbox or both: the webhook's delivery_mode_filter
  events:              # Lettermint event types we listen to
    - message.created
    - message.delivered
    - message.soft_bounced
    - message.hard_bounced
    - message.failed
    - message.suppressed
    - message.policy_rejected
    - message.spam_complaint
    - message.unsubscribed
    - message.opened
    - message.clicked
    - suppression.added
    - suppression.removed
```

- **A switched-off event** is still verified and answered with 2xx, then dropped: nothing stored, nothing dispatched. A 4xx/5xx would make Lettermint retry it for nothing. If Lettermint still sends it, the subscriptions differ, which the health check reports.
- **`enabled: false` pauses receiving, and only briefly.** Every signed event is answered with 503, so Lettermint retries it for about 14 h and nothing is lost if the switch comes back on in time. Deliveries that ran out of retries are failed; `drush lettermint:webhook:retry --failed` sends them again within 7 days. After about 72 h of failures Lettermint disables the webhook, and the events of that time are lost for good; `drush lettermint:sync` enables it again afterwards. Test deliveries are still answered. `processing: false` is the milder pause: events are stored and queued, and processed once it is back on.
- **Sync to Lettermint**: `drush lettermint:sync` pushes the event list and the delivery mode to our webhook through the Team API, so Lettermint doesn't send switched-off events at all; dropping on our side is only a safety net.
- **Modules declare what they need** (e.g. the base accumulator needs delivered, bounces, opens, clicks; the campaign module needs unsubscribed and spam complaints). The settings form and the status report warn when a needed event is off.
- **Health**: the hourly cron checks the webhook and its failed deliveries and alerts staff (see "Lettermint configuration from the CMS"). A disabled webhook loses events for good.

### Webhook events in Drupal

**Each webhook becomes one Drupal event, named after Lettermint's event type** (decided by Simon). This is how the codebase already works (`ProjectApplyEvent`, `ProjectMediateEvent`, … with subscribers in logbook and mailer), and it stays close to Lettermint: one event per webhook, the same names, nothing invented in between.

| Webhook | Drupal event | Subscribers |
|---|---|---|
| `message.created` | `MessageCreatedEvent` | base: `message_id` for SMTP messages |
| `message.sent` | `MessageSentEvent` | (not listened to by default) |
| `message.delivered` | `MessageDeliveredEvent` | base: `delivered_at`, status · glue: correspondence delivered |
| `message.soft_bounced` | `MessageSoftBouncedEvent` | base: interim status (`delivered` or `failed` may follow) |
| `message.hard_bounced` | `MessageHardBouncedEvent` | base: status, `hard_bounced_at` · glue: correspondence not delivered, logbook `mail_bounce` (*idea*) |
| `message.failed` | `MessageFailedEvent` | base · glue: correspondence |
| `message.suppressed` | `MessageSuppressedEvent` | base · glue: correspondence, logbook (*idea*) |
| `message.policy_rejected` | `MessagePolicyRejectedEvent` | base · staff alert (our content is the problem) |
| `message.spam_complaint` | `MessageSpamComplaintEvent` | base: `spam_complaint_at` · campaign: unsubscribe the topics on that route |
| `message.unsubscribed` | `MessageUnsubscribedEvent` | base: `unsubscribed_at` · campaign: unsubscribe the topics on that route |
| `message.opened` | `MessageOpenedEvent` | base: stats only |
| `message.clicked` | `MessageClickedEvent` | base: stats and link |
| `message.auto_replied` | `MessageAutoRepliedEvent` | (not listened to by default) |
| `suppression.added` | `SuppressionAddedEvent` | base: suppression mirror |
| `suppression.removed` | `SuppressionRemovedEvent` | base: suppression mirror (subscriptions are not switched back on) |

`webhook.test` is answered with 200 and not stored. Any other delivery with `test: true` (Lettermint's "Send test event" for any type, with fake data) is answered with 200 and dropped. Suppression events carry `data{suppression_id, type, value, reason, applies_to}` with scope and route in `context`; the mirror maps them to the Team API list shape. Inbound mail is out of scope.

**Rules:**

1. **Translation makes no decisions.** Each event carries the envelope id, `message_id`, the resolved `lettermint_message` (empty for messages not sent by Drupal), the occurrence time (`TimestampedEventInterface`, which logbook already uses for the log time), `metadata`, `tags`, the route and the type-specific payload fields. Click events also carry the matched link.
2. **Subscribers tolerate repeats and any order.** A failing subscriber re-runs the queue item, so every subscriber may see an event twice, and Lettermint guarantees no order. Timestamps keep the earliest value, statuses follow a precedence instead of "last write wins", counters count per envelope id.
3. **Revised opens are explicit.** When an Apple privacy-proxy open is confirmed as human, Lettermint resends it with the same `tracking_event_id` and a higher `classification_revision`. The event says `hasEarlierRevision()`, so the accumulator upgrades instead of counting twice.
4. **Anonymity is kept by the event API, by convention.** `MessageOpenedEvent` and `MessageClickedEvent` have no getter for a user or recipient, so no subscriber (logbook, say) links clicks to people by accident. They do carry the message entity ID, metadata and tags like every webhook event (the checks module matches its runs by the message ID), so a subscriber that loads the message on purpose can reach its user within the 30 days. Person-level events (bounce, complaint, unsubscribe, suppression) expose the user.
5. **The route type decides interest.** Subscribers check `message_type` or the route, e.g. the correspondence subscriber ignores broadcast messages and the campaign subscriber ignores transactional ones.

Gains: new reactions (a logbook entry, a staff alert, a later CRM sync) are new subscribers; the `lettermint` module never changes for them. Each subscriber is testable alone with a constructed event, without a webhook.

### How a message and its tracking connect

There are two keys, ours and Lettermint's, and every webhook carries both.

**1. Sending: we put our ID into the message.** The `lettermint_message` row exists before the send. Each message goes out with

```
metadata: { message: "our-uuid" }
tags:     campaign=42, topic=monthly_digest, segment=creative
settings: track_opens/track_clicks = the message's tracked flag
```

Lettermint answers with its `message_id` (or sends it with `message.created` for SMTP), which we store on the same row.

**2. Tracking: Lettermint sends the ID back.** Every event has the same shape:

```json
{ "id": "evt-uuid",
  "event": "message.clicked",
  "context": { "route_id": "…" },
  "data": {
    "message_id": "lm-uuid",
    "metadata": { "message": "our-uuid" },
    "tags": [...],
    "recipient": "jane@example.org",
    "destination_url": "https://hub.youvo.org/projects/abc-uuid",
    "bot": { "counts_for_metrics": true } } }
```

**3. Receiving: the webhook finds our rows.**

1. Verify the signature, store the event once in `lettermint_event` (the envelope `id` makes repeated deliveries harmless).
2. The queue resolves the message via `metadata.message`, or `message_id` as fallback, and for clicks the link via `destination_url`.
3. It dispatches the matching Drupal event. The base accumulator updates first-seen timestamps, statuses and counters on the message and link; bot events with `counts_for_metrics: false` are skipped.
4. Other subscribers react: subscriptions, correspondence status, logbook.

```
lettermint_campaign 42 (tag campaign=42)
  └─ lettermint_message (uuid)  ◀── metadata.message / message_id ──  webhook
       ├─ lettermint_message_link: project abc, position 2  ◀── destination_url ──┘ (clicks)
       └─ user 567 (nulled after 30 days)
```

Stats are counts over these rows and never need the user, which is why nulling the user after 30 days breaks nothing. Transactional messages follow the same path; their correspondence record shares the message UUID.

### Unsubscribe and suppressions

Who handles the unsubscribe is a setting (below); `own` is the default. With **`hosted`, Lettermint owns the unsubscribe** on a broadcast route: it adds a hosted unsubscribe link and the `List-Unsubscribe` / `List-Unsubscribe-Post` headers (one-click, RFC 8058) automatically. A click creates a **route-scoped** suppression (`reason: unsubscribe`, `applies_to: broadcast`) and fires `message.unsubscribed` + `suppression.added`. The message status doesn't change.

Consequences with `hosted` (5 and 6 hold in both modes):

1. **One broadcast route = one unsubscribe scope = one topic.** The hosted link means "no more of this topic".
2. **We mirror that**: `MessageUnsubscribedEvent` → the user's subscription to the route's topic becomes `unsubscribed` (source `unsubscribe`). The suppression lands in the mirror through `suppression.added`.
3. **Our preferences** (block, token-based preference page, frontend profile via JSON:API; see "Preferences: block, page and API") manage all topics at once and subscribing to new ones. Unsubscribing there creates no Lettermint suppression; the user simply leaves the topic's audience.
4. **Re-subscribing to a topic after a hosted unsubscribe must delete the route's Lettermint suppression**, or every send silently ends as `message.suppressed`.
5. Spam complaints are route-scoped too and can only be removed via support review: unsubscribe the route's topic and never re-add automatically.
6. A nightly sync over `GET /suppressions` catches drift.

**Who handles the unsubscribe is a setting** (`lettermint_campaign.settings:unsubscribe`, form under Configuration › Web services › Lettermint › Lettermint campaign settings; decided by Simon: "We need both options. Should be configurable."):

- **`own`** (default): the builder sends `List-Unsubscribe: <https://…/lettermint/unsubscribe/{topic_id}/{token}>` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click` on every real message; test messages get none. Lettermint keeps a mail's own `List-Unsubscribe` header and, when the body has no unsubscribe link, adds one with that URL. The route takes the RFC 8058 POST (body `List-Unsubscribe=One-Click`, no cookies, no form token) and unsubscribes the user from that topic at once with source `unsubscribe`, answering 200 `text/plain`; a repeat changes nothing. Any other request (a person, a link scanner) gets a form whose button unsubscribes. It has no link to the preference page: the unsubscribe link is valid for ten years and must not grant more than ending this one subscription. An invalid link shows a hint to use a newer mail, a one-click POST on it gets 404. The route has `_disable_route_normalizer`, because providers don't follow redirects. The token (`ConsentTokens::PURPOSE_UNSUBSCRIBE`) names the user and is bound to the topic in the URL, not to the address, so it keeps working after an address change; it is valid for ten years, in practice for as long as people keep the mail, since it can only end one subscription.
- **`hosted`**: the site sends no list headers, so Lettermint's hosted page, its one-click headers and the consequences above apply.

The unsubscribe URL must be https. A queue run without the site's URL, such as `drush cron` without `--uri` for a campaign without `base_url`, builds `http://default/…` URLs; then the builder sends no list headers for those messages, so Lettermint's hosted unsubscribe applies as with `hosted`, and logs a warning once per queue item. Run cron and the queue with the site's URL: `drush cron --uri=https://example.org` (or `DRUSH_OPTIONS_URI`). No status report check: a web request can't see the URL that cron gets.

Why `own` is the default: it gives RFC 8058 one-click (which Gmail and Yahoo require from bulk senders) whatever the template says, and works without the webhook. With `hosted`, a template link that Lettermint takes for an unsubscribe link becomes the mail's own link: Lettermint puts it in `List-Unsubscribe` and adds **no** `List-Unsubscribe-Post`. The price of `own`: Lettermint never learns about these unsubscribes. There is no `message.unsubscribed`, so the messages' `unsubscribed_at` stays empty and the campaign stats count no unsubscribes, and there is no route suppression, so messages already queued still go out (see "Sending a campaign"). Our subscription status, which builds the audience, is what keeps later campaigns away.

*Open*: our preference link must not look like an unsubscribe link to Lettermint (it detects them by URL pattern and link text such as "Unsubscribe"/"Abmelden"); with `hosted` such a link loses the one-click header (above), and in either mode it is excluded from click tracking. Word it as preferences ("Manage preferences"). Worth confirming with Lettermint that only their hosted link creates suppressions. Disabling the hosted page is "only granted to trusted senders" (docs disagree on how; question 9).

### Consent and double opt-in

Consent is part of the generic mechanics in `lettermint_campaign`, not a youvo special:

- **Double opt-in per topic** (`lettermint_topic.double_opt_in`, default on). A new subscription starts as `pending` and a confirmation message goes out through the transactional route, with a signed link valid for 7 days, bound to the address it was mailed to and to its pending round. It goes out after the save's transaction commits, so a rolled-back save sends none. The preference link in campaign mails is valid for 1 year (phase 5). The click sets `confirmed_at` and `status = subscribed`. Unsubscribing never needs a confirmation.
- **Proof of consent** on `lettermint_subscription`: `subscribed_at`, `confirmed_at`, `source` and `consent_version` (which consent text was shown; texts are versioned in the topic config; a version never decreases and a changed text always gets a higher one, also on a config import, which can leave the active version ahead of the exported one), one revision per consent change, so re-subscribing never overwrites an earlier confirmation. No IP address, in line with the anonymity decision. Staff with `administer lettermint subscriptions` see the history as a closed "Consent history" table in the user form component (time, topic, status, source, consent version, confirmed).
- **The consent text is shown where consent is given**: next to each topic's box on the user form component, the preference page and the block, and on the confirm page above the button. Saving one of these forms changes only the boxes the user touched, so an old page doesn't undo a newer choice; the form names the topics it left alone for that reason. It is plain text and escaped; a topic without one shows none.
- **Pending housekeeping**: one reminder after 3 days; a pending subscription ends when its last confirmation link expires (changed 2026-12-22, was 30 days): 7 days after the reminder, or 10 days after the subscribe when no reminder went out (blocked user). A subscription from the registration ends only once the user has logged in (see "Registration"). A reminder that fails is logged and doesn't block the others. A first subscribe is deleted, a subscribe again goes back to `unsubscribed` with source `expired`; checking the box again starts a fresh double opt-in.
- **The confirmation message** is sent through Drupal's mail manager by default (plain text, translatable wording, `hook_mail` keys `subscription.confirmation` and `subscription.reminder`). With the submodule it is a symfony_mailer email type (`lettermint_campaign.subscription`, its mailer_policy ships in the submodule), so a site lays it out in its own (MJML) layout.
- **The confirmation message and its reminder** are in the user's preferred language, also when cron sends the reminder: the confirm URL carries that language, `ConfirmationMailer` sends inside `MailRenderContext` and reloads the topic there for its translated label, and the symfony_mailer variant reads the label in its `build()`, inside symfony_mailer's own language switch.
- **The campaign mail** is the Twig theme hook `lettermint_campaign_message`, rendered by the campaign's `BroadcastBuilder` with `renderInIsolation()` (symfony_mailer can't render without sending). A site's theme can override the template; the builder renders in the site's default theme and the campaign's language, whatever process runs the queue (see "Render context"). The template gets the campaign's `langcode` for its `lang` attribute and a `preview`: the preheader padded with invisible characters (set by the campaign module's preprocess), so the start of the mail doesn't follow it in the inbox preview. The default template gives the item image an empty `alt` and hides its link from assistive technology, because the title link next to it leads to the same URL. youvo's `yv` theme overrides the template: it is compiled from `mjml/src/campaign.mjml` in the look of the transactional mails (`npm run build` in `mjml/` builds both), with translatable English strings (German in `youvo_lettermint.de.po`), a footer link worded as "Email preferences", so Lettermint's hosted mode doesn't take it for the mail's own unsubscribe link, and a logo URL built without path processing, so it gets no language prefix. `youvo_lettermint`'s `MailLayoutHooks` sets its website URL and gives the subscription mails the wrap of the transactional mails.
- **Migrating existing consent** (decided by Simon for youvo): imported subscriptions get `source = migration` and the original consent date as `confirmed_at`. The import lives in `youvo_lettermint` and goes through `SubscriptionManager::import()`: an active row with the given times and no mail, which never checks `canSubscribe()` or lifts a suppression and leaves any existing row of the user and topic alone.
- **Registration** (added 2026-12-07): a subscribe with `source = registration` is always `pending`, also on a topic without double opt-in, and gets neither a confirmation message nor a reminder. It stays pending as long as the user never logged in, because the registration link may still work (changed 2026-12-22, was 10 days); after a login it ends 10 days after the subscribe. The site proves the address with its own registration mail and then calls `SubscriptionManager::confirmRegistration()`, which confirms these rows through `confirm()` (lifting the route's unsubscribe suppression). `subscribeAll()` subscribes a user to every topic they may subscribe to, e.g. at sign-up.

### Render context

Cron renders mails in whatever theme and language its process has: the admin theme after an admin page with automated_cron or the "Run cron" button, the language of the request that triggered it. `lettermint`'s `MailRenderContext::run($langcode, $callback)` runs a render in the site's default front-end theme (`system.theme:default`) and a language, then restores what it found, also when the callback throws:

- the theme: `resetActiveTheme()` (which also drops the cached template variables such as the theme's directory), then `setActiveTheme()`;
- the config override language, so config entities loaded inside, such as the topic, come translated;
- the default langcode of `t()` and `|t`, through `TranslationManager::setDefaultLangcode()`. Core has no getter for it, so it is restored to the negotiated language, which is what the request subscriber set.

It changes neither `language.default`, the language negotiator nor the account. A langcode that is not a configured language, or a locked one, falls back to the site's default. The campaign builder runs the selection, the topic and the render inside it, in the campaign's language. Limits:

- **URLs and content translations don't follow the switch.** Callers pass the language: the preference and confirm URLs get a `language` option (`ConsentTokens`), and the builder hands promotions the entity's translation from `getTranslationFromContext()`, so `toUrl()` in `url()` and the label and teaser use it. A link row stores its URL on the first build, so retries reuse that URL.
- **No `#cache` keys in campaign renders.** The negotiated language doesn't change, so a render-cached element would be cached under the process's language. The template and the promotions' teasers must not render cached elements.
- **Base URL** (added 2026-12-22): cron has no request of the site, so its absolute URLs would start with `http://default` under drush. `MailRenderContext::withBaseUrl($base_url, $callback)` renders with a stored base URL (scheme, host, port, base path): it pushes a request of that URL onto the request stack (unrouted URLs read the current request) and points `router.request_context` at it (routed URLs read that), with the process's session, and restores both afterwards, also when the callback throws. A NULL base URL, or the one of the current request, leaves things as they are, so calls nest. The campaign builder uses the campaign's `base_url`, `SubscriptionManager` the subscription's `base_url` for the confirmation link and the mail, also the cron reminder. Without one (older rows, a subscribe from drush), a process with drush's host `default` logs one warning, and campaign mails get no one-click headers (see "Unsubscribe and suppressions"); `drush cron --uri` still helps there. Public file URLs don't follow the base URL (core's `file_public_base_url` sets theirs), and URL language negotiation by domain sets its own `base_url` option, which wins. The default base URL is the editor's or subscriber's request, taken only on a site with `trusted_host_patterns` (core refuses other Host headers before any code runs), so a forged host is never stored for a later reminder; without them nothing is stored. A hook-offered URL must match those patterns too, or its render fails. Only the manager writes the subscription's `base_url` (field access, like the consent fields).
- **Twig debug comments end up in mails**: with `twig.config: debug: true` the rendered HTML carries the theme debug comments into the stored payload. Dev sites only.

### Preferences: block, page and API

One `SubscriptionManager` service (subscribe with double opt-in, unsubscribe, unsubscribe from all) behind four ways in:

- **Block "Lettermint subscriptions"**: a form block for the logged-in user, placeable on any Drupal page.
- **User edit form component "Subscriptions"** (added 2026-12-07): an extra field of the user's form display, hidden until placed under Manage form display. One box per offered topic on the edit form of an existing user, saved through the manager after the user is saved: as `profile` on the own account, as `staff` with `administer lettermint subscriptions`; others don't see it. Not a computed field, so it adds nothing to the user's JSON:API resource.
- **Preference page** `/lettermint/preferences/{token}`: works without login through a signed, expiring token per user, valid for a year and only while the user keeps the address it was signed for, so a forwarded mail stops working after an address change. The link tokens (`ConsentTokens`) are keyed like core's CSRF tokens, with the site's private key and hash salt; they can't be revoked one by one. It lists the topics as checkboxes plus "unsubscribe from all"; campaign footers link to it as "Manage preferences". This is the backend's first public HTML page, an exception to "backend is staff-only", reachable only with a valid token.
- **API for the frontend**: `lettermint_subscription` through JSON:API, with an access handler that lets each user read and change only their own subscriptions. The youvo frontend uses it on the profile edit page. Creating a subscription through the API starts double opt-in like the other ways in. The glue keeps `field_newsletter` as a computed field ("subscribed to any topic"), so the existing contract stays.

The one-click unsubscribe of a campaign mail, the site's own `/lettermint/unsubscribe/{topic_id}/{token}` or Lettermint's hosted page by setting, ends only that mail's topic (see "Unsubscribe and suppressions").

### Permissions

Generic permissions in the `lettermint*` modules; youvo grants them to the `supervisor` role (decided by Simon). Access checks are spelled out inline, following the codebase convention.

| Permission | Module | Covers |
|---|---|---|
| `administer lettermint` | `lettermint` | Settings, routes, listening config, triggering the sync |
| `run lettermint checks` | `lettermint_checks` | Checks page |
| `view lettermint messages` | `lettermint` | Message list with recipients (only until the 30-day anonymization) |
| `view lettermint stats` | `lettermint` | Stats pages |
| `administer lettermint topics` | `lettermint_campaign` | Topics and consent texts |
| `create lettermint campaigns`, `edit lettermint campaigns`, `delete lettermint campaigns` | `lettermint_campaign` | Drafts |
| `send lettermint campaigns` | `lettermint_campaign` | Scheduling, canceling, test sends |
| `administer lettermint subscriptions` | `lettermint_campaign` | Staff editing other users' subscriptions |
| `use lettermint dev tools` | `lettermint_dev` | Development → Lettermint → Webhook deliveries |

### Email changes and user deletion

- **Email change**: nothing to sync to Lettermint, because it has no contacts; each message carries the address it was sent to. Subscriptions belong to the user, so the new address gets the same topics. Suppressions belong to an address, so the old address's suppressions stop mattering; they stay as do-not-mail records. Email health and "delete the suppression on re-subscribe" always look up the user's current address.
- **User deletion**: subscriptions are deleted with all their revisions, messages and their events anonymized (as after 30 days), suppressions kept. Events without a message (suppression events, events of mail sent without our metadata) are anonymized too when their recipient is the account's address or one of its messages' addresses. That covers processed and failed events; one that still waits for its processing follows with a later cleanup run.
- *Later*: asking a user with a hard-bounced address to update it.

### Outages and retries

- **Broadcast** (own queue): a timeout, connection error or 5xx leaves the outcome unknown. Each message's built payload is stored for 24 h, and the batch is resent from it under the same idempotency keys after growing delays (1, 5, 15, 60 min); Lettermint returns the original result for emails it already accepted. A key whose first attempt ended in a 5xx is blocked with a 409 until it expires, so those messages become `outcome_unknown`; after 23 h without an answer, all open messages do. A 401 or 403 suspends the queue instead and doesn't start those 23 h, because Lettermint refused the open messages; other unattributable 4xx errors fail the batch (see "Sending a campaign"). A later `message.created` webhook resolves them; there is no API lookup. The health check reports "Broadcast stalled" (added by `lettermint_broadcast` through `hook_lettermint_health_problems_alter()`) when no broadcast was accepted for two hours while some wait, or an outcome became unknown in the last 7 days; the campaign stays `sending`. (Updated 2026-12-06, phase 4.)
- **Transactional** (the mailer sends during the request; on youvo, symfony_mailer): without a queue, a Lettermint outage loses the mail and the correspondence records `success = false`, as with sendmail today. The plan is to queue transactional mail with the contrib module **Symfony Mailer Queue** (`drupal/symfony_mailer_queue`): a "Queue sending" email adjuster on the mailer policies, a cron queue worker, delayed requeue, and `EmailSendRequeueEvent` / `EmailSendFailureEvent`. What it needs:
  - **A release for symfony_mailer 2.x.** The current 1.2.1 requires `drupal/symfony_mailer: ^1.5`; we run 2.0.2.
  - **A stable message UUID across attempts.** The worker rebuilds the email from type, subtype and params, so `hook_mailer_build()` runs per attempt. The UUID is put into the email's params when the mail is queued; the build hook reuses the `lettermint_message` with that UUID instead of creating a new one.
  - **Final outcome from events.** `send()` only means "queued". `EmailSendFailureEvent` (after the last retry) marks the message `failed_to_send`; the glue marks the correspondence failed. Delivery itself comes from the webhooks as before.
  - **youvo: no closures in `deliver()`.** `YouvoMailerBase::deliver()` adds headers and captures the body with `addCallback()` closures, which don't survive the rebuild in the worker. They move into hook implementations or the mailer classes that run on every build.
  - *Unverified*: whether Lettermint accepts an `Idempotency-Key` header over SMTP, which would make a retry after an ambiguous SMTP failure safe.

## Stats

All from `lettermint_message`, `lettermint_message_link` and `lettermint_event`, so they survive Lettermint's retention. Test messages are excluded everywhere. The base stats service filters by route, `message_type`, tags and period, so the same code answers "delivery rate of invite mails", "open rate of campaign 42" and "clicks per promoted project".

### Stats accumulation

Two steps. **The base accumulator** keeps a few fields on each message and link current as events arrive. **Every number** is then an aggregate query over those rows. Nothing maintains a running campaign total, so repeated or out-of-order events can't skew the numbers.

**Write side: what the accumulator updates on `lettermint_message`**

| Event | Update | Rule |
|---|---|---|
| Send accepted (worker or post-send hook) | `status = accepted`, `accepted_at`, `message_id` | Set once |
| `MessageCreatedEvent` | `message_id` if empty | SMTP only |
| `MessageDeliveredEvent` | `delivered_at`, `delivery_status` | Earliest time wins; status by precedence |
| `MessageSoftBouncedEvent` | `delivery_status = soft_bounced` if nothing stronger yet, `bounce_reason` | Interim, not final |
| `MessageHardBouncedEvent` | `hard_bounced_at`, `delivery_status = hard_bounced`, `bounce_reason` | Beats `delivered` (DSN bounces can arrive after delivery) |
| `MessageFailed/Suppressed/PolicyRejectedEvent` | `delivery_status` | Final |
| `MessageSpamComplaintEvent` | `spam_complaint_at` | Earliest wins |
| `MessageUnsubscribedEvent` | `unsubscribed_at` | Earliest wins; no status change (as at Lettermint) |
| `MessageOpenedEvent`, human | `opened_at` (earliest), `open_count + 1` | Count only new `tracking_event_id`s |
| `MessageOpenedEvent`, privacy proxy | `privacy_opened_at` (earliest) | Kept apart, not a read |
| `MessageOpenedEvent`, revision privacy → human | `opened_at` if empty | No `+1`, same open |
| `MessageClickedEvent`, human | `clicked_at` (earliest), `click_count + 1`; same on the matched link | Count only new `tracking_event_id`s |

**Status precedence** (a status only moves up, so arrival order doesn't matter):
`queued < accepted < soft_bounced < delivered < failed | suppressed | policy_rejected | hard_bounced`. A late soft bounce after `delivered` changes nothing.

**Never counted**: bot events (`counts_for_metrics: false`), opens and clicks the tracking policy no longer allows, test messages, events already seen (envelope id in `lettermint_event`).

**Read side: one query per campaign** (the same query with other filters serves any group of messages)

```sql
SELECT
  COUNT(*)                                             AS recipients,
  COUNT(m.accepted_at)                                 AS sent,
  SUM(m.delivery_status = 'delivered')                 AS delivered,
  SUM(m.delivery_status = 'hard_bounced')              AS hard_bounced,
  SUM(m.delivery_status = 'soft_bounced')              AS soft_bounced_pending,
  SUM(m.delivery_status IN ('failed','suppressed','policy_rejected')) AS not_sent,
  COUNT(m.spam_complaint_at)                           AS complaints,
  COUNT(m.unsubscribed_at)                             AS unsubscribes,
  SUM(m.tracked AND m.delivery_status = 'delivered')   AS tracked_delivered,
  SUM(m.tracked AND m.opened_at IS NOT NULL)           AS opened,
  SUM(m.tracked AND m.privacy_opened_at IS NOT NULL AND m.opened_at IS NULL) AS privacy_only,
  SUM(m.tracked AND m.clicked_at IS NOT NULL)          AS clicked,
  SUM(m.tracked AND (m.opened_at IS NOT NULL OR m.clicked_at IS NOT NULL)) AS engaged
FROM lettermint_message m
JOIN lettermint_message__tags t ON t.entity_id = m.id
WHERE t.tags_name = 'campaign' AND t.tags_value = :campaign AND m.test = 0
```

| Metric | Formula | Why this denominator |
|---|---|---|
| Delivery rate | delivered ÷ sent | What reached a server |
| Bounce rate | hard_bounced ÷ sent | Same as Lettermint and mailbox providers |
| Complaint rate | complaints ÷ delivered | Gmail/Yahoo threshold 0.3 % |
| Unsubscribe rate | unsubscribes ÷ delivered | |
| Tracked share | tracked_delivered ÷ delivered | Shown next to every engagement rate ("based on N tracked") |
| Open rate | opened ÷ tracked_delivered | Human opens only |
| Privacy opens | privacy_only ÷ tracked_delivered | "Reached an Apple inbox, reading unknown" |
| Click rate | clicked ÷ tracked_delivered | |
| Click-to-open rate | clicked ÷ engaged | Clicks without a tracked open happen with blocked images; "opened or clicked" keeps it ≤ 100 % |

**Per promoted entity**, from the links joined to their message:

```sql
SELECT l.target_type, l.target_id,
  COUNT(*)                                           AS impressions,
  SUM(m.tracked AND m.delivery_status = 'delivered') AS tracked_impressions,
  COUNT(l.clicked_at)                                AS clicks
FROM lettermint_message_link l
JOIN lettermint_message m ON m.id = l.message
JOIN lettermint_message__tags t ON t.entity_id = m.id
WHERE t.tags_name = 'campaign' AND t.tags_value = :campaign AND m.test = 0
GROUP BY l.target_type, l.target_id        -- or by position, or by reason
```

Click rate per link = clicks ÷ tracked_impressions. By `position`: does the first slot get more clicks? By `reason`: skill matches vs. editorial picks.

**Time curve and devices** from `lettermint_event`: each message's first human open or click, bucketed by hours since `sent_at`, or grouped by `device_type` / `client_name`. These columns survive the 30-day cleanup; only recipient, user agent, payload and destination URL are removed.

**Outcomes** via the promotion plugin's `outcomes(entity, from, to)`: N days before `sent_at` vs. N days after, per promoted entity, with open projects that were not in this campaign in the same period as baseline.

**Timeline of a campaign's numbers**

```
send ──── day 1–3: most opens/clicks ──── day 30: tracking ends, user data removed
  │            numbers change live                  │
  │                                                  └─ snapshot → campaign "closed"
  └─ soft bounces still pending for hours/days
```

- **Days 0–30, live**: the queries run on demand with a short cache (minutes).
- **Day 30, snapshot**: Lettermint stops recording clicks and we remove user data, so nothing can change any more. A cron runs the queries a last time, stores the result in `campaign.stats` and sets the status to `closed`. The snapshot stores promoted targets by type and ID only; labels are resolved when the page renders, so no names are kept forever (phase 5).
- **Outcomes** are final when their window closes (with N = 14 at day 14), so the day-30 snapshot includes them. They are stored as two numbers, before and after `sent_at` (phase 5).

Message, link and event rows are kept forever, anonymized after day 30 (no user, email, bounce reason, idempotency key, recipient, user agent, destination URL, anchor text or raw payload; a campaign key names the user, a clicked preference link carries its token, a link text may be personalized), so later filtered stats and trends across campaigns can still query them (decided by Simon). Roughly 200k messages, 1M links and 1M events a year.

### What the stats show

**Within a campaign**: recipients, accepted, delivered, delivery rate; hard/soft bounces, complaints, unsubscribes (rates on delivered); share of tracked messages; unique human opens and open rate, privacy opens shown separately; unique clicks, click rate, click-to-open rate (all engagement rates over tracked messages only); clicks per link and per promoted entity; device/client breakdown; time curve (opens/clicks per hour after send).

**Transactional**: delivery and bounce rates per `mail` tag and period; correspondence shows delivered/bounced per mail.

**Across campaigns** (later, as filtered stats): the same metrics over messages filtered by topic, tags and period, plus campaign snapshots as a time series; list growth (subscribes − unsubscribes per period); bounce/complaint trend. The stats page patterns (set periods + date range, Gin cards) carry over.

**Per promoted entity** (the interlinking; the same for projects, courses, …):

| Metric | Source |
|---|---|
| Shown in N campaigns to M recipients (impressions) | `lettermint_message_link` |
| Unique human clicks | click events matched to links with this target |
| Click rate per impression, by position and by reason | clicks ÷ impressions, grouped by `position` / `reason` |
| **Outcomes before vs. after the send** | the plugin's `outcomes()` for the N days before and after the campaign went out, e.g. applications on the project |

The last row answers "do newsletters bring creatives to projects" by observation, not by following people (decided by Simon): *campaign sent → more applications on the promoted projects*. Example: "Project X: shown 1,200×, 85 clicks; 3 applications in the 7 days before, 11 in the 7 days after." It could show on the project page / manager pane, and later on a course page.

Caveats, so nobody over-reads the numbers: applications also rise near deadlines and right after publishing, campaigns may overlap, and counts per project are small. A fairer baseline compares promoted projects with open projects that were not promoted in the same period. The numbers show a correlation, not proof.


## Tracked links

Lettermint does the click tracking; our backend never sees the click itself, only the `message.clicked` webhook.

**Flow.** At send, Lettermint rewrites every absolute `http(s)` `<a href>` in the HTML part to `https://p{sid}.t.ltrmnt.com/t/c/{destination}/{token}`. On a click it checks the signed token, stores the observation, redirects (302) to the original URL, classifies the click and sends `message.clicked` if it counts as human. Tokens expire 30 days after send; later clicks still redirect but are not recorded.

**Not rewritten**: `mailto:`, `tel:`, relative links, anchors, plain-text parts, and unsubscribe links (detected by URL pattern, link text or the List-Unsubscribe URL). There is no per-link opt-out (no attribute or class); only the whole message via `settings.track_clicks: false`.

**What the webhook gives us**: `recipient`, `clicked_at`, `destination_url`, `link_index` (zero-based, order of appearance), `anchor_text`, `first_click` (first click of this recipient on any link of the message), device/client, `user_agent`, `tracking_event_id`, `classification_revision`, `bot{classification, counts_for_metrics, …}`, plus our `metadata` and `tags`. No IP.

**Bots.** Security scanners, link-preview bots and generic bots are only sent to webhooks with "Include machine events" enabled; by default we get human-countable clicks only (`genuine`, `image_proxy`, `unverified_click`). Scanners in corporate mail gateways are the main source of fake clicks, and Lettermint already filters them. We leave machine events off.

**Per-link stats exist only on our side.** Lettermint shows click rates per route or message, but no per-link breakdown in the documented dashboard or API. Clicks per link and per promoted entity come from our stored webhook events.

**Custom tracking domain (Pro).** One per Lettermint project (all routes with click tracking use it), a subdomain such as `t.youvo.org` with a CNAME to `custom.ltrmnt.com`, HTTPS via Let's Encrypt automatically (CAA records must allow it). Only the host of the rewritten URL changes. It applies to new mails only; if DNS fails, new mails fall back to `p{sid}.t.ltrmnt.com`. Not documented: whether the open pixel (`t.ltrmnt.com/o/{token}`) also moves to the custom domain. Our own domain in links is better for trust and deliverability than a shared tracking domain.

**Mail doors stay separate.** The doors design (`docs/superpowers/specs/2026-11-05-mail-doors-design.md`) is for manager mails to one recipient with a reaction (login + `project_follow` log). Campaign links stay plain hub links tracked by Lettermint. The before/after outcomes per promoted entity give the project-level signal without doors.

## Environments and testing

**Only prod sends through Lettermint** (decided by Simon). One live Lettermint project, one webhook pointing at prod. Other environments keep their current transports (Mailpit in DDEV, sendmail/intercepted in CI) and never call the Lettermint API; the broadcast worker refuses to run without a configured token, so dev and stage can't send by accident. Exception for DDEV (Simon, 2026-12-07): with `$settings['lettermint']['deliver_tests_locally'] = TRUE` (set in `settings.ddev.php`), test sends go through the site's mailer (core mail by default, symfony_mailer with the submodule, as HTML) to Mailpit, built and settled as for Lettermint (accepted without a Lettermint ID); items with real messages wait an hour and come back. `lettermint_transactional` creates no message rows on dev: it tracks only mails through a Lettermint transport, and dev sends through Mailpit.

**Testing bounces on prod: Lettermint test addresses.** Live projects accept five addresses on `lettermint.dev` (also `testing.lettermint.co`):

| Address | Outcome | Webhooks |
|---|---|---|
| `ok@lettermint.dev` | Delivered | `message.delivered` |
| `softbounce@lettermint.dev` | Soft bounce (mailbox full, 452 4.2.2) | `message.soft_bounced` |
| `hardbounce@lettermint.dev` | Hard bounce (user unknown) | `message.hard_bounced` |
| `spamcomplaint@lettermint.dev` | Delivered, then complaint | `message.delivered`, `message.spam_complaint` |
| `dsn@lettermint.dev` | Out-of-band DSN bounce | `message.hard_bounced` |

They don't count toward quota or bounce/complaint rates, and events arrive within seconds as normal signed webhooks. So we can test the whole loop end to end on prod: send, webhook, message status, suppression mirror, correspondence status.

Gaps (undocumented): nothing in the payload marks a test-address event (only the recipient address), no test address exists for opens, clicks or unsubscribes, and it's unclear whether a test hard bounce or complaint creates a real suppression (harmless, since it only affects that test address). Opens, clicks and the hosted unsubscribe are tested with real staff inboxes.

**Checks on prod** (submodule `lettermint_checks`, page "Lettermint → Checks" at `/admin/config/services/lettermint/checks`, built in phase 8, 2026-12-08). Scenario runs send test messages through the real pipeline and compare the webhook events that come back with what each message should reach. Scenarios are `CheckScenario` plugins; other modules (e.g. the glue, "correspondence shows bounced") can add their own.

| Scenario (plugin) | Route | Recipient | Expected events (alternatives with "or") | Expected state |
|---|---|---|---|---|
| Transactional delivered (`transactional_delivered`) | default (`outgoing`) | `ok@lettermint.dev` | `message.created`, `message.delivered` | `delivery_status` delivered, `message_id` set |
| Transactional hard bounce (`transactional_hard_bounce`) | default | `hardbounce@lettermint.dev` | `message.hard_bounced`; or `message.suppressed` | `delivery_status` hard_bounced (first alternative) |
| Transactional soft bounce (`transactional_soft_bounce`) | default | `softbounce@lettermint.dev` | `message.soft_bounced` | – |
| Transactional out-of-band bounce (`transactional_out_of_band_bounce`) | default | `dsn@lettermint.dev` | `message.hard_bounced`; or `message.suppressed` | `delivery_status` hard_bounced (beats a delivery) |
| Broadcast batch (`broadcast_batch`) | chosen broadcast route | all five test addresses in one queue item | each address as above, spam complaint as below | batch, idempotency keys, tags |
| Broadcast spam complaint (`broadcast_spam_complaint`) | chosen broadcast route | `spamcomplaint@lettermint.dev` | `message.delivered`, `message.spam_complaint`; or `message.suppressed` | `spam_complaint_at` set |
| Broadcast engagement (`broadcast_engagement`, manual) | chosen broadcast route | the chosen staff inbox | `message.opened`, `message.clicked` | manual: shows what arrives, never passes or fails |

- **The "or `message.suppressed`" alternatives** exist because a test bounce or complaint may leave a real suppression, so the next run to that address is suppressed. The first prod run shows which case Lettermint uses; adjust then.
- **Verify live: events the docs don't promise are not required.** The docs list only `message.hard_bounced` for `dsn@`, so a `message.delivered` before it is recorded but not required. They say test addresses don't count toward bounce rates, so a test hard bounce may create no suppression: `suppression.added` is recorded when it comes, but not required. Make them required again if the first prod runs show Lettermint always sends them.
- **Expected events** name `WebhookEventType` cases. A subscriber records every dispatched webhook event of a check message on its run, under a lock per run (core's `lock` service), since events of one run may be processed at the same time: message events through the message's `check` tag (only `test` messages), `suppression.added` through the address of check messages created within the timeout.
- **Status:** passed once every message's expectation is met; failed when the run sent no message (e.g. the mail wasn't tracked), or after 15 minutes without all events (sending and processing the webhook events each wait for a cron run; prod's cron interval still to verify); waiting otherwise; manual for the engagement check. An unexpected outcome never meets an expectation, and `delivery_status` reads the resolved status, so a later hard bounce beats a delivery.
- **Requirements** (the Run button stays disabled and the page lists what's missing): a runtime team token and a webhook ID; for transactional scenarios also a check mail that goes through a Lettermint transport and a default route; for broadcast scenarios also a sending token and a broadcast route. `deliver_tests_locally` doesn't count.
- **Recipients** are limited to Lettermint's test addresses and staff inboxes: the staff member's own address and the `$settings['lettermint']['check_recipients']` entries; the runner refuses any other address before anything is sent.
- **The broadcast check mail** comes from the site's name and mail (`system.site`), so that domain must be verified at Lettermint; its link is the absolute front page URL, built at cron, so drush's URI must be right on prod.
- **Runs** live 30 days in the expirable key-value collection `lettermint_checks.runs` (scenario, label, start, starter's user ID, per message its expectation and the received events). The page lists the newest 20 and refreshes every 15 seconds while one waits, with the counts of the webhook event and broadcast queues.
- **Messages** are flagged `test` (transactional ones through `hook_lettermint_transactional_message_alter`): excluded from stats, cleaned up after 30 days like all messages.
- **Permission** `run lettermint checks` (restricted; granted to `supervisor`).
- `drush lettermint:webhook:test` (sync token) asks Lettermint to send a test event to our endpoint (`POST /webhooks/{id}/test`), to check it's reachable.

**Campaign test sends** ("send to staff and test addresses") create messages flagged `test` as well. They run through the same pipeline but are excluded from all stats, and they don't move the campaign to `sent`.

**Development: `lettermint_dev`** (development split only). DDEV can't receive Lettermint webhooks, so the module lets developers compose, inspect and replay them locally. It is listed in the `development` config split, so it is never enabled on prod.

**Off unless switched on.** The module checks `$settings['lettermint_dev'] === TRUE` at runtime:
- **Switched off**, which is the default and CI:
  - the middleware and the recording dispatcher pass everything straight through;
  - nothing is written;
  - the pages answer 403.
- **Switched on:** the pages also need the permission `use lettermint dev tools`. It is restricted and granted to no role, so only admin has it.

**Local setup** (the settings live in the untracked `settings.ddev.php`):

```php
$settings['lettermint']['webhook_secret'] = 'local-dev-secret';
$settings['lettermint_dev'] = TRUE;
```

Without a secret the endpoint answers 503 and compose refuses. After pulling the split change, enable the module locally with a partial import of `config_split.config_split.development.yml` and `drush en lettermint_dev`.

**Pages:** under Configuration → Development → Lettermint → **Webhook deliveries** (`/admin/config/development/lettermint/webhooks`):
- **List:** every POST that reached `/lettermint/webhook`, including rejected ones and the module's own, newest first. It shows time, type, status badge, verdict, source (`incoming`, `compose` or `replay`) and whether the event was processed. The page has a Refresh link and does not reload itself, which would reset the forms on it. A button clears the log.
- **Request tab:**
  - the verdict: signature valid or the reason it failed, whether the type is listened to, duplicate, the stored `lettermint_event` id;
  - the Lettermint headers and the pretty-printed body;
  - the buttons **Replay** and **Replay with new envelope ID**, both processed straight away:
    - **Replay** keeps the envelope id, so it tests duplicate handling. Its new row is a duplicate. If the stored event is still unprocessed, for example after a failed listener was fixed, it is processed now, and the page leads to the row that stored it, where the new trace is;
    - **Replay with new envelope ID** counts as a new event;
  - the link **Edit and replay**, which opens compose prefilled with this body.
- **Processing tab:** the dispatched event class, the message and link ids, and the listeners that ran, in order, with milliseconds and any exception.
- **Diff tab:** the fields that changed on the event's `lettermint_message`, its `lettermint_message_link` rows, and the `lettermint_suppression` and `lettermint_subscription` rows of its address, before → after.
- **Compose event** (local action):
  - start from a fixture (`fixtures/*.json`: one per Lettermint event type, shaped like the docs: the 15 listened types, the four scheduling events and `webhook.test`; inbound events are not covered) or a logged request, which prefill the editor, or paste `drush lettermint:export-event` output into the paste box, which then replaces the editor on submit;
  - edit the JSON, and optionally give a local message id, which sets `data.metadata.message` (and the recipient and Lettermint message id where the envelope has them);
  - choose a new envelope id and processing straight away. If a listener fails, the page says so and the Processing tab shows the exception; the event stays unprocessed (the queue worker would record the error on it and not retry).

  The event is signed with the local secret and posted to the endpoint as a sub-request, so it runs the full path and shows up in the list.

**Drush:** `drush lettermint-dev:event <type> [--message=<uuid>] [--process]` composes from the fixture of `<type>`. It prints the log row id, the envelope id and the status, never addresses.

**Underneath:**
- **Table:** the module logs requests in its own table, `lettermint_dev_request`, which keeps the newest 500 rows, and a cron purge deletes rows older than 7 days (also with the gate off). Raw bodies and snapshots with addresses live only there, locally; nothing goes to watchdog. The `X-Lettermint-Signature` header is never stored.
- **Sender:** `WebhookSender::send()` checks the gate itself and returns NULL with it off, so code (drush php, other modules) can't post signed deliveries either.
- **Middleware:** an HTTP middleware (priority 90) wraps `POST /lettermint/webhook`. It recomputes the controller's decisions for the verdict and never throws.
- **Recording dispatcher:** only `lettermint.event_processor` gets it, through the service provider; the site's `event_dispatcher` stays untouched. It calls the listeners itself, in their order and with stopped propagation, records each one, and rethrows exceptions, so a failed event stays unprocessed.

**Gotchas:**
- With the switch on in `settings.ddev.php`, the base module's webhook tests also run through the middleware and the recording dispatcher locally, and leave rows in the dev log. The plain path, with the switch off, is exercised in CI.
- With the switch on, the recording dispatcher builds all lazy listener services of an event before the first one runs, also those skipped after stopped propagation.
- The pages' access result has max-age 0, because of the runtime switch. For users with the permission, the admin menu and toolbar aren't cached on DDEV.

**Not built yet:**
- replay to one subscriber;
- "save as fixture" from the UI;
- `drush lettermint-dev:replay` by event, message, type or period;
- live polling;
- list filters;
- a quick fake message in compose.

**Real prod events for development**: `drush lettermint:export-event <id>` (base module, because prod has no `lettermint_dev`) exports a stored event with the recipient replaced by a test address and the user removed; the Webhooks page imports it. Replay works within 30 days (raw payloads are deleted afterwards). A Lettermint webhook pointing at DDEV (`ddev share`) wouldn't help: it would bring prod events for messages that don't exist locally.

**Automated tests** never reach Lettermint: ExistingSite tests post inline envelopes to the endpoint, with the signature computed from a test secret; the broadcast worker is tested against a mocked SDK client. A kernel test installs the `lettermint*` modules alone (without symfony_mailer, with `lettermint_dev` and its switch on) to keep them free of youvo code. A second kernel test (`LettermintInstallKernelTest`) installs each module alone with only its declared dependencies, `lettermint_symfony_mailer` with symfony_mailer included, and checks that uninstalling leaves none of the modules' State keys, queues or key-value collections behind (each module deletes them in `hook_uninstall()`).

Tokens and the webhook secret come from env vars / settings.php, never config.

## Privacy and anonymity

**Stats are user-independent** (decided by Simon). We never link a person's clicks to their later actions; impact is observed in aggregate (campaign sent → more applications). Staff see totals only, never what an individual did with a campaign (my call, follows from the decision).

What still needs a user, and for how long:

| Purpose | Data | Kept |
|---|---|---|
| Sending, personalization, no double sends after a crash | `lettermint_message.user`, `email` | 30 days after sending (Lettermint stops recording clicks then), then nulled; for every message, transactional or broadcast |
| Unsubscribes, bounces, complaints | Subscription status, suppression mirror | As long as the account exists (operational, required by law for unsubscribes) |
| Webhook processing | `recipient` in `lettermint_event` | Recipient, user agent, destination URL and anchor text removed and raw payload deleted after the same 30 days; an event without a message counts from its occurrence; processed or not (an unprocessed one then counts as failed) |

The cleanup runs on cron once a day, in batches of 500 rows for at most 15 seconds per run. A run that runs out of time doesn't count as the day's run, so the next cron run continues; at an hourly cron a 20k-recipient campaign (60–100k event rows) is caught up within hours.
| Correspondence status | The correspondence record (glue) | As the correspondence record today |

After anonymization every stat in this doc still works: messages, links and events remain as anonymous rows.

No per-person engagement data at all, not even a "last engaged" date: opens are unreliable (Apple privacy proxies, blocked images, missing tracking consent), bounces and complaints are suppressed by Lettermint anyway, and a monthly/quarterly opt-in newsletter is low risk. If we ever need to sunset inactive subscribers, core's `user.login` / `user.access` timestamps are the fairer proxy.

Advantages: no long-term reading profile per person, smaller access and deletion requests, less damage from a leak, deleting a user doesn't distort stats, and an easy promise to creatives and organizations. Disadvantages: no "who clicked X also applied" analysis, no support history beyond 30 days ("did my March newsletter arrive?"), personalization can't learn from clicks (it uses profile data anyway).

*Optional, later*: `?via=campaign-42` on promoted links, passed by the frontend into the application, would count "applications that came through a campaign" without linking people. It needs the frontend to carry the parameter from landing page to application.

**Tracking follows one setting per user** (decided by Simon). Open and click tracking happens per message at Lettermint; youvo already obtained consent for tracking earlier, so the setting is **on by default** and the user can switch it off on their profile.

- A boolean on the user, e.g. `field_mail_tracking` (default `TRUE`, existing users get `TRUE`), exposed through JSON:API for the frontend profile page. One setting for all topics, opens and clicks together. *Built in phase 6* on both user bundles (creatives and organizations), JSON:API name `mailTracking`, private; an empty value counts as `TRUE`; it switches tracking off for every mail of the user.
- The glue applies it in `hook_lettermint_message_tracking_alter()` (see "Tracking per message"). Untracked messages go out with both overrides `false`, so links stay plain URLs and there is no pixel.
- Switching it off applies to future sends. Mails already sent still carry tracked links for up to 30 days, so the accumulator asks the policy again and drops opens/clicks of users who switched tracking off.
- Stats: engagement rates use tracked messages as denominator; impressions, deliveries, bounces and unsubscribes count everyone. The before/after outcomes (applications) need no tracking at all. The stats page shows "based on N tracked messages".
- Transactional messages are untracked by the `outgoing` route default; the user setting can only switch tracking off, never on.
- *Open*: whether the earlier consent covers this use (Lettermint as processor, open pixel); worth a quick check with whoever handles data protection, and Lettermint belongs in the privacy policy as a processor anyway.

## Questions to discuss

1. ~~**Broadcast routes**~~: decided: one broadcast route per topic, right away.
2. ~~**Audience**~~: decided: the topic's subscribers; content is personalized per recipient (skills, causes) at composition time. Still open: who may subscribe to which topic (my guess is in the topics table).
3. ~~**Subscriptions**~~: decided: generic double opt-in in `lettermint_campaign`; youvo's existing consent is migrated (`source = migration`). Still open: which topics existing `field_newsletter = true` users get.
4. ~~**Tracking consent**~~: decided: one setting per user on the profile, on by default (consent obtained earlier).
5. **Link params**: clicks are matched by the recorded URL, so the plain hub URL is enough. Do we want `utm_*` params for the frontend's own analytics, or `?via=campaign-42` to count applications through a campaign?
6. **Transactional transport**: SMTP (my recommendation) or the API transport (fallback)? Check port 587 on Uberspace.
7. ~~**Volume**~~: decided: at most 10,000 recipients per campaign; lean content entities for all tables. Still a guess: ~20 campaigns per year.
8. **Lettermint plan**: Pro gives a custom tracking domain (`t.youvo.org` instead of `t.ltrmnt.com`, better for deliverability and trust).
9. **Ask Lettermint support**: disabling the hosted unsubscribe page for our own preference page (the routes page says "higher plans" and "trusted senders", the knowledge base says support only), live rate limits, whether only the hosted link creates suppressions.
10. **`mail_bounce` log**: should a bounced or suppressed transactional project mail (invite, mediation) write an observable logbook entry, so the manager sees it in "Meine Projekte"?

## Later

Parked by Simon; picked up in follow-ups:

- **Sending domain and warm-up**: broadcasts from a subdomain (e.g. `news.youvo.org`, noreply sender) with SPF, DKIM and DMARC alignment, so campaign problems can't hurt transactional mail from `youvo.org`; first campaigns grow gradually instead of 10k at once.
- **Composition**: message layout, plain text part, legal footer (imprint address), "Manage preferences" link.
- **Alerts** on complaint rate (Gmail/Yahoo threshold 0.3 %) and bounce rate per campaign, as part of the stats.
- **Hard-bounced addresses**: asking the user to update their email.
- **Transactional queue**: Symfony Mailer Queue once a symfony_mailer 2.x release exists (see "Outages and retries").
- The open questions above (topic access, link params, transport, plan, Lettermint support, `mail_bounce` log).

---

## Appendix: Lettermint facts (2026-11-08)

### Documented

**Vocabulary.** No glossary page. `route_type` is `transactional`, `broadcast` or `inbound` and can't be changed after creation; default routes are `outgoing` (transactional) and `broadcast`. Analytics `message_type` = "The type of the route: `transactional` or `broadcast`". "Campaign", "newsletter", "audience" and "subscriber base" appear in prose and tag examples only; "stream", "topic", "consent" and "opt-in" don't appear. "Separate suppression list management" is a documented reason for several routes.

**Structure.** Team > projects > routes (`transactional`, `broadcast`, `inbound`), domains, webhooks (team/project/route scope). Project token (`lm_…`, header `x-lettermint-token`) for sending; team token (`lm_team_…`, Bearer) for the Team API. Projects have `delivery_mode` live/sandbox. Route settings: `track_opens`, `track_clicks`, `disable_hosted_unsubscribe`, `tls`, `redact_email_content`, … Omitted `route` uses the project default.

**Sending.** `POST https://api.lettermint.co/v1/send` and `/send/batch` (≤500 emails, ≤50 recipients per email, 50 MB per request (corrected 2026-12-06), 413 sends nothing). Fields: `from`, `to[]`, `subject`, `html`, `text`, `route`, `cc`, `bcc`, `reply_to`, `headers`, `metadata` (object, not added as headers), `tag` (legacy, one), `tags` (≤20 `{name,value}`, names `[A-Za-z0-9_-]{1,32}`, values `[A-Za-z0-9_-]{1,64}`), `settings` (`track_opens`, `track_clicks`, `tls`), `scheduled_at`, `attachments`. Response 202 `{message_id, status}`. Batch not atomic, `details.accepted` on error.

**Idempotency.** `Idempotency-Key` header or per-item `idempotency_key`, per project, 24 h. Same key + same body → cached response; different body → 409; in progress → 409; first attempt 5xx → 409 for 24 h. Batch conflict → whole batch 409, nothing sent.

**Webhooks.** Envelope `{id, event, timestamp, sandbox, context{scope, team_id, project_id, route_id}, data}`. Headers `X-Lettermint-Signature` (`t=…,v1=…`), `X-Lettermint-Event`, `X-Lettermint-Delivery`, `X-Lettermint-Attempt`. HMAC-SHA256 of `{t}.{raw body}` with the `whsec_…` secret, 300 s tolerance. Retries on timeout/408/429/5xx, 12 attempts over ~14 h, 30 s timeout, circuit breaker, auto-disable after 72 h of failures (lost events). Manual retry of deliveries within 7 days. Events: `message.created`, `sent`, `delivered`, `soft_bounced`, `hard_bounced`, `failed`, `suppressed`, `policy_rejected`, `spam_complaint`, `unsubscribed`, `opened`, `clicked`, `auto_replied`; `suppression.added`, `suppression.removed`; `webhook.test`. `data` carries `message_id`, `recipient`, `metadata`, `tag`, `tags`, accepted custom `headers`. Ordering not documented.

**Tracking.** Per route, overridable per message. Open pixel (`t.ltrmnt.com/o/{token}`) in HTML only. Clicks rewritten to `p{sid}.t.ltrmnt.com/t/c/{destination}/{token}`, 302, tokens expire after 30 days (later clicks redirect but aren't recorded). Not rewritten: mailto/tel/relative/anchors, plain text and unsubscribe links; no per-link opt-out. Click data: `destination_url`, `link_index`, `anchor_text`, `first_click`, device/client, `user_agent`, no IP. No per-link stats documented in dashboard or API. Custom tracking domain: Pro, one per project, subdomain CNAME to `custom.ltrmnt.com`, Let's Encrypt, falls back to the default host if DNS fails. Bot data: `bot.classification` (genuine, image_proxy, privacy_proxy, security_scanner, link_preview_bot, generic_bot, suspicious, unverified_click), `counts_for_metrics`, `counts_for_status`, `machine`. Apple MPP = `privacy_proxy`; a later human click revises the open (same `tracking_event_id`, higher `classification_revision`). Machine events only with "Include machine events".

**Suppressions and unsubscribe.** Broadcast routes add a hosted unsubscribe link automatically. Unsubscribe → route-scoped suppression, reason `unsubscribe`, `applies_to` broadcast on broadcast routes; it is recorded as an `unsubscribed` event but doesn't change the message status. Broadcast routes add `List-Unsubscribe` and `List-Unsubscribe-Post` (one-click, RFC 8058). Disabling the hosted page: "only granted to trusted senders" / "higher plans" (routes page) vs. exceptional cases via support (knowledge base). Hard bounces → team scope, all mail. Spam complaints → route scope, removal via support review. API: `GET/POST/DELETE /suppressions` (reasons `spam_complaint|hard_bounce|unsubscribe|manual`, scopes team/project/route, `applies_to all|broadcast`). Suppressions never expire. `subscription_group` scope exists in the schema but is undocumented and not creatable via API.

**Retention.** Content, recipients, metadata, events: 28 days. Webhook logs: 7 days. Analytics: 90 days (from 2026-11-08). Not configurable.

**Reconciliation and stats.** `GET /messages` (filters incl. tags, status, route, dates; cursor pagination), `GET /messages/{id}/events`. `GET /stats` (totals and daily, ≤90 days, no tag filter). `POST /analytics` (Pro + flag; group by up to 3 dimensions incl. `tag:<name>`; metadata not groupable).

**Team API.** Base `https://api.lettermint.co/v1`, `Authorization: Bearer <team token>`. Abilities per resource, read and write separate ("Write abilities do not automatically grant read abilities"): team, members, roles (write), team tokens, projects, routes, domains, messages, analytics (read), webhooks, suppressions; `*` = full access. Team tokens "need access to all projects"; optional expiry and IP allowlist ("Allowed IP addresses and CIDR ranges", dashboard only; `allowed_ips` in responses). Token value shown once; regenerating only in the dashboard. Routes: `GET/POST /projects/{projectId}/routes`, `GET/PUT/DELETE /routes/{routeId}`; create takes `name`, `route_type`, `slug`, `settings` (`track_opens`, `track_clicks`, `disable_hosted_unsubscribe`, `redact_email_content`, …); update takes `name` and `settings` only; `route_type` immutable; the default and the last route can't be deleted; `outgoing` is reserved. Webhooks: `GET/POST /webhooks`, `GET/PUT/DELETE /webhooks/{id}` (`name`, `url`, `events`, `enabled`, `include_machine_events`, `delivery_mode_filter`, `scope` team/project/route, `project_ids`, `route_ids`); the secret is returned only on create and on `POST /webhooks/{id}/regenerate-secret`; `POST /webhooks/{id}/test`; `GET /webhooks/{id}/deliveries` (filter by status `pending|success|failed|client_error|server_error|timeout`, event type, dates) and `POST …/deliveries/{deliveryId}/retry` (not for deliveries older than 7 days); delete removes all delivery records. Creating a project token returns an `smtp` block (`host`, `ports`, `username`). Limits: 300 reads/min, 60 writes/min, 3–10/min for tests, DNS verification and secret regeneration; 429 with `Retry-After`. Cursor pagination.

**Tags (detail).** Analytics: one `tag:<name>` dimension per query, combinable with project_id, route_id, message_type, sending_domain, provider_family; opens and clicks are not available with a tag; messages without the tag are excluded; 1,000 ranked groups; 60 queries/min, 2 concurrent. Singular `tag` is not a dimension and appears in `tags` as `__lettermint_tag`. SMTP: `X-LM-Tags: a=b, c=d` (≤900 bytes per header, repeatable), `X-LM-Metadata-<key>`. Symfony: `OptionsHeader(['tags' => [...]])`, `MetadataHeader`. Webhooks, routes and suppressions cannot be scoped by tag. No documented cap on distinct values.

**Test addresses on live projects.** `ok`, `softbounce`, `hardbounce`, `spamcomplaint`, `dsn` at `lettermint.dev` or `testing.lettermint.co`; other local parts rejected. Excluded from billing and bounce/complaint rates; normal webhooks within seconds; verified From domain required. No open/click/unsubscribe test addresses on live. Suppression behavior and payload markers undocumented.

**Sandbox.** Project-level, simulated delivery, real webhooks with `sandbox: true`, test addresses (`hardbounce@testing.lettermint.co`, …), 100 recipients/min per team.

**SDKs.** `lettermint/lettermint-php` (PHP 8.2+, Guzzle): sending incl. batch, full Team API, `Webhook` verifier, typed exceptions, no automatic retries. `lettermint/symfony-mailer`: DSN `lettermint+api://TOKEN@default?route=…&track_opens=…`, `OptionsHeader`, `TagHeader`, `MetadataHeader`, `Idempotency-Key` header, `message_id` via `SentMessage`; no webhook verification.

### Inferred or unverified

- One message per recipient is the cleanest correlation for newsletters (not a documented recommendation).
- Live rate limits are not documented.
- `link_index` for duplicate links, and whether `destination_url` keeps query strings byte for byte, are not documented.
- Whether the custom tracking domain also serves the open pixel is not documented.
- Webhook latency after a click is not documented.
- Whether `SentMessage::getMessageId()` is reachable in `YouvoMailerBase::deliver()` with the API transport is unverified (the factory itself can be registered via the `mailer.transport_factory` tag).
- Whether outbound port 587 is open on Uberspace is not checked yet.

### Sources

- https://lettermint.co/docs/introduction
- https://lettermint.co/docs/api-reference/sending/send
- https://lettermint.co/docs/platform/webhooks/introduction
- https://lettermint.co/docs/platform/webhooks/events
- https://lettermint.co/docs/platform/webhooks/signing
- https://lettermint.co/docs/platform/emails/tracking/introduction
- https://lettermint.co/docs/platform/emails/tracking/click-tracking
- https://lettermint.co/docs/platform/emails/tracking/custom-domains
- https://lettermint.co/docs/platform/emails/tracking/open-tracking
- https://lettermint.co/docs/platform/emails/suppressions
- https://lettermint.co/docs/platform/emails/limitations
- https://lettermint.co/docs/platform/emails/data-retention
- https://lettermint.co/docs/platform/emails/tags
- https://lettermint.co/docs/platform/analytics/dimensions
- https://lettermint.co/docs/platform/analytics/metrics
- https://lettermint.co/docs/platform/analytics/query
- https://lettermint.co/docs/platform/analytics/examples
- https://lettermint.co/docs/platform/emails/activity
- https://lettermint.co/docs/guides/send-email-with-smtp
- https://lettermint.co/docs/platform/emails/idempotency
- https://lettermint.co/docs/platform/projects-and-routes/introduction
- https://lettermint.co/docs/platform/projects-and-routes/routes
- https://lettermint.co/docs/platform/projects-and-routes/sandbox-mode
- https://lettermint.co/docs/platform/emails/sending-test-emails
- https://lettermint.co/docs/api-reference/team/message
- https://lettermint.co/docs/api-reference/team/suppression
- https://lettermint.co/docs/api-reference/team/stats
- https://lettermint.co/docs/api-reference/team/analytics
- https://lettermint.co/features/broadcast-emails
- https://lettermint.co/features/transactional-emails
- https://lettermint.co/knowledge-base/product/difference-transactional-broadcast-emails
- https://lettermint.co/knowledge-base/product/why-automatic-unsubscribe-link-broadcast-emails
- https://lettermint.co/knowledge-base/definitions/what-is-list-unsubscribe-header
- https://lettermint.co/docs/api-reference/team
- https://lettermint.co/docs/api-reference/team/webhook
- https://lettermint.co/docs/api-reference/team/project
- https://lettermint.co/docs/platform/teams/api-tokens
- https://lettermint.co/docs/platform/teams/team-api/reference
- https://github.com/lettermint/lettermint-php
- https://github.com/lettermint/lettermint-symfony-mailer
