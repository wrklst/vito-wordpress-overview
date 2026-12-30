<?php

return [
    // How often all sites are checked. At least every 5 minutes; from 60 on, whole hours are used.
    'check_interval_minutes' => 60,

    // A check that is older than this many hours is shown as out of date in the overview.
    'stale_after_hours' => 6,

    // Whether a message goes to the notification channels of the project when a check finds updates that were
    // not waiting before. The first check of a site never notifies.
    'notify_on_new_updates' => true,

    // Whether the overview gets an entry in Vito's main navigation and opens inside Vito's layout. From Vito 4.4 on
    // the entry is Vito's own; a small script added to its pages shows the number and the frame (up to 4.3 it adds
    // the entry, too). Set to false for neither; the overview stays reachable at /wordpress-overview and from the
    // Features of servers and sites.
    'vito_navigation' => true,

    // Whether the database of a site is saved on its server before updates are installed. The files are in
    // ~/.vito-wordpress-overview/backups of the site user. Without a backup that worked, nothing is updated.
    'backup_before_update' => true,

    // How many of these backups are kept per site.
    'backups_to_keep' => 3,

    // Where WP-CLI is downloaded from when a server does not have it. It is stored in the home directory
    // of the site user and never installed system-wide.
    'wp_cli_url' => 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar',

    // Whether uninstalling the plugin also drops its table.
    'drop_tables_on_uninstall' => false,
];
