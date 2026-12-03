import base64
import json
import math
from pathlib import Path
import sys

import cv2
import numpy as np


DETECTOR_MODEL = 'face_detection_yunet_2023mar.onnx'
RECOGNITION_MODEL = 'face_recognition_sface_2021dec.onnx'


def decode_image(encoded):
    image = cv2.imdecode(
        np.frombuffer(base64.b64decode(encoded, validate=True), np.uint8),
        cv2.IMREAD_COLOR,
    )
    if image is None:
        raise ValueError('invalid image')
    return image


def feature(encoded, detector, recognizer):
    image = decode_image(encoded)
    height, width = image.shape[:2]
    if max(height, width) > 960:
        scale = 960 / max(height, width)
        image = cv2.resize(
            image,
            (max(1, round(width * scale)), max(1, round(height * scale))),
            interpolation=cv2.INTER_AREA,
        )
        height, width = image.shape[:2]

    detector.setInputSize((width, height))
    _, faces = detector.detect(image)
    if faces is None or len(faces) != 1 or min(faces[0][2:4]) < 55:
        raise ValueError('exactly one clear face required')

    return recognizer.feature(recognizer.alignCrop(image, faces[0]))


def main():
    models = Path(sys.argv[1])
    cv2.setNumThreads(2)
    detector = cv2.FaceDetectorYN.create(
        str(models / DETECTOR_MODEL), '', (320, 320)
    )
    recognizer = cv2.FaceRecognizerSF.create(
        str(models / RECOGNITION_MODEL), ''
    )
    payload = json.load(sys.stdin)
    mode = payload.get('mode', 'match')

    try:
        capture = feature(payload['capture'], detector, recognizer)
    except (KeyError, ValueError, cv2.error):
        print(json.dumps({'invalid': 'capture'}))
        return

    if mode == 'validate':
        print(json.dumps({'valid': True}))
        return

    try:
        reference = feature(payload['reference'], detector, recognizer)
    except (KeyError, ValueError, cv2.error):
        print(json.dumps({'invalid': 'reference'}))
        return

    score = recognizer.match(reference, capture, cv2.FaceRecognizerSF_FR_COSINE)
    if not math.isfinite(score):
        raise ValueError('invalid model result')

    print(json.dumps({'score': float(score)}))


if __name__ == '__main__':
    main()
