<?php
declare(strict_types=1);

namespace Reports\Policy;

use App\Policy\BasePolicy;

/**
 * Report form list and creation. Holding `Manage Report Forms` at any scope lets a member see the
 * list and start a form; which departments they can pick is limited by {@see FormPolicy}.
 */
class FormsTablePolicy extends BasePolicy
{
}
