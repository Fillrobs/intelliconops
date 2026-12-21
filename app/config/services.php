<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'intelliconops_worker' => [
        'url' => env('INTELLICONOPS_WORKER_URL', 'http://python-worker:8000'),
        'token' => env('INTELLICONOPS_WORKER_TOKEN'),
        'timeout' => (int) env('INTELLICONOPS_WORKER_TIMEOUT', 900),
        'remote_user' => env('ANSIBLE_REMOTE_USER', 'intelliconops'),
    ],

    'workflow_authoring' => [
        'url' => env('WORKFLOW_AUTHORING_URL'),
        'token' => env('WORKFLOW_AUTHORING_TOKEN'),
        'model' => env('WORKFLOW_AUTHORING_MODEL'),
    ],

    'azure' => [
        'admin_username' => env('AZURE_ADMIN_USERNAME', 'intelliconops'),
    ],

    'deepseek' => [
        'api_key' => env('DEEPSEEK_API'),
        'url' => env('DEEPSEEK_API_URL', 'https://api.deepseek.com'),
        'model' => env('DEEPSEEK_MODEL'),
    ],

    'ai_day2' => [
        // Optional existing Git worktree used for immutable generated-source evidence.
        'git_repository' => env('AI_DAY2_GIT_REPOSITORY'),
        'artifact_retention_days' => (int) env('AI_DAY2_ARTIFACT_RETENTION_DAYS', 30),
        'artifact_user_quota_bytes' => (int) env('AI_DAY2_ARTIFACT_USER_QUOTA_BYTES', 104857600),
        'artifact_max_per_operation' => (int) env('AI_DAY2_ARTIFACT_MAX_PER_OPERATION', 5),
    ],

    'oidc' => [
        'enabled' => (bool) env('OIDC_ENABLED', false),
        'client_id' => env('OIDC_CLIENT_ID'),
        'client_secret' => env('OIDC_CLIENT_SECRET'),
        'redirect' => env('OIDC_REDIRECT_URI', '/auth/oidc/callback'),
        'base_url' => env('OIDC_BASE_URL'),
        'button_label' => env('OIDC_BUTTON_LABEL', 'Sign in with SSO'),
        'scopes' => explode(',', env('OIDC_SCOPES', 'openid,profile,email,groups')),
        'group_claim' => env('OIDC_GROUP_CLAIM', 'groups'),
        'group_map' => json_decode(env('OIDC_GROUP_MAP', '{}'), true) ?: [],
    ],

];
