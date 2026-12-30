---
title: Experiments
description: The open technical questions V1 to V4, how they are tested and what came out.
---

Some design questions can only be answered by trying. Each has a number.

| Experiment | Question | State |
| --- | --- | --- |
| V1 | Can one Syncthing serve the outgoing folder and the existing library without copying files? | **Open. A decision is needed before work on 0.2.0 starts.** |
| V2 | What does Syncthing do with a transferred file that is ignored again, and how does the sender know a file has arrived? | Done for Syncthing 2.2.0, below |
| V3 | Behaviour on the live setup, measured during the acceptance of 0.1.0 | Open |
| V4 | How well PHP tooling works for this project | Open; data is collected in [`docs/measurements/v4-php-tooling.md`](https://github.com/strausmann/tesserarr/blob/main/docs/measurements/v4-php-tooling.md) |

## V2: ignore patterns and "fully fetched"

Measured with Syncthing **2.2.0**: two instances in containers on a network without a way out, global and local discovery,
relays and NAT traversal off. The script and the compose file are in
[`e2e/experiments/v2/`](https://github.com/strausmann/tesserarr/tree/main/e2e/experiments/v2). Run it from the repository
root:

```bash
docker compose -f e2e/experiments/v2/compose.yaml up --abort-on-container-exit --exit-code-from runner
docker compose -f e2e/experiments/v2/compose.yaml down -v
```

The runner ends with:

```text
done
```

Ignore patterns are read with `GET /rest/db/ignores?folder=…` and written with `POST` and `{"ignore": [...]}` on the same
address.

### A transferred file is ignored again

A file was transferred, then ignored on the **sender**, then deleted on the receiver, then the pattern was removed.

| Sender folder | Receiver folder | While ignored | After the receiver deleted it and the pattern was removed |
| --- | --- | --- | --- |
| Send Only | Receive Only | the receiver keeps its copy | the file is sent again |
| Send Only | Send & Receive | the receiver keeps its copy | **not sent again**, although the sender reports 100 % |
| Send & Receive | Receive Only | the receiver keeps its copy | the file is sent again |
| Send & Receive | Send & Receive | the receiver keeps its copy | **the sender's file is deleted** |

Ignoring alone removes nothing at the receiver. Taking a pattern back is only safe when the receiver's folder is Receive
Only; with Send & Receive on both sides it destroys the original.

### Is there a reliable "fully fetched" signal?

Yes, per file: `GET /rest/db/file?folder=…&file=…` on the sender lists in `availability` the devices that hold the current
version. An entry with `"fromTemporary": false` means the receiver has the whole file (folder types Send Only and Receive
Only).

- **Read `fromTemporary`, not only the device ID.** An entry with `true` stands for blocks of a download that is still
  running ([Syncthing 2.2.0 source](https://github.com/syncthing/syncthing/blob/v2.2.0/lib/model/model.go#L2666-L2706)).
  The runs of this experiment produced no such entry; the rule is covered by
  `python3 -m unittest discover -s e2e/experiments/v2`, which CI runs.

- It describes **now**. When the receiver moved the file away, the receiver dropped out of the list again. Whoever needs
  "has fetched it once" must remember the first time.
- A receiver that ignores the file, or has paused the folder, does not appear.
- `GET /rest/db/completion` is **not** reliable: it says 100 % when the only new file is ignored by the receiver.
- With a Send & Receive receiver that deleted a file while the sender ignored it, both answers report the file as
  delivered although the receiver has no copy.

The experiment used one file at a time and one receiver. Large folders, several receivers, renames and versioning were not
measured.
