<?php

// Every ROOTLINE_SECRET_<NAME> variable becomes the secret <name>. Projects store only the name.
$secrets = [];
foreach (getenv() + $_ENV as $key => $value) {
    if (is_string($value) && str_starts_with($key, 'ROOTLINE_SECRET_')) {
        $secrets[strtolower(substr($key, strlen('ROOTLINE_SECRET_')))] = $value;
    }
}

return [

    // Where repository mirrors are kept.
    'git_dir' => env('GIT_DIR_PATH', storage_path('git')),

    // Allows a folder on this machine as a repository. Only for development and tests.
    'allow_local_repos' => (bool) env('ALLOW_LOCAL_REPOS', false),

    // Processed signals older than this are deleted. Incidents and their counts stay.
    'signal_retention_days' => (int) env('SIGNAL_RETENTION_DAYS', 90),

    'secrets' => $secrets,

    // Automatic fixes. Off until a model is set here and `project:fix` was run for a project.
    // The code the AI reads is sent to this provider.
    'ai' => [
        // `openai` also means every service or local server with the same API.
        'provider' => env('AI_PROVIDER', 'openai'),
        'url' => env('AI_URL'),
        'model' => env('AI_MODEL'),
        'key' => env('AI_KEY'),
    ],

    'fixes' => [
        // New fixes per project within 24 hours.
        'per_day' => (int) env('FIXES_PER_DAY', 5),
        // Tokens per fix, input and output together. Checked before each request, so the last one may go over it.
        'max_tokens' => (int) env('FIX_MAX_TOKENS', 400_000),
        // Hours without the error after the fix was deployed, until the incident is resolved.
        'quiet_hours' => (int) env('FIX_QUIET_HOURS', 24),
        // Seconds for one run of the setup or the tests.
        'run_timeout' => (int) env('FIX_RUN_TIMEOUT', 300),
        // Podman understands the same commands.
        'docker' => env('DOCKER_BINARY', 'docker'),
    ],

    // Every channel in this list gets every notification. These three switch on when their
    // variable is set. Add more entries here for a second chat or team. Names must be unique.
    'notifications' => array_values(array_filter([
        env('TELEGRAM_BOT_TOKEN') ? [
            'type' => 'telegram',
            'name' => 'telegram',
            'bot_token' => env('TELEGRAM_BOT_TOKEN'),
            'chat_id' => env('TELEGRAM_CHAT_ID'),
        ] : null,
        env('SLACK_WEBHOOK_URL') ? [
            'type' => 'slack',
            'name' => 'slack',
            'webhook_url' => env('SLACK_WEBHOOK_URL'),
        ] : null,
        env('NOTIFY_WEBHOOK_URL') ? [
            'type' => 'webhook',
            'name' => 'webhook',
            'url' => env('NOTIFY_WEBHOOK_URL'),
        ] : null,
    ])),

];
