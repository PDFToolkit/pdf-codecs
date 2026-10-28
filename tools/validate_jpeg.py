#!/usr/bin/env python3
"""Independent JPEG coefficient/pixel and PDF image extraction oracle."""
from __future__ import annotations

import argparse
import base64
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile

import jpeglib
import numpy as np
from PIL import Image, features
from pypdf import PdfWriter
from pypdf.generic import ArrayObject, DecodedStreamObject, DictionaryObject, EncodedStreamObject, NameObject, NumberObject


class JpegOracle:
    def __init__(self, root: Path, php: str, pdfimages: str):
        self.root, self.php, self.pdfimages = root, php, pdfimages

    def run(self) -> dict:
        fixture_dir = self.root / 'tests/Jpeg/Fixtures'
        manifest = json.loads((fixture_dir / 'manifest.json').read_text())
        command = [self.php, 'tools/jpeg_export.php']
        completed = subprocess.run(command, cwd=self.root, check=True, capture_output=True, text=True, timeout=180)
        results = {case['id']: case for case in json.loads(completed.stdout)}
        assert len(results) == len(manifest['cases'])
        checks = []
        with tempfile.TemporaryDirectory(prefix='jpeg-oracle-') as temporary:
            for case in manifest['cases']:
                result = results[case['id']]
                assert 'error' not in result, result
                path = fixture_dir / case['path']
                source = path.read_bytes()
                assert hashlib.sha256(source).hexdigest() == case['sha256']
                assert (result['width'], result['height']) == (case['width'], case['height'])
                planes = [base64.b64decode(value, validate=True) for value in result['planes']]
                components = len(planes)
                pixels = bytes(planes[c][i] for i in range(case['width'] * case['height']) for c in range(components))
                color = {1: jpeglib.JCS_GRAYSCALE, 3: jpeglib.JCS_RGB, 4: jpeglib.JCS_CMYK}[components]
                native = jpeglib.read_spatial(str(path), out_color_space=color, dct_method=jpeglib.JDCT_ISLOW, flags=['-DO_FANCY_UPSAMPLING']).spatial
                actual = np.frombuffer(pixels, dtype=np.uint8).astype(np.int64)
                expected = native.flatten().astype(np.int64)
                assert actual.shape == expected.shape
                difference = np.abs(actual - expected)
                maximum, mean = int(difference.max()), float(difference.mean())
                tolerance = 3 if components == 3 or case.get('adobe') == 2 else 1
                assert maximum <= tolerance and mean <= 0.15, (case['id'], maximum, mean)
                # Entropy/scans/quantized coefficients are exact, independent of IDCT rounding.
                dct = jpeglib.read_dct(str(path))
                reference = [dct.Y]
                if components >= 3:
                    reference += [dct.Cb, dct.Cr]
                if components == 4:
                    reference += [dct.K]
                assert len(reference) == len(result['coefficients'])
                for decoded, coefficients in zip(result['coefficients'], reference, strict=True):
                    assert np.array_equal(np.array(decoded), coefficients.flatten()), (case['id'], 'quantized coefficient mismatch')
                record = {'id': case['id'], 'sha256': case['sha256'], 'coefficients': 'exact', 'pixelMaxDifference': maximum,
                          'pixelMeanDifference': mean, 'pixelTolerance': tolerance, 'status': 'pass'}
                # Poppler's default fancy interpolation differs from replication. Compare
                # full-resolution samples only, including CMYK through the same PDF colour space.
                if case.get('sampling') == 0:
                    native_png = self.extract(Path(temporary) / (case['id'] + '-jpeg'), source, case, components, True)
                    decoded_png = self.extract(Path(temporary) / (case['id'] + '-decoded'), pixels, case, components, False)
                    left = np.array(Image.open(native_png).convert('RGB')).astype(np.int64)
                    right = np.array(Image.open(decoded_png).convert('RGB')).astype(np.int64)
                    assert left.shape == right.shape
                    delta = np.abs(left - right)
                    poppler_max = int(delta.max())
                    assert poppler_max <= 3, (case['id'], 'Poppler', poppler_max)
                    record['poppler'] = {'maximumDifference': poppler_max, 'meanDifference': float(delta.mean()), 'tolerance': 3}
                checks.append(record)
        version = subprocess.run([self.pdfimages, '-v'], capture_output=True, text=True, check=True).stderr.splitlines()[0]
        return {'status': 'pass', 'cases': len(checks), 'coefficientChecks': len(checks), 'libjpegChecks': len(checks),
                'popplerChecks': sum('poppler' in check for check in checks),
                'versions': {'Python': sys.version.split()[0], 'jpeglib': jpeglib.__version__, 'IJG': jpeglib.version.get(),
                             'Pillow': Image.__version__, 'PillowLibjpeg': features.version_codec('jpg'), 'Poppler': version},
                'command': command, 'checks': checks,
                'limits': ['Finite deterministic corpus; no universal conformance claim.',
                           'JPEG IDCT and colour rounding are compared with explicit tolerances.',
                           'Nearest-neighbour upsampling is compared to IJG with fancy upsampling disabled.',
                           'Poppler comparison covers full-resolution components; its default interpolation differs for subsampled images.']}

    def extract(self, prefix: Path, data: bytes, case: dict, components: int, compressed: bool) -> Path:
        writer = PdfWriter()
        page = writer.add_blank_page(width=case['width'], height=case['height'])
        stream = EncodedStreamObject() if compressed else DecodedStreamObject()
        stream._data = data
        stream.update({NameObject('/Type'): NameObject('/XObject'), NameObject('/Subtype'): NameObject('/Image'),
                       NameObject('/Width'): NumberObject(case['width']), NameObject('/Height'): NumberObject(case['height']),
                       NameObject('/BitsPerComponent'): NumberObject(8),
                       NameObject('/ColorSpace'): NameObject({1: '/DeviceGray', 3: '/DeviceRGB', 4: '/DeviceCMYK'}[components])})
        if compressed:
            stream[NameObject('/Filter')] = NameObject('/DCTDecode')
        reference = writer._add_object(stream)
        page[NameObject('/Resources')] = DictionaryObject({NameObject('/XObject'): DictionaryObject({NameObject('/Im'): reference})})
        content = DecodedStreamObject()
        content.set_data(f'q {case["width"]} 0 0 {case["height"]} 0 0 cm /Im Do Q'.encode())
        page[NameObject('/Contents')] = writer._add_object(content)
        pdf = prefix.with_suffix('.pdf')
        with pdf.open('wb') as handle:
            writer.write(handle)
        subprocess.run([self.pdfimages, '-png', str(pdf), str(prefix)], check=True, capture_output=True, timeout=30)
        outputs = list(prefix.parent.glob(prefix.name + '-*.png'))
        assert len(outputs) == 1, outputs
        return outputs[0]


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument('--php', default='php')
    parser.add_argument('--pdfimages', default='pdfimages')
    parser.add_argument('--report', type=Path, required=True)
    args = parser.parse_args()
    try:
        report = JpegOracle(Path(__file__).resolve().parents[1], args.php, args.pdfimages).run()
    except Exception as error:
        report = {'status': 'fail', 'error': f'{type(error).__name__}: {error}'}
        args.report.parent.mkdir(parents=True, exist_ok=True)
        args.report.write_text(json.dumps(report, indent=2) + '\n')
        raise
    args.report.parent.mkdir(parents=True, exist_ok=True)
    args.report.write_text(json.dumps(report, indent=2) + '\n')
    print(json.dumps({key: report[key] for key in ['status', 'cases', 'coefficientChecks', 'libjpegChecks', 'popplerChecks']}))


if __name__ == '__main__':
    main()
