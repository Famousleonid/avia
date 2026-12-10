<?php

/**
 * Feature access gates.
 *
 * Gate name: feature.{key}, for example feature.paint.
 * label: human readable name for System > Access.
 * group: grouping label for System > Access.
 * managed: when true, System > Access can grant/revoke explicit user access.
 * roles_setting: a ProjectSetting key for features whose grants are entirely managed in System > Access.
 * roles: any matching role grants access.
 * user_ids: optional explicit user whitelist.
 * allow_is_admin: when true, User::isAdmin() grants access.
 */
return [

    'stock' => [
        'label' => 'Stock',
        'group' => 'Pages',
        'managed' => false,
        'roles' => ['Admin'],
        'admin_only' => true,
        'allow_is_admin' => false,
    ],

    'wo_status.efficiency' => [
        'label' => 'WO Status — Efficiency',
        'group' => 'Pages',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'paint' => [
        'label' => 'Paint',
        'roles' => ['Admin', 'Manager', 'Paint'],
        //'user_ids' => [2, 5, 8],
        'allow_is_admin' => true,
    ],

    'paint.mobile_queue' => [
        'label' => 'Paint — Mobile queue priorities',
        'group' => 'Capabilities',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'machining' => [
        'label' => 'Machining',
        'roles' => ['Admin', 'Manager', 'Machining'],
        'allow_is_admin' => true,
    ],

    'marketing' => [
        'label' => 'Marketing',
        'group' => 'Pages',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'disposition_report' => [
        'label' => 'Disposition Report',
        'group' => 'Pages',
        'managed' => true,
        'roles_setting' => 'access.disposition_report',
    ],

    'quality_assurance' => [
        'label' => 'Quality Assurance',
        'group' => 'Pages',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'ec' => [
        'label' => 'EC',
        'group' => 'Pages',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'process_vendor' => [
        'label' => 'Process Vendor',
        'group' => 'Pages',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'vendor_tracking' => [
        'label' => 'Vendor Tracking',
        'group' => 'Pages',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'tdrs.replace_component' => [
        'label' => 'Replace Part in TDR inspection',
        'group' => 'Capabilities',
        'managed' => false,
        'roles' => ['Admin'],
        // Slava Y (Yushkevich Viacheslav). Grant this action, not the Admin role.
        'user_ids' => [31],
        'allow_is_admin' => false,
    ],

    'library.traveler_notes' => [
        'label' => 'Notes Traveler',
        'group' => 'Library',
        'managed' => false,
        'roles' => ['Admin'],
        // Slava Y (Yushkevich Viacheslav), verified local and production account.
        'user_ids' => [31],
        'allow_is_admin' => false,
    ],

    'library.countries' => [
        'label' => 'Countries',
        'group' => 'Library',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'library.work_stages' => [
        'label' => 'Tasks & Work Stages',
        'group' => 'Library',
        'managed' => true,
        'roles' => ['Admin'],
    ],

    'library.type_of_business' => [
        'label' => 'Type of Business',
        'group' => 'Library',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'certificates.sign' => [
        'label' => 'Can sign certificates',
        'group' => 'Capabilities',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'manuals.flag_locks' => [
        'label' => 'Lock / unlock KIT, NP, Kit_E columns',
        'group' => 'Manuals',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'manuals.log_card_order' => [
        'label' => 'Manage Log Card order',
        'group' => 'Manuals',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'manuals.full' => [
        'label' => 'Manuals full access',
        'group' => 'Capabilities',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'manuals.locked_processes' => [
        'label' => 'Manage locked manual processes',
        'group' => 'Capabilities',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    'manuals.locked_parts' => [
        'label' => 'Manage locked manual parts',
        'group' => 'Capabilities',
        'managed' => true,
        'roles' => [],
        'allow_is_admin' => false,
    ],

    // Example: whitelist only, no roles.
   // 'one_off_tool' => [
    //    'roles' => [],
  //      'user_ids' => [1, 2],
  //  ],

];
