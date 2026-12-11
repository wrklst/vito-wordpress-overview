<?php

return [
    // How often all sites are checked. At least every 5 minutes; from 60 on, whole hours are used.
    'check_interval_minutes' => 60,

    // A check that is older than this many hours is shown as out of date in the overview.
    'stale_after_hours' => 6,

    // Whether a message goes to the notification channels of the project when a check finds updates that were
    // not waiting before. The first check of a site never notifies.
    'notify_on_new_updates' => true,

    // Where WP-CLI is downloaded from when a server does not have it. It is stored in the home directory
    // of the site user and never installed system-wide.
    'wp_cli_url' => 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar',

    // Whether uninstalling the plugin also drops its table.
    'drop_tables_on_uninstall' => false,
];
