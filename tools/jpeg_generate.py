#!/usr/bin/env python3
"""Regenerate deterministic JPEG inputs using Pillow/libjpeg (not the PHP decoder)."""
from pathlib import Path
import hashlib
import json
from PIL import Image, features

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'tests' / 'Jpeg' / 'Fixtures'
OUT.mkdir(parents=True, exist_ok=True)
manifest = {'generator': {'Pillow': Image.__version__, 'libjpeg': features.version_codec('jpg')}, 'cases': []}
for mode in ('L', 'RGB', 'CMYK'):
    width, height = 37, 29
    bands = len(mode) if mode != 'L' else 1
    data = bytes((x * (7 + c * 3) + y * (11 + c * 7) + c * 53) % 256 for y in range(height) for x in range(width) for c in range(bands))
    image = Image.frombytes(mode, (width, height), data)
    for progressive in (False, True):
        for sampling in ((0, 1, 2) if mode == 'RGB' else (0,)):
            for restart in (0, 2):
                name = f'{mode.lower()}-{"progressive" if progressive else "sequential"}-s{sampling}-r{restart}'
                path = OUT / f'{name}.jpg'
                image.save(path, format='JPEG', quality=89, subsampling=sampling, progressive=progressive, restart_marker_blocks=restart)
                manifest['cases'].append({'id': name, 'path': path.name, 'mode': mode, 'width': width, 'height': height, 'progressive': progressive, 'sampling': sampling, 'restart': restart, 'sha256': hashlib.sha256(path.read_bytes()).hexdigest()})
# Real RGB-coded JPEG and YCCK use Adobe's explicit transform declarations.
for mode, options, name in (
    ('RGB', {'keep_rgb': True}, 'rgb-adobe-zero'),
    ('CMYK', {}, 'ycck-adobe-two'),
):
    image = Image.new(mode, (17, 13), (100, 150, 200) if mode == 'RGB' else (155, 105, 55, 238))
    path = OUT / f'{name}.jpg'
    image.save(path, format='JPEG', quality=100, subsampling=0, **options)
    if mode == 'CMYK':
        data = bytearray(path.read_bytes())
        offset = data.index(b'Adobe')
        assert data[offset + 11] == 0
        data[offset + 11] = 2
        path.write_bytes(data)
    manifest['cases'].append({'id': name, 'path': path.name, 'mode': mode, 'width': 17, 'height': 13,
                              'sampling': 0, 'adobe': 0 if mode == 'RGB' else 2,
                              'sha256': hashlib.sha256(path.read_bytes()).hexdigest()})
# Image editors append application bytes after APP14's twelve defined bytes. The
# RGB-coded samples must still be read with transform 0, not as a default YCbCr image.
image = Image.frombytes('RGB', (17, 13), bytes((x * (7 + c * 3) + y * (11 + c * 7) + c * 53) % 256 for y in range(13) for x in range(17) for c in range(3)))
path = OUT / 'rgb-adobe-extended.jpg'
image.save(path, format='JPEG', quality=89, subsampling=0, progressive=True, keep_rgb=True)
data = bytearray(path.read_bytes())
offset = data.index(b'Adobe')
assert data[offset - 2:offset] == b'\x00\x0e' and data[offset + 11] == 0
extension = bytes((index * 37 + 11) % 256 for index in range(24))
data[offset - 2:offset] = (14 + len(extension)).to_bytes(2, 'big')
data[offset + 12:offset + 12] = extension
path.write_bytes(data)
manifest['cases'].append({'id': 'rgb-adobe-extended', 'path': path.name, 'mode': 'RGB', 'width': 17, 'height': 13,
                          'progressive': True, 'sampling': 0, 'adobe': 0, 'adobeBytes': 12 + len(extension),
                          'sha256': hashlib.sha256(path.read_bytes()).hexdigest()})
# Non-interleaved sequential scans and less common integral sampling factors.
import jpeglib
import numpy as np
manifest['generator']['jpeglib'] = jpeglib.__version__
manifest['generator']['IJG'] = jpeglib.version.get()
for name, factors in [('rgb-separate-scans', [[1, 2], [1, 1], [1, 1]]), ('rgb-411', [[1, 4], [1, 1], [1, 1]]), ('rgb-vertical', [[2, 1], [1, 1], [1, 1]])]:
    width, height = 37, 29
    pixels = np.array([[(x * 7 + y * 11) % 256, (x * 13 + y * 5) % 256, (x * 3 + y * 17) % 256] for y in range(height) for x in range(width)], dtype=np.uint8).reshape(height, width, 3)
    scans = [jpeglib.Scan(components=np.array([i]), dc_tbl_no=np.array([0 if i == 0 else 1]), ac_tbl_no=np.array([0 if i == 0 else 1]), Ss=0, Se=63, Ah=0, Al=0) for i in range(3)] if name == 'rgb-separate-scans' else None
    image = jpeglib.from_spatial(pixels, scans=scans)
    image.samp_factor = np.array(factors)
    path = OUT / f'{name}.jpg'
    image.write_spatial(str(path), qt=89)
    manifest['cases'].append({'id': name, 'path': path.name, 'mode': 'RGB', 'width': width, 'height': height,
                              'sampling': factors, 'sha256': hashlib.sha256(path.read_bytes()).hexdigest()})
(OUT / 'manifest.json').write_text(json.dumps(manifest, indent=2) + '\n')
print(f'{len(manifest["cases"])} libjpeg fixtures generated')
