# Changelog

## [v1.11.1] - 2026-12-26

### Correcciones
- security: enforce `require_login()` and `mod/guacamole:manageimages` before reading or writing `guacamole_images` in `editimage.php` and `manageimages.php`, switch image `name` and `cloudimage` fields to `PARAM_TEXT`, escape image names with `s()`, and require a valid `sesskey` for image deletes (PR #52; reported privately by Ugur Celik / @ucsurf)
- security: harden sibling endpoints (`showimages.php`, `view.php`, `getter.php`, `grade.php`, `instances/drive.php`, `instances/start.php`, `instances/load.php`, `instances/status.php`) with login, capability, sesskey, and output escaping checks (PR #52)

### Otros cambios
- docs: add root `SECURITY.md` with GitHub Private vulnerability reporting instructions (PR #52)

## [v1.11] - 2026-12-21

### Correcciones
- fix race condition between existDisk() and createInstance() in instances/load.php with creating state claim and upgrade deduplication of (imageid, userid) (#22, PR #48)
- verify GCP instance RUNNING state with retries and timeout before marking VMs as started (#9, PR #49)
- security: update vendored phpseclib/phpseclib from 3.0.56 to 3.0.60 (fixes CVE-2026-84308 / GHSA-q97c-8qh3-fpc6) and paragonie/constant_time_encoding from v3.1.3 to v3.1.5 (PR #50)

### Otros cambios
- move view.php inline JavaScript to the mod_guacamole/view AMD module (#24, PR #47)


## [v1.10] - 2026-12-21

### Correcciones
- add a single blank line after file docblocks
- compatibilidad con Moodle 5.2 (MOD_PURPOSE_INTERFACE eliminado en MDL-87425)

### Otros cambios
- chore: update README, add Moodle 5.2 CI and PR template, bump to v1.10
- chore(deps): bump google/apiclient
- chore(deps): regenerate vendor for google/apiclient 2.20.2
- chore(deps): bump google/apiclient


## [v1.9] - 2026-08-22

### Correcciones
- upgrade guzzle, psr7, and phpseclib to close GHSA alerts

### Otros cambios
- release: bump to v1.9 and update build date to 2026082200
- release: bump to v1.8 and update build date to 2026052501
- chore(deps): bump google/apiclient


## [v1.8] - 2026-05-25

### Correcciones
- recover VM when disk exists but GCP instance was manually deleted
- handle GCP 404 gracefully in deleteinstance and deletedisk

### Otros cambios
- release: bump to v1.8 and update build date to 2026052501


## [v1.7] - 2026-05-04

### Correcciones
- correct multi-line function call format in showimages.php (PHPCS)
- include all name fields in user query for fullname() in showimages.php

### Otros cambios
- release: bump to v1.7 and update build date to 2026050401
- chore: add Composer cleanup script to keep only Compute service


## [v1.6] - 2026-04-27

### Nuevas funcionalidades
- differentiate new VM vs restart in loading UX
- progress bar with live status in start.php
- async VM polling — eliminate sleep() from load.php

### Correcciones
- remove duplicate heading in showimages.php
- replace jQuery selectors with vanilla JS in view.php
- PHPCS errors — spacing in getComputersUsed, line length in settings.php
- remove jQuery CDN, fix id=box quotes, replace error(), remove duplicate require, update plugin->requires to Moodle 4.0
- correct config.php path in grade.php (missing leading slash)
- replace exit() with exceptions in GCP functions, add try/catch in cron_task_delete
- replace hardcoded 'Pruebas' with 'mod_guacamole' in GCP client application name
- remove state tabs, use Moodle langconfig date format in showimages.php
- wall-clock timeout in waitForZoneOperation, null guard for guaidconnection, clean orphaned loading VMs
- add HTTP timeout to all GCP API calls via guacamole_gcp_client() helper
- preserve 'started' state in load.php and use lowercase name in cron_task
- smart button behavior based on VM state in view.php
- preserve view.php content when opening VM in new tab
- fallback to obtenerIdInstanciaGuacamole() if crearConexion() returns empty
- use \$guaidconnection directly instead of re-querying Guacamole
- change vm_ready message to 'Validando servicio de escritorio remoto'
- async VM deletion — showimages.php no longer blocks on GCP calls
- wait guacamole_seconds_wait after RUNNING before redirecting
- disable PHP time limit in load.php for VM creation
- increase execution time limit in load.php to 180s
- handle load.php errors gracefully in start.php
- guard fechadesconexion() against non-array entries in history response
- start.php outputs minimal HTML without Moodle chrome
- embedded layout for start.php and null check in load.php
- use absolute URL for load.php in fetch() call
- replace AMD require/jQuery with native fetch() in start.php
- guard guacamole_get_token() against non-array JSON response
- add proper Moodle page setup to start.php
- add CSRF protection to load.php AJAX endpoint
- escape $url with json_encode() to prevent XSS in view.php
- update google/apiclient to v2.19.2 and bump PHP platform to 8.1
- use guacamole_get_token/api_request helpers in cron_task and handle activeConnections as map
- auto-release tag has double 'v' when release already starts with v
- get_instance() now uses its $id parameter instead of hardcoded 3
- validate userid against authenticated user in load.php
- add thirdpartylibs.xml to exclude vendored google-api client
- resolve all CI failures (postgres, phpcs, phpunit coverage)
- add test generator and fix phpcs CI invocation
- resolve all PHPCS errors across the codebase

### Documentación
- actualizar CHANGELOG para vv1.5 [skip ci]

### Otros cambios
- ci: add workflow_dispatch and remove path filter from auto-release
- test: expand coverage for getComputersUsed, orphaned loading cleanup, null guaidconnection and deleting state
- improve: fix N+1 query in getComputersUsed, add state/root DB index, make GCP machine and disk type configurable
- improve: rewrite showimages.php with state badges, counters, tabs, user info and dates
- style: replace emoji with CSS spinner in VM loading screen
- revert: restore original view.php button behavior (content replace on click)
- debug: wrap load.php logic in try-catch to return JSON errors
- refactor: extract guacamole_get_token() and guacamole_api_request() helpers
- ci: add auto-release workflow on version.php bump
- Fix CI: upgrade MySQL to 8.4 and install en_AU.UTF-8 locale
- CI: test against Moodle 4.5, 5.0 and 5.1 with PHP 8.1-8.3
- CI: add PostgreSQL and test against Moodle 4.3, 4.4 and 4.5
- Fix CI: set max_input_vars=5000 required by Moodle PHPUnit
- Fix CI: remove pre-created DB and use root for moodle-plugin-ci
- Fix CI: pass db credentials explicitly to moodle-plugin-ci install
- Fix CI: use composer create-project to install moodle-plugin-ci
- Add PHPUnit tests, PHPCS config and GitHub Actions CI workflow
- Add .claude/settings.local.json to .gitignore
- Add Dependabot config for Google API PHP client updates
- Add .gitignore to exclude CLAUDE.md
- new version 1.5
- new version google api and fix regresion icon 4.0
- new version googple api php. v2.16.0
- Google PHP api version v2.15.3
- new version 1.4 (2023093100)
- fix index.php table
- new version
- icon compatibility with moodle 4
- new version 1.2 (2023061302)
- Fix problem with disktype
- new version
- Tipo disco duro
- new version
- Cambio tipo de máquina
- Cambio disco normal por ssd
- new version
- correct get_objectid_mapping function
- add function get_other_mapping()
- Actualización API google 2.12.6
- Se elimina prueba.php
- Check that it is in the production environment to avoid machine deletions in other environments.
- borro json
- Produccion 2020021400


## [vv1.5] - 2026-04-17

### Correcciones
- add thirdpartylibs.xml to exclude vendored google-api client
- resolve all CI failures (postgres, phpcs, phpunit coverage)
- add test generator and fix phpcs CI invocation
- resolve all PHPCS errors across the codebase

### Otros cambios
- ci: add auto-release workflow on version.php bump
- Fix CI: upgrade MySQL to 8.4 and install en_AU.UTF-8 locale
- CI: test against Moodle 4.5, 5.0 and 5.1 with PHP 8.1-8.3
- CI: add PostgreSQL and test against Moodle 4.3, 4.4 and 4.5
- Fix CI: set max_input_vars=5000 required by Moodle PHPUnit
- Fix CI: remove pre-created DB and use root for moodle-plugin-ci
- Fix CI: pass db credentials explicitly to moodle-plugin-ci install
- Fix CI: use composer create-project to install moodle-plugin-ci
- Add PHPUnit tests, PHPCS config and GitHub Actions CI workflow
- Add .claude/settings.local.json to .gitignore
- Add Dependabot config for Google API PHP client updates
- Add .gitignore to exclude CLAUDE.md
- new version 1.5
- new version google api and fix regresion icon 4.0
- new version googple api php. v2.16.0
- Google PHP api version v2.15.3
- new version 1.4 (2023093100)
- fix index.php table
- new version
- icon compatibility with moodle 4
- new version 1.2 (2023061302)
- Fix problem with disktype
- new version
- Tipo disco duro
- new version
- Cambio tipo de máquina
- Cambio disco normal por ssd
- new version
- correct get_objectid_mapping function
- add function get_other_mapping()
- Actualización API google 2.12.6
- Se elimina prueba.php
- Check that it is in the production environment to avoid machine deletions in other environments.
- borro json
- Produccion 2020021400

