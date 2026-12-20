# Magento 2 upgrade kit: 2.4.7 → 2.4.8 → 2.4.9, PHP 8.3 → 8.4 → 8.5, MySQL 8.0 → 8.4

Scripts that take an Adobe Commerce / Magento Open Source **2.4.7** codebase to **2.4.9 on PHP 8.5**. They work on
patterns across the codebase rather than on individual files, and they reuse the standard tools (Rector,
PHPCompatibility, composer, git merge) wherever those already solve the problem.

- **Portable.** It's plain bash plus PHP ≥ 8.1, and everything project-specific is an environment variable.
- **Non-destructive.** Each step produces one git diff for you to review. The steps never commit, deploy or connect to a
  database. The two database tools are separate: `db-snapshot.php` only reads, and `guarded-upgrade.php` runs the
  upgrade command you hand it (§7).
- **Iterative.** Run a step, read the reports, fix what's left, re-run. New findings become a one-line rule in `rules/*.php`.

> Status: verified against Adobe release notes, the system requirements, the backward-incompatible-changes reference,
> php-src `UPGRADING`, and real 2.4.7 upgrade runs. It is not affiliated with
> Adobe. Read the diffs; you own the result.

---

## Contents
1. [Why this order](#1-why-this-order)
2. [The one Magento fact that makes this hard](#2-the-one-magento-fact-that-makes-this-hard)
3. [Quick start](#3-quick-start)
4. [Configuration](#4-configuration)
5. [Release plan and steps](#5-release-plan-and-steps)
6. [Tools reference](#6-tools-reference)
7. [Database gate](#7-database-gate)
8. [Database: utf8mb4 and MySQL 8.0 → 8.4](#8-database-utf8mb4-and-mysql-80--84)
9. [Manual checklist](#9-manual-checklist)
10. [Known issues worth knowing](#10-known-issues-worth-knowing-sept-2026)
11. [Finding runtime deprecations](#11-finding-runtime-deprecations)
12. [Extending the rules](#12-extending-the-rules)
13. [Tests](#13-tests)
14. [Limitations](#14-limitations)
15. [Sources](#15-sources)

---

## 1. Why this order

| Version | PHP | MySQL | Notes |
|---|---|---|---|
| 2.4.7-p10 | 8.2, 8.3 | none listed (p9: 8.0) | MySQL 8.0 reached EOL on 2026-04-30. 2.4.7 never supported MySQL 8.4; Adobe recommends MariaDB for 2.4.7. |
| 2.4.8-p5 | 8.3, **8.4** | **8.4** (release notes: 8.0 "still supported, upgrade recommended") | No PHP 8.5: root `composer.json` has `php: ~8.2.0\|\|~8.3.0\|\|~8.4.0` |
| 2.4.9 | **8.5** (8.4 "for upgrade purposes only") | 8.4 | First version with PHP 8.5; PHP 8.2 and 8.3 dropped. **2.4.9-p1 is announced for January 2027** (magento/magento2#41066) and carries the PHP 8.5 null-offset fixes; until then fixes ship as isolated patches and quality patches. |

Neither the PHP 8.5 jump nor MySQL 8.4 is possible on 2.4.7, and 2.4.8 cannot run PHP 8.5. 2.4.8 still runs on MySQL
8.0, so the database server moves in a window of its own between R2 and R3: code first, database later. An in-place
8.0 → 8.4 upgrade cannot be undone, so nothing else changes in that window.

| Release | Magento | PHP | DB | What it contains |
|---|---|---|---|---|
| **R1** | 2.4.7-pX (unchanged) | 8.3 | 8.0 | Code fixes that are valid on both 8.3 and 8.5. Low risk; ship it on its own. |
| **R2** | 2.4.8-pN | 8.4 | 8.0 | Composer bump, Monolog 3, Symfony Mailer, the PHP 8.4 runtime, and the utf8mb4 rebuild of every declared table (§8). |
| **DB** | 2.4.8-pN | 8.4 | **8.4** | MySQL 8.0 → 8.4 and nothing else (§8). |
| **R3** | 2.4.9 | 8.5 | 8.4 | Composer bump, Symfony 7.4, native MVC, Symfony Cache, the PHP 8.5 runtime. |

MySQL 9.x isn't supported by any version. Redis no longer appears in Adobe's requirements matrix (Valkey 8/9 does): the
cache-options page says Redis "is not supported for 2.4.9, or patch releases later than 2.4.7-p9 and 2.4.8-p4". Redis
keeps working at the protocol level (Valkey 8 is a Redis 7.2 fork and the clients are the same), but it is formally
unsupported. **2.4.9 GA routes every cache backend through symfony/cache** (`App\Cache\Frontend\Factory` has no legacy
path any more). It knows the aliases `file`, `redis`, `valkey`, `database`, `memcached`, `libmemcached`, `apc`, `apcu`,
`two_levels`/`twolevel` and `symfony_l2` (also `l2_symfony`, `symfony_l2_cache`). The Redis DSN is always
`redis://host:port/db` (no TLS, no cluster, no unix socket), and anything else, a backend class name included, silently
becomes a per-instance filesystem cache (#41213). The ways out for a class-name or TLS backend are in §5, step 30.

## 2. The one Magento fact that makes this hard

`app/bootstrap.php` calls `error_reporting(E_ALL)`, and `Magento\Framework\App\ErrorHandler::handler()` **throws an
`\Exception` for every reported error, including `E_DEPRECATED`**, in every mode.

So on PHP 8.4/8.5 each deprecation is a crashed request, cron or CLI command, with this message:

```
Exception #0 (Exception): Deprecated Functionality: X::__construct(): Implicitly marking parameter $y as nullable is deprecated ...
```

This covers compile-time deprecations, which fire as soon as the class is autoloaded, runtime deprecations, and
**third-party vendor code** too. The kit is strict about deprecations for that reason. It also lints the packages you
added on top of Magento, and it can patch abandoned ones (`bin/vendor-patch.sh`).

## 3. Quick start

```bash
git clone https://github.com/robert-schmidt/magento2-upgrade-kit ~/upgrade-kit
cd /var/www/html                               # your Magento root: has app/, bin/magento, composer.json
export CUSTOM_PATHS="app/code app/design"      # plus any other dirs with your PHP (see §4)

~/upgrade-kit/steps/00-report.sh               # read-only: what's broken, how much, where
~/upgrade-kit/steps/10-php-safe-fixes.sh       # R1 code changes (review, commit, release)
~/upgrade-kit/steps/20-to-2.4.8.sh             # R2
~/upgrade-kit/steps/30-to-2.4.9.sh             # R3
```

Every `setup:upgrade` and the MySQL server upgrade run inside the database gate (§7).

**Requirements on the machine that runs it:**
- bash and PHP ≥ 8.1 at any version (it only runs the tools). git is optional: inside a container whose
  `/var/www/html` is a volume rather than a checkout, the clean-tree gate is skipped with a warning and you review the
  diff on the host. Without git, `core-forks.php`, `preferences.php` and `vendor-patch.sh` use `diff`/`diff3` from
  diffutils (present on Debian/Ubuntu and macOS); with neither, they stop with one message.
- composer ≥ 2.9.3 (steps 20 and 30 refuse an older one before they change anything; Adobe lists 2.10), with
  `auth.json` for repo.magento.com and any private repos you use. `COMPOSER_BIN` selects another composer.
- PHP binaries for the versions you lint with. `bin/lint.sh` looks for `PHP_BIN_85`-style variables, then `php8.5`
  on `PATH` (the ondrej packages install `/usr/bin/php8.5` next to `php8.3`), then `PHP_BIN`, and only then falls back
  to docker `php:8.x-cli` images. With none of them it exits 3.
- For the database gate only: PHP with `pdo_mysql` and a connection to the database.

The kit doesn't need to live inside your project, and the steps don't need a running Magento or a database.

## 4. Configuration

The defaults are in `kit.env`. Override them with environment variables, or put your values in a file and set
`KIT_ENV_FILE=/path/to/file`. Values already in the environment, including a per-call `VAR=x script` prefix, win over
the file: the file only fills in variables that are unset (dotenv semantics). A line such as `PATH=/opt/php/bin:$PATH`
in the file therefore has no effect; use `PHP_BIN_8x` and `COMPOSER_BIN` instead.

| Variable | Default | Meaning |
|---|---|---|
| `MAGENTO_ROOT` | `$PWD` | Directory with `app/`, `bin/magento` and the root `composer.json` |
| `CUSTOM_PATHS` | `app/code app/design` | **Your** code, relative to `MAGENTO_ROOT`. Add extra `lib/<Vendor>` dirs, forked-vendor dirs, custom `setup/src/<Vendor>`, and `vendor/<you>` for your own composer packages. Symlinks are followed, so composer path-repository links count. It also decides which tables are yours (§7) and which dropped packages `composer-sync.php` may remove. |
| `INFRA_PATHS` | `Dockerfile docker .docker pipelines .github .gitlab-ci.yml bitbucket-pipelines.yml azure-pipelines.yml bin docker-compose.yml docker-compose.override.yml docker-compose.dev.yml` | Build, CI and start files that mention the PHP version or generate `env.php`, relative to the git root. `infra.php` also picks up `Dockerfile*`, `docker-compose*.y*ml` and `compose.y*ml` at the repo root. |
| `REPO_ROOT` | `git rev-parse --show-toplevel`, else the parent of `MAGENTO_ROOT` | Git root, if it isn't the Magento root |
| `M248_VERSION` / `M249_VERSION` | `2.4.8-p5` / `2.4.9` | Target tags. A step also starts from an earlier patch level of its own target release (2.4.9 → 2.4.9-p1): set the newer tag and run the step again |
| `PHP_BIN_83`, `PHP_BIN_84`, `PHP_BIN_85` | (unset) | PHP binary that `lint.sh` uses for that version |
| `PHP_BIN` | (unset) | Lint with this binary instead of docker. It must be the version you are linting for. |
| `COMPOSER_BIN`, `COMPOSER_FLAGS` | `composer`, (none) | Composer command (also used by `bin/tools.sh`), plus extra flags for `composer update` |
| `REPORT_DIR`, `TOOLS_DIR` | `<kit>/reports`, `<kit>/.tools` | Where reports and the isolated tool installs go |
| `MAGENTO_ENV_PHP` | `$MAGENTO_ROOT/app/etc/env.php` | The `env.php` that `infra.php` checks and rewrites |
| `PATCH_DIR`, `LINT_PHP` | `patches/composer`, `8.5` | `vendor-patch.sh`: where patches go, and the PHP that lints the patched copy |

**Switches: what a step may change beyond its fixes.** Unset, each of these is only reported, with the manual action
next to it. Set, the step does it and prints one line per file; the diff is still yours to review before the commit.

| Variable | Step | Set, the step ... |
|---|---|---|
| `UPGRADE_COMMAND="<Vendor_Module> <command:name>"` | 10 | installs `templates/SetupUpgradeNoImport.php` into that module of yours under that command name and registers it in the module's `di.xml` (`bin/upgrade-command.php`; §6) |
| `DROP_APPLIED_PATCHES=1` | 20, 30 | takes a composer patch entry (package + description) that no longer applies **because it is already in the new code** (the whole patch applies in reverse, without fuzz, on the package as shipped) out of `extra.patches` with `composer config`, then runs `composer update` once more. The patch file stays, and each removed entry is appended to `reports/patches-dropped.txt`. A patch that does not apply for any other reason still stops the step. |
| `DELETE_ORPHANS=1` | 20, 30 | deletes the leftover core files `<step>-forks/orphans.txt` lists: PHP files in a directory that packages deploy into, in a namespace those packages use, that no installed package ships before or after the update, with core's copyright header, and that nothing of yours names (step 8). In a git checkout only a file git has as it is: an untracked or changed one is kept, one line each. Each deleted file is copied to `<step>-forks/deleted/` first and named in `<step>-forks/orphans-deleted.txt`, which a re-run only appends to. |
| `DROP_DEAD_PLUGINS=1` | 20, 30 | deletes a class of yours that uses a class the update removed, **cannot be built** on the new vendor (it extends or implements a removed class, or its constructor needs one; checked with the new vendor's autoloader, without the last build's generated/code, in a child process) **and** is named nowhere but in `<plugin type="...">`, together with those `<plugin>` elements (and the `<type>` around one when nothing else is in it). `<step>-missing-classes.txt` gets a `DROPPED` line for each, and keeps it on a re-run; every other plugin that uses a removed class gets a `KEPT` line with the reason. A `<plugin>` that cannot be written: `FAILED` line, nothing changed for that plugin, the step fails. The lines go to the console too. Anything else that uses a removed class stays listed as `GONE`. |

A project-only package required as `"*"` is always held at the major `composer.lock` has before the update
(`pin` lines of `composer-sync.php`, e.g. `"*"` → `"^4.29"`; a `0.0.z` version → `"^0.0.z"`): `update -W` would otherwise
move it to whatever major exists, and a class removed there stops `setup:di:compile`. A name the lock has only through
another package's `provide`/`replace` is held at the version provided. Packages from a `path` repository keep `"*"`,
and a package the target's Magento newly requires takes Magento's constraint (an `update` line).

The database tools read their own variables (`DB_*`, `UPGRADE_GUARD`, `GUARD_*`): see §7.

Example `KIT_ENV_FILE`:
```bash
MAGENTO_ROOT=/var/www/html
CUSTOM_PATHS="app/code app/design lib/Acme vendor/acme setup/src/Acme"
INFRA_PATHS="Dockerfile .docker deploy/pipelines docker-compose.yml"
PHP_BIN_85=/usr/bin/php8.5
```

## 5. Release plan and steps

### Step 00: report (read-only, run any time)
`steps/00-report.sh` writes `reports/00-*` and changes nothing. A missing PHP binary, a `bin/tools.sh` without network
or a PHPCompatibility failure leaves a gap in the report (with a `!!` line), not an aborted run.
- `00-lint-8.4.txt`, `00-lint-8.5.txt`: lint with PHP 8.4 and 8.5, for compile-time deprecations and fatals.
- `00-scan-php.txt`, `00-scan-m248.txt`, `00-scan-m249.txt`: pattern scans of `CUSTOM_PATHS` for PHP 8.4/8.5 runtime
  issues and the 2.4.8/2.4.9 breaking changes. Each finding is labelled `fatal`, `deprecated`, `behavior` or `review`,
  and `[autofix]` where the kit can fix it.
- `00-scan-infra.txt`: the m248/m249 rules on `app/etc/env.php` and `INFRA_PATHS` (env.php generators, start scripts,
  Dockerfiles). Report-only, never fixed.
- `00-phpcompat-summary.txt`, `00-phpcompat-full.txt`: PHPCompatibility 10 (`testVersion 8.4-8.5`) as a second opinion.
- `00-composer-<tag>.txt` and `00-infra.txt`: dry runs of the `composer.json` changes for both targets and of the
  infra changes for 8.5 / 2.4.9.

### Step 10: R1, PHP-syntax release (on 2.4.7 / PHP 8.3)
`steps/10-php-safe-fixes.sh` applies only rewrites whose output **also runs on 8.3**:

| Fix | Tool |
|---|---|
| `Type $x = null` → `?Type $x = null` (the biggest group, often hundreds) | Rector `ExplicitNullableParamTypeRector` |
| `fgetcsv/fputcsv/str_getcsv(...)` → `..., escape: '\\'` | Rector `AddEscapeArgumentRector` |
| `(integer)(boolean)(double)(binary)` casts → `(int)(bool)(float)(string)` | `rules/php.php` |
| standalone `curl_close()`, `curl_share_close()`, `finfo_close()`, `imagedestroy()`, `xml_parser_free()` removed; as the brace-less body of `if`/`else`/a loop they become `;`. An argument with a call or assignment, or a call inside an expression, stays for review. | `rules/php.php` |
| `$r->setAccessible(...)` removed only where `$r` is provably PHP's own `ReflectionProperty`/`ReflectionMethod`: assigned by `new \ReflectionProperty(...)` (or `Method`), or by `->getProperty(...)`/`->getMethod(...)` of a proven `ReflectionClass`, in the statement right before; or the first statement in a `foreach` over `->getProperties()`/`->getMethods()` of a proven `ReflectionClass`, directly or through a local list that is written once from it and used nowhere else. A proven `ReflectionClass` is `(new \ReflectionClass(...))` (or `ReflectionObject`, `ReflectionEnum`), or a local whose only write in the function is `$c = new \ReflectionClass(...);` and that is otherwise only used as `$c->`. A class name without the leading `\` counts only with `use ReflectionClass;` (in a namespace it can be a class of yours). Everything else stays for review: parameters, `$this->prop->setAccessible()`, any other getter (a project class can have its own `getProperty()`); on Magento DataObjects `setAccessible()` is a magic setter. | `rules/php.php` |
| `utf8_encode/decode(x)` → `mb_convert_encoding(x, ...)` (exact equivalent, only with one plain argument), `socket_set_timeout` → `stream_set_timeout`, `mysqli_execute` → `mysqli_stmt_execute`. Skipped where the file imports (`use function`) or declares a function of the old or new name. | `rules/php.php` |
| literal `$a[null]` → `$a['']` (what PHP did anyway) only where `$a` is a by-value `array` parameter used only as `$a[...]` before the match (anywhere in the function when the match can be in a loop; no `extract()`, `eval`, `include` or `$$`), or `$this->p`/`self::$p` where the class itself declares `p` as `array`. `array_key_exists(null, ...)` → `''`. Other hits stay reported: an `ArrayAccess` object receives the `null` unchanged (`ArrayObject[null] = $x` appends). | `rules/php.php` |
| console commands: `execute(...)` → `execute(...): int`; `isEnabled()` → `isEnabled(): bool` only in a class that extends Symfony's `Command` directly (FQCN or `use` import) and whose body ends in a top-level `return`, every return being `true`/`false` or `!`/`(bool)` of one operand. Valid on Symfony 6.4, required on 7.4. Other `isEnabled()` stay `fatal` rows or are listed by `m249.symfony.isEnabled-indirect`: a non-bool return under `: bool` would be a TypeError on every `bin/magento` run on 8.3. | `rules/m249.php` |
| "optional parameter before required" left by the nullable fix, and a bare `return;` inside `execute(...): int` → `return 1;` (in any other typed function it is printed as `manual:`). Each edit is kept only when the file still lints with the running PHP; else it is put back and printed as `manual:` | `bin/lint-fix.php` (driven by lint output) |

Fix rules see only PHP code (§6, `scan.php`), and a fix that cannot prove its match safe leaves it alone. So whatever an
`[autofix]` rule still lists in `10-php-rules.txt` or `10-symfony.txt` after this step is exactly what it refused, and
is manual work.

With `UPGRADE_COMMAND` set (§4) the step first installs the command that runs core's `setup:upgrade` without its
`app:config:import` step. It belongs in this release: the class works on 2.4.7, and R1 is the deploy where nothing in
the database is pending, so the first production run of the new command changes nothing.

It then lints again on 8.5 and on 8.3. **`10-lint-8.3-after.txt` must be empty.** That proves the release still runs
on your current PHP. After writing every report the step exits non-zero if that file is not empty, if lint with PHP
8.3 could not run, or if Rector failed (`10-rector.log`).

### Step 20: R2, 2.4.8 + PHP 8.4
`steps/20-to-2.4.8.sh`. Preconditions: R1 is released, `composer.json` requires 2.4.7 or 2.4.7-pN, `composer install`
has been run on that lock (`vendor/composer/installed.json` must show the same version), the git tree is clean, and
composer is ≥ 2.9.3. The database server stays as it is: the move to 8.4 is its own window (§8). The step then:
1. Snapshots `vendor/` → `vendor_orig/`, which is added to `.git/info/exclude` so it never gets committed. Inside it:
   `.kit-base-composer.json` and `.kit-base-composer.lock` (the pre-upgrade files, a way back without git),
   `.kit-forks-pre/` (`core-forks.php --snapshot` of your edited magento2-base files, taken before composer overwrites
   them) and `.kit-base` (the base version, written last). A snapshot of the same base is never replaced; delete
   `vendor_orig/` to take a new one.
2. `bin/composer-sync.php` → `composer.json` for 2.4.8-pN / `~8.4.0` (`20-composer-sync.txt`).
3. `composer show -a <metapackage> <tag>`: "not found" means the tag doesn't exist yet, or your repo.magento.com keys
   don't include that edition (keys without an Adobe Commerce entitlement get "not found" for
   `magento/product-enterprise-edition`). Log: `reports/composer-show-<tag>.log`.
4. `composer update -W --ignore-platform-req='ext-*'`. Any composer failure stops the step
   (`reports/composer-update-<tag>.log`); a target that did not resolve prints `composer why-not`.
   Patch URLs in that log and on screen are masked (no `user:pw@`, no query).
   cweagans/composer-patches 1.x patches (`extra.patches`) that no longer apply are all named in one run, each with a
   verdict, and the step stops. Each is judged on its package as shipped: `patch` leaves the hunks that did apply in
   `vendor/`, so the step first reinstalls that package without plugins (nothing patched; the next `composer update`
   patches it again). "Already in the new code": the whole patch applies in reverse there, without fuzz; delete the
   entry (with `DROP_APPLIED_PATCHES=1` the step does it and updates once more). "Does not apply": rebase it. The step
   also stops for patches of a package the new lock no longer has (removed, replaced or provided by another package:
   nothing applies them, and composer says nothing) and for a patched file `vendor/<package>` now has at two strip
   levels with different content (a new file the new version ships, written by `patch` to a stray `b/` copy). Fix `composer.json` and run the
   step again. Afterwards, project packages whose locked major version
   changed are listed as a WARN and in `reports/composer-major-<tag>.txt`: pin them and re-run (`"*"` requirements
   never get there: step 2 holds them at their locked major).
5. `bin/config-php.php` makes `app/etc/config.php` complete (§6).
6. `bin/infra.php` moves Dockerfile, CI and scripts from `php8.3` to `php8.4` and unpins old composer versions
   (`20-infra.txt`). It never changes the MySQL server.
7. Rector's `php84` set (`20-rector.log`), the `rules/php.php` fixes again, and the Monolog 3 autofixes. Each of the
   first three is a compile error on Monolog 3: the class cannot load, and when a logger is built at start, neither
   can `bin/magento`.
   - `write(array $record)` → `write(\Monolog\LogRecord $record)` in classes that extend, by FQCN or `use` import, a
     Monolog `*Handler` that has `write()` or one of Magento's `Logger\Handler\{Base,Debug,Exception,Syslog,System}`.
     A handler that extends your own base handler is not changed; it is listed by `m248.monolog.array-record-param`
     when its parameter is `$record`, otherwise `setup:di:compile` shows it.
   - an untyped `$level`, `$bubble` or `$processors` redeclared in a handler → `\Monolog\Level $level = \Monolog\Level::X`
     (from `Logger::X` or the number; below 100 becomes `Debug`), `bool $bubble`, `array $processors`. Other defaults
     and `$formatter` stay listed (`m248.monolog.typed-property`).
   - `__invoke(array $record)` of a class that implements Monolog's `ProcessorInterface` → `\Monolog\LogRecord`, also
     as return type (`m248.monolog.processor-invoke`).
   - `array $record` in a `before|around|after` plugin on `write`/`handle`/`isHandling` whose subject type names a
     `Handler` or `Logger` (`m248.monolog.plugin-record-param`).
   - inside a function that declares `LogRecord $record`: a key of your own (`$record['my_flag']`, read or written) →
     `$record->extra['my_flag']`; a plain statement `$record['channel'] = x;` (also `message`, `context`, `datetime`)
     → `$record = $record->with(channel: x);`, `$record['context']['k'] = x;` → `with(context: ['k' => x] + $record->context)`,
     `$record['message'] .= x;` → `with(message: $record->message . (x))`. A write to `level`, a value that contains
     `;`, or an assignment inside an expression stays listed as fatal (`m248.monolog.record-write`).
8. `bin/core-forks.php` 3-way merges your copies of core files onto the new vendor versions (`20-forks/`). It also
   lists leftovers (`ORPHAN`, paths in `20-forks/orphans.txt`): PHP files in a directory that packages deploy into
   (`setup/src`, ...), in the namespace those packages use there, that no installed package ships, before or after the
   update. A repository that commits `setup/src` keeps such files from Magento versions long gone (the Web Setup
   Wizard classes, for one). Nothing loads them on PHP 8.3; on 8.4 one implicit-nullable signature in such a file
   stops `setup:di:compile`. Only a file with Magento's or Adobe's copyright header that nothing of yours names is
   listed: not under `CUSTOM_PATHS` or a `composer.json` `files`/`classmap` entry, its class (or its `Factory`/`Proxy`)
   not written in `CUSTOM_PATHS` or `app/etc`, and its short name not in another file there that stays or in a deployed
   file you edited. Each other one gets a `KEPT` row with the reason. Review the list, then delete the files
   (`DELETE_ORPHANS=1`: the step deletes them).
9. `bin/preferences.php` lists every core class your `di.xml` files override (`<preference>`) or intercept
   (`<plugin>`) whose upstream file changed, and flags changed constructors, changed signatures of methods you
   override, and plugin targets that no longer exist (`20-preferences/`).
10. `bin/missing-classes.php` lists every class your code refers to that the update took away
    (`20-missing-classes.txt`): a core class Magento removed, or a class of a library that moved a major version.
    `setup:di:compile` stops at the first of them and names one per run; this is the whole list before you start.
    A class the step deleted (`DELETE_ORPHANS`, `DROP_DEAD_PLUGINS`) still counts as one the old tree had, and a stale
    `generated/code` does not hide a removed class's `Factory` or `Proxy`.
    With `DROP_DEAD_PLUGINS=1` a plugin class of yours that cannot be built without one of them, and is nothing but a
    plugin, is removed with its `<plugin>` declaration (`DROPPED` lines; `KEPT` lines say why another one stays):
    typically a third-party module's plugin on a core module that no longer exists.
11. Lint on 8.4 of your code **and** of the packages you added on top of Magento, plus `lint-fix.php` (it also
    repairs implicit-nullable signatures in leftover files under `setup/` that no package ships).

First empty the cache without Magento: `php bin/cache-drop.php <root> && rm -rf generated/code generated/metadata`. The
config cache still holds the old version's DI configuration, and in developer mode `bin/magento` then stops with
`Cannot instantiate interface ...` on every command, `cache:flush` included.

Then run `bin/magento setup:di:compile` in a PHP 8.4 container with the new vendor. Signature mismatches against the new
core show up there. Next, run `setup:upgrade --keep-generated` against a copy of production, on the MySQL version
production will have at this release, inside the database gate (§7). Commit `app/etc/config.php` complete before the
image is built.

**Re-running steps 20 and 30.** If `composer.json` already requires the target and `vendor_orig/.kit-base` names a base
of the right line (2.4.7-x for step 20, 2.4.8-x for step 30), the step resumes: the clean-tree check and composer-sync
are skipped, and `composer update` and everything after it run again. After a failed update: fix `composer.json`,
re-run. To start over instead:

```bash
cp vendor_orig/.kit-base-composer.json composer.json && cp vendor_orig/.kit-base-composer.lock composer.lock && composer install
```

**Security advisories.** composer ≥ 2.9 refuses package versions with security advisories during `update` by default.
On such a failure the step lists package → advisory IDs and prints the narrowest `composer.json` entry:
`config.policy.advisories.ignore-id` with `"on-audit": false` on composer 2.10+, or `config.audit.ignore` with
`"apply": "block"` on 2.9.x and in projects that already have `config.audit` keys (once `config.policy.advisories` is
set, composer 2.10+ ignores every `config.audit` advisory key). `composer audit` still reports them. For one run only,
`COMPOSER_FLAGS=--no-blocking` (2.10+) or `COMPOSER_FLAGS=--no-security-blocking` (2.9.x) turns off all blocking.

A Rector failure does not abort steps 10, 20 or 30: the remaining reports are written and the step exits 1 at the end
with the list of what failed.

### Step 30: R3, 2.4.9 + PHP 8.5
`steps/30-to-2.4.9.sh` has the same shape as step 20 (it accepts 2.4.8 or 2.4.8-pN), targets 2.4.9 / `~8.5.0`, and adds:
- **PDO MySQL attribute integers in `env.php`.** PHP 8.5 renumbered the pdo_mysql attributes above 1003. On PHP
  8.3/8.4, `SSL_CA=1009` and `SSL_VERIFY_SERVER_CERT=1014`. On 8.5 they are `1008` and `1013`, and `1014` is
  `LOCAL_INFILE_DIRECTORY`. Magento's setup writes the raw integers, so integer keys in `driver_options` written on
  8.3/8.4 are wrong on 8.5. `infra.php` rewrites integer keys (1000-1015) and `PDO::MYSQL_ATTR_*` names in
  `driver_options`, in `env.php` and in any script that generates it, to

  ```php
  (class_exists(\Pdo\Mysql::class, false) ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA)
  ```

  which has the right value on 8.3, 8.4 and 8.5, raises no 8.5 deprecation, and contains no quotes or `$`, so it passes
  unchanged through bash heredocs, quoted strings, `echo` and `printf`. A plain `\Pdo\Mysql::ATTR_*` constant would be
  fatal on 8.3. Any `bin/magento` command that rewrites `env.php` (`setup:upgrade`, `config:set --lock-env`,
  `setup:config:set`) writes integers again, for the PHP it runs on: re-run `infra.php` after a PHP switch (leftover
  integers get a WARN). The numbering was verified by building `pdo_mysql` in the official `php:8.3/8.4/8.5-cli`
  images.
- **Cache backend.** A class-name backend (`Magento\Framework\Cache\Backend\Redis`, `Cm_Cache_Backend_Redis`) becomes
  `'redis'` only when every `server` in the file is a bare host name or IP. Otherwise (`tls://`, a socket, a variable)
  it is left as is with a WARN and three ways out:
  1. Adobe quality patch AC-17867, which restores the legacy class-name path (also in the 2.4.10 line), keeping the
     class name;
  2. a TLS-aware preference for `Magento\Framework\Cache\Frontend\Adapter\SymfonyAdapterProvider` (public
     `createAdapter()`/`createTagAdapter()`, `rediss://` DSN), then backend `'redis'`;
  3. a non-TLS endpoint inside a private network, then backend `'redis'` with a bare host.

  Trap: the 2.4.9 GA data patch `Magento\Backend\Setup\Patch\Data\MigrateRedisBackendConfig` rewrites the Redis class
  name to `'redis'` (and the Valkey one to `'valkey'`) in `env.php` at the first 2.4.9 `setup:upgrade`. AC-17867
  deletes that patch, so apply it before that run. On 2.4.8 the alias `'redis'` silently becomes a file cache, so it
  must not reach a 2.4.8 runtime; step 20's `infra.php` warns if it finds one.
- **opcache.** There is no `php8.5-opcache` package, because opcache is built in from 8.5 on, and
  `zend_extension=opcache.so` now warns. The package is removed only from whitespace-separated lists (`apt-get` lines,
  shell variables, whole continuation lines); a YAML flow list or a `key: php8.5-opcache` gets a WARN instead.
  `zend_extension=opcache` is commented out in `.ini` files and gets a WARN elsewhere.
- Rector's `php85` set. `__sleep`/`__wakeup` → `__serialize` is deliberately skipped: a child class defining
  `__serialize` silently disables the `__sleep` of a parent such as `AbstractModel`.

Then, in a PHP 8.5 container: `bin/magento setup:di:compile`, and `setup:upgrade --keep-generated` inside the database
gate. Before deploying, every WARN about a 2.4.9 cache backend in `30-infra.txt` needs a decision.

## 6. Tools reference

All of these work on their own, not just from the steps.

| Tool | What it does |
|---|---|
| `bin/scan.php [--fix] [--only=ids] [--json=f] rules.php[,more.php] <paths>` | PCRE rule engine. Report-only rules match the file with its comments blanked. Rules with a `fix` see only PHP code: comments, strings (with their interpolations), heredoc/nowdoc and inline HTML/JS are masked, for `--fix` and for the report alike, so an `[autofix]` row left after `--fix` is a match the fix refused. A fix is applied again until the file stops changing (at most 5 passes). A rule can apply only to files that match a `when` guard. `Test/`, `tests/`, `.git` and `node_modules` are skipped below the given path. Exit 1 while findings remain. |
| `bin/lint.sh <8.3\|8.4\|8.5> [out]` | `php -l` using that exact PHP version: parallel, one process per file, output reduced to deprecations and fatals. Symlinks under `CUSTOM_PATHS` are followed; the docker fallback mounts the project read-only at the same path, plus link targets outside it. Exit 1 when none of `CUSTOM_PATHS` exists, 3 when there is no PHP of that version and no docker. |
| `bin/lint-fix.php <lint.txt> <root>` | Fixes what lint points at exactly: optional-before-required params (8.3/8.4 report the line where the signature starts, 8.5 the parameter's line; both are handled), and bare returns in `execute(): int`. Implicit nullable parameters (`Type $x = null` → `?Type $x = null`, a deprecation on 8.4 that stops `setup:di:compile`), outside `vendor/` only: the parameter of that exact name, never an intersection or DNF type or a union wrapped over lines (`manual:`). After each edit the file is linted with the running PHP: a parse or fatal error, or the same message again, puts the file back as it was (`manual:`, not counted as a fix); what that lint shows is fixed in the same run (`?Type $x = null` before a required parameter becomes `?Type $x`) Exit 1 when it prints a `manual:` or `missing:` line: steps 20/30 fail on it, step 10 warns |
| `bin/composer-sync.php <composer.json> <tag> <php> [--dry-run]` | Updates the root `composer.json` (see below) |
| `bin/config-php.php <root> [--dry-run]` | Completes and prunes the module list in `app/etc/config.php` (see below) |
| `bin/infra.php <repo> <8.4\|8.5> <2.4.8\|2.4.9> [--dry-run]` | Rewrites PHP version references in build, CI and start files, plus `env.php` (see below) |
| `bin/core-forks.php --snapshot <root> <dir>` (before `composer update`), `bin/core-forks.php <root> <out> [--pre=<dir>]` (after) | 3-way merge of core-file customizations onto the new vendor (see below) |
| `CUSTOM_PATHS=... bin/preferences.php <root> <out>` | Preferences and plugins on core classes vs the new vendor (see below). Needs `vendor_orig/`. |
| `bin/upgrade-command.php <root> <Vendor_Module> <command:name>` | Writes `templates/SetupUpgradeNoImport.php` into `app/code/<Vendor>/<Module>/Console/Command/` with that namespace and command name, and adds it to the module's `etc/di.xml`: one `<item>` in an existing `CommandListInterface` type (a second `<type>` of the same name in one file would replace the first), a new block otherwise. When the result would not have the item inside the one `CommandListInterface` `commands` array of the file (an opening tag it does not recognise, a self-closing array), it writes nothing to `di.xml`, prints the line to add by hand and exits 1. A class that differs from the template (an older kit) is written again. Running it again changes nothing. |
| `CUSTOM_PATHS=... bin/missing-classes.php <root> [out-file]` | Classes your PHP, templates and `etc/*.xml` refer to that resolved with `vendor_orig/` and do not with the new `vendor/`: what `setup:di:compile` reports one at a time, as one list (`GONE <class> <- <file>:<line>`). Any library, not only Magento: a package that moved a major version shows up here too. Generated types (`Factory`, `Proxy`, `Interceptor`, `ExtensionInterface`, ...) count as present when their base class is. Read-only unless `DROP_DEAD_PLUGINS=1` (see Switches). |
| `bin/db-snapshot.php snap\|diff\|selftest` | Read-only fingerprint of the database and a diff of two (§7) |
| `bin/guarded-upgrade.php <root> -- <command>` | Guard around `setup:upgrade` in a container start script (§7) |
| `bin/cache-drop.php <root>` | Empties the cache without starting Magento: removes `var/cache` and `var/page_cache`, sends `FLUSHDB` to the database of every Redis/Valkey cache frontend in `env.php`; a database the sessions use as well loses its cache keys (`zc:*`) only. No PHP extension needed. A two-level cache (`remote_backend_options`) is not followed. |
| `templates/SetupUpgradeNoImport.php` | A console command for your module: core `setup:upgrade` without its last step, `app:config:import`, with every option it was given, also those before its name (§7, "The import at the end of setup:upgrade") |
| `bin/vendor-patch.sh <vendor/pkg>...` | Builds a composer-patches patch with the PHP 8.4/8.5 fixes for a vendor package you can't upgrade |
| `bin/tools.sh [uph]` | Installs Rector 2.6 and PHPCompatibility 10 into `.tools/` with `COMPOSER_BIN`. With `uph`, also installs convenient/upgrade-patch-helper. |
| `sql/preflight-mysql84.sql` | Read-only DB checks before 2.4.8 and MySQL 8.4 (§8) |

**How `composer-sync.php` works.** Many projects' root `composer.json` isn't the slim project template but a copy of
the **magento/magento2 git-root** `composer.json`. That copy carries dozens of pinned laminas, symfony and monolog
packages, and `composer require-commerce` alone won't touch them.

The script diffs the git-root `composer.json` of your current tag against the target tag. Those are shipped in `data/`,
or fetched from GitHub (30 s timeout) into `TOOLS_DIR`, never into the kit's own directory (which may be committed
in your project). Then, for every package in the `require` and `require-dev` sections the file has:
- In both tags: it takes the target's constraint, and tells you when that overrides one of your own pins.
- Only in the base tag (Adobe dropped it, e.g. `laminas-mail`, `laminas-mime`): it removes the package only when your
  code provably doesn't use it. Every `.php`, `.phtml` and `.xml` file under `CUSTOM_PATHS` (symlinked module
  directories followed) is searched for the namespaces the installed package declares (Laminas ones also under their
  old `Zend\` names): fully qualified names, `use` imports with aliases and group uses, imports of a parent namespace,
  `namespace` declarations, and escaped names in strings or XML. A hit keeps the package with a `keep` line and example
  files; when vendor/ can't tell (package not installed, no namespace, unreadable paths) it is kept with a `WARN`.
  `composer why-not` then decides.
- New in the target: it adds the package. One you already require takes the target's constraint, with an `update` line.
- Only yours: it keeps the package and lists it for you to check.

If your `composer.json` is the slim project template, which it detects from how many git-root pins it carries, it only
updates entries you already have. The metapackage brings in the rest.

It also sets `php`, the metapackage version and `config.platform.php`, so the lock resolves for the target PHP whatever
PHP runs composer. It sets `version` to the target tag only if the file has one and it names the base release (e.g.
`2.4.7-p3` or `2.4.7` for a 2.4.7-p10 base, with a `set` line); a project's own version is kept, with a `keep` line.
Finally it applies `data/overrides-<tag>.json` (or the one of the nearest lower patch of the same release, e.g.
`overrides-2.4.9.json` for 2.4.9-p1): known constraint bumps for common third-party packages that block the target,
applied only when you actually require them, and never to lower a constraint that already names a version at or above
the override (`keep` line). For example, `dompdf/dompdf ^2` can't install on PHP 8.5, and `^3.1` can.

Everything else in the file is written back as it was: key order is kept, empty objects stay `{}`, a missing
`require-dev` is not created, and a changed section is sorted only with `config.sort-packages`. At or past the target
it prints "nothing to do", so running it twice is harmless. It warns about vcs/git repositories that no locked package
comes from (each one costs a round trip per `composer update`), naming them only by position: nothing from
`repositories` is ever printed, and credentials in patch URLs are masked.

**How `config-php.php` works.** It finds modules by walking every `registration.php` under `vendor/`, `app/`, `lib/`
and `setup/` (any depth, test fixtures skipped) plus those in the root `composer.json` `autoload.files`. Every **new**
module is written explicitly: `1`, or `0` when a module it depends on is disabled. "Depends on" is the `<sequence>` in
its `module.xml` and the modules its `composer.json` requires, the rule Magento's own `module:enable` applies. A module
without a `<sequence>` can still carry a plugin that needs a class of a required module: 2.4.8 Commerce adds
`Magento_WebapiRestGws`, which requires `Magento_AdminGws`; enabled next to a disabled `Magento_AdminGws`, the CLI, the
compile and `setup:upgrade` all pass and every REST request ends in `Cannot instantiate interface`. After the step,
send one request to each web entry point you serve (storefront, REST, GraphQL, admin) before you call it done.
`setup:upgrade --keep-generated` does not create tables for modules that are new at upgrade time
(magento/magento2#41867), and on multi-instance deployments only the instance that ran `setup:upgrade` would have them
enabled, so `config.php` has to be complete before the image is built. A module is removed only when it was registered
in `vendor_orig/` and is gone now (e.g. `Magento_Elasticsearch7`); without `vendor_orig/` nothing is removed. Disabled
modules that ship `etc/db_schema_whitelist.json` get a `WARN`: declarative schema drops their whitelisted tables and
columns. Output lines: `remove`, `keep`, `add X => 1 (new)`, `add X => 0 (depends on disabled Y)`, `WARN`,
`config.php unchanged`.

**How `infra.php` works.** It rewrites, in `INFRA_PATHS` and `env.php`: `php8.x` names and paths (`php-fpm8.x`,
`phpize8.x`, `php-config8.x`, `libphp8.x.so`, `/etc/php/8.x`), Alpine `php8x` names, `phpenmod`/`phpquery -v 8.x`,
`pecl -d php_suffix=8.x`, `php-version:`/`PHP_VERSION`/`ENV PHP_VERSION`, `FROM php:8.x`, `image: php:8.x`,
`COPY --from=php:8.x`, the extension directory `no-debug-non-zts-<API>`, and composer pins (`--version=2.x.y`,
`composer:2.x`, `self-update 2.x.y`) to the latest 2.x. Extension-less files (crontab, `bin/start`) and templates
(`*.tpl`, `*.tmpl`, `*.j2`, `*.template`, `*.cron`, `*.cnf`) are included. A file counts as `env.php` or an `env.php`
generator by its name, or when it contains `'driver_options' =>`, `'initStatements' =>` or `'backend_options' =>`,
so a `docker-entrypoint.sh` that writes `env.php` gets the PDO and cache rewrites and the checks too. It is idempotent.

What needs a decision is printed as `WARN` or `REPORT` and never applied: MySQL 8.0 server images and
`--default-authentication-plugin` (§8), `SET NAMES utf8` in `initStatements`, `restrict_fk_on_non_standard_key`
outside a `/*!80400 */` comment (§8), unpinned `pecl install X` and `git clone` builds without `--branch` that feed
`phpize` (unpinned `ds` installs ds 2.0, which removed `Vector`, `Deque`, `Stack`, `Queue` and `PriorityQueue`: pin
`ds-1.8.0`), older PHP versions it does not rewrite (`php:8.3.12-cli`, `php@8.3`), and cache backends (§5, step 30).
Unreadable directories are skipped and listed. The output ends with `files changed: N`, `WARN/REPORT items: K` and the
list of what is not automated.

**How `core-forks.php` works.** It finds two kinds of hidden core customization and merges them with
`git merge-file --diff3`, or `diff3 -m` and `diff -u` where git is not installed:
1. **Classmap forks.** `"exclude-from-classmap": ["vendor/magento/framework/.../File.php"]` together with your
   replacement class in `"classmap"`. Entries can be files, directories or patterns (`*` within one path segment, `**`
   across segments); each excluded vendor file is paired with the classmap class of the same name. After an upgrade
   your old copy silently replaces the new core file.
2. **Edited files deployed from `magento/magento2-base`**, such as `setup/src/...`, `pub/errors/...`, `bin/magento` or
   `app/bootstrap.php`. With `magento-force: override`, `composer update` re-deploys vendor's copy over your edit before
   any report runs. Your copy is therefore taken from the `--snapshot` made before the update (required when
   `MAGENTO_ROOT` is not a git checkout; steps 20/30 take it into `vendor_orig/.kit-forks-pre/`), else from
   `git show HEAD:`, else from the working file. In the last case edits composer overwrote are invisible, and the
   summary starts with a `WARN`. An existing snapshot is never overwritten ("snapshot kept"); delete it to take a new
   one.

For each file it writes `*.upstream.diff` and a `*.merged` candidate with conflict markers to `reports/<step>-forks/`,
plus `SUMMARY.txt`:

| Row | Meaning |
|---|---|
| `MERGE` / `CONFL` | upstream changed; merged cleanly / with conflicts. A binary file (image) you and upstream both changed is `CONFL ... binary`, and its `.merged` is your copy. |
| `KEEP` | yours differs, upstream unchanged |
| `OK` | classmap fork, upstream unchanged |
| `GONE` | removed upstream: the fork is dead code or must be re-homed |
| `SKIP` | no 3-way merge possible (e.g. `vendor_orig/` is not the magento2-base the snapshot was taken against) |
| `ERROR` | the merge tool failed |
| `????` | excluded from the classmap, but no replacement class found |

A row ending in `- composer overwrote it: restore <name>.merged` means the deployed file is now the new vendor copy:
copy the `.merged` file over it after review. The hint disappears once you have, so the run / fix / re-run loop is
safe. Nothing in the project is modified.

**How `preferences.php` works.** It needs `vendor_orig/` and no autoloader (classes are located via composer's autoload
maps, signatures read with the tokenizer). A preference type is checked against the `for` class **and** against what
it is built on: the first vendor class up its `extends` chain (through your own parent classes, `use ... as` imports
resolved; often a concrete class when `for` is an interface) plus the vendor interfaces it implements. Inherited methods
count, so a method moved to a parent class is not `GONE`. Rows in `<out>/SUMMARY.txt`: `CTOR` (constructor changed and
your preference has its own), `SIG` (overridden or hooked method changed), `GONE` (method or class removed, also
`GONE <Parent>: class removed upstream <- <Type> (<di.xml>) extends/implements it`), `FILE` (with the upstream diff per
class), `OK`, `SKIP`.

**How `vendor-patch.sh` works.** For abandoned third-party packages (an old cloud SDK nobody releases for PHP 8.4+, say)
it runs the safe fixes on a copy, lints the result with `LINT_PHP` (default 8.5), and writes
`patches/composer/<vendor>-<package>-php8x.patch` (with `git diff`, or `diff -ruN` without git; both apply with `-p1`).
It also prints the `extra.patches` entry for [cweagans/composer-patches](https://github.com/cweagans/composer-patches).

**Optional deeper check.** `bin/tools.sh uph` installs the maintained
[upgrade-patch-helper fork](https://github.com/convenient/convenient-magento2-upgrade-patch-helper). Steps 20 and 30
write `vendor-<ver>.patch` and print the `analyse` command. It reports preferences, plugins, and template, layout and
knockout overrides whose core counterpart changed. It needs an instance with a database.

## 7. Database gate

Two tools for the database side of every `setup:upgrade` and of the MySQL server upgrade. They tell you, before and
after, whether your tables survived. Neither takes a backup, and neither can undo a change: the backup or the PITR
restore point is yours. They need PHP with `pdo_mysql` and the Magento root with `vendor/` installed (vendor's
`db_schema.xml` files decide what is core); nothing else from the kit.

### db-snapshot.php

```bash
cd /var/www/html
php ~/upgrade-kit/bin/db-snapshot.php snap . /tmp/before.json --hash
bin/magento setup:upgrade --keep-generated                          # or the MySQL server upgrade
php ~/upgrade-kit/bin/db-snapshot.php snap . /tmp/after.json --hash
php ~/upgrade-kit/bin/db-snapshot.php diff /tmp/before.json /tmp/after.json   # must report FAIL 0
php ~/upgrade-kit/bin/db-snapshot.php selftest                      # no database needed
```

`snap` reads, in one READ ONLY consistent-snapshot transaction, every table's engine, row format, collation, comment,
`AUTO_INCREMENT`, columns (definition and charset kept apart), indexes, foreign keys, CHECK constraints and
partitioning, plus all triggers, routines, views and events. For your tables it also takes the exact row count and,
with `--hash`, a content hash per column.

**Which tables are yours** is derived, not listed:

| Class | Tables | Protected |
|---|---|---|
| `custom` | declared in an `etc/db_schema.xml` at any depth under `CUSTOM_PATHS` (default here `app/code`), also under `vendor/` or behind a path-repository symlink, and by no vendor module outside `CUSTOM_PATHS` | yes |
| `undeclared` | in the database but in no `db_schema.xml`: legacy install scripts, raw SQL | yes |
| `sequence` | `sequence_*` (order, invoice, ... increment ids) | yes |
| `core` | declared by a module in `vendor/`, plus Magento's own undeclared `flag` and `setup_module` | no, but your columns on a core table are tracked as yours: every column a `db_schema.xml` under `CUSTOM_PATHS` declares there (also one that only redefines a core column, such as a longer `varchar`) and every column no vendor `db_schema.xml` declares (added by a legacy install script) |
| `generated` | changelog, index and replica tables (`*_cl`, `*_replica`, `*_tmp`, `*_idx`, `*_index_store<N>`, ...), `cache`, `cache_tag`, `session`, `*_grid_flat` | no |

With no `db_schema.xml` under `CUSTOM_PATHS` it warns: every non-vendor table is then `undeclared`, still protected.
A `CUSTOM_PATHS` entry that does not exist is reported too (`WARN CUSTOM_PATHS entry not found`): a typo there turns
your tables into core tables, which are only listed.

**Diff levels:**

| Level | Meaning |
|---|---|
| `FAIL` | On a protected table: the table dropped; a column, index, foreign key, CHECK or the partitioning lost or changed (generated-column expressions included); engine or row format changed; the exact row count changed; the content hash of a column changed; `AUTO_INCREMENT` went down; rows or content that the first fingerprint compared and the second did not (see `--like`). A column of yours on a core table dropped or changed, or that core table dropped. A primary key replaced by another unique key. A trigger not named `trg_*`, a routine, a view or an event dropped or changed. |
| `WARN` | On a protected table: a charset/collation-only change, a comment change, a new column, index, foreign key or CHECK. A core table without columns of yours dropped, or a core table's `AUTO_INCREMENT` went down. |
| `INFO` | Changes on core and generated tables, an index or foreign key renamed with the same definition, row estimates, mview triggers (`trg_*`), added tables, routines, views and events. |

After the detail lines comes one `TABLE` line per protected table that changed, then the totals:

```
TABLE my_table (custom Acme/Foo): charset/collation only: table default utf8mb3_general_ci => utf8mb4_general_ci; columns a, b: utf8mb3/utf8mb3_general_ci => utf8mb4/utf8mb4_general_ci
TABLE my_log (custom Acme/Log): STRUCTURE: column is_active added
==== FAIL 0  WARN 4  INFO 12  (2 of your tables changed)
```

The `TABLE` line says `charset/collation only`, `STRUCTURE: ...`, `DATA: ...` or `DROPPED`, so you see exactly which of
your tables were rebuilt.

| Option | Meaning |
|---|---|
| `--hash` | One content hash per column, over each row's primary key and value; text is hashed as utf8mb4, so a charset conversion keeps the hash. `diff` compares only the columns both snapshots have: a column the release adds is a WARN, not a content change. A table without a primary key hashes the values alone, so a value moved to another row is not seen there. |
| `--hash-max-mb=512` | Tables above this size are not hashed (listed in the `snap` output). |
| `--rows-max-mb=N` | Tables above N MB get the `information_schema` row estimate instead of `COUNT(*)`; `diff` reports estimates as INFO and never fails on them. Default 0: count every table. |
| `--like=<first.json>` | For the second fingerprint: count and hash exactly the tables the first one counted and hashed, whatever their size is now. An upgrade rebuilds tables, so a table can cross `--rows-max-mb` or `--hash-max-mb` between the two; without `--like` the diff then FAILs with `not compared`, instead of reading as unchanged. |
| `--volatile=REGEX` (`diff`) | A delimited PCRE such as `'/^(my_queue\|my_log)$/'`: rows, content and `AUTO_INCREMENT` of those tables may change; their structure is still compared. |

**Connection.** `app/etc/env.php` of the given root (same host, TLS options and user as the application), or
`DB_HOST` (host or `host:port`), `DB_NAME`, `DB_USER`, `DB_PASSWORD`, and optionally `DB_SSL_CA` and `DB_TABLE_PREFIX`.
TCP only: a unix-socket host is not supported. Take both snapshots as the same user, because routine and view bodies
are only visible to some users. Integer keys in `env.php` `driver_options` carry the numbering of the PHP that wrote them
(§5, step 30): below PHP 8.5 they are read as 8.3/8.4 numbers; on PHP 8.5 a raw key above 1003 stops the run unless
`DB_PDO_NUMBERING=84` (written on 8.3/8.4) or `DB_PDO_NUMBERING=85` (written on 8.5) says which. Keys written as
constants need neither. Each mapped key is reported on stderr.

Run it against a restored copy (PITR or snapshot) of a big database, not a busy primary: the `COUNT(*)` and hash scans
keep one read view open, which holds back InnoDB purge on the whole server while they run, and every table read keeps a
shared metadata lock until the snapshot ends (DDL of another session on those tables waits that long). `--rows-max-mb`
and `--hash-max-mb` bound them. Options are written `--name=value`: an unknown or malformed option (`--rows-max-mb 20000`)
is a usage error, not a silent default.

Exit codes: `snap` 1 when the fingerprint could not be taken or written (no tables visible in the schema, `DB_HOST`
without `DB_NAME`, a full disk: the file is written whole or not at all); `diff` 1 when there is at least one FAIL; 2 on
a usage error or when a snapshot was written by another version of the script (format 3; take both again).

### guarded-upgrade.php

On many hosted setups the container start script is the only place where `setup:upgrade` runs. A start script that
fails is restarted, in a loop, on a half-migrated database, while the crons and queue consumers of the new image start
against it. `guarded-upgrade.php` goes in front of the upgrade command in that script; nothing else changes:

```bash
php /opt/upgrade-kit/bin/guarded-upgrade.php /var/www/html -- php bin/magento setup:upgrade --keep-generated
php /opt/upgrade-kit/bin/guarded-upgrade.php classify /tmp/dry-run-installation.log /tmp/before.json   # rehearsal
php /opt/upgrade-kit/bin/guarded-upgrade.php selftest
```

Copy `bin/guarded-upgrade.php` and `bin/db-snapshot.php` into the image together (the guard loads the other one from its
own directory), and give the start script the same `CUSTOM_PATHS` as above. `classify` prints the verdict for a
`var/log/dry-run-installation.log` (from `setup:upgrade --dry-run=1`) against a `snap` file, and exits 1 when there are
DESTRUCTIVE statements.

**Order of operations** (with `UPGRADE_GUARD=warn`, every stop or BLOCKED below is a logged WARN and the run goes on):
1. Connects with the application's `env.php` settings. No connection: BLOCKED before any change. `DB_*` variables that
   point at another database than `env.php` (the one the upgrade command changes) are refused the same way.
2. Takes a lock, so one instance upgrades at a time (MySQL `GET_LOCK('upgrade_guard:<db>')`); the others wait, then find
   the database up to date. The guard pings its own session every 30 s while a command runs, so a long upgrade does not
   let the lock idle out.
3. `bin/magento setup:db:status`: "up to date" → done, exit 0. Otherwise it logs the server time as the restore point
   ("any time before this line"). Exit 0 **without** the words "up to date" is a refusal, not a pass: a CLI that
   cannot start (a broken autoloader, a `die()` in a class loader) prints its error and still exits 0.
4. An earlier attempt that did not end OK:
   - same `UPGRADE_RETRY` value: BLOCKED, so a restart does not repeat an attempt. In `warn` mode the command then
     runs as the start script would run it, without the checks (no fingerprint and dry run on every restart);
   - new `UPGRADE_RETRY`, and the earlier attempt had not started the command: a normal new attempt;
   - new `UPGRADE_RETRY`, and the earlier attempt **had** started the command: the new attempt is compared with the
     fingerprint taken before the *first* one, so what the failed attempt did stays in the verdict. If "up to date" in
     step 3 comes after such an attempt, the database is compared with that fingerprint before anything is called
     done. A fingerprint that is gone blocks (keep `GUARD_STATE` on storage that outlives the container);
   - `GUARD_REVIEWED` equal to the new `UPGRADE_RETRY`: a person has looked at the database since (restored it, or read
     the diff and found it right). Only then does the attempt start from a new fingerprint.
5. Fingerprint before (`db-snapshot.php snap` with `GUARD_SNAP_ARGS`). A fingerprint that cannot be taken, written or
   read back is a refusal, never an empty baseline.
6. Stock `setup:upgrade` only: when `bin/magento app:config:status` exits 2 (`app/etc/config.php` has `scopes`, `themes`
   or `system` that differ from the last import), the run stops here unless `GUARD_CONFIG_IMPORT=allow`; see "The
   import at the end of setup:upgrade" below. Then the dry run: the command plus `GUARD_DRY_RUN`. It must write a new
   `var/log/dry-run-installation.log`; exit 0 without that file is a refusal. The statements in that log that touch your
   tables, or your columns on core tables, are classified (below). DESTRUCTIVE ones, and CHARSET ones unless
   `GUARD_CHARSET=allow`, stop the run here, before any table definition or row has changed, unless `GUARD_ACCEPT`
   holds the code printed for exactly those statements. A failing dry run stops it too.
   The dry run is not free of side effects: Magento cleans the cache and re-creates the indexer (mview) triggers from
   the new code before it looks at `--dry-run`. The guard counts the trigger definitions that differ and says so.
7. Sets `var/.maintenance.flag`, runs the command, takes the fingerprint after (`--like` the one before) and diffs the
   two. Unless `GUARD_CHARSET=allow`, a charset WARN on your tables counts as FAIL.
8. Verdict: a command exit code other than 0, or any FAIL, is a failure, BLOCKED after the upgrade command started.
   Otherwise the status is `ok`, and the maintenance flag is removed if the guard set it. In `warn` mode a run in
   which anything was refused ends with the line `NOT OK (warn mode: the start goes on)`, never with `OK`; if the
   command then ran with a clean diff, the status is `warned`.

| Dry-run class | Statements | Guard |
|---|---|---|
| `DESTRUCTIVE` | `DROP`/`RENAME`/`TRUNCATE TABLE`; `DROP COLUMN`, `CHANGE COLUMN`; `DROP FOREIGN KEY/INDEX/KEY/PRIMARY KEY/CONSTRAINT`, `RENAME`; an index re-added with other columns or as another kind (UNIQUE, FULLTEXT); a `MODIFY COLUMN` whose type, NULL or default differs from the fingerprint (the line ends with `-- why: ...`). Magento runs DDL with a non-strict `SQL_MODE`: a shorter type truncates and `NOT NULL` rewrites NULLs without an error | refused |
| `CHARSET` | a `MODIFY COLUMN` that changes the charset or collation and nothing else; table `CHARSET`/`COLLATE` | refused unless `GUARD_CHARSET=allow` |
| `REBUILD` | an index dropped and re-added under the same name, of the same kind, with the same columns (a `db_schema.xml` with `indexType="hash"` does this on every run, §8) | allowed |
| `ADDITIVE` | `CREATE TABLE`, `ADD COLUMN`, `ADD INDEX`, a `MODIFY COLUMN` that changes nothing the fingerprint tracks (a comment), and other changes on your tables | allowed |

| Variable | Meaning |
|---|---|
| `UPGRADE_GUARD` | `off` (default, also unset or empty): run the command as is, exit code = the command's; it still logs one line before and one after, so a missing guard line means the command was not reached. `warn`: all checks, the verdict is logged, nothing else changes: the exit code is the command's and the maintenance flag the guard set is removed again whatever the verdict. `enforce`: a failure BLOCKS (below). Any other value (a typo such as `enforced`) is BLOCKED before anything runs: it never means "unguarded". |
| `UPGRADE_RETRY` | Any value. Change it to allow one more attempt after a failed or interrupted one (step 4). |
| `GUARD_REVIEWED` | The current `UPGRADE_RETRY` value: a person has looked at the database since the failed attempt. The new attempt then starts from a new fingerprint. It stops matching at the next `UPGRADE_RETRY`, so it cannot stay on by mistake. |
| `GUARD_CHARSET` | `block` (default): a charset/collation change on one of your tables counts as a definition change. `allow`: accept it (2.4.8 converts every declared table, §8); the content hash must still be identical, and a `MODIFY` that changes more than the charset is still DESTRUCTIVE. |
| `GUARD_ACCEPT` | The code printed next to a refused dry run, set together with a new `UPGRADE_RETRY`: accepts exactly those statements. What they do to the columns, indexes and keys they name becomes `WARN (accepted)`. Row counts, content hashes, other objects of the same table and every other table stay enforced: data patches and recurring setup scripts are not in the dry-run log, so nobody has accepted what they do. That includes definition changes Magento makes outside the declarative schema: Commerce copies the columns of `sales_order_grid` to its archive table in a recurring script, so a charset conversion of your columns there is not covered by the code (for the 2.4.8 conversion use `GUARD_CHARSET=allow`). Unset it after the release. |
| `GUARD_VOLATILE` | Delimited PCRE of your tables whose rows may change while the upgrade runs (queues, logs, tables your own data patches write to): `--volatile` of the diff. A value that is not a delimited regex is refused before any change. |
| `GUARD_STATE` | Directory for fingerprints and logs (default `<root>/var/upgrade-guard`). Put it on storage that outlives the container: the fingerprint of a failed attempt is what the next attempt is compared with. |
| `GUARD_DRY_RUN` | Option that makes the command print its SQL instead of running it (default `--dry-run=1`; empty skips the dry run). |
| `GUARD_CONFIG_IMPORT` | `block` (default) or `allow`. Only checked when the command is stock `setup:upgrade` (next section). |
| `GUARD_SNAP_ARGS` | Options for both fingerprints (default `--hash`; on a large database e.g. `--hash --rows-max-mb=20000`). Written `--name=value`; a malformed option is a refusal before any change. |
| `DB_PDO_NUMBERING` | `84` or `85`, as for `db-snapshot.php`, when `env.php` has integer `driver_options` keys and the guard runs on PHP 8.5. |

**Where the verdict goes.** Every line, prefixed `[upgrade-guard HH:MM:SS]`, goes to stdout and, when that is a
different stream, to PID 1's stdout: in a container that is the log an operator without a shell can read. The state
directory keeps `guard-<stamp>.log`, `before-<stamp>.json`, `after-<stamp>.json`, `dry-run-<stamp>.sql` and
`diff-<stamp>.txt`. The status is a row in Magento's own `flag` table, visible to every instance and kept across
containers: `flag_code` `upgrade_guard`, `flag_data` JSON with `status` (`running`, `failed`, `ok`, `warned`), `why`,
`at`, `host`, `token` (the `UPGRADE_RETRY` value), `touched` (whether the upgrade command had started), `before` (the
fingerprint the attempt is compared with) and `own_flag`. A status that could not be written is said in the log
(`!! guard state NOT written`); the next start then reads the attempt as interrupted.

```sql
SELECT flag_data FROM flag WHERE flag_code = 'upgrade_guard';
```

**BLOCKED** (`enforce` only): the maintenance flag is set and stays, and the script never returns. It repeats its
message every five minutes, so nothing after it in the start script runs: no crons, no consumers. The message says
either `BEFORE any change` (no table definition and no row was changed: the previous image can start on this database)
or `AFTER the upgrade command started` (the database may be changed). The guard reads every table definition before
and after its dry run: when the dry run itself changed tables that are not yours (2.4.8 converts five core tables
there), the message says `none of your table definitions` and names them; a change to one of yours is a failure.
Ways out:
- BEFORE: fix the cause, change `UPGRADE_RETRY`, restart. Or deploy the previous image, no restore needed: on it
  `setup:db:status` says "up to date" and the guard is done;
- BEFORE, for a refused dry run you have checked: `GUARD_ACCEPT=<code printed>` and a new `UPGRADE_RETRY` (the refusal
  is recorded under the old value);
- AFTER, fix forward: fix the cause and set a new `UPGRADE_RETRY`. The new attempt is compared with the fingerprint
  taken before the first one;
- AFTER, once a person has restored the database or read the diff and found it right: a new `UPGRADE_RETRY` and
  `GUARD_REVIEWED` with the same value;
- `UPGRADE_GUARD=off` to start without the guard.

The guard does not take a backup and cannot undo a change. It also does not judge data changes: a release whose data
patches write to your tables fails the diff unless those tables are in `GUARD_VOLATILE`.

### Preflight

Run `sql/preflight-mysql84.sql` against a restored copy of production, twice: before R2, and again after the 2.4.8
`setup:upgrade` (still on 8.0), because foreign keys and keys added by 2.4.8 and by your own `db_schema.xml` only exist
from then on.

```bash
mysql --force --table -h 127.0.0.1 -u magento -p magento < sql/preflight-mysql84.sql
```

It runs without errors on 8.0 and 8.4 as a user with privileges on the application schema only; `--force` just keeps
going when one check fails (e.g. a missing table with a table prefix). The first column of every result is the check
number. Rows are findings unless the check says INFO.

| # | Check | Why it matters |
|---|---|---|
| 1 | FKs that reference a non-standard key (non-unique, leading part of a key, prefix) | MySQL 8.4 sets `restrict_fk_on_non_standard_key=ON`, which gives `ERROR 6125` on import or DDL. EE staging tables (`row_id`/`entity_id`) hit this. |
| 2 | Parent tables of those FKs, with their child tables | On 8.4.5+ with the restriction ON, every `ALTER` of these tables fails with `ERROR 1553` (MySQL bug #118151), a utf8mb4 `MODIFY` included. EE core has one: `catalog_product_entity`. |
| 3 | duplicate `eav_attribute_option_value (option_id, store_id)` | 2.4.8 adds a UNIQUE key there, so duplicates break `setup:upgrade`. Dedupe first. |
| 4 | 8.4 reserved words (`MANUAL`, `PARALLEL`, `QUALIFY`, `TABLESAMPLE`) as table or column names | Unquoted custom SQL breaks. Rule `db.mysql84.reserved-word` finds them used as unquoted aliases in PHP. |
| 5 | `AUTO_INCREMENT` on FLOAT/DOUBLE | Removed in 8.4 |
| 6 | tables without a primary key | `sql_generate_invisible_primary_key=ON` (a default on some managed services) adds an invisible `my_row_id` to tables created or re-created without one and blocks some `ALTER`s (magento/magento2#38114) |
| 7 | invisible primary keys (`my_row_id`) and other invisible columns | A release that adds or changes the PK of such a table cannot drop `my_row_id` while GIPK is ON |
| 8 | non-`trg_*` triggers | Custom triggers get in the way of mview, and their DEFINER must exist on the target server |
| 9 | INFO: utf8mb3 tables by size, with a TOTAL row | Sizes the 2.4.8 utf8mb4 rebuild |
| 10 | indexes too long after utf8mb4 (over 3072 bytes, or a key part over 767 bytes on COMPACT/REDUNDANT) | The conversion fails with `ERROR 1071` |
| 11 | FK column pairs with a utf8mb3 side or different collations | `ERROR 3780`/`1822` during the conversion (#40808); an undeclared side is never converted |
| 12 | `mysql_native_password`/`sha256_password` accounts | Needs SELECT on `mysql.user`; without it one `skipped` row |
| 13 | server variables with value, wanted value and status | `log_bin_trust_function_creators=ON`, `explicit_defaults_for_timestamp=ON`, `sql_generate_invisible_primary_key=OFF`, `restrict_fk_on_non_standard_key=OFF`, `innodb_default_row_format=DYNAMIC` |
| 14 | whether this user can `SET SESSION restrict_fk_on_non_standard_key=OFF` (8.4 only; `n/a` on 8.0) | If yes, Magento can do it per connection from `env.php` (below) when the managed service does not expose the global parameter |

### What 2.4.8 does to your tables

Measured on a real 2.4.7 database:
- **utf8mb4.** 2.4.8 converts every declared table and its varchar/text columns from utf8mb3 to utf8mb4, custom tables
  included. Each `MODIFY COLUMN` is a table rebuild. The gate reports it as WARN `charset/collation only` with an
  identical content hash; for the guard, deploy R2 with `GUARD_CHARSET=allow`.
- **No setting, and what it leaves alone.** The target (`utf8mb4` / `utf8mb4_general_ci` on MySQL ≥ 8.0.29) is
  hard-coded and `db_schema.xml` cannot declare a column charset. Each table gets one `ALTER TABLE` with a `MODIFY
  COLUMN` per varchar/text column (same type, length, NULL and default) plus the table default; never `CONVERT TO`.
  utf8mb3 values are the same bytes in utf8mb4, and `utf8mb3_general_ci` and `utf8mb4_general_ci` give every BMP
  character the same weight, so `=`, `ORDER BY` and unique keys behave as before for columns that were
  `utf8mb3_general_ci`. Preflight check 15 lists the columns in another collation, 10 and 16 the indexes and rows that
  get too long at 4 bytes per character.
- **What it costs.** Nearly every table with a string column is touched, and one with an indexed string column is
  copied while writes to it wait; a standby or replica replays the same rebuilds one after the other. Nothing runs in
  a transaction: after a failure the tables before it stay converted and the next run continues. Time it on a copy of
  production with the real command, not from the dry-run SQL (next point).
- **Outside the dry run.** The installer converts `setup_module`, `session`, `cache`, `cache_tag` and `flag` before it
  looks at `--dry-run`, and the upgrade command re-creates the indexer triggers: a 2.4.8 dry run is not read-only, so
  don't run one against production to look. The guard compares all table definitions around its dry run and names the
  ones that changed. `*_cl` tables, flat and grid index tables and any column a script passes to `modifyColumn()` are
  converted by recurring scripts and indexers, and are in no dry-run log.
- **What stays utf8mb3.** Tables and columns that no enabled module declares (old install scripts, tables made by
  hand), which is valid on 8.0 and 8.4. A join on a string column between such a table and a converted one uses the
  index of the utf8mb4 side only. A string column in the server default `utf8mb4_0900_ai_ci` (a table created with
  plain SQL) compared with a converted column fails with error 1267; against utf8mb3 that worked.
- **Indexers.** The upgrade leaves indexer changelog tables empty and most indexers invalid: entries waiting in a
  changelog are not processed. Cron's `indexer_reindex_all_invalid` then runs a full reindex; plan its load.
- **Rollback.** The previous release runs on the converted tables, but its `setup:upgrade` would set every table
  default back to utf8mb3 (columns stay utf8mb4): after a code rollback keep the upgrade command off, or restore.
- **Converting big tables ahead of time.** On 2.4.7, a table that was already converted only gets its table default
  reset by `setup:upgrade`, with no column change. So big tables can be converted before the release window, with the
  exact `MODIFY` statements a 2.4.8 `setup:upgrade --dry-run=1` writes to `var/log/dry-run-installation.log`. Don't use
  `ALTER TABLE ... CONVERT TO CHARACTER SET`: it can promote `TEXT` to `MEDIUMTEXT`, which Magento then changes back
  (and the gate reports as a FAIL). The guard classes the table-default reset of a table of yours as CHARSET, so 2.4.7
  deploys in between need `GUARD_CHARSET=allow` too.
- **`indexType="hash"`** in a `db_schema.xml` on InnoDB: the server stores BTREE, so the declaration never matches.
  Every `setup:upgrade` drops and re-creates the index (a rebuild on a big table), and `setup:db:status` never reports
  "up to date" (exit 2 forever), so the guard runs its full path at every start. Rule `db.schema.hash-index`
  (report-only) lists them; declaring `btree` changes nothing in the database, and the dry run then lists no statement
  for the table. The guard classes these statements as REBUILD and lets them through.

### MySQL 8.0 → 8.4

Measured on a real database and in containers:
- **`AUTO_INCREMENT` after the in-place upgrade.** After the server restart, `information_schema.TABLES.AUTO_INCREMENT`
  shows the persisted counter (one below the next id), or `NULL` for a counter never used, until the table is first
  opened. The real counters are intact. `db-snapshot.php` opens each table before it reads the value, so a before/after
  diff across the server upgrade is clean: FAIL 0, WARN 0, with content hashes.
- **`initStatements`.** `env.php` `db/connection/*/initStatements` runs on every connection. A plain
  `SET SESSION restrict_fk_on_non_standard_key = OFF` there breaks every connection on 8.0 (`ERROR 1193`, unknown
  variable), so it cannot ship before the server upgrade. This form runs on both, because 8.0 skips the versioned
  comment:

  ```sql
  SET /*!80400 SESSION restrict_fk_on_non_standard_key = OFF, */ @upgrade_kit_noop = 0;
  ```

  On 2.4.8-p5+ and 2.4.9, any `initStatements` replaces Magento's default `SET NAMES utf8mb4 COLLATE utf8mb4_general_ci`,
  and `setup:upgrade` strips `SET NAMES utf8;` from `env.php`. `infra.php` prints a one-statement form that keeps the
  charset, for both the `default` and the `indexer` connection:
  `SET NAMES utf8mb4 COLLATE utf8mb4_general_ci /*!80400 , SESSION restrict_fk_on_non_standard_key=OFF */;`. Lab-test
  either against your server or managed service before it ships.
- **PHP side.** PHP 8.5 renumbered the pdo_mysql attribute constants (`SSL_CA` 1009 → 1008,
  `SSL_VERIFY_SERVER_CERT` 1014 → 1013): integer keys in `env.php` `driver_options` written on 8.3/8.4 fail on 8.5
  (§5, step 30).
- **Local and CI containers.** There is no `mysql:8.4-debian` tag; use `mysql:8.4` or the 8.4 tag of your image.
  `--default-authentication-plugin` is gone in 8.4 and mysqld does not start with it; use `--mysql-native-password=ON`
  while accounts still use that plugin (`ERROR 1524` otherwise), or move them to `caching_sha2_password` first. The
  first 8.4 start on an 8.0 data directory upgrades it in place and cannot be undone: dump it or copy the volume first.
  `infra.php` reports these settings and never changes them.

### Procedure

Self-hosted, Azure Database for MySQL Flexible Server, or AWS RDS/Aurora:
1. Restore production to a new server (PITR or snapshot) and run the preflight on it.
2. Set these server parameters:
   - `restrict_fk_on_non_standard_key=OFF` once the server is on 8.4. It is required for every `setup:upgrade` that
     alters a table from check 2. On managed services, **check that it's exposed as modifiable**; if it isn't, use the
     `initStatements` form above (check 14 shows whether the application user may set it), and open a support ticket
     before the production window.
   - `sql_generate_invisible_primary_key=OFF`
   - `log_bin_trust_function_creators=ON`
3. Move the Magento DB user to `caching_sha2_password`. `mysql_native_password` is disabled by default in 8.4 and
   removed in 9.0, and PHP's mysqlnd supports `caching_sha2_password` over TLS.
4. Major-upgrade the copy and time it, with a `db-snapshot.php` before and after (FAIL 0). Run the current release
   against it: crons, a reindex, a smoke test.
   - Managed services: a major upgrade is **irreversible**, so rollback means restoring a backup.
   - Azure Database for MySQL Flexible Server: 8.4 is GA (8.4.9 as of Nov 2026), in-place 8.0 → 8.4 is
     `az mysql flexible-server upgrade --version 8.4` (replicas first, HA supported, not zero-downtime, Burstable tier is
     temporarily scaled to General Purpose). Standard support for 8.0 ends **2027-01-31**, then auto-billed Extended
     Support until 2029-05-31. `mysql_native_password` stays enabled on Azure 8.4. Terraform: `azurerm` ≥ 4.55.0 accepts
     `version = "8.4"` on `azurerm_mysql_flexible_server` and applies it as an in-place PATCH, not a replacement.
     Microsoft strongly recommends MySQL Shell `util.checkForServerUpgrade()` before the portal Validate step.
5. Production windows. R2:
   1. Enable maintenance mode.
   2. Stop crons and consumers.
   3. Take a backup.
   4. Deploy R2; `setup:upgrade` runs inside the gate (`GUARD_CHARSET=allow`).
   5. Run the checks.
   6. Disable maintenance mode.

   MySQL 8.4, later and on its own:
   1. Enable maintenance mode.
   2. Stop crons and consumers.
   3. Take a backup.
   4. `db-snapshot.php snap` before.
   5. Upgrade MySQL.
   6. `db-snapshot.php snap` after, and `diff`: FAIL 0.
   7. Run the checks.
   8. Disable maintenance mode.

## 9. Manual checklist

These are things no script can decide for you. Work through the `fatal` and `deprecated` rows without `[autofix]` in
the reports first. An `[autofix]` row that is still listed after the step that fixes it is a match the fix refused:
fix it by hand.

**2.4.8**
- [ ] **Monolog 3.** Step 20 rewrites the forms it can prove (§5, step 20, item 7): handler `write()` signatures,
  redeclared typed properties, processor `__invoke()`, handler plugins, keys of your own on a record, plain writes
  to a record. What it refuses stays in `20-scan-m248.txt` as `m248.monolog.*`: fatal ones first. A handler,
  formatter or helper that reaches Monolog only through a base class of yours is not recognised: `setup:di:compile`
  and the first log line show those.
- [ ] **Mail.** Laminas Mail was replaced by Symfony Mailer/Mime. `Message`, `Transport`, `TransportBuilder`, the
  attachment code and SMTP modules need to be checked. The STARTTLS-on-587 bug is fixed in 2.4.8-p2+
  (magento/magento2#39947).
- [ ] **REST APIs.** From 2.4.8-p3 (and 2.4.7-p8), only scalars and `*\Api\Data\*Interface` types are hydrated from
  payloads (CVE-2025-54236, KB ka-27501). If you're already on 2.4.7-p8+ and your APIs work, they're fine.
- [ ] **WYSIWYG.** TinyMCE is replaced by HugeRTE (2.4.8-p3+), and `lib/web/extjs` is removed. Check custom editor
  plugins and any build step that copies old TinyMCE or jQuery files over `lib/web`.
- [ ] **Indexers.** 2.4.8 switches **all indexers to "Update by Schedule" on upgrade**. Check
  `bin/magento indexer:show-mode`, especially for custom indexers.
- [ ] **utf8mb4.** Size the rebuild (preflight check 9), read checks 10, 11, 15 and 16 (index length, string foreign keys,
  columns that are not `*_general_ci`: for those the conversion also changes how values compare, rows that get too
  wide), convert big tables ahead of time (§8), and deploy with `GUARD_CHARSET=allow`. Replace `indexType="hash"` with `btree` in your `db_schema.xml` files (`db.schema.hash-index`).
- [ ] **Connection charset.** `SET NAMES utf8` in `initStatements`, or a generator that writes it at every start, brings
  utf8mb3 back (`m248.db.set-names-utf8`, `REPORT initStatements` in the infra report).
- [ ] **2FA.** `twofactorauth/google/otp_window` is replaced by `leeway` (e.g. `config:set twofactorauth/google/leeway 29`).
  Duo moves to Universal Prompt and needs a Client ID and Secret.
- [ ] **Search.** Elasticsearch 7 is gone. Use OpenSearch 2.19/3. If the Elasticsearch modules are disabled, keep
  `Magento_Elasticsearch8` disabled (`config-php.php` writes a new module as disabled when a module it depends on is).
- [ ] **`app/etc/config.php`** committed complete before the image is built.
- [ ] **JS bundling and minification in production.** SRI hashes break checkout on some patch levels (KB ka-27997,
  magento/magento2#40247). Apply Adobe's hotfix or turn one of them off.
- [ ] **Composer patches** (`extra.patches`). Drop those fixed upstream (`vendor/bin/magento-patches status`), and set
  `"composer-exit-on-patch-failure": true` so a patch that no longer applies fails every build, not just the kit's
  update.
- [ ] **Your own packages and extensions.** Check `composer why-not php 8.4.0` and `8.5.0`, and look at the vendor lint
  in the step 20/30 reports. Get vendor releases for 2.4.8/2.4.9, or run `vendor-patch.sh` on abandoned packages.
- [ ] **PECL extensions built from source in your Dockerfile** (rdkafka, redis and so on). The ondrej PPA ships
  `php8.4-*`/`php8.5-*` packages for redis, rdkafka, apcu, amqp, igbinary and imagick. Pin what `infra.php` reports as
  unpinned.
- [ ] **Encryption key.** Rotation is CLI-only now. The Admin "Data Collector" was removed.

**2.4.9**
- [ ] Laminas MVC and the Laminas DB fork were removed (native MVC, `php-db/phpdb`). Check any `Laminas\Mvc`,
  `Laminas\Router` or `Laminas\Db` use, including custom factories under `setup/src`.
- [ ] Code that builds or reaches into cache backends (`Zend_Cache_*`, `Cm_Cache_Backend_*`, `Credis_*`,
  `getLowLevelFrontend()`): the classes are still in the 2.4.9 lock, but 2.4.9 GA cache frontends no longer go through
  them. Move to the Magento cache interfaces (`m249.zend-cache`, `m249.cache-backend`).
- [ ] Redis: a database number above 0 (`m249.redis-database`) fails on single-database services, and
  `FLUSHDB`/`FLUSHALL`/`KEYS` in code and scripts (`m249.redis-flush-keys`) hit the whole instance.
- [ ] Other libraries: subclasses of Symfony 7.4 classes, `web-token/jwt-framework` 4, `firebase/php-jwt` 7,
  `pelago/emogrifier` 8.
- [ ] PHPUnit 12 for your unit tests: attributes instead of annotations.
- [ ] GraphQL now limits aliases (10) and query length (1 MB). Raise them if your headless or PWA clients need more.
- [ ] Admin: `admin/security/minimum_password_length`. New Relic now uses NerdGraph (new credentials needed).
- [ ] Every cache backend `infra.php` warns about (a class name with a TLS server, a socket, or not a 2.4.9 alias): pick
  one of the three ways out in §5, step 30, before deploying.
- [ ] After deploying, on every instance:
  - The cache really is in Redis/Valkey: keys appear there. An empty `var/cache/symfony` is not a reliable sign when
    `page_cache` is file-backed, because tag indexes always go there.
  - DB SSL works (`env.php` `driver_options`).
  - Admin tax rate edit, design configuration and PDF printing all work (see §10).

## 10. Known issues worth knowing (Sept 2026)

| Issue | Affects | Status / workaround |
|---|---|---|
| PHP 8.5 "null as array offset" crashes in core: tax rate edit, design config, PDF print, downloadable orders, PDP without a category (#41025, #41261, #41134, #41230, #40891) | 2.4.9 + PHP 8.5 | Some are fixed in 2.4-develop. Apply the hotfixes, or wait for 2.4.9-p1 (announced for early 2027). |
| Class-name cache backend silently falls back to files (#41213); Redis over a unix socket does the same (#41118) | 2.4.9 | `'backend' => 'redis'`/`'valkey'` with a bare host (step 30 rewrites it when every server is one); TLS or sockets: §5, step 30 |
| The `'redis'` alias silently becomes a file cache | 2.4.8 | Keep the class name until the code runs 2.4.9 (`infra.php` warns) |
| `--session-save=valkey` silently uses file sessions (#41108) | 2.4.9 | Use `redis` sessions |
| `ConfigOptionsListConstants::KEY_MYSQL_SSL_VERIFY = 1014` is wrong on PHP 8.5 (#40855) | 2.4.9 + 8.5 + `db-ssl-verify` | PR #40849. Avoid that option, or patch it. |
| `GLOB_BRACE` undefined on Alpine/musl breaks every `bin/magento` call (#41066) | 2.4.9 on Alpine | Use Debian/Ubuntu images; the fix is due in 2.4.9-p1 |
| EE `db_schema` error on `catalog_product_entity_media_gallery_value_to_entity` (#40140) | 2.4.8-p1/p2 EE | Use p3+ |
| SMTP STARTTLS on port 587 (#39947) | 2.4.8, 2.4.8-p1 | Fixed in p2+ |
| JS bundling + minification + SRI breaks checkout (KB ka-27997) | 2.4.7-p8+, 2.4.8-p3+ | Adobe hotfix, or disable one of the two |
| FK error 1822 during the utf8mb4 conversion (#40808) | 2.4.8-p4 → p5 | Preflight check 11; see the issue |

## 11. Finding runtime deprecations

Lint only sees compile-time issues. The pattern scans and PHPCompatibility flag *likely* runtime issues. The rest, such
as a `null` array key held in a variable or float-to-int overflow, only appears when the code runs. On staging with the
new PHP, exercise crons, queue consumers, imports and exports, admin grids, checkout and the APIs, then:

```bash
grep -h "Deprecated Functionality\|Deprecated:" var/log/*.log var/report/* 2>/dev/null \
  | sed 's/ in .* on line.*//' | sort | uniq -c | sort -rn
```

## 12. Extending the rules

A rule is one array entry in `rules/php.php`, `rules/m248.php` or `rules/m249.php`:

```php
['id' => 'm248.something', 'level' => 'fatal',           // fatal | deprecated | behavior | review
 'find' => '/PCRE on the file contents/',
 'files' => '/\.(php|phtml)$/',                           // optional, default php+phtml; matched against the full path
 'when' => '/the file must also match this/',             // optional guard, e.g. only Command subclasses
 'skipComments' => true,                                  // optional, default true
 'strings' => true,                                       // optional, with a fix: the find also reads string literals
 'note' => 'what to do',
 'fix' => 'replacement with $1' /* or fn(array $m, At $at): ?string, optional; only applied with --fix */],
```

- `files` is matched against the full path, so a rule can target any file, e.g. `'/\.(php|sh)$|\/di\.xml$/'`. A rule
  that scans `.sh` files should set `'skipComments' => false`: a shell script with a `<?php` heredoc is tokenized as
  PHP, and a later `rm -rf var/cache/*` opens a PHP comment that blanks the rest of the file.
- A string `fix` is a `preg_replace()` template (`$1`, `${1}`, `\1`). A callable gets the groups from the original
  text and an `At` with the token context (`spans()`, `isCall()`, `resolvesGlobal()`, `arg()`, `dimBase()`, `scope()`,
  `classBody()`, `dropStatement()`, documented on class `At` in `bin/scan.php`); a one-parameter closure works too.
  Returning `null` leaves that match alone, so it stays in the report. A fix that returns `''` removes the line when
  nothing else is left on it.
- A fix runs again until the file stops changing, so it must not match its own output.
- A rule with a `fix` sees string literals blanked out, so `\$row\['key'\]` cannot match. `'strings' => true` gives it
  the file with only the comments blanked (the Monolog record rules need the array key).
- Rules run in file order and each sees the output of the ones before it, `when` included: a rule can rely on what
  an earlier fix wrote (the record rules rely on the `LogRecord $record` that the signature rules write).
- A rule file may define helper variables or closures before its `return [...]` (`m248.php` and `m249.php` do).

Only add a `fix` when the output is correct in every match *and* valid on the PHP that is currently running (see
§5). Everything else stays report-only. PRs with new rules and `data/overrides-*.json` entries are welcome; run the
tests (§13) first.

## 13. Tests

```bash
bash tests/run.sh
```

It runs the eight `tests/test-*.php` (with `php`) and `tests/test-*.sh` (with `bash`) files from the kit root, prints one
`PASS`/`FAIL` line per file with a failing test's output below it, and exits non-zero if any test failed. It needs php
and bash only: no network, database or docker. composer, Rector, phpcs and the lint PHP binaries are stubs, and the
database tests use snapshots recorded on MySQL 8.0 and 8.4. Each file also runs on its own, e.g.
`php tests/test-db.php`. Set `PHP_BIN_83` or put `php8.3` on `PATH` to also lint the fixed scan fixtures on PHP 8.3.

| File | Covers |
|---|---|
| `test-scan.php` | `scan.php` and the `rules/php.php` autofixes (fixtures in, expected out, a second `--fix` changes nothing) |
| `test-rules.php` | `rules/m248.php` and `rules/m249.php`, report-only and with `--fix` |
| `test-composer.php` | `composer-sync.php` |
| `test-infra.php` | `infra.php`, `config-php.php` and `upgrade-command.php` |
| `test-forks.php` | `core-forks.php`, `preferences.php`, `vendor-patch.sh`, with git, with diffutils only, and with neither |
| `test-missing.php` | `missing-classes.php`: imports, group imports, fully qualified names, `di.xml`, generated types, `DROP_DEAD_PLUGINS` (dropped, kept, failed, re-run) |
| `test-db.php` | `db-snapshot.php`, the structure of `preflight-mysql84.sql`, `lint-fix.php`, `lint.sh` |
| `test-guard.sh` | the dry-run classifier of `guarded-upgrade.php` |
| `test-steps.sh` | `steps/*.sh`, `steps/_lib.sh`, `kit.env`, `bin/tools.sh` |

## 14. Limitations

- Pattern scans are heuristics: they produce false positives and can't prove the absence of problems. Lint and
  `setup:di:compile` are the hard gates, and runtime testing (§11) is the final one.
- A rule sees one file at a time: a namespaced function of the same name declared in another file is not detected, and
  a class that extends an autofixed console command is only seen by `setup:di:compile`.
- Nothing here checks JavaScript, Knockout, Less or layout XML beyond a few patterns. Use upgrade-patch-helper and
  test the storefront and admin.
- `db-snapshot.php` does not track column comments or column order, and needs a TCP connection. The database gate
  compares; it does not back up, restore or judge whether a data change was intended.
- The kit knows about the Commerce metapackages (`product-enterprise-edition` / `product-community-edition`). B2B and
  other Adobe extensions follow the metapackage; extensions from other vendors are your call.
- Adobe's own Upgrade Compatibility Tool (`magento/upgrade-compatibility-tool` on repo.magento.com, Commerce only)
  complements this kit: `bin/uct upgrade:check <root> -c 2.4.9`.

## 15. Sources

- Adobe: [2.4.9 release notes](https://experienceleague.adobe.com/en/docs/commerce-operations/release/notes/adobe-commerce/2-4-9) ·
  [2.4.8 release notes](https://experienceleague.adobe.com/en/docs/commerce-operations/release/notes/adobe-commerce/2-4-8) ·
  [2.4.8 patches](https://experienceleague.adobe.com/en/docs/commerce-operations/release/notes/security-patches/2-4-8-patches) ·
  [system requirements](https://experienceleague.adobe.com/en/docs/commerce-operations/installation-guide/system-requirements) ·
  [backward-incompatible changes](https://developer.adobe.com/commerce/php/development/backward-incompatible-changes/) ·
  [upgrade prerequisites (MySQL 8.4)](https://experienceleague.adobe.com/en/docs/commerce-operations/upgrade-guide/prepare/prerequisites) ·
  [REST constructor-parameter validation, KB ka-27501](https://experienceleague.adobe.com/en/docs/experience-cloud-kcs/kbarticles/ka-27501)
- PHP: [migration 8.4](https://www.php.net/manual/en/migration84.php) · [migration 8.5](https://www.php.net/manual/en/migration85.php) ·
  [UPGRADING 8.5](https://github.com/php/php-src/blob/PHP-8.5/UPGRADING) ·
  [deprecations 8.4](https://wiki.php.net/rfc/deprecations_php_8_4) · [deprecations 8.5](https://wiki.php.net/rfc/deprecations_php_8_5)
- Tools: [Rector](https://github.com/rectorphp/rector) · [PHPCompatibility](https://github.com/PHPCompatibility/PHPCompatibility) ·
  [upgrade-patch-helper (maintained fork)](https://github.com/convenient/convenient-magento2-upgrade-patch-helper) ·
  [composer-patches](https://github.com/cweagans/composer-patches) ·
  [composer config: policy](https://getcomposer.org/doc/06-config.md#policy)
- MySQL: [8.4 keywords](https://dev.mysql.com/doc/refman/8.4/en/keywords.html) ·
  [native password in 8.4](https://dev.mysql.com/doc/refman/8.4/en/native-pluggable-authentication.html) ·
  [Azure Flexible Server major upgrade](https://learn.microsoft.com/en-us/azure/mysql/flexible-server/how-to-upgrade)
- Issues referenced: [magento/magento2](https://github.com/magento/magento2/issues) #38114 #39947 #40140 #40247 #40808
  #40849 #40855 #40891 #41025 #41066 #41108 #41118 #41134 #41213 #41230 #41261 #41867

## License
MIT
