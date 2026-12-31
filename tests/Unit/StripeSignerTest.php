<?php

use WebhookGuard\Contracts\VerificationStatus;
use WebhookGuard\Contracts\WebhookVerification;
use WebhookGuard\Signers\StripeSigner;
use WebhookGuard\Tests\Support\StripeSignatures;

function verifyHeader(string $body, string $header, string $secret = StripeSignatures::SECRET, int $tolerance = 300): WebhookVerification
{
    return (new StripeSigner)->verify($body, ['stripe-signature' => $header], $secret, $tolerance);
}

// TESTING.md C1 — every single-byte mutation of a valid signature fails the
// same way: no exception, identical result independent of mismatch position.
test('every_single_byte_mutation_fails_uniformly', function () {
    $body = StripeSignatures::body();
    [$timestampPart] = explode(',', StripeSignatures::header($body));
    $signature = substr(explode(',', StripeSignatures::header($body))[1], 3);

    expect($signature)->toHaveLength(64);

    foreach (str_split($signature) as $position => $character) {
        $replacement = $character === '0' ? '1' : '0';
        $tampered = $timestampPart.',v1='.substr_replace($signature, $replacement, $position, 1);

        expect(verifyHeader($body, $tampered)->status)->toBe(VerificationStatus::InvalidSignature);
    }
});

// TESTING.md C2 — hash_equals must own length mismatches: truncated,
// extended and empty signature strings fail without any userland exception.
test('length_variants_fail_without_exception', function () {
    $body = StripeSignatures::body();
    [$timestampPart] = explode(',', StripeSignatures::header($body));
    $signature = substr(explode(',', StripeSignatures::header($body))[1], 3);

    foreach ([
        'truncated' => substr($signature, 0, 63),
        'extended' => $signature.'aa',
        'empty' => '',
    ] as $label => $variant) {
        expect(verifyHeader($body, $timestampPart.',v1='.$variant)->status)->toBe(VerificationStatus::InvalidSignature);
        expect($label)->toBeString();
    }
});

// TESTING.md C3 — fixture-signed request verifies with full extraction.
test('valid_signature_verifies', function () {
    $body = StripeSignatures::body();
    $verification = verifyHeader($body, StripeSignatures::header($body));

    expect($verification->status)->toBe(VerificationStatus::Valid);
    expect($verification->eventId)->toBe(StripeSignatures::EVENT_ID);
    expect($verification->eventType)->toBe(StripeSignatures::EVENT_TYPE);
    expect($verification->payload)->toBe(StripeSignatures::payload());
});

// TESTING.md C4 — structural seam: exactly one hash_equals call site, no
// strcmp, and no equality operator ever touching the signature variables.
// Any regression off the constant-time path fails the build deterministically.
test('signature_comparison_uses_hash_equals_exclusively', function () {
    $source = (string) file_get_contents(__DIR__.'/../../src/Signers/StripeSigner.php');

    expect(substr_count($source, 'hash_equals('))->toBe(1);
    expect($source)->not->toContain('strcmp');

    $tokens = token_get_all($source);
    $equality = ['T_IS_EQUAL', 'T_IS_IDENTICAL', 'T_IS_NOT_EQUAL', 'T_IS_NOT_IDENTICAL'];
    $skippable = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $signatureVariables = ['$expected', '$signature'];
    $violations = [];

    foreach ($tokens as $index => $token) {
        if (! is_array($token) || ! in_array(token_name($token[0]), $equality, true)) {
            continue;
        }

        foreach ([-1, 1] as $direction) {
            $probe = $index + $direction;
            while (isset($tokens[$probe]) && is_array($tokens[$probe]) && in_array($tokens[$probe][0], $skippable, true)) {
                $probe += $direction;
            }
            $neighbour = $tokens[$probe] ?? null;

            if (is_array($neighbour) && $neighbour[0] === T_VARIABLE && in_array($neighbour[1], $signatureVariables, true)) {
                $violations[] = sprintf('line %d compares %s non-constant-time', $token[2], $neighbour[1]);
            }
        }
    }

    expect($violations)->toBe([]);
});

// TESTING.md U1 — tolerance boundary: exactly `tolerance` old is still valid,
// one second beyond is stale. (A second-boundary tick between fixture build
// and verify is the only theoretical flake source; the window is microseconds.)
test('timestamp_boundary_respects_tolerance', function () {
    $body = StripeSignatures::body();

    expect(verifyHeader($body, StripeSignatures::header($body, timestamp: time()))->status)
        ->toBe(VerificationStatus::Valid);
    expect(verifyHeader($body, StripeSignatures::header($body, timestamp: time() - 300))->status)
        ->toBe(VerificationStatus::Valid);
    expect(verifyHeader($body, StripeSignatures::header($body, timestamp: time() - 301))->status)
        ->toBe(VerificationStatus::StaleTimestamp);
});

// TESTING.md U2 — headers not matching the `t=…,v1=…` scheme are invalid.
test('unparsable_signature_header_is_invalid', function () {
    $body = StripeSignatures::body();

    foreach (['garbage', 'v1='.str_repeat('a', 64), 't='.time(), 't=abc,v1=def', 't='.time().',x1=abc'] as $header) {
        expect(verifyHeader($body, $header)->status)->toBe(VerificationStatus::InvalidSignature);
    }
});

// TESTING.md U3 — the signature is compared BEFORE the tolerance check, so a
// tampered body must not reveal whether its timestamp is stale.
test('signature_compared_before_tolerance', function () {
    $body = StripeSignatures::body();
    $staleHeader = StripeSignatures::header($body, timestamp: time() - 3600);
    $tamperedBody = (string) str_replace('4242', '9999', $body); // same byte length

    expect(verifyHeader($tamperedBody, $staleHeader)->status)->toBe(VerificationStatus::InvalidSignature);
    expect(verifyHeader($tamperedBody, $staleHeader)->status)->not->toBe(VerificationStatus::StaleTimestamp);
});

// TESTING.md U4 — a Valid result requires a usable event id in the envelope.
test('envelope_without_event_id_is_malformed', function () {
    $body = '{"type":"invoice.created","data":{"object":{}}}';

    $verification = verifyHeader($body, StripeSignatures::header($body, timestamp: time()));

    expect($verification->status)->toBe(VerificationStatus::MalformedBody);
    expect($verification->eventId)->toBeNull();
});

// Contract §2/§7 row 8 (unit level) — non-JSON bytes under a valid signature.
test('unparsable_json_is_malformed_body', function () {
    $body = 'this is not json';

    expect(verifyHeader($body, StripeSignatures::header($body))->status)
        ->toBe(VerificationStatus::MalformedBody);
});

// Contract §3 docblock + Stripe key rotation: any of several v1 values may
// match, all routed through the single hash_equals seam.
test('multiple_v1_signatures_support_key_rotation', function () {
    $body = StripeSignatures::body();
    $timestamp = time();
    $retired = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_retired_key');
    $current = hash_hmac('sha256', $timestamp.'.'.$body, StripeSignatures::SECRET);

    expect(verifyHeader($body, sprintf('t=%d,v1=%s,v1=%s', $timestamp, $retired, $current))->status)
        ->toBe(VerificationStatus::Valid);
});
