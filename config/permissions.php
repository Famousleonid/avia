<?php
return [

    'workorders' => [
        'viewAny' => ['Admin','Manager', 'Team Leader', 'Technician'],
        'view'    => ['Admin','Manager', 'Team Leader', 'Technician'],
        'create'  => ['Admin', 'Manager'],
        'update'  => ['Admin','Manager'],
        'manageManuals' => ['Admin', 'Manager'],
        'estimate' => ['Admin'],
        'delete'  => ['Admin'],
        'approve' => ['Admin','Manager'],

    ],

    'units' => [
        'viewAny' => ['Admin','Manager', 'Team Leader', 'Technician'],
        'view'    => ['Admin','Manager', 'Team Leader', 'Technician'],
        'create'  => ['Admin','Manager', 'Team Leader', 'Technician'],
        'update'  => ['Admin','Manager', 'Team Leader', 'Technician'],
        'manageAdditionalManuals' => ['Admin','Manager'],
        'delete'  => ['Admin','Manager'],
    ],

    'manuals' => [
        'viewAny' => ['Admin','Manager', 'Team Leader', 'Technician'],
        'view'    => ['Admin','Manager', 'Team Leader', 'Technician'],
        'create'  => ['Admin','Manager', 'Team Leader'],
        'update'  => ['Admin','Manager', 'Team Leader'],
        'delete'  => ['Admin'],
    ],

    'tasks' => [
        'viewAny' => ['Admin','Manager', 'Team Leader', 'Technician'],
        'view'    => ['Admin','Manager', 'Team Leader', 'Technician'],
        'create'  => ['Admin','Manager', 'Team Leader', 'Technician'],
        'update'  => ['Admin','Manager', 'Team Leader', 'Technician'],
        'delete'  => ['Admin','Manager'],
    ],

    'users' => [
        'viewAny' => ['Admin','Manager', 'Team Leader', 'Technician','Shipping','Paint','Machining'],
        'view'    => ['Admin','Manager', 'Team Leader', 'Technician','Shipping','Paint','Machining'],
        'create'  => [],
        'update'  => [],
        'delete'  => [],

    ],

    'customer' => [
        'viewAny' => ['Admin','Manager', 'Team Leader', 'Technician'],
        'view'    => ['Admin','Manager', 'Team Leader', 'Technician'],
        'create'  => ['Admin','Manager', 'Team Leader', 'Technician'],
        'update'  => ['Admin','Manager'],
        'delete'  => ['Admin','Manager'],
    ],
];
