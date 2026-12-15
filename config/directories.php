<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Directory tables config
    |--------------------------------------------------------------------------
    | Key = route segment (builders, teams, vendors...)
    | title = for UI
    | model = Eloquent model class
    | fields = editable fields on UI + validation rules
    | search = columns for search (optional)
    */

    'builders' => [
        'title'  => 'OEM',
        'model'  => App\Models\Builder::class,
        'fields' => [
            'name' => [
                'label' => 'Name',
                'rules' => ['required', 'string', 'max:255', 'unique:builders,name'],
            ],
        ],
        'search' => ['name'],
        'order'  => ['name' => 'asc'],
    ],

    'teams' => [
        'title'  => 'Teams',
        'model'  => App\Models\Team::class,
        'fields' => [
            'name' => [
                'label' => 'Name',
                'rules' => ['required', 'string', 'max:255', 'unique:teams,name'],
            ],
        ],
        'search' => ['name'],
        'order'  => ['name' => 'asc'],
    ],

    'vendors' => [
        'title'  => 'Vendors',
        'model'  => App\Models\Vendor::class,
        'fields' => [
            'name' => [
                'label' => 'Name',
                'rules' => ['required', 'string', 'max:255', 'unique:vendors,name'],
            ],
            'is_trusted' => [
                'label' => 'Trusted',
                'type' => 'boolean',
            ],
            'description' => [
                'label' => 'Description',
                'rules' => ['nullable', 'string', 'max:5000'],
                'type' => 'textarea',
                'placeholder' => 'Vendor notes...',
            ],
        ],
        'search' => ['name', 'description'],
        'order'  => ['name' => 'asc'],
    ],


    'codes' => [
        'title'  => 'Codes',
        'model'  => App\Models\Code::class,
        'fields' => [
            'name' => [
                'label' => 'Name',
                'rules' => ['required', 'string', 'max:255', 'unique:codes,name'],
            ],
            'code' => [
                'label' => 'Code',
                'rules' => ['nullable', 'string', 'max:100', 'unique:codes,code'],
            ],
            'requires_destruction_cert' => [
                'label' => 'Destruction certificate',
                'rules' => ['nullable', 'boolean'],
                'type' => 'boolean',
            ],
        ],
        'search' => ['name', 'code'],
        'order'  => ['name' => 'asc'],
    ],

    'scopes' => [
        'title'  => 'Scopes',
        'model'  => App\Models\Scope::class,
        'fields' => [
            'scope' => [
                'label' => 'Scope',
                'rules' => ['required', 'string', 'max:255', 'unique:scopes,scope'],
            ],
        ],
        'search' => ['scope'],
        'order'  => ['scope' => 'asc'],
    ],

    'document_categories' => [
        'key' => 'document_categories',
        'title' => 'Document Categories',
        'model' => \App\Models\DocumentCategory::class,
        'order' => ['name' => 'asc'],
        'fields' => [
            'name' => ['label' => 'Name', 'rules' => ['required', 'string', 'max:100', 'unique:document_categories,name']],
        ],
    ],

    'process_names' => [
        'key' => 'process_names',
        'title' => 'Process Names',
        'model' => \App\Models\ProcessName::class,
        'order' => ['name' => 'asc'],

        'fields' => [
            'sp_sort_order' => [
                'label' => 'SP order',
                'type' => 'number',
                'rules' => ['nullable', 'integer', 'min:0', 'max:99999'],
            ],
            'name' => [
                'label' => 'Name',
                'rules' => ['required','string','max:255'],
            ],
            'code' => [
                'label' => 'Code',
                'rules' => ['nullable','string','max:80','unique:process_names,code'],
            ],
            'process_sheet_name' => [
                'label' => 'Process sheet name',
                'rules' => ['required','string','max:255'],
            ],
            'form_number' => [
                'label' => 'Form number',
                'rules' => ['nullable','string','max:255'],
            ],

            'std_days' => [
                'label' => 'Std days',
                'rules' => ['nullable','integer','min:0','max:3650'],
                'type'  => 'number',
            ],

            'notify_user_id' => [
                'label' => 'Notify user',
                'rules' => ['nullable','integer','exists:users,id'],
                'type'  => 'select',
                'placeholder' => '— Select user —',
                'options_source' => 'users',
            ],

            'print_form' => [
                'label' => 'Print form',
                'type' => 'boolean',
            ],
        ],
    ],

    'planes' => [
        'title'  => 'Planes',
        'model'  => App\Models\Plane::class,
        'fields' => [
            'type' => [
                'label' => 'Type',
                'rules' => ['required', 'string', 'max:255', 'unique:planes,type'],
            ],
        ],
        'search' => ['type'],
        'order'  => ['type' => 'asc'],
    ],

    'instructions' => [
        'title'  => 'Instructions',
        'model'  => App\Models\Instruction::class,
        'fields' => [
            'name' => [
                'label' => 'Name',
                'rules' => ['required', 'string', 'max:255', 'unique:instructions,name'],
            ],
            'use_std_processes' => [
                'label' => 'Use STD Processes for new WOs',
                'rules' => ['sometimes', 'boolean'],
                'type' => 'boolean',
            ],
        ],
        'search' => ['name'],
        'order'  => ['name' => 'asc'],
    ],

    'necessaries' => [
        'title'  => 'Necessaries',
        'model'  => App\Models\Necessary::class,
        'fields' => [
            'name' => [
                'label' => 'Name',
                'rules' => ['required', 'string', 'max:255', 'unique:necessaries,name'],
            ],
        ],
        'search' => ['name'],
        'order'  => ['name' => 'asc'],
    ],

    'roles' => [
        'title'  => 'Roles',
        'model'  => App\Models\Role::class,
        'fields' => [
            'name' => [
                'label' => 'Name',
                'rules' => ['required', 'string', 'max:255', 'unique:roles,name'],
            ],
        ],
        'search' => ['name'],
        'order'  => ['name' => 'asc'],
    ],



];
