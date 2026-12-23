<?php

// Verified against ELEB CMM 32-10-01, revision 30/Jan/2026:
// p.1051 FIG1001 sheet5: 2309-2002 ER; pp.1106-1107 FIG1012 sheets5-6:
// 2309-3002/3100 LR and 2309-4002 XR. Do not infer a branch for other P/Ns.
$eleb = [
    '2309-2002-' => [1001, 1011],
    '2309-3002-' => [1012, 1021],
    '2309-3100-' => [1012, 1021],
    '2309-4002-' => [1012, 1021],
];

return [
    // ELEB CMM32-33-08: pp1013/1015 FIG1001 ER; pp1017/1018 FIG1002 LR.
    // ER/LR identify range configurations, not left/right sides.
    '32-33-08' => [
        '2309-2700-' => [1001, 1001],
        '2309-3700-' => [1002, 1002],
    ],
    '32-10-01 ELEB' => $eleb,
    // The same ELEB manual retains its original number in the local catalog.
    '32-10-01' => $eleb,
    // Goodrich CMM32-61-01,27Apr2010: pp1007-1008 are49103,
    // p1011/1012 is49313. Unit EFF A-H is local to each figure.
    '32-61-01' => [
        '49103-' => [1, 1],
        '49313-' => [2, 2],
    ],
];
