"""Deadlines and admission: one model call runs at a time on the CPU, a bounded number wait, and every request has a deadline
it is held to (checked while it waits and between its batches)."""
import threading
import time
from contextlib import contextmanager


class Busy(Exception):
    """Too many requests wait already: refused at once (HTTP 503), the caller falls back."""


class DeadlineExceeded(Exception):
    """The request's deadline passed (HTTP 504): while it waited, or between two of its batches."""


class Deadline:
    def __init__(self, seconds: float):
        self.at = time.monotonic() + max(0.0, seconds)

    def left(self) -> float:
        return self.at - time.monotonic()

    def check(self) -> None:
        if self.left() <= 0:
            raise DeadlineExceeded("deadline passed")


class Gate:
    """One call at a time (PyTorch already uses every thread it is given), at most max_waiting behind it."""

    def __init__(self, max_waiting: int):
        self._lock = threading.Lock()
        self._count = threading.Lock()
        self._waiting = 0
        self.max_waiting = max_waiting

    @property
    def waiting(self) -> int:
        return self._waiting

    @contextmanager
    def enter(self, deadline: Deadline):
        with self._count:
            if self._waiting >= self.max_waiting + 1:
                raise Busy(f"{self._waiting} requests in line")
            self._waiting += 1
        try:
            left = deadline.left()
            if left <= 0 or not self._lock.acquire(timeout=left):
                raise DeadlineExceeded("deadline passed while waiting for the CPU")
        except BaseException:
            with self._count:
                self._waiting -= 1
            raise
        try:
            yield
        finally:
            self._lock.release()
            with self._count:
                self._waiting -= 1
