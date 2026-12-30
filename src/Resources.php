<?php

declare(strict_types=1);

namespace Unitpost;

/**
 * Resource surface — the hand-written, ergonomic layer.
 *
 * Method names are curated for DX (email.send, email.templates.list, …). The
 * codegen surface-coverage check fails CI if a spec operation has no method
 * here. Every method returns a Result and never throws for an API error.
 */
function enc(string $segment): string
{
    return rawurlencode($segment);
}

abstract class Resource
{
    public function __construct(protected HttpClient $http)
    {
    }

    /**
     * Yield every row of a cursor-paginated list, following `has_more` with the
     * last row's `id` as the next `after` cursor. Filters in $params ride along
     * on every page; only the cursor moves. A failed page request throws
     * {@see UnitpostException} (a generator has no Result to put it in).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    protected function paginate(string $path, array $params, string $cursor = 'id'): \Generator
    {
        // Forward only, refused up front (this method has no `yield`, so it
        // runs at the listAll() call): a `before` cursor used to ride along
        // with the moving `after` and 422 on the second page. `$cursor` is the
        // row field the next `after` reads: `id`, except for a list paged by
        // another key (organization usage rows page by `workspace_id`).
        if (!empty($params['before'])) {
            throw new \InvalidArgumentException(
                'listAll pages forward only: `before` is not supported (use list() to page backward).'
            );
        }
        return $this->pages($path, $params, $cursor);
    }

    /**
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    private function pages(string $path, array $params, string $cursor): \Generator
    {
        $after = $params['after'] ?? null;
        while (true) {
            $query = $params;
            if ($after === null) {
                unset($query['after']);
            } else {
                $query['after'] = $after;
            }
            $page = $this->http->request("GET", $path, $query);
            if ($page->error !== null) {
                throw new UnitpostException($page->error);
            }
            $rows = is_array($page->data) ? ($page->data['data'] ?? []) : [];
            foreach ($rows as $row) {
                yield $row;
            }
            $last = $rows === [] ? null : $rows[array_key_last($rows)];
            if (empty($page->data['has_more']) || !is_array($last) || !isset($last[$cursor])) {
                return;
            }
            $after = $last[$cursor];
        }
    }
}

final class Sms extends Resource
{
    public SmsTemplates $templates;
    public SmsCampaigns $campaigns;
    public SmsTopics $topics;
    // SMS setup. Carrier purchases go through $quotes (a price, then a
    // confirm with the opt-in `sms:purchase` scope); a brand's documents and
    // the carrier send-backs work here too (ADR-0159), and so do releasing a
    // number, removing a 10DLC setup and replacing a brand registration
    // (ADR-0160).
    public SmsMessagingPrograms $messagingPrograms;
    public SmsTestDestinations $testDestinations;
    public SmsConsentSetups $consentSetups;
    public SmsBilling $billing;
    // Registrations, their review state, and fixing what carriers sent back.
    public SmsRegistrations $registrations;
    // Buy carrier resources: price an order, then confirm it.
    public SmsQuotes $quotes;

    public function __construct(HttpClient $http)
    {
        parent::__construct($http);
        $this->templates = new SmsTemplates($http);
        $this->campaigns = new SmsCampaigns($http);
        $this->topics = new SmsTopics($http);
        $this->messagingPrograms = new SmsMessagingPrograms($http);
        $this->testDestinations = new SmsTestDestinations($http);
        $this->consentSetups = new SmsConsentSetups($http);
        $this->billing = new SmsBilling($http);
        $this->registrations = new SmsRegistrations($http);
        $this->quotes = new SmsQuotes($http);
    }

    /**
     * Pass $idempotencyKey to make a retried send safe across your own process
     * restarts (the API replays the first result); omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body
     */
    public function send(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/sms/" . enc($id));
    }

    /**
     * Make the sender of a received text a contact, or file the text under
     * the contact that already has the number. Phone only: no name and no
     * consent (texting a number isn't consent to marketing). Every earlier
     * text with that number that no contact holds is filed under the contact
     * too, so `contact_id` reads it from then on. Answers the contact: 201
     * when it is new, 200 when it existed, so a retry is safe. It counts
     * against the plan's contacts (403 `limit_reached` when full), and a
     * number that texted STOP stays opted out. A text you sent is refused
     * (409). Needs `contacts:write` and `sms:read`.
     */
    public function addContact(string $id): Result
    {
        return $this->http->request("POST", "/sms/" . enc($id) . "/contact", null, (object) []);
    }

    /**
     * Cancel a queued/scheduled SMS (`['cancel' => true]`, credit refunded) or
     * move a scheduled one (`['scheduled_at' => '<ISO 8601>']`).
     *
     * @param array<string, mixed> $body
     */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/sms/" . enc($id), null, $body);
    }

    /**
     * List SMS messages (cursor-paginated, newest first). `q` searches the
     * message text (3 or more digits also match either number; at most 200
     * characters) and `type` is `transactional` or `marketing`. A filter value
     * it can't apply is a `422` naming it, never dropped.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`, `direction`, `status`, `from`, `to`, `participant`, `contact_id`, `campaign_id`, `created_after`, `created_before`, `q`, `type`, `sender_id` (a number's `snum_…` id: its texts, both directions), `tag` (texts sent with that tag, `name:value`; several comma-separated, e.g. `customer:acme,flow:reminders`, must all match; received texts have none).
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/sms", $params);
    }

    /**
     * Iterate every row of /sms across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/sms", $params);
    }

    /**
     * List SMS brands and their setup status.
     *
     * A brand is the business identity carriers register before they approve a
     * phone number, so this is what to poll to answer "is SMS ready yet?":
     * `status` says whether you or the carrier is the blocker, and `missing`
     * lists exactly what is still required.
     *
     * Create and edit a brand with `createBrand` / `updateBrand` (free).
     * Registering it with carriers is a paid order: `$sms->quotes->create`
     * prices it, `$sms->quotes->confirm` places it. Needs `sms:read`.
     *
     * @param array<string, mixed> $params
     */
    public function brands(array $params = []): Result
    {
        return $this->http->request("GET", "/sms/brands", $params);
    }

    /**
     * Create a brand (201): the business identity carriers register before
     * they approve a number. A draft may be partial (only `name` is required);
     * `missing` says what is still needed. Free, with no carrier call; one
     * brand per website domain (409). The tax id is write-only: stored
     * encrypted, read back as `tax_id_on_file`. Registering the brand with
     * carriers is a paid order through `$sms->quotes`. Needs `sms:manage`. Pass $idempotencyKey so a retry never makes a second
     * brand; omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body
     */
    public function createBrand(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/brands", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /** One brand with every field you can edit, its `status` and `missing` list. Needs `sms:read`. */
    public function getBrand(string $id): Result
    {
        return $this->http->request("GET", "/sms/brands/" . enc($id));
    }

    /**
     * Edit a brand: only the fields you send change, `null` clears an optional
     * one; send `['archived' => ...]` alone to archive or restore it. The tax
     * id is write-only. A locked brand (`editable: false`: carriers are
     * reviewing or approved it, or it has numbers) refuses carrier-field edits
     * with `409 brand_locked`, `details` naming each field, except those a
     * correction request opened. Needs `sms:manage`.
     *
     * @param array<string, mixed> $body
     */
    public function updateBrand(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/sms/brands/" . enc($id), null, $body);
    }

    /**
     * A brand's documents (`sdoc_` ids): the files and numbers a country's
     * carriers ask for, one per slot (`kind`, plus `carrier` / `country` for a
     * variant). Needs `sms:read`.
     */
    public function listBrandDocuments(string $brandId): Result
    {
        return $this->http->request("GET", "/sms/brands/" . enc($brandId) . "/documents");
    }

    /**
     * Add a document to a brand's slot (201): a file kind takes `file_id` (a
     * file from `$files->create`, purpose `sms_document`, or
     * `sms_opt_in_evidence` for `opt_in_screenshot`), a text kind takes
     * `text`. A document in an occupied slot replaces the current one. Needs
     * `sms:manage`. Pass $idempotencyKey so a retry adds one document;
     * omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body `kind`, `file_id` or `text`, and an optional `carrier` / `country`.
     */
    public function addBrandDocument(string $brandId, array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/brands/" . enc($brandId) . "/documents", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /** One brand document. Needs `sms:read`. */
    public function getBrandDocument(string $brandId, string $documentId): Result
    {
        return $this->http->request("GET", "/sms/brands/" . enc($brandId) . "/documents/" . enc($documentId));
    }

    /** Remove a brand document from its slot. Needs `sms:manage`. */
    public function removeBrandDocument(string $brandId, string $documentId): Result
    {
        return $this->http->request("DELETE", "/sms/brands/" . enc($brandId) . "/documents/" . enc($documentId));
    }

    /**
     * A 5-minute signed link to a file document's bytes. The link is a bearer
     * credential: fetch it yourself, don't log or share it. An identity
     * document needs `sms:manage`; the rest `sms:read`.
     */
    public function brandDocumentUrl(string $brandId, string $documentId): Result
    {
        return $this->http->request("GET", "/sms/brands/" . enc($brandId) . "/documents/" . enc($documentId) . "/url");
    }

    /**
     * List SMS phone numbers.
     *
     * Only numbers with `status: "active"` can send. A `ten_dlc` number has no
     * `phone_number` until carriers approve it, and a `simulator` number only
     * reaches verified test destinations.
     *
     * Order a number through `$sms->quotes`; release one with
     * `releaseNumber`.
     *
     * @param array<string, mixed> $params
     */
    public function numbers(array $params = []): Result
    {
        return $this->http->request("GET", "/sms/numbers", $params);
    }

    /**
     * One number, or one country of a Sender ID (`snum_…`), as `numbers`
     * reads it: its status, what carriers sent back (`feedback`) and its use
     * case. Read a resubmit, a retry or a release back with it. Needs
     * `sms:read`.
     */
    public function getNumber(string $numberId): Result
    {
        return $this->http->request("GET", "/sms/numbers/" . enc($numberId));
    }

    /**
     * Release a number, or one country of a Sender ID, back to the carrier.
     * PERMANENT: it stops sending at once, reads `released` from then on and
     * can't be had back; its monthly fee ends with it (no proration), and a
     * 10DLC number's campaign registration goes with it. Refused while a live
     * automation names it (409 `resource_in_use`) and, unless `force` is
     * true, while a campaign, a waiting text or automatic sends need it (409
     * `sender_release_blocked`, see `error.details`); with it, those sends
     * fail. Releasing a released number answers it. Needs `sms:manage`. Pass
     * $idempotencyKey so a retry releases once; omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body `force` (bool); sent as `{}` when empty.
     */
    public function releaseNumber(string $numberId, array $body = [], ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/numbers/" . enc($numberId) . "/release", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * Resubmit a toll-free verification carriers sent back (free): fix what
     * the number's `feedback` names, then send the new evidence
     * (`opt_in_evidence_file_id`, or `reuse_opt_in_evidence`), a
     * `business_registration_document_file_id`, `consent_source_url`, or
     * `acknowledge_unchanged`. Needs `sms:manage`. Pass $idempotencyKey so a
     * retry resubmits once; omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body
     */
    public function resubmitNumber(string $numberId, array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/numbers/" . enc($numberId) . "/resubmit", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * Text-to-join: the words people can text this number (`snum_…`) to sign
     * up. `registration_warning` is set when the number's carrier
     * registration doesn't list keyword opt-in, so carriers could flag the
     * sign-ups. Needs `sms:read`.
     */
    public function listJoinKeywords(string $numberId): Result
    {
        return $this->http->request("GET", "/sms/numbers/" . enc($numberId) . "/join-keywords");
    }

    /**
     * Add a join keyword to a number. A text that is exactly this word (any
     * case) gets the double opt-in request ("Reply YES to get … texts"); the
     * YES records marketing consent, makes the texter a contact if they
     * aren't one, and adds them to `segment_id` (a static segment) and/or
     * `topic_id` (an SMS topic). A keyword is never consent by itself and
     * never lifts a STOP. STOP, HELP, START, YES and their variants are
     * refused; at most 10 per number, and only on numbers people can text
     * back. Answers the keyword with `registration_warning`: 201 when added,
     * 200 when the same keyword with the same settings is already there, so
     * a retry is safe (the same word with other settings is 409). Needs
     * `sms:manage`.
     *
     * @param array<string, mixed> $body `keyword`, and optional `segment_id` / `topic_id`.
     */
    public function addJoinKeyword(string $numberId, array $body): Result
    {
        return $this->http->request("POST", "/sms/numbers/" . enc($numberId) . "/join-keywords", null, $body);
    }

    /**
     * Remove a join keyword (`sjk_…`): it stops answering. People who already
     * joined keep their consent, contact and memberships. Needs `sms:manage`.
     */
    public function removeJoinKeyword(string $numberId, string $keywordId): Result
    {
        return $this->http->request("DELETE", "/sms/numbers/" . enc($numberId) . "/join-keywords/" . enc($keywordId));
    }

    /**
     * Whether the workspace can text a country right now, and what is missing
     * if not: `can_send`, the sender routing would use and `blockers`,
     * separately for transactional and marketing texts. Sends and charges
     * nothing. Params: `country` (ISO 3166-1 alpha-2, required), `brand_id`
     * (default: the workspace's default SMS brand).
     *
     * @param array<string, mixed> $params
     */
    public function readiness(array $params): Result
    {
        return $this->http->request("GET", "/sms/readiness", $params);
    }

    /**
     * SMS delivery stats over a rolling window (`days`: 1–365, default 30):
     * queued, sent, delivered, failed, suppressed, canceled, inbound and
     * segments billed, with delivery, failure and suppression rates. No opens
     * or clicks on SMS.
     *
     * @param array<string, mixed> $params
     */
    public function stats(array $params = []): Result
    {
        return $this->http->request("GET", "/sms/stats", $params);
    }

    /** Read a contact's SMS consent state and immutable consent history. */
    public function smsConsent(string $contactId): Result
    {
        return $this->http->request("GET", "/contacts/" . enc($contactId) . "/sms-consent");
    }

    /**
     * Record an SMS consent change (opt-in or opt-out) for a contact.
     *
     * @param array<string, mixed> $body
     */
    public function recordSmsConsent(string $contactId, array $body): Result
    {
        return $this->http->request("POST", "/contacts/" . enc($contactId) . "/sms-consent", null, $body);
    }

    /**
     * Text the contact a request to reply YES to confirm marketing texts. It
     * sends a real text, so pass $idempotencyKey to make a retry safe; omitted,
     * the SDK mints one.
     *
     * @param array<string, mixed> $body Optional `phone`: which of the contact's numbers.
     */
    public function requestSmsOptIn(string $contactId, array $body = [], ?string $idempotencyKey = null): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/contacts/" . enc($contactId) . "/sms-opt-in-request", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }
}

/** SMS templates: plain-text bodies with {{variable}} placeholders. */
final class SmsTemplates extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/sms/templates", $params);
    }

    /**
     * Iterate every row of /sms/templates across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/sms/templates", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/sms/templates", null, $body);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/sms/templates/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/sms/templates/" . enc($id), null, $body);
    }

    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/sms/templates/" . enc($id));
    }

    /**
     * What uses the template, and whether a change would be accepted now: its
     * live campaigns and automations, queued texts, and `can_edit_content` /
     * `can_unpublish` with the reason when not. Read it before an edit or a
     * delete. Needs `templates:read`.
     */
    public function usage(string $id): Result
    {
        return $this->http->request("GET", "/sms/templates/" . enc($id) . "/usage");
    }

    /**
     * Send ONE test text of the template to `to`, which must be a simulator
     * number (`+14254147755` delivers, `+14254147167` fails) or a verified
     * number from `$client->sms->testDestinations->list()` (any other is a
     * 403). Every `{{variable}}` needs a value in `variables` (422). It goes
     * from `sender_id`, or is routed by the destination's country. It is a
     * real text, billed like any. Needs `sms:send`. Pass $idempotencyKey so a retry never texts twice;
     * omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body `to`, and an optional `variables` and `sender_id`.
     */
    public function testSend(string $id, array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/templates/" . enc($id) . "/test-send", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }
}

/** SMS subscription topics (independent from email topics); delete archives. */
/** SMS campaigns: a published SMS template sent to a segment; delete archives. */
final class SmsCampaigns extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/sms/campaigns", $params);
    }

    /**
     * Iterate every row of /sms/campaigns across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/sms/campaigns", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/sms/campaigns", null, $body);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/sms/campaigns/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/sms/campaigns/" . enc($id), null, $body);
    }

    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/sms/campaigns/" . enc($id));
    }

    /** @param array<string, mixed> $body Optional `scheduled_at`; omit to arm the draft's saved send time (or send now). */
    public function send(string $id, array $body = []): Result
    {
        // Always a JSON object: json_encode([]) is `[]`, which the endpoint
        // rejects (422). `(object)` turns the default into `{}`.
        return $this->http->request("POST", "/sms/campaigns/" . enc($id) . "/send", null, (object) $body);
    }

    public function cancel(string $id): Result
    {
        return $this->http->request("POST", "/sms/campaigns/" . enc($id) . "/cancel");
    }

    public function pause(string $id): Result
    {
        return $this->http->request("POST", "/sms/campaigns/" . enc($id) . "/pause");
    }

    public function resume(string $id): Result
    {
        return $this->http->request("POST", "/sms/campaigns/" . enc($id) . "/resume");
    }

    /** Move a scheduled campaign back to draft so it can be edited; clears its send time. */
    public function unschedule(string $id): Result
    {
        return $this->http->request("POST", "/sms/campaigns/" . enc($id) . "/unschedule");
    }

    /**
     * Copy a campaign into a new draft (201). Pass $idempotencyKey so a retry
     * returns the same copy; omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body Optional `name` for the copy.
     */
    public function duplicate(string $id, array $body = [], ?string $idempotencyKey = null): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/sms/campaigns/" . enc($id) . "/duplicate", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /** @param array<string, mixed> $body */
    public function reschedule(string $id, array $body): Result
    {
        return $this->http->request("POST", "/sms/campaigns/" . enc($id) . "/reschedule", null, $body);
    }

    public function validate(string $id): Result
    {
        return $this->http->request("GET", "/sms/campaigns/" . enc($id) . "/validate");
    }

    /**
     * How each recipient fared: the carrier's answer for a text that went out
     * (`delivered`, `sent`, `failed`, …), or why none was sent (`skipped`, with
     * `reason_code`). Newest first, cursor-paginated on `id`; `q` matches
     * digits of the number. `skipped_by_reason` counts skipped recipients over
     * the whole campaign.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`, `q`.
     */
    public function listRecipients(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/sms/campaigns/" . enc($id) . "/recipients", $params);
    }

    /**
     * The SMS campaign's results: texts sent, delivered and failed, skips, tapped
     * links, segments billed, the delivery and click rates, and `revenue`.
     */
    public function stats(string $id): Result
    {
        return $this->http->request("GET", "/sms/campaigns/" . enc($id) . "/stats");
    }

    /**
     * `stats` for up to 100 SMS campaigns in one read. An id that isn't one of
     * this workspace's SMS campaigns is left out of `data`; `has_more` is always
     * false.
     *
     * @param list<string> $ids 1–100 SMS campaign ids.
     */
    public function listStats(array $ids): Result
    {
        return $this->http->request("GET", "/sms/campaigns/stats", ["ids" => implode(",", $ids)]);
    }
}

final class SmsTopics extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/sms/topics", $params);
    }

    /**
     * Iterate every row of /sms/topics across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/sms/topics", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/sms/topics", null, $body);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/sms/topics/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/sms/topics/" . enc($id), null, $body);
    }

    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/sms/topics/" . enc($id));
    }

    /**
     * Opt many contacts out of this SMS topic as a background job (202, the
     * job): `['contact_ids' => [...]]` or `['emails' => [...]]` (up to 1,000)
     * or `['segment_id' => ...]` (every member). Follow it with
     * `jobs->get($id)`. Pass an `$idempotencyKey` so a retry answers the same
     * job; one is generated when you don't. There is no bulk opt-in.
     *
     * @param array<string, mixed> $body
     */
    public function optOut(string $id, array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/topics/" . enc($id) . "/opt-out", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }
}

/**
 * Messaging programs (`/sms/messaging-programs`): what a sender registration
 * says your texts are for, how people opt in, the help and stop replies and
 * sample messages. A registration copies the program when it is submitted, so
 * a later edit never changes one. Reads need `sms:read`; the writes need
 * `sms:manage`, which FULL keys have and SENDING keys don't. Submitting a
 * registration is a paid order through `$sms->quotes`.
 */
final class SmsMessagingPrograms extends Resource
{
    /**
     * Your programs, newest first, cursor-paginated (`limit`, `after`,
     * `before`); `['archived' => true]` includes archived ones. A boolean
     * `archived` is sent as `true` / `false`.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`, `archived`.
     */
    public function list(array $params = []): Result
    {
        if (is_bool($params['archived'] ?? null)) {
            $params['archived'] = $params['archived'] ? 'true' : 'false';
        }
        return $this->http->request("GET", "/sms/messaging-programs", $params);
    }

    /**
     * Create a program (201; `name` is required). Each field is checked by the
     * carriers' rules: lengths, help and stop replies that are a sentence and
     * not just a keyword, links to a real web address. Pass $idempotencyKey so
     * a retry never makes a second one; omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body
     */
    public function create(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/messaging-programs", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /** One program, archived ones too. */
    public function get(string $id): Result
    {
        return $this->http->request("GET", "/sms/messaging-programs/" . enc($id));
    }

    /**
     * Edit a program: only the fields you send change, `null` clears one, and
     * the result must still pass the carriers' rules. `revision` moves on a
     * material change. An archived program is a 409: `duplicate` it to keep
     * editing.
     *
     * @param array<string, mixed> $body
     */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/sms/messaging-programs/" . enc($id), null, $body);
    }

    /** Archive a program. Registrations that copied it keep their copy. */
    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/sms/messaging-programs/" . enc($id));
    }

    /**
     * Copy a program (an archived one too) into a new editable one named
     * "… (copy)" at revision 1 (201). It sends no body. Pass $idempotencyKey
     * so a retry returns the same copy; omitted, the SDK mints one.
     */
    public function duplicate(string $id, ?string $idempotencyKey = null): Result
    {
        // No body: the route takes none, and null sends nothing. It is passed
        // as $body like every idempotent send, which `sdk:check` reads.
        $body = null;
        return $this->http->request("POST", "/sms/messaging-programs/" . enc($id) . "/duplicate", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }
}

/**
 * Test numbers (`/sms/test-destinations`): the numbers a template test may
 * text besides the simulator, `pending` until the code texted to one is
 * entered, then `verified`. Adding and verifying one stays in the dashboard
 * (Phone numbers → Testing), because it proves the phone is yours. `list`
 * needs `sms:read`; `delete` needs `sms:manage`.
 */
final class SmsTestDestinations extends Resource
{
    /**
     * Your test numbers, newest first, cursor-paginated.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/sms/test-destinations", $params);
    }

    /** Remove a test number; template tests can no longer text it. */
    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/sms/test-destinations/" . enc($id));
    }
}

/**
 * Consent setups (`/sms/consent-setups`): where and how people opt in to your
 * texts, the form or page and the brand and purpose it discloses. A messaging
 * program points at one with `consent_setup_id`. Needs `sms:read`.
 */
final class SmsConsentSetups extends Resource
{
    /**
     * Your consent setups except archived ones, newest first, cursor-paginated.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/sms/consent-setups", $params);
    }
}

/** SMS billing (`/sms/billing`). Needs `sms:read`; buying goes through `$sms->quotes`. */
final class SmsBilling extends Resource
{
    /**
     * What the workspace pays for SMS every month: each number and 10DLC
     * campaign, its monthly price, status and next charge, and for a past-due
     * number the date it is released (`grace_until`). Newest first,
     * cursor-paginated.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`.
     */
    public function listResources(array $params = []): Result
    {
        return $this->http->request("GET", "/sms/billing/resources", $params);
    }
}

/**
 * Carrier purchases (`/sms/quotes`): register a 10DLC brand, vet it, register
 * a campaign, order a number. Each is two calls: `create` prices the order
 * and binds what it buys, `confirm` places it at the price you showed.
 */
final class SmsQuotes extends Resource
{
    /**
     * Price an order (201). The quote binds the action and what it buys, and
     * returns `due_now_cents`, `monthly_cents`, `line_items` and a single-use
     * `confirm_token` (only in this response). It lasts 10 minutes and
     * charges nothing. Needs `sms:manage`.
     *
     * @param array<string, mixed> $body
     */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/sms/quotes", null, $body);
    }

    /** One quote: its price, status and, once confirmed, what the order made. Needs `sms:read`. */
    public function get(string $id): Result
    {
        return $this->http->request("GET", "/sms/quotes/" . enc($id));
    }

    /**
     * Place the quoted order and charge it. Show the person the quote's price
     * and get their yes first. Needs `sms:purchase`, which a key or app has
     * only when a member who holds it ticked it, and the owner's monthly cap for
     * SMS purchases by API. A changed price or content answers 409: quote
     * again. Omit $idempotencyKey and the SDK mints one so a retry can't buy
     * twice; pass your own to replay the same answer later.
     *
     * @param array<string, mixed> $body `['confirm_token' => 'sqct_…']`
     */
    public function confirm(string $id, array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/quotes/" . enc($id) . "/confirm", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }
}

/**
 * Carrier registrations (`/sms/registrations`): 10DLC brand and campaign
 * registrations and toll-free verifications, with their review state and the
 * carrier's feedback. Submitting one is a paid order through `$sms->quotes`;
 * fixing a campaign carriers sent back is `resubmit`, a failed number whose
 * fee is paid is `requestNumber`, taking down a 10DLC setup is `remove`, and
 * archiving an approved brand registration to register it again is
 * `replace`. Reads need `sms:read`, the writes `sms:manage`.
 */
final class SmsRegistrations extends Resource
{
    /**
     * Your registrations, newest first, cursor-paginated. A 10DLC campaign
     * also carries the number it backs (`sender`) and one `setup_state`.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/sms/registrations", $params);
    }

    /**
     * One registration (`sreg_…`), as `list` reads it. Read a resubmit, a
     * removal or a replacement back with it.
     */
    public function get(string $registrationId): Result
    {
        return $this->http->request("GET", "/sms/registrations/" . enc($registrationId));
    }

    /**
     * Resubmit a 10DLC campaign carriers sent back (free), after fixing what
     * its feedback names: an optional `opt_in_screenshot_file_id`, or
     * `acknowledge_unchanged` when the fix was made outside Unitpost. Pass
     * $idempotencyKey so a retry resubmits once; omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body
     */
    public function resubmit(string $registrationId, array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/registrations/" . enc($registrationId) . "/resubmit", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * Request a campaign's number again after it failed, when its fee is
     * already committed (free). A number the fee doesn't cover answers 409
     * `quote_required`: order it through `$sms->quotes` (`ten_dlc_number`).
     * Pass $idempotencyKey so a retry requests one number; omitted, the SDK
     * mints one.
     *
     * @param array<string, mixed> $body Takes no fields today; sent as `{}`.
     */
    public function requestNumber(string $registrationId, array $body = [], ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/registrations/" . enc($registrationId) . "/number", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * Remove a 10DLC setup: take down a campaign registration
     * (`us_ten_dlc_campaign`) that has no active number. The carrier
     * registration is deleted, the campaign's monthly fee ends (no proration)
     * and the registration reads `archived_at` from then on. A campaign with
     * a number answers 409 `resource_in_use` (release the number first with
     * `$sms->releaseNumber`); one under carrier review answers 409
     * `conflict`. Pass $idempotencyKey so a retry removes once; omitted, the
     * SDK mints one.
     *
     * @param array<string, mixed> $body Takes no fields today; sent as `{}`.
     */
    public function remove(string $registrationId, array $body = [], ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/registrations/" . enc($registrationId) . "/remove", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * Replace an approved 10DLC brand registration (`us_ten_dlc_brand`):
     * archive it so the brand can be registered again (corrected legal
     * details, a new owner of the EIN). The brand unlocks for
     * `$sms->updateBrand`, and the new registration is a quote and its
     * confirm (`ten_dlc_brand_registration`). Nothing changes at the carrier
     * and nothing is charged here. Refused while a number on the brand isn't
     * released or a 10DLC setup on it isn't removed (409 `resource_in_use`,
     * with `dependents`). Pass $idempotencyKey so a retry replaces once;
     * omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body Takes no fields today; sent as `{}`.
     */
    public function replace(string $registrationId, array $body = [], ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/sms/registrations/" . enc($registrationId) . "/replace", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }
}

/** A sending domain's warmup (`/email/deliverability/warmup`). In beta: fields may be added. */
final class DeliverabilityWarmup extends Resource
{
    /**
     * Turn a sending domain's warmup on or off, or change the answers that decide
     * where its safe amount starts (`sent_recently`, `busiest_day`). Keys left out
     * stay as they are. It is a plan, not a gate: no email is refused or held
     * because of it. Returns the domain's deliverability. Needs `domains:write`.
     *
     * @param array<string, mixed> $body
     */
    public function update(array $body): Result
    {
        return $this->http->request("PATCH", "/email/deliverability/warmup", null, $body);
    }
}

/** What to do about a sending domain's mail (`/email/deliverability/todos`). In beta: fields may be added. */
final class DeliverabilityTodos extends Resource
{
    /**
     * Hide one of a domain's to-dos for a while (`hidden` true) or bring it back.
     * `code` and `provider` name it, as in `todos` of the read; without `provider`,
     * the one that names no provider. If it is still there it comes back on its
     * `hidden_until` day. One that isn't on the list is a 404 that changed nothing.
     * Returns the domain's deliverability. Needs `domains:write`.
     *
     * @param array<string, mixed> $body
     */
    public function update(array $body): Result
    {
        return $this->http->request("PATCH", "/email/deliverability/todos", null, $body);
    }
}

/** One mail provider and one sending domain (`/email/deliverability/providers`). In beta: fields may be added. */
final class DeliverabilityProviders extends Resource
{
    /**
     * How $provider (`gmail`, `microsoft`, `yahoo`, `apple` or `other`) treats a
     * domain's mail: the days, the to-dos about it, what it asks of a sender
     * (`requirements`) and your leave-out rule for it (`leave_out`). `domain_id`
     * in $params picks the domain; without it, the one with the most mail. Needs
     * `emails:read`.
     *
     * @param array<string, mixed> $params
     */
    public function get(string $provider, array $params = []): Result
    {
        return $this->http->request("GET", "/email/deliverability/providers/" . enc($provider), $params);
    }
}

/** Google's own numbers for a sending domain (`/email/deliverability/gmail`). In beta: fields may be added. */
final class DeliverabilityGmail extends Resource
{
    /**
     * `shared` true says the domain's owner added Unitpost's Google account as a
     * Reader in Google Postmaster Tools, so we look for the domain and read its
     * numbers once a day. `shared` false stops that and deletes the numbers.
     * Returns the domain's deliverability at Gmail. Needs `domains:write`.
     *
     * @param array<string, mixed> $body
     */
    public function update(array $body): Result
    {
        return $this->http->request("PUT", "/email/deliverability/gmail", null, $body);
    }
}

/** Whom your marketing leaves out because of the address (`/email/deliverability/leave-out`). In beta: fields may be added. */
final class DeliverabilityLeaveOut extends Resource
{
    /**
     * The rules, and how many people each is about (`contacts`, null without
     * `contacts:read`). They stay contacts, stay subscribed and still get
     * transactional email. Needs `emails:read`.
     */
    public function get(): Result
    {
        return $this->http->request("GET", "/email/deliverability/leave-out");
    }

    /**
     * Switch rules on or off, or leave out a mail provider until a day
     * (`providers`). Keys left out stay as they are. `dry_run` true answers with
     * the numbers and saves nothing. The change counts from the next email. Needs
     * `domains:write`.
     *
     * @param array<string, mixed> $body
     */
    public function update(array $body): Result
    {
        return $this->http->request("PATCH", "/email/deliverability/leave-out", null, $body);
    }
}

/** How a sending domain's mail is arriving (`/email/deliverability`). In beta: fields may be added. */
final class EmailDeliverability extends Resource
{
    public DeliverabilityWarmup $warmup;
    public DeliverabilityTodos $todos;
    public DeliverabilityProviders $providers;
    public DeliverabilityGmail $gmail;
    public DeliverabilityLeaveOut $leaveOut;

    public function __construct(HttpClient $http)
    {
        parent::__construct($http);
        $this->warmup = new DeliverabilityWarmup($http);
        $this->todos = new DeliverabilityTodos($http);
        $this->providers = new DeliverabilityProviders($http);
        $this->gmail = new DeliverabilityGmail($http);
        $this->leaveOut = new DeliverabilityLeaveOut($http);
    }

    /**
     * One sending domain's score, what to do first (`todos`), each mail provider,
     * the last 30 days and how many emails it can safely send today
     * (`safe_amount`: advice, nothing is refused above it). `domain_id` (`dom_…`)
     * in $params picks the domain; without it, the one with the most mail. Needs
     * `emails:read`; `contacts` is null without `contacts:read`.
     *
     * @param array<string, mixed> $params
     */
    public function get(array $params = []): Result
    {
        return $this->http->request("GET", "/email/deliverability", $params);
    }
}

final class Email extends Resource
{
    public Topics $topics;
    public Campaigns $campaigns;
    public Templates $templates;
    public Domains $domains;
    /** How a sending domain's mail is arriving, and its warmup. In beta. */
    public EmailDeliverability $deliverability;
    /** Inbox conversations: list, read, delete and reply. */
    public EmailThreads $threads;

    public function __construct(HttpClient $http)
    {
        parent::__construct($http);
        $this->topics = new Topics($http);
        $this->campaigns = new Campaigns($http);
        $this->templates = new Templates($http);
        $this->domains = new Domains($http);
        $this->deliverability = new EmailDeliverability($http);
        $this->threads = new EmailThreads($http);
    }

    /**
     * Pass $idempotencyKey to make a retried send safe across your own process
     * restarts (the API replays the first result); omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body
     */
    public function send(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/email", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /** @param array<string, mixed> $body */
    public function batch(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/email/batch", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    public function getBatch(string $id): Result
    {
        return $this->http->request("GET", "/email/batches/" . enc($id));
    }

    public function cancelBatch(string $id): Result
    {
        return $this->http->request("POST", "/email/batches/" . enc($id) . "/cancel");
    }

    /**
     * Your batch sends, newest first (cursor-paginated), as the dashboard's
     * Batches tab lists them. Each row is the same live rollup `getBatch`
     * returns: how many emails it holds, when it's scheduled, a count per
     * delivery status and how many are still cancelable.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`.
     */
    public function listBatches(array $params = []): Result
    {
        return $this->http->request("GET", "/email/batches", $params);
    }

    /**
     * List sent and scheduled emails (cursor-paginated, newest first). `q` is
     * an exact recipient address, or part of the subject or the sender (at most
     * 200 characters); `source` is `api`, `smtp`, `test`, `batch`, `campaign`
     * or `reply`; `outcome` is `delivered`, `opened`, `clicked`,
     * `unsubscribed`, `bounced`, `complained`, `failed` or `pending` (with
     * `campaign_id`: who opened or clicked that campaign). A filter value it
     * can't apply is a `422` naming it, never dropped, and a `campaign_id`,
     * `batch_id` or `contact_id` not in the workspace is a `404`.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`, `status`, `to`, `contact_id`, `campaign_id`, `batch_id`, `created_after`, `created_before`, `q`, `source`, `outcome`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/email", $params);
    }

    /**
     * Iterate every row of /email across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/email", $params);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/email/" . enc($id));
    }

    /**
     * One sent email's delivery events, oldest first, as the dashboard's email
     * detail shows the timeline. Each event carries its detail in `data` under
     * the webhook's names (`data.bounce.diagnostic_code`, `data.click.link`,
     * `data.complaint.feedback_type`, ...). Cursor-paginated: `after` /
     * `before` take an `emev_` id. Needs `emails:read`.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`.
     */
    public function listEvents(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/email/" . enc($id) . "/events", $params);
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/email/" . enc($id), null, $body);
    }

    /**
     * Send a `failed` email again on the same `id`, as the dashboard's Retry
     * does. Only a one-off send whose failure was temporary is retried: a
     * campaign recipient, a template test, a suppressed or rejected send, or a
     * content error is a 409 saying why (send a new email instead). It passes
     * the same checks as a new send: the sending domain, your plan and quota.
     * It sends no body; follow the email with `get`.
     *
     * It sends real email: pass $idempotencyKey so a retried call can't send
     * it twice; omitted, the SDK mints one.
     */
    public function retry(string $id, ?string $idempotencyKey = null): Result
    {
        // No body: the route takes none, and null sends nothing. It is passed
        // as $body like every idempotent send, which `sdk:check` reads.
        $body = null;
        return $this->http->request("POST", "/email/" . enc($id) . "/retry", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * Deliverability/engagement aggregates over a rolling window (`days`:
     * 1–365, defaults to 30 server-side) or a period: `from` and `to`, ISO 8601
     * with `Z` or an offset. Add `grain` (`5m`, `1h` or `1d`, with `from`/`to`)
     * and `tz` (an IANA zone) for `series`, the send volume per bucket.
     * `domain_id` (`dom_…`) counts one sending domain. A value it can't apply,
     * or a period that doesn't add up, is a `422` naming it, and a `domain_id`
     * not in the workspace is a `404`.
     *
     * @param array<string, mixed> $params `days`, `from`, `to`, `grain`, `tz`, `domain_id`.
     */
    public function stats(array $params = []): Result
    {
        return $this->http->request("GET", "/email/stats", $params);
    }

    /** @param array<string, mixed> $params */
    public function receivedList(array $params = []): Result
    {
        return $this->http->request("GET", "/email/received", $params);
    }

    public function receivedGet(string $id): Result
    {
        return $this->http->request("GET", "/email/received/" . enc($id));
    }

    public function receivedAttachmentUrl(string $id, string $attachmentId): Result
    {
        return $this->http->request("GET", "/email/received/" . enc($id) . "/attachments/" . enc($attachmentId));
    }

    /**
     * A signed URL to download the received message's original MIME (`.eml`),
     * valid for about 5 minutes (`expires_at`), with its `size_bytes`. A body
     * over 256 KB isn't inlined on `receivedGet` (its `text` and `html` are
     * null), so this is how to read it. A copy of one of your own sends
     * (`sent_by_us`) is a 403. Needs `emails:read`.
     */
    public function receivedRaw(string $id): Result
    {
        return $this->http->request("GET", "/email/received/" . enc($id) . "/raw");
    }
}

final class Contacts extends Resource
{
    // Checks of many contacts: count and price one, then start it.
    public ContactChecks $checks;

    public function __construct(HttpClient $http)
    {
        parent::__construct($http);
        $this->checks = new ContactChecks($http);
    }

    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/contacts", $params);
    }

    /**
     * Iterate every row of /contacts across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/contacts", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/contacts", null, $body);
    }

    /** Retrieve by contact id or email. `['expand' => 'commerce']` adds the contact's shopping totals (read-only). */
    public function get(string $idOrEmail, array $params = []): Result
    {
        return $this->http->request("GET", "/contacts/" . enc($idOrEmail), $params);
    }

    /** @param array<string, mixed> $body */
    public function update(string $idOrEmail, array $body): Result
    {
        return $this->http->request("PATCH", "/contacts/" . enc($idOrEmail), null, $body);
    }

    public function delete(string $idOrEmail): Result
    {
        return $this->http->request("DELETE", "/contacts/" . enc($idOrEmail));
    }

    /**
     * Send marketing to this address in spite of what its checks found (`keep`
     * true), or follow the checks and the leave-out rules again (`keep` false). It
     * ends when the address changes, and doesn't beat a rule for the contact's
     * mail provider, a suppression or an unsubscribe.
     *
     * @param array<string, mixed> $body
     */
    public function keepAddress(string $idOrEmail, array $body): Result
    {
        return $this->http->request("PUT", "/contacts/" . enc($idOrEmail) . "/keep-address", null, $body);
    }

    /** @param array<string, mixed> $body */
    public function import(array $body): Result
    {
        return $this->http->request("POST", "/contacts/imports", null, $body);
    }

    /** @param array<string, mixed> $params */
    public function listImports(array $params = []): Result
    {
        return $this->http->request("GET", "/contacts/imports", $params);
    }

    public function getImport(string $id): Result
    {
        return $this->http->request("GET", "/contacts/imports/" . enc($id));
    }

    public function cancelImport(string $id): Result
    {
        return $this->http->request("POST", "/contacts/imports/" . enc($id) . "/cancel");
    }

    /** Re-run a failed import from its stored rows (202); rows already added are skipped. */
    public function retryImport(string $id): Result
    {
        return $this->http->request("POST", "/contacts/imports/" . enc($id) . "/retry");
    }

    /** Import a CSV file, step 1 of 3: answers the import with `upload` (where to POST the file); then startImport. */
    public function createImportUpload(array $body): Result
    {
        return $this->http->request("POST", "/contacts/imports/uploads", null, $body);
    }

    /** Queue an import whose file was uploaded (202); calling it twice is harmless. */
    public function startImport(string $id): Result
    {
        return $this->http->request("POST", "/contacts/imports/" . enc($id) . "/start");
    }

    /** A fresh `upload` for an import still waiting for its file. */
    public function refreshImportUpload(string $id): Result
    {
        return $this->http->request("POST", "/contacts/imports/" . enc($id) . "/upload");
    }

    /** The contact's email addresses and phone numbers, with each one's status (one page, never `has_more`). */
    public function addresses(string $idOrEmail): Result
    {
        return $this->http->request("GET", "/contacts/" . enc($idOrEmail) . "/addresses");
    }

    /**
     * The contact's most recent emails and texts, newest first (`limit` 1–100, default 25; no cursor).
     *
     * @param array<string, mixed> $params
     */
    public function activity(string $idOrEmail, array $params = []): Result
    {
        return $this->http->request("GET", "/contacts/" . enc($idOrEmail) . "/activity", $params);
    }

    /**
     * The segments the contact is in, with its per-segment opt-out (not
     * paginated). To add the contact to a static segment or remove it, use
     * `$client->segments->addMember()` / `removeMember()`.
     */
    public function listSegments(string $idOrEmail): Result
    {
        return $this->http->request("GET", "/contacts/" . enc($idOrEmail) . "/segments");
    }

    /**
     * The contact's orders from its connected stores, newest first: lines,
     * refunds, status, the placed fact (`placed_event_id`) and whether a
     * message earned its revenue (`credit`). Read-only; `limit`, `after`,
     * `before` page it.
     */
    public function listOrders(string $idOrEmail, array $params = []): Result
    {
        return $this->http->request("GET", "/contacts/" . enc($idOrEmail) . "/orders", $params);
    }

    /**
     * Export contacts to a CSV file (202), as the Contacts page's Export does:
     * every contact, or the ones the filters match (`q`, `status`, `phone`,
     * `segment_id`, `segment_subscription`, as on `list`). It runs as a
     * background job: follow it with `jobs->get($job['id'])`, then fetch the
     * file with `jobs->download($job['id'])`. One export runs at a time:
     * another while it runs is a 409 `job_in_progress`. `segment_id` also
     * needs `segments:read`.
     *
     * @param array<string, mixed> $body Optional filters.
     */
    public function export(array $body = []): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/contacts/export", null, (object) $body);
    }

    /**
     * Set one custom field to the same value on many contacts, as the
     * Contacts page's Set field does, as a background job (202, the job):
     * `key`, `value` (typed against the field; `null` clears it), optional
     * `only_empty`, and exactly one of `['contact_ids' => [...]]` or
     * `['emails' => [...]]` (up to 1,000, each a contact of this workspace)
     * or `['segment_id' => ...]` (every member, however many; also needs
     * `segments:read`). Each contact whose value changes gets
     * `contact.updated`; consent is never touched. Follow it with
     * `jobs->get($id)`. Pass an `$idempotencyKey` so a retry answers the same
     * job; one is generated when you don't.
     *
     * @param array<string, mixed> $body
     */
    public function setField(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/contacts/set-field", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * Delete many contacts in one call, as the Contacts page's bulk delete
     * does: exactly one of `['contact_ids' => [...]]` or `['emails' => [...]]`
     * (up to 1,000). Each is deleted as `delete` deletes one. The answer lists
     * `deleted` and `not_found` (not in this workspace, or already deleted),
     * so a retry is safe; `failed` lists the ones still there, to send again.
     *
     * @param array<string, mixed> $body
     */
    public function bulkDelete(array $body): Result
    {
        return $this->http->request("POST", "/contacts/bulk-delete", null, $body);
    }

    /** The contact's tags, each with where it came from and when. */
    public function listTags(string $idOrEmail): Result
    {
        return $this->http->request("GET", "/contacts/" . enc($idOrEmail) . "/tags");
    }

    /**
     * Add and remove tags on one contact (`add`, `remove`: names or `tag_…`
     * ids, up to 100 each; a new name creates the tag). Only a real change
     * fires `contact.updated` and the Tag added trigger.
     *
     * @param array<string, mixed> $body
     */
    public function updateTags(string $idOrEmail, array $body): Result
    {
        return $this->http->request("PATCH", "/contacts/" . enc($idOrEmail) . "/tags", null, $body);
    }

    /**
     * Add and remove tags on many contacts as a background job (202): `add` /
     * `remove` and exactly one of `contact_ids`, `emails` or `segment_id`.
     * Pass an idempotency key so a retry answers the same job; one is
     * generated when you don't.
     *
     * @param array<string, mixed> $body
     */
    public function setTags(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/contacts/set-tags", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * Find out whether mail to an address will arrive. It doesn't have to be a
     * contact. The free checks always run; `'deep_check' => true` also asks
     * their mail server, which costs money, and only a clear answer is
     * charged. The answer is in within 10 seconds, or `email_check.pending` is
     * set: send the same call again, or take the `contact.email_checked`
     * webhook. `'add_contact' => (object) []` adds the address unless a check
     * finds a problem with it. Decide on `email_check.recommendation`
     * (`send`, `caution` or `skip`).
     *
     * @param array<string, mixed> $body
     */
    public function checkEmail(array $body): Result
    {
        return $this->http->request("POST", "/contacts/check-email", null, $body);
    }

    /** Take one contact out of the line. An answer still on its way is dropped and not charged. */
    public function cancelEmailCheck(string $idOrEmail): Result
    {
        return $this->http->request("POST", "/contacts/" . enc($idOrEmail) . "/email-check/cancel");
    }
}

/** Checks of many contacts (`/contacts/checks`). */
final class ContactChecks extends Resource
{
    /**
     * The workspace's checks, newest first.
     *
     * @param array<string, mixed> $params
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/contacts/checks", $params);
    }

    /**
     * Iterate every row of /contacts/checks across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/contacts/checks", $params);
    }

    /**
     * Count and price a check, for free: `contact_ids`, `emails`, `all` or
     * filters. Nobody is asked yet. `estimate.max_amount` is the most it can
     * cost, and `estimate.not_supported` is who can't be checked, by provider.
     *
     * @param array<string, mixed> $body
     */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/contacts/checks", null, $body);
    }

    /** One check: how far it is, what it found and what it has cost. */
    public function get(string $id): Result
    {
        return $this->http->request("GET", "/contacts/checks/" . enc($id));
    }

    /**
     * Start it (202). This spends money: at most `estimate.max_amount`, and
     * only for clear answers. Starting it twice starts it once.
     */
    public function start(string $id): Result
    {
        return $this->http->request("POST", "/contacts/checks/" . enc($id) . "/start");
    }

    /** Stop it. Answers that are in stay, and nothing more is charged. */
    public function cancel(string $id): Result
    {
        return $this->http->request("POST", "/contacts/checks/" . enc($id) . "/cancel");
    }
}

final class ContactTags extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/contact-tags", $params);
    }

    /**
     * Iterate every row of /contact-tags across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/contact-tags", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/contact-tags", null, $body);
    }

    /** One tag, with its holder count (`contact_count`). */
    public function get(string $id): Result
    {
        return $this->http->request("GET", "/contact-tags/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/contact-tags/" . enc($id), null, $body);
    }

    /** null (204) when deleted at once; a job (202) over 5,000 holders; 409 while in use. */
    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/contact-tags/" . enc($id));
    }
}

/** Connected stores (`/integrations/connections`). */
final class IntegrationConnections extends Resource
{
    /**
     * The workspace's connected stores (cursor-paginated).
     *
     * @param array<string, mixed> $params
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/integrations/connections", $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/integrations/connections", $params);
    }

    /**
     * Connect a store. Pass an `$idempotencyKey` so a retry returns the
     * first connection instead of making a second; one is generated when you
     * don't.
     *
     * @param array<string, mixed> $body
     */
    public function create(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/integrations/connections", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * One connection, with its setup state.
     */
    public function get(string $id): Result
    {
        return $this->http->request("GET", "/integrations/connections/" . enc($id));
    }

    /**
     * Rename a connection or change its settings.
     *
     * @param array<string, mixed> $body
     */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/integrations/connections/" . enc($id), null, $body);
    }

    /**
     * Disconnect a store; its data stays until you delete it.
     */
    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/integrations/connections/" . enc($id));
    }

    /**
     * Set the key the store signs its webhooks with.
     *
     * @param array<string, mixed> $body
     */
    public function setSigningKey(string $id, array $body): Result
    {
        return $this->http->request("PUT", "/integrations/connections/" . enc($id) . "/signing-key", null, $body);
    }

    /**
     * Check the connection against the store now.
     */
    public function test(string $id): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/test");
    }

    /**
     * Set the store's API credentials (the shop domain and a custom app's client ID and secret).
     *
     * @param array<string, mixed> $body
     */
    public function setCredentials(string $id, array $body): Result
    {
        return $this->http->request("PUT", "/integrations/connections/" . enc($id) . "/credentials", null, $body);
    }

    /**
     * The webhooks the store has for this connection.
     */
    public function listWebhooks(string $id): Result
    {
        return $this->http->request("GET", "/integrations/connections/" . enc($id) . "/webhooks");
    }

    /**
     * Shopify's order count and total per month against Unitpost's.
     */
    public function reconcile(string $id): Result
    {
        return $this->http->request("GET", "/integrations/connections/" . enc($id) . "/reconcile");
    }

    /**
     * Create the store's missing webhooks and fix the wrong ones.
     */
    public function syncWebhooks(string $id): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/webhooks/sync");
    }

    /**
     * What the product index holds for this store: product, collection and
     * variant counts, when it was last read, and whether the store granted
     * access to its products.
     */
    public function getCatalog(string $id): Result
    {
        return $this->http->request("GET", "/integrations/connections/" . enc($id) . "/catalog");
    }

    /**
     * Read the store's whole catalog again, in the background (202, the
     * catalog with `status: syncing`). A read already going is left alone.
     */
    public function syncCatalog(string $id): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/catalog/sync");
    }

    /**
     * Schedule the erase of the store's data in Unitpost (202). Needs integrations:manage and contacts:write.
     */
    public function deleteData(string $id): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/data/delete");
    }

    /**
     * Undo a scheduled erase before it runs.
     */
    public function restoreData(string $id): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/data/restore");
    }

    /**
     * Start a held mass change's automations, or keep it quiet (`decision`: `start` or `keep_quiet`).
     */
    public function releaseHold(string $id, string $holdId, array $body): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/holds/" . enc($holdId) . "/release", null, (object) $body);
    }
}

/** A connection's webhook deliveries. */
final class IntegrationDeliveries extends Resource
{
    /**
     * The store's webhook deliveries, newest first (cursor-paginated; filter with status, topic, contact_id, order_id, received_after, received_before).
     *
     * @param array<string, mixed> $params
     */
    public function list(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/integrations/connections/" . enc($id) . "/deliveries", $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(string $id, array $params = []): \Generator
    {
        return $this->paginate("/integrations/connections/" . enc($id) . "/deliveries", $params);
    }

    /**
     * One delivery, with what it did.
     */
    public function get(string $id, string $deliveryId): Result
    {
        return $this->http->request("GET", "/integrations/connections/" . enc($id) . "/deliveries/" . enc($deliveryId));
    }

    /**
     * Process one delivery again.
     */
    public function replay(string $id, string $deliveryId): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/deliveries/" . enc($deliveryId) . "/replay");
    }

    /**
     * Process the failed deliveries again.
     */
    public function replayAll(string $id): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/deliveries/replay");
    }
}

/** A connection's imports (order history, customers). */
final class IntegrationImports extends Resource
{
    /**
     * The store's imports, newest first (cursor-paginated).
     *
     * @param array<string, mixed> $params
     */
    public function list(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/integrations/connections/" . enc($id) . "/imports", $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(string $id, array $params = []): \Generator
    {
        return $this->paginate("/integrations/connections/" . enc($id) . "/imports", $params);
    }

    /**
     * Start an import from the store (202).
     *
     * @param array<string, mixed> $body
     */
    public function create(string $id, array $body): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/imports", null, $body);
    }

    /**
     * One import, with its progress.
     */
    public function get(string $id, string $importId): Result
    {
        return $this->http->request("GET", "/integrations/connections/" . enc($id) . "/imports/" . enc($importId));
    }

    /**
     * Start an import that waits for a confirm.
     *
     * @param array<string, mixed> $body
     */
    public function start(string $id, string $importId, array $body = []): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/imports/" . enc($importId) . "/start", null, (object) $body);
    }

    /**
     * Stop an import; what it imported stays.
     */
    public function cancel(string $id, string $importId): Result
    {
        return $this->http->request("POST", "/integrations/connections/" . enc($id) . "/imports/" . enc($importId) . "/cancel");
    }
}

/** Attribution settings (`/attribution/settings`). */
final class AttributionSettingsResource extends Resource
{
    /**
     * The workspace's attribution settings (windows, reporting currency).
     * `['expand' => 'choices']` adds what they can be set to.
     *
     * @param array<string, mixed> $params
     */
    public function get(array $params = []): Result
    {
        return $this->http->request("GET", "/attribution/settings", $params);
    }

    /**
     * Change the attribution settings.
     *
     * @param array<string, mixed> $body
     */
    public function update(array $body): Result
    {
        return $this->http->request("PATCH", "/attribution/settings", null, $body);
    }
}

/** The attribution report (`/reports/attribution`). */
final class AttributionReports extends Resource
{
    /**
     * Revenue attributed to your emails and texts, with params days, from, to, date_basis, conversion, compare, grain, tz, top_limit.
     *
     * @param array<string, mixed> $params
     */
    public function get(array $params = []): Result
    {
        return $this->http->request("GET", "/reports/attribution", $params);
    }
}

/** Search the connected stores' products (`/products`): the ids a segment's purchase condition names. */
final class Products extends Resource
{
    /**
     * Products in the product index, by title or handle. Params: search,
     * store, ids (comma-separated store ids, at most 50), limit,
     * include_deleted, after (the last row's id while has_more is true),
     * before. Returns `{object: "list", has_more, data}`.
     *
     * @param array<string, mixed> $params
     */
    public function search(array $params = []): Result
    {
        return $this->http->request("GET", "/products", $params);
    }
}

/** Search the connected stores' collections (`/collections`): the ids a segment's purchase condition names. */
final class Collections extends Resource
{
    /**
     * Collections in the product index, by title or handle. Params: search,
     * store, ids (comma-separated store ids, at most 50), limit,
     * include_deleted, after (the last row's id while has_more is true),
     * before. Returns `{object: "list", has_more, data}`.
     *
     * @param array<string, mixed> $params
     */
    public function search(array $params = []): Result
    {
        return $this->http->request("GET", "/collections", $params);
    }
}

/** Connected stores: connections, their webhook deliveries and imports. */
final class Integrations extends Resource
{
    public IntegrationConnections $connections;
    public IntegrationDeliveries $deliveries;
    public IntegrationImports $imports;

    public function __construct(HttpClient $http)
    {
        parent::__construct($http);
        $this->connections = new IntegrationConnections($http);
        $this->deliveries = new IntegrationDeliveries($http);
        $this->imports = new IntegrationImports($http);
    }
}

/** Revenue attribution: settings and the report. */
final class Attribution extends Resource
{
    public AttributionSettingsResource $settings;
    public AttributionReports $report;

    public function __construct(HttpClient $http)
    {
        parent::__construct($http);
        $this->settings = new AttributionSettingsResource($http);
        $this->report = new AttributionReports($http);
    }

    /**
     * The orders behind every revenue figure, newest first (cursor-paginated):
     * one row per conversion, with its amounts and `credit` (the message
     * credited with it, or null). Params: `limit`, `after`, `before`, and the
     * filters `campaign_id`, `automation_id`, `contact_id`, `connection_id`,
     * `channel` (`email` or `sms`), `credited`, `occurred_after` /
     * `occurred_before` and `sent_after` / `sent_before` (ISO 8601).
     *
     * @param array<string, mixed> $params
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/attributions", self::creditedParam($params));
    }

    /**
     * Iterate every row of `list` across pages (same params, forward only).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/attributions", self::creditedParam($params));
    }

    /**
     * One attribution row (`attr_…`).
     */
    public function get(string $id): Result
    {
        return $this->http->request("GET", "/attributions/" . enc($id));
    }

    /**
     * $params with a boolean `credited` as `'true'` / `'false'`
     * (`http_build_query` would send `1` / `0`).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function creditedParam(array $params): array
    {
        if (is_bool($params['credited'] ?? null)) {
            $params['credited'] = $params['credited'] ? 'true' : 'false';
        }
        return $params;
    }
}

final class ContactFields extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/contact-fields", $params);
    }

    /**
     * Iterate every row of /contact-fields across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/contact-fields", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/contact-fields", null, $body);
    }

    /**
     * One field. `['expand' => 'used_in']` adds every template, unsent campaign and automation that reads it.
     *
     * @param array<string, mixed> $params
     */
    public function get(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/contact-fields/" . enc($id), $params);
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/contact-fields/" . enc($id), null, $body);
    }

    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/contact-fields/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function rename(string $id, array $body): Result
    {
        return $this->http->request("POST", "/contact-fields/" . enc($id) . "/rename", null, $body);
    }
}

final class Jobs extends Resource
{
    /**
     * Your background jobs, newest first (cursor-paginated), as Settings →
     * Bulk operations lists them: the kinds an API operation starts that your
     * key may read. Filter with `status` (`QUEUED`, `RUNNING`, `COMPLETED`,
     * `FAILED`, `CANCELED`) or `kind` (`contacts.export`,
     * `contact_field.delete`, …).
     *
     * @param array<string, mixed> $params `status`, `kind`, `limit`, `after`, `before`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/jobs", $params);
    }

    /** A background job (the 202 answer of a large operation); poll until it finishes. */
    public function get(string $id): Result
    {
        return $this->http->request("GET", "/jobs/" . enc($id));
    }

    /**
     * Stop a queued or running job. A running job stops after the part in
     * flight; the work already done stays. A kind that can't stop half-way (a
     * custom-field rename) is a 409 saying why. It sends no body.
     */
    public function cancel(string $id): Result
    {
        return $this->http->request("POST", "/jobs/" . enc($id) . "/cancel");
    }

    /**
     * Resume a `FAILED` job from where it stopped (202): nothing it already
     * processed runs again. Any other status is a 409. It sends no body.
     */
    public function retry(string $id): Result
    {
        return $this->http->request("POST", "/jobs/" . enc($id) . "/retry");
    }

    /**
     * A finished job's file (a contacts export's CSV) as a signed `url` that
     * expires in 5 minutes: fetch it right away, and call `download` again for
     * a fresh one. A job that isn't `COMPLETED`, or a kind with no file, is a
     * 409.
     */
    public function download(string $id): Result
    {
        return $this->http->request("GET", "/jobs/" . enc($id) . "/download");
    }
}

final class Segments extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/segments", $params);
    }

    /**
     * Iterate every row of /segments across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/segments", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/segments", null, $body);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/segments/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/segments/" . enc($id), null, $body);
    }

    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/segments/" . enc($id));
    }

    /** @param array<string, mixed> $params */
    public function listMembers(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/segments/" . enc($id) . "/contacts", $params);
    }

    /** @param array<string, mixed> $body */
    public function addMember(string $id, array $body): Result
    {
        return $this->http->request("POST", "/segments/" . enc($id) . "/contacts", null, $body);
    }

    public function removeMember(string $id, string $contact): Result
    {
        return $this->http->request("DELETE", "/segments/" . enc($id) . "/contacts/" . enc($contact));
    }

    /**
     * Opt a member (by id or email) out of this segment's sends without
     * removing it (`['subscribed' => false]`), or back in, as the members
     * table's toggle does. It stays a member. A dynamic segment has no
     * per-segment opt-out (422).
     *
     * @param array<string, mixed> $body `subscribed`.
     */
    public function updateMember(string $id, string $contact, array $body): Result
    {
        return $this->http->request("PATCH", "/segments/" . enc($id) . "/contacts/" . enc($contact), null, $body);
    }

    /**
     * How many contacts a saved segment reaches: its members, the subscribed
     * set a campaign would mail (`0` means a campaign would send nothing), and
     * a sample (which also needs `contacts:read`).
     */
    public function preview(string $id): Result
    {
        return $this->http->request("GET", "/segments/" . enc($id) . "/preview");
    }

    /**
     * Count an unsaved dynamic filter before you create the segment, as the
     * segment dialog's live count does: how many contacts match, how many of
     * them a campaign would mail, and a sample (which also needs
     * `contacts:read`). Nothing is saved.
     *
     * @param array<string, mixed> $body `filter`.
     */
    public function previewFilter(array $body): Result
    {
        return $this->http->request("POST", "/segments/preview", null, $body);
    }

    /** Starter segments: ready-made filters to create a dynamic segment from. Needs `segments:read`. */
    public function listStarters(): Result
    {
        return $this->http->request("GET", "/segments/starters");
    }

    /**
     * The workspace's managed "All subscribed contacts" segment, the
     * dashboard's "Everyone subscribed" campaign target: made the first time
     * you ask (201), the same segment after that (200). It sends no body.
     */
    public function allContacts(): Result
    {
        return $this->http->request("POST", "/segments/all-contacts");
    }
}

final class Topics extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/email/topics", $params);
    }

    /**
     * Iterate every row of /email/topics across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/email/topics", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/email/topics", null, $body);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/email/topics/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/email/topics/" . enc($id), null, $body);
    }

    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/email/topics/" . enc($id));
    }

    /**
     * Opt many contacts out of this topic as a background job (202, the job):
     * `['contact_ids' => [...]]` or `['emails' => [...]]` (up to 1,000, each a
     * contact of this workspace) or `['segment_id' => ...]` (every member,
     * however many). Each is opted out as `setTopic` would, with its webhook
     * only when it was subscribed. Follow it with `jobs->get($id)`. Pass an
     * `$idempotencyKey` so a retry answers the same job; one is generated when
     * you don't. There is no bulk opt-in.
     *
     * @param array<string, mixed> $body
     */
    public function optOut(string $id, array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/email/topics/" . enc($id) . "/opt-out", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /** @param array<string, mixed> $params */
    public function listTopics(string $contactId, array $params = []): Result
    {
        return $this->http->request("GET", "/contacts/" . enc($contactId) . "/topics", $params);
    }

    /** @param array<string, mixed> $body */
    public function setTopic(string $contactId, array $body): Result
    {
        return $this->http->request("POST", "/contacts/" . enc($contactId) . "/topics", null, $body);
    }

    /**
     * Change a contact's preferences for several topics in one call
     * (`['topics' => [['topic_id' => ..., 'subscribed' => ...]]]`, up to 50,
     * each topic once); topics left out keep theirs. Every topic is checked
     * before any is set (an unknown one is a 404 and nothing changes).
     * Answers the resolved preferences in the order sent (`object` `list`,
     * `has_more` false, `data`). Idempotent.
     *
     * @param array<string, mixed> $body
     */
    public function updateTopics(string $contactId, array $body): Result
    {
        return $this->http->request("PATCH", "/contacts/" . enc($contactId) . "/topics", null, $body);
    }
}

final class Campaigns extends Resource
{
    /**
     * Campaigns, newest first.
     *
     * @param array<string, mixed> $params `status` (one or more, comma-separated:
     *   `draft`, `scheduled`, `sending`, `paused`, `sent`, `canceled`, `failed`),
     *   `archived`, `topic_id`, `segment_id`, `limit`, `after`, `before`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/email/campaigns", $params);
    }

    /**
     * Iterate every row of /email/campaigns across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/email/campaigns", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/email/campaigns", null, $body);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/email/campaigns/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/email/campaigns/" . enc($id), null, $body);
    }

    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/email/campaigns/" . enc($id));
    }

    /**
     * @param array<string, mixed> $body `scheduled_at` (ISO 8601) schedules the draft, `null` sends now;
     *                                   omit to arm its saved send time while still ahead (otherwise it sends now).
     */
    public function send(string $id, array $body = []): Result
    {
        // Always a JSON object: json_encode([]) is `[]`, which the endpoint
        // rejects (422). `(object)` turns the default into `{}`.
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/send", null, (object) $body);
    }

    /**
     * The parts of a campaign sent over several days (`send` with `pace`),
     * first to last. Empty for one that goes out at once.
     */
    public function listParts(string $id): Result
    {
        return $this->http->request("GET", "/email/campaigns/" . enc($id) . "/parts");
    }

    /**
     * Change the days and numbers of the parts that still wait, while the
     * campaign waits for its next part or is paused. The body is the `pace` of
     * a send. `['mode' => 'all']` sends to everybody who still waits, now.
     *
     * @param array<string, mixed> $body `['mode' => 'safe']`, `['mode' => 'fixed', 'per_day' => 500]` or `['mode' => 'custom', 'parts' => [...]]`.
     */
    public function changePace(string $id, array $body): Result
    {
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/pace", null, $body);
    }

    /**
     * The templates a campaign went out with, first to last: one, or more when its
     * template was changed on the way. Each has its own `stats`.
     */
    public function listTemplates(string $id): Result
    {
        return $this->http->request("GET", "/email/campaigns/" . enc($id) . "/templates");
    }

    /**
     * Give everybody who still waits another template, subject, preview text or
     * fallbacks, while the campaign waits for its next part or is paused. Who
     * already got it keeps the email they got.
     *
     * @param array<string, mixed> $body `template_id`, `subject`, `preview_text`, `variable_fallbacks`; at least one.
     */
    public function changeTemplate(string $id, array $body): Result
    {
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/templates", null, $body);
    }

    /** How many people joined the segment since the campaign's list was fixed, and its follow-up. */
    public function getFollowUp(string $id): Result
    {
        return $this->http->request("GET", "/email/campaigns/" . enc($id) . "/follow-up");
    }

    /**
     * Make a sent or canceled campaign's follow-up: a new draft that skips
     * everyone it reached. One per campaign; nothing goes out until you send it.
     */
    public function createFollowUp(string $id): Result
    {
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/follow-up");
    }

    public function cancel(string $id): Result
    {
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/cancel");
    }

    public function pause(string $id): Result
    {
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/pause");
    }

    public function resume(string $id): Result
    {
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/resume");
    }

    /** Move a scheduled campaign back to draft so it can be edited; clears its send time. */
    public function unschedule(string $id): Result
    {
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/unschedule");
    }

    /**
     * Copy a campaign into a new draft (201). Pass $idempotencyKey so a retry
     * returns the same copy; omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body Optional `name` for the copy.
     */
    public function duplicate(string $id, array $body = [], ?string $idempotencyKey = null): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/duplicate", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /** @param array<string, mixed> $body */
    public function reschedule(string $id, array $body): Result
    {
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/reschedule", null, $body);
    }

    /**
     * Check a campaign before a send; nothing changes. With `pace`, `plan`
     * holds the days that send would take.
     *
     * @param array<string, mixed> $params `pace`: the `pace` of a send.
     */
    public function validate(string $id, array $params = []): Result
    {
        if (is_array($params['pace'] ?? null)) {
            $params['pace'] = json_encode($params['pace'], JSON_THROW_ON_ERROR);
        }
        return $this->http->request("GET", "/email/campaigns/" . enc($id) . "/validate", $params);
    }

    /**
     * The campaign's results: delivered, unique opens and clicks, unsubscribes,
     * bounces, complaints and their rates. Every rate is `null` until something
     * was sent; open and click rates are `null` when that tracking was off.
     */
    public function stats(string $id): Result
    {
        return $this->http->request("GET", "/email/campaigns/" . enc($id) . "/stats");
    }

    /**
     * `stats` for up to 100 campaigns in one read. An id that isn't one of this
     * workspace's email campaigns is left out of `data`, never an error;
     * `has_more` is always false.
     *
     * @param list<string> $ids 1–100 campaign ids.
     */
    public function listStats(array $ids): Result
    {
        return $this->http->request("GET", "/email/campaigns/stats", ["ids" => implode(",", $ids)]);
    }

    /**
     * Who the campaign would reach if sent now, member by member: `sendable`,
     * `missing_data`, `suppressed` or `excluded`, with the reason. Pass the
     * page's `next_cursor` as `after` for the next page (rows carry no `id`).
     * A page can hold fewer rows than `limit` while `has_more` is true.
     *
     * @param array<string, mixed> $params `status` (default `all`), `limit` (1–100, default 50), `after`.
     */
    public function listRecipients(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/email/campaigns/" . enc($id) . "/recipients", $params);
    }

    /**
     * After an automatic quality pause: the recipients whose message
     * hard-bounced or drew a spam complaint. They're already suppressed; this
     * is for cleaning the source list. Up to 10,000; `has_more` says it was
     * cut there.
     */
    public function listAffected(string $id): Result
    {
        return $this->http->request("GET", "/email/campaigns/" . enc($id) . "/quality/affected");
    }

    /**
     * After an automatic quality pause: take the flagged contacts out of the
     * campaign's static segment (needs `segments:write` too; a filter segment
     * is a 409). A repeat removes nothing. It doesn't resume the campaign.
     */
    public function removeAffected(string $id): Result
    {
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/quality/remove-affected");
    }

    /**
     * Ask for the review a campaign needs before it can resume after a repeat
     * quality pause (`resume` answers 409 `review_required` until then). A
     * repeat answers `already_requested: true` and notifies no one.
     */
    public function requestReview(string $id): Result
    {
        return $this->http->request("POST", "/email/campaigns/" . enc($id) . "/quality/request-review");
    }
}

final class Templates extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/email/templates", $params);
    }

    /**
     * Iterate every row of /email/templates across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/email/templates", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/email/templates", null, $body);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/email/templates/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/email/templates/" . enc($id), null, $body);
    }

    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/email/templates/" . enc($id));
    }

    /**
     * Send ONE test of the template to $body['to'] with sample variables.
     * Once a sending domain is verified it may go to anyone; until then only
     * to a member of your workspace.
     *
     * @param array<string, mixed> $body
     */
    public function testSend(string $id, array $body): Result
    {
        return $this->http->request("POST", "/email/templates/" . enc($id) . "/test-send", null, $body);
    }

    /**
     * The `subject`, `html` and `text` a send of this template would carry,
     * with your footer and branding, filled from `variables` (and from a
     * contact's fields with `contact_id`). The body is optional: `[]` renders
     * with no variables. It sends and stores nothing, so it takes no
     * idempotency key. `missing_variables` lists the variables left without a
     * value: they render as a literal `{{token}}`, and a real send would
     * refuse them. `outcome` says what a send with this data would do
     * (`rendered`, `missing_data`, `skipped`, `render_error` or
     * `render_timeout`), with `skip_reason`, `error` and `warnings`; every template
     * takes JSON lists and objects in `variables`. Needs
     * `templates:read`, and has its own per-workspace rate limit.
     *
     * @param array<string, mixed> $body Optional `variables`, `subject`, `contact_id`.
     */
    public function render(string $id, array $body = []): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/email/templates/" . enc($id) . "/render", null, (object) $body);
    }

    /**
     * Copy a template into a new draft (201): its name (with " (copy)", or
     * your `name`), subject, editor and body carry over; its status, versions
     * and usage don't. Pass $idempotencyKey so a retry returns the same copy;
     * omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body Optional `name` for the copy.
     */
    public function duplicate(string $id, array $body = [], ?string $idempotencyKey = null): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/email/templates/" . enc($id) . "/duplicate", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * Add one of the gallery's ready-made emails (unitpost.com/templates) to
     * your workspace as a draft Design template (201). `slug` names it; the
     * ones marked for paid plans answer 403 `limit_reached` on the free plan.
     * Pass $idempotencyKey so a retry returns the same template; omitted, the
     * SDK mints one.
     *
     * @param array<string, mixed> $body `slug` and an optional `name`.
     */
    public function fromLibrary(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/email/templates/from-library", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * What uses the template, and whether a change would be accepted now: the
     * campaigns that reference it, its live campaigns and automations, queued
     * sends, and `can_edit_content` / `can_unpublish` with the reason when not.
     * Read it before an edit or a delete: a content edit is refused while a
     * live campaign renders the template, and a delete while any campaign uses
     * it.
     */
    public function usage(string $id): Result
    {
        return $this->http->request("GET", "/email/templates/" . enc($id) . "/usage");
    }

    /**
     * The template's history, newest first: a version is added on every
     * publish and on every content save while it's published. It pages by
     * version number: pass the last row's `version` (an integer, not an id) as
     * `after`. There is no `before`.
     *
     * @param array<string, mixed> $params `limit` (1–100, default 20), `after`.
     */
    public function listVersions(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/email/templates/" . enc($id) . "/versions", $params);
    }

    /**
     * One version with its subject and body, to read before `restoreVersion`
     * puts it back: on a published template a restore is live at once. The body
     * is in `html`, and in `tsx` or `text` by the version's editor.
     */
    public function getVersion(string $id, int $version): Result
    {
        $v = (string) $version;
        return $this->http->request("GET", "/email/templates/" . enc($id) . "/versions/" . enc($v));
    }

    /**
     * Put a version's subject and body back, as the editor's History → Restore
     * does. It is an update, so a system template, or one a live campaign
     * renders, is refused with a 409 naming why (`usage` says so up front). On
     * a published template the restore adds a new version; history is never
     * rewritten. It sends no body.
     */
    public function restoreVersion(string $id, int $version): Result
    {
        $v = (string) $version;
        return $this->http->request("POST", "/email/templates/" . enc($id) . "/versions/" . enc($v) . "/restore");
    }
}

/**
 * Inbox conversations (`/email/threads`, `thr_…`): each received message and
 * the replies and forwards sent from it are one conversation, as Emails →
 * Received shows them.
 */
final class EmailThreads extends Resource
{
    /**
     * Every conversation (Spam included), newest activity first. `q` searches
     * the subject, the sender and the opening words. Pass the page's
     * `next_cursor` as `after` for the next page (not the last row's `id`).
     *
     * @param array<string, mixed> $params `q`, `limit` (1–100, default 50), `after`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/email/threads", $params);
    }

    /**
     * One conversation, oldest message first: what you received (with bodies)
     * and what you sent from it (status and recipients, no body).
     */
    public function get(string $id): Result
    {
        return $this->http->request("GET", "/email/threads/" . enc($id));
    }

    /**
     * Delete a conversation for good: its received messages are erased;
     * replies and forwards sent from it stay on your sent emails. It can't be
     * undone.
     */
    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/email/threads/" . enc($id));
    }

    /**
     * Reply, reply all or forward one received message of the conversation
     * (`received_email_id`): your `text`/`html` go on top and the original is
     * quoted under them. It sends now and marks the conversation read. It
     * sends real email, so pass $idempotencyKey to make a retry safe; omitted,
     * the SDK mints one.
     *
     * @param array<string, mixed> $body
     */
    public function reply(string $id, array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/email/threads/" . enc($id) . "/reply", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }
}

/**
 * Brand Kit profiles (voice, colors, pinned `/img/{id}` graphics), and the
 * imports that fill them from a website or the brand's own words. The reads
 * (`list`, `get`, `getImport`) need `templates:read`; the writes and
 * starting, accepting or canceling an import need `branding:write`, which no
 * key preset grants: tick it on the key.
 */
final class BrandKits extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/brand-kits", $params);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/brand-kits/" . enc($id));
    }

    /**
     * Name the workspace's brand (201) while it is empty. A workspace has one:
     * once it is set up this is a 403 `limit_reached` and nothing changes.
     * Another brand has a workspace of its own. Fill it with `update` or
     * `import`.
     *
     * @param array<string, mixed> $body `name`.
     */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/brand-kits", null, $body);
    }

    /**
     * Edit a profile: only the fields you send change, a list replaces the
     * list, and `null` or `""` clears a text field. `graphics` pins library
     * images by `image_id` (`img_…`). `sync_visual` on the default profile
     * also sets the email branding's accent from its colors.
     *
     * @param array<string, mixed> $body
     */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/brand-kits/" . enc($id), null, $body);
    }

    /**
     * Delete a profile. When it was the default, the oldest remaining profile
     * becomes the default. The last profile can't be deleted (409): `reset`
     * it instead. Its pinned images stay in the library.
     */
    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/brand-kits/" . enc($id));
    }

    /**
     * Clear a profile's content (voice, colors, graphics, pages), keeping its
     * name and whether it's the default. It sends no body.
     */
    public function reset(string $id): Result
    {
        return $this->http->request("POST", "/brand-kits/" . enc($id) . "/reset");
    }

    /** Make a profile the default: the one agents write with unless told otherwise. It sends no body. */
    public function setDefault(string $id): Result
    {
        return $this->http->request("POST", "/brand-kits/" . enc($id) . "/set-default");
    }

    /**
     * Add a graphic (201) from a public https image `url` (fetched once, no
     * redirects): it goes into the image library, counted against its
     * storage, and is pinned with its `role` (default `logo`). To pin an image
     * already in the library, `update` the profile's `graphics`.
     *
     * @param array<string, mixed> $body `url`, and an optional `role` and `label`.
     */
    public function addGraphic(string $id, array $body): Result
    {
        return $this->http->request("POST", "/brand-kits/" . enc($id) . "/graphics", null, $body);
    }

    /**
     * Build a profile from a website (`url`, or a bare domain) or the brand's
     * own words (`text`). It runs in the background, usually under a minute
     * (202): follow it with `getImport`. By default the result is applied when
     * it lands, to `brand_kit_id`, else to the workspace's brand while it is
     * empty; one that is set up is a 409 without its `brand_kit_id`, and
     * nothing starts. With `'review' => true` it stops at a proposal
     * (`preview_ready`) for `acceptImport`; one review import is open at a
     * time, and a new one replaces it.
     *
     * @param array<string, mixed> $body `url` or `text`, and optional `website_url`, `brand_kit_id`, `review`, `sync_visual`.
     */
    public function import(array $body): Result
    {
        return $this->http->request("POST", "/brand-kits/imports", null, $body);
    }

    /** One import: its status, the proposal once it's ready, warnings and any error. */
    public function getImport(string $id): Result
    {
        return $this->http->request("GET", "/brand-kits/imports/" . enc($id));
    }

    /**
     * Apply a review import's proposal (`preview_ready`) to a profile: voice,
     * colors and pages, and its logos and backgrounds brought into the image
     * library and pinned. The body is optional: `brand_kit_id` applies it to
     * another profile, `name` names it, `sync_visual` also sets the email
     * branding's accent. To change other fields, accept and then `update`.
     *
     * @param array<string, mixed> $body Optional `brand_kit_id`, `name`, `sync_visual`.
     */
    public function acceptImport(string $id, array $body = []): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/brand-kits/imports/" . enc($id) . "/accept", null, (object) $body);
    }

    /** Discard a review import's proposal or stop its crawl. It sends no body. */
    public function cancelImport(string $id): Result
    {
        return $this->http->request("POST", "/brand-kits/imports/" . enc($id) . "/cancel");
    }
}

final class Domains extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/email/domains", $params);
    }

    /**
     * Iterate every row of /email/domains across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/email/domains", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/email/domains", null, $body);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/email/domains/" . enc($id));
    }

    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/email/domains/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/email/domains/" . enc($id), null, $body);
    }

    public function verify(string $id): Result
    {
        return $this->http->request("POST", "/email/domains/" . enc($id) . "/verify");
    }

    /** Read-only DNS diagnosis: per-record answers and ranked findings with fixes. */
    public function diagnose(string $id): Result
    {
        return $this->http->request("GET", "/email/domains/" . enc($id) . "/diagnose");
    }

    // Sender addresses (`/email/senders`, `sndr_…`): saved From addresses.

    /**
     * Your saved From addresses, as the domain page lists them and the
     * dashboard's From pickers offer them: each a mailbox on one of your
     * domains, with its display name and `from`, the value to send with.
     * `domain_id` keeps one domain's. A sender can send once its domain can.
     *
     * @param array<string, mixed> $params `domain_id`, `limit`, `after`, `before`.
     */
    public function listSenders(array $params = []): Result
    {
        return $this->http->request("GET", "/email/senders", $params);
    }

    /**
     * Save a From address on one of your domains (201). The domain may still be
     * verifying. A mailbox already saved on that domain is a 409, so a retry
     * never saves it twice.
     *
     * @param array<string, mixed> $body `address` and an optional `display_name`.
     */
    public function createSender(array $body): Result
    {
        return $this->http->request("POST", "/email/senders", null, $body);
    }

    /** One saved From address. */
    public function getSender(string $id): Result
    {
        return $this->http->request("GET", "/email/senders/" . enc($id));
    }

    /**
     * Change a sender's display name (`null` or `""` clears it), the only
     * field that changes: a different mailbox is a new sender.
     *
     * @param array<string, mixed> $body `display_name`.
     */
    public function updateSender(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/email/senders/" . enc($id), null, $body);
    }

    /**
     * Remove a saved From address from the pickers. Templates and campaigns
     * that send from it keep their From.
     */
    public function deleteSender(string $id): Result
    {
        return $this->http->request("DELETE", "/email/senders/" . enc($id));
    }
}

final class Webhooks extends Resource
{
    /** @param array<string, mixed> $params */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/webhooks", $params);
    }

    /**
     * Iterate every row of /webhooks across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/webhooks", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/webhooks", null, $body);
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/webhooks/" . enc($id));
    }

    /** @param array<string, mixed> $body */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/webhooks/" . enc($id), null, $body);
    }

    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/webhooks/" . enc($id));
    }

    public function test(string $id): Result
    {
        return $this->http->request("POST", "/webhooks/" . enc($id) . "/test");
    }

    /** New signing secret, returned once; the old one co-signs for 24 h. */
    public function rotateSecret(string $id): Result
    {
        return $this->http->request("POST", "/webhooks/" . enc($id) . "/rotate-secret");
    }

    /**
     * The endpoint's delivery log, newest first (cursor-paginated). Narrow it
     * with `status` (one or more of `pending`, `queued`, `retrying`,
     * `succeeded`, `failed`, `exhausted`, comma-separated, e.g.
     * `'failed,exhausted'`) and `event_type` (e.g. `'email.bounced'`). A filter
     * value it can't apply is a `422` naming it, never dropped.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`, `status`, `event_type`.
     */
    public function listDeliveries(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/webhooks/" . enc($id) . "/deliveries", $params);
    }

    /**
     * Iterate every delivery of the endpoint (lazily, as a Generator), with
     * the same filters as `listDeliveries`.
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAllDeliveries(string $id, array $params = []): \Generator
    {
        return $this->paginate("/webhooks/" . enc($id) . "/deliveries", $params);
    }

    /**
     * Deliver one event to the endpoint again (202), as the dashboard's Replay
     * does. The same event goes out with the same id, so a receiver that
     * dedupes on it treats the replay as the delivery it already has. The
     * webhook must be enabled: a disabled or suspended one is a 409 (re-enable
     * it with `update` first). Find deliveries with `listDeliveries`. It sends
     * no body.
     */
    public function replayDelivery(string $id, string $deliveryId): Result
    {
        return $this->http->request("POST", "/webhooks/" . enc($id) . "/deliveries/" . enc($deliveryId) . "/replay");
    }

    /**
     * Deliver the backlog (202): the deliveries held while the webhook was
     * suspended (`queued`), as the dashboard's "Retry queued" does. With
     * `['include_failed' => true]`, also the ones that failed for good
     * (`failed`, `exhausted`). The webhook must be enabled: a disabled or
     * suspended one is a 409 (re-enable it with `update` first); re-enabling
     * never delivers the backlog on its own. `flushed` counts the deliveries
     * handed back.
     *
     * @param array<string, mixed> $body Optional `include_failed`.
     */
    public function flush(string $id, array $body = []): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/webhooks/" . enc($id) . "/flush", null, (object) $body);
    }

    /** @param array<string, string> $headers */
    public function verify(string $payload, string $secret, array $headers, int $toleranceSeconds = 300): mixed
    {
        return verifyWebhook($payload, $secret, $headers, $toleranceSeconds);
    }
}

final class ApiKeys extends Resource
{
    /**
     * The workspace's API keys (prefix, scope, capabilities, last use; never
     * the secret). With an API key or an MCP sign-in it needs `apikeys:read`,
     * which no key preset includes.
     *
     * @param array<string, mixed> $params
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/api-keys", $params);
    }

    /**
     * Iterate every row of /api-keys across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/api-keys", $params);
    }

    /**
     * One key's last 24 hours: how many requests it made, how many were
     * answered 4xx, 5xx or 429, and when it was last used. Check it before you
     * revoke a key (is anything still calling with it?) or when an
     * integration's calls fail. Needs `apikeys:read`, which no key preset
     * includes.
     */
    public function usage(string $id): Result
    {
        return $this->http->request("GET", "/api-keys/" . enc($id) . "/usage");
    }
}

/**
 * The workspace's API request log: one row per call. Needs `apikeys:read`,
 * which no key preset includes.
 */
final class Logs extends Resource
{
    /**
     * Your workspace's API request log, newest first (cursor-paginated,
     * `rlog_` ids): each call's `method`, `path`, `status`, time taken
     * (`duration_ms`), the API key that made it (`api_key_id`) and its
     * `x-request-id` (`request_id`: quote it to support). Never the caller's
     * IP and never a body. Narrow it with `status` (a code such as `429`, or a
     * class: `2xx`, `3xx`, `4xx` or `5xx`), `api_key_id` (`key_…`), `method`
     * (`GET`, `POST`, `PUT`, `PATCH` or `DELETE`), `path_prefix` (e.g.
     * `/email/campaigns`, at most 200 characters), `request_id` (the
     * `x-request-id` a response carried) and `created_after` /
     * `created_before` (ISO 8601 with `Z` or an offset); an unknown key is a
     * 422. Rows are kept 30 days. Needs `apikeys:read`, which no key preset
     * includes, and has its own per-workspace rate limit.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`, `status`, `api_key_id`, `method`, `path_prefix`, `request_id`, `created_after`, `created_before`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/logs", $params);
    }
}

final class Suppressions extends Resource
{
    /**
     * Your workspace's suppressed addresses, newest first (cursor-paginated).
     * Narrow it with `q` (part of the address, at most 200 characters),
     * `reason` (`bounce`, `complaint`, `unsubscribe`, `manual`, `import` or
     * `api`) and `created_after` / `created_before` (ISO 8601 with `Z` or an
     * offset). `scope` is deprecated and ignored. A filter value it can't apply
     * is a `422` naming it, never dropped.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`, `q`, `reason`, `created_after`, `created_before`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/suppressions", $params);
    }

    /**
     * Iterate every row of /suppressions across pages (lazily, as a
     * Generator), with the same filters as `list`.
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/suppressions", $params);
    }

    /** @param array<string, mixed> $body */
    public function create(array $body): Result
    {
        return $this->http->request("POST", "/suppressions", null, $body);
    }

    public function get(string $idOrEmail): Result
    {
        return $this->http->request("GET", "/suppressions/" . enc($idOrEmail));
    }

    public function delete(string $idOrEmail): Result
    {
        return $this->http->request("DELETE", "/suppressions/" . enc($idOrEmail));
    }

    /**
     * Un-suppress many addresses in one call, as the Suppressions page's bulk
     * remove does: exactly one of `['suppression_ids' => [...]]` or
     * `['emails' => [...]]` (up to 100). Each is removed as `delete` removes
     * one. The answer lists `deleted`, `not_found` (not on the list, or
     * already removed) and `failed` (a spam complaint or a Unitpost-wide block
     * stays), so a retry is safe.
     *
     * @param array<string, mixed> $body
     */
    public function bulkDelete(array $body): Result
    {
        return $this->http->request("POST", "/suppressions/bulk-delete", null, $body);
    }
}

/**
 * The workspace's image library: the images a template embeds. Each image's
 * `path` (`/img/…`) is what a template's `<Image src>` (or `<img src>`) takes;
 * `url` is its public address. Reads need `templates:read`, writes
 * `templates:write`.
 */
/**
 * Files (`/files`, `file_` ids): bytes handed to the API for one `purpose`,
 * which an operation then takes by `file_id` (a brand document, the SMS
 * opt-in evidence on a quote or resubmission, a library image, the logo). A
 * file is private, metadata-only on the API, and expires 24 hours after it is
 * created; what uses it keeps its own copy. `sms_*` purposes need
 * `sms:manage`, `image` needs `templates:write` or `branding:write`
 * (ADR-0159).
 */
final class Files extends Resource
{
    /**
     * The workspace's unexpired files, newest first (cursor-paginated).
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`, `purpose`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/files", $params);
    }

    /**
     * Create a file (201) one of three ways: a public https `url` (fetched
     * once, no redirects, no private addresses), base64 `data` with its
     * `content_type` (up to about 4 MB), or neither, with `content_type` and
     * `size_bytes`: an upload session, whose `upload` says where to PUT the
     * bytes, with exactly `upload['headers']`. The bytes decide the type.
     * Pass $idempotencyKey so a retry makes one file; omitted, the SDK mints
     * one.
     *
     * @param array<string, mixed> $body `purpose`, and `url`, `data` + `content_type`, or `content_type` + `size_bytes`; an optional `filename`.
     */
    public function create(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/files", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /**
     * One file's metadata (never its bytes). Reading an `awaiting_upload`
     * file checks its upload, which makes it `ready` or `failed`.
     */
    public function get(string $id): Result
    {
        return $this->http->request("GET", "/files/" . enc($id));
    }

    /** Delete a file before it expires. What already used it keeps its copy. */
    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/files/" . enc($id));
    }
}

final class LibraryImages extends Resource
{
    /**
     * The library, newest first (cursor-paginated).
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/library-images", $params);
    }

    /**
     * Iterate every row of /library-images across pages (lazily, as a Generator).
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/library-images", $params);
    }

    /**
     * Add an image (201) from a public https `url` (fetched once, no
     * redirects, no private addresses) or base64 `data` with its
     * `content_type`: PNG, JPEG, GIF or WebP up to 5 MB, counted against the
     * plan's image storage (403 `limit_reached`). Pass $idempotencyKey so a
     * retried upload stores one image; omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body `url` or `data` + `content_type`, and an optional `filename` and `alt`.
     */
    public function create(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/library-images", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    public function get(string $id): Result
    {
        return $this->http->request("GET", "/library-images/" . enc($id));
    }

    /**
     * Change the alt text the image suggests when it's inserted.
     *
     * @param array<string, mixed> $body `alt` (`null` or `""` clears it).
     */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/library-images/" . enc($id), null, $body);
    }

    /**
     * Remove an image from the library. While a template, a campaign or sent
     * mail uses it, the answer is a 409 `resource_in_use` naming them
     * (`details`). $force (sent as `?force=true`) deletes it anyway: those
     * emails then show a broken image wherever it isn't cached yet.
     */
    public function delete(string $id, bool $force = false): Result
    {
        return $this->http->request("DELETE", "/library-images/" . enc($id), $force ? ['force' => 'true'] : null);
    }
}

/**
 * The look marketing emails' footer and the hosted unsubscribe page share, as
 * Settings → Unsubscribe and footer shows it. Reading it needs `templates:read`; the writes
 * need `branding:write`, which no key preset grants: tick it on the key.
 */
final class Branding extends Resource
{
    /** Colors, font, company name and postal address, the unsubscribe page, the footer, the logo; `null` means the default. */
    public function get(): Result
    {
        return $this->http->request("GET", "/branding");
    }

    /**
     * Change branding: only the fields you send change, and `null` restores a
     * default. Hiding the "Sent with Unitpost" mark needs a paid plan
     * (403 `limit_reached`).
     *
     * @param array<string, mixed> $body
     */
    public function update(array $body): Result
    {
        return $this->http->request("PATCH", "/branding", null, $body);
    }

    /**
     * Replace the logo, from a public https `url` or base64 `data` (PNG, JPEG,
     * GIF or WebP, up to 5 MB).
     *
     * @param array<string, mixed> $body `url`, or `data` + `content_type`; optional `filename`.
     */
    public function setLogo(array $body): Result
    {
        return $this->http->request("PUT", "/branding/logo", null, $body);
    }

    /** Clear the brand logo (the workspace image shows instead, else none). It sends no body and answers the branding. */
    public function removeLogo(): Result
    {
        return $this->http->request("DELETE", "/branding/logo");
    }
}

/**
 * The calling credential (`whoami`, which any valid credential may read), the
 * activity log (`listActivity`, which needs `activity:read`), and the
 * workspace's name and image. `update`, `setImage` and `removeImage` need
 * `branding:write`. No key preset grants either capability: tick it on the
 * key. Deleting the workspace stays in the dashboard.
 */
final class Workspace extends Resource
{
    /**
     * Who is calling: the workspace, the credential (an API key or an OAuth
     * sign-in, never its secret), its `capabilities` and the workspace's rate
     * limit. Call it first to see what the credential may do: a call that
     * needs a capability it lacks answers 403 `insufficient_scope`. It needs no
     * capability: any valid credential may read it.
     */
    public function whoami(): Result
    {
        return $this->http->request("GET", "/whoami");
    }

    /**
     * The workspace activity log, newest first (cursor-paginated, `act_` ids):
     * what changed, when, who changed it (`actor.name`: a teammate, `System`,
     * `Ask Unit`) and, for a change made over the API, MCP or Ask Unit, how
     * (`actor.via`, with the API key). The rows the dashboard's Activity page
     * and each record's timeline show. Narrow it with `subject` (`contact`,
     * `segment`, `topic`, `field`, `template`, `component`, `campaign`,
     * `email`, `domain`, `sender_email`, `library_image`, `api_key`,
     * `webhook`, `suppression`, `message`, `handle` or `workspace`) and
     * `subject_id` (one record's changes), `contact_id`, `campaign_id`, `q`
     * (part of the record's name or the actor's, at most 200 characters) and
     * `channel` (`'email'`: without the SMS rows); an unknown key is a 422.
     * Needs `activity:read`, which no key preset includes: the log names your
     * teammates.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`, `subject`, `subject_id`, `contact_id`, `campaign_id`, `q`, `channel`.
     */
    public function listActivity(array $params = []): Result
    {
        return $this->http->request("GET", "/activity", $params);
    }

    /**
     * Iterate every activity row (lazily, as a Generator), with the same
     * filters as `listActivity`.
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAllActivity(array $params = []): \Generator
    {
        return $this->paginate("/activity", $params);
    }

    /**
     * Rename the workspace.
     *
     * @param array<string, mixed> $body `name`.
     */
    public function update(array $body): Result
    {
        return $this->http->request("PATCH", "/workspace", null, $body);
    }

    /**
     * Replace the workspace image (its avatar in the dashboard, and the email
     * logo when there's no brand logo), from a public https `url` or base64
     * `data` (PNG, JPEG, GIF or WebP, up to 5 MB).
     *
     * @param array<string, mixed> $body `url`, or `data` + `content_type`; optional `filename`.
     */
    public function setImage(array $body): Result
    {
        return $this->http->request("PUT", "/workspace/image", null, $body);
    }

    /** Clear the workspace image. It sends no body and answers the workspace. */
    public function removeImage(): Result
    {
        return $this->http->request("DELETE", "/workspace/image");
    }
}

/**
 * The workspace's monthly spend caps and what each counted this UTC calendar
 * month. `sms_purchases` caps the SMS carrier purchases API keys and apps
 * confirm (`sms.quotes.confirm`). Reading needs `sms:read`, `sms:purchase` or
 * `spend_caps:write`; `update` needs `spend_caps:write`, which no key preset
 * includes and only the workspace owner can give a key.
 */
final class SpendCaps extends Resource
{
    /**
     * `{ object: "spend_caps", sms_purchases: { cap_cents, max_cents,
     * spent_cents, period_start, period_end } }`. A `cap_cents` of `null` means
     * none, so every API purchase is refused with `403 api_spend_cap_not_set`;
     * the cap that applies is the lower of `cap_cents` and `max_cents`.
     */
    public function get(): Result
    {
        return $this->http->request("GET", "/spend-caps");
    }

    /**
     * Set caps: `['sms_purchases' => ['cap_cents' => <whole cents >= 0> | null]]`.
     * Only the caps you send change; `null` clears it. A workspace its
     * organization pays for answers `403 billed_by_organization`: its
     * organization sets the cap with `sms_purchases_cap_cents` on the
     * organization's workspace update.
     *
     * @param array<string, mixed> $body
     */
    public function update(array $body): Result
    {
        return $this->http->request("PATCH", "/spend-caps", null, $body);
    }
}

/**
 * Automations: event-driven journeys (`atm_…`) and their runs
 * (`run_…`). Build the graph as a draft (`create`, `update`), check it
 * (`validate`, `simulate`), then `publish` it; every write that can send
 * (publish, resume, unpublish, enroll, retries, skip-wait) needs
 * `automations:publish`, reads `automations:read`, drafts
 * `automations:write`.
 */
final class Automations extends Resource
{
    /**
     * Your automations, newest first, cursor-paginated.
     * `['archived' => true]` lists archived automations instead of the
     * current ones; a boolean `archived` is sent as `true` / `false`.
     *
     * @param array<string, mixed> $params `limit`, `after`, `before`, `archived`.
     */
    public function list(array $params = []): Result
    {
        return $this->http->request("GET", "/automations", self::boolParam($params, 'archived'));
    }

    /**
     * Iterate every automation across pages (lazily, as a Generator), with
     * the same filters as `list`.
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAll(array $params = []): \Generator
    {
        return $this->paginate("/automations", self::boolParam($params, 'archived'));
    }

    /**
     * Create a draft (201) from a `definition` graph, or from a `blueprint`
     * with its `blueprint_params`. Nothing runs until `publish`. Pass
     * $idempotencyKey so a retry creates one automation; omitted, the SDK
     * mints one.
     *
     * @param array<string, mixed> $body `name`, `description`, and a `definition` (with an optional `policy`) or a `blueprint` (with its `blueprint_params`).
     */
    public function create(array $body, ?string $idempotencyKey = null): Result
    {
        return $this->http->request("POST", "/automations", null, $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /** One automation with its draft and published graphs, policy and `heads_up`. */
    public function get(string $id): Result
    {
        return $this->http->request("GET", "/automations/" . enc($id));
    }

    /**
     * Change the draft: a `definition` or `policy` replaces the stored one
     * wholesale.
     *
     * @param array<string, mixed> $body `name`, `description`, `definition`, `policy`.
     */
    public function update(string $id, array $body): Result
    {
        return $this->http->request("PATCH", "/automations/" . enc($id), null, $body);
    }

    /** Delete an automation for good. An archived one goes with whatever it still runs; any other is refused (`409`) while runs are in progress. */
    public function delete(string $id): Result
    {
        return $this->http->request("DELETE", "/automations/" . enc($id));
    }

    /** Ready-made journeys (welcome series, abandoned cart, …) and the params each needs. */
    public function blueprints(): Result
    {
        return $this->http->request("GET", "/automations/blueprints");
    }

    /**
     * The block catalog: every trigger and step with its config schema, or,
     * with `automation_id` and `node_id`, the data paths one block of that
     * automation can read. `section` (`all`, `blocks` or `paths`) narrows it.
     *
     * @param array<string, mixed> $params `automation_id`, `node_id`, `section`.
     */
    public function catalog(array $params = []): Result
    {
        return $this->http->request("GET", "/automations/catalog", $params);
    }

    /**
     * Check the draft, or a proposed `definition` / `policy` (nothing is
     * saved): `errors`, `warnings` and the `readiness` checklist.
     *
     * @param array<string, mixed> $body Optional `definition`, `policy`.
     */
    public function validate(string $id, array $body = []): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/automations/" . enc($id) . "/validate", null, (object) $body);
    }

    /**
     * What publishing the draft would change: removed blocks, runs parked on
     * them, stale sends. `['backfill' => true]` also counts who a backfill
     * would start (a segment or topic trigger); a boolean is sent as `true` /
     * `false`.
     *
     * @param array<string, mixed> $params `backfill`.
     */
    public function publishPreview(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/automations/" . enc($id) . "/publish", self::boolParam($params, 'backfill'));
    }

    /**
     * Publish the draft as the live version: it starts running for new
     * events and can send. Pass $idempotencyKey to make a
     * retry safe; omitted, the SDK mints one.
     *
     * @param array<string, mixed> $body Optional `changelog`, `removed_blocks` (`move_to_next` or `end`), `send_stale`.
     */
    public function publish(string $id, array $body = [], ?string $idempotencyKey = null): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/automations/" . enc($id) . "/publish", null, (object) $body, $idempotencyKey ?? bin2hex(random_bytes(16)));
    }

    /** Stop new runs and freeze runs in progress at their next step (a run on a wait is held when its wait ends); a message held more than 7 days is not sent on resume unless send_stale is true. */
    public function pause(string $id): Result
    {
        return $this->http->request("POST", "/automations/" . enc($id) . "/pause");
    }

    /**
     * Resume a paused automation; `runs` says how many held runs continue and
     * how many expired.
     *
     * @param array<string, mixed> $body Optional `send_stale` (also send held messages older than 7 days).
     */
    public function resume(string $id, array $body = []): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/automations/" . enc($id) . "/resume", null, (object) $body);
    }

    /**
     * Back to draft: a live automation's runs in progress finish; a paused
     * one's held runs end unless `held_runs` is "release" (refused while the
     * pause's cause holds). `runs` counts what happened.
     */
    public function unpublish(string $id, array $body = []): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/automations/" . enc($id) . "/unpublish", null, (object) $body);
    }

    /** Switch it off and keep it restorable: runs in progress are canceled, it turns read-only, and it is deleted for good at `delete_after` unless unarchived. */
    public function archive(string $id): Result
    {
        return $this->http->request("POST", "/automations/" . enc($id) . "/archive");
    }

    /** Restore an archived automation, switched off: `paused` if it was published, else `draft`. */
    public function unarchive(string $id): Result
    {
        return $this->http->request("POST", "/automations/" . enc($id) . "/unarchive");
    }

    /**
     * Dry run for one contact (real or made up): which messages they'd get,
     * when, and which branches. Nothing is sent.
     *
     * @param array<string, mixed> $body A real contact's `email` or `contact_id`, or a made-up `contact` (with `phone`, `sms_consent`); optional `event_data`, `version` (`draft` or `live`).
     */
    public function simulate(string $id, array $body): Result
    {
        // `(object)` so an empty body is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/automations/" . enc($id) . "/simulate", null, (object) $body);
    }

    /**
     * One automation's runs, newest first, cursor-paginated by run id:
     * `after` is the last run's `id` (the next, older page), `before` the
     * first run's (the previous, newer page). `status` is a run status, or
     * `live` (active + waiting) / `problems` (failed + canceled);
     * `contact_id` (`con_…`) keeps one contact's runs; `block` (a block id)
     * the runs at that block now or that failed at it; `backfill` (a
     * `job_…` id) the runs one backfill started.
     *
     * @param array<string, mixed> $params `status`, `contact_id`, `block`, `backfill`, `limit`, `after`, `before`.
     */
    public function listRuns(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/automations/" . enc($id) . "/runs", $params);
    }

    /**
     * Iterate every run of one automation (lazily, as a Generator), with the
     * same filters as `listRuns`.
     *
     * @param array<string, mixed> $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function listAllRuns(string $id, array $params = []): \Generator
    {
        return $this->paginate("/automations/" . enc($id) . "/runs", $params);
    }

    /**
     * One contact's runs (`con_…` id or email) across every automation: the
     * ones in progress first, with the block each is at, then the latest
     * finished ones, each with its automation's name. Also needs
     * `contacts:read`.
     */
    public function listRunsForContact(string $contactIdOrEmail): Result
    {
        return $this->http->request("GET", "/contacts/" . enc($contactIdOrEmail) . "/automation-runs");
    }

    /**
     * How the automation is running: runs by status over the last `days`
     * (1–90, default 7) and over its lifetime, the goal rate, and per block
     * of the live version the runs that entered, succeeded, failed and wait
     * there now. Counts only: filter `listRuns` by `status` or `block` for
     * the runs.
     *
     * @param array<string, mixed> $params `days`.
     */
    public function stats(string $id, array $params = []): Result
    {
        return $this->http->request("GET", "/automations/" . enc($id) . "/stats", $params);
    }

    /**
     * Start one run of a manual-trigger automation for one contact
     * (`contact_id` or `email`), 202: the policy may still decline it. It
     * can send. Retries with the same `idempotency_key` enroll once: the
     * body's key wins, then $idempotencyKey; with neither, the SDK mints one.
     *
     * @param array<string, mixed> $body `contact_id` or `email`; optional `idempotency_key`.
     */
    public function enroll(string $id, array $body, ?string $idempotencyKey = null): Result
    {
        $body['idempotency_key'] = $body['idempotency_key'] ?? $idempotencyKey ?? bin2hex(random_bytes(16));
        return $this->http->request("POST", "/automations/" . enc($id) . "/runs", null, $body);
    }

    /**
     * Would enrolling this contact start a run now, and if not, which check
     * stops it. Nothing changes.
     *
     * @param array<string, mixed> $body `contact_id` or `email`.
     */
    public function previewEnrollment(string $id, array $body): Result
    {
        return $this->http->request("POST", "/automations/" . enc($id) . "/runs/preview", null, $body);
    }

    /** One run: its step timeline, where it waits, the trigger it started from and the pinned graph. */
    public function getRun(string $runId): Result
    {
        return $this->http->request("GET", "/automations/runs/" . enc($runId));
    }

    /** Stop one live run (`409` when it already ended). */
    public function cancelRun(string $runId): Result
    {
        return $this->http->request("POST", "/automations/runs/" . enc($runId) . "/cancel");
    }

    /** End the wait a run is parked on: a Wait continues and a Wait for event takes its Timeout path, on the engine's next tick. */
    public function skipWait(string $runId): Result
    {
        return $this->http->request("POST", "/automations/runs/" . enc($runId) . "/skip-wait");
    }

    /** Continue a failed run from the block that failed, on the live version. */
    public function retryRun(string $runId): Result
    {
        return $this->http->request("POST", "/automations/runs/" . enc($runId) . "/retry");
    }

    /**
     * Retry every run that failed at or after `since` (up to `limit`;
     * `cursor` continues).
     *
     * @param array<string, mixed> $body `since` (ISO 8601); optional `limit` (default and max 200), `cursor` (the previous call's `next_cursor`).
     */
    public function retryFailedRuns(string $id, array $body): Result
    {
        return $this->http->request("POST", "/automations/" . enc($id) . "/runs/retry", null, $body);
    }

    /**
     * Cancel the automation's live runs (all, or only `active` / `waiting`).
     *
     * @param array<string, mixed> $body Optional `status` (`live`, the default, `active` or `waiting`).
     */
    public function cancelRuns(string $id, array $body = []): Result
    {
        // `(object)` so the default is sent as `{}`, not `[]`.
        return $this->http->request("POST", "/automations/" . enc($id) . "/runs/cancel", null, (object) $body);
    }

    /**
     * Stop one contact's live runs (`con_…` id or email) in every automation,
     * or only in `automation_ids`. The automations keep running for everyone
     * else. Needs `automations:write`.
     *
     * @param array<string, mixed> $body
     */
    public function cancelRunsForContact(string $contactIdOrEmail, array $body = []): Result
    {
        return $this->http->request("POST", "/contacts/" . enc($contactIdOrEmail) . "/automation-runs/cancel", null, (object) $body);
    }

    /**
     * $params with a boolean $key (`archived`, `backfill`) as `'true'` /
     * `'false'` (`http_build_query` would send `1` / `0`).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function boolParam(array $params, string $key): array
    {
        if (is_bool($params[$key] ?? null)) {
            $params[$key] = $params[$key] ? 'true' : 'false';
        }
        return $params;
    }
}

/**
 * Custom events (`POST /events`): what your backend tells Unitpost happened
 * to a contact (`order.placed`). A published automation whose trigger names
 * the event starts a run, so an emit can send. `events:emit` is the only
 * capability it needs (safe to embed in a product backend).
 */
final class Events extends Resource
{
    /**
     * Record one event (201) for a contact (`contact_id` or `email`).
     * Retries with the same `idempotency_key` record it once: the body's key
     * wins, then $idempotencyKey; with neither, the SDK mints one. An
     * `email` that isn't a contact yet becomes one when a live automation
     * that needs a contact starts from the event; pass
     * `'create_contact' => false` to keep guests out.
     *
     * @param array<string, mixed> $body `name`, and `contact_id` or `email`; optional `data`, `idempotency_key`.
     */
    public function emit(array $body, ?string $idempotencyKey = null): Result
    {
        $body['idempotency_key'] = $body['idempotency_key'] ?? $idempotencyKey ?? bin2hex(random_bytes(16));
        return $this->http->request("POST", "/events", null, $body);
    }

    /**
     * Record up to 500 live events in one request (200). Each item is
     * answered on its own: `data` the accepted ones, `errors` the refused
     * ones, by `index`. An item's `idempotency_key` deduplicates for 24
     * hours, as on `emit`. Pass one on every item to make a retry safe.
     *
     * @param array<string, mixed> $body `{ events: [...] }`.
     */
    public function emitBatch(array $body): Result
    {
        return $this->http->request("POST", "/events/batch", null, $body);
    }

    /** The event names this workspace has emitted, with the payload keys seen. Needs `automations:read`. */
    public function listDefinitions(): Result
    {
        return $this->http->request("GET", "/events/definitions");
    }

    // `GET`/`PATCH /events/properties` ship with event history: they come back
    // here when EVENT_HISTORY_LAUNCHED publishes them (Gemini r8 on #2139).
}

final class Usage extends Resource
{
    public function get(): Result
    {
        return $this->http->request("GET", "/usage");
    }
}
