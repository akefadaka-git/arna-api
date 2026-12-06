<?php

declare(strict_types=1);

return [
    // Set temporarily in Plesk's protected environment for the one-time
    // auth:reset-all-user-passwords-for-first-login operation. Remove after use.
    'initial_temporary_password' => env('ARNA_INITIAL_TEMP_PASSWORD'),
];
