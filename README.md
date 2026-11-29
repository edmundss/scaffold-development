# Scaffold development application

Laravel development application for the shared Scaffold package. Run the commands in this README from this application's root directory.

## Repository layout

| Repository | Local source | Purpose |
| --- | --- | --- |
| `edmundss/scaffold-development` | This Laravel project | Development environment, application-specific code, and these workflow instructions |
| `edmundss/laravel-scaffold` | `packages/scaffold` | Shared PHP, Vue, Sass, installation templates, and dependency manifests |

The package has its own Git repository and is excluded from the development application's repository. After cloning this application, clone the package separately into `packages/scaffold` before installing Composer dependencies.

The application's Composer path repository links `vendor/sulzanoks/scaffold` to the local package. Edit shared code directly in `packages/scaffold`; no export, push, or Composer update is needed to view source changes in this development application.

## Develop and inspect changes

```powershell
# Start the frontend development server, then open this application through Herd:
npm run dev

# Inspect development application changes:
git diff

# Inspect shared package changes separately:
git -C packages/scaffold diff
```

Local page overrides take priority over package pages. Changes to installation templates under `stubs` do not automatically overwrite existing application files. New dependencies must be installed in the development application before using them. Review and run database migrations yourself; the synchronization commands never run them.

Installation and updates for consuming Laravel applications are documented in the [package README](https://github.com/edmundss/laravel-scaffold#readme). This README covers developing and preparing that package for release.

## Local package development (optional)

To work directly on a local package checkout instead of GitHub, replace the VCS repository entry in the consuming project's `composer.json` with:

```json
{
    "type": "path",
    "url": "D:/Code/Herd/edmunds-scaffold/packages/scaffold",
    "options": {
        "symlink": true,
        "versions": { "sulzanoks/scaffold": "dev-main" }
    }
}
```

This object belongs in `repositories`. With a local path repository using `symlink: false`, source-only edits without a new Composer reference may require `composer reinstall sulzanoks/scaffold` to refresh the copied package. Tagged repository releases do not have this local-development limitation.

## Synchronize development dependencies back into the package

Run from the Laravel development application's root, with a local `packages/scaffold` checkout:

### Quick reference

**No `--apply` means preview only.** Synchronization sends requirements from the development application **into the shared package**. It does not download package updates into a consuming application; use the [consumer update steps](https://github.com/edmundss/laravel-scaffold#updating-every-consuming-project) for that direction.

The usual workflow after updating and verifying dependencies in your development application is:

```powershell
# Preview minimum-version promotion for shared PHP and npm requirements:
php artisan scaffold:sync-dependencies --promote-minimums

# Apply after reviewing the Proposed column:
php artisan scaffold:sync-dependencies --promote-minimums --apply

# Review the package changes before committing and pushing:
git -C packages/scaffold diff
```

Use plain `scaffold:sync-dependencies` instead when you want to copy changed declarations without raising minimums based on lockfile versions.

| Option | Purpose |
| --- | --- |
| `--apply` | Write a conflict-free plan. Omit it to preview. |
| `--only=all` | Compare PHP and npm (the default). |
| `--only=npm` | Compare only frontend requirements in `frontend.json`. |
| `--only=php` | Compare only PHP requirements in the package's `composer.json`. |
| `--promote-minimums` | Propose compatible locked stable versions as minimums for existing shared ranges. Pins and upper bounds stay protected. |
| `--baseline-exclusions` | Preview current application-only packages as exclusions; add `--apply` to save them in `config/scaffold-dependencies.json`. |
| `--include=npm:name` | Explicitly include a direct npm dependency; repeat for multiple names. |
| `--include=php:vendor/name` | Explicitly include a direct PHP dependency; repeat for multiple names. |
| `--remove=npm:name` | Explicitly remove a shared npm requirement; repeat as needed. |
| `--remove=php:vendor/name` | Explicitly remove a shared PHP requirement; repeat as needed. |
| `--audit-report=path` | Read a saved npm audit JSON report; does not run an audit. |
| `--previous-npm-lock=path` | Compare a saved older npm lockfile to the current one for shared transitive changes. |
| `--help` | Display the command's built-in help. |

`name` and `vendor/name` are placeholders: replace them with an actual dependency already declared in the application. Excluded dependencies must be removed from the exclusion list before including them. Missing shared dependencies are retained unless explicitly removed.

Common preview/apply pairs:

```powershell
# Frontend minimums only:
php artisan scaffold:sync-dependencies --only=npm --promote-minimums
php artisan scaffold:sync-dependencies --only=npm --promote-minimums --apply

# PHP minimums only:
php artisan scaffold:sync-dependencies --only=php --promote-minimums
php artisan scaffold:sync-dependencies --only=php --promote-minimums --apply

# Baseline current application-only dependencies (typically once):
php artisan scaffold:sync-dependencies --baseline-exclusions
php artisan scaffold:sync-dependencies --baseline-exclusions --apply

# Add an application dependency to the shared package:
php artisan scaffold:sync-dependencies --only=npm --include=npm:some-package
php artisan scaffold:sync-dependencies --only=npm --include=npm:some-package --apply

# Remove a requirement from the shared package, not from the application:
php artisan scaffold:sync-dependencies --only=php --remove=php:vendor/package
php artisan scaffold:sync-dependencies --only=php --remove=php:vendor/package --apply

# Read saved npm reports without changing requirements:
php artisan scaffold:sync-dependencies --only=npm --audit-report=storage/app/npm-audit.json
php artisan scaffold:sync-dependencies --only=npm --previous-npm-lock=storage/app/npm-lock.before.json
```

Options can be combined except that `--baseline-exclusions` cannot be combined with inclusion, removal, minimum promotion, audit reporting, or previous-lock comparison. npm report options require `--only=npm` or `--only=all`. Any conflict prevents the entire synchronization write.

Normal apply mode changes only the package manifests; exclusion-baseline apply mode changes only the project's exclusion JSON. Neither mode runs installs, builds, tests, migrations, commits, or pushes. Detailed behavior and report preparation follow below.

### Synchronize declared requirements

```powershell
# Preview both ecosystems; writes nothing:
php artisan scaffold:sync-dependencies

# Preview frontend requirements only:
php artisan scaffold:sync-dependencies --only=npm

# Apply reviewed, conflict-free frontend requirements:
php artisan scaffold:sync-dependencies --only=npm --apply

# Explicitly add a direct application dependency to the shared manifest:
php artisan scaffold:sync-dependencies --only=npm --include=npm:some-package --apply

# Explicitly remove an existing shared requirement:
php artisan scaffold:sync-dependencies --remove=php:vendor/package --apply
```

The command reads application declarations and lockfiles. It updates only the local package's `frontend.json` and Composer dependency sections. It never writes into an installed vendor copy, changes application manifests or lockfiles, runs installs/audits/builds/tests/migrations, or performs Git operations.

To exclude the current application-only PHP and npm packages from future reports, create a baseline:

```powershell
# Preview which packages are currently absent from the shared manifests:
php artisan scaffold:sync-dependencies --baseline-exclusions

# Save the reviewed exclusions in the development application:
php artisan scaffold:sync-dependencies --baseline-exclusions --apply
```

This mode writes only `config/scaffold-dependencies.json`, preserving existing exclusions and leaving package requirements untouched. Commit that JSON file in the development application repository. Use `--only=npm` or `--only=php` to baseline one ecosystem. It cannot be combined with `--include` or `--remove`, and does not require lockfiles because it compares declarations only.

The file contains separate `exclude.npm` and `exclude.php` lists. Normal reports omit these packages. New packages installed after baselining remain candidates until deliberately included or excluded. To promote a previously excluded dependency, first remove its name from the JSON list, then use `--include`. Exclusions can also be supplied through `scaffold.dependency_sync.exclude` in the application's PHP configuration; the command reads those without rewriting that configuration. An explicit `--include` conflicts with an active exclusion. Explicit `--remove` still permits removing an already shared requirement.

Existing shared requirements are tracked automatically. New application-only dependencies are listed as candidates until explicitly included. Missing application dependencies are retained in the package unless explicitly removed. Existing package runtime/development classifications are preserved; new inclusions inherit the application's classification. Repeated `--include` and `--remove` options use `npm:name` or `php:vendor/name` to identify the ecosystem.

The preview shows package requirement, application requirement, resolved lockfile version, proposed package requirement, and result. Without `--promote-minimums`, lockfile-only updates are informational. A dependency tested at a newer resolved version does not automatically change the package's supported minimum.

If the application declares a broader range containing the package's range and the locked version satisfies both, the stricter package requirement is retained without a conflict. For example, package Fortify `^1.42`, application `^1.37.2`, and locked `v1.42.0` preserve `^1.42`. This is not interpreted as a request to downgrade.

Simple stable requirement changes can be applied. Incompatible downgrades, range-policy changes, major changes (or minor changes on 0.x), aliases, prereleases, and complex changed constraints still require manual review. Resolve conflicts or use `--only=npm` / `--only=php` to handle the ecosystems separately.

### Promote tested minimum versions explicitly

```powershell
# Preview raising existing shared range minimums to compatible locked versions:
php artisan scaffold:sync-dependencies --promote-minimums

# Write only after reviewing the Proposed column:
php artisan scaffold:sync-dependencies --promote-minimums --apply
```

For example, `^1.14.0` with locked `1.14.3` proposes `^1.14.3`. PHP versions lose their display-only `v` prefix. Existing range operators and upper bounds are preserved; exact pins (including Bootstrap's prerelease), aliases, and complex constraints are retained rather than automatically promoted. If a promotion would require changing the upper bound, it is reported for manual review. PHP platform requirements are not promoted from the PHP binary running the command. Missing direct application requirements, exclusions, and tooling exceptions remain unchanged.

The locked stable version must satisfy the retained package range; incompatible or missing locked versions block promotion. This flag promotes tested minimums, not verified security fixes. Test/build compatibility yourself before releasing higher requirements.

### Review transitive dependency and audit changes

Optional report inputs are read-only. Save an npm lockfile before changing application dependencies and save a modern npm audit report afterward, for example:

```powershell
Copy-Item package-lock.json storage/app/npm-lock.before.json
# Perform and verify your intended dependency updates in the application.
npm audit --json | Set-Content -Encoding utf8 storage/app/npm-audit.json

php artisan scaffold:sync-dependencies --only=npm --promote-minimums --previous-npm-lock=storage/app/npm-lock.before.json --audit-report=storage/app/npm-audit.json
```

The sync command never runs `npm audit` itself. Supplying `--audit-report` reads npm audit JSON with `auditReportVersion: 2`, showing findings, current locked versions, reported fixes, and which shared dependency chains reach affected installed nodes. `--previous-npm-lock` compares transitive versions and paths in those chains, including nested installed copies. Either input can be used independently; both require the npm ecosystem and cannot be combined with exclusion baselining.

Tracing follows installed runtime, optional, and peer dependency edges. Findings not traced to shared roots remain visible as application-only/untraced findings. Linked packages may require manual investigation. Reports may be stale: paths missing from the current lockfile are flagged, but the tool does not rerun advisories or assert that changed versions are patched. Generate a fresh audit yourself to check current findings. No transitive dependency is promoted to a direct requirement, no audit fix is applied, and no override is copied automatically.

The npm lockfile must have a root entry matching `package.json`; additions and changes must have a compatible resolved version (except PHP platform requirements). Composer lockfile versions are shown and checked for proposed stable requirements; this is not a full Composer dependency solver or lockfile freshness check. All input files are checked again before writes, and write failures trigger restoration of already-written manifests.

Intentional exceptions are configured under `scaffold.dependency_sync.ignore`. Vite and Vite Plus are excluded by default because the development app's tooling differs from fresh consumers. npm overrides are reported but not copied. Review override policies and transitive remediation separately from direct minimum promotion.

After synchronization, review `git -C packages/scaffold diff`, verify the package in development and a clean consumer, then commit and release it. Consumers still need the package update and frontend dependency synchronization described in the package README.

