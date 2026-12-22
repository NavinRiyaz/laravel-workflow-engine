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
    ],

];
