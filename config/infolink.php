<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Owner
    |--------------------------------------------------------------------------
    |
    | The name of the person using this app. Action items whose `owner` is blank or equal to this name
    | (case-insensitive) are "mine"; anything else counts as delegated to a colleague.
    |
    */

    'owner_name' => env('INFOLINK_OWNER_NAME', 'Kenneth'),

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | Quiet hours (app timezone): anything but critical insights waits until they end. The same insight
    | fingerprint is pushed at most once per dedupe window.
    |
    */

    'notifications' => [
        'quiet_hours_start' => env('INFOLINK_QUIET_HOURS_START', '22:00'),
        'quiet_hours_end' => env('INFOLINK_QUIET_HOURS_END', '08:00'),
        'dedupe_hours' => (int) env('INFOLINK_NOTIFY_DEDUPE_HOURS', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Daily health check
    |--------------------------------------------------------------------------
    |
    | Anomaly thresholds: a metric is flagged at `multiplier` x its baseline (mean of the last `baseline_runs`
    | successful checks, skipped below `baseline_min`) and only above its floor. `collect_after` and
    | `digest_after`/`digest_until` are app-timezone clock times; nothing is pushed after `digest_until`.
    |
    */

    'health' => [
        // Master switch for the scheduled check + digest (manual commands still work). Off until approved live.
        'enabled' => (bool) env('HEALTH_CHECK_ENABLED', false),
        'multiplier' => 3,
        'critical_multiplier' => 10,
        'floors' => [
            'journal' => 50,
            'kernel' => 1,
            'ssh_fail' => 200,
            'nginx_5xx' => 100,
            'docker_dies' => 3,
            'waf_blocked' => 1000,
        ],
        'baseline_runs' => 7,
        'baseline_min' => 3,
        'waf_allowed_drop' => 0.3,
        'memory_pct' => 90,
        'reboot_notice_days' => 14,
        'oom_critical' => 3,
        'docker_dies' => 3,
        // Failed systemd units that are noise on EC2 (no physical console), never flagged.
        'ignored_units' => ['getty@tty1.service'],
        'ssh_allowlist' => ['211.72.1.43/32', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', '::1'],
        'retention_days' => 90,
        'collect_after' => '06:30',
        'digest_after' => '08:00',
        'digest_until' => '12:00',
        'max_attempts' => 3,
        'blind_spots' => ['Tesla QRCode引導站', 'tesla-oauth-asg', 'asg-tesla-api', 'VPN'],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI 經營團隊 (agent team)
    |--------------------------------------------------------------------------
    |
    | Permission level of the AI executives. L0: they may only save_report. L1: they may also raise_insight and
    | create_action_item (tagged with their agent). Any value other than 'L1' is treated as L0.
    |
    */

    'agents' => [
        'permission' => env('AGENT_TEAM_PERMISSION', 'L0'),
    ],

];
