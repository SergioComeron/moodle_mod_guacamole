# mod_guacamole — Guacamole virtual labs for Moodle

[![CI](https://github.com/SergioComeron/moodle_mod_guacamole/actions/workflows/ci.yml/badge.svg)](https://github.com/SergioComeron/moodle_mod_guacamole/actions/workflows/ci.yml)

`mod_guacamole` is a Moodle activity module that gives each student a remote virtual lab. When a student opens the activity, the plugin creates (or restarts) a virtual machine on **Google Cloud Compute Engine** from a disk image chosen by the teacher, and opens it in the browser through an **Apache Guacamole** server.

## Features

- Activity module (`mod_guacamole`) that links a Moodle activity to a lab disk image.
- Per-user virtual machines on Google Cloud Compute Engine, created from managed disk images.
- Shows progress while the machine is being created or restarted, then opens it in a new tab.
- Limit on the number of simultaneous machines for each lab, with the number of free labs shown to students.
- Automatic shutdown after a set number of minutes and automatic deletion after a set number of days, run by scheduled tasks (`Stop labs` and `Delete labs`).
- Availability window for the lab (start date and time).
- Admin pages to manage disk images and to see the machines in use.
- Capabilities to control who can add the activity, manage images, and set the shutdown time, deletion days and number of instances of a lab.

## Requirements

- Moodle 4.0 or later (`$plugin->requires = 2022041900`). CI runs on Moodle 4.5, 5.0, 5.2 and 5.3.
- PHP 8.1–8.3, as tested in CI (Moodle 5.0 requires PHP 8.2+; Moodle 5.2 and 5.3 require PHP 8.3+).
- MySQL or PostgreSQL (both tested in CI).
- An Apache Guacamole server, with a user that the plugin can use.
- A Google Cloud project with Compute Engine enabled and a service account JSON key file.

The Google API PHP Client is bundled in `instances/google-api-php-client` (Apache-2.0, declared in `thirdpartylibs.xml`), so no extra Composer step is needed.

## Installation

### From a ZIP

1. Download the ZIP of the latest release from [GitHub Releases](https://github.com/SergioComeron/moodle_mod_guacamole/releases).
2. In Moodle, go to *Site administration > Plugins > Install plugins* and upload the ZIP.
3. Follow the upgrade steps on screen.

### With git

```bash
cd /path/to/moodle/mod        # on Moodle 5.1+: /path/to/moodle/public/mod
git clone https://github.com/SergioComeron/moodle_mod_guacamole.git guacamole
```

Then visit *Site administration > Notifications* to finish the installation. The folder must be named `guacamole`.

## Configuration

Go to *Site administration > Plugins > Activity modules > Guacamole*:

| Setting | Description | Default |
|---|---|---|
| Guacamole user name / Guacamole user pass | Account used to talk to the Guacamole server | — |
| Guacamole username source | Moodle username, or Entra ID / OpenID Connect username from `auth_oidc`. This setting appears only when the `auth_oidc` plugin is installed | Moodle username |
| Guacamole domain server | Domain of the Guacamole backend | — |
| Cloud project | Google Cloud project name | — |
| Zone cloud project | Compute Engine zone | `europe-west1-b` |
| Templates group | Group of templates | — |
| Default max number of instances | Maximum simultaneous machines per lab | — |
| Default number of minutes to shutdown | Idle time before a machine is stopped | — |
| Default days to delete | Days before a machine is deleted | — |
| Seconds wait | Seconds to wait while the machine starts | `50` |
| GCP machine type | Compute Engine machine type | `n2d-custom-2-6144` |
| GCP disk type | Persistent disk type (`pd-ssd`, `pd-balanced`, `pd-standard`) | `pd-ssd` |
| Help | Help text shown to users | — |
| Google json file | Service account JSON key file | — |

The same page links to **Manage images** (add, edit and delete disk images) and **Show images** (admin page to view and manage virtual machine instances).

### Activity settings

When adding a Guacamole activity to a course:

- **Session name**: name of the activity.
- **Lab name**: the disk image to use.
- **Days to delete** and **Minutes to shutdown**: editable only by users with the matching capabilities.
- **Availability**: when the lab opens.

## Usage

Students open the activity and click to start their machine. The plugin creates a new machine or restarts the existing one, shows the progress, and opens the virtual machine in a new tab. Machines are stopped and deleted automatically by the scheduled tasks.

## Development and testing

- Work on branches from `dev` and open pull requests against `dev`; `master` is the release branch.
- CI (`.github/workflows/ci.yml`) runs [moodle-plugin-ci](https://github.com/moodlehq/moodle-plugin-ci): PHP lint, PHP CodeSniffer (Moodle standard) and PHPUnit.
- PHPUnit tests are in `tests/`.
- Releases are created automatically by `.github/workflows/auto-release.yml` when `$plugin->release` in `version.php` changes on `master`.

## License

GNU GPL v3 or later. See <http://www.gnu.org/copyleft/gpl.html>.

## Author

© 2019 Sergio Comerón Sánchez-Paniagua
