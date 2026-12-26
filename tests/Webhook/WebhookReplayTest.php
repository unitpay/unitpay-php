<?php

namespace Tests\Webhook;

use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTransport;
use Tests\Support\FrozenClockWebhookVerifier;
use Unitpay\Exception\UnitpayReplayException;
use Unitpay\Exception\UnitpaySignatureException;
use Unitpay\Exception\UnitpayValidationException;
use Unitpay\Signature\SignatureBuilder;
use Unitpay\Webhook\WebhookVerifier;

/**
 * The replay window.
 *
 * The window is OFF by default (tolerance 0) — see WebhookVerifier's class docblock. The webhook
 * `date` is the payment-creation moment, not the send moment, so a payer who takes minutes (card
 * entry, 3-D Secure) makes a genuine `pay` arrive far past any tight window; a non-zero default
 * therefore rejects real payments while the card is charged. Replay protection belongs on
 * `unitpayId` deduplication instead. This live-confirmed regression (2026-07-31) is pinned below.
 *
 * The window still works when a merchant opts in via setWebhookTolerance(n) — for flows with no
 * human step — so its mechanics are exercised here with the tolerance set explicitly. `params[date]`
 * is inside the signed payload, so its timestamp cannot be forged, which is what makes the check
 * worth anything when enabled.
 *
 * The clock is frozen rather than real, so the boundary can be probed exactly.
 */
final class WebhookReplayTest extends TestCase
{
    private const SECRET = 'secret';
    private const ALLOWED_IP = '31.186.100.49';
    private const NOW = 1785000000;

    /** The window a merchant opts into for the mechanics tests below. */
    private const WINDOW = 300;

    /**
     * @param array<string, mixed> $overrides
     * @return array{method: string, params: array<string, mixed>}
     */
    private function requestAt(int $timestamp, string $method = 'pay', array $overrides = []): array
    {
        $params = array_merge([
            'account'   => '42',
            'orderSum'  => '100.00',
            'unitpayId' => '999',
            'date'      => WebhookVerifierTest::dateAt($timestamp),
        ], $overrides);

        $params['signature'] = (new SignatureBuilder())->build($params, self::SECRET, $method);

        return ['method' => $method, 'params' => $params];
    }

    /**
     * @param array{method: string, params: array<string, mixed>} $request
     */
    private function verifier(array $request): FrozenClockWebhookVerifier
    {
        $verifier = new FrozenClockWebhookVerifier(
            self::SECRET,
            new SignatureBuilder(),
            new FakeTransport(),
            'https://unitpay.ru/ips/ips_webhooks.json',
            $request,
            self::ALLOWED_IP
        );

        return $verifier->freezeAt(self::NOW);
    }

    /**
     * The verifier with the freshness window explicitly opted into — for the mechanics tests.
     *
     * @param array{method: string, params: array<string, mixed>} $request
     */
    private function verifierWithWindow(array $request): FrozenClockWebhookVerifier
    {
        $verifier = $this->verifier($request);
        $verifier->setWebhookTolerance(self::WINDOW);

        return $verifier;
    }

    // --- Default behaviour: the window is off (the live-confirmed regression) ---

    /**
     * The bug this change exists to prevent. A genuine `pay` arrived 1445s after its `date`
     * (a human passing 3-D Secure) on 2026-07-31; the old 300s default rejected it, charging the
     * card while the order never fulfilled. By default the SDK must now accept it.
     */
    public function testByDefaultAGenuineButStalePayIsAccepted(): void
    {
        $this->assertTrue($this->verifier($this->requestAt(self::NOW - 1445))->checkHandlerRequest());
    }

    /** The default is 0: even a day-old signed webhook passes without an explicit window. */
    public function testTheDefaultToleranceIsOff(): void
    {
        $this->assertTrue($this->verifier($this->requestAt(self::NOW - 86400))->checkHandlerRequest());
    }

    /** Opting into the old 300s window still rejects that same 1445s-old `pay` — the mechanics work. */
    public function testOptingIntoAWindowRejectsTheStalePay(): void
    {
        $this->expectException(UnitpayReplayException::class);
        $this->expectExceptionMessage('outside the 300s tolerance window');

        $this->verifierWithWindow($this->requestAt(self::NOW - 1445))->checkHandlerRequest();
    }

    // --- Window mechanics, with the tolerance explicitly opted into ---

    public function testAFreshWebhookPasses(): void
    {
        $this->assertTrue($this->verifierWithWindow($this->requestAt(self::NOW))->checkHandlerRequest());
    }

    public function testAWebhookFromTenMinutesAgoIsRejected(): void
    {
        $this->expectException(UnitpayReplayException::class);
        $this->expectExceptionMessage('outside the 300s tolerance window');

        $this->verifierWithWindow($this->requestAt(self::NOW - 600))->checkHandlerRequest();
    }

    /** Clock skew cuts both ways: a timestamp from the future is just as untrustworthy. */
    public function testAWebhookFromTenMinutesInTheFutureIsRejected(): void
    {
        $this->expectException(UnitpayReplayException::class);

        $this->verifierWithWindow($this->requestAt(self::NOW + 600))->checkHandlerRequest();
    }

    /**
     * @dataProvider boundaryOffsets
     */
    public function testTheBoundaryIsInclusive(int $offset): void
    {
        $this->assertTrue($this->verifierWithWindow($this->requestAt(self::NOW + $offset))->checkHandlerRequest());
    }

    /** @return array<string, array{int}> */
    public function boundaryOffsets(): array
    {
        return [
            'exactly 300s old' => [-300],
            'exactly 300s ahead' => [300],
        ];
    }

    /**
     * @dataProvider justOutsideOffsets
     */
    public function testOneSecondPastTheBoundaryIsRejected(int $offset): void
    {
        $this->expectException(UnitpayReplayException::class);

        $this->verifierWithWindow($this->requestAt(self::NOW + $offset))->checkHandlerRequest();
    }

    /** @return array<string, array{int}> */
    public function justOutsideOffsets(): array
    {
        return [
            '301s old' => [-301],
            '301s ahead' => [301],
        ];
    }

    public function testToleranceZeroDisablesTheCheck(): void
    {
        $verifier = $this->verifierWithWindow($this->requestAt(self::NOW - 86400))->setWebhookTolerance(0);

        $this->assertTrue($verifier->checkHandlerRequest());
    }

    public function testToleranceIsConfigurable(): void
    {
        $verifier = $this->verifier($this->requestAt(self::NOW - 600))->setWebhookTolerance(900);

        $this->assertTrue($verifier->checkHandlerRequest());
    }

    public function testNegativeToleranceIsRejected(): void
    {
        $this->expectException(UnitpayValidationException::class);
        $this->expectExceptionMessage('Webhook tolerance must not be negative');

        $this->verifier($this->requestAt(self::NOW))->setWebhookTolerance(-1);
    }

    /**
     * A date the SDK cannot parse is a failed freshness check, not something to wave
     * through — otherwise garbage in the field would silently disable the window. Only
     * meaningful when a window is enabled; with the default off, the field is not read.
     *
     * @dataProvider malformedDates
     */
    public function testAMalformedDateIsRejectedWhenTheWindowIsOn(string $date): void
    {
        $this->expectException(UnitpayReplayException::class);

        $this->verifierWithWindow($this->requestAt(self::NOW, 'pay', ['date' => $date]))->checkHandlerRequest();
    }

    /** With the window off (the default), a malformed date is not read and does not reject. */
    public function testAMalformedDateIsIgnoredWhenTheWindowIsOff(): void
    {
        $this->assertTrue(
            $this->verifier($this->requestAt(self::NOW, 'pay', ['date' => 'not-a-date']))->checkHandlerRequest()
        );
    }

    /** @return array<string, array{string}> */
    public function malformedDates(): array
    {
        return [
            'not a date' => ['not-a-date'],
            'impossible components' => ['2026-13-45 99:99:99'],
            'wrong format' => ['25/07/2026 12:00'],
            'empty' => [''],
        ];
    }

    /**
     * The regression this whole design exists to prevent. `strtotime()` would resolve the
     * same string against the ambient date.timezone, so a webhook accepted on a Moscow
     * server would be rejected on a UTC one — three hours is ten times the window.
     *
     * @dataProvider serverTimezones
     */
    public function testTheVerdictDoesNotDependOnTheServerTimezone(string $timezone): void
    {
        $original = date_default_timezone_get();
        date_default_timezone_set($timezone);

        try {
            $this->assertTrue($this->verifierWithWindow($this->requestAt(self::NOW))->checkHandlerRequest());
        } finally {
            date_default_timezone_set($original);
        }
    }

    /** @return array<string, array{string}> */
    public function serverTimezones(): array
    {
        return [
            'UTC' => ['UTC'],
            'Europe/Moscow' => ['Europe/Moscow'],
            'America/New_York' => ['America/New_York'],
            'Asia/Tokyo' => ['Asia/Tokyo'],
        ];
    }

    /**
     * Ordering matters: the signature gate stays first, so an attacker cannot use an
     * unsigned payload to probe how far the server clock is off.
     */
    public function testABadSignatureIsReportedBeforeAStaleDate(): void
    {
        $request = $this->requestAt(self::NOW - 86400);
        $request['params']['orderSum'] = '0.01'; // invalidates the signature

        $this->expectException(UnitpaySignatureException::class);
        $this->expectExceptionMessage('Wrong signature');

        $this->verifierWithWindow($request)->checkHandlerRequest();
    }

    /**
     * `date` is documented for all four inbound methods, but it is also part of the signed
     * payload — an attacker cannot strip it, because removing any param changes the hash
     * and the signature check fails first. So if it is ever genuinely absent, that is
     * Unitpay's choice, not an attack, and rejecting every such webhook would cost the
     * merchant real notifications for no security gain.
     */
    public function testAWebhookWithoutADateIsAcceptedRatherThanBlocked(): void
    {
        $params = ['account' => '42', 'orderSum' => '100.00', 'unitpayId' => '999'];
        $params['signature'] = (new SignatureBuilder())->build($params, self::SECRET, 'pay');

        $this->assertTrue($this->verifierWithWindow(['method' => 'pay', 'params' => $params])->checkHandlerRequest());
    }

    /** The window, once enabled, applies to every inbound method, not only to `pay`. */
    public function testTheWindowAppliesToEveryInboundMethod(): void
    {
        foreach (['check', 'pay', 'preauth', 'error'] as $method) {
            $fresh = $this->verifierWithWindow($this->requestAt(self::NOW, $method));
            $this->assertTrue($fresh->checkHandlerRequest(), $method . ' should pass when fresh');

            try {
                $this->verifierWithWindow($this->requestAt(self::NOW - 3600, $method))->checkHandlerRequest();
                $this->fail($method . ' should be rejected when stale');
            } catch (UnitpayReplayException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Still catchable by handlers written against the pre-4.0 exception surface. */
    public function testReplayExceptionIsCaughtBySignatureExceptionHandlers(): void
    {
        try {
            $this->verifierWithWindow($this->requestAt(self::NOW - 600))->checkHandlerRequest();
            $this->fail('expected a replay exception');
        } catch (UnitpaySignatureException $e) {
            $this->assertInstanceOf(UnitpayReplayException::class, $e);
            $this->assertInstanceOf(WebhookVerifier::class, $this->verifier($this->requestAt(self::NOW)));
        }
    }
}
