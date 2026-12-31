<?php

use WebhookGuard\Contracts\VerificationStatus;
use WebhookGuard\Signers\StripeSigner;
use WebhookGuard\Tests\Support\StripeSignatures;

/** All php files under src/ as one string (source-seam scans). */
function allPackageSource(): string
{
    $all = '';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src'));

    foreach ($iterator as $file) {
        if ($file->getExtension() === 'php') {
            $all .= (string) file_get_contents($file->getPathname());
        }
    }

    return $all;
}

/**
 * SECURITY REVIEW (c) — constant-time seam, re-pinned against current main at
 * a repo-wide scope (TESTING.md C4 pins StripeSigner only). The entire
 * package source must contain exactly one signature-comparison call site —
 * the single `hash_equals` in StripeSigner::signatureMatches — and no
 * byte-wise comparison primitives (`strcmp`/`strncmp`/`strncasecmp`) that
 * could replace or shadow it. Any additional Signer implementation would
 * need its own reviewed seam, so exactly one `implements Signer` is allowed.
 */
test('repo_wide_source_seam_hash_equals_exclusive', function () {
    $all = allPackageSource();

    expect(substr_count($all, 'hash_equals('))->toBe(1);
    expect(substr_count($all, 'strcmp('))->toBe(0);
    expect(substr_count($all, 'strncmp('))->toBe(0);
    expect(substr_count($all, 'strncasecmp('))->toBe(0);
    expect(substr_count($all, 'implements Signer'))->toBe(1);

    expect((string) file_get_contents(dirname(__DIR__, 2).'/src/Signers/StripeSigner.php'))
        ->toContain('hash_equals($expected, $signature)');
});

/**
 * SECURITY REVIEW (c, behavioral reinforcement) — the seam is reached for
 * every candidate: a header carrying several `v1` candidates (key rotation,
 * but also an injection-shaped padding list) is fully compared through
 * hash_equals, and none of them short-circuits on content or length. All
 * variants answer the identical InvalidSignature with no exception.
 */
test('signature_candidate_variants_all_route_through_the_seam_without_exception', function () {
    $signer = new StripeSigner;
    $body = StripeSignatures::body();
    $timestamp = time();
    $expected = hash_hmac('sha256', $timestamp.'.'.$body, StripeSignatures::SECRET);

    $variants = [
        "t={$timestamp},v1=".str_repeat('0', 64),
        "t={$timestamp},v1=short",
        "t={$timestamp},v1=".str_repeat('a', 4096),
        "t={$timestamp},v1=".str_repeat('0', 64).',v1='.str_repeat('a', 64),
        "t={$timestamp},v1=".substr($expected, 0, 31).'\\npadding,v1='.str_repeat('0', 64),
    ];

    foreach ($variants as $header) {
        expect($signer->verify($body, ['stripe-signature' => $header], StripeSignatures::SECRET, 300)->status)
            ->toBe(VerificationStatus::InvalidSignature);
    }

    // The genuine signature still verifies — alone, as the last candidate
    // after a bogus one (key rotation), and as the first of several: candidate
    // order and surrounding junk never change the outcome path.
    expect($signer->verify($body, ['stripe-signature' => "t={$timestamp},v1={$expected}"], StripeSignatures::SECRET, 300)->status)
        ->toBe(VerificationStatus::Valid);
    expect($signer->verify($body, ['stripe-signature' => "t={$timestamp},v1=".str_repeat('0', 64).",v1={$expected}"], StripeSignatures::SECRET, 300)->status)
        ->toBe(VerificationStatus::Valid);
    expect($signer->verify($body, ['stripe-signature' => "t={$timestamp},v1={$expected},v1=".str_repeat('0', 64)], StripeSignatures::SECRET, 300)->status)
        ->toBe(VerificationStatus::Valid);
});
