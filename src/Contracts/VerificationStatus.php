<?php

namespace WebhookGuard\Contracts;

/**
 * Outcome of signature verification. The HTTP mapping of every case is fixed
 * by contract §7 and may only change in a MAJOR release (contract §11).
 */
enum VerificationStatus: string
{
    /** Signature verified, envelope parsed, within the replay window. */
    case Valid = 'valid';

    /** Tampered body, wrong secret or unparsable signature header → 401. */
    case InvalidSignature = 'invalid_signature';

    /** Signed timestamp outside the tolerance window → 400. */
    case StaleTimestamp = 'stale_timestamp';

    /** Signature header entirely absent → 401. */
    case MissingHeader = 'missing_header';

    /** Unparsable JSON or envelope without a usable event id → 400. */
    case MalformedBody = 'malformed_body';
}
