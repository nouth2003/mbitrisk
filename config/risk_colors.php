<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

/**
 * Single source of truth for risk level colors (P6.x).
 * Edit this file only — all PHP, admin UI, CSS, and JS read from here via risk_color_helper.php.
 */
return [
    'levels' => [
        'low' => [
            'label' => 'Low',
            'color' => '#00CD00',
        ],
        'medium' => [
            'label' => 'Medium',
            'color' => '#FFFF00',
        ],
        'high' => [
            'label' => 'High',
            'color' => '#FFA500',
        ],
        'very_high' => [
            'label' => 'Very High',
            'color' => '#FF0000',
        ],
    ],
];
