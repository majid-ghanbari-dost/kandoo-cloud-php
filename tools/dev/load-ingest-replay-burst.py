#!/usr/bin/env python3
"""One batch, twenty simultaneous deliveries, one accepted write (PHP-B / P-34).

The Hub retries. A lost response is indistinguishable from a lost request, so the same batch — same
`batch_id`, same `Idempotency-Key`, same body — may arrive several times, possibly at once when a
timeout and a retry overlap. The contract answer is `DUPLICATE` with `ingested_count` 0 and an
unchanged watermark, but the property that matters is the *concurrent* one: exactly one write must
land. Two writes for one batch would duplicate ledger entries, and a 5xx would send the Hub into a
retry loop it cannot resolve.

`IngestService` locks the store row first and does everything else inside that transaction, so the
duplicates should queue behind it. Nothing tested that: the existing harness replays the batch *after*
the first answer returned. This harness releases twenty identical requests through one barrier and then
checks the database, not just the responses:

  * exactly one `ACCEPTED` with `ingested_count` 1;
  * nineteen `DUPLICATE` with `ingested_count` 0;
  * `accepted_through_seq` advanced by exactly one, and exactly one `cloud_entries` row added;
  * no 5xx (served through a mirror router that does not swallow exceptions, so a failure names its
    cause instead of the opaque envelope).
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
if args.requests < 4 or args.requests > 100:
    parser.error('requests must be 4..100')


def fail(message):
    print('::error title=ingest replay burst::' + message.replace('\n', ' ')[:1500], flush=True)
    sys.stderr.write(message + '\n')
    sys.exit(1)


def main():
    with tempfile.TemporaryDirectory(prefix='kandoo-ingest-replay-') as directory:
        config = str(Path(directory) / 'config-ingest-replay.php')
        seeded = subprocess.run([args.php, str(root / 'tools/dev/load-customer-seed.php'), config, '0', 'ingest'],
                                cwd=root, capture_output=True, text=True)
        if seeded.returncode or not seeded.stdout.strip():
            fail('seed failed: ' + ((seeded.stderr or seeded.stdout or '').strip() or 'no output'))
        seed = json.loads(seeded.stdout.strip().splitlines()[-1])
        store = seed.get('store')
        if not isinstance(store, str) or store == '':
            fail('seed did not return a store')

        env = os.environ.copy()
        env['KANDOO_CONFIG'] = config
        device_id = str(uuid.uuid4())
        device_secret = secrets.token_urlsafe(48)
        registered = subprocess.run([args.php, str(root / 'bin/device.php'), 'register', device_id, store],
                                    cwd=root, env=env, input=device_secret, capture_output=True, text=True)
        if registered.returncode:
            fail('device registration failed: ' + (registered.stderr or registered.stdout or '').strip())
        made = subprocess.run([args.php, str(root / 'tools/dev/ingest-batch-maker.php'), store, store,
                               device_id, '1', '1'],
                              cwd=root, capture_output=True, text=True)
        if made.returncode:
            fail('batch maker failed: ' + (made.stderr or made.stdout or '').strip())
        batch = json.loads([line for line in made.stdout.splitlines() if line.strip()][0])

        if args.workers > 1:
            env['PHP_CLI_SERVER_WORKERS'] = str(args.workers)
        else:
            env.pop('PHP_CLI_SERVER_WORKERS', None)
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        log_path = Path(directory) / 'php-server.log'
        log = open(log_path, 'w', encoding='utf-8', errors='replace')

        # Mirror of public/index.php without its catch blocks: an uncaught exception then reaches the
        # log and the failure can quote it (the production envelope deliberately says nothing).
        env['KANDOO_APP_ROOT'] = str(root)
        router = Path(Path(directory) / 'diagnostic-router.php')
        router.write_text(
            '<?php\n'
            'require getenv("KANDOO_APP_ROOT") . "/src/bootstrap.php";\n'
            '$config = \\Kandoo\\Cloud\\Config::load();\n'
            '$response = (new \\Kandoo\\Cloud\\Kernel($config->all()))->handle('
            '\\Kandoo\\Cloud\\Http\\Request::fromGlobals());\n'
            'http_response_code($response->status());\n'
            'foreach ($response->headers() as $name => $value) { header($name . ": " . $value, true); }\n'
            'echo $response->body();\n')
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
            errors = [line for line in lines
                      if any(marker in line for marker in ('PHP Fatal', 'Uncaught', 'PDOException',
                                                           'Deadlock', 'SQLSTATE'))]
            picked = errors[-2:] if errors else lines[-2:]
            return ' | '.join(picked)[:limit_bytes]

        def send(_):
            request = urllib.request.Request(
                f'http://127.0.0.1:{port}/v1/stores/{store}/operation-batches',
                data=batch['body'].encode(), method='POST',
                headers={'Content-Type': 'application/json', 'X-Kandoo-Device-Id': device_id,
                         'X-Kandoo-Device-Secret': device_secret, 'Idempotency-Key': batch['batch_id']})
            try:
                with urllib.request.urlopen(request, timeout=60) as response:
                    return response.status, json.loads(response.read() or b'{}')
            except urllib.error.HTTPError as exc:
                raw = exc.read()
                try:
                    return exc.code, json.loads(raw or b'{}')
                except json.JSONDecodeError:
                    return exc.code, {}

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
            barrier = threading.Barrier(args.requests)

            def send_synchronised(index):
                barrier.wait(timeout=60)
                return send(index)

            with concurrent.futures.ThreadPoolExecutor(max_workers=args.requests) as pool:
                results = list(pool.map(send_synchronised, range(args.requests)))
        finally:
            server.terminate()
            try:
                server.wait(timeout=10)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait()
            log.close()

        statuses = {}
        outcomes = {}
        for status, body in results:
            statuses[str(status)] = statuses.get(str(status), 0) + 1
            name = body.get('status') if isinstance(body, dict) else None
            outcomes[str(name)] = outcomes.get(str(name), 0) + 1
        server_errors = {code: count for code, count in statuses.items() if code.startswith('5')}
        print('observed ' + json.dumps({'statuses': statuses, 'outcomes': outcomes,
                                        'requests': args.requests}), flush=True)
        if server_errors:
            fail(f'burst produced server errors {server_errors} :: {server_tail()}')
        if outcomes.get('ACCEPTED', 0) != 1:
            fail(f'{outcomes.get("ACCEPTED", 0)} requests were ACCEPTED — one batch must write once')
        if outcomes.get('DUPLICATE', 0) != args.requests - 1:
            fail(f'expected {args.requests - 1} DUPLICATE, saw {outcomes.get("DUPLICATE", 0)} '
                 f'(outcomes {outcomes})')

        probe_code = (
            'require "src/bootstrap.php";'
            '$db=new Kandoo\\Cloud\\Database(Kandoo\\Cloud\\Config::load()->all());'
            '$p=$db->pdo()->prepare("SELECT accepted_through_seq,entry_count FROM cloud_stores WHERE store_id=?");'
            '$p->execute([$argv[1]]);$s=$p->fetch();'
            '$e=$db->pdo()->prepare("SELECT COUNT(*) FROM cloud_entries WHERE store_id=?");'
            '$e->execute([$argv[1]]);'
            'echo json_encode(["accepted_through_seq"=>(int)$s["accepted_through_seq"],'
            '"entry_count"=>(int)$s["entry_count"],"entries"=>(int)$e->fetchColumn()]);'
        )
        read = subprocess.run([args.php, '-r', probe_code, '--', store], cwd=root, env=env,
                              capture_output=True, text=True)
        if read.returncode:
            fail('could not read the store back: ' + (read.stderr or read.stdout or '').strip())
        row = json.loads(read.stdout.strip())
        if row['accepted_through_seq'] != 1 or row['entries'] != 1 or row['entry_count'] != 1:
            fail(f'one batch was delivered {args.requests} times but the store says '
                 f'accepted_through_seq={row["accepted_through_seq"]}, entry_count={row["entry_count"]}, '
                 f'entries={row["entries"]} — expected exactly 1 of each')

    report = (f'P-34 synthetic ingest replay burst ({args.workers} PHP worker process(es), MariaDB, loopback): '
              f'{args.requests} simultaneous deliveries of ONE batch → exactly 1 ACCEPTED, '
              f'{args.requests - 1} DUPLICATE, watermark advanced by exactly 1, one cloud_entries row, no 5xx. '
              f'Local only')
    print(report, flush=True)
    if args.github_notice:
        print('::notice title=P-34 ingest replay burst::' + report, flush=True)


if __name__ == '__main__':
    try:
        main()
    except SystemExit:
        raise
    except BaseException:
        import traceback
        detail = traceback.format_exc()
        print('::error title=ingest replay burst::' + detail.replace('\n', ' ')[:1500], flush=True)
        sys.stderr.write(detail)
        sys.exit(1)
