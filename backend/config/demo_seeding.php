<?php

return [
    // Never enable this for an operational database. See README.md.
    'enabled' => env('DEMO_SEEDING_ENABLED', false),
    'prompt_passwords' => env('DEMO_SEEDING_PROMPT_PASSWORDS', false),
    'include_additional' => env('DEMO_SEEDING_INCLUDE_ADDITIONAL', false),
    'include_history' => env('DEMO_SEEDING_INCLUDE_HISTORY', false),
];
