<?php
declare(strict_types=1);

namespace App\Routing\Route;

use Cake\Http\Exception\RedirectException;
use Cake\Routing\Route\RedirectRoute;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A redirect route that carries the request's query string to the new address.
 *
 * Used for moved pages whose filters live in the query string, such as the old
 * report pages that became Analytics.
 */
class QueryPreservingRedirectRoute extends RedirectRoute
{
    /**
     * @inheritDoc
     */
    public function parseRequest(ServerRequestInterface $request): ?array
    {
        try {
            return parent::parseRequest($request);
        } catch (RedirectException $redirect) {
            $query = $request->getUri()->getQuery();
            if ($query === '') {
                throw $redirect;
            }
            $location = $redirect->getMessage();
            $location .= (str_contains($location, '?') ? '&' : '?') . $query;

            throw new RedirectException($location, $redirect->getCode(), $redirect->getHeaders());
        }
    }
}
