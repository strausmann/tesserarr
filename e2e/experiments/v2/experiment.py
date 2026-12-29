# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Experiment V2: ignore patterns and a "fully fetched" signal in Syncthing.

Question 1: a file has been transferred, then the sender ignores it again. What
happens at the receiver, and what happens later when the receiver deletes its
copy and the sender takes the pattern back?

Question 2: which REST answer of the sender says reliably that the receiver has
a file completely?

Standard library only; runs in the "runner" service of compose.yaml.
"""

import json
import os
import time
import urllib.error
import urllib.parse
import urllib.request

KEY = "v2-experiment-key"
IDS = {}  # device ids of both sides, filled by main()
SIDES = {
    "sender": ("http://sender:8384", "/sender"),
    "receiver": ("http://receiver:8384", "/receiver"),
}


def api(side, method, path, body=None, **query):
    url = SIDES[side][0] + path
    if query:
        url += "?" + urllib.parse.urlencode(query)
    request = urllib.request.Request(url, method=method, headers={"X-API-Key": KEY})
    if body is not None:
        request.data = json.dumps(body).encode()
        request.add_header("Content-Type", "application/json")
    with urllib.request.urlopen(request, timeout=10) as answer:
        raw = answer.read()
    return json.loads(raw) if raw.strip().startswith((b"{", b"[")) else None


def wait_for(what, check, seconds=60):
    deadline = time.monotonic() + seconds
    while time.monotonic() < deadline:
        try:
            if check():
                return
        except (urllib.error.URLError, ConnectionError, KeyError, OSError):
            pass
        time.sleep(0.5)
    raise SystemExit(f"timed out waiting for {what}")


def path(side, folder, name):
    return os.path.join(SIDES[side][1], folder, name)


def write(side, folder, name, size):
    with open(path(side, folder, name), "wb") as handle:
        handle.write(os.urandom(size))


def scan(folder):
    for side in SIDES:
        api(side, "POST", "/rest/db/scan", folder=folder)


def completion(folder):
    """What the sender says about the receiver."""
    answer = api("sender", "GET", "/rest/db/completion", folder=folder, device=IDS["receiver"])
    return {key: answer.get(key) for key in ("completion", "needItems", "needBytes", "remoteState")}


def file_info(side, folder, name):
    try:
        return api(side, "GET", "/rest/db/file", folder=folder, file=name)
    except urllib.error.HTTPError as error:
        if error.code == 404:
            return None
        raise


def receiver_entries(folder, name):
    """The receiver's entries in the sender's availability list of a file."""
    info = file_info("sender", folder, name) or {}
    return [peer for peer in info.get("availability") or [] if peer["id"] == IDS["receiver"]]


def receiver_has_current_version(folder, name):
    """True when the receiver holds the whole current version.

    An entry with fromTemporary stands for blocks of a download still running.
    """
    return any(peer.get("fromTemporary") is False for peer in receiver_entries(folder, name))


def receiver_status(folder):
    answer = api("receiver", "GET", "/rest/db/status", folder=folder)
    keys = ("globalFiles", "localFiles", "needFiles", "receiveOnlyChangedDeletes", "receiveOnlyChangedFiles")
    return {key: answer.get(key) for key in keys}


def make_folder(folder, sender_type, receiver_type):
    for side, folder_type in (("sender", sender_type), ("receiver", receiver_type)):
        os.makedirs(path(side, folder, ".stfolder"), exist_ok=True)
        api(side, "PUT", f"/rest/config/folders/{folder}", {
            "id": folder,
            "path": f"/data/{folder}",
            "type": folder_type,
            "devices": [{"deviceID": IDS["sender"]}, {"deviceID": IDS["receiver"]}],
            "fsWatcherEnabled": False,
            "rescanIntervalS": 3600,
        })
    wait_for(f"{folder} to be shared", lambda: completion(folder)["remoteState"] == "valid")


def settle(folder, seconds=8):
    scan(folder)
    time.sleep(seconds)
    scan(folder)
    time.sleep(2)


def report(label, **facts):
    print(f"  {label}: " + json.dumps(facts, sort_keys=True))


def ignore_scenario(sender_type, receiver_type):
    folder = f"{sender_type}-{receiver_type}"
    name = "movie.bin"
    print(f"\n## sender {sender_type}, receiver {receiver_type}")
    make_folder(folder, sender_type, receiver_type)
    write("sender", folder, name, 1 << 20)
    scan(folder)
    wait_for("the transfer", lambda: receiver_has_current_version(folder, name))
    report("1 transferred", receiver_file=os.path.exists(path("receiver", folder, name)), **completion(folder))

    api("sender", "POST", "/rest/db/ignores", {"ignore": [f"/{name}"]}, folder=folder)
    report("2 ignores read back", ignore=api("sender", "GET", "/rest/db/ignores", folder=folder)["ignore"])
    settle(folder)
    local = (file_info("sender", folder, name) or {}).get("local", {})
    report("3 ignored on the sender", receiver_file=os.path.exists(path("receiver", folder, name)),
           sender_ignored=local.get("ignored"), has_current=receiver_has_current_version(folder, name),
           receiver=receiver_status(folder), **completion(folder))

    os.remove(path("receiver", folder, name))
    settle(folder)
    report("4 receiver deleted its copy", sender_file=os.path.exists(path("sender", folder, name)),
           receiver_file=os.path.exists(path("receiver", folder, name)), receiver=receiver_status(folder))

    api("sender", "POST", "/rest/db/ignores", {"ignore": []}, folder=folder)
    settle(folder, 15)
    report("5 pattern removed", sender_file=os.path.exists(path("sender", folder, name)),
           receiver_file=os.path.exists(path("receiver", folder, name)),
           has_current=receiver_has_current_version(folder, name), receiver=receiver_status(folder),
           **completion(folder))


def signal_scenario():
    folder = "signal"
    print("\n## signal: sender sendonly, receiver receiveonly, sender limited to 1024 KiB/s")
    make_folder(folder, "sendonly", "receiveonly")
    api("sender", "PATCH", f"/rest/config/devices/{IDS['receiver']}", {"maxSendKbps": 1024})
    # The availability answer asks about the first block: fetch that one first, so that
    # a running download shows up as a temporary entry.
    api("receiver", "PATCH", f"/rest/config/folders/{folder}", {"blockPullOrder": "inOrder"})
    write("sender", folder, "large.bin", 24 << 20)
    scan(folder)
    samples = []

    def finished():
        state = completion(folder)
        present = os.path.exists(path("receiver", folder, "large.bin"))
        temporary = any(peer.get("fromTemporary") for peer in receiver_entries(folder, "large.bin"))
        sample = (state["needBytes"] > 0, receiver_has_current_version(folder, "large.bin"), present, temporary)
        if not samples or samples[-1] != sample:
            samples.append(sample)
            report("a sample", has_current=sample[1], receiver_file=sample[2], temporary_entry=temporary, **state)
        return sample == (False, True, True, False)

    wait_for("the large file", finished, 90)
    api("sender", "PATCH", f"/rest/config/devices/{IDS['receiver']}", {"maxSendKbps": 0})

    os.rename(path("receiver", folder, "large.bin"), path("receiver", "", "moved-away.bin"))
    settle(folder)
    report("b receiver moved the file away", has_current=receiver_has_current_version(folder, "large.bin"),
           receiver=receiver_status(folder), **completion(folder))

    api("receiver", "POST", "/rest/db/ignores", {"ignore": ["/never.bin"]}, folder=folder)
    write("sender", folder, "never.bin", 1 << 20)
    settle(folder)
    report("c receiver ignores a new file", receiver_file=os.path.exists(path("receiver", folder, "never.bin")),
           has_current=receiver_has_current_version(folder, "never.bin"), **completion(folder))

    make_folder("signal-ignore", "sendonly", "receiveonly")
    api("receiver", "POST", "/rest/db/ignores", {"ignore": ["/never.bin"]}, folder="signal-ignore")
    write("sender", "signal-ignore", "never.bin", 1 << 20)
    settle("signal-ignore")
    report("e the only file is ignored by the receiver",
           receiver_file=os.path.exists(path("receiver", "signal-ignore", "never.bin")),
           has_current=receiver_has_current_version("signal-ignore", "never.bin"), **completion("signal-ignore"))

    api("receiver", "PATCH", f"/rest/config/folders/{folder}", {"paused": True})
    write("sender", folder, "later.bin", 1 << 20)
    api("sender", "POST", "/rest/db/scan", folder=folder)
    time.sleep(5)
    report("d receiver paused the folder", has_current=receiver_has_current_version(folder, "later.bin"),
           **completion(folder))


def main():
    for side in SIDES:
        wait_for(f"the {side} API", lambda side=side: api(side, "GET", "/rest/system/status"), 90)
    IDS.update({side: api(side, "GET", "/rest/system/status")["myID"] for side in SIDES})
    for side, peer in (("sender", "receiver"), ("receiver", "sender")):
        api(side, "PATCH", "/rest/config/options", {
            "globalAnnounceEnabled": False, "localAnnounceEnabled": False, "relaysEnabled": False,
            "natEnabled": False, "urAccepted": -1, "crashReportingEnabled": False, "limitBandwidthInLan": True,
        })
        api(side, "PUT", f"/rest/config/devices/{IDS[peer]}",
            {"deviceID": IDS[peer], "name": peer, "addresses": [f"tcp://{peer}:22000"]})

    print("Syncthing " + api("sender", "GET", "/rest/system/version")["version"])
    for sender_type in ("sendonly", "sendreceive"):
        for receiver_type in ("receiveonly", "sendreceive"):
            ignore_scenario(sender_type, receiver_type)
    signal_scenario()
    print("\ndone")


if __name__ == "__main__":
    main()
