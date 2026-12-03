<?php

$email = fn (string $variable, string $demo) => strtolower(trim((string) env($variable))) ?: $demo;

return [

    /*
    |--------------------------------------------------------------------------
    | Demo login
    |--------------------------------------------------------------------------
    |
    | Real accounts use Sign in with Google. Email and password login only
    | exists while this is on, for the demo accounts. Every seeded account
    | gets the demo password.
    |
    */

    'demo_login' => env('DOCUFLOW_DEMO_LOGIN', false),

    'demo_password' => env('DOCUFLOW_DEMO_PASSWORD') ?: 'password',

    /*
    |--------------------------------------------------------------------------
    | Seeded accounts
    |--------------------------------------------------------------------------
    |
    | The email addresses of these seeded accounts. Set them to real Google
    | accounts to sign in with Google; empty ones use a demo address.
    |
    */

    'super_admin_email' => $email('DOCUFLOW_SUPER_ADMIN_EMAIL', 'superadmin@docuflow.test'),
    'backup_admin_email' => $email('DOCUFLOW_BACKUP_ADMIN_EMAIL', 'backupadmin@docuflow.test'),
    'source_email' => $email('DOCUFLOW_SOURCE_EMAIL', 'source@docuflow.test'),
    'l1_email' => $email('DOCUFLOW_L1_EMAIL', 'l1@docuflow.test'),
    'l2_email' => $email('DOCUFLOW_L2_EMAIL', 'l2@docuflow.test'),
    'l3_email' => $email('DOCUFLOW_L3_EMAIL', 'l3@docuflow.test'),

    /*
    |--------------------------------------------------------------------------
    | Email
    |--------------------------------------------------------------------------
    |
    | Whether notifications are emailed. The seeders always turn this off.
    |
    */

    'send_emails' => env('DOCUFLOW_SEND_EMAILS', true),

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
