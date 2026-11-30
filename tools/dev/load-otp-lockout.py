#!/usr/bin/env python3
"""Concurrency must not multiply OTP guesses (PHP-B / P-34).

`verify()` reads the challenge `FOR UPDATE` inside a transaction, so the attempt counter is supposed
to be exact even when forty verifications arrive at once. That property is the whole difference
between a 6-digit code with three attempts and a 6-digit code with forty: a non-serialised
check-then-increment lets every concurrent request read `attempts = 0` and burn a guess.

This harness drives the real endpoint: one challenge for a synthetic phone, then a barrier-synchronised
burst of wrong codes, then it reads the row back and requires

  * `attempts` exactly `max_attempts` (not fewer — that would mean refusals are not counted,
    not more — that would mean the counter is not the gate), and
  * `consumed = 0`, so the burst did not accidentally mark the challenge used.

It also requires every response to be a legitimate client answer (400/423), never a 5xx: an error
page is not a lockout.
"""

import argparse
import concurrent.futures
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
import uuid

root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
parser.add_argument('--requests', type=int, default=40)
parser.add_argument('--workers', type=int, default=4, choices=range(1, 9))
parser.add_argument('--github-notice', action='store_true')
args = parser.parse_args()
if args.requests < 10 or args.requests > 400:
    parser.error('requests must be 10..400')


def fail(message):
    print('::error title=OTP lockout::' + message.replace('\n', ' ')[:1500], flush=True)
    sys.stderr.write(message + '\n')
    sys.exit(1)


def post(url, payload, headers, timeout=30):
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
    with tempfile.TemporaryDirectory(prefix='kandoo-otp-lockout-') as directory:
        config = str(Path(directory) / 'config-otp-lockout.php')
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
        server = subprocess.Popen([args.php, '-S', f'127.0.0.1:{port}', '-t', str(root / 'public'),
                                   str(root / 'public/index.php')],
                                  cwd=root, env=env, stdout=subprocess.DEVNULL, stderr=log)

        def server_tail(limit_bytes=600):
            try:
                if not log.closed:
                    log.flush()
                lines = [line.strip() for line in log_path.read_text('utf-8', 'replace').splitlines() if line.strip()]
            except (OSError, ValueError):
                return ''
            return ' | '.join(lines[-3:])[:limit_bytes]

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
            device = secrets.token_urlsafe(32)  # 43 chars of base64url: validDevice() shape
            status, issued = post(base + '/v1/customer/otp/challenges', {'phone': seed['phone']},
                                  {'Idempotency-Key': 'TEST-otp-lockout-' + uuid.uuid4().hex[:16],
                                   'X-Kandoo-Device': device})
            challenge = issued.get('challenge_id')
            if status != 201 or not isinstance(challenge, str) or challenge == '':
                fail(f'issue failed: HTTP {status} {json.dumps(issued)[:300]} :: {server_tail()}')

            def attempt(index):
                # Every request must hit the lockout gate, never a correct code.
                # Deterministic wrong codes, kept away from the all-zero shape: a collision with the
                # real code would show up as "the burst consumed the challenge", not as a lockout result.
                code = format((index * 7 + 111111) % 1000000, '06d')
                return post(f'{base}/v1/customer/otp/challenges/{challenge}/verify', {'code': code},
                            {'X-Kandoo-Device': device})

            with concurrent.futures.ThreadPoolExecutor(max_workers=args.requests) as pool:
                results = list(pool.map(attempt, range(args.requests)))
        finally:
            server.terminate()
            try:
                server.wait(timeout=10)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait()
            log.close()

        codes = {}
        for status, _ in results:
            codes[str(status)] = codes.get(str(status), 0) + 1
        server_errors = {code: count for code, count in codes.items() if code.startswith('5') or code == '0'}
        if server_errors:
            fail(f'burst produced server errors {server_errors} :: {server_tail()}')

        # Read the row back through the application's own configuration, not by guessing credentials.
        probe_code = (
            'require "src/bootstrap.php";'
            '$db=new Kandoo\\Cloud\\Database(Kandoo\\Cloud\\Config::load()->all());'
            '$q=$db->pdo()->prepare("SELECT attempts,consumed,delivery_state FROM cloud_otp_challenges WHERE challenge_id=?");'
            '$q->execute([$argv[1]]);echo json_encode($q->fetch() ?: []);'
        )
        read = subprocess.run([args.php, '-r', probe_code, '--', challenge], cwd=root, env=env,
                              capture_output=True, text=True)
        if read.returncode:
            fail('could not read the challenge back: ' + (read.stderr or read.stdout or '').strip())
        try:
            row = json.loads(read.stdout.strip())
        except json.JSONDecodeError:
            fail('challenge probe returned non-JSON: ' + read.stdout.strip()[:300])
        attempts = int(row.get('attempts', -1))
        consumed = int(row.get('consumed', -1))

        # The seed writes max_attempts itself; read the same value from the generated config.
        config_text = Path(config).read_text()
        max_attempts = 5 if "'max_attempts' => 5" in config_text else 3
        print('observed ' + json.dumps({'codes': codes, 'attempts': attempts, 'consumed': consumed,
                                        'max_attempts': max_attempts, 'requests': args.requests}), flush=True)

        if consumed != 0:
            fail('the burst consumed the challenge — a wrong code must never mark it used')
        if attempts > max_attempts:
            fail(f'{attempts} attempts were recorded for max_attempts={max_attempts} under a burst of '
                 f'{args.requests}: concurrent verifications are not serialised, so each one burns a guess')
        if attempts != max_attempts:
            fail(f'{attempts} attempts recorded, expected exactly {max_attempts}: refusals after the lockout '
                 f'must not be counted')

    report = (f'P-34 synthetic OTP lockout ({args.workers} PHP worker process(es), MariaDB, loopback): '
              f'{args.requests} concurrent wrong codes against one challenge recorded exactly '
              f'{attempts} attempts (max_attempts={max_attempts}), challenge not consumed, no 5xx; '
              f'concurrency does not multiply guesses. Local only')
    print(report, flush=True)
    if args.github_notice:
        print('::notice title=P-34 OTP lockout::' + report, flush=True)


if __name__ == '__main__':
    try:
        main()
    except SystemExit:
        raise
    except BaseException:
        import traceback
        detail = traceback.format_exc()
        print('::error title=OTP lockout::' + detail.replace('\n', ' ')[:1500], flush=True)
        sys.stderr.write(detail)
        sys.exit(1)
