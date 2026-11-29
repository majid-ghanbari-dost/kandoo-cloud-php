#!/usr/bin/env python3
"""Synthetic load on the ACCEPTED ingest write path (PHP-B / P-34).

`docs/SECURITY-REVIEW-P34.md` measured the pre-acceptance ingest path (auth + parse) and left the
accepted-batch write path — canonical hash recomputation, projection, transaction, watermark
advance, commit — explicitly UNMEASURED. This measures it, at two batch sizes, plus the retry
contract that a real Hub will exercise: replaying an accepted batch must answer DUPLICATE and must
not write.

Why the chain is serial: the ingest contract fences writers by sequence and head hash, so entry N+1
may only land after entry N. Firing accepted batches concurrently would mostly measure rejections.
The phases therefore report **per-accepted-batch latency**, not throughput.

Every rejected or wrongly-classified response fails the run and prints the body, so a "fast" number
can never come from requests the cloud refused. Values are synthetic; no real credential exists here.
"""

import argparse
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
parser.add_argument('--second-batch-size', type=int, default=5,
                    help='entries per batch for the second phase (0 disables it)')
parser.add_argument('--github-notice', action='store_true')
args = parser.parse_args()
if args.batches < 1 or args.batches > 200:
    parser.error('batches must be 1..200')
if args.entries_per_batch < 1 or args.entries_per_batch > 50:
    parser.error('entries-per-batch must be 1..50')
if args.second_batch_size < 0 or args.second_batch_size > 50:
    parser.error('second-batch-size must be 0..50')


def fail(message):
    print('::error title=ingest write load::' + message.replace('\n', ' ')[:1500], flush=True)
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
    canary_ack = canary_result.get('ack') or {}
    start_seq = canary_ack.get('accepted_through_seq')
    start_prev = canary_ack.get('head_entry_hash')
    if not isinstance(start_seq, int) or not isinstance(start_prev, str):
        fail('canary ack missing watermark: ' + json.dumps(canary_ack)[:300])

    def make_batches(entries_per_batch, count, seq, prev):
        made = subprocess.run([args.php, str(root / 'tools/dev/ingest-batch-maker.php'), store, store,
                               device_id, str(entries_per_batch), str(count), str(seq), prev],
                              cwd=root, capture_output=True, text=True)
        if made.returncode:
            fail('batch maker failed: ' + (made.stderr or made.stdout or '').strip())
        batches = [json.loads(line) for line in made.stdout.splitlines() if line.strip()]
        if len(batches) != count:
            fail(f'batch maker produced {len(batches)} batches, expected {count}')
        return batches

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

    def post(batch):
        headers = {'Content-Type': 'application/json', 'X-Kandoo-Device-Id': device_id,
                   'X-Kandoo-Device-Secret': device_secret, 'Idempotency-Key': batch['batch_id']}
        request = urllib.request.Request(f'http://127.0.0.1:{port}/v1/stores/{store}/operation-batches',
                                         data=batch['body'].encode(), method='POST', headers=headers)
        start = time.perf_counter()
        try:
            with urllib.request.urlopen(request, timeout=60) as response:
                return response.status, response.read(), (time.perf_counter() - start) * 1000
        except urllib.error.HTTPError as exc:
            body = exc.read()[:300].decode('utf-8', 'replace')
            detail = ''
            if exc.code >= 500:
                # The kernel hides throwables (U11) and logs nothing (§6.6); ask the same service
                # directly so the failure quotes a real exception instead of "INTERNAL_ERROR".
                diag = subprocess.run([args.php, str(root / 'tools/dev/ingest-write-diag.php'),
                                       store, store, device_id, device_secret],
                                      cwd=root, env=env, capture_output=True, text=True)
                detail = ' :: ' + ((diag.stderr or diag.stdout or '').strip()[-700:] or 'diagnostic silent')
            fail(f'batch rejected with HTTP {exc.code}: {body}{detail} :: server log: {server_tail()}')
        except OSError as exc:
            fail(f'connection failed: {exc} :: server log: {server_tail()}')

    def run_phase(label, entries_per_batch, count, seq, prev):
        batches = make_batches(entries_per_batch, count, seq, prev)
        latencies = []
        statuses = {}
        accepted_through = seq
        for batch in batches:
            status, payload, elapsed = post(batch)
            latencies.append(elapsed)
            statuses[str(status)] = statuses.get(str(status), 0) + 1
            if status != 200:
                fail(f'unexpected HTTP {status} in {label}')
            ack = json.loads(payload)
            if ack.get('status') != 'ACCEPTED' or ack.get('ingested_count') != entries_per_batch:
                fail(f'batch was not accepted in {label}: ' + json.dumps(ack)[:300])
            accepted_through = ack.get('accepted_through_seq')
        expected = seq + count * entries_per_batch
        if accepted_through != expected:
            fail(f'{label}: watermark ended at {accepted_through}, expected {expected} — '
                 f'entries were not all written')
        latencies.sort()
        median = latencies[len(latencies) // 2]
        p95 = latencies[math.ceil(.95 * len(latencies)) - 1]
        print(f'phase={label} requests={len(latencies)} failures=0 median={median:.2f}ms '
              f'p95={p95:.2f}ms watermark={accepted_through} '
              f'statuses={json.dumps(statuses, sort_keys=True)}', flush=True)
        return {'entries': entries_per_batch, 'count': count, 'median': median, 'p95': p95,
                'seq': accepted_through, 'prev': (json.loads(batches[-1]['body'])['entries'][-1]['entry_hash']),
                'last_batch': batches[-1]}

    try:
        first = run_phase('accepted-1-entry', args.entries_per_batch, args.batches, start_seq, start_prev)
        phases = [first]
        if args.second_batch_size:
            phases.append(run_phase(f'accepted-{args.second_batch_size}-entries',
                                    args.second_batch_size, max(4, args.batches // 4),
                                    first['seq'], first['prev']))

        # Retry contract: replaying the last accepted batch must answer DUPLICATE, write nothing and
        # leave the watermark exactly where it was (§5, CLOUD-005). A load number proves nothing if
        # a retry silently doubles the log.
        replay = phases[-1]['last_batch']
        before = phases[-1]['seq']
        status, payload, _ = post(replay)
        if status != 200:
            fail(f'duplicate replay answered HTTP {status}')
        ack = json.loads(payload)
        if ack.get('status') != 'DUPLICATE' or ack.get('ingested_count') != 0:
            fail('duplicate replay was not a no-op: ' + json.dumps(ack)[:300])
        if ack.get('accepted_through_seq') != before:
            fail(f'duplicate replay moved the watermark {before} -> {ack.get("accepted_through_seq")}')
        print(f'phase=duplicate-replay status=DUPLICATE ingested=0 watermark={before} (unchanged)', flush=True)
    finally:
        server.terminate()
        try:
            server.wait(timeout=10)
        except subprocess.TimeoutExpired:
            server.kill()
            server.wait()
        log.close()

    parts = ', '.join(f'{p["count"]}x{p["entries"]}-entry median={p["median"]:.2f}ms p95={p["p95"]:.2f}ms'
                      for p in phases)
    report = (f'P-34 synthetic ingest WRITE path (accepted batches: hash recompute, projection, '
              f'transaction, commit; MariaDB, loopback, single PHP worker, chain serial by contract; '
              f'one canary batch excluded from the sample): {parts}; duplicate replay of the last '
              f'batch answered DUPLICATE with 0 ingested and an unchanged watermark; local latency '
              f'only, not throughput and not plan-E1 capacity')
    print(report, flush=True)
    if args.github_notice:
        print('::notice title=P-34 ingest write-path measurement::' + report, flush=True)
