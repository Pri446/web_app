# Laravel 10 dependency security updates — review candidate

## Status and scope

This branch is based on `v2.8.1-laravel-upgrade`. It prepares selected dependency security updates while retaining Laravel 10 and Mix 6. It is **not ready for production deployment or an all-clear security claim**. The code/manifest edits are present; installation, frontend resolution, builds, and functional QA remain incomplete.

The root `composer.lock` and `package-lock.json` are deliberately excluded from this change at the project owner's instruction. They retain the old resolution and do not match the edited requirements. `composer install` and `npm ci` against those existing locks are not a valid way to deploy this candidate.

## Included source changes

| File | Change |
|---|---|
| [composer.json](../../composer.json) | Raise the Dompdf wrapper to `^3.1.2`; explicitly require Dompdf `^3.1.6` and CommonMark `^2.12.0`; retain Laravel major 10 with minimum `^10.50.5`. Sanctum `^3.2` is preserved. |
| [package.json](../../package.json) | Raise lodash to `^4.18.1`, PostCSS to `^8.5.35`, resolve-url-loader to `^5.0.0`, Moment to `^2.31.0`, SweetAlert2 to `^11.26.42`, and Swiper to `^12.2.0`. Add direct Webpack `^5.114.4` and bs-custom-file-input `^1.3.4` requirements. Align nested Moment through the `$moment` override. |
| [resources/js/app.js](../../resources/js/app.js) | Import the Swiper bundle through its supported entry point, expose `window.Swiper`, and import the explicitly declared file-input package instead of AdminLTE's nested copy. |
| [resources/sass/app.scss](../../resources/sass/app.scss) | Update the Swiper stylesheet path to match the selected package layout; compilation remains unverified. |

No PHP controller, PDF template, database migration, API contract, mobile code, Node/npm runtime, Docker definition, or Mix-to-Vite migration is included. Existing Laravel 10 compatibility changes remain in the base branch.

## Evidence collected

The following results were recorded on 28 December 2026 during this work; they are not proof of production state or current GitHub alert closure.

| Check | Result |
|---|---|
| Baseline Composer audit | 47 advisories across five packages: Dompdf 6, Laravel framework 35, serializable-closure 1, Carbon 4, CommonMark 1. |
| Isolated Composer resolution | Completed with `--no-install --no-scripts`, updating the selected PDF/Markdown packages and their required dependencies. Laravel stayed at `v10.50.5`. The resolver reported 40 remaining advisories across three packages. |
| Resolved PHP candidate | Dompdf wrapper `v3.1.2`, Dompdf `v3.1.6`, CommonMark `2.12.0`, CSS parser `v9.5.0`, and replacement Dompdf font/SVG libraries `1.0.2`. Not installed or functionally tested. |
| Baseline npm audit | 69 vulnerable package entries: 7 critical, 30 high, 23 moderate, 9 low. Entries include dependency propagation and are not a count of distinct CVEs. |
| npm candidate resolution | Interrupted/unverified; logged an AdminLTE/Bootstrap Switch peer warning involving Bootstrap 3 versus the application's Bootstrap 4. No completed post-change npm audit or production build is available. |
| Manifest/static checks | Both JSON manifests parse; Laravel 10 and Mix requirements are retained; `git diff --check` passes. Composer validates the manifest with warnings about the old locks and the existing exact Box/Spout requirement. |
| Root locks | Unchanged. Their omission is a release constraint, not evidence that alerts are resolved. |
| Functional QA/deployment | Not performed for this candidate. |

The generated candidate locks, audit logs, caches, and staging folders used for investigation are local working evidence and are not included in this branch's commit.

## Unresolved findings

The isolated PHP candidate still reports 35 framework advisories, one serializable-closure advisory, and four Carbon advisories. The current Laravel 10 dependency graph requires closure `^1.3` and Carbon `^2.67`; the audited fixed versions require newer major lines. No incompatible versions were forced and no advisories were ignored or suppressed. A separate supported-framework upgrade assessment remains necessary.

Composer also reports Box/Spout and LaravelCollective HTML as abandoned. Their replacement is outside this candidate. Remaining npm/Mix/AdminLTE findings require a completed candidate resolution and a fresh audit; the baseline's seven critical entries must not be described as cleared.

Laravel 10 security support ended on 4 February 2025. Retaining Laravel 10 preserves the requested compatibility scope but does not establish a supported long-term security baseline. Source: [Laravel support policy](https://laravel.com/docs/10.x/releases#support-policy).

## Required before merge/release

1. In an isolated build directory, resolve/install the intended PHP and npm package sets using the reviewed manifests. Inspect all resulting dependency changes. Do not use stale root locks or hide peer errors with forced installation as acceptance evidence.
2. Retain the approved exact generated dependency resolution outside Git under the owner's lock-file restriction. Use that same resolution to produce the tested release artifact; do not re-resolve packages directly on production.
3. Complete npm resolution and collect fresh Composer/npm audit reports. Review remaining advisories explicitly. The no-lockfile-change restriction can leave repository alerts open because the committed resolution remains old; repository alert state and deployed inventory need separate verification.
4. Run the production Mix build and check tables, filters, date inputs, file-input labels, alerts, sliders, styles, fonts, icons, and browser console/network errors.
5. Test existing/new authentication tokens, maps/spatial exports, dates, charts, application/monthly/KPI/CWIS PDFs, and any Excel-to-PDF workflow. Existing PDF routes use Snappy; upgrading Dompdf does not prove those routes or previous PDF failures are fixed.
6. Record QA results and the release decision for remaining risk. Promote only the same tested artifact through staging to production. Do not merge merely because the manifests parse or PHP dependency resolution succeeded.

## Rollback and review boundary

Before any later release, preserve the previous working application/assets and exact dependency record. Restore that complete tested artifact if a regression occurs; no database rollback is introduced by these edits. Returning to older vulnerable packages is temporary recovery.

Review this branch against `v2.8.1-laravel-upgrade`, not against an older Laravel baseline. The Node/PHP maintenance AMC report, report exports, lock files, and temporary directories are not part of this dependency change.
