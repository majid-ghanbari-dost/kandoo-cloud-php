#!/usr/bin/env python3
"""Synthetic concurrent load on the device-authenticated ingest path (PHP-B / P-34).

`docs/SECURITY-REVIEW-P34.md` lists the ingest path as an unknown cost. This prices what every
device request pays BEFORE any batch can be accepted: the per-store rate-limit claim, the device
lookup, the secret comparison and the JSON parse. The body is deliberately malformed (`{`), so the
server answers 400 and the write path — canonical hashing, transaction, fencing — is NOT exercised.

That limit is the point: a number labelled "ingest" that quietly measured only auth would be a lie,
so the report says "auth + parse" and stops there.

The device secret is generated here and written into the DB by `bin/device.php register` through
stdin, never into a file, an argument or a log. Local TEST database only; no network, no SMS.
"""

import argparse
import concurrent.futures
import json
import math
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
parser.add_argument('--concurrency', type=int, default=10, choices=range(5, 51))
parser.add_argument('--requests', type=int, default=100)
parser.add_argument('--github-notice', action='store_true')
args = parser.parse_args()
if args.requests < args.concurrency or args.requests > 1000 or args.requests % args.concurrency:
    parser.error('requests must be a multiple of concurrency, from concurrency to 1000')


def fail(message):
    print('::error title=ingest load::' + message.replace('\n', ' ')[:900], flush=True)
    sys.stderr.write(message + '\n')
    sys.exit(1)


with tempfile.TemporaryDirectory(prefix='kandoo-ingest-load-') as directory:
    config = str(Path(directory) / 'config-ingest.php')
    seeded = subprocess.run([args.php, str(root / 'tools/dev/load-customer-seed.php'), config, '0', 'ingest'],
                            cwd=root, capture_output=True, text=True)
    if seeded.returncode or not seeded.stdout.strip():
        fail('ingest seed failed: ' + ((seeded.stderr or seeded.stdout or '').strip() or 'no output'))
    seed = json.loads(seeded.stdout.strip().splitlines()[-1])
    if seed.get('ingest') is not True:
        fail('seed did not enter ingest mode')

    env = os.environ.copy()
    env['KANDOO_CONFIG'] = config
    device_id = str(uuid.uuid4())
    device_secret = secrets.token_urlsafe(48)
    registered = subprocess.run([args.php, str(root / 'bin/device.php'), 'register', device_id, seed['store']],
                                cwd=root, env=env, input=device_secret, capture_output=True, text=True)
    if registered.returncode:
        fail('device registration failed: ' + (registered.stderr or registered.stdout or '').strip())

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

        url = f'http://127.0.0.1:{port}/v1/stores/{seed["store"]}/operation-batches'
        headers = {'Content-Type': 'application/json', 'X-Kandoo-Device-Id': device_id,
                   'X-Kandoo-Device-Secret': device_secret}
        barrier = threading.Barrier(args.concurrency)

        def send(_index):
            request = urllib.request.Request(url, data=b'{', method='POST', headers=headers)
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
            results = list(executor.map(send, range(args.requests)))
    finally:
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
    print(f'phase=ingest-auth-parse requests={len(results)} concurrency={args.concurrency} '
          f'errors={errors} p95={p95:.2f}ms statuses={json.dumps(histogram, sort_keys=True)}', flush=True)
    report = (f'P-34 synthetic ingest auth+parse (device secret compared, body deliberately malformed, '
              f'MariaDB, loopback, single PHP worker): requests={args.requests}, concurrency={args.concurrency}, '
              f'5xx/connection errors={errors}, p95={p95:.2f}ms, responses={json.dumps(histogram, sort_keys=True)}; '
              f'auth+parse only — the accepted-batch write path is measured separately by load-ingest-accept.py; not production capacity')
    print(report, flush=True)
    if args.github_notice:
        print('::notice title=P-34 ingest auth+parse load measurement::' + report, flush=True)
    if errors:
        fail(f'{errors} server-side error(s): {json.dumps(histogram, sort_keys=True)}')
