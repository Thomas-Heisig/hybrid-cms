"""Tiny real grayscale JPEG fixture; only written inside disposable installations."""
from pathlib import Path


def seed_local_images(root: Path, *names: str) -> None:
    # Baseline 1x1 JPEG: unit quantization table, one DC-zero and one AC-EOB
    # Huffman symbol, one uniform-gray pixel. No native image library required.
    data = bytes.fromhex(
        "ffd8 ffdb 0043 00 " + "01 " * 64
        + "ffc0 000b 08 0001 0001 01 01 11 00 "
        + "ffc4 0026 00 01 " + "00 " * 15 + "00 10 01 "
        + "00 " * 15 + "00 ffda 0008 01 01 00 00 3f00 3f ffd9"
    )
    directory = root / "public" / "assets" / "images"
    directory.mkdir(parents=True, exist_ok=True)
    for name in names:
        if Path(name).name != name or not name.endswith(".jpg"):
            raise ValueError("Invalid local test image name")
        (directory / name).write_bytes(data)
