"""Remove the background of a single image using rembg.

Usage:
    python rembg_remove.py --input in.jpg --output out.png --model isnet-general-use

The output is a transparent PNG. Exit code 0 on success, 1 on failure.
"""

import argparse
import sys
from pathlib import Path


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="Remove image background with rembg.")
    parser.add_argument("--input", required=True, help="Input image path")
    parser.add_argument("--output", required=True, help="Output transparent PNG path")
    parser.add_argument("--model", required=True, help="rembg model name, e.g. birefnet-general or isnet-general-use")
    return parser.parse_args()


def main() -> int:
    args = parse_args()

    input_path = Path(args.input)
    output_path = Path(args.output)

    if not input_path.is_file():
        print(f"Input file not found: {input_path}", file=sys.stderr)
        return 1

    try:
        from PIL import Image
        from rembg import new_session, remove
    except Exception as exc:  # pragma: no cover - depends on local environment
        print(f"Failed to import rembg: {exc}", file=sys.stderr)
        return 1

    try:
        session = new_session(args.model)
        data = input_path.read_bytes()
        result = remove(
            data,
            session=session,
            post_process_mask=True,
        )
        output_path.parent.mkdir(parents=True, exist_ok=True)
        output_path.write_bytes(result)

        # Validate the output is a readable image.
        with Image.open(output_path) as image:
            image.verify()

        return 0
    except Exception as exc:
        print(f"rembg error ({args.model}): {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
