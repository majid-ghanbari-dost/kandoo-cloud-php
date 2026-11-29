#!/usr/bin/env python3
"""Synthetic load on the ACCEPTED ingest write path (PHP-B / P-34, the last unmeasured write path).

`docs/SECURITY-REVIEW-P34.md` measured the pre-acceptance ingest path (auth + parse) and left the
accepted-batch write path — canonical hash recomputation, transaction, projection, watermark
advance, commit — explicitly UNMEASURED. This measures it.

Why the chain is serial: the ingest contract fences writers by sequence and head hash, so entry N+1
may only land after entry N. Firing accepted batches concurrently would mostly measure rejections.
The phase therefore reports **per-accepted-batch latency** (median/p95) for a contiguous chain, which
is the number an operator needs to size a replication burst — not a throughput claim.

Every rejected batch fails the run and prints the response body, so a "fast" number can never come
from requests the cloud refused. Values are synthetic; `tools/dev/customer`-style TEST strings are
not used and no real credential exists here.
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
parser.add_argument('--batches', type=int, default=20)
parser.add_argument('--entries-per-batch', type=int, default=1)
parser.add_argument('--github-notice', action='store_true')
args = parser.parse_args()
if args.batches < 1 or args.batches > 200:
    parser.error('batches must be 1..200')
if args.entries_per_batch < 1 or args.entries_per_batch > 50:
    parser.error('entries-per-batch must be 1..50')


def fail(message):
    print('::error title=ingest write load::' + message.replace('\n', ' ')[:900], flush=True)
    sys.stderr.write(message + '\n')
    sys.exit(1)


with tempfile.TemporaryDirectory(prefix='kandoo-ingest-write-') as directory:
    config = str(Path(directory) / 'config-ingest-write.php')
    seeded = subprocess.run([args.php, str(root / 'tools/dev/load-customer-seed.php'), config, '0', 'ingest'],
                            cwd=root, capture_output=True, text=True)
    if seeded.returncode or not seeded.stdout.strip():
        fail('ingest seed failed: ' + ((seeded.stderr or seeded.stdout or '').strip() or 'no output'))
    seed = json.loads(seeded.stdout.strip().splitlines()[-1])
    store = seed.get('store')
    if seed.get('ingest') is not True or not isinstance(store, str) or store == '':
        fail('seed did not enter ingest mode')

    env = os.environ.copy()
    env['KANDOO_CONFIG'] = config
    device_id = str(uuid.uuid4())
    device_secret = secrets.token_urlsafe(48)
    registered = subprocess.run([args.php, str(root / 'bin/device.php'), 'register', device_id, store],
                                cwd=root, env=env, input=device_secret, capture_output=True, text=True)
    if registered.returncode:
        fail('device registration failed: ' + (registered.stderr or registered.stdout or '').strip())

    # Canary first: one batch through the same service, chained onto the real watermark. It proves
    # the write path works (and hands us the watermark) BEFORE any load number exists — and if it
    # throws, its message replaces the opaque INTERNAL_ERROR envelope the wire cannot explain.
    canary = subprocess.run([args.php, str(root / 'tools/dev/ingest-write-diag.php'),
                             store, store, device_id, device_secret],
                            cwd=root, env=env, capture_output=True, text=True)
    canary_line = canary.stdout.strip().splitlines()[-1] if canary.stdout.strip() else '{}'
    try:
        canary_result = json.loads(canary_line)
    except json.JSONDecodeError:
        fail('canary produced no JSON: ' + (canary.stderr or canary.stdout).strip()[:500])
    if canary_result.get('ok') is not True:
        fail('canary rejected the write path: ' + str(canary_result.get('error') or canary_result)[:700])
    ack = canary_result.get('ack') or {}
    start_seq = ack.get('accepted_through_seq')
    start_prev = ack.get('head_entry_hash')
    if not isinstance(start_seq, int) or not isinstance(start_prev, str):
        fail('canary ack missing watermark: ' + json.dumps(ack)[:300])

    # The seed makes the store itself the active writer device (synthetic, single writer).
    made = subprocess.run([args.php, str(root / 'tools/dev/ingest-batch-maker.php'), store, store, device_id,
                           str(args.entries_per_batch), str(args.batches), str(start_seq), start_prev],
                          cwd=root, capture_output=True, text=True)
    if made.returncode:
        fail('batch maker failed: ' + (made.stderr or made.stdout or '').strip())
    batches = [json.loads(line) for line in made.stdout.splitlines() if line.strip()]
    if len(batches) != args.batches:
        fail(f'batch maker produced {len(batches)} batches, expected {args.batches}')

    env.pop('PHP_CLI_SERVER_WORKERS', None)
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = probe.getsockname()[1]
    # The PHP built-in server writes uncaught throwables to stderr. Keep them in this throwaway
    # directory (never committed, deleted with it) so a 500 can quote the real line instead of
    # "INTERNAL_ERROR"; every value in this run is synthetic, so the tail is safe to print.
    log_path = Path(directory) / 'php-server.log'
    log = open(log_path, 'w', encoding='utf-8', errors='replace')

    def server_tail(limit=600):
        try:
            log.flush()
            lines = [line.strip() for line in log_path.read_text('utf-8', 'replace').splitlines() if line.strip()]
        except OSError:
            return ''
        return ' | '.join(lines[-3:])[:limit]

    server = subprocess.Popen([args.php, '-S', f'127.0.0.1:{port}', '-t', str(root / 'public'),
                               str(root / 'public/index.php')],
                              cwd=root, env=env, stdout=subprocess.DEVNULL, stderr=log)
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

        url = f'http://127.0.0.1:{port}/v1/stores/{store}/operation-batches'
        latencies = []
        statuses = {}
        accepted_through = None
        for batch in batches:
            headers = {'Content-Type': 'application/json', 'X-Kandoo-Device-Id': device_id,
                       'X-Kandoo-Device-Secret': device_secret, 'Idempotency-Key': batch['batch_id']}
            request = urllib.request.Request(url, data=batch['body'].encode(), method='POST', headers=headers)
            start = time.perf_counter()
            try:
                with urllib.request.urlopen(request, timeout=60) as response:
                    payload = response.read()
                    status = response.status
            except urllib.error.HTTPError as exc:
                body = exc.read()[:300].decode('utf-8', 'replace')
                detail = ''
                if exc.code >= 500:
                    # The kernel hides throwables (U11) and logs nothing (§6.6); ask the same service
                    # directly so the failure quotes a real exception instead of "INTERNAL_ERROR".
                    diag = subprocess.run([args.php, str(root / 'tools/dev/ingest-write-diag.php'),
                                           store, store, device_id, device_secret],
                                          cwd=root, env=env, capture_output=True, text=True)
                    detail = ' :: ' + ((diag.stderr or diag.stdout or '').strip()[-600:] or 'diagnostic silent')
                fail(f'batch rejected with HTTP {exc.code}: {body}{detail}')
            except OSError as exc:
                fail(f'connection failed: {exc} :: server log: {server_tail()}')
            latencies.append((time.perf_counter() - start) * 1000)
            statuses[str(status)] = statuses.get(str(status), 0) + 1
            if status != 200:
                fail(f'unexpected HTTP {status}')
            ack = json.loads(payload)
            if ack.get('status') != 'ACCEPTED' or not isinstance(ack.get('ingested_count'), int) \
                    or ack['ingested_count'] != args.entries_per_batch:
                fail('batch was not accepted: ' + json.dumps(ack)[:300])
            accepted_through = ack.get('accepted_through_seq')
    finally:
        server.terminate()
        try:
            server.wait(timeout=10)
        except subprocess.TimeoutExpired:
            server.kill()
            server.wait()
        log.close()

    latencies.sort()
    median = latencies[len(latencies) // 2]
    p95 = latencies[math.ceil(.95 * len(latencies)) - 1]
    expected_seq = start_seq + args.batches * args.entries_per_batch
    if accepted_through != expected_seq:
        fail(f'watermark ended at {accepted_through}, expected {expected_seq} — entries were not all written')
    print(f'phase=ingest-accepted serial requests={len(latencies)} failures=0 median={median:.2f}ms '
          f'p95={p95:.2f}ms entries={expected_seq} statuses={json.dumps(statuses, sort_keys=True)}', flush=True)
    report = (f'P-34 synthetic ingest WRITE path (accepted batches: hash recompute, projection, '
              f'transaction, commit; MariaDB, loopback, single PHP worker, chain serial by contract): '
              f'{args.batches} batches x {args.entries_per_batch} entries after a canary batch (canary '
              f'not counted in the latency sample) = watermark {expected_seq}, '
              f'failures=0, median={median:.2f}ms and p95={p95:.2f}ms per accepted batch, watermark '
              f'ended at {accepted_through}; local latency only, not throughput and not plan-E1 capacity')
    print(report, flush=True)
    if args.github_notice:
        print('::notice title=P-34 ingest write-path measurement::' + report, flush=True)
