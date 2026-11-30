#!/usr/bin/env python3
"""The rate limiter must be EXACT under a burst, not merely present (PHP-B / P-34).

Unit tests prove the claim is conditional-update shaped; this proves it from outside the process
with four workers racing for the same bucket. A burst is the only moment when a non-atomic claim
shows itself: two requests reading `hits = limit - 1` both get through, and the shop's protection is
"about ten" instead of ten.

Asserted: with a budget of N and a burst of 4N concurrent requests from one peer, exactly N are
served and 3N are refused with 429 + Retry-After, no request returns 5xx, and a follow-up request
after the burst is still refused (the bucket is not reset by refusals).
"""

import argparse
import concurrent.futures
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
parser.add_argument('--workers', type=int, default=4, choices=range(1, 9))
parser.add_argument('--github-notice', action='store_true')
args = parser.parse_args()


def fail(message):
    print('::error title=public burst limit::' + message.replace('\n', ' ')[:1500], flush=True)
    sys.stderr.write(message + '\n')
    sys.exit(1)


def main():


    with tempfile.TemporaryDirectory(prefix='kandoo-public-limit-') as directory:
        config = str(Path(directory) / 'config-public-limit.php')
        seeded = subprocess.run([args.php, str(root / 'tools/dev/load-customer-seed.php'), config, '0', 'limit'],
                                cwd=root, capture_output=True, text=True)
        if seeded.returncode:
            fail('seed failed: ' + ((seeded.stderr or seeded.stdout or '').strip() or 'no output'))
        seed = json.loads(seeded.stdout.strip().splitlines()[-1])
        limit = seed.get('public_limit')
        token = seed.get('public_token') or seed.get('token')
        if not isinstance(limit, int) or limit < 1 or not isinstance(token, str) or token == '':
            fail('seed did not return a budget and a token')

        env = os.environ.copy()
        env['KANDOO_CONFIG'] = config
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
            # Called from failure paths, sometimes after the server (and the log handle) is closed.
            try:
                if not log.closed:
                    log.flush()
                lines = [line.strip() for line in log_path.read_text('utf-8', 'replace').splitlines() if line.strip()]
            except (OSError, ValueError):
                return ''
            return ' | '.join(lines[-3:])[:limit_bytes]

        def hit():
            request = urllib.request.Request(f'http://127.0.0.1:{port}/i/{token}', method='GET')
            try:
                with urllib.request.urlopen(request, timeout=30) as response:
                    return response.status, response.headers.get('Retry-After')
            except urllib.error.HTTPError as exc:
                exc.read()
                return exc.code, exc.headers.get('Retry-After')
            except OSError as exc:
                return f'error: {exc}', None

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

            burst = limit * 4
            started = time.perf_counter()
            with concurrent.futures.ThreadPoolExecutor(max_workers=burst) as pool:
                results = list(pool.map(lambda _: hit(), range(burst)))
            elapsed = time.perf_counter() - started
            after = hit()
        finally:
            server.terminate()
            try:
                server.wait(timeout=10)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait()
            log.close()

        codes = {}
        retry_missing = 0
        for status, retry_after in results:
            codes[str(status)] = codes.get(str(status), 0) + 1
            if status == 429 and not retry_after:
                retry_missing += 1
        served = codes.get('200', 0)
        refused = codes.get('429', 0)
        other = {code: count for code, count in codes.items() if code not in ('200', '429')}

        print('observed ' + json.dumps({'codes': codes, 'after': after[0], 'limit': limit}), flush=True)
        if other:
            fail(f'burst produced unexpected responses {other} :: server log: {server_tail()}')
        if served != limit:
            fail(f'budget {limit} but {served} of {burst} concurrent requests were served — the claim is not '
                 f'exact under contention ({refused} refused)')
        if refused != burst - limit:
            fail(f'expected {burst - limit} refusals, saw {refused}')
        if retry_missing:
            fail(f'{retry_missing} refusals had no Retry-After header')
        if after[0] != 429:
            fail(f'request after the burst answered {after[0]}, so refusals are resetting the bucket')

        report = (f'P-34 synthetic public burst ({args.workers} PHP worker process(es), MariaDB, loopback): '
                  f'budget={limit}/min, {burst} concurrent requests from one peer → exactly {served} served and '
                  f'{refused} refused 429 with Retry-After, zero 5xx, and a follow-up request still refused; '
                  f'wall={elapsed:.2f}s. Local only: proves the claim is exact under contention, not production capacity')
        print(report, flush=True)
        if args.github_notice:
            print('::notice title=P-34 public burst limit::' + report, flush=True)


if __name__ == '__main__':
    # A harness that dies with a bare traceback gives the failing step no annotation to read; the
    # run then says only "exit code 1" (exactly what happened on the first attempt of this one).
    try:
        main()
    except SystemExit:
        raise
    except BaseException:
        import traceback
        detail = traceback.format_exc()
        print('::error title=public burst limit::' + detail.replace('\n', ' ')[:1500], flush=True)
        sys.stderr.write(detail)
        sys.exit(1)
