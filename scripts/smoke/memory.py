#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Smoke test: a web container with 1 GiB survives many clients that do not read, and many unfinished bodies.

usage: scripts/smoke/memory.py [image]     default image: tesserarr:dev

No database is needed.
"""

import os
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.request

NAME = f"tesserarr-smoke-memory-{os.getpid()}"
DEAF = 2000
HELD = 300
BODY = 1280 * 1024


def docker(*args):
    return subprocess.run(["docker", *args], capture_output=True, text=True, check=True).stdout.strip()


def fail(message):
    sys.exit(f"FAIL: {message}")


def answers(base):
    try:
        urllib.request.urlopen(f"{base}/up", timeout=5).close()
    except urllib.error.HTTPError:
        return True  # without a database /up reports 500, which is an answer of PHP
    except OSError:
        return False
    return True


def check(base, what):
    if docker("inspect", "-f", "{{.State.Running}} {{.State.OOMKilled}}", NAME) != "true false":
        fail(f"{what}: the container was killed")
    if not answers(base):
        fail(f"{what}: /up no longer answers")
    print(f"ok: {what}")


def connect(port, request, receive_buffer=None):
    sock = socket.socket()
    if receive_buffer:
        sock.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, receive_buffer)
    sock.settimeout(20)
    sock.connect(("127.0.0.1", port))
    sock.sendall(request)
    return sock


def main(image):
    docker("run", "-d", "--name", NAME, "-p", "127.0.0.1::8080", "--memory", "1g", "--memory-swap", "1g",
           "-e", "APP_ENV=production", "-e", "APP_DEBUG=false", "-e", "DB_PASSWORD=smoke-only",
           *(part for key in ("APP_KEY", "TESSERARR_PII_KEY", "TESSERARR_BLIND_INDEX_KEY")
             for part in ("-e", f"{key}=base64:{'A' * 43}=")),
           image)
    port = int(docker("port", NAME, "8080/tcp").splitlines()[0].rsplit(":", 1)[1])
    base = f"http://127.0.0.1:{port}"
    for _ in range(100):
        if answers(base):
            break
        time.sleep(0.2)
    else:
        fail("server did not come up")
    largest = docker("exec", NAME, "sh", "-c",
                     "find /app/public/build -name '*.js' -size +1M | head -n 1").removeprefix("/app/public")
    if not largest:
        fail("no built file above 1 MiB to ask for")

    # 1. Clients that ask for the largest file and read nothing.
    request = f"GET {largest} HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: zstd, br, gzip\r\n\r\n".encode()
    deaf = [connect(port, request, receive_buffer=4096) for _ in range(DEAF)]
    time.sleep(10)
    check(base, f"{DEAF} clients that do not read {largest}")
    for sock in deaf:
        sock.close()

    # 2. Bodies that stop one byte short.
    head = (f"POST /login HTTP/1.1\r\nHost: localhost\r\nContent-Type: application/json\r\n"
            f"Content-Length: {BODY}\r\n\r\n").encode()
    body = b"a" * (BODY - 1)
    held = []
    for _ in range(HELD):
        sock = connect(port, head)
        sock.sendall(body)
        held.append(sock)
    time.sleep(12)  # read_body ends them after 10 s
    check(base, f"{HELD} unfinished bodies of {BODY} bytes")
    for sock in held:
        sock.close()


if __name__ == "__main__":
    try:
        main(sys.argv[1] if len(sys.argv) > 1 else "tesserarr:dev")
    finally:
        subprocess.run(["docker", "rm", "-f", NAME], capture_output=True, check=False)
