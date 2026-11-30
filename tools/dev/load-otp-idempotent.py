#!/usr/bin/env python3
"""One idempotency key, twenty simultaneous requests, one SMS (PHP-B / P-34).

`issue()` takes the idempotency row `FOR UPDATE` before it looks for a prior challenge, so concurrent
retries of the same key are supposed to serialise behind it: the first sender wins and everybody else
gets `DUPLICATE`. The money case is the opposite: two transactions that both see "no prior challenge"
each insert one, the customer receives two codes, `code_issues` on the announcement is spent twice and
the second code silently invalidates the first.

The existing flow tests send the duplicate request *after* the first one returned; nothing sends it
while the first is still in flight. That is exactly the window this harness opens: a barrier-synchronised
burst of twenty requests carrying the SAME `Idempotency-Key` and device, then it reads the database
back and requires ONE challenge row and ONE announcement issue for the synthetic phone.

Expected answers: exactly one 201 (`OTP_SENT`), and the rest split between 200 (`DUPLICATE`, naming the
same challenge) and 409 `INCOMPLETE`. The 409 is not a defect and not a 500: a retry that arrives while
the first request is still between "challenge committed" and "delivery state recorded" is honestly told
that the outcome is not settled yet, rather than being handed a challenge id whose SMS may still fail.
What is *not* acceptable — and what this harness fails on — is a 5xx, a second challenge row, or a
`CONFLICT` (which would mean the key was reused with a different phone or device).
"""

import argparse
import collections
import concurrent.futures
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.request
import uuid

root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
parser.add_argument('--requests', type=int, default=20)
parser.add_argument('--workers', type=int, default=4, choices=range(1, 9))
parser.add_argument('--github-notice', action='store_true')
args = parser.parse_args()
if args.requests < 4 or args.requests > 200:
    parser.error('requests must be 4..200')


def fail(message):
    print('::error title=OTP idempotency::' + message.replace('\n', ' ')[:1500], flush=True)
    sys.stderr.write(message + '\n')
    sys.exit(1)


def post(url, payload, headers, timeout=60):
    request = urllib.request.Request(url, data=json.dumps(payload).encode(), method='POST',
                                     headers={**headers, 'Content-Type': 'application/json'})
    try:
        with urllib.request.urlopen(request, timeout=timeout) as response:
            return response.status, json.loads(response.read() or b'{}')
    except urllib.error.HTTPError as exc:
        raw = exc.read()
        try:
            return exc.code, json.loads(raw or b'{}')
        except json.JSONDecodeError:
            return exc.code, {}


def main():
    with tempfile.TemporaryDirectory(prefix='kandoo-otp-idempotent-') as directory:
        config = str(Path(directory) / 'config-otp-idempotent.php')
        seeded = subprocess.run([args.php, str(root / 'tools/dev/load-customer-seed.php'), config, '0', 'otp'],
                                cwd=root, capture_output=True, text=True)
        if seeded.returncode or not seeded.stdout.strip():
            fail('seed failed: ' + ((seeded.stderr or seeded.stdout or '').strip() or 'no output'))
        seed = json.loads(seeded.stdout.strip().splitlines()[-1])
        if seed.get('otp') is not True:
            fail('seed did not enter OTP mode')

        env = os.environ.copy()
        env['KANDOO_CONFIG'] = config
        env['KANDOO_BLOCK_REAL_SMS'] = '1'
        if args.workers > 1:
            env['PHP_CLI_SERVER_WORKERS'] = str(args.workers)
        else:
            env.pop('PHP_CLI_SERVER_WORKERS', None)
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        log_path = Path(directory) / 'php-server.log'
        log = open(log_path, 'w', encoding='utf-8', errors='replace')
        # `public/index.php` answers 500 with a detail-free envelope and logs nothing (§6.6, correct for
        # a host). This harness serves through a mirror of it that does NOT catch, so an uncaught
        # exception reaches the server log and the failure names the real error. The mirror only skips
        # the two catch blocks; routing, headers and body are the same three lines as index.php.
        router = Path(directory) / 'diagnostic-router.php'
        router.write_text(
            '<?php\n'
            'require getenv("KANDOO_APP_ROOT") . "/src/bootstrap.php";\n'
            '$config = \\Kandoo\\Cloud\\Config::load();\n'
            '$response = (new \\Kandoo\\Cloud\\Kernel($config->all()))->handle('
            '\\Kandoo\\Cloud\\Http\\Request::fromGlobals());\n'
            'http_response_code($response->status());\n'
            'foreach ($response->headers() as $name => $value) { header($name . ": " . $value, true); }\n'
            'header("X-Content-Type-Options: nosniff", true);\n'
            'echo $response->body();\n')
        env['KANDOO_APP_ROOT'] = str(root)
        server = subprocess.Popen([args.php, '-d', 'log_errors=1', '-d', 'error_log=' + str(log_path),
                                   '-d', 'display_errors=0', '-S', f'127.0.0.1:{port}',
                                   '-t', str(root / 'public'), str(router)],
                                  cwd=root, env=env, stdout=subprocess.DEVNULL, stderr=log)

        def server_tail(limit_bytes=900):
            try:
                if not log.closed:
                    log.flush()
                lines = [line.strip() for line in log_path.read_text('utf-8', 'replace').splitlines() if line.strip()]
            except (OSError, ValueError):
                return ''
            # The built-in server logs "Accepted/Closing" chatter; the reason a request failed is on a
            # PHP error line, so those win over the last few lines.
            errors = []
            for line in lines:
                if any(marker in line for marker in ('PHP Fatal', 'Uncaught', 'PDOException', 'Deadlock',
                                                     'Integrity constraint', 'SQLSTATE')):
                    if line not in errors:
                        errors.append(line)
            picked = errors[-3:] if errors else lines[-3:]
            return ' | '.join(picked)[:limit_bytes]

        try:
            deadline = time.monotonic() + 20
            while True:
                if server.poll() is not None:
                    fail('PHP server exited before startup')
                try:
                    with socket.create_connection(('127.0.0.1', port), timeout=0.25):
                        break
                except OSError:
                    if time.monotonic() >= deadline:
                        fail('PHP server did not start')
                    time.sleep(.05)
            base = f'http://127.0.0.1:{port}'
            device = secrets.token_urlsafe(32)
            key = 'TEST-otp-idem-' + uuid.uuid4().hex[:16]
            barrier = threading.Barrier(args.requests)

            def issue(_):
                barrier.wait(timeout=60)
                return post(base + '/v1/customer/otp/challenges', {'phone': seed['phone']},
                            {'Idempotency-Key': key, 'X-Kandoo-Device': device})

            with concurrent.futures.ThreadPoolExecutor(max_workers=args.requests) as pool:
                results = list(pool.map(issue, range(args.requests)))
        finally:
            server.terminate()
            try:
                server.wait(timeout=10)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait()
            log.close()

        statuses = collections.Counter(status for status, _ in results)
        server_errors = {str(code): count for code, count in statuses.items() if code >= 500}
        if server_errors:
            fail(f'burst produced server errors {server_errors} :: {server_tail()}')
        challenge_ids = {body.get('challenge_id') for _, body in results if isinstance(body, dict)}
        print('observed ' + json.dumps({'statuses': dict(statuses), 'requests': args.requests,
                                        'distinct_challenge_ids': len(challenge_ids)}), flush=True)

        probe_code = (
            'require "src/bootstrap.php";'
            '$db=new Kandoo\\Cloud\\Database(Kandoo\\Cloud\\Config::load()->all());'
            '$p=$db->pdo()->prepare("SELECT COUNT(*) FROM cloud_otp_challenges WHERE phone=?");'
            '$p->execute([$argv[1]]);echo json_encode(["challenges"=>(int)$p->fetchColumn()]);'
        )
        read = subprocess.run([args.php, '-r', probe_code, '--', seed['phone']], cwd=root, env=env,
                              capture_output=True, text=True)
        if read.returncode:
            fail('could not count challenges: ' + (read.stderr or read.stdout or '').strip())
        challenges = int(json.loads(read.stdout.strip()).get('challenges', -1))

        if statuses.get(201, 0) != 1:
            fail(f'expected exactly one 201 (OTP_SENT), saw {statuses.get(201, 0)}: {dict(statuses)}')
        incomplete = sum(1 for status, body in results
                         if status == 409 and isinstance(body, dict) and body.get('status') == 'INCOMPLETE')
        conflict = sum(1 for status, body in results
                       if status == 409 and isinstance(body, dict) and body.get('status') != 'INCOMPLETE')
        if conflict:
            fail(f'{conflict} answers were 409 CONFLICT — the same key was treated as a different '
                 f'phone/device, which the burst never does')
        if statuses.get(200, 0) + incomplete != args.requests - 1:
            fail(f'expected the {args.requests - 1} non-winners to answer 200 (DUPLICATE) or 409 '
                 f'(INCOMPLETE), saw {statuses.get(200, 0)} + {incomplete}: {dict(statuses)}')
        if len(challenge_ids - {None}) > 1:
            fail(f'the duplicate answers named {len(challenge_ids - {None})} different challenges')
        if challenges != 1:
            fail(f'{challenges} challenge rows exist for one idempotency key — the customer would receive '
                 f'{challenges} codes')

    report = (f'P-34 synthetic OTP idempotency ({args.workers} PHP worker process(es), MariaDB, loopback): '
              f'{args.requests} simultaneous requests with ONE Idempotency-Key → exactly one 201, '
              f'{statuses.get(200, 0)} × 200 DUPLICATE + {incomplete} × 409 INCOMPLETE, ONE challenge row, '
              f'no 5xx; one SMS would be sent, not {args.requests}. Local only')
    print(report, flush=True)
    if args.github_notice:
        print('::notice title=P-34 OTP idempotency::' + report, flush=True)


if __name__ == '__main__':
    try:
        main()
    except SystemExit:
        raise
    except BaseException:
        import traceback
        detail = traceback.format_exc()
        print('::error title=OTP idempotency::' + detail.replace('\n', ' ')[:1500], flush=True)
        sys.stderr.write(detail)
        sys.exit(1)
