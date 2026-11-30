#!/usr/bin/env python3
"""A client cannot choose its own rate-limit bucket (PHP-B / P-34).

`PeerAddress` resolves the client from `X-Forwarded-For` only when the direct peer is a trusted
proxy, and then takes the right-most entry that is not itself a trusted proxy — the entry the proxy
appended, not the entries the client wrote. The unit tests pin that function; this pins the wiring:
the limiter itself is fed from it, through HTTP, with a real burst.

Scenario: the Cloud sits behind one reverse proxy (the direct peer is trusted, exactly what nginx
with `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for` produces). Forty clients arrive
with a *different forged entry on the left* of each header and the same real client address on the
right. If the limiter ever keyed on a client-controlled value, every request would land in a fresh
bucket and all forty would be served. Exactly the configured budget may be served.

The convention is only safe with a proxy that *appends*: a proxy that prepends client data would put
client-controlled text in the position we trust, and must be configured to overwrite instead.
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

root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
parser.add_argument('--workers', type=int, default=4, choices=range(1, 9))
parser.add_argument('--github-notice', action='store_true')
args = parser.parse_args()

REAL_CLIENT = '203.0.113.7'  # TEST-NET-3: documentation range, never a real host


def fail(message):
    print('::error title=proxy spoof::' + message.replace('\n', ' ')[:1500], flush=True)
    sys.stderr.write(message + '\n')
    sys.exit(1)


def main():
    with tempfile.TemporaryDirectory(prefix='kandoo-proxy-spoof-') as directory:
        config = str(Path(directory) / 'config-proxy-spoof.php')
        seeded = subprocess.run([args.php, str(root / 'tools/dev/load-customer-seed.php'), config, '0',
                                 'limit-proxy'],
                                cwd=root, capture_output=True, text=True)
        if seeded.returncode:
            fail('seed failed: ' + ((seeded.stderr or seeded.stdout or '').strip() or 'no output'))
        seed = json.loads(seeded.stdout.strip().splitlines()[-1])
        limit = seed.get('public_limit')
        token = seed.get('public_token')
        if not isinstance(limit, int) or limit < 1 or not isinstance(token, str) or token == '':
            fail('seed did not return a budget and a public token')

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

        def hit(index):
            # Different forged value on the left every time; the real client is what the proxy appended.
            forged = f'{secrets.randbelow(256)}.{secrets.randbelow(256)}.0.1'
            request = urllib.request.Request(
                f'http://127.0.0.1:{port}/i/{token}', method='GET',
                headers={'X-Forwarded-For': f'{forged}, {REAL_CLIENT}'})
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
            with concurrent.futures.ThreadPoolExecutor(max_workers=burst) as pool:
                results = list(pool.map(hit, range(burst)))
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
        fail(f'{served} of {burst} requests were served with a budget of {limit} while every request carried '
             f'a different X-Forwarded-For prefix — the client is choosing its own bucket')
    if refused != burst - limit:
        fail(f'expected {burst - limit} refusals, saw {refused}')

    report = (f'P-34 synthetic proxy spoof ({args.workers} PHP worker process(es), MariaDB, loopback): '
              f'direct peer trusted as a proxy, budget={limit}/min, {burst} concurrent requests, each with '
              f'a different forged X-Forwarded-For prefix and the same appended client address → exactly '
              f'{served} served and {refused} refused 429; the header did not mint new buckets. Local only')
    print(report, flush=True)
    if args.github_notice:
        print('::notice title=P-34 proxy spoof::' + report, flush=True)


if __name__ == '__main__':
    try:
        main()
    except SystemExit:
        raise
    except BaseException:
        import traceback
        detail = traceback.format_exc()
        print('::error title=proxy spoof::' + detail.replace('\n', ' ')[:1500], flush=True)
        sys.stderr.write(detail)
        sys.exit(1)
