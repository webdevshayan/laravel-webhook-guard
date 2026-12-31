<?php

namespace WebhookGuard\Repositories;

/**
 * Result of recording a delivery (ADR-002): `New` means the INSERT claimed the
 * (provider, event_id) slot and the caller must dispatch; `Duplicate` means
 * the unique constraint rejected the insert and the caller must ack without
 * reprocessing.
 */
enum RecordOutcome: string
{
    case New = 'new';

    case Duplicate = 'duplicate';
}
