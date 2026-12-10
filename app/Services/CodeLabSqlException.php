<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * A safe, translatable Code Lab SQL error.
 *
 * The message stored here is already stripped of the training database name,
 * the per-student table prefix and any academy identifiers.
 */
final class CodeLabSqlException extends RuntimeException
{
    public string $errorCode;

    public int $position;

    public function __construct(string $errorCode, string $message = '', int $position = 0)
    {
        $this->errorCode = $errorCode;
        $this->position  = $position;

        parent::__construct($message !== '' ? $message : $errorCode);
    }
}
