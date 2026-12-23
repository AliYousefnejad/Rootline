<?php

return [

    'default' => 'local',

    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // No route may serve stored files.
            'serve' => false,
            'throw' => true,
        ],
    ],

];
