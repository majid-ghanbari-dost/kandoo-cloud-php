#!/usr/bin/env python3
"""A stolen session cannot buy more reads by changing address (PHP-B / P-34).

The customer API applies two independent claims per read: one keyed on the client address, one keyed
on the session bearer. The per-peer claim is the obvious one; the session claim is what survives an
attacker who has the bearer and a rotating supply of addresses (a proxy pool, a botnet, a mobile
network). If only the peer claim existed, that attacker would get `limit × addresses` reads.

Scenario: the direct peer is a trusted reverse proxy (so the address comes from the header), the
per-peer budget is far above the traffic, the per-session budget is 10, and forty concurrent requests
arrive with the SAME bearer and FORTY DIFFERENT client addresses. Exactly ten may be served.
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
    print('::error title=session rotation::' + message.replace('\n', ' ')[:1500], flush=True)
    sys.stderr.write(message + '\n')
    sys.exit(1)


def main():
    with tempfile.TemporaryDirectory(prefix='kandoo-session-rotate-') as directory:
        config = str(Path(directory) / 'config-session-rotate.php')
        seeded = subprocess.run([args.php, str(root / 'tools/dev/load-customer-seed.php'), config, '1000',
                                 'limit-read'],
                                cwd=root, capture_output=True, text=True)
        if seeded.returncode:
            fail('seed failed: ' + ((seeded.stderr or seeded.stdout or '').strip() or 'no output'))
        seed = json.loads(seeded.stdout.strip().splitlines()[-1])
        limit = seed.get('session_limit')
        token = seed.get('token')
        if not isinstance(limit, int) or limit < 1 or not isinstance(token, str) or token == '':
            fail('seed did not return a session budget and a bearer')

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
            try:
                if not log.closed:
                    log.flush()
                lines = [line.strip() for line in log_path.read_text('utf-8', 'replace').splitlines() if line.strip()]
            except (OSError, ValueError):
                return ''
            return ' | '.join(lines[-3:])[:limit_bytes]

        def read(index):
            # Distinct client address per request (TEST-NET-2), same bearer: address rotation only.
            address = f'198.51.100.{(index % 250) + 1}'
            request = urllib.request.Request(
                f'http://127.0.0.1:{port}/v1/customer/invoices', method='GET',
                headers={'Authorization': f'Bearer {token}', 'X-Forwarded-For': address})
            try:
                with urllib.request.urlopen(request, timeout=30) as response:
                    response.read()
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
            with concurrent.futures.ThreadPoolExecutor(max_workers=burst) as pool:
                results = list(pool.map(read, range(burst)))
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
    served = codes.get('200', 0)
    refused = codes.get('429', 0)
    other = {code: count for code, count in codes.items() if code not in ('200', '429')}
    print('observed ' + json.dumps({'codes': codes, 'limit': limit, 'burst': burst}), flush=True)

    if other:
        fail(f'unexpected responses {other} :: server log: {server_tail()}')
    if served != limit:
        fail(f'{served} reads were served with a per-session budget of {limit} while every request used a '
             f'different client address — the session claim is not binding')
    if refused != burst - limit:
        fail(f'expected {burst - limit} refusals, saw {refused}')

    report = (f'P-34 synthetic session rotation ({args.workers} PHP worker process(es), MariaDB, loopback): '
              f'per-session budget={limit}/min, per-peer budget=1000/min, {burst} concurrent reads with the '
              f'SAME bearer and {burst} DIFFERENT client addresses → exactly {served} served and {refused} '
              f'refused 429; rotating the address does not multiply a stolen session. Local only')
    print(report, flush=True)
    if args.github_notice:
        print('::notice title=P-34 session rotation::' + report, flush=True)


if __name__ == '__main__':
    try:
        main()
    except SystemExit:
        raise
    except BaseException:
        import traceback
        detail = traceback.format_exc()
        print('::error title=session rotation::' + detail.replace('\n', ' ')[:1500], flush=True)
        sys.stderr.write(detail)
        sys.exit(1)
