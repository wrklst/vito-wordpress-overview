# Changelog

## 0.5.5

- Vito 4.4: the entry "WordPress" shows the WordPress mark again. Vito offers plugins only Lucide icons; the script puts
  the mark in place of the stand-in, which stays if the script does not run.

## 0.5.4

- Vito 4.4: the entry "WordPress" is Vito's own navigation entry; the plugin no longer builds it from Vito's markup.
  It leads to the overview's page and still opens it inside Vito's layout, with the number of sites with updates. Up
  to Vito 4.3 nothing changes.

## 0.5.3

- **Delete images without file**: per site, and for all sites with one button above the list. An article image whose
  file is gone is deleted from the media library, as the media library would; the articles that showed it then show no
  article image, and the log names them. An image is only deleted when no file of it is on the server and its address
  answers 404 or 410, so an image a plugin keeps elsewhere (S3, a CDN) is left alone.

## 0.5.2

- **Repair images on all sites**: one button above the list starts the repair on every site with images to repair,
  for those who may change them. Sites that are busy are left alone; nothing is deleted, only the sizes WordPress would
  have made itself are added.

## 0.5.1

Article images that stayed "incomplete" however often they were repaired.

- **Repair images** works through all of them: a check lists 50, so one round repaired 50 and the rest stayed. Now the
  next round takes the next 50 while a round makes progress, up to 1,000. What WordPress could not make is said at the
  end of the log.
- **No longer counted**: `1536x1536` and `2048x2048`, which WordPress adds only for `srcset` (a theme that asks for one
  gets the whole image), and sizes larger than the image as it is now. An image cut in the media library keeps the
  measures of its original in its metadata; it was asked for sizes it could never have.
- **Images without file** are shown apart, as "N images without file": no repair helps, the image has to be uploaded
  again or replaced in its article.
- **Sites that could not be checked**: Vito runs every command with `set -e`, so an image check that failed ended the
  whole check ("SSH command failed with an error"). It no longer does, and a theme that needs a plugin to load (Sage
  needs Acorn) is checked with the plugins loaded.

## 0.5.0

- **Article images without all their sizes** are found with every check: images used as article images that lack a
  size the theme makes (such as `lg`). Their size was cut off while they were processed, or a translation plugin
  copied them before their sizes existed. A page that shows such an image in that size fails, above all a front end
  that reads the sizes from the API. The site shows "N images incomplete"; its detail lists them.
- **Repair images** makes the missing sizes, as the media library would, with the theme loaded and without plugins.
- The check loads the theme of the site (it registers the sizes) but no plugin. A site whose theme does not load
  without its plugins keeps what was known.

## 0.4.4

- The name of the server is no longer cut off in the list: names often differ only at their end. Hovering it tells the
  server and its project, hovering a long domain the whole domain.

## 0.4.3

Hardening after a review of the plugin's security.

- The address a site gives for itself is only shown as a link when it is an `http` or `https` address. Whoever runs
  a site could have set it to a `javascript:` address, which would have run in Vito when clicked.
- WP-CLI that has to be downloaded is checked against the SHA-512 checksum its publisher lists, fetched over HTTPS
  only, and kept in a directory only the site user can read.
- A plugin or theme whose name starts with a dash is never handed to WP-CLI, which would read it as an option.
- README: a section on security.

## 0.4.2

- A site that was never checked is no longer listed until the next hourly check as if it ran WordPress. It is
  checked as soon as the overview is opened and only appears when it turned out to run WordPress.

## 0.4.1

- Whether "Update all sites" updates a site is shown and switched in the list itself, in the column "Bulk updates"
  ("Included" or "Manual only"). Before, the switch was only at the bottom of an opened site.
- Every site links to its page in Vito: the arrow next to its name, and "Open the site in Vito" in its detail.

## 0.4.0

- Waiting updates can be installed from the overview: a single plugin or theme, all plugins or themes of a site,
  WordPress itself, everything on a site, or everything on all sites with **Update all sites**.
- A site can be left out of "Update all sites" and is then only updated on its own.
- Before anything is changed the database of the site is saved on its server
  (`~/.vito-wordpress-overview/backups`, the newest three are kept). If that fails, nothing is updated.
- The site is requested before and after an update. A site that answered before and fails afterwards is shown as a
  failed update and reported to the notification channels of the project. Nothing is rolled back automatically.
- Installing updates takes write access to the project (owner or admin); reading stays open to every member.
- Updates are written to the logs of the server in Vito. Object and page caches are flushed afterwards.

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
