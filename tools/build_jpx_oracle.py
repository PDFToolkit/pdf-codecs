#!/usr/bin/env python3
"""Build the pinned, test-only OpenJPEG oracle without a system installation."""
from __future__ import annotations
import argparse
import hashlib
import json
import subprocess
from pathlib import Path

class JpxOracleBuild:
    revision = '6c4a29b00211eb0430fa0e5e890f1ce5c80f409f'
    repository = 'https://github.com/uclouvain/openjpeg.git'

    def __init__(self, output: Path):
        self.output = output.resolve()
        self.output.mkdir(parents=True, exist_ok=True)
        self.source = self.output / 'openjpeg'
        self.build = self.output / 'build'
        self.root = Path(__file__).resolve().parents[1]

    def run(self, *args):
        subprocess.run(list(map(str, args)), check=True)

    def build_oracle(self):
        if not self.source.exists():
            self.run('git', 'clone', '--quiet', '--branch', 'v2.5.4', '--depth', '1', self.repository, self.source)
        actual = subprocess.check_output(['git', '-C', str(self.source), 'rev-parse', 'HEAD'], text=True).strip()
        if actual != self.revision:
            raise ValueError('OpenJPEG checkout does not match the pinned revision')
        if subprocess.check_output(['git', '-C', str(self.source), 'status', '--porcelain'], text=True).strip():
            raise ValueError('OpenJPEG oracle source has local changes')
        # The driver links the static library alone. The codec executables would also link whichever PNG, TIFF
        # and LCMS2 development files the host exposes, so a host library change could break this build.
        self.run('cmake', '-S', self.source, '-B', self.build, '-DBUILD_CODEC=OFF', '-DBUILD_SHARED_LIBS=OFF', '-DBUILD_TESTING=OFF', '-DCMAKE_BUILD_TYPE=Release')
        self.run('cmake', '--build', self.build, '--parallel', '2')
        driver = self.root / 'tools/jpx_oracle.c'
        binary = self.output / 'jpx-oracle'
        self.run('cc', '-O2', '-I', self.source / 'src/lib/openjp2', '-I', self.build / 'src/lib/openjp2', driver, self.build / 'bin/libopenjp2.a', '-lm', '-lpthread', '-o', binary)
        receipt = {'repository': self.repository, 'version': '2.5.4', 'revision': actual, 'driverSha256': hashlib.sha256(driver.read_bytes()).hexdigest(), 'binarySha256': hashlib.sha256(binary.read_bytes()).hexdigest()}
        (self.output / 'build.json').write_text(json.dumps(receipt, indent=2) + '\n')
        print(binary)

if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--output', type=Path, required=True)
    JpxOracleBuild(parser.parse_args().output).build_oracle()
