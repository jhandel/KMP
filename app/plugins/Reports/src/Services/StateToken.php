<?php
declare(strict_types=1);

namespace Reports\Services;

/**
 * A short token for "what was saved when this page was opened". A page sends it back with its changes, and
 * the service refuses the change when the saved state has a different token: someone else changed it since.
 *
 * Object keys are sorted first, because PostgreSQL returns `jsonb` objects in its own key order.
 */
final class StateToken
{
    /**
     * @param mixed ...$parts The values that make up the state.
     */
    public static function of(mixed ...$parts): string
    {
        self::sortKeys($parts);

        return hash('sha256', (string)json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Sort the keys of every object in a decoded JSON value; lists keep their order.
     */
    private static function sortKeys(mixed &$value): void
    {
        if (!is_array($value)) {
            return;
        }
        foreach ($value as &$item) {
            self::sortKeys($item);
        }
        unset($item);
        if (!array_is_list($value)) {
            ksort($value);
        }
    }
}
