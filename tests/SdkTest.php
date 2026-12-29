<?php

declare(strict_types=1);

namespace Unitpost\Tests;

use PHPUnit\Framework\TestCase;
use Unitpost\Client;
use Unitpost\Generated\SmsBrand;
use Unitpost\WebhookVerificationError;
use function Unitpost\verifyWebhook;
use function Unitpost\webhookEvents;

final class SdkTest extends TestCase
{
    private const SECRET = 'whsec_dGVzdC1zZWNyZXQtMTIzNDU2Nzg5MA';

    public function testSendReturnsDataAndSetsHeaders(): void
    {
        $seen = [];
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => function (string $method, string $url, array $headers, ?string $body) use (&$seen) {
                $seen = compact('method', 'url', 'headers', 'body');
                return ['status' => 200, 'headers' => [], 'body' => json_encode(['id' => 'em_1', 'status' => 'queued'])];
            },
        ]);
        $result = $client->email->send(['from' => 'a@test.com', 'to' => 'b@test.com', 'html' => '<p>hi</p>']);
        $this->assertNull($result->error);
        $this->assertSame('em_1', $result->data['id']);
        $this->assertSame('POST', $seen['method']);
        $this->assertStringContainsString('/api/v1/email', $seen['url']);
        $joined = implode("\n", $seen['headers']);
        $this->assertStringContainsString('Authorization: Bearer test_key', $joined);
        $this->assertStringContainsString('User-Agent: unitpost-php/', $joined);
    }

    public function testSmsCampaignSendWithoutOptionsSendsAJsonObject(): void
    {
        $bodies = [];
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => function (string $method, string $url, array $headers, ?string $body) use (&$bodies) {
                $bodies[] = $body;
                return ['status' => 200, 'headers' => [], 'body' => json_encode(['id' => 'smscmp_1'])];
            },
        ]);
        $this->assertNull($client->sms->campaigns->send('smscmp_1')->error);
        $this->assertNull($client->sms->campaigns->send('smscmp_1', ['scheduled_at' => '2026-11-01T09:00:00Z'])->error);
        $this->assertSame('{}', $bodies[0]);
        $this->assertSame('{"scheduled_at":"2026-11-01T09:00:00Z"}', $bodies[1]);
    }

    public function testBooleanFiltersAreSentAsWords(): void
    {
        $urls = [];
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => function (string $method, string $url) use (&$urls) {
                $urls[] = $url;
                return ['status' => 200, 'headers' => [], 'body' => '{"data":[]}'];
            },
        ]);
        $client->contacts->list(['email_check_pending' => true]);
        $client->contacts->list(['email_check_pending' => false, 'limit' => 5]);
        $this->assertStringEndsWith('?email_check_pending=true', $urls[0]);
        $this->assertStringEndsWith('?email_check_pending=false&limit=5', $urls[1]);
    }

    public function testMapsNon2xxToTypedError(): void
    {
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => fn () => [
                'status' => 422,
                'headers' => [],
                'body' => json_encode(['error' => ['code' => 'validation_error', 'message' => 'bad from']]),
            ],
        ]);
        $result = $client->email->send(['from' => 'x', 'to' => 'y']);
        $this->assertNull($result->data);
        $this->assertSame('validation_error', $result->error->code);
        $this->assertSame(422, $result->error->status);
    }

    public function testErrorCarriesDocUrlAndDetails(): void
    {
        // A 429 sending cap names which cap in details[].code and links the
        // guide that explains it.
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => fn () => [
                'status' => 429,
                'headers' => [],
                'body' => json_encode(['error' => [
                    'code' => 'quota_exceeded',
                    'message' => 'Daily sending limit reached.',
                    'details' => [['field' => '', 'code' => 'daily_quota_exceeded', 'message' => 'Daily sending limit reached.']],
                    'doc_url' => 'https://www.unitpost.com/docs/rate-limits#rl-plan-caps',
                ]]),
            ],
        ]);
        $result = $client->email->send(['from' => 'x', 'to' => 'y']);
        $this->assertSame('quota_exceeded', $result->error->code);
        $this->assertSame('https://www.unitpost.com/docs/rate-limits#rl-plan-caps', $result->error->docUrl);
        $this->assertSame('daily_quota_exceeded', $result->error->details[0]['code']);
    }

    public function testErrorWithoutDocUrlLeavesItNull(): void
    {
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => fn () => [
                'status' => 422,
                'headers' => [],
                'body' => json_encode(['error' => ['code' => 'validation_error', 'message' => 'bad from']]),
            ],
        ]);
        $this->assertNull($client->email->send(['from' => 'x', 'to' => 'y'])->error->docUrl);
    }

    public function testErrorAfterLastRetryCarriesRetryAfterSeconds(): void
    {
        // With retries off, the 429's Retry-After reaches the caller in seconds.
        $calls = 0;
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'maxRetries' => 0,
            'handler' => function () use (&$calls) {
                $calls++;
                return [
                    'status' => 429,
                    'headers' => ['retry-after' => '7'],
                    'body' => json_encode(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Too many requests.']]),
                ];
            },
        ]);
        $result = $client->contacts->list();
        $this->assertSame(1, $calls);
        $this->assertSame('rate_limit_exceeded', $result->error->code);
        $this->assertSame(7, $result->error->retryAfterSeconds);
    }

    public function testErrorWithoutRetryAfterLeavesRetryAfterSecondsNull(): void
    {
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => fn () => [
                'status' => 404,
                'headers' => [],
                'body' => json_encode(['error' => ['code' => 'not_found', 'message' => 'Nope.']]),
            ],
        ]);
        $this->assertNull($client->contacts->get('con_x')->error->retryAfterSeconds);
    }

    public function testMaintenance503ReachesTheCaller(): void
    {
        // A planned maintenance window: the edge answers every request with this
        // 503. A keyless write is not retried, and the body's code and message
        // reach the caller unchanged (no generic 5xx error).
        $message = 'Unitpost is down for scheduled maintenance. Retry after the Retry-After header; https://status.unitpost.com shows the expected end of the window.';
        $calls = 0;
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => function () use (&$calls, $message) {
                $calls++;
                return [
                    'status' => 503,
                    'headers' => ['retry-after' => '300'],
                    'body' => json_encode(['error' => ['code' => 'maintenance', 'message' => $message]]),
                ];
            },
        ]);
        $result = $client->contacts->create(['email' => 'x@test.com']);
        $this->assertNull($result->data);
        $this->assertSame('maintenance', $result->error->code);
        $this->assertSame($message, $result->error->message);
        $this->assertSame(503, $result->error->status);
        $this->assertSame(1, $calls);
    }

    public function testVerifyWebhookGoldenVector(): void
    {
        $body = '{"type":"email.delivered","created_at":"2023-11-14T22:13:20.000Z","data":{"id":"em_golden_1"}}';
        $event = verifyWebhook(
            $body,
            self::SECRET,
            [
                'svix-id' => 'msg_2VeXh1EN7xExAmAmQ8gxxYz',
                'svix-timestamp' => '1700000000',
                'svix-signature' => 'v1,0+/GSmvt3iOjDLxc/D/1BZ4Da3gbNR4VyGP0fGMmE3I=',
            ],
            10_000_000_000,
        );
        $this->assertSame('email.delivered', $event['type']);
    }

    public function testSignatureVersionDispatch(): void
    {
        $body = '{"type":"email.delivered","created_at":"2023-11-14T22:13:20.000Z","data":{"id":"em_golden_1"}}';
        $headers = fn (string $sig) => [
            'svix-id' => 'msg_2VeXh1EN7xExAmAmQ8gxxYz',
            'svix-timestamp' => '1700000000',
            'svix-signature' => $sig,
        ];
        $event = verifyWebhook($body, self::SECRET, $headers('v2,AAAA v1,0+/GSmvt3iOjDLxc/D/1BZ4Da3gbNR4VyGP0fGMmE3I='), 10_000_000_000);
        $this->assertSame('email.delivered', $event['type']);
        $this->expectException(WebhookVerificationError::class);
        verifyWebhook($body, self::SECRET, $headers('v2,0+/GSmvt3iOjDLxc/D/1BZ4Da3gbNR4VyGP0fGMmE3I='), 10_000_000_000);
    }

    public function testWebhookEventsGivesAListForBothFormats(): void
    {
        $one = ['type' => 'email.delivered', 'event_id' => 'e1'];
        $two = ['type' => 'email.bounced', 'event_id' => 'e2'];
        $this->assertSame([$one, $two], webhookEvents(['batch_id' => 'b1', 'events' => [$one, $two]]));
        $this->assertSame([], webhookEvents(['batch_id' => 'b1', 'events' => []]));
        $this->assertSame([$one], webhookEvents($one));
        // A single event that happens to have an "events" key is still one event.
        $custom = ['type' => 'order.placed', 'events' => [1, 2]];
        $this->assertSame([$custom], webhookEvents($custom));
    }

    public function testClientWebhooksVerifyAlias(): void
    {
        $body = '{"type":"contact.created"}';
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => fn () => ['status' => 200, 'headers' => [], 'body' => '{}'],
        ]);
        $ts = (string) time();
        $event = $client->webhooks->verify(
            $body,
            self::SECRET,
            [
                'svix-id' => 'msg_1',
                'svix-timestamp' => $ts,
                'svix-signature' => $this->sign(self::SECRET, 'msg_1', (int) $ts, $body),
            ],
        );
        $this->assertSame('contact.created', $event['type']);
    }

    public function testRejectsTamperedBody(): void
    {
        $this->expectException(WebhookVerificationError::class);
        $ts = (string) time();
        $body = '{"type":"email.delivered"}';
        verifyWebhook(
            $body . 'x',
            self::SECRET,
            [
                'svix-id' => 'msg_1',
                'svix-timestamp' => $ts,
                'svix-signature' => $this->sign(self::SECRET, 'msg_1', (int) $ts, $body),
            ],
        );
    }

    /**
     * The cross-SDK vector's key, in base64url (as Unitpost issued it before
     * 2026-12-20) and in standard base64 ("+" "/"), as svix libraries expect it.
     */
    public function testVectorKeyInEitherBase64Alphabet(): void
    {
        $body = '{"type":"vector.test","id":"6f2d4c1a-8b3e-4f5a-9c7d-0e1f2a3b4c5d","data":{"kit":"dna"}}';
        $headers = [
            'svix-id' => '6f2d4c1a-8b3e-4f5a-9c7d-0e1f2a3b4c5d',
            'svix-timestamp' => '1793000000',
            'svix-signature' => 'v1,vCbRyIyhxI/f0GMNNjOj1oHXbrygn/95aXhfLrlESeo=',
        ];
        foreach (['whsec_CzBVep_E6Q4zWH2ix-wRNluApcrvFDle', 'whsec_CzBVep/E6Q4zWH2ix+wRNluApcrvFDle'] as $secret) {
            $event = verifyWebhook($body, $secret, $headers, 10_000_000_000);
            $this->assertSame('dna', $event['data']['kit'], $secret);
        }
    }

    private function sign(string $secret, string $id, int $ts, string $body): string
    {
        $raw = substr($secret, strlen('whsec_'));
        $pad = (4 - (strlen($raw) % 4)) % 4;
        $key = base64_decode(strtr($raw, '-_', '+/') . str_repeat('=', $pad), true);
        return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $ts . '.' . $body, $key, true));
    }

    public function testCallerSuppliedIdempotencyKey(): void
    {
        $keys = [];
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => function (string $method, string $url, array $headers, ?string $body) use (&$keys) {
                $key = '';
                foreach ($headers as $h) {
                    if (str_starts_with($h, 'Idempotency-Key: ')) {
                        $key = substr($h, strlen('Idempotency-Key: '));
                    }
                }
                $keys[] = $key;
                return ['status' => 200, 'headers' => [], 'body' => '{"id":"x"}'];
            },
        ]);
        $client->email->send(['to' => 'b@test.com'], 'order-1');
        $client->email->batch([['to' => 'b@test.com']], 'batch-1');
        $client->sms->send(['to' => '+15551230000'], 'sms-1');
        $client->email->send(['to' => 'b@test.com']);
        $this->assertSame(['order-1', 'batch-1', 'sms-1'], array_slice($keys, 0, 3));
        $this->assertNotSame('', $keys[3]);
        $this->assertNotSame('order-1', $keys[3]);
    }

    public function testListAllFollowsCursor(): void
    {
        $urls = [];
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => function (string $method, string $url) use (&$urls) {
                $urls[] = $url;
                if (!str_contains($url, 'after=')) {
                    return ['status' => 200, 'headers' => [], 'body' => '{"object":"list","has_more":true,"data":[{"id":"c1"},{"id":"c2"}]}'];
                }
                return ['status' => 200, 'headers' => [], 'body' => '{"object":"list","has_more":false,"data":[{"id":"c3"}]}'];
            },
        ]);
        $ids = [];
        foreach ($client->contacts->listAll(['status' => 'active']) as $row) {
            $ids[] = $row['id'];
        }
        $this->assertSame(['c1', 'c2', 'c3'], $ids);
        $this->assertCount(2, $urls);
        $this->assertStringContainsString('after=c2', $urls[1]);
        $this->assertStringContainsString('status=active', $urls[1]);
    }

    public function testListAllThrowsApiError(): void
    {
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => fn () => ['status' => 403, 'headers' => [], 'body' => '{"error":{"code":"forbidden","message":"no"}}'],
        ]);
        try {
            foreach ($client->webhooks->listAll() as $_) {
            }
            $this->fail('expected UnitpostException');
        } catch (\Unitpost\UnitpostException $e) {
            $this->assertSame('forbidden', $e->error->code);
        }
    }

    public function testListAllRefusesBeforeUpFront(): void
    {
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => function () {
                throw new \LogicException('no request may be sent');
            },
        ]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/pages forward only/');
        $client->contacts->listAll(['before' => 'con_9']);
    }

    public function testSmsBrandKeepsItsEarlierConstructor(): void
    {
        // Positional, as code written against 0.4.0 calls it: the fields added
        // since default to null, and so they do on an older payload.
        $brand = new SmsBrand('sms_brand', 'sbrand_1', 'Acme', 'Acme Inc', null, null, null, 'ready', [], false, false, 0, true, '2026-10-01T00:00:00.000Z');
        $this->assertSame('2026-10-01T00:00:00.000Z', $brand->createdAt);
        $this->assertNull($brand->revision);
        $read = SmsBrand::fromArray([
            'object' => 'sms_brand', 'id' => 'sbrand_1', 'name' => 'Acme', 'legal_name' => 'Acme Inc',
            'status' => 'ready', 'missing' => [], 'ten_dlc_verified' => false, 'tax_id_on_file' => false,
            'number_count' => 0, 'editable' => true, 'created_at' => '2026-10-01T00:00:00.000Z',
        ]);
        $this->assertSame('Acme Inc', $read->legalName);
        $this->assertNull($read->contact);
    }

    // Secret sweep 2026-12-19: the key was a private property, and var_dump,
    // print_r, var_export and Laravel's dd() print private properties.
    public function testDumpingAClientNeverPrintsTheKeyButStillSendsIt(): void
    {
        $key = 'pk_live_SWEEPsecret0123456789';
        $seen = [];
        $handler = function (string $method, string $url, array $headers, ?string $body) use (&$seen) {
            $seen = $headers;
            return ['status' => 200, 'headers' => [], 'body' => json_encode(['id' => 'em_1'])];
        };
        $clients = [
            new Client(['apiKey' => $key]),
            new \Unitpost\OrganizationClient(['apiKey' => $key, 'organizationId' => 'org_1']),
        ];
        foreach ($clients as $client) {
            ob_start();
            var_dump($client);
            $dumped = (string) ob_get_clean();
            foreach ([$dumped, print_r($client, true), var_export($client, true)] as $shown) {
                $this->assertStringNotContainsString($key, $shown);
            }
        }
        $sender = new Client(['apiKey' => $key, 'baseUrl' => 'https://api.test', 'handler' => $handler]);
        $sender->email->send(['from' => 'a@test.com', 'to' => 'b@test.com', 'html' => '<p>hi</p>']);
        $this->assertContains('Authorization: Bearer ' . $key, $seen);
    }

    // Each call's route, and a word this version doesn't know, handed on as text.
    public function testContactChecks(): void
    {
        $seen = [];
        $client = new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => function (string $method, string $url, array $headers, ?string $body) use (&$seen) {
                $seen[] = $method . ' ' . str_replace('https://api.test/api/v1', '', $url);
                return ['status' => 200, 'headers' => [], 'body' => json_encode(['id' => 'chk_1', 'email_check' => ['state' => 'a_new_state', 'coverage' => 'a_new_coverage']])];
            },
        ]);
        $checked = $client->contacts->checkEmail(['email' => 'a@b.com', 'deep_check' => true]);
        $this->assertNull($checked->error);
        $this->assertSame(['state' => 'a_new_state', 'coverage' => 'a_new_coverage'], $checked->data['email_check']);
        $client->contacts->cancelEmailCheck('con_1');
        $client->contacts->checks->create(['all' => true]);
        $client->contacts->checks->start('chk_1');
        $client->contacts->checks->get('chk_1');
        $client->contacts->checks->list(['limit' => 5]);
        $client->contacts->checks->cancel('chk_1');
        $this->assertSame([
            'POST /contacts/check-email',
            'POST /contacts/con_1/email-check/cancel',
            'POST /contacts/checks',
            'POST /contacts/checks/chk_1/start',
            'GET /contacts/checks/chk_1',
            'GET /contacts/checks?limit=5',
            'POST /contacts/checks/chk_1/cancel',
        ], $seen);
    }

    public function testTakesALineBreakOrSpacesOffTheEndsOfAKey(): void
    {
        foreach (["up_FAKEKEY\n", "up_FAKEKEY\r\n", "  up_FAKEKEY\t"] as $key) {
            $seen = [];
            $client = new Client([
                'apiKey' => $key,
                'baseUrl' => 'https://api.test',
                'handler' => function (string $method, string $url, array $headers, ?string $body) use (&$seen) {
                    $seen = $headers;
                    return ['status' => 200, 'headers' => [], 'body' => '{}'];
                },
            ]);
            $this->assertNull($client->usage->get()->error);
            $this->assertContains('Authorization: Bearer up_FAKEKEY', $seen);
        }
    }

    public function testA2xxThatIsNotJsonIsAnErrorAndAnEmptyOneIsNot(): void
    {
        $answer = fn (string $text) => (new Client([
            'apiKey' => 'test_key',
            'baseUrl' => 'https://api.test',
            'handler' => fn () => ['status' => 200, 'headers' => [], 'body' => $text],
        ]))->usage->get();

        $page = $answer('<html>Sign in to the network</html>');
        $this->assertNull($page->data);
        $this->assertSame('invalid_response', $page->error->code);
        $this->assertSame(200, $page->error->status);
        $this->assertNull($answer('')->error);
    }
}
