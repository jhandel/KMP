<?php
declare(strict_types=1);

namespace Reports\Services;

use RuntimeException;

/**
 * A change to a report was refused because the report is not in the state the request expected: someone else
 * saved, submitted, returned or reviewed it first, its obligation was excused or cancelled, it has not opened
 * yet, or its contents were removed. The message is written for the person who made the request; nothing was
 * saved.
 */
final class SubmissionConflictException extends RuntimeException
{
    /** Someone else saved different answers since the page was opened. The filer can save again. */
    public const CHANGED = 'changed';

    /** The report is not in a state that allows the change (submitted, returned, reviewed, removed, gone). */
    public const STATE = 'state';

    /** The report's obligation doesn't take a report now (excused, cancelled, or not open yet). */
    public const CLOSED = 'closed';

    /**
     * @param string $message What happened, for the person who made the request.
     * @param string $reason One of the class constants.
     */
    public function __construct(string $message, private string $reason = self::STATE)
    {
        parent::__construct($message);
    }

    /**
     * Why the change was refused: one of the class constants.
     */
    public function reason(): string
    {
        return $this->reason;
    }
}
