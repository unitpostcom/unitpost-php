# Changelog

Notable changes to the Unitpost PHP SDK. Changes to the API itself (new
operations, new fields, behavior changes) are in the API changelog:
https://www.unitpost.com/docs/changelog.

To release, move the `Unreleased` items under a `## X.Y.Z` heading in the same
change that bumps the version (docs/sdk/RELEASING.md).

## Unreleased

## 0.14.0

- New: `email->templates->getVersion($id, $version)` reads one version of an email template with its subject and body, before you restore it.
- New: `status` on `email->campaigns->list` and `sms->campaigns->list`: only the campaigns in these states, comma-separated (`scheduled,paused`).
- New: `archived` on `segments->update`, `email->topics->update` and `sms->topics->update`: `false`, sent alone, restores one within 30 days.
- Docs: the README's webhook examples read a batched request (`{ batch_id, events }`, what a new endpoint gets) as well as a single event.

## 0.13.0

- Docs: a workspace has one brand. `brandKits->create($body)` names it while it is empty and is a `403 limit_reached` once it is set up; `brandKits->import($body)` without a `brand_kit_id` is a `409` then.
- Added: the attribution settings read takes `expand: "choices"` for the reporting currencies and the custom events a conversion can count.
- Docs: the revenue report takes `grain` (`day`, `week`, `month`) with `tz` for a `series` of the period, and `top_limit` (1–100) for longer top lists.
- Docs: `integrations->deliveries->list` also filters by `topic`, `contact_id`, `order_id`, `received_after` and `received_before`; each delivery carries `order_id`.
- Added: `Unitpost\webhookEvents($payload)` returns a verified delivery's events as a list, for an endpoint that gets one event per request and for a batched one (`{ batch_id, events }`, created with `batched: true`).
- Added: `contactFields->get($id, ['expand' => 'used_in'])` also returns `used_in`: every template, unsent campaign and automation that reads the field. It needs `templates:read`, `campaigns:read` and `automations:read` besides `contacts:read`.
- Added: `email->deliverability->get(['domain_id' => ...])`: how one sending domain's mail is arriving, with its score, what to do first, each mail provider and how many emails it can safely send today (advice, nothing is refused above it). `email->deliverability->warmup->update($body)` turns the domain's warmup on or off, and `email->deliverability->todos->update($body)` hides one of its to-dos for a while or brings it back. In beta: fields may be added, none is removed without notice.
- Added: `email->deliverability->leaveOut->get()` reads whom your marketing leaves out because of the address (typos, temporary inboxes, a mail provider for a while), and `email->deliverability->leaveOut->update($body)` changes it; `dry_run` only counts. `email->deliverability->providers->get('gmail')` reads one mail provider in detail, and `contacts->keepAddress($id, ['keep' => true])` sends marketing to one contact in spite of what its checks found. `email->deliverability->gmail->update($body)` says a domain was shared with us in Google Postmaster Tools, so its numbers are read. In beta: fields may be added, none is removed without notice.
- Added: `email->campaigns->send($id, ['pace' => ...])` sends one campaign over several days: `['mode' => 'safe']`, `['mode' => 'fixed', 'per_day' => 500]`, or days of your own with `['mode' => 'custom', 'parts' => [...]]`. `email->campaigns->validate($id, ['pace' => ...])` shows the days first, `email->campaigns->listParts($id)` lists the parts with their `stats`, and `email->campaigns->changePace($id, $pace)` changes the ones that still wait (`['mode' => 'all']` sends to everybody who still waits, now).
- Added: `email->campaigns->changeTemplate($id, $body)` gives everybody who still waits for such a campaign, or for a paused one, another template, subject or preview text; `email->campaigns->listTemplates($id)` lists the templates it went out with, and which part used which. `email->campaigns->getFollowUp($id)` says how many people joined the segment since, and `email->campaigns->createFollowUp($id)` makes a sent or canceled campaign's follow-up: a draft that skips everyone it reached.
- Added: `contacts->checkEmail(['email' => ..., 'deep_check' => true])` checks whether an email address is real; `contacts->cancelEmailCheck($id)` stops a contact's check. `contacts->checks` checks many contacts: `create()`, `start()`, `get()`, `list()`, `listAll()`, `cancel()`. Create counts and prices it for free, start runs it and costs money. `contacts->create()` and `contacts->update()` take `deep_check`.
- Fixed: an API key with a line break or a space at its ends, common when it comes from a file or a Windows `.env`, works.
- Fixed: a boolean filter, such as `['email_check_pending' => true]` on `contacts->list`, is sent as `true` or `false`. It was sent as `1` or `0`, which the API refuses.
- Fixed: a `2xx` that is not JSON (a proxy's page, for example) is an error, `invalid_response`. It returned no data and no error, which read as a success.

## 0.12.0

- Added: `sms->campaigns->stats($id)` and `sms->campaigns->listStats($ids)`: an SMS campaign's results, or those of up to 100 campaigns at once: texts sent, delivered and failed, recipients skipped, texts held by quiet hours, tracked-link taps, segments billed, the delivery and click rates, and revenue.
- Added: `attribution->list($params)` / `attribution->listAll($params)` and `attribution->get($id)`: the orders behind every revenue figure, each with the message credited with it (`GET /attributions`).
- Added: `integrations->connections->create($body, $idempotencyKey)`: a retry returns the first connection instead of making a second. A key is minted when you pass none.

## 0.11.0

- Removed: `apiKeys->create()` and `apiKeys->delete()`. Creating and revoking keys needs a signed-in dashboard session, so with an API key these calls were always refused; do it in the dashboard (API Keys). Listing keys and reading a key's usage stay.
- Added: `UnitpostError::$retryAfterSeconds` (`?int`) on API errors: the server's `Retry-After` in whole seconds (429/503), so you can schedule the next try after the SDK's retries run out. `null` when the response sent none.

## 0.10.0

- Fixed: `var_dump`, `print_r`, `var_export` and Laravel's `dd()`/`dump()` of a client no longer show the API key, and the constructors' options are marked `#[\SensitiveParameter]` so a stack trace leaves them out.
- Changed: the API key is no longer a property of the client, so a cloned or unserialized client (`clone $client`, a client kept on a queued job) has no key and fails on its first request. Make the client where it runs, for example from the container, instead of copying it.
- Added: connected stores: `$client->integrations->connections` (`list`, `listAll`, `create`, `get`, `update`, `delete`, `setSigningKey`, `setCredentials`, `test`, `listWebhooks`, `syncWebhooks`, `deleteData`, `restoreData`, `getCatalog`, `syncCatalog`, `reconcile`, `releaseHold`), `$client->integrations->deliveries` (`list`, `listAll`, `get`, `replay`, `replayAll`), `$client->integrations->imports` (`list`, `listAll`, `create`, `get`, `start`, `cancel`), `$client->attribution->settings` (`get`, `update`) and `$client->attribution->report->get`.
- Added: contact tags. `$client->contactTags` (`list`, `listAll`, `create`, `get`, `update`, `delete`); one contact's tags with `$client->contacts->listTags` and `$client->contacts->updateTags` (`add`, `remove`); `$client->contacts->setTags` adds and removes tags on up to 1,000 contacts by id or email, or on a whole segment, as a job. The contacts list takes a `tag` filter, and creating a contact takes `tags`.
- Added: `external_id`, your own id for a person, on contact create and update, and as a filter on the contacts list.
- Added: shopping data from connected stores. `$client->contacts->listOrders` lists a contact's orders; `expand: "commerce"` on the contacts list and on a contact's read adds their shopping totals. `$client->products->search` and `$client->collections->search` find the ids a segment's purchase rule names.
- Added: `$client->segments->listStarters` lists ready-made segments. Segment filters take new condition kinds: tag, purchase, shopping totals, engagement, most engaged, member of another segment, reachable, event counts and sums, and consent.
- Added: `$client->events->emitBatch` records up to 500 events in one call (one item's problem refuses only that item). An event takes `value` and `currency`, so it can count as revenue.
- Added: `$client->sms->readiness` says whether the workspace can text a country now, and what is missing. An SMS send and SMS campaigns take `brand_id` and `click_tracking`; email and SMS campaigns and domain updates take `link_tagging`. Webhooks can receive `sms.clicked`.

## 0.9.0

- Added: `$client->contacts->bulkDelete([...])` deletes up to 1,000 contacts in one call (`contact_ids` or `emails`), and `$client->suppressions->bulkDelete([...])` removes up to 100 suppressions (`suppression_ids` or `emails`). Each answers `deleted`, `not_found` and `failed`; one that isn't there is not an error, so a retry after a timeout is safe. See the API changelog for 2026-12-11.
- Added: import a CSV file. `$client->contacts->createImportUpload([...])` answers the import with `upload` (where to POST the file, up to 256 MB), `startImport($id)` queues it once the file is uploaded, and `refreshImportUpload($id)` gives a new `upload` while it still waits for its file. An import has a `phase` while it runs. See the API changelog for 2026-12-09.
- Added: an SMS number carries `transactional_only` (a Sender ID marketing never goes out over), and `sms_blocked` is a new SMS failure code. See the API changelog for 2026-12-10 and 2026-12-11.
- Added: `contacts->listImports(['status' => ...])` lists only the imports in the given statuses (`pending`, `processing`, `completed`, `failed`, `canceled`, comma-separated; `pending,processing` is the ones still running). A contact import (JSON body or CSV upload) takes `custom_field_types` (`{ "score": "number" }`): each new key is created as a field of that type before any row is written, so values are stored typed.
- Changed: webhook verification reads the version before the comma in each `svix-signature` entry and checks only `v1` (HMAC-SHA256) entries; an entry with any other version is skipped. Before, the version was ignored, so the `v1` HMAC under another version label verified. Unitpost signs with `v1` only, so deliveries verify as before, and a signature scheme added later can be sent next to `v1` without breaking this SDK.

## 0.8.0

- `$client->contacts->list(['email' => ...])` and `listAll()`: the contact with exactly that address (case-insensitive), or an empty list. A value that isn't a whole address is a `422`.
- `GET /contacts` now refuses a filter value it can't apply (a `422` naming the parameter, a `404` for a segment that isn't in the workspace) instead of dropping it, so a bad filter raises an error rather than listing every contact: see the API changelog for 2026-12-03.
- `GET /email`, `GET /email/stats`, `GET /sms`, `GET /suppressions` and the webhook delivery logs refuse a filter value they can't apply the same way (a `422` naming the parameter; a `404` for a campaign, batch, contact, domain or organization workspace that isn't there) instead of dropping it, and `GET /email/stats` refuses a period that doesn't add up: see the API changelog for 2026-12-03.
- A `q` that is a whole email address or a whole E.164 number now matches that one exactly on `GET /contacts`, `POST /contacts/export`, `GET /email`, `GET /email/threads`, `GET /suppressions`, `GET /sms` and an SMS campaign's recipients, and the response's `Unitpost-Warning` header says so. To match part of an address or number, as before, search a fragment: the domain (`@acme.com`) or the part before the `@`, or fewer digits without the `+`.
- Every list answers an id filter that isn't in the workspace with a `404` (`GET /sms`, the email and SMS campaign lists, `GET /email/senders`, `GET /email/received`, `GET /logs` and an automation's runs), and a malformed or blank id filter with a `422` on every list (`GET /activity` included), so it raises an error instead of returning an empty list or every row: see the API changelog for 2026-12-03.

## 0.7.0

- `automations` (new): create, read, update, delete, validate,
  simulate, publish, pause, resume, unpublish, archive and unarchive automations (`atm_` ids),
  and list, read, enroll, preview, cancel, skip a wait of and retry their
  runs (`run_` ids). `listRuns($id, $params)` pages by run id (`after` /
  `before`) and `listAllRuns($id, $params)` iterates them. `stats($id,
  $params)` counts an automation's runs by status and per block over a
  window (`days`), and `listRunsForContact($contactIdOrEmail)` lists one
  contact's runs across every automation. `create($body,
  $idempotencyKey)` and `publish($id, $body, $idempotencyKey)` mint an
  Idempotency-Key when you pass none; `enroll($id, $body, $idempotencyKey)`
  fills the body's `idempotency_key` the same way (the body's own key wins).
  A boolean `archived` on `list` / `listAll`, and `backfill` on
  `publishPreview`, is sent as `true` / `false`.
- `cancelRunsForContact($contactIdOrEmail, $body)` stops one contact's live runs in every automation, or only
  in `automation_ids` (needs `automations:write`).
- `events` (new): `emit($body, $idempotencyKey)` records a custom event for
  a contact (it fills the body's `idempotency_key` like `enroll`) and
  `listDefinitions()` lists the event names and payload keys this workspace
  has sent.
- `delete` removes an automation for good. To keep one restorable, call
  `archive` instead (`POST /automations/{id}/archive`) and `unarchive` to
  bring it back.
- `UnitpostError::$docUrl`: the API's `error.doc_url`, a link to the guide that explains the error and how to fix it (for example the rate-limits guide on a `429`). A `429` sending cap also says which cap in `details[i]['code']`: `daily_quota_exceeded`, `monthly_quota_exceeded`, `risk_throttled`, and others.
- A `429` sending cap (`quota_exceeded`, which is also the account review's daily cap with `details[].code` `risk_throttled`, or `overage_cap_exceeded`) is returned at once instead of retried: it clears in hours, so a retry only repeated the answer after a wait. A request-rate `429` still retries.

## 0.6.0

- Set one custom field on many contacts: `contacts->setField($body, $idempotencyKey)` (`key`, `value`, (exactly one of `contact_ids` or `emails`, up to 1,000, or `segment_id`; `only_empty` keeps the values contacts already have). It answers the job (202); follow it with `jobs->get($id)`. The SDK mints an idempotency key when you pass none, so a retry answers the same job. Needs `contacts:write` (a segment also `segments:read`).
- `segments->addMember` also takes a list (`['contact_ids' => [...]]` or `['emails' => [...]]`, up to 1,000), which answers each listed contact's membership and `added`.

## 0.5.0

- `Unitpost\OrganizationClient` gains `sharedPlan`: `get`, `listWorkspaces`, `addWorkspace`, `updateWorkspace`, `removeWorkspace` (the organization's shared plan; adding and removing take an optional idempotency key, or the SDK mints one). Reads need `organizations:read`; the three writes need `organizations:billing`. Buying, upgrading or ending the shared plan stays in the dashboard.
- SMS tags: `'tags' => [['name' => …, 'value' => …]]` in `sms->send`'s body (up to 10) and the `tag` filter on `sms->list` / `sms->listAll` (`tag` is `name:value`; several comma-separated must all match; received texts have none). The generated `Sms` model carries `tags` (`SmsTagsItem`).
- `Unitpost\OrganizationClient` iterators: `webhooks->listAll`, `webhooks->listAllDeliveries($webhookId)` and `usage->listAll` (pages by `workspace_id`). The delivery log needs `organizations:write`.
- `$spendCaps` (new, ADR-0172): the workspace's monthly spend caps. `get` reads the SMS-purchase cap, its `max_cents` and what it counted this UTC month; `update` sets or clears it and needs `spend_caps:write`, which no key preset includes. A workspace its organization pays for answers `403 billed_by_organization`.
- `Unitpost\OrganizationClient` (ADR-0171): a second client for an organization key (`ok_live_…`), built from `apiKey` and `organizationId` (`UNITPOST_ORG_KEY` and `UNITPOST_ORGANIZATION_ID` when left out; a missing one throws `OrganizationConfigException`). Resources: `workspaces` (`list`, `listAll`, `create`, `get`, `update`, `close`, `restore`), `workspaceKeys->create`, `webhooks` (CRUD, `rotateSecret`, `test`, `listDeliveries`, `replayDelivery`, `flush`, `verify`), `usage->list` and `planQuotes` (`create`, `get`, `confirm`). `workspaces->create` and `planQuotes->confirm` carry an Idempotency-Key (yours, or one the SDK mints). The workspace `Client` is unchanged and never calls an organization route.
- `sms->addContact($id)`, `sms->listJoinKeywords($numberId)`, `sms->addJoinKeyword($numberId, $body)`, `sms->removeJoinKeyword($numberId, $keywordId)`: add a texter as a contact and manage text-to-join keywords.
- `SmsFailureCode` gains `sms_not_in_plan`: SMS wasn't on the plan when a text was due (the paid plan ended after its grace, or the plan is 100% discounted). Not charged.
- SMS numbers and registrations, start to finish (ADR-0160, 2026-11-12):
  `sms->getNumber($id)`, `sms->releaseNumber($id, ['force' => true],
  $idempotencyKey)` (permanent), `sms->registrations->get($id)`,
  `->remove($id)` (a 10DLC setup with no number) and `->replace($id)` (an
  approved brand registration).
- Files and SMS onboarding by API (ADR-0159, 2026-11-12):
  - `files` (new): `list(['purpose' => ...])`, `create($body,
    $idempotencyKey)`, `get($id)`, `delete($id)`. A file (`file_` id) is
    bytes handed to the API for one `purpose` (`sms_opt_in_evidence`,
    `sms_document`, `image`) from a `url`, base64 `data`, or an upload
    session, used by `file_id` and expiring after 24 hours.
  - `sms`: a brand's documents (`listBrandDocuments($brandId)`,
    `addBrandDocument($brandId, $body, $idempotencyKey)`,
    `getBrandDocument`, `removeBrandDocument`, and `brandDocumentUrl`, a
    5-minute signed link), and `resubmitNumber($numberId, $body,
    $idempotencyKey)` for a toll-free verification carriers sent back.
  - `sms->registrations`: `resubmit($id, $body, $idempotencyKey)` for a 10DLC
    campaign carriers sent back, and `requestNumber($id, [],
    $idempotencyKey)` to retry a failed number whose fee is committed.
  - Every new write mints an Idempotency-Key when you don't pass one.
- The `UnitpostError::$details` shape declares the optional `code`, a
  machine-readable reason for the entry, such as the SMS skip word on `to`
  (`out_of_reach`).
- The SMS list takes `sender_id`, a number's `snum_…` id: that number's
  texts, both directions. A value it can't apply is ignored and named in the
  `Unitpost-Warning` response header; `Unitpost-Strict: true` refuses it.
- `sms->quotes` (new): `create($body)`, `get($id)` and `confirm($id,
  ['confirm_token' => ...], $idempotencyKey)` buy SMS carrier resources
  (`squote_` ids): register a 10DLC brand, vet it, register a campaign, order
  a number. `confirm` mints an Idempotency-Key when you don't pass one, so a
  retry can't buy twice. `create` prices the order and binds what it buys (the
  brand's and program's content, the price) and returns `due_now_cents`,
  `monthly_cents`, `line_items` and a single-use `confirm_token` (`sqct_`),
  only in that response; a quote lasts 10 minutes and charges nothing. The
  confirm places the order at that price, or answers `409` when the price or
  content changed. It needs `sms:purchase`, which no key preset includes, and
  the workspace owner's monthly cap for SMS purchases by API (no cap set
  refuses it). Show the person the price and get their yes before confirming.
- `logs->list($params)` (new `logs` resource): the workspace's API request
  log, newest first and cursor-paginated (`rlog_` ids). Each row is one call:
  `method`, `path`, `status`, `duration_ms`, `api_key_id` and its
  `request_id` (the `x-request-id`), never the caller's IP or a body; rows are
  kept 30 days. Filters: `status` (a code or `2xx`…`5xx`), `api_key_id`,
  `method`, `path_prefix`, `request_id`, `created_after`, `created_before`. It
  needs `apikeys:read`, which no key preset includes.
- Opt many contacts out of a topic at once: `email->topics->optOut($id,
  $body, $idempotencyKey)` and `sms->topics->optOut(...)` (exactly one of
  `contact_ids` or `emails`, up to 1,000, or `segment_id`). They answer the
  job (202); follow it with `jobs->get($id)`. The SDK mints an idempotency
  key when you pass none, so a retry answers the same job. There is no bulk
  opt-in. Needs `topics:write` (a segment also `segments:read`).
- `sms->registrations->list($params)`, `sms->testDestinations->list($params)`,
  `sms->consentSetups->list($params)`, `sms->billing->listResources($params)`
  and `sms->messagingPrograms->list($params)` take `limit`, `after` and
  `before`: the five lists are cursor-paginated, newest first.
- New response fields are optional in the models (the API always sends
  them): they come last in the `SmsBrand` constructor and default to `null`,
  so a positional call written against 0.4.0 still works.
- The activity log, an API key's usage, several topic preferences at once and
  list search. `workspace->listActivity($params)` and `listAllActivity`: the
  workspace's activity log, newest first (cursor-paginated on `act_` ids):
  what changed, when, who (`actor.name`) and, for a change over the API, MCP
  or Ask Unit, how (`actor.via`, with the API key). Narrow it with `subject`
  (and `subject_id`), `contact_id`, `campaign_id`, `q` and `channel` `'email'`
  (an unknown key is a `422`). It needs `activity:read`.
  `apiKeys->usage($id)`: a key's requests in the last 24 hours
  (`requests_24h`, `client_errors_24h`, `server_errors_24h`,
  `rate_limited_24h`) and `last_used_at`. `apiKeys->list()` now also works
  with an API key or an MCP sign-in (it was dashboard-session only); with one,
  `list` and `usage` need `apikeys:read`. Creating and revoking keys stay in
  the dashboard. No key preset includes `activity:read` or `apikeys:read`.
  `email->topics->updateTopics($contactId, ['topics' => [['topic_id' => ...,
  'subscribed' => ...]]])` (`PATCH /contacts/{id}/topics`, up to 50) changes
  several of a contact's preferences at once, leaves the others as they are,
  and answers the list (`object` `list`, `data`); `setTopic` is unchanged.
  `email->list($params)` and `listAll` take `q` (an exact recipient, or part
  of the subject or the sender), `source` (`api`, `smtp`, `test`, `batch`,
  `campaign` or `reply`) and `outcome` (`delivered`, `opened`, `clicked`,
  `unsubscribed`, `bounced`, `complained`, `failed` or `pending`; with
  `campaign_id`, who opened or clicked it). `sms->list($params)` and `listAll`
  take `q` (the message text, or 3 or more digits of either number) and `type`
  (`transactional` or `marketing`). A `q`, `source`, `outcome` or `type` value
  the API can't apply is ignored and named in the `Unitpost-Warning` response
  header; `Unitpost-Strict: true` refuses it.
- List filters and a stats period. `suppressions->list($params)` and `listAll`
  take `q` (part of the address), `reason`, `created_after` and
  `created_before` (`scope` stays, deprecated).
  `webhooks->listDeliveries($id, $params)` and `listAllDeliveries` take
  `status` (comma-separated, e.g. `'failed,exhausted'`) and `event_type`.
  `email->stats($params)` keeps `days` and takes a period instead: `from` /
  `to`, with `grain` (`5m`, `1h` or `1d`) and `tz` for `series`, the send
  volume per bucket, and `domain_id` for one sending domain. These lists
  ignored the filters before, so a value the API can't apply is ignored and
  named in the `Unitpost-Warning` response header; `Unitpost-Strict: true`
  refuses it. Responses: `webhooks->get()` adds `backlog` (`queued`, `failed`:
  what a flush would send); `email->stats()` adds the permanent and transient
  bounces, `suppressed`, `unsubscribed`, `rates.unsubscribe`, `domain_id`,
  `from`, `to` and `series`; topics add `subscriber_count` and
  `unsubscribed_count`; `usage->get()` adds the plan's `limits` and
  `features`.
- Who is calling, an email's events, a received email's original and
  template rendering. `workspace->whoami()`: the workspace, the credential
  (an API key or an OAuth sign-in, never its secret), its `capabilities` and
  the workspace's rate limit; any valid credential may call it, so call it
  first to see what a key may do.
  `email->listEvents($id, ['limit' => ..., 'after' => ..., 'before' => ...])`:
  one email's delivery events, oldest first, with each event's detail under
  the webhook's names (cursor-paginated on `emev_` ids; no `listAll`).
  `email->receivedRaw($id)`: a signed URL (about 5 minutes) to a received
  message's original `.eml`, the way to read a body over 256 KB; a copy of
  your own send is a `403`.
  `email->templates->render($id, ['variables' => ..., 'subject' => ..., 'contact_id' => ...])`:
  the subject, HTML and text a send would carry, and its
  `missing_variables`; it sends and stores nothing, so it takes no
  idempotency key, and the body is optional. `listEvents` and `receivedRaw`
  need `emails:read`; `render` needs `templates:read`.
- SMS brands and registrations. On `sms`:
  `createBrand([...], $idempotencyKey)`, `getBrand($id)` and
  `updateBrand($id, [...])` (send `['archived' => ...]` alone to archive or
  restore). A new resource on `sms`: `sms->registrations->list()`, which is
  cursor-paginated (no `listAll`). Creating a brand is free and makes no
  carrier call; its tax id is write-only (read back as
  `tax_id_on_file`), and a locked brand refuses carrier-field edits with
  `409 brand_locked`. The reads need `sms:read`; the brand writes need
  `sms:manage`. Registering a brand with carriers (a paid step), ordering
  numbers and a brand's documents stay in the dashboard.
- SMS setup. On `sms->templates`: `usage($id)` and
  `testSend($id, ['to' => ..., 'variables' => ..., 'sender_id' => ...], $idempotencyKey)`.
  Four new resources on `sms`:
  `sms->messagingPrograms->list(['archived' => true])`,
  `create([...], $idempotencyKey)`, `get($id)`, `update($id, [...])`,
  `delete($id)` (it archives) and `duplicate($id, $idempotencyKey)`;
  `sms->testDestinations->list()` and `delete($id)`;
  `sms->consentSetups->list()`; and `sms->billing->listResources()`. These
  four lists are cursor-paginated (no `listAll`). A boolean
  `archived` is sent as `true` / `false`. A test text goes only to the
  simulator or a verified test number, and is billed like any text. The reads
  need `sms:read` (`usage` needs `templates:read`); the test send needs
  `sms:send`; the program writes and removing a test number need
  `sms:manage` (FULL keys have it, SENDING keys don't). Ordering numbers,
  sender registrations and payments stay in the dashboard.
- Brand Kit writes and imports on `brandKits`:
  `brandKits->create(['name' => ..., 'make_default' => ...])`,
  `brandKits->update($id, [...])`, `brandKits->delete($id)`,
  `brandKits->reset($id)`, `brandKits->setDefault($id)` and
  `brandKits->addGraphic($id, ['url' => ..., 'role' => ..., 'label' => ...])`;
  `brandKits->import([...])`,
  `brandKits->getImport($id)`, `brandKits->acceptImport($id, [...])` (the body
  is optional) and `brandKits->cancelImport($id)`. An import builds a profile
  from a website (`url`) or the brand's own words (`text`) in the background
  (`202`; follow it with `getImport`). By default it is applied when it lands;
  with `'review' => true` it stops at a proposal for `acceptImport`. Deleting
  the last profile is a `409` (reset it instead). `addGraphic` brings an image
  from a public https URL into the image library and pins it. The writes, and
  starting, accepting or canceling an import, need the `branding:write`
  capability, which no key preset grants: tick it on the key. The reads stay
  `templates:read`.
- Three new resources. Image library:
  `libraryImages->list(['limit' => ..., 'after' => ..., 'before' => ...])`,
  `libraryImages->listAll()`,
  `libraryImages->create([...], $idempotencyKey)`,
  `libraryImages->get($id)`, `libraryImages->update($id, ['alt' => ...])`
  and `libraryImages->delete($id, $force)`. Branding: `branding->get()`,
  `branding->update([...])`, `branding->setLogo([...])` and
  `branding->removeLogo()`. Workspace:
  `workspace->update(['name' => ...])`, `workspace->setImage([...])` and
  `workspace->removeImage()`. The library holds the images a template
  embeds: an image's `path` (`/img/…`) goes in a template's `<Image src>`.
  `create` uploads from a public https `url` or base64 `data` (PNG, JPEG,
  GIF or WebP, up to 5 MB) and takes an `$idempotencyKey`, minted when you
  don't pass one, so a retried upload stores one image. Deleting an image
  that a template, a campaign or sent mail uses is a `409` `resource_in_use`
  unless you pass `$force = true` (sent as `?force=true`). `branding` is the
  look of marketing emails' footer and the hosted unsubscribe page, as
  Settings → Brand shows it (`null` restores a default). `workspace` renames
  the workspace and sets its image. `removeLogo` and `removeImage` answer the
  updated object. The branding writes and every `workspace` call need the
  `branding:write` capability, which no key preset grants: tick it on the
  key.
- Jobs: `jobs->list(['status' => ..., 'kind' => ..., 'limit' => ..., 'after' => ..., 'before' => ...])`,
  `jobs->cancel($id)`, `jobs->retry($id)` and `jobs->download($id)`.
  Contacts: `contacts->export(['q' => ..., 'status' => ..., 'segment_id' => ...])`
  (the filters of `contacts->list`). Segments: `segments->preview($id)`,
  `segments->previewFilter(['filter' => ...])`, `segments->allContacts()` and
  `segments->updateMember($id, $contact, ['subscribed' => ...])`.
  `export` starts a background job that writes a CSV of every contact, or
  of the ones the filters match (one export at a time: another while it runs
  is a `409`); follow it with `jobs->get`, then `jobs->download` gives a signed URL to
  the file that expires in 5 minutes. `jobs->list` lists your background jobs;
  `cancel` stops a queued or running one, and `retry` resumes a `FAILED`
  one from where it stopped. `preview` and `previewFilter`
  count who a saved segment or an unsaved filter reaches and how many of them
  a campaign would mail; nothing is saved. `allContacts` returns the
  managed "All subscribed contacts" segment, made the first time you ask.
  `updateMember` opts a member out of a static segment's sends, or back
  in, without removing it. None of these takes an idempotency key.
- Webhooks: `webhooks->replayDelivery($id, $deliveryId)` and
  `webhooks->flush($id, ['include_failed' => ...])`. Email:
  `email->retry($id, $idempotencyKey)` and
  `email->listBatches(['limit' => ..., 'after' => ..., 'before' => ...])`.
  Domains: sender addresses with
  `email->domains->listSenders(['domain_id' => ..., 'limit' => ..., 'after' => ..., 'before' => ...])`,
  `createSender(['address' => ..., 'display_name' => ...])`, `getSender($id)`,
  `updateSender($id, ['display_name' => ...])` and `deleteSender($id)`.
  `replayDelivery` delivers one event again with the same event id, and `flush`
  delivers the deliveries held while a webhook was suspended (with
  `include_failed`, also the ones that failed for good); both need the
  webhook enabled (`409` otherwise). `retry` sends a failed email again on
  the same id (an email that can't be retried is a `409` saying why); it
  sends real email, so it takes an idempotency key and generates one when you
  don't pass it. `listBatches` lists your batch sends with the same
  rollup as `getBatch`. A
  sender is a saved From address on one of your domains; saving a mailbox
  that is already saved there is a `409`.
- Email templates:
  `email->templates->duplicate($id, ['name' => ...], $idempotencyKey)`,
  `email->templates->fromLibrary(['slug' => ..., 'name' => ...], $idempotencyKey)`,
  `email->templates->usage($id)`,
  `email->templates->listVersions($id, ['limit' => ..., 'after' => ...])` and
  `email->templates->restoreVersion($id, $version)`.
  `duplicate` copies a template into a new draft, and `fromLibrary` adds a
  gallery email as a draft Design template (the ones marked for paid plans are
  `403 limit_reached` on the free plan); both take an idempotency key and
  generate one when you don't pass it. `usage` says what uses a template and
  whether an edit would be accepted now. `listVersions` pages by version
  number: pass the last row's `version` as `after`. `restoreVersion` puts a
  version back and is refused with `409` while a live campaign renders the
  template.
- Inbox conversations: a new `email->threads` resource with
  `list(['q' => ..., 'limit' => ..., 'after' => ...])`,
  `get($id)`, `delete($id)` and
  `reply($id, $body, $idempotencyKey)`. A conversation is a received message
  plus the replies and forwards sent from it, as Emails → Received shows them.
  `list` pages with `next_cursor` (pass it as `after`; it is not a row id);
  `delete` erases the received messages for good. `reply` replies, replies all or forwards one received
  message and sends real email, so it takes an idempotency key and generates
  one when you don't pass it.
- Email campaigns: `email->campaigns->stats($id)`,
  `email->campaigns->listStats($ids)`,
  `email->campaigns->listRecipients($id, ['status' => ..., 'limit' => ..., 'after' => ...])`,
  `email->campaigns->listAffected($id)`,
  `email->campaigns->removeAffected($id)` and
  `email->campaigns->requestReview($id)`. SMS campaigns:
  `sms->campaigns->listRecipients($id, ['limit' => ..., 'after' => ..., 'before' => ..., 'q' => ...])`.
  `stats` reads a campaign's results: delivered, unique opens and clicks,
  unsubscribes, bounces, complaints and their rates. `listStats` reads them
  for up to 100 campaigns at once. On an email campaign, `listRecipients`
  lists who a send now would reach and why any other member would be left out;
  pass the page's `next_cursor` as `after` for the next page. After an
  automatic quality pause, `listAffected` lists the hard-bounced and
  complained addresses, `removeAffected` takes them out of the campaign's
  static segment, and `requestReview` asks for the review a repeat pause needs
  before `resume`. Both are safe to repeat: a second call removes no one and
  notifies no one. On an SMS campaign, `listRecipients` lists how each
  recipient fared, with `skipped_by_reason` counts for the whole campaign.
- Contacts: `contacts->addresses($idOrEmail)`,
  `contacts->activity($idOrEmail, ['limit' => ...])`,
  `contacts->listSegments($idOrEmail)` and `contacts->retryImport($id)`. SMS:
  `sms->requestSmsOptIn($contactId, ['phone' => ...], $idempotencyKey)`.
  `requestSmsOptIn` texts the contact a request to reply
  YES to confirm marketing texts. It sends a real text, so it sends the
  idempotency key you pass, or one it makes up, and a retry returns the same
  text instead of sending another.
- Contacts carry `phone`, their SMS number in E.164, on create, update and
  read. `null` on update removes the number only with the `Unitpost-Strict: true` header; without it the number is kept and the response warns. Setting it records no SMS
  consent: record that with `sms->recordSmsConsent`.
- `contacts->list` / `contacts->listAll` take `q`, `status` (`subscribed` |
  `unsubscribed`), `phone` (`has` | `none`), `segment_id` and
  `segment_subscription` (`subscribed` | `opted_out`) in `$params`;
  `email->list` / `email->listAll` take `to` and `contact_id`.
- Email and SMS campaigns: `unschedule($id)` and `duplicate($id, ['name' => ...], $idempotencyKey)`. Unschedule moves a scheduled campaign
  back to a draft; duplicate copies a campaign into a new draft. Duplicate
  sends the idempotency key you pass, or one it makes up, so a retry returns
  the same copy instead of making a second one.
- The campaign update model takes `name`, `subject`, `from`, `preview_text`,
  `template_id` and `segment_id`: the API now edits these on a draft.
- The email campaign and segment lists take the optional `archived` query
  parameter (`archived=true` lists archived rows).
- The API now answers `422` for a misnamed send time (`send_at`,
  `scheduledAt` on SMS, …) on sends and campaign writes, instead of sending at
  once or dropping it. Use `scheduled_at`.
- Campaign create's `403` now says which refusal it is: `limit_reached` for
  the plan's contact limit, `domain_not_found` / `domain_blocked` /
  `domain_not_verified` for the sender (it was always `domain_not_verified`).
  Read `error.code` to tell them apart.
- Domains: the update model takes `capabilities` (`{ receiving: "enabled" |
  "disabled" }` turns receiving on or off), and domain reads carry
  `capabilities` and a `receiving` object (status, the MX record to publish,
  the last checks).

## 0.4.0

The release this changelog starts from. Earlier changes are in the git history
(tags `sdk-php-v*`).
