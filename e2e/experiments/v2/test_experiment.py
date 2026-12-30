# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""The "fully fetched" rule of experiment.py, without a Syncthing.

Run: python3 -m unittest discover -s e2e/experiments/v2
"""

import unittest
import urllib.error
from unittest import mock

import experiment


def availability(*entries):
    return mock.patch.object(experiment, "file_info", return_value={"availability": list(entries)})


@mock.patch.dict(experiment.IDS, {"receiver": "RECEIVER"})
class ReceiverHasCurrentVersionTest(unittest.TestCase):
    def has_it(self):
        return experiment.receiver_has_current_version("folder", "movie.bin")

    def test_whole_file(self):
        with availability({"id": "RECEIVER", "fromTemporary": False}):
            self.assertTrue(self.has_it())

    def test_blocks_of_a_running_download_do_not_count(self):
        with availability({"id": "RECEIVER", "fromTemporary": True}):
            self.assertFalse(self.has_it())

    def test_another_device_does_not_count(self):
        with availability({"id": "SOMEONE", "fromTemporary": False}):
            self.assertFalse(self.has_it())

    def test_unknown_file(self):
        with mock.patch.object(experiment, "file_info", return_value=None):
            self.assertFalse(self.has_it())

    def test_error_answer_and_network_error_are_not_a_yes(self):
        for error in (urllib.error.HTTPError("u", 500, "boom", None, None), urllib.error.URLError("down")):
            with mock.patch.object(experiment, "api", side_effect=error), self.assertRaises(type(error)):
                self.has_it()


if __name__ == "__main__":
    unittest.main()
