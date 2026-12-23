<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Database Schema and Table Prefix
    |--------------------------------------------------------------------------
    |
    | PostgreSQL only: put every package table in this schema, e.g.
    | "workflow" gives workflow.instances. Leave it empty to use the
    | connection's default schema. The prefix may be empty when a schema is
    | set. `php artisan workflow:install` asks for both (ADR-087).
    |
    | Configure both before running the package migrations. Changing them
    | after installation requires moving the tables yourself.
    |
    */

    'database_schema' => env('WORKFLOW_DB_SCHEMA'),

    'table_prefix' => env('WORKFLOW_TABLE_PREFIX', 'workflow_'),

    'execution' => [
        /*
         * How long a worker owns a claimed execution token
         * without sending a heartbeat.
         */
        'lease_duration_seconds' => 60,

        /*
         * Maximum number of claims for a token, including
         * its initial claim and subsequent recoveries.
         */
        'max_attempts' => 3,
    ],

    'outbox' => [
        /*
         * Messages delivered per batch by workflow:dispatch-outbox.
         */
        'batch_size' => 100,

        /*
         * How long a dispatcher owns a message. A failed message
         * is retried after its reservation expires.
         */
        'reservation_seconds' => 60,

        /*
         * Delivery attempts before a message is left for inspection.
         */
        'max_attempts' => 5,

        /*
         * workflow:prune-outbox deletes delivered messages older than this.
         * Undelivered messages and the history are never deleted (ADR-086).
         */
        'prune_after_days' => 30,
    ],

    'routes' => [
        /*
         * Register the package's REST API (ADR-077). Disable it to expose
         * your own controllers over the package's use cases.
         */
        'enabled' => true,

        'prefix' => 'api/workflow/v1',

        /*
         * Every route also checks a Gate you define: workflow.view,
         * workflow.edit or workflow.publish. Undefined gates deny access.
         */
        'middleware' => ['web', 'auth'],
    ],

    /*
     * Roles from your own tables (ADR-088). Leave "table" empty to assign
     * people only. The designer lists the roles by label and saves the id
     * column; with a members table, "role" assignees resolve to its users.
     * Bind your own AssigneeResolver for rules such as jurisdiction.
     * `php artisan workflow:install` asks for these.
     */
    'roles' => [
        'table' => env('WORKFLOW_ROLES_TABLE'),
        'id_column' => env('WORKFLOW_ROLES_ID_COLUMN', 'id'),
        'label_column' => env('WORKFLOW_ROLES_LABEL_COLUMN', 'name'),
        'members_table' => env('WORKFLOW_ROLE_MEMBERS_TABLE'),
        'members_user_column' => env('WORKFLOW_ROLE_MEMBERS_USER_COLUMN', 'user_id'),
        'members_role_column' => env('WORKFLOW_ROLE_MEMBERS_ROLE_COLUMN', 'role_id'),
    ],

    'web' => [
        /*
         * Register the form routes behind the Blade components (ADR-085):
         * decide, return, resubmit and cancel, which redirect back.
         */
        'enabled' => true,

        'prefix' => 'workflow',

        /*
         * The routes check the same Gates as the REST API, so keep a
         * session and an authenticated user.
         */
        'middleware' => ['web', 'auth'],
    ],

];
