<?php

return [
    'allow_register' => (bool) env('ALLOW_REGISTER', true),
    'limit_factor' => env('POS_LIMIT_FACTOR', 1),
    'allow_demo' => (bool) env('ALLOW_DEMO', true),
];
