<?php

return [
    // When the daily check of all sites runs, in the timezone of the Vito instance.
    'daily_check_at' => '04:30',

    // A check that is older than this many hours is shown as out of date in the overview.
    'stale_after_hours' => 36,

    // Where WP-CLI is downloaded from when a server does not have it. It is stored in the home directory
    // of the site user and never installed system-wide.
    'wp_cli_url' => 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar',

    // Whether uninstalling the plugin also drops its table.
    'drop_tables_on_uninstall' => false,
];
