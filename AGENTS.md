# AGENTS.md — mod_guacamole

Guía corta para agentes (y personas) que trabajan en este plugin. CLAUDE.md apunta aquí.

## Qué es
Actividad de laboratorios remotos Guacamole, usada en UDIMA. Identifica al usuario con `oidcusername`.

## Dónde vive
- Repo standalone en `~/moodles/plugins/moodle_mod_guacamole` (GitHub SergioComeron/moodle_mod_guacamole).
- No está enlazado en stable_502; la testsuite solo aparece en stable_405.
- En Moodle 5.x el código va bajo `public/` y `admin/cli` sigue en la raíz.
- Por el symlink, los endpoints web cargan `config.php` con `require_once(dirname($_SERVER['SCRIPT_FILENAME'], 3) . '/config.php');` (no con `__DIR__` ni `../../config.php`).

## Ramas
- Se trabaja en ramas sacadas de `dev` y se abre PR hacia `dev`. `master` es la rama por defecto y de release.

## Lint
No hay `phpcs.xml` ni phpcs en el repo. En local se puede usar el de otro plugin con el estándar de Moodle (por ejemplo `~/moodles/plugins/block_zoom_udima/vendor/bin/phpcs --standard=moodle --extensions=php --ignore=vendor .`). En CI lo pasa `moodle-plugin-ci phpcs`. El CI pasa `moodle-plugin-ci phpcs`. `instances/google-api-php-client-*` es de terceros.

## Tests
PHPUnit en `tests/` (3 ficheros y un generador).

```bash
# Moodle 4.5
cd ~/moodles/stable_405/moodle
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --testsuite mod_guacamole_testsuite
```

No hay hook pre-push.

Purgar cachés tras cambiar cadenas, plantillas o callbacks: `php admin/cli/purge_caches.php` (en la raíz del Moodle).

## Compilar
No hay AMD.

## Probar en un Moodle y sacar la prueba
- Moodle local: `~/moodles/stable_502/moodle` (5.2, como producción) y `~/moodles/stable_405/moodle` (4.5).
- Los despliegues en los Moodle de pruebas compartidos los hace Sergio; los agentes no entran en servidores.
- **Cada PR lleva una prueba visible** en el apartado «Prueba» de la plantilla: la salida de PHPUnit (y de Behat si lo hay) y, si cambia la interfaz, una captura del Moodle de pruebas con el antes y el después. Que los tests pasen no basta.

## CI
`ci.yml`: push y PR hacia `dev` y `master`. phplint, phpcs y PHPUnit en 4.5, 5.0, 5.1 y 5.2, mysqli y pgsql. `auto-release.yml` no se toca.

## Qué no se toca
- Todo va por PR hacia la rama de trabajo, con el CI en verde. Nada de merge ni push directo a `dev`, `main` o `master` sin el OK de Sergio.
- No subir `$plugin->version`, ni crear tags o releases, sin el OK de Sergio (dispara el upgrade y los workflows de release).
- Nada de servidores ni producción.
- Sin `Co-Authored-By` en los commits.
- No versionar un `phpunit.xml` propio si el repo no lo tiene ya (moodle-plugin-ci genera el suyo).

## Notas que no se deducen del código
- En Moodle 5.2 ya no existe `MOD_PURPOSE_INTERFACE` (MDL-87425).
