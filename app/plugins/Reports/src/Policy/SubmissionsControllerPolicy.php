<?php
declare(strict_types=1);

namespace Reports\Policy;

use App\KMP\KmpIdentityInterface;
use App\Policy\BasePolicy;

/**
 * Report pages every signed-in member may open. Their contents are limited per report by
 * {@see SubmissionPolicy} and {@see ObligationPolicy}.
 */
class SubmissionsControllerPolicy extends BasePolicy
{
    /**
     * "My reports": reports the member can file and has filed.
     *
     * @param array<string, mixed> $urlProps URL properties.
     */
    public function canMine(KmpIdentityInterface $user, array $urlProps): bool
    {
        return true;
    }

    /**
     * Reports the member can read.
     *
     * @param array<string, mixed> $urlProps URL properties.
     */
    public function canIndex(KmpIdentityInterface $user, mixed $urlProps, ...$optionalArgs): bool
    {
        return true;
    }

    /**
     * Grid rows for the reports list.
     *
     * @param mixed|array<string, mixed> $urlProps URL properties.
     */
    public function canGridData(KmpIdentityInterface $user, mixed $urlProps, ...$optionalArgs): bool
    {
        return true;
    }

    /**
     * Answers of one form as CSV, of the reports the member can read.
     *
     * @param mixed|array<string, mixed> $urlProps URL properties.
     */
    public function canExportAnswers(KmpIdentityInterface $user, mixed $urlProps, ...$optionalArgs): bool
    {
        return true;
    }
}
