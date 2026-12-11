# Changelog

## 0.3.1

- The entry in Vito's navigation shows the WordPress logo and no label, which did not fit and could push the icon
  out of view.
- Inside Vito's layout the overview follows the appearance of Vito's page. It stayed light when dark was chosen in
  Vito while the system was set to light. The page at `/wordpress-overview` reads the choice from the browser as
  Vito does.

## 0.3.0

- The overview has an entry **WordPress** in Vito's main navigation, with the number of sites that have updates
  waiting, and opens inside Vito's layout. "Open overview" and the Status action lead there as well.
- Vito has no hook for navigation entries, so a small script is added to its pages. `vito_navigation` set to `false`
  switches that off. If a later Vito version changes its markup, the entry is missing and nothing else is affected;
  the overview stays at `/wordpress-overview`.
- Starting the plugin no longer fails when its features are already part of a cached configuration. Vito switches a
  plugin off when its start fails.
- The checks before a release now also request the sign-in page and the script with cached routes and configuration.

## 0.2.2

- The overview is one list of all WordPress installations with the server and project of each, sites with updates
  waiting first, instead of one block per server.

## 0.2.1

- The status is shown in the description line of the feature, on the Features page of a server or site, without
  opening a dialog.
- The status dialog of a server lists every WordPress site with its versions.

## 0.2.0

- Sites are checked every hour instead of once a day (`check_interval_minutes`).
- The status of a site, and of all WordPress sites of a server, is shown inside Vito's own Features dialogs.
- A message goes to the notification channels of the project when a check finds updates that were not waiting before.
- Checks no longer write a server log each.

## 0.1.1

- Fixed: with Vito's route cache, pages and API endpoints that list servers or sites failed with a server error as
  soon as the plugin was enabled. The plugin no longer resolves its addresses by route name.

## 0.1.0

- Overview of the WordPress sites of all projects with core, plugin and theme updates.
- Daily check and checks on demand, for all sites or a single one.
- Entry points in the features of servers and sites.
