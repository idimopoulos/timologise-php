<?php

declare(strict_types=1);

namespace TimologiseOnline\Issue;

/**
 * Where the host keeps its records: order meta, an entity field, a table.
 *
 * DocumentIssuer saves a record the moment it holds a draft id, before
 * anything is issued, and again when the step ends. save() must therefore be
 * durable when it returns (committed, not queued): a record lost after the
 * draft was created is answered with the same draft next time only because of
 * the external reference; a record lost after issuing is not recoverable
 * without one.
 */
interface DocumentStore
{
    /**
     * Writes the record, replacing any with the same key on the same host object.
     */
    public function save(DocumentRecord $record): void;
}
