<?php

return [

    /*
    |--------------------------------------------------------------------------
    | DocuFlow Google account
    |--------------------------------------------------------------------------
    |
    | Submitters share each Google Workspace file with this account as Viewer.
    | Placeholder until DOST-STII IT creates the real account.
    |
    */

    'google_account_email' => env('DOCUFLOW_GOOGLE_ACCOUNT', 'docuflow@stii.dost.gov.ph'),

    /*
    |--------------------------------------------------------------------------
    | AI Assistant
    |--------------------------------------------------------------------------
    |
    | Where the AI Assistant answers. Empty until it is set up: then "Turn On"
    | in AI Settings says it cannot be reached and it stays off.
    |
    */

    'ai_url' => env('DOCUFLOW_AI_URL'),

];
