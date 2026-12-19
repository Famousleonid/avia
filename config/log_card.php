<?php

return [
    // Additional Manuals are linked by their registered unit P/Ns. Populate this
    // list only for catalog links that need explicit positions or display names.
    'child_positions' => [
        '32-21-06' => [
            '32-51-03' => [
                'assembly_ipls' => ['1-1', '1-1A', '1-1B', '1-1C'],
                'detail_ipl_order' => ['1-170', '1-260', '1-310', '1-360'],
                'legacy_preview' => true,
                // Use the same IPL with a different unit_index for each repeated assembly.
                'positions' => [
                    'LH' => [
                        'ipls' => ['2-350', '2-350A'],
                        'description' => 'Actuator Assembly, Left Hand, Steering',
                    ],
                    'RH' => [
                        'ipls' => ['2-355', '2-355A'],
                        'description' => 'Actuator Assembly, Right Hand, Steering',
                    ],
                ],
            ],
        ],
    ],
];
