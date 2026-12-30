# unitpost (PHP)

Official Unitpost SDK for PHP. Send email, manage contacts, segments, campaigns, templates, domains, webhooks, and suppressions.

```bash
composer require unitpost/unitpost
```

```php
use Unitpost\Client;

$unitpost = new Client(); // reads UNITPOST_API_KEY
$result = $unitpost->email->send([
    'from' => 'Acme <team@acme.com>',
    'to' => 'user@example.com',
    'subject' => 'Hello',
    'html' => '<p>Hi</p>',
]);
if ($result->error) {
    fwrite(STDERR, $result->error->code . ': ' . $result->error->message . "\n");
}
```

`$unitpost->sms` is the SMS channel (send, get, list, brands, numbers, contact SMS consent). Available on paid plans: on the free plan `send` returns a `403` with code `limit_reached`, while the reads keep working.

`$unitpost->contactTags` manages contact tags (`list`, `listAll`, `create`, `get`, `update`, `delete`); `$unitpost->contacts` reads and changes one contact's tags (`listTags`, `updateTags`), adds and removes tags on up to 1,000 contacts or a whole segment (`setTags`, a background job), and lists a contact's orders from connected stores (`listOrders`). `$unitpost->products` and `$unitpost->collections` search the stores' catalog (`search`). `$unitpost->segments` lists ready-made segments (`listStarters`); `$unitpost->events` records up to 500 events in one call (`emitBatch`); `$unitpost->sms` says whether the workspace can text a country now (`readiness`). Connected stores and revenue attribution: `$unitpost->integrations` (`connections`, `deliveries`, `imports`) and `$unitpost->attribution` (`settings`, `report`, and `list`, `listAll`, `get` for the orders behind the figures).

`$unitpost->contacts->checkEmail()` tells whether an email address is real (UnitGuard), and `$unitpost->contacts->checks` checks many contacts (`create`, `start`, `get`, `list`, `listAll`, `cancel`): creating a check counts and prices it for free, starting it costs money.

`$unitpost->email->campaigns->send` sends a campaign over several days when its body has `pace`, `$unitpost->email->campaigns->listParts` reads the parts with their results, and `$unitpost->email->campaigns->changePace` changes the ones that wait. `$unitpost->email->campaigns->changeTemplate` gives the people who still wait another template, and `$unitpost->email->campaigns->createFollowUp` makes a follow-up for people who joined after the campaign.

`$unitpost->email->deliverability->get` reads how one sending domain's mail is arriving: its score, what to do first, each mail provider and how many emails it can safely send today (advice, nothing is refused above it). `$unitpost->email->deliverability->warmup->update` turns its warmup on or off, and `$unitpost->email->deliverability->todos->update` hides one of its to-dos for a while or brings it back. `$unitpost->email->deliverability->leaveOut->update` chooses whom your marketing leaves out because of the address, and `$unitpost->email->deliverability->providers->get` reads one mail provider in detail. `$unitpost->email->deliverability->gmail->update` connects Google's own numbers for a domain. All of them are in beta: fields may be added, none is removed without notice.

## Organization keys

A platform that gives each of its customers a Unitpost workspace uses an organization key (`ok_live_…`, made by an Owner or Admin in the dashboard under Organization → API) with the second client. It reads `UNITPOST_ORG_KEY` and `UNITPOST_ORGANIZATION_ID` (`org_…`) when you don't pass them; the key is never read from `UNITPOST_API_KEY`. A missing one throws `Unitpost\OrganizationConfigException` (an `InvalidArgumentException`; `$e->errorCode` is `missing_api_key` or `missing_organization_id`).

```php
use Unitpost\Client;
use Unitpost\OrganizationClient;

$org = new OrganizationClient(); // or new OrganizationClient(['apiKey' => 'ok_live_…', 'organizationId' => 'org_…'])
$ws = $org->workspaces->create(['name' => 'Acme', 'external_id' => 'cust_42']); // mints an Idempotency-Key unless you pass one

// To work inside that workspace, mint its key and make a workspace client.
$key = $org->workspaceKeys->create($ws->data['id'], ['name' => 'backend']);
$acme = new Client(['apiKey' => $key->data['key']]); // the secret is in this answer only
```

| Accessor | Methods |
| --- | --- |
| `$org->workspaces` | `list`, `listAll`, `create`, `get`, `update`, `close`, `restore` |
| `$org->workspaceKeys` | `create($workspaceId, $body)` |
| `$org->webhooks` | `list`, `listAll`, `create`, `get`, `update`, `delete`, `rotateSecret`, `test`, `listDeliveries` (needs `organizations:write`), `listAllDeliveries`, `replayDelivery`, `flush`, `verify` |
| `$org->usage` | `list`, `listAll` |
| `$org->planQuotes` | `create`, `get`, `confirm` (mints an Idempotency-Key unless you pass one) |
| `$org->sharedPlan` | The organization's shared plan: `get`, `listWorkspaces`, `addWorkspace`, `updateWorkspace` (its cap), `removeWorkspace` (adding and removing mint an Idempotency-Key unless you pass one) |

The workspace `Client` has none of these and never calls an `/organizations/` route; the organization client calls no workspace route. Same transport, retries and errors as `Client`.

`$unitpost->automations` is automations (`atm_` ids) and their runs (`run_` ids): `list`, `listAll`, `create` (from a graph or a `blueprint`; takes an idempotency key), `get`, `update`, `delete`, `blueprints`, `catalog`, `validate`, `simulate` (a dry run, nothing sent), `publishPreview`, `publish` (takes an idempotency key), `pause`, `resume`, `unpublish`, `archive` (runs in progress canceled, deleted at `delete_after` unless unarchived), `unarchive`, `stats`; runs: `listRuns`, `listAllRuns`, `listRunsForContact`, `getRun`, `enroll` (takes an idempotency key), `previewEnrollment`, `cancelRun`, `cancelRuns`, `cancelRunsForContact`, `skipWait`, `retryRun`, `retryFailedRuns`. Writes that can send need `automations:publish`. `$unitpost->events->emit($body)` records a custom event for a contact (needs `events:emit`, which a Sending key created before automations launched doesn't have; takes an idempotency key) and starts the automations that listen for it; `listDefinitions()` lists the event names and payload keys seen.

## Idempotency

`email->send`, `email->batch` and `sms->send` always carry an `Idempotency-Key`: the SDK mints one per call so its own automatic retries can never send twice. Pass your own key to dedupe across separate calls (for example a job retried after your process crashed): the API replays the first result for the same key for 24 hours instead of sending again.

```php
$client->email->send($body, 'order-1234-receipt');
$client->email->batch($emails, 'digest-2026-10-24');
$client->sms->send($sms, 'otp-5678');
```

## Retries

Transient failures are retried automatically: `429`, `5xx` and transport errors (timeouts, network failures) are retried up to `maxRetries` times (default `2`, so 3 attempts in all). When the error response carries a `Retry-After` header (a `429` always does), the client waits that long, read as seconds or an HTTP date and capped at `maxRetryDelay`. Otherwise it waits with exponential backoff and full jitter: a random time up to `retryBaseDelay` × 2^attempt, also capped at `maxRetryDelay`. Client errors (`401`/`403`/`404`/`409`/`422`) are never retried. A `429` that is a sending cap (`quota_exceeded`, which is also the account review's daily cap with `details[].code` `risk_throttled`, or `overage_cap_exceeded`) is returned at once, not retried: it clears in hours, not seconds. When the retries run out, `$result->error->retryAfterSeconds` is the server's `Retry-After` in whole seconds (null when it sent none), so you can schedule the next try.

Only requests that are safe to replay are retried: `GET`s and writes that carry an idempotency key (`email->send`, `email->batch` and `sms->send` always do, see above). Any other write without a key is sent once.

```php
// Defaults shown, delays in milliseconds. 'maxRetries' => 0 turns retries off.
$unitpost = new Client(['maxRetries' => 2, 'retryBaseDelay' => 500, 'maxRetryDelay' => 20_000]);
```

## Pagination

List endpoints are cursor-paginated. `list` returns one page; the iterator below walks every page, following `has_more` with the last row's `id` as the next `after` cursor. Filters you pass ride along on every page. `listAll()` is a `Generator`; a failed page throws `Unitpost\UnitpostException` (its `->error` is the usual `UnitpostError`).

```php
foreach ($client->contacts->listAll(['limit' => 100]) as $contact) {
    echo $contact['email'], PHP_EOL;
}
```

## Start an automation from your app

An automation is a journey (a trigger, then waits, branches and sends) that you build once. Your backend then starts it for each contact by emitting the event it listens for, and its runs show what happened to each one. Drafts, validation and dry runs never send; publishing makes it live. Emitting needs a key with `events:emit` (a Sending key created before automations launched doesn't have it: create a new one), and publishing needs `automations:publish`.

```php
$unitpost = new \Unitpost\Client(); // reads UNITPOST_API_KEY

// 1. Build it once: a draft from a blueprint, checked, then published.
$draft = $unitpost->automations->create([
    'name' => 'Abandoned cart',
    'blueprint' => 'abandoned-cart', // automations->blueprints() lists each one and its params
    'blueprint_params' => [
        'from' => 'Acme <hello@mail.acme.com>', // an address on a verified domain
        'template_reminder' => 'tmpl_...', // the reminder's template
    ],
])->data;

$check = $unitpost->automations->validate($draft['id'])->data;
if (!$check['ok']) {
    print_r($check['errors']); // each with code, node_id and path
}

$unitpost->automations->publish($draft['id']); // live: from now on it can send

// 2. Your backend emits the event. Every live automation listening for it starts a run.
$unitpost->events->emit([
    'name' => 'cart.updated',
    'email' => 'jane@example.com',
    'data' => ['cart_url' => 'https://shop.acme.com/cart/42'],
]);

// 3. See the runs, and why one failed.
foreach ($unitpost->automations->listRuns($draft['id'], ['status' => 'failed'])->data['data'] as $r) {
    $run = $unitpost->automations->getRun($r['id'])->data;
    foreach ($run['steps'] as $step) {
        if ($step['error']) {
            echo "{$run['id']} {$step['node_id']}: {$step['error']}\n";
        }
    }
    // Once the cause is fixed: $unitpost->automations->retryRun($run['id']);
}
```

The CLI does the same: `unitpost automations create --body @automation.json`, `unitpost automations validate <id>`, `unitpost automations publish <id>`, `unitpost events emit --name cart.updated --email jane@example.com`, `unitpost automations list-runs <id> --status failed` and `unitpost automations get-run <run_id>`.

## Receive a text and answer it

US toll-free, 10DLC and Canadian numbers take replies (`two_way` is true on `$unitpost->sms->numbers()`). Subscribe a webhook to `sms.received`, skip STOP and texts Unitpost already answered, read the conversation with `participant`, and answer without `from` so the reply leaves from the number they texted.

New endpoints get their events in batches, `{ batch_id, events }` with up to 100 events a request, unless you create them with `batched: false`. `webhookEvents` gives a verified request's events as a list for either format.

```php
use Unitpost\Client;
use function Unitpost\webhookEvents;

$unitpost = new Client(); // reads UNITPOST_API_KEY

// Your webhook endpoint, subscribed to sms.received. Pass the RAW body.
function onWebhook(Client $unitpost, string $rawBody, array $headers): void
{
    $payload = $unitpost->webhooks->verify($rawBody, getenv('UNITPOST_WEBHOOK_SECRET'), $headers); // whsec_…
    foreach (webhookEvents($payload) as $event) {
        if ($event['type'] === 'sms.received') {
            answerText($unitpost, $event['data']);
        }
    }
}

function answerText(Client $unitpost, array $reply): void
{
    if ($reply['keyword'] === 'OPT_OUT' || $reply['auto_replied']) {
        return; // STOP, or already answered
    }

    // The whole conversation with this person, both directions, newest first.
    // Other filters: direction, status, from, to, contact_id, campaign_id,
    // created_after, created_before.
    $history = $unitpost->sms->list(['participant' => $reply['from'], 'limit' => 20]);
    $answer = yourAgent($history->data, $reply['body'] ?? '');

    // No 'from': the answer goes out from the number they texted.
    $unitpost->sms->send(['to' => $reply['from'], 'body' => $answer]);
}
```

Docs: https://www.unitpost.com/docs
