#!/usr/bin/env python3
"""Synthetic load on the admin page (PHP-B / P-34, the last unmeasured path).

`docs/SECURITY-REVIEW-P34.md` still labels the admin path unknown. Every admin request pays a
`password_verify()` over the stored `PASSWORD_DEFAULT` hash — the point is not that the page is slow
but that the cost is BY DESIGN (a cheap verification would be a cheap brute-force target). This
measures it instead of guessing.

What it does NOT do: it never measures a wrong password (that path is a unit test, not a load test),
never raises `admin_rate_limit_per_minute` above the configurable maximum (1000), and never touches a
real admin account — the password and its hash exist only in a temporary config on this machine.

Local latency only: not plan-E1 capacity, not a security audit.
"""

import argparse
import base64
import concurrent.futures
import json
import math
import os
from pathlib import Path
import socket
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.request

root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
parser.add_argument('--concurrency', type=int, default=5, choices=range(1, 21))
parser.add_argument('--requests', type=int, default=50)
parser.add_argument('--github-notice', action='store_true')
args = parser.parse_args()
if args.requests < args.concurrency or args.requests > 400 or args.requests % args.concurrency:
    parser.error('requests must be a multiple of concurrency, from concurrency to 400')


def fail(message):
    print('::error title=admin load::' + message.replace('\n', ' ')[:900], flush=True)
    sys.stderr.write(message + '\n')
    sys.exit(1)


with tempfile.TemporaryDirectory(prefix='kandoo-admin-load-') as directory:
    config = str(Path(directory) / 'config-admin.php')
    seeded = subprocess.run([args.php, str(root / 'tools/dev/load-customer-seed.php'), config, '0', 'admin'],
                            cwd=root, capture_output=True, text=True)
    if seeded.returncode or not seeded.stdout.strip():
        fail('admin seed failed: ' + ((seeded.stderr or seeded.stdout or '').strip() or 'no output'))
    seed = json.loads(seeded.stdout.strip().splitlines()[-1])
    password = seed.get('admin_password')
    if seed.get('admin') is not True or not isinstance(password, str) or password == '':
        fail('seed did not enter admin mode')

    env = os.environ.copy()
    env['KANDOO_CONFIG'] = config
    # Enable the panel through the real CLI (it verifies the password against the hash first).
    enabled = subprocess.run([args.php, str(root / 'bin/admin.php'), 'enable'],
                             cwd=root, env=env, input=password, capture_output=True, text=True)
    if enabled.returncode:
        fail('could not enable the admin panel: ' + (enabled.stderr or enabled.stdout or '').strip())

    env.pop('PHP_CLI_SERVER_WORKERS', None)
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = probe.getsockname()[1]
    server = subprocess.Popen([args.php, '-S', f'127.0.0.1:{port}', '-t', str(root / 'public'),
                               str(root / 'public/index.php')],
                              cwd=root, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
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

        credentials = base64.b64encode(('admin:' + password).encode()).decode()
        url = f'http://127.0.0.1:{port}/admin'
        barrier = threading.Barrier(args.concurrency)

        def fetch(_index):
            request = urllib.request.Request(url, headers={'Authorization': 'Basic ' + credentials})
            barrier.wait(timeout=30)
            start = time.perf_counter()
            try:
                with urllib.request.urlopen(request, timeout=30) as response:
                    response.read()
                    status = response.status
            except urllib.error.HTTPError as exc:
                exc.read()
                status = exc.code
            except OSError:
                return (time.perf_counter() - start) * 1000, 0
            return (time.perf_counter() - start) * 1000, status

        with concurrent.futures.ThreadPoolExecutor(max_workers=args.concurrency) as executor:
            results = list(executor.map(fetch, range(args.requests)))
    finally:
        subprocess.run([args.php, str(root / 'bin/admin.php'), 'disable'], cwd=root, env=env,
                       input=password, capture_output=True, text=True)
        server.terminate()
        try:
            server.wait(timeout=10)
        except subprocess.TimeoutExpired:
            server.kill()
            server.wait()

    histogram = {}
    for _, status in results:
        histogram[str(status)] = histogram.get(str(status), 0) + 1
    errors = sum(count for code, count in histogram.items() if code == '0' or code.startswith('5'))
    latencies = sorted(ms for ms, _ in results)
    p95 = latencies[math.ceil(.95 * len(latencies)) - 1]
    print(f'phase=admin-page requests={len(results)} concurrency={args.concurrency} '
          f'errors={errors} p95={p95:.2f}ms statuses={json.dumps(histogram, sort_keys=True)}', flush=True)
    report = (f'P-34 synthetic admin page (Basic auth + password_verify per request, per-peer budget '
              f'1000/min, MariaDB, loopback, single PHP worker): requests={args.requests}, '
              f'concurrency={args.concurrency}, 5xx/connection errors={errors}, p95={p95:.2f}ms, '
              f'responses={json.dumps(histogram, sort_keys=True)}; the cost is bcrypt by design; '
              f'local latency only, not a security audit')
    print(report, flush=True)
    if args.github_notice:
        print('::notice title=P-34 admin page load measurement::' + report, flush=True)
    if errors or any(str(code).startswith('401') or str(code).startswith('403') for code in histogram):
        fail(f'unexpected responses: {json.dumps(histogram, sort_keys=True)}')
