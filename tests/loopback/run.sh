#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
work_dir="$(mktemp -d)"
stub_pid=''
cleanup() {
    if [[ -n "$stub_pid" ]]; then
        kill "$stub_pid" 2>/dev/null || true
        wait "$stub_pid" 2>/dev/null || true
    fi
    rm -f -- "$work_dir/test-cert.pem" "$work_dir/test-key.pem"
    rmdir -- "$work_dir"
}
trap cleanup EXIT

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=alfabank-loopback-test' \
    -addext 'subjectAltName=IP:127.0.0.1' -keyout "$work_dir/test-key.pem" \
    -out "$work_dir/test-cert.pem" 2>/dev/null
python3 -B tests/loopback/https_stub.py "$work_dir/test-cert.pem" "$work_dir/test-key.pem" &
stub_pid=$!

# Wait for the process to accept local connections before testing TLS.
python3 -B - <<'PY'
import socket
import time
for attempt in range(50):
    try:
        with socket.create_connection(("127.0.0.1", 18742), timeout=0.1):
            break
    except OSError:
        time.sleep(0.1)
else:
    raise SystemExit("Loopback fixture did not start")
PY
kill -0 "$stub_pid"
php -d error_reporting=-1 tests/loopback/verify.php "$work_dir/test-cert.pem"
