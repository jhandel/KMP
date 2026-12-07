<?php
declare(strict_types=1);

namespace Reports\Services;

use RuntimeException;

/**
 * An import was stopped because the form limits something (who may file, what a picker offers, what a data
 * block shows) to records this kingdom has no match for, and dropping those names would remove the limit.
 * Nothing was created. The designer either matches the names or says the wider scope is what they want.
 */
final class LostLimitsException extends RuntimeException
{
    /**
     * @param list<array{where: string, kind: string, limit: string, names: list<string>, message: string}> $limits
     *   The limits that would be lost (`FormReferences::lostLimits`).
     */
    public function __construct(private array $limits)
    {
        parent::__construct(__(
            'The form limits some things to records that are not matched here. Match them, or confirm that '
            . 'the wider scope is what you want.',
        ));
    }

    /**
     * @return list<array{where: string, kind: string, limit: string, names: list<string>, message: string}>
     */
    public function limits(): array
    {
        return $this->limits;
    }
}
