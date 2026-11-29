<?php
declare(strict_types=1);

namespace App\Services\WorkflowRegistry;

use Activities\Services\ActivitiesWorkflowProvider;
use App\Model\Table\BranchesTable;
use App\Model\Table\MemberRolesTable;
use App\Model\Table\MembersTable;
use App\Model\Table\WarrantRostersTable;
use App\Model\Table\WarrantsTable;
use App\Services\WorkflowEngine\Actions\CoreActions;
use App\Services\WorkflowEngine\Conditions\CoreConditions;
use App\Services\WorkflowEngine\Providers\MembersWorkflowProvider;
use App\Services\WorkflowEngine\Providers\ScheduleWorkflowProvider;
use App\Services\WorkflowEngine\Providers\WarrantWorkflowProvider;
use Awards\Services\AwardsWorkflowProvider;
use Officers\Services\OfficersWorkflowProvider;
use Waivers\Services\WaiversWorkflowProvider;

/**
 * Loads the workflow catalogue: the triggers, actions, conditions, entities, and approver
 * resolvers of core and every module.
 *
 * The catalogue is only needed by the workflow engine and designer, so the application
 * defers it at bootstrap and each workflow registry loads it on first use.
 */
class WorkflowPluginLoader
{
    private static bool $pending = false;

    /**
     * Mark the catalogue as wanted without building it.
     *
     * @return void
     */
    public static function deferLoad(): void
    {
        self::$pending = true;
    }

    /**
     * Build the catalogue if a deferred load is outstanding. Called by every workflow registry.
     *
     * @return void
     */
    public static function ensureLoaded(): void
    {
        if (!self::$pending) {
            return;
        }

        self::load();
    }

    /**
     * Build the catalogue now.
     *
     * @return void
     */
    public static function load(): void
    {
        // Cleared first: the registrations below re-enter the registries.
        self::$pending = false;
        self::loadCoreComponents();
    }

    /**
     * Load core workflow components (email, notes, role assignment, etc.)
     *
     * @return void
     */
    private static function loadCoreComponents(): void
    {
        self::loadCoreTriggers();
        self::loadCoreActions();
        self::loadCoreConditions();
        self::loadCoreEntities();

        // Module and core workflow providers
        OfficersWorkflowProvider::register();
        WarrantWorkflowProvider::register();
        ActivitiesWorkflowProvider::register();
        AwardsWorkflowProvider::register();
        WaiversWorkflowProvider::register();
        ScheduleWorkflowProvider::register();
        MembersWorkflowProvider::register();
    }

    /**
     * Register core triggers.
     *
     * @return void
     */
    private static function loadCoreTriggers(): void
    {
        WorkflowTriggerRegistry::register('Core', [
            [
                'event' => 'Core.ManualStart',
                'label' => 'Manual Start',
                'description' => 'Workflow started manually by an administrator',
                'payloadSchema' => [
                    'startedBy' => ['type' => 'entity', 'entity' => 'Members', 'label' => 'Started By'],
                    'entityType' => ['type' => 'string', 'label' => 'Entity Type'],
                    'entityId' => ['type' => 'integer', 'label' => 'Entity ID'],
                ],
            ],
        ]);
    }

    /**
     * Register core actions.
     *
     * @return void
     */
    private static function loadCoreActions(): void
    {
        $coreActions = CoreActions::class;

        WorkflowActionRegistry::register('Core', [
            [
                'action' => 'Core.SendEmail',
                'label' => 'Send Email',
                'description' => 'Send an email notification using a configured template',
                'inputSchema' => [
                    'to' => ['type' => 'string', 'label' => 'Recipient Email', 'required' => true],
                    'template' => ['type' => 'emailTemplate', 'label' => 'Email Template', 'required' => true,
                        'description' => 'Template slug (e.g. "warrant-issued") or legacy numeric ID'],
                    'vars' => ['type' => 'object', 'label' => 'Template Variables'],
                    'replyTo' => ['type' => 'string', 'label' => 'Reply-To Email'],
                ],
                'outputSchema' => [
                    'sent' => ['type' => 'boolean', 'label' => 'Email Sent'],
                ],
                'serviceClass' => $coreActions,
                'serviceMethod' => 'sendEmail',
                'isAsync' => false,
            ],
            [
                'action' => 'Core.CreateNote',
                'label' => 'Create Note',
                'description' => 'Add a note to an entity',
                'inputSchema' => [
                    'entityType' => ['type' => 'string', 'label' => 'Entity Type', 'required' => true],
                    'entityId' => ['type' => 'integer', 'label' => 'Entity ID', 'required' => true],
                    'subject' => ['type' => 'string', 'label' => 'Note Subject', 'required' => true],
                    'body' => ['type' => 'string', 'label' => 'Note Body', 'required' => true],
                ],
                'outputSchema' => [
                    'noteId' => ['type' => 'integer', 'label' => 'Note ID'],
                ],
                'serviceClass' => $coreActions,
                'serviceMethod' => 'createNote',
                'isAsync' => false,
            ],
            [
                'action' => 'Core.UpdateEntity',
                'label' => 'Update Entity',
                'description' => 'Update fields on an entity',
                'inputSchema' => [
                    'entityType' => ['type' => 'string', 'label' => 'Entity Type', 'required' => true],
                    'entityId' => ['type' => 'integer', 'label' => 'Entity ID', 'required' => true],
                    'fields' => ['type' => 'object', 'label' => 'Fields to Update', 'required' => true],
                ],
                'outputSchema' => [
                    'updated' => ['type' => 'boolean', 'label' => 'Update Successful'],
                ],
                'serviceClass' => $coreActions,
                'serviceMethod' => 'updateEntity',
                'isAsync' => false,
            ],
            [
                'action' => 'Core.AssignRole',
                'label' => 'Assign Role to Member',
                'description' => 'Assign a role to a member with optional temporal bounds and ActiveWindow integration',
                'inputSchema' => [
                    'memberId' => ['type' => 'integer', 'label' => 'Member ID', 'required' => true],
                    'roleId' => ['type' => 'integer', 'label' => 'Role ID', 'required' => true],
                    'startOn' => ['type' => 'datetime', 'label' => 'Start Date'],
                    'expiresOn' => ['type' => 'datetime', 'label' => 'Expiry Date'],
                    'entityType' => ['type' => 'string', 'label' => 'Granting Entity Type'],
                    'entityId' => ['type' => 'integer', 'label' => 'Granting Entity ID'],
                    'branchId' => ['type' => 'integer', 'label' => 'Branch ID'],
                ],
                'outputSchema' => [
                    'memberRoleId' => ['type' => 'integer', 'label' => 'Member Role ID'],
                ],
                'serviceClass' => $coreActions,
                'serviceMethod' => 'assignRole',
                'isAsync' => false,
            ],
            [
                'action' => 'Core.SetVariable',
                'label' => 'Assign to Variable',
                'description' => 'Assign a value to $.variables.<name> for later workflow steps',
                'inputSchema' => [
                    'name' => ['type' => 'string', 'label' => 'Variable Name', 'required' => true],
                    'value' => ['type' => 'mixed', 'label' => 'Value', 'required' => true],
                ],
                'outputSchema' => [
                    'name' => ['type' => 'string', 'label' => 'Variable Name'],
                    'value' => ['type' => 'mixed', 'label' => 'Assigned Value'],
                ],
                'serviceClass' => $coreActions,
                'serviceMethod' => 'setVariable',
                'isAsync' => false,
            ],
            [
                'action' => 'Core.GetObjectById',
                'label' => 'Get Object by ID',
                'description' => 'Load one registered workflow object by primary key and return its published fields',
                'inputSchema' => [
                    'entityType' => ['type' => 'entity', 'label' => 'Object/Table', 'required' => true],
                    'entityId' => ['type' => 'integer', 'label' => 'Object ID', 'required' => true],
                ],
                'outputSchema' => [
                    'found' => ['type' => 'boolean', 'label' => 'Record Found'],
                    'record' => ['type' => 'object', 'label' => 'Record Fields'],
                    'entityType' => ['type' => 'string', 'label' => 'Object/Table'],
                    'entityId' => ['type' => 'integer', 'label' => 'Object ID'],
                ],
                'serviceClass' => $coreActions,
                'serviceMethod' => 'getObjectById',
                'isAsync' => false,
            ],
            [
                'action' => 'Core.StartActiveWindow',
                'label' => 'Start Active Window',
                'description' => 'Start temporal management for an entity (officer, authorization, etc.)',
                'inputSchema' => [
                    'entityType' => ['type' => 'string', 'label' => 'Entity Table Name', 'required' => true],
                    'entityId' => ['type' => 'integer', 'label' => 'Entity ID', 'required' => true],
                    'memberId' => ['type' => 'integer', 'label' => 'Acting Member ID'],
                    'roleId' => ['type' => 'integer', 'label' => 'Role to Grant'],
                    'startOn' => ['type' => 'datetime', 'label' => 'Start Date'],
                    'expiresOn' => ['type' => 'datetime', 'label' => 'Expiry Date'],
                    'branchId' => ['type' => 'integer', 'label' => 'Branch ID'],
                    'closeExisting' => ['type' => 'boolean', 'label' => 'Close Existing Windows'],
                ],
                'outputSchema' => [
                    'memberRoleId' => ['type' => 'integer', 'label' => 'Granted Member Role ID'],
                    'status' => ['type' => 'string', 'label' => 'Result Status'],
                ],
                'serviceClass' => $coreActions,
                'serviceMethod' => 'startActiveWindow',
                'isAsync' => false,
            ],
            [
                'action' => 'Core.StopActiveWindow',
                'label' => 'Stop Active Window',
                'description' => 'End temporal management for an entity',
                'inputSchema' => [
                    'entityType' => ['type' => 'string', 'label' => 'Entity Table Name', 'required' => true],
                    'entityId' => ['type' => 'integer', 'label' => 'Entity ID', 'required' => true],
                    'memberId' => ['type' => 'integer', 'label' => 'Acting Member ID'],
                    'newStatus' => ['type' => 'string', 'label' => 'New Status (e.g. Released, Revoked, Expired)'],
                    'reason' => ['type' => 'string', 'label' => 'Reason for Stopping'],
                    'expiresOn' => ['type' => 'datetime', 'label' => 'Expiry Date'],
                ],
                'outputSchema' => [
                    'stopped' => ['type' => 'boolean', 'label' => 'Window Stopped'],
                ],
                'serviceClass' => $coreActions,
                'serviceMethod' => 'stopActiveWindow',
                'isAsync' => false,
            ],
            [
                'action' => 'Core.SyncActiveWindowStatuses',
                'label' => 'Sync Active Window Statuses',
                'description' => 'Batch transition Upcoming→Current and Current→Expired based on date windows',
                'inputSchema' => [
                    'entityType' => ['type' => 'string', 'label' => 'Entity Type (optional, defaults to all)'],
                ],
                'outputSchema' => [
                    'transitioned' => ['type' => 'object', 'label' => 'Transition Counts'],
                ],
                'serviceClass' => $coreActions,
                'serviceMethod' => 'syncActiveWindowStatuses',
                'isAsync' => false,
            ],
        ]);
    }

    /**
     * Register core conditions.
     *
     * @return void
     */
    private static function loadCoreConditions(): void
    {
        $coreConditions = CoreConditions::class;

        WorkflowConditionRegistry::register('Core', [
            [
                'condition' => 'Core.FieldEquals',
                'label' => 'Field Equals Value',
                'description' => 'Check if a context field equals a specific value',
                'inputSchema' => [
                    'field' => ['type' => 'string', 'label' => 'Field Path', 'required' => true],
                    'value' => ['type' => 'mixed', 'label' => 'Expected Value', 'required' => true],
                ],
                'evaluatorClass' => $coreConditions,
                'evaluatorMethod' => 'fieldEquals',
            ],
            [
                'condition' => 'Core.FieldNotEmpty',
                'label' => 'Field Is Not Empty',
                'description' => 'Check if a context field has a non-empty value',
                'inputSchema' => [
                    'field' => ['type' => 'string', 'label' => 'Field Path', 'required' => true],
                ],
                'evaluatorClass' => $coreConditions,
                'evaluatorMethod' => 'fieldNotEmpty',
            ],
            [
                'condition' => 'Core.FieldGreaterThan',
                'label' => 'Field Greater Than',
                'description' => 'Check if a numeric field exceeds a threshold',
                'inputSchema' => [
                    'field' => ['type' => 'string', 'label' => 'Field Path', 'required' => true],
                    'value' => ['type' => 'number', 'label' => 'Threshold', 'required' => true],
                ],
                'evaluatorClass' => $coreConditions,
                'evaluatorMethod' => 'fieldGreaterThan',
            ],
            [
                'condition' => 'Core.MemberHasPermission',
                'label' => 'Member Has Permission',
                'description' => 'Check if a member has a specific permission',
                'inputSchema' => [
                    'memberId' => ['type' => 'integer', 'label' => 'Member ID', 'required' => true],
                    'permission' => ['type' => 'string', 'label' => 'Permission Name', 'required' => true],
                ],
                'evaluatorClass' => $coreConditions,
                'evaluatorMethod' => 'memberHasPermission',
            ],
            [
                'condition' => 'Core.Expression',
                'label' => 'Custom Expression',
                'description' => 'Evaluate a custom boolean expression against the workflow context',
                'inputSchema' => [
                    'expression' => ['type' => 'string', 'label' => 'Expression', 'required' => true],
                ],
                'evaluatorClass' => $coreConditions,
                'evaluatorMethod' => 'evaluateExpression',
            ],
        ]);
    }

    /**
     * Register core entity types.
     *
     * @return void
     */
    private static function loadCoreEntities(): void
    {
        WorkflowEntityRegistry::register('Core', [
            [
                'entityType' => 'Core.Members',
                'label' => 'Member',
                'description' => 'KMP member/user',
                'tableClass' => MembersTable::class,
                'fields' => [
                    'id' => ['type' => 'integer', 'label' => 'ID'],
                    'sca_name' => ['type' => 'string', 'label' => 'SCA Name'],
                    'email_address' => ['type' => 'string', 'label' => 'Email'],
                    'branch_id' => ['type' => 'integer', 'label' => 'Branch ID'],
                    'status' => ['type' => 'string', 'label' => 'Status'],
                ],
            ],
            [
                'entityType' => 'Core.Branches',
                'label' => 'Branch',
                'description' => 'Organizational branch',
                'tableClass' => BranchesTable::class,
                'fields' => [
                    'id' => ['type' => 'integer', 'label' => 'ID'],
                    'name' => ['type' => 'string', 'label' => 'Name'],
                    'branch_type_id' => ['type' => 'integer', 'label' => 'Branch Type'],
                    'parent_id' => ['type' => 'integer', 'label' => 'Parent Branch'],
                ],
            ],
            [
                'entityType' => 'Core.WarrantRosters',
                'label' => 'Warrant Roster',
                'description' => 'Batch of warrants for approval',
                'tableClass' => WarrantRostersTable::class,
                'fields' => [
                    'id' => ['type' => 'integer', 'label' => 'ID'],
                    'name' => ['type' => 'string', 'label' => 'Name'],
                    'status' => ['type' => 'string', 'label' => 'Status'],
                    'approvals_required' => ['type' => 'integer', 'label' => 'Required Approvals'],
                    'approval_count' => ['type' => 'integer', 'label' => 'Current Approvals'],
                ],
            ],
            [
                'entityType' => 'Core.Warrants',
                'label' => 'Warrant',
                'description' => 'Individual warrant for a member',
                'tableClass' => WarrantsTable::class,
                'fields' => [
                    'id' => ['type' => 'integer', 'label' => 'ID'],
                    'member_id' => ['type' => 'integer', 'label' => 'Member ID'],
                    'status' => ['type' => 'string', 'label' => 'Status'],
                    'expires_on' => ['type' => 'datetime', 'label' => 'Expires On'],
                ],
            ],
            [
                'entityType' => 'Core.MemberRoles',
                'label' => 'Member Role',
                'description' => 'Role assignment for a member with temporal lifecycle',
                'tableClass' => MemberRolesTable::class,
                'fields' => [
                    'id' => ['type' => 'integer', 'label' => 'ID'],
                    'member_id' => ['type' => 'integer', 'label' => 'Member ID'],
                    'role_id' => ['type' => 'integer', 'label' => 'Role ID'],
                    'status' => ['type' => 'string', 'label' => 'Status'],
                    'start_on' => ['type' => 'datetime', 'label' => 'Start Date'],
                    'expires_on' => ['type' => 'datetime', 'label' => 'Expiry Date'],
                ],
            ],
        ]);
    }
}
