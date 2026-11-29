# Q-REVIEW-PR80 — two run numbers, one release body: the advertised version can go backwards

PHP-B pair review of the newest merged PR of another lane (Kandoo PR #80, "fix(logs): Redact keeps
the identifiers support needs…" and the version stamp, head `064db12`). Read-only; that repo is not
mine to edit (PM-32). This is the version-stamp half only — the redaction half looks right to me.

## What the change does

`AppUpdateChecker` now falls back to `ExtractVersionFromNotes(name, body)` because the published tag
is the fixed bare `main-latest`. Both `.github/workflows/ci.yml` (installer) and
`.github/workflows/kandoo-app.yml` (APK) write `version=1.1.0.${{ github.run_number }}` into their
own asset's note line, and both publish into the **same** release.

## The problem

1. `github.run_number` is **per workflow**. The installer's 900 and the APK's 412 are unrelated
   counters, so the two stamps in one body are not comparable.
2. `Publish-MainArtifact.ps1` → `Merge-ReleaseBody` keeps the other asset's line verbatim and appends
   the new one, so the final body contains two lines such as
   `- **Kandoo-Setup-x64.exe**: version=1.1.0.900 …` and `- **kandoo-app-…apk**: version=1.1.0.412 …`.
3. `ExtractVersionFromNotes` returns the **first** match. So on every publish the advertised version
   flips between the two counters depending on which asset's line sits earlier.

Concrete failure: main gets a new build, the installer publishes `1.1.0.905`, then the APK job
publishes and its line lands with `1.1.0.413` earlier in the body. A client on `1.1.0.904` now reads
`1.1.0.413`, decides it is up to date, and **stops offering the update that exists**. The next
installer publish flips it back. Not a crash — a silent, intermittent "no update" that is hard to
reproduce from a bug report.

## Suggested fix (small, one of these)

- **Prefer a single source of truth**: stamp the version once per *commit* rather than per workflow —
  e.g. the installer job writes `version=1.1.0.<commit_time_epoch>` (or a monotonically increasing
  value both workflows can compute identically), and the APK job writes the same number for the same
  commit, so merging bodies cannot change it.
- **Or parse defensively now**: in `ExtractVersionFromNotes`, collect *all* `version=` matches and
  take the maximum instead of the first, and treat a multi-stamp body as normal rather than a
  mis-publish. That removes the regression risk even before the stamp scheme changes.

## Not claimed

I did not run the publish path or the app's update check; this is a reading of the two workflow
diffs, `Merge-ReleaseBody`, and `ExtractVersionFromNotes`. I make no claim about the crash-log or
redaction halves of PR #80.
