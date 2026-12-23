<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Database Table Prefix
    |--------------------------------------------------------------------------
    |
    | All tables owned by this package use this prefix. Configure it before
    | running package migrations. Changing it after installation requires
    | an explicit database migration.
    |
    */

    'table_prefix' => 'workflow_',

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
