#!/usr/bin/env python3
import argparse
import datetime as dt
import os
import stat
import zipfile
from pathlib import Path

ZIP_EPOCH_MIN = 315532800  # 1980-01-01T00:00:00Z

def zip_datetime(epoch: int):
    epoch = max(epoch, ZIP_EPOCH_MIN)
    stamp = dt.datetime.fromtimestamp(epoch, tz=dt.timezone.utc)
    # ZIP timestamps have two-second resolution.
    return (stamp.year, stamp.month, stamp.day, stamp.hour, stamp.minute, stamp.second - (stamp.second % 2))

def main():
    parser = argparse.ArgumentParser(description="Create a deterministic ZIP archive.")
    parser.add_argument("--root", required=True, help="Directory that becomes the archive's top-level directory.")
    parser.add_argument("--output", required=True)
    parser.add_argument("--epoch", required=True, type=int)
    args = parser.parse_args()

    root = Path(args.root).resolve()
    output = Path(args.output).resolve()
    if not root.is_dir():
        raise SystemExit(f"root is not a directory: {root}")
    if args.epoch < 0:
        raise SystemExit("epoch must be a non-negative integer")

    files = sorted((p for p in root.rglob("*") if p.is_file()), key=lambda p: p.relative_to(root).as_posix())
    output.parent.mkdir(parents=True, exist_ok=True)
    if output.exists():
        output.unlink()

    timestamp = zip_datetime(args.epoch)
    with zipfile.ZipFile(output, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as zf:
        for path in files:
            rel = path.relative_to(root).as_posix()
            arcname = f"{root.name}/{rel}"
            info = zipfile.ZipInfo(arcname, date_time=timestamp)
            info.create_system = 3
            executable = bool(path.stat().st_mode & stat.S_IXUSR)
            mode = 0o100755 if executable else 0o100644
            info.external_attr = mode << 16
            info.compress_type = zipfile.ZIP_DEFLATED
            info.flag_bits |= 0x800
            info.extra = b""
            info.comment = b""
            zf.writestr(info, path.read_bytes(), compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)

if __name__ == "__main__":
    main()
