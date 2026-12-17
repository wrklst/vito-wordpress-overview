# WordPress Overview for VitoDeploy

A [VitoDeploy](https://vitodeploy.com) plugin that shows, on one page, which WordPress sites across all your servers
have updates waiting: WordPress core, plugins and themes.

![WordPress Overview inside Vito: sites with waiting updates, one opened with its plugins and the update buttons](docs/screenshot.png)

It is made for people who run many WordPress installations on Vito and want to keep track of what is outdated
without logging in to every site.

## What it does

- Lists every WordPress site of all projects you are a member of in one list, with the server and project of each;
  sites with updates waiting come first.
- Shows for each site the WordPress version and a waiting core update, the PHP version, and how many plugins and
  themes have updates. Open a site to see which plugins and themes, with the installed and the new version.
- Adds an entry **WordPress** to Vito's main navigation, with the number of sites that have updates waiting, and
  opens the overview inside Vito's layout.
- Filters: all sites, sites with updates waiting, sites that are up to date, sites that could not be checked.
- Checks all sites every hour, and on demand with "Check all now" or per site.
- Shows the status inside Vito: the **Features** page of a site shows its WordPress version and waiting updates, the
  **Features** page of a server a summary of its WordPress sites. The action **Status** lists the details.
- Sends a message to the notification channels of the project (Slack, Discord, Telegram, email) when a check finds
  updates that were not waiting before.
- Finds WordPress on its own. Sites of the types WordPress, PHP and PHP Blank are asked on their server whether
  they run WordPress; the others are left out.

Checks only read. Nothing on a site changes until someone installs an update from the overview.

## Article images

With every check the plugin looks at the images used as article images (featured images) and lists those that lack a
size the theme makes, such as `lg`. Such an image comes from an upload whose processing was cut off, or from a copy a
translation plugin made before the sizes existed. A page that shows it in that size fails, above all a front end that
reads the sizes from the REST API: one image is enough to take a home page down when an editor puts it there.

The site then shows **N images incomplete**; its detail lists the images, their articles and the missing sizes, and
**Repair images** makes the missing sizes, as the media library would (`wp_update_image_subsizes`), for those who may
change the site. It works through 50 images at a time and goes on with the next ones while a round makes progress.
**Repair images on all sites** above the list does the same on every site with images to repair. The
check and the repair run with the theme loaded, because the theme registers the sizes, and without plugins, unless the
theme does not load without them (Sage needs Acorn).

What is not counted: the sizes `1536x1536` and `2048x2048`, which WordPress adds only to offer larger files in
`srcset`, and a size larger than the image as it is now, also after it was cut in the media library. An image whose
file is no longer on the server shows as **N images without file**: no repair brings it back, it has to be uploaded
again or replaced in its article, or deleted with **Delete images without file** (per site, or on all sites at
once). That only deletes an image whose file is gone and whose address answers 404 or 410; its articles then show no
article image.

## Installing updates

Open a site in the overview to update a single plugin or theme, all of them, WordPress itself, or everything on that
site. **Update all sites** installs everything that is waiting on every site. The column **Bulk updates** of the
list switches a site between "Included" and "Manual only"; a site that is manual only is left alone by "Update all
sites" and only updated on its own.

- Updates run with WP-CLI as the user of the site, with plugins and themes loaded, as in the WordPress dashboard:
  commercial plugins announce their updates only then. A site that does not start that way is updated without them.
- Only what the last check found waiting is installed.
- The database is saved first, to `~/.vito-wordpress-overview/backups` of the site user (gzip, readable by that user
  only, newest three kept). If saving fails, nothing is updated. Files are not saved: use Vito's backups for those.
- The front page is requested before and after. A site that answered and now fails is marked "Update failed" and the
  project's notification channels get a message. Nothing is rolled back automatically; restore the database with
  `wp db import` and the old version with `wp plugin install <name> --version=<old> --force`.
- Afterwards the object cache is flushed, and the page cache where a purge queue exists in `~/cache-purge`.
- Updates take write access to the project (owner or admin) and are written to the server's logs in Vito.

## Requirements

- VitoDeploy 4.x
- WP-CLI on the server is used when it is there. Where it is missing, the plugin downloads `wp-cli.phar` into
  `~/.vito-wordpress-overview` in the home directory of the site user. Nothing is installed system-wide.

## Installation

1. In Vito, open **Admin → Plugins → Community** and install **WordPress Overview**, or install it from the
   repository URL `https://github.com/wrklst/vito-wordpress-overview`.
2. Enable the plugin under **Installed**.
3. Open the overview at `/wordpress-overview` on your Vito instance. It is also linked from the **Features** of every
   server and of every site that could run WordPress.
4. Click **Check all now** for the first check.

## How a check works

For each site the plugin opens one SSH session as the user of the site and runs WP-CLI in the web directory:

```
wp core version
wp core check-update --format=json
wp plugin list   --fields=name,title,status,version,update,update_version,auto_update --format=json
wp theme list    --fields=name,title,status,version,update,update_version,auto_update --format=json
wp option get siteurl
```

Every command runs with `--skip-plugins --skip-themes`, so no plugin or theme code is loaded: a broken plugin cannot
break the check. The answers are stored in the table `wordpress_overview_sites` of your Vito database.

Which updates are waiting is what WordPress itself knows from its own update check, which it runs twice a day.
Updates of commercial plugins show up when the plugin reports them to WordPress the usual way.

## Configuration

Defaults live in [`config.php`](config.php). Override them in Vito's configuration under the key `wordpress-overview`:

| Key | Default | Meaning |
| --- | --- | --- |
| `check_interval_minutes` | `60` | How often all sites are checked |
| `stale_after_hours` | `6` | Checks older than this are marked as old |
| `notify_on_new_updates` | `true` | Whether new waiting updates are sent to the notification channels |
| `vito_navigation` | `true` | Whether Vito's main navigation gets the entry "WordPress" (see below) |
| `backup_before_update` | `true` | Whether the database is saved before updates are installed |
| `backups_to_keep` | `3` | How many of these backups are kept per site |
| `wp_cli_url` | official `wp-cli.phar` | Where WP-CLI is downloaded from when a server has none |
| `drop_tables_on_uninstall` | `false` | Whether uninstalling also drops the table |

The hourly check is the command `php artisan wordpress-overview:check`; `--site=ID` checks a single site.

## The entry in Vito's navigation

Vito's interface is a compiled application and offers plugins no place in its navigation. The plugin therefore adds
a small script ([`resources/assets/navigation.js`](resources/assets/navigation.js)) to the pages Vito sends. The
script puts the entry after "Sites" and shows the overview in a frame in place of the page's content.

This depends on Vito's markup, which is not a public interface. If a Vito update changes it, the entry is missing
until the plugin follows; Vito itself is not affected, and the overview stays reachable at `/wordpress-overview` and
from the Features of every server and site. Set `vito_navigation` to `false` to leave Vito's pages untouched.

## Who can see what

The overview shows the sites of all projects the signed-in user is a member of, with any role, because a check only reads
versions. Sites of other projects are neither shown nor can they be checked. Installing updates takes the role owner or
admin in the project of the site.

## Security

- **Who may do what.** Reading versions takes membership of the project a site belongs to. Installing updates and
  the switch for "Update all sites" take what Vito asks for changing the site. Forms carry Vito's CSRF token.
- **As whom it runs.** Every command runs over SSH as the user of the site, never as root and never with sudo. The
  checks run WP-CLI without loading plugins and themes; `wp-config.php` is still read, as WordPress itself reads
  it. Updates load plugins and themes, as the dashboard does.
- **What goes into a command.** The directory and the PHP version of the site as Vito has them, quoted, and names
  of plugins and themes that the last check found waiting: letters, digits, `.`, `_` and `-`, starting with a
  letter or digit, so a name can never be read as an option by WP-CLI.
- **What a site tells is not trusted.** Names, versions and the address a site gives for itself come from the
  site, and whoever runs the site decides what they say. They are shown as text. The address only becomes a link
  when it is an `http` or `https` address; a `javascript:` address would run in Vito with the rights of whoever
  clicks it.
- **WP-CLI.** Where a server has none, it is downloaded once per site user, over HTTPS, into a directory only that
  user can read, and only kept when it matches the SHA-512 checksum published next to it. The checksum comes from
  the same place as the file: it catches a download that was cut off or damaged, not a publisher that was taken
  over. Install WP-CLI on the server yourself if you want to decide which one runs.
- **Backups before updates** are database dumps in `~/.vito-wordpress-overview/backups` of the site user, readable
  by that user only.

## Limitations

- An update is not rolled back automatically when it breaks a site.
- A site whose database is unreachable cannot be checked and is listed under "Could not be checked".
- WordPress multisite networks are listed as one site.

## Development

The plugin only resolves inside a VitoDeploy checkout. `bin/ci` takes care of that: it keeps a checkout in `.vito/`,
installs the plugin into it and runs what the GitHub workflow runs: code style, static analysis, the tests, and a
check with cached routes and configuration, as Vito runs in production.

```sh
bin/ci                  # against Vito 4.3.0
VITO_REF=4.x bin/ci     # against the moving release branch
```

Run it before every push. To have git do that for you:

```sh
printf '#!/usr/bin/env bash\nexec "$(git rev-parse --show-toplevel)/bin/ci"\n' > .git/hooks/pre-push && chmod +x .git/hooks/pre-push
```

<!-- wrklst-plugins:start -->
## Feedback and contributing

Found a bug, something that reads wrong, or a case the plugin does not know? Please
[open an issue](https://github.com/wrklst/vito-wordpress-overview/issues/new). Say which version of the plugin and of Vito you run, and
what you expected. Ideas and pull requests are just as welcome; for anything larger, an issue first saves both sides
work. Before a pull request, run `bin/ci`.

Security issues please not in a public issue: write to [tobias@wrklst.art](mailto:tobias@wrklst.art). The same
address is there for anything else, too.

## More plugins for Vito

Made and used by [WrkLst](https://github.com/wrklst) for their own servers, all open source and installable from
**Admin → Plugins** in Vito:

| Plugin | What it does |
| --- | --- |
| [Dashboard](https://github.com/wrklst/vito-dashboard) | Everything that needs attention on one page: updates, restarts, sites and containers that are down, failed backups, new versions of Vito and its plugins. |
| [Site Monitor](https://github.com/wrklst/vito-site-monitor) | Checks every site every few minutes, says when one is down and when it is back, and warns before certificates expire. |
| [Backup Policies](https://github.com/wrklst/vito-backup-policies) | Nightly backups of whole sites, files and databases in one archive, kept as long as you set, with download and restore. |
| **WordPress Overview** (this one) | All WordPress sites with waiting core, plugin and theme updates, and the updates installed from one place. |
| [Docker Overview](https://github.com/wrklst/vito-docker-overview) | The Docker containers of all servers by compose project: what runs, what can be updated, restart and update with a safe routine. |
| [SSH Access](https://github.com/wrklst/vito-ssh-access) | Who may log in where: keys of people given access to Linux users of servers, and taken away again, one by one. |

### Moving to Vito?

Moving servers from SpinupWP or Laravel Forge? Use the [Vito Migrator](https://github.com/wrklst/migrate-server-to-vito)
together with your AI assistant (we recommend [Herd Studio](https://herd.laravel.com)) to migrate your servers and sites
cleanly: it records what every site is set up with, says what a move would lose, and walks through the move step by step.
<!-- wrklst-plugins:end -->

## License

[GNU Affero General Public License v3.0](LICENSE), the license of VitoDeploy itself.
