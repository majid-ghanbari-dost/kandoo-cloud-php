# Q-REVIEW-PR27 — local-kit Windows smoke: one flakiness risk, one cost note

**Resolution:** PR #33 switched the native listener test to an OS-selected ephemeral port and retained production port 8080; [Windows CI 46285843642](https://github.com/majid-ghanbari-dost/kandoo-cloud-php/actions/runs/46285843642) passed. Workflow filtering was not applied because required-check configuration is not visible to this integration; the original review follows.

PHP-B pair review of the newest merged PR of another lane in this repo (PR #27, "P-20b: exercise
local kit on Windows PowerShell 5.1", merge `30656ab`'s parent line, run 46260926753). Read-only;
the files belong to the local-kit lane (PM-32), so this is filed, not edited.

## 1. Fixed port 8080 makes the native smoke flaky on a shared runner (real defect)

`tests/LocalKit/demo-windows-native-smoke.ps1` binds `127.0.0.1:8080` to prove the launcher's guard
rejects a busy port. If anything else on the Windows runner already holds 8080, `$listener.Start()`
throws a socket exception **before** the assertion, so the job fails with "address already in use"
and the log says nothing about the guard. On a hosted runner that is unlikely but not impossible,
and a red Windows job costs more to triage than the check is worth.

Suggested fix (small): inside the smoke, first call `Get-NetTCPConnection -State Listen
-LocalPort 8080` and, if a foreign listener exists, print a clear `SKIP` line and exit 0 — the
guard's behaviour is already covered by the mocked test, so a skip loses nothing. The alternative
(parameterising the port through `Assert-DemoWebPortAvailable`) touches the launcher for a test's
benefit, which I would not do.

## 2. Cost note, not a bug

`.github/workflows/local-kit-windows.yml` runs on **every** `pull_request` to `main` plus `main`
pushes, while `ci.yml` already runs `tests/LocalKit/demo-windows-smoke.ps1` on the Linux job. The
Windows job is worth keeping for the native listener check, but a `paths:` filter
(`bin/demo-windows.ps1`, `bin/demo-setup.php`, `tests/LocalKit/**`) would keep the same coverage on
the PRs that can actually change it, without a Windows runner on every docs-only PR.

## Not claimed

I did not run either workflow on Windows; this is a reading of the diff plus the failure modes of
`TcpListener.Start()` and `windows-latest` port occupancy. No claim is made about the lane's
correctness beyond these two points.
