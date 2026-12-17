<?php
declare(strict_types=1);

namespace Reports\Controller;

use App\Controller\AppController as BaseController;

/**
 * Base controller for the Reports module.
 */
class AppController extends BaseController
{
    /**
     * Browser writes must participate in conflict checks. Only internal callers may omit the token.
     */
    protected function postedState(): string
    {
        $state = $this->request->getData('state');

        return is_string($state) ? $state : '';
    }
}
