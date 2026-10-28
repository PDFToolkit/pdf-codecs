#!/usr/bin/env python3
"""Rebuild independent fixtures, verify retained bytes and compare native PHP planes.

Native OpenJPEG decoding, encoding-only ROI and normative equations are reported
separately. MQ reference parity is covered by PHPUnit, not called independent here.
"""
from __future__ import annotations
import argparse
import collections
import hashlib
import json
import subprocess
import sys
import tempfile
from pathlib import Path
from jpx_generate import JpxFixtures

class JpxValidation:
    def __init__(self, php: str, oracle: Path, output: Path):
        self.php = php
        self.oracle = oracle.resolve()
        self.output = output.resolve()
        self.root = Path(__file__).resolve().parents[1]
        self.fixtures = self.root / 'tests/Fixtures/jpx'
        self.output.mkdir(parents=True, exist_ok=True)

    def run(self):
        retained = json.loads((self.fixtures / 'manifest.json').read_text())
        results = []
        with tempfile.TemporaryDirectory(prefix='jpx-independent-', dir=self.output) as temporary:
            generated = Path(temporary)
            JpxFixtures(self.oracle, generated).main()
            regenerated = json.loads((generated / 'manifest.json').read_text())
            if retained != regenerated:
                raise ValueError('Rebuilt independent fixture manifest differs from the retained manifest')
            for case in retained['cases']:
                for key, hash_key in [('file', 'sha256'), ('expected', 'expectedSha256')]:
                    data = (self.fixtures / case[key]).read_bytes()
                    if hashlib.sha256(data).hexdigest() != case[hash_key]:
                        raise ValueError(f'Retained fixture hash mismatch: {case[key]}')
                expected = json.loads((generated / case['expected']).read_text())
                process = subprocess.run([self.php, str(self.root / 'tools/jpx_export.php'), str(generated / case['file'])], check=True, capture_output=True, text=True)
                actual = json.loads(process.stdout)
                if (actual['width'], actual['height'], actual['x0'], actual['y0']) != (expected['width'], expected['height'], expected.get('x0', 0), expected.get('y0', 0)):
                    raise ValueError(f'Image geometry mismatch: {case["file"]}')
                if len(actual['components']) != len(expected['components']):
                    raise ValueError(f'Component count mismatch: {case["file"]}')
                maximum = 0
                for a, e in zip(actual['components'], expected['components']):
                    for key in ['width', 'height', 'precision', 'signed', 'dx', 'dy', 'x0', 'y0']:
                        if a[key] != e[key]:
                            raise ValueError(f'Native {key} mismatch: {case["file"]}')
                    if a['alpha'] != e.get('alpha', 'none') or len(a['samples']) != len(e['samples']):
                        raise ValueError(f'Alpha or sample count mismatch: {case["file"]}')
                    maximum = max(maximum, max(abs(x-y) for x,y in zip(a['samples'], e['samples'])))
                if maximum > case['tolerance']:
                    raise ValueError(f'Native sample mismatch: {case["file"]}: {maximum}')
                results.append({'file': case['file'], 'sha256': case['sha256'], 'oracle': case['oracle'], 'features': case['features'], 'maximumAbsoluteSampleError': maximum, 'tolerance': case['tolerance'], 'status': 'PASS'})
                (self.output / (case['file'] + '.php.json')).write_text(json.dumps(actual, separators=(',', ':')) + '\n')
        report = {'status': 'PASS', 'php': subprocess.check_output([self.php, '-r', 'echo PHP_VERSION;'], text=True), 'openjpeg': retained['openjpeg'], 'cases': len(results), 'oracleKinds': dict(collections.Counter(c['oracle'] for c in results)), 'maximumAbsoluteSampleError': max(c['maximumAbsoluteSampleError'] for c in results), 'results': results}
        (self.output / 'report.json').write_text(json.dumps(report, indent=2) + '\n')
        print(json.dumps({k:v for k,v in report.items() if k != 'results'}, indent=2))

if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--php', default='php')
    parser.add_argument('--oracle', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    JpxValidation(args.php, args.oracle, args.output).run()
