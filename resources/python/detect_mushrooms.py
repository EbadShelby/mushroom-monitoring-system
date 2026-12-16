#!/usr/bin/env python3
"""Local YOLOv11 mushroom detector invoked by Laravel GrowthVisionService.

Outputs a single JSON object on stdout containing normalized 0-1000
[ymin, xmin, ymax, xmax] bounding boxes per input image path.
"""

from __future__ import annotations

import argparse
import json
import os
import sys
from pathlib import Path

os.environ.setdefault("YOLO_VERBOSE", "False")


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="Detect oyster mushrooms with YOLOv11.")
    parser.add_argument("--model", required=True, help="Path to trained .pt weights")
    parser.add_argument("--conf", type=float, default=0.40, help="Confidence threshold")
    parser.add_argument("--iou", type=float, default=0.45, help="NMS IoU threshold")
    parser.add_argument("--imgsz", type=int, default=800, help="Inference image size")
    parser.add_argument("--max-det", type=int, default=6, help="Max detections per image")
    parser.add_argument("images", nargs="+", help="One or more image file paths")
    return parser.parse_args()


def main() -> int:
    args = parse_args()

    try:
        import torch
        from ultralytics import YOLO
    except Exception as exc:
        print(json.dumps({"error": f"Failed to import ultralytics/torch: {exc}"}))
        return 1

    model_path = Path(args.model)
    if not model_path.is_file():
        print(json.dumps({"error": f"Model weights not found: {model_path}"}))
        return 1

    device = "0" if torch.cuda.is_available() else "cpu"
    model = YOLO(str(model_path))

    valid_paths = [p for p in args.images if Path(p).is_file()]
    results_map: dict[str, list[dict[str, object]]] = {p: [] for p in args.images}

    if valid_paths:
        predictions = model.predict(
            source=valid_paths,
            imgsz=args.imgsz,
            conf=args.conf,
            iou=args.iou,
            max_det=args.max_det,
            device=device,
            verbose=False,
        )

        for img_path, pred in zip(valid_paths, predictions):
            img_h, img_w = pred.orig_shape[:2]
            if img_h <= 0 or img_w <= 0 or pred.boxes is None or len(pred.boxes) == 0:
                results_map[img_path] = []
                continue

            xyxy_list = pred.boxes.xyxy.cpu().tolist()
            conf_list = pred.boxes.conf.cpu().tolist()

            items: list[dict[str, object]] = []
            for box, score in zip(xyxy_list, conf_list):
                x1, y1, x2, y2 = box
                ny1 = max(0, min(1000, int(round((y1 / img_h) * 1000))))
                nx1 = max(0, min(1000, int(round((x1 / img_w) * 1000))))
                ny2 = max(0, min(1000, int(round((y2 / img_h) * 1000))))
                nx2 = max(0, min(1000, int(round((x2 / img_w) * 1000))))

                if (ny2 - ny1) < 3 or (nx2 - nx1) < 3:
                    continue

                items.append({
                    "box_2d": [ny1, nx1, ny2, nx2],
                    "conf": round(float(score), 3),
                })

            # Keep largest detections first if truncated, then order left-to-right for clean labels
            items.sort(
                key=lambda d: (
                    (d["box_2d"][2] - d["box_2d"][0]) * (d["box_2d"][3] - d["box_2d"][1])
                ),
                reverse=True,
            )
            items = items[: args.max_det]
            items.sort(key=lambda d: (d["box_2d"][1], d["box_2d"][0]))
            results_map[img_path] = items

    payload = {
        "model": model_path.stem,
        "device": f"cuda:{device}" if device != "cpu" else "cpu",
        "results": results_map,
    }
    print(json.dumps(payload))
    return 0


if __name__ == "__main__":
    sys.exit(main())
