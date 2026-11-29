<?php
declare(strict_types=1);

namespace Awards\Services;

/**
 * Default tenant settings owned by the Awards domain.
 *
 * Applied by {@see \App\Services\TenantDefaultSettingsInitializer} inside the active tenant.
 */
final class AwardsDefaultSettings
{
    private const LOCKED_IDENTITY_FIELDS = [
        'domainTarget',
        'awardTarget',
        'specialtyTarget',
        'scaMemberTarget',
        'branchTarget',
        'scaMemberTarget',
    ];

    private const LOCKED_CLOSED_FIELDS = [
        'domainTarget',
        'awardTarget',
        'specialtyTarget',
        'scaMemberTarget',
        'branchTarget',
        'courtAvailabilityTarget',
        'callIntoCourtTarget',
        'reasonTarget',
        'contactEmailTarget',
        'contactNumberTarget',
        'personToNotifyTarget',
    ];

    /**
     * @return list<array{0: string, 1: string, 2: string|null}> Setting name, default value, and type.
     */
    public static function defaults(): array
    {
        return [
            ['Awards.RecButtonClass', 'btn-warning', null],
            ['Member.AdditionalInfo.CallIntoCourt', 'select:Never,With Notice,Without Notice|user|public', null],
            ['Member.AdditionalInfo.CourtAvailability', 'select:None,Morning,Evening,Any|user|public', null],
            ['Member.AdditionalInfo.PersonToGiveNoticeTo', 'text|user|public', null],
            ['Awards.RecommendationStatesRequireCanViewHidden', yaml_emit(self::hiddenStates()), 'yaml'],
            ['Awards.RecommendationStatuses', yaml_emit(self::statuses()), 'yaml'],
            ['Awards.RecommendationStateRules', yaml_emit(self::stateRules()), 'yaml'],
        ];
    }

    /**
     * @return list<string>
     */
    private static function hiddenStates(): array
    {
        return ['No Action', 'Linked', 'Linked - Closed'];
    }

    /**
     * @return array<string, list<string>>
     */
    private static function statuses(): array
    {
        return [
            'In Progress' => [
                'Submitted',
                'In Consideration',
                'Awaiting Feedback',
                'Deferred till Later',
                'King Approved',
                'Queen Approved',
                'Linked',
            ],
            'Scheduling' => [
                'Need to Schedule',
            ],
            'To Give' => [
                'Scheduled',
                'Announced Not Given',
            ],
            'Closed' => [
                'Given',
                'No Action',
                'Linked - Closed',
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function stateRules(): array
    {
        return [
            'Need to Schedule' => [
                'Visible' => ['planToGiveBlockTarget'],
                'Disabled' => self::LOCKED_IDENTITY_FIELDS,
            ],
            'Scheduled' => [
                'Required' => ['planToGiveEventTarget'],
                'Visible' => ['planToGiveBlockTarget'],
                'Disabled' => self::LOCKED_IDENTITY_FIELDS,
            ],
            'Given' => [
                'Required' => ['planToGiveEventTarget', 'givenDateTarget'],
                'Visible' => ['planToGiveBlockTarget', 'givenBlockTarget'],
                'Disabled' => self::LOCKED_IDENTITY_FIELDS,
                'Set' => ['close_reason' => 'Given'],
            ],
            'No Action' => [
                'Required' => ['closeReasonTarget'],
                'Visible' => ['closeReasonBlockTarget', 'closeReasonTarget'],
                'Disabled' => [
                    'domainTarget',
                    'awardTarget',
                    'specialtyTarget',
                    'scaMemberTarget',
                    'branchTarget',
                    'courtAvailabilityTarget',
                    'callIntoCourtTarget',
                    'scaMemberTarget',
                ],
            ],
            'Linked' => [
                'Disabled' => self::LOCKED_CLOSED_FIELDS,
            ],
            'Linked - Closed' => [
                'Disabled' => self::LOCKED_CLOSED_FIELDS,
            ],
        ];
    }
}
