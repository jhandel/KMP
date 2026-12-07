<?php
declare(strict_types=1);

namespace App\Services\ActionItems;

/**
 * Structured metadata for a plugin-provided action item completion form.
 *
 * A to-do that is finished by doing its work on another page (filing a report) gives that page as
 * `completeUrl`. The To-Dos pages then send Complete there instead of asking to mark it complete, and the
 * provider's `validateCompletion()` keeps refusing until the work is done.
 */
class ActionItemCompletionForm
{
    /**
     * @param string $provider Provider key.
     * @param string $title Form title.
     * @param string $description Form description.
     * @param array<int, array<string, mixed>> $fields Field metadata.
     * @param array<string, mixed> $payload Additional payload for JavaScript/controllers.
     * @param string|null $completeUrl Page where this member does the work that completes the to-do.
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $title,
        public readonly string $description,
        public readonly array $fields,
        public readonly array $payload = [],
        public readonly ?string $completeUrl = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'title' => $this->title,
            'description' => $this->description,
            'fields' => $this->fields,
            'payload' => $this->payload,
            'completeUrl' => $this->completeUrl,
        ];
    }
}
