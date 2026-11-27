<?php

// A write the data or the rules refuse

namespace noneDB\Internal\Core;

/**
 * Thrown inside a write (an operator that doesn't apply to a record's value, an int overflow, a broken rule):
 * the rollback scope undoes the operation, and its outermost call turns the message into the "error" of its
 * result (Crud::refusable()). Code noneDB::WRITE_REJECTED.
 * @internal
 */
final class WriteRejected extends \RuntimeException
{
    public function __construct(string $message)
    {
        parent::__construct($message, \noneDB::WRITE_REJECTED);
    }
}
