#!/usr/bin/env python3
"""Throughput on the ingest write path: independent chains in parallel (PHP-B / P-34).

The single-chain harness answers "what does one accepted batch cost?" and says plainly that it is
*not* throughput, because the contract fences writers by sequence and head hash: entry N+1 may only
land after entry N. Real throughput therefore needs independent writers, so this run seeds several
stores (one writer each) and drives one serial chain per store concurrently.

What the number means: accepted batches per second across the chains, on loopback, with the PHP
built-in server and its forked workers. What it does NOT mean: plan-E1 capacity, php-fpm behaviour,
or durability beyond "every watermark advanced by exactly the batches we sent". Every rejection
fails the run and prints the body, and the final watermark of each chain is asserted, so a fast
number can never come from refusals or from silently dropped entries.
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
import time
import urllib.error
import urllib.request
import uuid

root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--php', default='php')
parser.add_argument('--chains', type=int, default=4, choices=range(2, 9))
parser.add_argument('--batches', type=int, default=15, help='batches per chain')
parser.add_argument('--workers', type=int, default=4, choices=range(1, 9))
parser.add_argument('--github-notice', action='store_true')
args = parser.parse_args()
if args.batches < 1 or args.batches > 200:
    parser.error('batches must be 1..200')


def fail(message):
    print('::error title=ingest throughput::' + message.replace('\n', ' ')[:1500], flush=True)
    sys.stderr.write(message + '\n')
    sys.exit(1)


with tempfile.TemporaryDirectory(prefix='kandoo-ingest-parallel-') as directory:
    config = str(Path(directory) / 'config-ingest-parallel.php')
    seeded = subprocess.run([args.php, str(root / 'tools/dev/load-customer-seed.php'), config, '0',
                             'ingest-multi', str(args.chains)],
                            cwd=root, capture_output=True, text=True)
    if seeded.returncode or not seeded.stdout.strip():
        fail('ingest-multi seed failed: ' + ((seeded.stderr or seeded.stdout or '').strip() or 'no output'))
    seed = json.loads(seeded.stdout.strip().splitlines()[-1])
    stores = seed.get('parallel_stores') or []
    if not isinstance(stores, list) or len(stores) != args.chains:
        fail(f'seed produced {len(stores)} stores, expected {args.chains}')

    env = os.environ.copy()
    env['KANDOO_CONFIG'] = config
    chains = []
    for store in stores:
        device_id = str(uuid.uuid4())
        device_secret = secrets.token_urlsafe(48)
        registered = subprocess.run([args.php, str(root / 'bin/device.php'), 'register', device_id, store],
                                    cwd=root, env=env, input=device_secret, capture_output=True, text=True)
        if registered.returncode:
            fail('device registration failed: ' + (registered.stderr or registered.stdout or '').strip())
        made = subprocess.run([args.php, str(root / 'tools/dev/ingest-batch-maker.php'), store, store,
                               device_id, '1', str(args.batches)],
                              cwd=root, capture_output=True, text=True)
        if made.returncode:
            fail('batch maker failed: ' + (made.stderr or made.stdout or '').strip())
        batches = [json.loads(line) for line in made.stdout.splitlines() if line.strip()]
        if len(batches) != args.batches:
            fail(f'batch maker produced {len(batches)} batches for one chain, expected {args.batches}')
        chains.append({'store': store, 'device': device_id, 'secret': device_secret, 'batches': batches})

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

    def server_tail(limit=600):
        try:
            log.flush()
            lines = [line.strip() for line in log_path.read_text('utf-8', 'replace').splitlines() if line.strip()]
        except OSError:
            return ''
        return ' | '.join(lines[-3:])[:limit]

    def run_chain(chain):
        latencies = []
        watermark = None
        for batch in chain['batches']:
            headers = {'Content-Type': 'application/json', 'X-Kandoo-Device-Id': chain['device'],
                       'X-Kandoo-Device-Secret': chain['secret'], 'Idempotency-Key': batch['batch_id']}
            request = urllib.request.Request(
                f'http://127.0.0.1:{port}/v1/stores/{chain["store"]}/operation-batches',
                data=batch['body'].encode(), method='POST', headers=headers)
            start = time.perf_counter()
            try:
                with urllib.request.urlopen(request, timeout=60) as response:
                    payload = response.read()
                    status = response.status
            except urllib.error.HTTPError as exc:
                body = exc.read()[:300].decode('utf-8', 'replace')
                fail(f'batch rejected with HTTP {exc.code}: {body} :: server log: {server_tail()}')
            except OSError as exc:
                fail(f'connection failed: {exc} :: server log: {server_tail()}')
            latencies.append((time.perf_counter() - start) * 1000)
            if status != 200:
                fail(f'unexpected HTTP {status}')
            ack = json.loads(payload)
            if ack.get('status') != 'ACCEPTED' or ack.get('ingested_count') != 1:
                fail('batch was not accepted: ' + json.dumps(ack)[:300])
            watermark = ack.get('accepted_through_seq')
        if watermark != args.batches:
            fail(f'chain {chain["store"]} ended at {watermark}, expected {args.batches}')
        return latencies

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

        wall_start = time.perf_counter()
        with concurrent.futures.ThreadPoolExecutor(max_workers=args.chains) as pool:
            per_chain = list(pool.map(run_chain, chains))
        wall = time.perf_counter() - wall_start
    finally:
        server.terminate()
        try:
            server.wait(timeout=10)
        except subprocess.TimeoutExpired:
            server.kill()
            server.wait()
        log.close()

    latencies = sorted(ms for chain_latencies in per_chain for ms in chain_latencies)
    total = len(latencies)
    median = latencies[len(latencies) // 2]
    p95 = latencies[math.ceil(.95 * len(latencies)) - 1]
    per_second = total / wall if wall > 0 else 0.0
    print(f'phase=ingest-parallel chains={args.chains} workers={args.workers} batches={total} '
          f'wall={wall:.2f}s accepted_per_second={per_second:.1f} median={median:.2f}ms p95={p95:.2f}ms',
          flush=True)
    report = (f'P-34 synthetic ingest THROUGHPUT ({args.chains} independent chains, 1 entry/batch, '
              f'{args.workers} PHP worker process(es), MariaDB, loopback): {total} accepted batches in '
              f'{wall:.2f}s = {per_second:.1f} accepted batches/s, per-batch median={median:.2f}ms '
              f'p95={p95:.2f}ms, every chain watermark advanced by exactly {args.batches}; loopback on '
              f'a shared runner — not php-fpm, not plan-E1 capacity')
    print(report, flush=True)
    if args.github_notice:
        print('::notice title=P-34 ingest throughput::' + report, flush=True)
