<?php
declare(strict_types=1);

namespace Reports\Policy;

use App\KMP\KmpIdentityInterface;
use App\Policy\BasePolicy;
use Reports\Services\OversightScope;

/**
 * The compliance view, for members who oversee at least one office. Its rows are limited by
 * {@see ObligationsTablePolicy}; excusing is checked per report by {@see ObligationPolicy}.
 */
class ObligationsControllerPolicy extends BasePolicy
{
    /**
     * @param mixed|array<string, mixed> $urlProps URL properties.
     */
    public function canIndex(KmpIdentityInterface $user, mixed $urlProps, ...$optionalArgs): bool
    {
        return (new OversightScope())->oversees($user);
    }

    /**
     * @param mixed|array<string, mixed> $urlProps URL properties.
     */
    public function canGridData(KmpIdentityInterface $user, mixed $urlProps, ...$optionalArgs): bool
    {
        return $this->canIndex($user, $urlProps);
    }
}
