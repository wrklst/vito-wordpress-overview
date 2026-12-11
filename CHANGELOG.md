# Changelog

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
