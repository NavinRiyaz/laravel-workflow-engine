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

];
